#!/bin/sh
# Exponential across several web nodes, end to end: five containers (systemd, sshd) as lb1 (HAProxy), web1 and web2
# (Apache + PHP-FPM), db1 (MariaDB) and st1 (the Valkey cache), driven from this machine over SSH. The shared storage is
# the runner's kernel NFS server, used as a NAS the cluster does not manage (exponential.storage_host).
#
# 1. A forced failure first: web2 holds a file where the installation goes, so its join fails after web1 installed.
#    PASS when the apply stops, web1's run is rolled back (its site no longer answers, its vhost and mount are gone)
#    and the earlier phases stay (the database node still answers, the export is still there).
# 2. The blocker removed, the same apply again. PASS when it verifies; each web node answers by itself; requests
#    through HAProxy are served by both web nodes; a folder published on web1 is shown by web2 and a file stored on
#    web1 through the kernel's cluster file handler is read on web2 (the DFS on the NFS share); the administrator
#    logs in through the load balancer while the requests alternate between the nodes (the sessions in Valkey);
#    a second apply changes nothing.
#   tests/e2e/cluster-web.sh <fixtures-dir>   (a rootful docker, privileged containers, the nfsd module on the host;
#   the fixtures served on 0.0.0.0:8099 with the Exponential bundle, built for http://127.0.0.1:8099)
set -eu
WWW=$1
BASE=http://127.0.0.1:8099
ENGINE=${EXP_E2E_ENGINE:-docker}
ROOT=$(cd "$(dirname "$0")/../.." && pwd)
WORK=$(mktemp -d)
export XDG_CONFIG_HOME="$WORK/config" EXP_INSTALL_BASE="$BASE" EXP_INSTALL_TELEMETRY=0
X="php $ROOT/bin/exp-install"
NODES="lb1 web1 web2 db1 st1"
EXPORT_LINE="/srv/exp-ci-share 172.31.0.0/24(rw,sync,no_subtree_check,all_squash,anonuid=65534,anongid=65534,fsid=1)"
LB=172.31.0.11
fails=0
check() { if eval "$2"; then echo "ok   $1"; else echo "FAIL $1"; fails=$((fails + 1)); fi; }
on() { "$ENGINE" exec "exp-$1" sh -c "$2"; }

sudo mkdir -p /srv/exp-ci-share /etc/exports.d
sudo chown 65534:65534 /srv/exp-ci-share
sudo chmod 0770 /srv/exp-ci-share
echo "$EXPORT_LINE" | sudo tee /etc/exports.d/exp-ci.exports >/dev/null
sudo exportfs -ra
"$ENGINE" build -q -t exp-cluster-node -f "$ROOT/tests/e2e/cluster/Containerfile" "$ROOT/tests/e2e/cluster" >/dev/null
"$ENGINE" network create --subnet 172.31.0.0/24 --gateway 172.31.0.1 exp-cluster >/dev/null
cleanup() { for n in $NODES; do "$ENGINE" rm -f "exp-$n" >/dev/null 2>&1 || true; done; "$ENGINE" network rm exp-cluster >/dev/null 2>&1 || true; }
trap cleanup EXIT
i=11
for n in $NODES; do
    "$ENGINE" run -d --name "exp-$n" --hostname "$n" --network exp-cluster --ip "172.31.0.$i" --privileged --cgroupns=host \
        -v /sys/fs/cgroup:/sys/fs/cgroup:rw -v /lib/modules:/lib/modules:ro --tmpfs /run --tmpfs /run/lock exp-cluster-node >/dev/null
    i=$((i + 1))
done
for n in $NODES; do
    for _ in $(seq 1 60); do on "$n" 'systemctl is-active --quiet ssh' && break; sleep 1; done
done

