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

echo "$fails failure(s)"
[ "$fails" = 0 ]
