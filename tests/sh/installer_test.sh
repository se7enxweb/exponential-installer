#!/bin/sh
# installer.sh against the fixture server: tampered manifest, wrong key, tampered phar, expired manifest.
# Each must stop with exit 3, install nothing, and report the failure (always sent, minimal).
#   SHELL_UNDER_TEST=dash tests/sh/installer_test.sh   (the fixture server of build/www must run)
set -u
SH=${SHELL_UNDER_TEST:-sh}
ROOT=$(cd "$(dirname "$0")/../.." && pwd)
WWW="$ROOT/build/www"
WORK=$(mktemp -d)
fails=0
pass() { printf 'ok   %s\n' "$1"; }
fail() { printf 'FAIL %s\n' "$1"; fails=$((fails + 1)); }

run_installer() {
    EXP_INSTALL_HOME="$WORK/home-$1" HOME="$WORK/h" $SH "$WWW/installer.sh" --plan --plain >"$WORK/$1.log" 2>&1
}

# 0. the good path: plan only
if run_installer good && grep -q 'PASS' "$WORK/good.log"; then pass "$SH: good manifest plans"; else fail "$SH: good manifest"; cat "$WORK/good.log"; fi

# 1. tampered manifest
cp "$WWW/manifest-stable.json" "$WORK/manifest.bak"
sed 's/"version"/"versioN"/' "$WORK/manifest.bak" >"$WWW/manifest-stable.json"
: >"$WWW/reports.log"
run_installer tamper; rc=$?
cp "$WORK/manifest.bak" "$WWW/manifest-stable.json"
if [ "$rc" = 3 ] && grep -q '"check":"signature"' "$WWW/reports.log" && [ ! -f "$WORK/home-tamper/bin/exp-install.phar" ]; then pass "$SH: tampered manifest refused and reported"; else fail "$SH: tampered manifest (exit $rc)"; cat "$WORK/tamper.log"; fi

# 2. tampered launcher
for PHAR in "$WWW"/dl/exp-install-*.phar; do break; done
cp "$PHAR" "$WORK/phar.bak"
printf 'x' >>"$PHAR"
: >"$WWW/reports.log"
run_installer phar; rc=$?
cp "$WORK/phar.bak" "$PHAR"
if [ "$rc" = 3 ] && grep -q '"object":"launcher"' "$WWW/reports.log"; then pass "$SH: tampered launcher refused and reported"; else fail "$SH: tampered launcher (exit $rc)"; cat "$WORK/phar.log"; fi

# 3. a manifest signed by another key
cp "$WWW/manifest-stable.json.minisig" "$WORK/sig.bak"
cp "$WWW/manifest-beta.json.minisig" "$WWW/manifest-stable.json.minisig"
run_installer chan; rc=$?
cp "$WORK/sig.bak" "$WWW/manifest-stable.json.minisig"
if [ "$rc" = 3 ]; then pass "$SH: signature of another channel refused"; else fail "$SH: cross-channel signature (exit $rc)"; fi

# 4. reports carry nothing personal
if grep -qiE 'home|/root|user|"ip"' "$WWW/reports.log"; then fail "$SH: report holds personal data"; else pass "$SH: reports hold no personal data"; fi

# 5. temp cleanup on a host that refuses rm (a guard wrapper), and one that refuses rm and find
mkdir -p "$WORK/guard-rm" "$WORK/guard-all" "$WORK/tmp-rm" "$WORK/tmp-all"
for g in "$WORK/guard-rm/rm" "$WORK/guard-all/rm" "$WORK/guard-all/find"; do
    # a guard script like the ones some hosts put in front of rm: it refuses and says so
    cat >"$g" <<'GUARD'
#!/bin/sh
echo "guardrails: \"$(basename "$0")\" is refused for an interactive shell" >&2
exit 1
GUARD
    chmod 755 "$g"
done
TMPDIR="$WORK/tmp-rm" PATH="$WORK/guard-rm:$PATH" run_installer guardrm; rc=$?
if [ "$rc" = 0 ] && [ -z "$(ls -A "$WORK/tmp-rm")" ] && ! grep -q 'refused' "$WORK/guardrm.log"; then pass "$SH: temp folder removed although rm is refused"; else fail "$SH: cleanup with rm refused (exit $rc)"; ls -la "$WORK/tmp-rm"; tail -3 "$WORK/guardrm.log"; fi
TMPDIR="$WORK/tmp-all" PATH="$WORK/guard-all:$PATH" run_installer guardall; rc=$?
left=$(ls -A "$WORK/tmp-all")
if [ "$rc" = 0 ] && ! grep -q 'refused' "$WORK/guardall.log" && { [ -z "$left" ] || grep -q "temporary files are left in $WORK/tmp-all/$left (safe to remove)" "$WORK/guardall.log"; }; then
    pass "$SH: rm and find refused: one calm line names the temp folder"
else
    fail "$SH: cleanup with rm and find refused (exit $rc)"; tail -3 "$WORK/guardall.log"
fi

# 6. nothing silent after the download: the manifest check and the launcher's start announce themselves (plain)
if grep -q 'exp-install: ok checking the signed manifest in [0-9]*s' "$WORK/good.log" && grep -q 'exp-install: ok starting exp-install (checking this host) in [0-9]*s' "$WORK/good.log" \
    && [ "$(grep -n -e '^exp-install: ok starting exp-install' -e '^Exponential Installer' "$WORK/good.log" | head -1 | cut -d: -f2-)" != 'Exponential Installer' ]; then
    pass "$SH: plain: the steps after the download say ok"
else
    fail "$SH: plain ok lines"; head -12 "$WORK/good.log"
fi

