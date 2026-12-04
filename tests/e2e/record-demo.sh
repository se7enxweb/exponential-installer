#!/bin/sh
# Records the full-screen demo (exp-install demo) as an asciicast v2 file, without asciinema:
#   tests/e2e/record-demo.sh build/demo.cast
set -eu
OUT=${1:-build/demo.cast}
ROOT=$(cd "$(dirname "$0")/../.." && pwd)
WORK=$(mktemp -d)
COLS=120
ROWS=36
# keys: let the countdown run out (quickstart), then "n" to the telemetry question, then Enter to close
( sleep 12; printf 'n'; sleep 3; printf '\r' ) | script -q -e -T "$WORK/timing" -c "stty cols $COLS rows $ROWS; COLORTERM=truecolor TERM=xterm-256color LANG=C.UTF-8 COLUMNS=$COLS LINES=$ROWS php $ROOT/bin/exp-install demo" "$WORK/typescript" >/dev/null
php "$ROOT/tests/e2e/typescript2cast.php" "$WORK/timing" "$WORK/typescript" $COLS $ROWS >"$OUT"
echo "PASS: $OUT ($(wc -l <"$OUT") frames)"
