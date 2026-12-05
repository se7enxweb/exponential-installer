#!/bin/sh
# One end-to-end install in a fresh container: installer.sh -> PHP (system or static) -> phar -> quickstart,
# then the front page must answer 200 and the administrator login must work (the recipe's own last steps).
#   tests/e2e/container.sh <image> [base-url] [extra installer args]
# The fixture server (tests/e2e/router.php) must listen on the host; the container shares the host network.
set -eu
IMAGE=$1
BASE=${2:-http://127.0.0.1:8099}
shift 2 2>/dev/null || shift $#
ENGINE=$(command -v podman || command -v docker)
# EXP_E2E_SYSTEM_PHP=8.1 installs the distribution's own PHP of that version first (Ubuntu/Debian package names),
# so the installer uses it instead of the static build: the low end of a version's PHP range
SYSPHP=${EXP_E2E_SYSTEM_PHP:-}
# EXP_E2E_PORT: the site's port (default 8087); the container shares the host's network
PORT=${EXP_E2E_PORT:-8087}
case "$IMAGE" in
    *ubuntu*|*debian*) if [ -n "$SYSPHP" ]; then
        PKGS=""
        for e in cli intl xsl mbstring sqlite3 gd xml curl zip; do PKGS="$PKGS php$SYSPHP-$e"; done
        PREP="apt-get update -qq >/dev/null && DEBIAN_FRONTEND=noninteractive apt-get install -y -qq curl ca-certificates unzip $PKGS >/dev/null"
    else
        PREP='apt-get update -qq >/dev/null && DEBIAN_FRONTEND=noninteractive apt-get install -y -qq curl ca-certificates >/dev/null'
    fi ;;
    *alpine*) PREP='apk add --no-cache curl ca-certificates >/dev/null' ;;
    *rocky*|*alma*|*fedora*) PREP='(dnf install -y -q --allowerasing curl ca-certificates >/dev/null 2>&1 || true)' ;;
    *) PREP=true ;;
esac
# EXP_E2E_MYSQL=1: a MariaDB server in the container (for versions without SQLite, such as 6.0.0); the installer
# runs as root, so the database user root over the socket needs no password
if [ -n "${EXP_E2E_MYSQL:-}" ]; then
    case "$IMAGE" in
        *ubuntu*|*debian*) PREP="$PREP && DEBIAN_FRONTEND=noninteractive apt-get install -y -qq mariadb-server ${SYSPHP:+php$SYSPHP-mysql} >/dev/null && (mysqld_safe --skip-networking >/dev/null 2>&1 &) && for i in 1 2 3 4 5 6 7 8 9 10 11 12 13 14 15; do mysqladmin ping >/dev/null 2>&1 && break; sleep 1; done" ;;
    esac
fi
START=$(date +%s)
LOG=$(mktemp)
# the second command proves the site still answers after the installer exited (the server outlives it)
"$ENGINE" run --rm --network host -e EXP_INSTALL_TELEMETRY=0 "$IMAGE" sh -c "$PREP && cd /root && { curl -fsSL $BASE/installer.sh | sh -s -- --yes --quickstart --plain --port=$PORT $* || { echo '--- the site error log'; tail -40 /root/exponential/var/log/error.log 2>/dev/null; tail -20 /root/exponential/var/log/php-server.log 2>/dev/null; exit 1; }; } && sleep 2 && curl -fsS -o /dev/null -w 'front page after exit: %{http_code}\n' http://localhost:$PORT/site/" | tee "$LOG"
END=$(date +%s)
grep -q '^PASS' "$LOG" || { echo "FAIL: $IMAGE: the installer did not end in PASS"; exit 1; }
grep -q '^\[ok\] login' "$LOG" || { echo "FAIL: $IMAGE: no administrator login"; exit 1; }
grep -q 'front page after exit: 200' "$LOG" || { echo "FAIL: $IMAGE: the site stopped with the installer"; exit 1; }
if [ -n "$SYSPHP" ] && ! grep -q "PHP $SYSPHP" "$LOG"; then
    echo "FAIL: $IMAGE: the install did not use the system PHP $SYSPHP"
    exit 1
fi
SECONDS_INSTALL=$(sed -n 's/^  Time  *\([0-9]*\).*/\1/p' "$LOG" | tail -1)
if [ -n "${MAX_SECONDS:-}" ] && [ "${SECONDS_INSTALL:-9999}" -gt "$MAX_SECONDS" ]; then
    echo "FAIL: $IMAGE: the install took ${SECONDS_INSTALL} s, over ${MAX_SECONDS} s"
    exit 1
fi
echo "PASS: $IMAGE quickstart: install ${SECONDS_INSTALL} s, all with container setup $((END - START)) s"
