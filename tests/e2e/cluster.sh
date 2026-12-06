#!/bin/sh
# exp-install cluster end to end: four containers (systemd, sshd) as lb1, web1 (web, cache), db1 and db2 (MariaDB
# primary and replica), driven from this machine as the controller over SSH. Host keys pinned from fingerprints
# read out of band (a wrong one is refused), the cluster key authorized with a one-time password, then one apply:
# a WireGuard mesh, MariaDB replication over it, Valkey, the web node's PHP, HAProxy with the web backends. PASS when
# the apply verified, a row written on the primary is read on the replica, the web node reaches the database with
# the cluster's password over the mesh, HAProxy lists the backend, a second apply changes nothing, the journal is on
# every node without a secret in it, the state table has every node, and adopt reads the web node's roles back.
#   tests/e2e/cluster.sh <fixtures-dir>   (needs a rootful docker, privileged containers; the fixtures served on
#   0.0.0.0:8099 and built for http://127.0.0.1:8099, which each node forwards to the runner at 172.31.0.1)
set -eu
WWW=$1
BASE=http://127.0.0.1:8099
ENGINE=${EXP_E2E_ENGINE:-docker}
ROOT=$(cd "$(dirname "$0")/../.." && pwd)
WORK=$(mktemp -d)
export XDG_CONFIG_HOME="$WORK/config" EXP_INSTALL_BASE="$BASE" EXP_INSTALL_TELEMETRY=0
X="php $ROOT/bin/exp-install"
fails=0
check() { if eval "$2"; then echo "ok   $1"; else echo "FAIL $1"; fails=$((fails + 1)); fi; }
on() { "$ENGINE" exec "exp-$1" sh -c "$2"; }

"$ENGINE" build -q -t exp-cluster-node -f "$ROOT/tests/e2e/cluster/Containerfile" "$ROOT/tests/e2e/cluster" >/dev/null
"$ENGINE" network create --subnet 172.31.0.0/24 --gateway 172.31.0.1 exp-cluster >/dev/null
cleanup() { for n in lb1 web1 db1 db2; do "$ENGINE" rm -f "exp-$n" >/dev/null 2>&1 || true; done; "$ENGINE" network rm exp-cluster >/dev/null 2>&1 || true; }
trap cleanup EXIT
i=11
for n in lb1 web1 db1 db2; do
    "$ENGINE" run -d --name "exp-$n" --hostname "$n" --network exp-cluster --ip "172.31.0.$i" --privileged --cgroupns=host \
        -v /sys/fs/cgroup:/sys/fs/cgroup:rw --tmpfs /run --tmpfs /run/lock exp-cluster-node >/dev/null
    i=$((i + 1))
done
for n in lb1 web1 db1 db2; do
    for _ in $(seq 1 60); do on "$n" 'systemctl is-active --quiet ssh' && break; sleep 1; done
done

$X cluster init ci --topology=replication --plain
# this test is about the cluster core: the web node gets PHP only (cluster-web.sh installs Exponential across nodes)
$X cluster set exponential.install=no
fp() { on "$1" 'ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub' | awk '{print $2}'; }
$X cluster node add lb1 --host=172.31.0.11 --roles=lb --host-key="$(fp lb1)"
$X cluster node add web1 --host=172.31.0.12 --roles=web,cache --host-key="$(fp web1)"
$X cluster node add db1 --host=172.31.0.13 --roles=db --host-key="$(fp db1)"
$X cluster node add db2 --host=172.31.0.14 --roles=db --host-key="$(fp db2)"
check "every node has its own host key" "[ \$(for n in lb1 web1 db1 db2; do fp \$n; done | sort -u | wc -l) -eq 4 ]"
check "a wrong host key is refused" "! $X cluster trust lb1 --fingerprint=SHA256:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA >/dev/null 2>&1"
check "host keys pinned from the cluster file" "$X cluster trust --all"
$X cluster key
for n in lb1 web1 db1 db2; do
    check "the cluster key authorized on $n with a one-time password" "EXP_SSH_ONE_TIME_PASSWORD=exp-ci-once $X cluster authorize $n"
done
$X cluster list
$X cluster plan

