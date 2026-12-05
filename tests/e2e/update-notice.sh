#!/bin/sh
# shellcheck disable=SC2016
# The update notice end to end: a fixture server whose signed manifest announces a newer exp-install.
#   tests/e2e/update-notice.sh [port]
# The real launcher (bin/exp-install) runs a cheap command against it: the notice comes once, on stderr, after the
# command's output; not again on the same day; again once the last check is 24 hours old; never with the opt-outs
# (--no-update-check, EXP_INSTALL_NO_UPDATE_CHECK=1, CI=true, --json, self-version); not for a manifest signed with
# another key; and a server that is down or never answers neither breaks nor holds up the run.
set -eu
PORT=${1:-8097}
ROOT=$(cd "$(dirname "$0")/../.." && pwd)
W="$ROOT/build/update-notice"
NEWER=99.0.0.1
FAILS=0
ok() { echo "ok: $1"; }
bad() { echo "FAIL: $1"; FAILS=$((FAILS + 1)); }

mkdir -p "$W"
for d in www www-bad config home; do
    [ -d "$W/$d" ] && find "$W/$d" -mindepth 1 -delete
    mkdir -p "$W/$d"
done
php "$ROOT/bin/release" keygen --dir="$W/key" >/dev/null 2>&1 || [ -f "$W/key/minisign.key" ]
php "$ROOT/bin/release" keygen --dir="$W/other-key" >/dev/null 2>&1 || [ -f "$W/other-key/minisign.key" ]
php "$ROOT/bin/release" manifest --out="$W/www" --channel=stable --base="http://127.0.0.1:$PORT" --key="$W/key/minisign.key" \
    --phar="$ROOT/bin/exp-install" --version=$NEWER >/dev/null
# the same manifest, signed with a key the launcher does not trust
php "$ROOT/bin/release" manifest --out="$W/www-bad" --channel=stable --base="http://127.0.0.1:$PORT" --key="$W/other-key/minisign.key" \
    --phar="$ROOT/bin/exp-install" --version=$NEWER >/dev/null
# a server that takes the connection and never answers in time
cat > "$W/slow.php" <<'PHP'
<?php
sleep(20);
http_response_code(500);
PHP

SERVER=""
stop() {
    if [ -n "$SERVER" ]; then
        kill "$SERVER" 2>/dev/null || true
        wait "$SERVER" 2>/dev/null || true
    fi
    SERVER=""
}
serve() {
    stop
    if [ "$1" = slow ]; then
        php -S "127.0.0.1:$PORT" "$W/slow.php" >"$W/server.log" 2>&1 &
    else
        EXP_E2E_WWW="$W/$1" php -S "127.0.0.1:$PORT" "$ROOT/tests/e2e/router.php" >"$W/server.log" 2>&1 &
    fi
    SERVER=$!
    i=0
    while [ $i -lt 20 ]; do
        if php -r 'exit(@fsockopen("127.0.0.1", (int) $argv[1]) ? 0 : 1);' "$PORT"; then return 0; fi
        sleep 1
        i=$((i + 1))
    done
    echo "FAIL: the fixture server on $PORT does not start"
    exit 1
}
trap stop EXIT

# the opt-out of CI is tested on its own below: this script runs in CI
unset CI || true
export HOME="$W/home" XDG_CONFIG_HOME="$W/config" EXP_INSTALL_TELEMETRY=0 \
    EXP_INSTALL_MANIFEST_URL="http://127.0.0.1:$PORT/api/v1/manifest" EXP_INSTALL_PUBLIC_KEY_FILE="$W/key/minisign.pub"
unset EXP_INSTALL_NO_UPDATE_CHECK EXP_INSTALL_OFFLINE EXP_INSTALL_CHANNEL || true
STATE="$W/config/exp-install/update-check.json"
CURRENT=$(php "$ROOT/bin/exp-install" self-version | sed 's/^exp-install //')
LINE="exp-install $NEWER is available (this is $CURRENT): run exp-install self-update"

# run NAME ARGS...: stdout to $W/NAME.out, stderr to $W/NAME.err, the exit code to $W/NAME.rc
run() {
    _n=$1
    shift
    _rc=0
    php "$ROOT/bin/exp-install" "$@" >"$W/$_n.out" 2>"$W/$_n.err" || _rc=$?
    echo "$_rc" >"$W/$_n.rc"
}
notices() { grep -c "is available (this is" "$W/$1.err" 2>/dev/null || true; }
age_state() {
    php -r '$f = $argv[1]; $s = json_decode(file_get_contents($f), true); $s["checked"] -= (int) $argv[2]; file_put_contents($f, json_encode($s));' "$STATE" "$1"
}

