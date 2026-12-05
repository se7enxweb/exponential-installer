#!/bin/sh
# Probes one Exponential version with one PHP on this host, through the launcher's real quickstart recipe (from the
# source tree, against the local fixture server): code, install (exp:install or the setup wizard), serve, front
# page 200, administrator login. Used to fill the per-version compatibility table; CI runs the same matrix in
# containers (tests/e2e/container.sh --version=<v>).
#   tests/e2e/version-probe.sh <version> <php-binary> <port> [work-dir] [fixture-base-url]
set -u
V=$1
PHP=$2
PORT=$3
ROOT=$(cd "$(dirname "$0")/../.." && pwd)
WORK=${4:-$ROOT/build/probe}
BASE=${5:-http://127.0.0.1:18099}
DIR="$WORK/$V-$(basename "$(dirname "$(dirname "$PHP")")")-$PORT"
mkdir -p "$WORK"
LOG="$DIR.log"
START=$(date +%s)
EXP_INSTALL_MANIFEST_URL="$BASE/api/v1/manifest" EXP_INSTALL_PUBLIC_KEY_FILE="$ROOT/build/test-key/minisign.pub" \
EXP_INSTALL_TELEMETRY=0 EXP_INSTALL_NO_SYSTEMD=1 EXP_INSTALL_CACHE_DIR="$WORK/cache" COMPOSER_HOME="$WORK/composer-home" \
    "$PHP" "$ROOT/bin/exp-install" --yes --plain --quickstart --version="$V" --path="$DIR" --port="$PORT" > "$LOG" 2>&1
RC=$?
END=$(date +%s)
if [ $RC -eq 0 ] && grep -q '^\[ok\] login' "$LOG"; then
    echo "PASS: $V with $("$PHP" -r 'echo PHP_VERSION;') in $((END - START)) s ($LOG)"
else
    echo "FAIL: $V with $("$PHP" -r 'echo PHP_VERSION;') exit $RC in $((END - START)) s ($LOG)"
    tail -8 "$LOG" | sed 's/^/    /'
fi