$X cluster init cw --plain
fp() { on "$1" 'ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub' | awk '{print $2}'; }
$X cluster node add lb1 --host=172.31.0.11 --roles=lb --host-key="$(fp lb1)"
$X cluster node add web1 --host=172.31.0.12 --roles=web --host-key="$(fp web1)"
$X cluster node add web2 --host=172.31.0.13 --roles=web --host-key="$(fp web2)"
$X cluster node add db1 --host=172.31.0.14 --roles=db --host-key="$(fp db1)"
$X cluster node add st1 --host=172.31.0.15 --roles=cache --host-key="$(fp st1)"
# the kernel's NFS server cannot serve NFSv4 from inside a container: the CI storage node runs NFS-Ganesha
# the shared storage: the runner's own kernel NFS server, as a NAS the cluster does not manage (a kernel NFS server
# cannot serve NFSv4 from inside a container); the export is the one nfs.export writes for a storage node
$X cluster set exponential.storage_host=172.31.0.1 exponential.export=/srv/exp-ci-share
$X cluster trust --all
$X cluster key
for n in $NODES; do EXP_SSH_ONE_TIME_PASSWORD=exp-ci-once $X cluster authorize "$n"; done
$X cluster plan
DIR="$XDG_CONFIG_HOME/exp-install/clusters/cw"

# 1. a failed phase: web2's join finds its folder taken
on web2 'mkdir -p /var/www/exponential && echo taken > /var/www/exponential/blocker'
set +e
$X cluster apply --installer-sh="$WWW/installer.sh" > "$WORK/apply-fail.log" 2>&1
rc1=$?
set -e
cat "$WORK/apply-fail.log"
check "the apply with a failing web node fails" "[ $rc1 -ne 0 ] && ! grep -q '^PASS' '$WORK/apply-fail.log'"
check "web2's join is what failed" "grep -q 'web2: apply node-web FAILED' '$WORK/apply-fail.log'"
check "web1's run is rolled back from the controller" "grep -q 'roll back web1' '$WORK/apply-fail.log' && grep -q 'rolled-back' '$DIR/journal.jsonl'"
check "web1 no longer serves the site" "! curl -fsS -m 5 -o /dev/null http://172.31.0.12:8087/site/"
check "web1's port and mount are gone" "! on web1 'ss -ltn | grep -q \":8087 \"' && ! on web1 'findmnt -n /mnt/exp-share'"
check "the earlier phases stay: the database and the export" "on db1 'mysql -N -e \"SHOW DATABASES\"' | grep -qx exponential && sudo exportfs -s | grep -q /srv/exp-ci-share"
check "the rollback dropped the tables web1's install made" "! on db1 'mysql -N -e \"SHOW TABLES FROM exponential\"' | grep -qx ezcontentobject"
on web2 'rm -rf /var/www/exponential'

# 2. the same apply, now it goes through (kept as it is if it does not, so the logs below show why)
set +e
$X cluster apply --no-rollback --installer-sh="$WWW/installer.sh" 2>&1 | tee "$WORK/apply.log"
rc=$?
set -e
check "the apply ends with PASS" "grep -q '^PASS: the cluster is applied and verified' '$WORK/apply.log'"
if ! grep -q '^PASS: the cluster is applied and verified' "$WORK/apply.log"; then
    echo '--- web2 after the second apply (diagnostics)'
    on web2 'curl -s -m 20 -o /dev/null -w "GET / -> %{http_code}\n" http://10.88.0.3:8087/; tail -n 30 /var/www/exponential/var/log/error.log /var/www/exponential/var/log/php-fpm.log /var/www/exponential/var/log/apache-error.log 2>&1; findmnt /mnt/exp-share; ls -la /mnt/exp-share/dfs | head -5' 2>&1 | cut -c1-300 || true
    echo '--- web1 after the second apply (diagnostics)'
    on web1 'ls -la /var/www/exponential | head -20; tail -n 40 /var/www/exponential/var/log/error.log /var/www/exponential/var/log/*.log 2>&1 | tail -n 80; ls -t /root/.local/state/exp-install/runs/*.jsonl | head -1 | xargs tail -n 15' || true
    on db1 'mysql -N -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=\"exponential\""' || true
fi
for n in 12 13; do
    check "web node 172.31.0.$n answers by itself" "curl -fsS -m 20 -o /dev/null http://172.31.0.$n:8087/site/"
done
: > "$WORK/backends"
for _ in 1 2 3 4 5 6; do curl -sS -m 20 -o /dev/null -D - "http://$LB/site/" | tr -d '\r' | sed -n 's/^[Xx]-[Ee]xp-[Bb]ackend: //p' >> "$WORK/backends"; done
check "HAProxy sends requests to both web nodes" "[ \$(sort -u '$WORK/backends' | wc -l) -eq 2 ]"
check "the site answers through the load balancer" "curl -fsS -m 20 -o /dev/null http://$LB/site/"

