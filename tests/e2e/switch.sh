#!/bin/sh
# exp-install server switch in a fresh container: install served by one stack, switch to another while a probe asks
# for the front page every 50 ms, then uninstall. PASS when no probe request was refused or failed, the new web server
# answers (its Server header), the report names the new stack, and the host is back to its state before.
#   tests/e2e/switch.sh <image> <from-stack> <to-stack> [base-url] [extra installer args]
# The container needs NET_ADMIN for the nftables handover; it runs on the host network, so a rootful engine
# (EXP_E2E_ENGINE, default docker) is used. The run in the container has its own limit (EXP_E2E_STEP_TIMEOUT,
# default 25m, below the job's 40): past it, or on any failure, the logs inside the container go to the output.
set -eu
IMAGE=$1
FROM=$2
TO=$3
BASE=${4:-http://127.0.0.1:8099}
shift 4 2>/dev/null || shift $#
ENGINE=${EXP_E2E_ENGINE:-docker}
P=/srv/exponential
PORT=${EXP_E2E_PORT:-8087}
# The packages already in the image are brought up to date before the "before" snapshot: an image older than its
# archive would otherwise see a package such as perl-base upgraded as a dependency of what the installer adds, which
# no uninstall can (or should) take back, and the comparison would report it as a leftover.
case "$IMAGE" in
    *rocky*|*alma*|*fedora*) PREP='dnf install -y -q --allowerasing curl ca-certificates findutils procps-ng diffutils systemd nftables > /root/prep.log 2>&1 || { cat /root/prep.log; exit 1; }' ;;
    *) PREP='{ apt-get update -qq && DEBIAN_FRONTEND=noninteractive apt-get upgrade -y -qq && DEBIAN_FRONTEND=noninteractive apt-get install -y -qq curl ca-certificates procps nftables; } > /root/prep.log 2>&1 || { cat /root/prep.log; exit 1; }' ;;
esac
# the Server header the new stack sends (Velocity's is its brand; it is told apart by not being the old one's)
case "$TO" in
    apache-fpm) SERVER=apache ;;
    nginx-fpm) SERVER=nginx ;;
    openlitespeed) SERVER=litespeed ;;
    caddy-frankenphp) SERVER=caddy ;;
    *) SERVER='' ;;
esac
case "$FROM" in
    apache-fpm) OLD=apache ;;
    nginx-fpm) OLD=nginx ;;
    openlitespeed) OLD=litespeed ;;
    caddy-frankenphp) OLD=caddy ;;
    *) OLD=none-expected ;;
