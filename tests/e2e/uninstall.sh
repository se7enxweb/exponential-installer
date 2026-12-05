#!/bin/sh
# Install, then uninstall, in a fresh container: afterwards the host must be as before the install (installed
# packages and files compared; only the installer's journals stay, as documented). A second round checks
# --keep-data: the archive holds var/storage (the SQLite database).
#   tests/e2e/uninstall.sh <image> [base-url] [extra installer args]
set -eu
IMAGE=$1
BASE=${2:-http://127.0.0.1:8099}
shift 2 2>/dev/null || shift $#
ENGINE=$(command -v podman || command -v docker)
LOG=$(mktemp)
# what is compared: every file outside the volatile places (proc, sys, dev, run, tmp, caches of apt) and outside the
# journals, which stay as the record of what was done. The function is defined inside the container (single quotes).
# shellcheck disable=SC2016
SNAP='snap() { dpkg-query -W -f="\${Package} \${Version}\n" 2>/dev/null | sort > /root/pkgs.$1; find / -xdev \( -path /proc -o -path /sys -o -path /dev -o -path /run -o -path /tmp -o -path /var/tmp -o -path /var/cache -o -path /var/lib/apt -o -path /var/lib/dpkg -o -path /var/log -o -path /root/install.log -o -path /root/install2.log -o -path /root/pkgs.before -o -path /root/files.before -o -path /root/pkgs.after -o -path /root/files.after -o -path /root/.cache -o -path /root/.local/share -o -path /var/lib/systemd \) -prune -o -print | sort > /root/files.$1; }'
"$ENGINE" run --rm --network host -e EXP_INSTALL_TELEMETRY=0 "$IMAGE" sh -c "
set -e
apt-get update -qq >/dev/null && DEBIAN_FRONTEND=noninteractive apt-get install -y -qq curl ca-certificates >/dev/null
$SNAP
cd /root && snap before
curl -fsSL $BASE/installer.sh | sh -s -- --yes --quickstart --plain $* > /root/install.log 2>&1 || { cat /root/install.log; exit 1; }
grep -q '^PASS' /root/install.log
echo '--- report'
/root/.exp-install/bin/exp-install report --path=/root/exponential | head -40
echo '--- status'
/root/.exp-install/bin/exp-install status --path=/root/exponential --plain || true
echo '--- uninstall (dry run first)'
curl -fsSL $BASE/installer.sh | sh -s -- --uninstall --dry-run --path=/root/exponential --plain
test -d /root/exponential
curl -fsSL $BASE/installer.sh | sh -s -- --uninstall --yes --path=/root/exponential --plain
cd /root && snap after
echo '--- package changes'; diff /root/pkgs.before /root/pkgs.after && echo none
echo '--- file changes'; diff /root/files.before /root/files.after && echo none
echo '--- keep-data round'
curl -fsSL $BASE/installer.sh | sh -s -- --yes --quickstart --plain $* > /root/install2.log 2>&1 || { tail -20 /root/install2.log; exit 1; }
curl -fsSL $BASE/installer.sh | sh -s -- --uninstall --yes --keep-data --path=/root/exponential --plain
test ! -d /root/exponential
ls /root/exponential-data-*.tar.gz
tar -tzf /root/exponential-data-*.tar.gz | grep -q 'var/storage/' && echo 'keep-data: var/storage archived'
" 2>&1 | tee "$LOG"
sed -n '/--- package changes/,/--- file changes/p' "$LOG" | grep -q '^none' || { echo "FAIL: $IMAGE: packages differ after uninstall"; exit 1; }
sed -n '/--- file changes/,/--- keep-data round/p' "$LOG" | grep -q '^none' || { echo "FAIL: $IMAGE: files differ after uninstall"; exit 1; }
grep -q 'keep-data: var/storage archived' "$LOG" || { echo "FAIL: $IMAGE: --keep-data kept no archive"; exit 1; }
echo "PASS: $IMAGE: install, report, status, uninstall back to the state before, --keep-data"