# a publish on web1, seen on web2
"$ENGINE" cp "$ROOT/tests/e2e/cluster/probe.php" exp-web1:/root/probe.php
"$ENGINE" cp "$ROOT/tests/e2e/cluster/probe.php" exp-web2:/root/probe.php
TITLE="Cluster probe $(date +%s)"
NODE=$(on web1 "cd /var/www/exponential && EXP_PROBE=publish EXP_PROBE_TITLE='$TITLE' php bin/php/ezexec.php /root/probe.php --allow-root-user" | sed -n 's/^node //p' | tail -1)
check "a folder is published on web1 (node $NODE)" "[ -n '$NODE' ]"
check "web2 has the folder published on web1 (the shared database)" "on web2 \"cd /var/www/exponential && EXP_PROBE=node EXP_PROBE_NODE=$NODE php bin/php/ezexec.php /root/probe.php --allow-root-user\" | grep -qF '$TITLE'"
check "web2 reads the file web1 stored in the cluster (DFS on the NFS share)" "on web2 'cd /var/www/exponential && EXP_PROBE=read php bin/php/ezexec.php /root/probe.php --allow-root-user' | grep -qF '$TITLE'"
check "the DFS files are on the shared storage" "sudo find /srv/exp-ci-share/dfs -type f | head -1 | grep -q ."

# the administrator through the load balancer, the requests alternating between the nodes
PW=$(on web1 'sed -n "s/^Password: //p" /var/www/exponential/var/log/initial-admin-password')
J="$WORK/jar"
curl -sS -m 20 -c "$J" -b "$J" -o "$WORK/form.html" "http://$LB/admin/user/login"
TOKEN=$(tr '>' '\n' < "$WORK/form.html" | sed -n 's/.*name="ezxform_token"[^>]*value="\([^"]*\)".*/\1/p; s/.*value="\([^"]*\)"[^>]*name="ezxform_token".*/\1/p' | head -1)
curl -sS -m 20 -c "$J" -b "$J" -o /dev/null -D "$WORK/login.h" --data-urlencode Login=admin --data-urlencode "Password=$PW" \
    --data LoginButton=Login --data RedirectURI= --data-urlencode "ezxform_token=$TOKEN" "http://$LB/admin/user/login"
tr -d '\r' < "$WORK/login.h" | grep -i '^HTTP\|^location\|^set-cookie' | sed 's/=[^;]*/=.../' || true
# the installation asks the administrator for a second step: an authenticator made on web1 answers it, the form
# going through the load balancer as well (the pending sign-in lives in the shared session)
if tr -d '\r' < "$WORK/login.h" | grep -i '^location:' | grep -q user2fa; then
    CODE=$(on web1 "cd /var/www/exponential && EXP_PROBE=totp php bin/php/ezexec.php /root/probe.php --allow-root-user" | sed -n 's/^code //p' | tail -1)
    if [ "$CODE" != none ] && [ -n "$CODE" ]; then
        curl -sS -m 20 -c "$J" -b "$J" -o /dev/null "http://$LB/admin/user/logout"
        curl -sS -m 20 -c "$J" -b "$J" -o "$WORK/form.html" "http://$LB/admin/user/login"
        TOKEN=$(tr '>' '\n' < "$WORK/form.html" | sed -n 's/.*name="ezxform_token"[^>]*value="\([^"]*\)".*/\1/p; s/.*value="\([^"]*\)"[^>]*name="ezxform_token".*/\1/p' | head -1)
        curl -sS -m 20 -c "$J" -b "$J" -o /dev/null -D "$WORK/login.h" --data-urlencode Login=admin --data-urlencode "Password=$PW" \
            --data LoginButton=Login --data RedirectURI= --data-urlencode "ezxform_token=$TOKEN" "http://$LB/admin/user/login"
        curl -sS -m 20 -c "$J" -b "$J" -o "$WORK/verify.html" "http://$LB/admin/user2fa/verify"
        TOKEN=$(tr '>' '\n' < "$WORK/verify.html" | sed -n 's/.*name="ezxform_token"[^>]*value="\([^"]*\)".*/\1/p; s/.*value="\([^"]*\)"[^>]*name="ezxform_token".*/\1/p' | head -1)
        CODE=$(on web1 "cd /var/www/exponential && EXP_PROBE=totp php bin/php/ezexec.php /root/probe.php --allow-root-user" | sed -n 's/^code //p' | tail -1)
        curl -sS -m 20 -c "$J" -b "$J" -o /dev/null -D "$WORK/verify.h" --data-urlencode "Code=$CODE" --data VerifyButton=1 \
            --data-urlencode "ezxform_token=$TOKEN" "http://$LB/admin/user2fa/verify"
        tr -d '\r' < "$WORK/verify.h" | grep -i '^HTTP\|^location' || true
    fi
