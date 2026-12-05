#!/bin/sh
# exp-install server switch in a fresh container: install served by one stack, switch to another while a probe asks
# for the front page every 50 ms, then uninstall. PASS when no probe request was refused or failed, the new web server
# answers (its Server header), the report names the new stack, and the host is back to its state before.
#   tests/e2e/switch.sh <image> <from-stack> <to-stack> [base-url] [extra installer args]
# The container needs NET_ADMIN for the nftables handover; it runs on the host network, so a rootful engine
# (EXP_E2E_ENGINE, default docker) is used.
set -eu
IMAGE=$1
FROM=$2
TO=$3
BASE=${4:-http://127.0.0.1:8099}
shift 4 2>/dev/null || shift $#
ENGINE=${EXP_E2E_ENGINE:-docker}
P=/srv/exponential
PORT=${EXP_E2E_PORT:-8087}
case "$IMAGE" in
    *rocky*|*alma*|*fedora*) PREP='dnf install -y -q --allowerasing curl ca-certificates findutils procps-ng diffutils systemd nftables >/dev/null 2>&1' ;;
    *) PREP='apt-get update -qq >/dev/null && DEBIAN_FRONTEND=noninteractive apt-get install -y -qq curl ca-certificates procps nftables >/dev/null' ;;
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
# shellcheck disable=SC2016
SNAP='snap() { { dpkg-query -W -f="\${Package} \${Version}\n" 2>/dev/null || rpm -qa 2>/dev/null; } | sort > /root/pkgs.$1; find / -xdev \( -path /proc -o -path /sys -o -path /dev -o -path /run -o -path /tmp -o -path /var/tmp -o -path /var/cache -o -path /var/lib/apt -o -path /var/lib/dpkg -o -path /var/lib/rpm -o -path /var/lib/dnf -o -path /var/log -o -path /root/install.log -o -path /root/switch.log -o -path /root/probe.log -o -path /root/probe.stop -o -path /root/pkgs.before -o -path /root/files.before -o -path /root/pkgs.after -o -path /root/files.after -o -path /root/.cache -o -path /root/.local/share -o -path /var/lib/systemd \) -prune -o -print | sort > /root/files.$1; }'
# shellcheck disable=SC2016
# what a failed switch leaves to look at: the answers, Velocity's own configuration and logs
# shellcheck disable=SC2016
DIAG='diag() { echo "--- diagnostics"; for u in / /design/standard/stylesheets/core.css; do for p in '"$PORT"' 18087 18088; do echo "$p$u: $(curl -s -o /dev/null -w %{http_code} http://127.0.0.1:$p$u)"; done; done; ls -la '"$P"'/design/standard/stylesheets | head -5; cat /etc/vc/sites-enabled/* /etc/qbix/sites-enabled/* 2>/dev/null | head -40; tail -n 20 '"$P"'/var/log/velocity*.log '"$P"'/var/vc/qbix/run/*.log 2>/dev/null; }'
# shellcheck disable=SC2016
PROBE='probe() { while [ ! -e /root/probe.stop ]; do c=$(curl -s -o /dev/null -m 5 -w "%{http_code}" http://localhost:'"$PORT"'/ || true); echo "$(date +%T.%N | cut -c1-12) $c" >> /root/probe.log; sleep 0.05; done; }'
"$ENGINE" run --rm --network host --cap-add NET_ADMIN -e EXP_INSTALL_TELEMETRY=0 "$IMAGE" sh -c "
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
" 2>&1 | tee "$LOG"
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