set +e
$X cluster apply --installer-sh="$WWW/installer.sh" 2>&1 | tee "$WORK/apply.log"
rc=$?
set -e
check "the apply ends with PASS" "grep -q '^PASS: the cluster is applied and verified' '$WORK/apply.log'"
check "every node reaches every other one over WireGuard" "grep -c 'every peer answers' '$WORK/apply.log' | grep -qx 4"
DIR="$XDG_CONFIG_HOME/exp-install/clusters/ci"
on db1 "mysql -e 'CREATE TABLE exponential.ci_probe (i INT PRIMARY KEY); INSERT INTO exponential.ci_probe VALUES (42)'" || true
sleep 3
on_replica() { on db2 "mysql -N -e 'SELECT i FROM exponential.ci_probe'" | grep -qx 42; }
check "a row written on the primary is on the replica" on_replica
replicating() { on db2 "mysql -e 'SHOW SLAVE STATUS\G'" | grep -c 'Running: Yes' | grep -qx 2; }
check "the replica replicates (IO and SQL threads)" replicating
check "MariaDB listens on the mesh only" "on db1 'ss -ltn' | grep -q '10.88.0.3:3306' && ! on db1 'ss -ltn' | grep -q '0.0.0.0:3306'"
# shellcheck disable=SC2016
printf '%s\n' '<?php $m = new mysqli("10.88.0.3", "exponential", (string) getenv("EXP_SECRET_DB_PASSWORD"), "exponential");' 'echo $m->query("SELECT i FROM ci_probe")->fetch_row()[0], "\n";' > "$WORK/probe.php"
check "the web node reaches the database with the cluster's password over the mesh" "\"$ENGINE\" exec -i exp-web1 sh -c 'set -a; . /etc/exp-install/cluster/ci.env; set +a; php' < '$WORK/probe.php' | grep -qx 42"
check "the load balancer has no database password" "! on lb1 'grep -q DB_PASSWORD /etc/exp-install/cluster/ci.env'"
check "HAProxy runs with the web backend and listens on 80" "on lb1 'grep -rq 10.88.0.2:8087 /etc/haproxy/conf.d && systemctl is-active --quiet haproxy && ss -ltn | grep -q \":80 \"'"
check "Valkey runs on the cache node" "on web1 'systemctl is-active --quiet valkey-server || systemctl is-active --quiet valkey'"
check "cluster verify passes" "$X cluster verify"
set +e
$X cluster apply --installer-sh="$WWW/installer.sh" > "$WORK/apply2.log" 2>&1
set -e
check "a second apply passes and changes nothing it need not" "grep -q '^PASS' '$WORK/apply2.log'"
# shellcheck disable=SC2016
PW=$(D="$DIR" php -r '$d = getenv("D"); $k = base64_decode(trim(file_get_contents("$d/secrets.key"))); $b = base64_decode(trim(file_get_contents("$d/secrets.box"))); echo json_decode(sodium_crypto_secretbox_open(substr($b, 24), substr($b, 0, 24), $k), true)["db_password"];')
check "the secret bundle opened (for the checks below)" "[ -n '$PW' ]"
for n in lb1 web1 db1 db2; do
    check "the journal is on $n without a secret" "on $n 'test -s /var/lib/exp-install/cluster/ci/journal.jsonl' && ! on $n 'grep -qF \"$PW\" /var/lib/exp-install/cluster/ci/journal.jsonl'"
done
check "no secret in the controller journal or the cluster file" "! grep -qF '$PW' '$DIR/journal.jsonl' '$DIR/cluster.yaml'"
state_rows() { on db1 "mysql -N -e 'SELECT COUNT(*) FROM exponential.exp_cluster_state'" | grep -qx 4; }
check "the state table has every node" state_rows
check "adopt reads the web node's roles back without changing it" "$X cluster adopt web1 | grep -q 'roles.*cache'"
$X cluster status
[ "$fails" -eq 0 ] && [ "$rc" -eq 0 ] || { echo "FAIL: $fails check(s), apply exit $rc"; exit 1; }
echo 'PASS: cluster: pinned host keys, one-time password, WireGuard mesh, MariaDB replication, Valkey, HAProxy, verify, journal, state, adopt'