esac
LOG=$(mktemp)
NAME=exp-e2e-switch-$$
STEP_TIMEOUT=${EXP_E2E_STEP_TIMEOUT:-25m}
trap '"$ENGINE" rm -f "$NAME" >/dev/null 2>&1 || true' EXIT
# everything the run inside the container wrote, for a failure or a run past its limit: what still runs, the
# package, install and switch logs, the installer's journal, and the web server and PHP-FPM logs and status
# shellcheck disable=SC2016
INSIDE='ps -eo pid,ppid,etime,stat,args 2>/dev/null | cut -c1-240
for f in /root/prep.log /root/install.log /root/switch.log; do echo "=== $f"; tail -n 200 "$f" 2>/dev/null; done
echo "=== /root/probe.log (last 20)"; tail -n 20 /root/probe.log 2>/dev/null
for f in $(ls -t /var/log/exp-install/runs/*.jsonl 2>/dev/null | head -2); do echo "=== $f"; tail -n 80 "$f" | cut -c1-400; done
for u in httpd apache2 nginx php-fpm; do systemctl status "$u" --no-pager -l 2>/dev/null | head -30; journalctl -u "$u" --no-pager -n 60 2>/dev/null; done
for f in /var/log/httpd/error_log /var/log/apache2/error.log /var/log/nginx/error.log /var/log/php-fpm/error.log /var/log/php-fpm/www-error.log; do [ -s "$f" ] && { echo "=== $f"; tail -n 60 "$f"; }; done
echo "=== listening"; ss -ltnp 2>/dev/null || netstat -ltnp 2>/dev/null || true
echo "=== nft"; nft list ruleset 2>/dev/null | head -60
true'
dump() {
    echo "--- in-container logs ($1)"
    if [ "$("$ENGINE" inspect -f '{{.State.Running}}' "$NAME" 2>/dev/null)" = true ]; then
        "$ENGINE" exec "$NAME" sh -c "$INSIDE"
    else
        # stopped: the files are still there, the processes are not
        for f in /root/prep.log /root/install.log /root/switch.log; do
            echo "=== $f"; "$ENGINE" cp "$NAME:$f" - 2>/dev/null | tar -xO 2>/dev/null | tail -n 200
        done
    fi
    echo '--- end of in-container logs'
}
# shellcheck disable=SC2016
SNAP='snap() { { dpkg-query -W -f="\${Package} \${Version}\n" 2>/dev/null || rpm -qa 2>/dev/null; } | sort > /root/pkgs.$1; find / -xdev \( -path /proc -o -path /sys -o -path /dev -o -path /run -o -path /tmp -o -path /var/tmp -o -path /var/cache -o -path /var/lib/apt -o -path /var/lib/dpkg -o -path /var/lib/rpm -o -path /var/lib/dnf -o -path /var/log -o -path /root/install.log -o -path /root/switch.log -o -path /root/probe.log -o -path /root/probe.stop -o -path /root/pkgs.before -o -path /root/files.before -o -path /root/pkgs.after -o -path /root/files.after -o -path /root/.cache -o -path /root/.local/share -o -path /var/lib/systemd \) -prune -o -print | sort > /root/files.$1; }'
# shellcheck disable=SC2016
# what a failed switch leaves to look at: the answers, Velocity's own configuration and logs
# shellcheck disable=SC2016
DIAG='diag() { echo "--- diagnostics"; for u in / /design/standard/stylesheets/core.css; do for p in '"$PORT"' 18087 18088; do echo "$p$u: $(curl -s -o /dev/null -w %{http_code} http://127.0.0.1:$p$u)"; done; done; ls -la '"$P"'/design/standard/stylesheets | head -5; cat /etc/vc/sites-enabled/* /etc/qbix/sites-enabled/* 2>/dev/null | head -40; tail -n 20 '"$P"'/var/log/velocity*.log '"$P"'/var/vc/qbix/run/*.log 2>/dev/null; }'
# shellcheck disable=SC2016
PROBE='probe() { while [ ! -e /root/probe.stop ]; do c=$(curl -s -o /dev/null -m 5 -w "%{http_code}" http://localhost:'"$PORT"'/ || true); echo "$(date +%T.%N | cut -c1-12) $c" >> /root/probe.log; sleep 0.05; done; }'
# the client is killed at the limit; the container (its sh is PID 1 and ignores TERM) stays for the dump
{ rc=0; timeout -s KILL "$STEP_TIMEOUT" "$ENGINE" run --name "$NAME" --network host --cap-add NET_ADMIN -e EXP_INSTALL_TELEMETRY=0 "$IMAGE" sh -c "
set -e
$PREP
$SNAP
$PROBE
$DIAG
cd /root && snap before
# exp-install run on its own (not through installer.sh) reads the test server's manifest with the test key
export EXP_INSTALL_MANIFEST_URL=$BASE/api/v1/manifest EXP_INSTALL_PUBLIC_KEY_FILE=/root/.exp-install/minisign.pub
curl -fsSL $BASE/installer.sh | sh -s -- --yes --quickstart --plain --path=$P --port=$PORT --set=serve=$FROM $* > /root/install.log 2>&1 || { cat /root/install.log; exit 1; }
grep -q '^PASS' /root/install.log
echo \"installed with $FROM: \$(curl -sI http://localhost:$PORT/ | grep -i '^server:' || echo 'no Server header')\"
probe &
sleep 2
/root/.exp-install/bin/exp-install server switch $TO --set=path=$P --yes --plain > /root/switch.log 2>&1 || { cat /root/switch.log; touch /root/probe.stop; diag; exit 1; }
sleep 2
touch /root/probe.stop
wait
cat /root/switch.log | tail -25
echo \"probe: \$(wc -l < /root/probe.log) requests, codes: \$(cut -d' ' -f2 /root/probe.log | sort | uniq -c | tr '\n' ' ')\"
echo \"probe failures: \$(grep -cvE ' (200|301|302)$' /root/probe.log || true)\"
grep -vE ' (200|301|302)$' /root/probe.log | sed 's/^/  failed at /' || true
grep -h '\"switch' \$(ls -t /var/log/exp-install/runs/*.jsonl | head -1) | cut -c1-200 || true
echo \"server now: \$(curl -sI http://localhost:$PORT/design/standard/stylesheets/core.css | grep -i '^server:' || echo none)\"
echo \"static now: \$(curl -s -o /dev/null -w '%{http_code}' http://localhost:$PORT/design/standard/stylesheets/core.css)\"
/root/.exp-install/bin/exp-install report --path=$P --json | grep -o '\"engine\": *\"[a-z-]*\"'
echo \"tables: \$(nft list tables | tr '\\n' ' ')\"
echo '--- uninstall'
curl -fsSL $BASE/installer.sh | sh -s -- --uninstall --yes --path=$P --plain
cd /root && snap after
echo '--- package changes'; diff /root/pkgs.before /root/pkgs.after && echo none
echo '--- file changes'; diff /root/files.before /root/files.after && echo none
echo '--- end'
" || rc=$?; echo "container exit: $rc"; } 2>&1 | tee "$LOG"
RC=$(sed -n 's/^container exit: //p' "$LOG" | tail -1)
if [ "$RC" != 0 ]; then
    if [ "$RC" = 137 ] || [ "$RC" = 124 ]; then
        echo "FAIL: $IMAGE $FROM -> $TO: the run in the container did not finish within $STEP_TIMEOUT"
    else
        echo "FAIL: $IMAGE $FROM -> $TO: the run in the container ended with exit $RC"
    fi
    dump "exit $RC"
    exit 1
fi
grep -q '^probe failures: 0$' "$LOG" || { echo "FAIL: $IMAGE $FROM -> $TO: requests failed during the switch"; exit 1; }
if [ -n "$SERVER" ]; then
    grep -qi "^server now: server:.*$SERVER" "$LOG" || { echo "FAIL: $IMAGE: $TO does not serve the site after the switch"; exit 1; }
elif grep -qi "^server now: server:.*$OLD" "$LOG"; then
    echo "FAIL: $IMAGE: $FROM still serves the site after the switch"; exit 1
fi
grep -q '^static now: 200' "$LOG" || { echo "FAIL: $IMAGE: the static file does not answer 200 after the switch"; exit 1; }
grep -q "\"engine\": *\"$TO\"" "$LOG" || { echo "FAIL: $IMAGE: the report does not name $TO"; exit 1; }
if grep -q '^tables: .*exp_switch_' "$LOG"; then echo "FAIL: $IMAGE: the nftables redirect is still there"; exit 1; fi
sed -n '/--- package changes/,/--- file changes/p' "$LOG" | grep -q '^none' || { echo "FAIL: $IMAGE: packages differ after uninstall"; exit 1; }
sed -n '/--- file changes/,/--- end/p' "$LOG" | grep -q '^none' || { echo "FAIL: $IMAGE: files differ after uninstall"; exit 1; }
echo "PASS: $IMAGE: $FROM -> $TO without a failed request, then uninstalled back to the state before"