# 7. plain, a slow step: one "still working" line every 10 s (a PHP that takes 11 s to check the manifest)
REALPHP=$(command -v php)
cat >"$WORK/slowphp" <<SLOW
#!/bin/sh
case "\${1:-}" in */verify.php) sleep 11 ;; esac
exec "$REALPHP" "\$@"
SLOW
chmod 755 "$WORK/slowphp"
EXP_INSTALL_PHP_BINARY="$WORK/slowphp" run_installer slow; rc=$?
if [ "$rc" = 0 ] && [ "$(grep -c 'exp-install: still working: checking the signed manifest (1[0-9]s)' "$WORK/slow.log")" = 1 ]; then
    pass "$SH: plain: a slow step says it is still working"
else
    fail "$SH: plain still-working line (exit $rc)"; head -8 "$WORK/slow.log"
fi

# 8. on a terminal: every closing line clears the rest of the line (no "ETA 0s" left behind), the launcher's start
#    has a spinner, and no spinner frame follows the launcher's own output
if script -qec true /dev/null >/dev/null 2>&1; then
    EXP_INSTALL_HOME="$WORK/home-tty" HOME="$WORK/h" TERM=xterm script -qec "$SH $WWW/installer.sh --plan --prompts" /dev/null >"$WORK/tty.log" 2>&1 </dev/null
    esc=$(printf '\033')
    cr=$(printf '\r')
    if grep -q "${cr}${esc}\[K${esc}\[32mok${esc}\[0m exp-install" "$WORK/tty.log" \
        && grep -q "${cr}${esc}\[K${esc}\[32mok${esc}\[0m starting exp-install (checking this host) in" "$WORK/tty.log" \
        && ! grep -q "${cr}${esc}\[32mok" "$WORK/tty.log" \
        && ! sed -n '/Exponential Installer/,$p' "$WORK/tty.log" | grep -q 'checking this host)  [0-9]'; then
        pass "$SH: terminal: ok lines clear to the end, spinner hands over to the launcher"
    else
        fail "$SH: terminal progress lines"; tr '\r' '\n' <"$WORK/tty.log" | head -20 | cat -v
    fi
else
    pass "$SH: terminal check skipped (no script(1))"
fi

# 9. no silent gap on a terminal: a slow host (uname, the PHP that checks the manifest and sha256sum each take 3 s)
#    must still show something at least every 2 s from the first line until the launcher's own first line
if script -qec true /dev/null >/dev/null 2>&1 && script --help 2>&1 | grep -q -- '--log-timing'; then
    mkdir -p "$WORK/slowbin"
    for c in uname sha256sum; do
        real=$(command -v "$c")
        printf '#!/bin/sh\nsleep 3\nexec %s "$@"\n' "$real" >"$WORK/slowbin/$c"
        chmod 755 "$WORK/slowbin/$c"
    done
    cat >"$WORK/slowphp3" <<SLOW
#!/bin/sh
case "\${1:-}" in */verify.php) sleep 3 ;; esac
exec "$REALPHP" "\$@"
SLOW
    chmod 755 "$WORK/slowphp3"
    PATH="$WORK/slowbin:$PATH" EXP_INSTALL_PHP_BINARY="$WORK/slowphp3" EXP_INSTALL_HOME="$WORK/home-gaps" HOME="$WORK/h" TERM=xterm \
        script -q --log-timing "$WORK/gaps.tim" --log-out "$WORK/gaps.out" -ec "$SH $WWW/installer.sh --plan --prompts" >/dev/null 2>&1 </dev/null
    # the timing file: <delay before the chunk> <bytes>; the longest delay before the launcher's first line counts
    upto=$(awk 'BEGIN { RS = "\n" } /Exponential Installer/ { print NR; exit }' "$WORK/gaps.out")
    gap=$(awk '{ if ($1 > m) m = $1 } END { printf "%.1f", m }' "$WORK/gaps.tim")
    head=$(grep -c . "$WORK/gaps.tim")
    if [ -n "$upto" ] && [ "$head" -gt 0 ] && awk -v m="$gap" 'BEGIN { exit !(m <= 2.0) }' \
        && grep -q 'checking this system' "$WORK/gaps.out" && grep -q 'checking the launcher' "$WORK/gaps.out"; then
        pass "$SH: terminal: no gap over 2 s on a slow host (longest ${gap}s)"
    else
        fail "$SH: terminal: a silent gap of ${gap}s"; tr '\r' '\n' <"$WORK/gaps.out" | cat -v | head -30
    fi
else
    pass "$SH: gap check skipped (no script(1) with --log-timing)"
fi

# 10. the spinner is its own process, never a subshell: a subshell inherits the EXIT trap, and one killed at once
#     ran cleanup() and took the temporary folder from the main script (0.0.0.10: nothing after the manifest check)
# shellcheck disable=SC2016 # the literal text of installer.sh
if grep -q 'sh -c "$EXP_ACT_LOOP"' "$WWW/installer.sh" && ! grep -q '^    ) &$' "$WWW/installer.sh"; then
    pass "$SH: the spinner runs as its own process"
else
    fail "$SH: the spinner is a subshell again"
fi
for n in 1 2 3; do
    EXP_INSTALL_HOME="$WORK/home-race$n" HOME="$WORK/h" $SH "$WWW/installer.sh" --bootstrap --plain >"$WORK/race$n.log" 2>&1 || { fail "$SH: fresh bootstrap $n (exit $?)"; tail -3 "$WORK/race$n.log"; continue; }
    if grep -q 'installed ' "$WORK/race$n.log"; then
        pass "$SH: fresh bootstrap $n keeps its temporary folder until the end"
    else
        fail "$SH: fresh bootstrap $n"; tail -3 "$WORK/race$n.log"
    fi
done

echo "$fails failure(s)"
[ "$fails" = 0 ]