fi
echo "  cookies kept: $(sed 's/^#HttpOnly_//' "$J" | grep -v '^#' | awk 'NF {print $6}' | tr '\n' ' ')"
check "the login through the load balancer is accepted" "tr -d '\r' < '$WORK/login.h' | grep -i '^location:' | grep -vq user/login"
: > "$WORK/admin-backends"
logged=0
for _ in 1 2 3 4; do
    curl -sS -m 20 -b "$J" -o "$WORK/page.html" -D "$WORK/page.h" "http://$LB/admin/content/view/full/$NODE"
    be=$(tr -d '\r' < "$WORK/page.h" | sed -n 's/^[Xx]-[Ee]xp-[Bb]ackend: //p' | tail -1)
    echo "$be" >> "$WORK/admin-backends"
    st=$(head -1 "$WORK/page.h" | tr -d '\r')
    signed=no; ! grep -q 'name="Password"' "$WORK/page.html" && grep -qF "$TITLE" "$WORK/page.html" && signed=yes
    echo "  admin page through $be: $st, signed in and showing the folder: $signed (password field $(grep -c 'name="Password"' "$WORK/page.html"), title $(grep -cF "$TITLE" "$WORK/page.html"), logout $(grep -c 'user/logout' "$WORK/page.html"), <title> $(tr -d '\n' < "$WORK/page.html" | sed -n 's:.*<title>\([^<]*\)</title>.*:\1:p' | head -c 120))"
    [ "$signed" = yes ] && logged=$((logged + 1))
done
check "the session holds on both web nodes, which show the folder published on web1 (4 of 4 pages)" "[ $logged -eq 4 ] && [ \$(sort -u '$WORK/admin-backends' | wc -l) -eq 2 ]"
check "the sessions are in Valkey on the cache node" "on st1 'valkey-cli -h 10.88.0.5 --scan --pattern \"exp_cw_sess_*\"' | grep -q ."
check "Valkey listens on the private address" "on st1 'ss -ltn' | grep -q '10.88.0.5:6379'"
check "cronjobs run on web1 only" "! on web2 'systemctl list-timers --all' | grep -q exp-"

set +e
$X cluster apply --installer-sh="$WWW/installer.sh" > "$WORK/apply2.log" 2>&1
rc2=$?
set -e
check "a second apply passes" "[ $rc2 -eq 0 ] && grep -q '^PASS' '$WORK/apply2.log'"
$X cluster status
if [ "$fails" -ne 0 ]; then
    # the variables below are expanded on the node, not here
    # shellcheck disable=SC2016
    for n in web1 web2; do
        echo "--- $n logs (diagnostics)"
        on "$n" 'findmnt /mnt/exp-share; ls -la /mnt/exp-share /mnt/exp-share/dfs 2>&1 | head -12; grep -h MountPointPath /var/www/exponential/settings/override/file.ini.append.php; systemctl show -p User,PrivateTmp,ProtectSystem "$(ls /etc/systemd/system | grep -- -fpm.service | head -1)"' 2>&1 || true
        on "$n" 'cd /var/www/exponential/var/log && for f in error.log debug.log warning.log php-fpm.log apache-error.log; do [ -f "$f" ] && { echo "== $f"; tail -n 25 "$f"; }; done' 2>&1 | cut -c1-400 || true
    done
fi
[ "$fails" -eq 0 ] && [ "$rc" -eq 0 ] || { tail -40 "$WORK/apply2.log" 2>/dev/null; echo "FAIL: $fails check(s), apply exit $rc"; exit 1; }
echo 'PASS: cluster web: rollback of a failed phase across nodes, 2 web nodes behind HAProxy, publish on one seen on the other, DFS on NFS, sessions in Valkey'
