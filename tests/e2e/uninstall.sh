#!/bin/sh
# Install, then uninstall, in a fresh container: afterwards the host must be as before the install (installed
# packages and files compared; only the installer's journals stay, as documented). A second round checks
# --keep-data: the archive holds var/storage (the SQLite database).
#   tests/e2e/uninstall.sh <image> [base-url] [extra installer args]
# EXP_E2E_PATH: the install folder (default /root/exponential; /srv/exponential for a web server stack, whose user
# cannot read /root). EXP_E2E_STATIC=<path>: a static file that must answer 200 (served by the web server itself).
set -eu
IMAGE=$1
BASE=${2:-http://127.0.0.1:8099}
shift 2 2>/dev/null || shift $#
# EXP_E2E_ENGINE: the container engine (default podman, else docker). A web server stack binds port 80 on the host
# network, which a rootless engine may not: the stack jobs use docker.
ENGINE=${EXP_E2E_ENGINE:-$(command -v podman || command -v docker)}
P=${EXP_E2E_PATH:-/root/exponential}
PORT=${EXP_E2E_PORT:-8087}
STATIC=${EXP_E2E_STATIC:-}
# The packages already in the image are brought up to date before the "before" snapshot: an image older than its
# archive would otherwise see a package such as perl-base upgraded as a dependency of what the installer adds, which
# no uninstall can (or should) take back, and the comparison would report it as a leftover.
case "$IMAGE" in
    *rocky*|*alma*|*fedora*) PREP='dnf install -y -q --allowerasing curl ca-certificates findutils procps-ng diffutils systemd >/dev/null 2>&1' ;;
    *) PREP='apt-get update -qq >/dev/null && DEBIAN_FRONTEND=noninteractive apt-get upgrade -y -qq >/dev/null && DEBIAN_FRONTEND=noninteractive apt-get install -y -qq curl ca-certificates procps >/dev/null' ;;
esac
LOG=$(mktemp)
# what is compared: every file outside the volatile places (proc, sys, dev, run, tmp, caches of apt) and outside the
# journals, which stay as the record of what was done. The function is defined inside the container (single quotes).
# shellcheck disable=SC2016
SNAP='snap() { { dpkg-query -W -f="\${Package} \${Version}\n" 2>/dev/null || rpm -qa 2>/dev/null; } | sort > /root/pkgs.$1; find / -xdev \( -path /proc -o -path /sys -o -path /dev -o -path /run -o -path /tmp -o -path /var/tmp -o -path /var/cache -o -path /var/lib/apt -o -path /var/lib/dpkg -o -path /var/lib/rpm -o -path /var/lib/dnf -o -path /var/log -o -path /var/log -o -path /root/install.log -o -path /root/install2.log -o -path /root/pkgs.before -o -path /root/files.before -o -path /root/pkgs.after -o -path /root/files.after -o -path /root/.cache -o -path /root/.local/share -o -path /var/lib/systemd \) -prune -o -print | sort > /root/files.$1; }'
"$ENGINE" run --rm --network host -e EXP_INSTALL_TELEMETRY=0 "$IMAGE" sh -c "
set -e
$PREP
$SNAP
cd /root && snap before
curl -fsSL $BASE/installer.sh | sh -s -- --yes --quickstart --plain --path=$P --port=$PORT $* > /root/install.log 2>&1 || { cat /root/install.log; tail -30 $P/var/log/*.log 2>/dev/null; exit 1; }
grep -q '^PASS' /root/install.log
grep -E 'web stack|serve' /root/install.log | head -4
if [ -n '$STATIC' ]; then echo \"static file: \$(curl -s -o /dev/null -w '%{http_code}' http://localhost:$PORT$STATIC)\"; fi
echo '--- report'
/root/.exp-install/bin/exp-install report --path=$P | head -40
echo '--- status'
/root/.exp-install/bin/exp-install status --path=$P --plain || true
echo '--- uninstall (dry run first)'
curl -fsSL $BASE/installer.sh | sh -s -- --uninstall --dry-run --path=$P --plain
test -d $P
curl -fsSL $BASE/installer.sh | sh -s -- --uninstall --yes --path=$P --plain
cd /root && snap after
echo '--- package changes'; diff /root/pkgs.before /root/pkgs.after && echo none
echo '--- file changes'; diff /root/files.before /root/files.after && echo none
echo '--- keep-data round'
curl -fsSL $BASE/installer.sh | sh -s -- --yes --quickstart --plain --path=$P --port=$PORT $* > /root/install2.log 2>&1 || { tail -20 /root/install2.log; exit 1; }
curl -fsSL $BASE/installer.sh | sh -s -- --uninstall --yes --keep-data --path=$P --plain
test ! -d $P
ls $P-data-*.tar.gz
tar -tzf $P-data-*.tar.gz | grep -q 'var/storage/' && echo 'keep-data: var/storage archived'
" 2>&1 | tee "$LOG"
sed -n '/--- package changes/,/--- file changes/p' "$LOG" | grep -q '^none' || { echo "FAIL: $IMAGE: packages differ after uninstall"; exit 1; }
sed -n '/--- file changes/,/--- keep-data round/p' "$LOG" | grep -q '^none' || { echo "FAIL: $IMAGE: files differ after uninstall"; exit 1; }
grep -q 'keep-data: var/storage archived' "$LOG" || { echo "FAIL: $IMAGE: --keep-data kept no archive"; exit 1; }
if [ -n "$STATIC" ] && ! grep -q 'static file: 200' "$LOG"; then echo "FAIL: $IMAGE: $STATIC is not served"; exit 1; fi
echo "PASS: $IMAGE: install, report, status, uninstall back to the state before, --keep-data"