serve www

echo "--- the opt-outs ask nothing"
before=$(grep -c manifest "$W/www/access.log" 2>/dev/null || true)
run optout-option channel --no-update-check
run optout-json channel --json
run optout-self-version self-version
EXP_INSTALL_NO_UPDATE_CHECK=1 run optout-env channel
CI=true run optout-ci channel
for n in optout-option optout-json optout-self-version optout-env optout-ci; do
    if [ "$(cat "$W/$n.rc")" = 0 ] && [ "$(notices "$n")" = 0 ]; then ok "$n: exit 0, no notice"; else bad "$n: exit 0, no notice (exit $(cat "$W/$n.rc"), $(notices "$n") notices)"; fi
done
after=$(grep -c manifest "$W/www/access.log" 2>/dev/null || true)
if [ "$before" = "$after" ] && [ ! -f "$STATE" ]; then ok "the opt-outs did not ask the server and wrote no state"; else bad "the opt-outs did not ask the server and wrote no state ($before -> $after requests)"; fi

echo "--- day 1: one notice, on stderr, after the output"
run day1 channel
if [ "$(cat "$W/day1.out")" = stable ]; then ok "stdout is the command's own output"; else bad "stdout is the command's own output: $(cat "$W/day1.out")"; fi
if [ "$(notices day1)" = 1 ] && grep -qxF "$LINE" "$W/day1.err"; then ok "exactly one notice: $LINE"; else bad "exactly one notice; stderr was: $(cat "$W/day1.err")"; fi
if [ "$(cat "$W/day1.rc")" = 0 ]; then ok "exit 0"; else bad "exit 0 (got $(cat "$W/day1.rc"))"; fi
if grep -q '"latest":"'"$NEWER"'"' "$STATE"; then ok "the state file keeps the check"; else bad "the state file keeps the check: $(cat "$STATE" 2>/dev/null)"; fi

echo "--- the same day: no notice, no request"
before=$(grep -c manifest "$W/www/access.log")
run day1b channel
run day1c channel
after=$(grep -c manifest "$W/www/access.log")
if [ "$(notices day1b)" = 0 ] && [ "$(notices day1c)" = 0 ] && [ "$before" = "$after" ]; then ok "two more runs, no notice, the server not asked"; else bad "two more runs, no notice, the server not asked ($(notices day1b)+$(notices day1c) notices, $before -> $after requests)"; fi
age_state 86000
run day1d channel
if [ "$(notices day1d)" = 0 ]; then ok "23 h 53 min later: still no notice"; else bad "23 h 53 min later: still no notice"; fi

echo "--- the next day: the notice once more"
age_state 400
run day2 channel
run day2b channel
if [ "$(notices day2)" = 1 ] && [ "$(notices day2b)" = 0 ]; then ok "24 hours on: one notice, then quiet again"; else bad "24 hours on: one notice, then quiet again ($(notices day2), $(notices day2b))"; fi

echo "--- a manifest signed with another key is ignored"
serve www-bad
age_state 86400
run badsig channel
if [ "$(notices badsig)" = 0 ] && [ "$(cat "$W/badsig.rc")" = 0 ] && [ ! -s "$W/badsig.err" ]; then ok "no notice, nothing on stderr, exit 0"; else bad "no notice, nothing on stderr, exit 0: $(cat "$W/badsig.err")"; fi

echo "--- a server that never answers: silent, about 3 s at most"
serve slow
age_state 86400
start=$(date +%s)
run slow channel
took=$(($(date +%s) - start))
if [ "$(notices slow)" = 0 ] && [ "$(cat "$W/slow.rc")" = 0 ] && [ ! -s "$W/slow.err" ]; then ok "no notice, nothing on stderr, exit 0"; else bad "no notice, nothing on stderr, exit 0: $(cat "$W/slow.err")"; fi
if [ "$took" -le 6 ]; then ok "the run took ${took} s"; else bad "the run took ${took} s (more than the check's budget allows)"; fi

echo "--- offline (nothing listens): silent"
stop
age_state 86400
run offline channel
if [ "$(notices offline)" = 0 ] && [ "$(cat "$W/offline.rc")" = 0 ] && [ ! -s "$W/offline.err" ]; then ok "no notice, nothing on stderr, exit 0"; else bad "no notice, nothing on stderr, exit 0: $(cat "$W/offline.err")"; fi

if [ "$FAILS" != 0 ]; then
    echo "FAIL: $FAILS check(s) of the update notice failed"
    exit 1
fi
echo "PASS: the update notice: once a day, on stderr, the opt-outs, a bad signature, a silent server, offline"
