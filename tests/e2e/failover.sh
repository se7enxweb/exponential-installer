#!/bin/sh
# exp-install server failover in a fresh container: Apache + PHP-FPM serves the site, nginx is set up as the fallback;
# the primary is stopped and the watcher's ticks (the systemd timer's job, run by hand here: no systemd in a container)
# fail over after 3 failed checks, then fail back after 5 good ones once Apache runs again. Then uninstall, and the
# host must be as before.
#   tests/e2e/failover.sh <image> [base-url] [extra installer args]
set -eu
IMAGE=$1
BASE=${2:-http://127.0.0.1:8099}
shift 2 2>/dev/null || shift $#
ENGINE=${EXP_E2E_ENGINE:-docker}
P=/srv/exponential
PORT=${EXP_E2E_PORT:-8087}
# The packages already in the image are brought up to date before the "before" snapshot: an image older than its
# archive would otherwise see a package such as perl-base upgraded as a dependency of what the installer adds, which
# no uninstall can (or should) take back, and the comparison would report it as a leftover.
case "$IMAGE" in
    *rocky*|*alma*|*fedora*) PREP='dnf install -y -q --allowerasing curl ca-certificates findutils procps-ng diffutils systemd nftables >/dev/null 2>&1'; STOP='httpd -k stop'; START='httpd -k start' ;;
    *) PREP='apt-get update -qq >/dev/null && DEBIAN_FRONTEND=noninteractive apt-get upgrade -y -qq >/dev/null && DEBIAN_FRONTEND=noninteractive apt-get install -y -qq curl ca-certificates procps nftables >/dev/null'; STOP='apache2ctl stop'; START='apache2ctl start' ;;
esac
LOG=$(mktemp)
# shellcheck disable=SC2016
SNAP='snap() { { dpkg-query -W -f="\${Package} \${Version}\n" 2>/dev/null || rpm -qa 2>/dev/null; } | sort > /root/pkgs.$1; find / -xdev \( -path /proc -o -path /sys -o -path /dev -o -path /run -o -path /tmp -o -path /var/tmp -o -path /var/cache -o -path /var/lib/apt -o -path /var/lib/dpkg -o -path /var/lib/rpm -o -path /var/lib/dnf -o -path /var/log -o -path /root/install.log -o -path /root/pkgs.before -o -path /root/files.before -o -path /root/pkgs.after -o -path /root/files.after -o -path /root/.cache -o -path /root/.local/share -o -path /var/lib/systemd \) -prune -o -print | sort > /root/files.$1; }'
X=/root/.exp-install/bin/exp-install
"$ENGINE" run --rm --network host --cap-add NET_ADMIN -e EXP_INSTALL_TELEMETRY=0 "$IMAGE" sh -c "
set -e
$PREP
$SNAP
cd /root && snap before
# exp-install run on its own (not through installer.sh) reads the test server's manifest with the test key
export EXP_INSTALL_MANIFEST_URL=$BASE/api/v1/manifest EXP_INSTALL_PUBLIC_KEY_FILE=/root/.exp-install/minisign.pub
curl -fsSL $BASE/installer.sh | sh -s -- --yes --quickstart --plain --path=$P --port=$PORT --set=serve=apache-fpm $* > /root/install.log 2>&1 || { cat /root/install.log; exit 1; }
$X server failover enable nginx-fpm --path=$P --yes --plain 2>&1 | grep -vE '^    (start|stop|restart|status|reload) '
grep -n 'listen' /etc/nginx/nginx.conf /etc/nginx/sites-enabled/* 2>/dev/null | head -5 || true
$X server failover check --path=$P
echo \"before: \$(curl -sI http://localhost:$PORT/ | grep -i '^server:')\"
$STOP
sleep 2
for i in 1 2 3; do $X server failover check --path=$P; done
echo \"failed over: \$(curl -s -o /dev/null -w '%{http_code}' http://localhost:$PORT/) \$(curl -sI http://localhost:$PORT/ | grep -i '^server:')\"
$START
sleep 2
for i in 1 2 3 4 5; do $X server failover check --path=$P; done
echo \"failed back: \$(curl -s -o /dev/null -w '%{http_code}' http://localhost:$PORT/) \$(curl -sI http://localhost:$PORT/ | grep -i '^server:')\"
$X server failover status --path=$P
echo \"tables: \$(nft list tables | tr '\n' ' ')\"
echo '--- uninstall'
curl -fsSL $BASE/installer.sh | sh -s -- --uninstall --yes --path=$P --plain
cd /root && snap after
echo '--- package changes'; diff /root/pkgs.before /root/pkgs.after && echo none
echo '--- file changes'; diff /root/files.before /root/files.after && echo none
echo '--- end'
" 2>&1 | tee "$LOG"
grep -qiE '^failed over: (200|301|302) server: nginx' "$LOG" || { echo "FAIL: $IMAGE: the front port did not fail over to nginx"; exit 1; }
grep -qiE '^failed back: (200|301|302) server: apache' "$LOG" || { echo "FAIL: $IMAGE: the front port did not fail back to Apache"; exit 1; }
if grep -q '^tables: .*exp_switch_' "$LOG"; then echo "FAIL: $IMAGE: the redirect table is still there after failing back"; exit 1; fi
sed -n '/--- package changes/,/--- file changes/p' "$LOG" | grep -q '^none' || { echo "FAIL: $IMAGE: packages differ after uninstall"; exit 1; }
sed -n '/--- file changes/,/--- end/p' "$LOG" | grep -q '^none' || { echo "FAIL: $IMAGE: files differ after uninstall"; exit 1; }
echo "PASS: $IMAGE: failover to nginx after 3 failed checks, back to Apache after 5 good ones, uninstalled back to the state before"
