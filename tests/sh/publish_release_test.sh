#!/bin/sh
# bin/publish-release purge and deploy-extension. purge: the Cloudflare purge a release runs after publish (and
# before verify) through `xsh network:cloudflare:purge`; a stand-in xsh records its arguments, nothing reaches
# Cloudflare. deploy-extension: the server extension copied into a stand-in install.
#   sh tests/sh/publish_release_test.sh
set -u
ROOT=$(cd "$(dirname "$0")/../.." && pwd)
WORK=$(mktemp -d)
fails=0
pass() { printf 'ok   %s\n' "$1"; }
fail() { printf 'FAIL %s\n' "$1"; fails=$((fails + 1)); }

mkdir -p "$WORK/bin"
cat >"$WORK/bin/xsh" <<'XSH'
#!/bin/sh
printf '%s\n' "$*" >>"$XSH_LOG"
XSH
printf '#!/bin/sh\nexit 0\n' >"$WORK/bin/logger"
cat >"$WORK/bin/enterngx" <<'NGX'
#!/bin/sh
printf 'enterngx %s\n' "$*" >>"$XSH_LOG"
NGX
chmod +x "$WORK/bin/enterngx"
printf '#!/bin/sh\nexit 0\n' >"$WORK/bin/sleep"
chmod +x "$WORK/bin/xsh" "$WORK/bin/logger" "$WORK/bin/sleep"
export XSH_LOG="$WORK/xsh.log"

run() { : >"$XSH_LOG"; PATH="$WORK/bin:$PATH" sh "$ROOT/bin/publish-release" purge 0.0.0.0 "$@" >"$WORK/out.log" 2>&1; }

# 1. the default purges every unversioned address of the release host, only when it is configured
if run && grep -q -- '--if-configured' "$XSH_LOG" && grep -q 'network:cloudflare:purge' "$XSH_LOG" \
    && grep -q ' install.exponential.earth /installer.sh /install.ps1 /installer.bat /minisign.pub /manifest- /recipes/ /api/v1/manifest /api/v1/recipes/ /expinstaller/script/$' "$XSH_LOG" \
    && ! grep -q -- '--dry-run' "$XSH_LOG"; then pass "default purges the release's addresses"; else fail "default purge"; cat "$WORK/out.log" "$XSH_LOG"; fi

# 1b. the node's own front cache first: the module's script routes, without enterngx's own hooks
if grep -q '^enterngx purge install.exponential.earth /expinstaller/script/ps1 --no-hooks$' "$XSH_LOG" \
    && [ "$(grep -n '^enterngx' "$XSH_LOG" | tail -1 | cut -d: -f1)" -lt "$(grep -n 'network:cloudflare:purge' "$XSH_LOG" | cut -d: -f1)" ]; then
    pass "the front cache is purged before Cloudflare"; else fail "front cache purge"; cat "$XSH_LOG"; fi

# 2. never the immutable, versioned dl/
if ! grep -q '/dl/' "$XSH_LOG"; then pass "dl/ is never purged"; else fail "dl/ purged"; fi

# 3. --purge=dry-run shows the request only
if run --purge=dry-run && grep -q -- '--dry-run' "$XSH_LOG"; then pass "--purge=dry-run passes --dry-run"; else fail "--purge=dry-run"; cat "$WORK/out.log"; fi

# 4. --no-purge / --purge=none / EXP_RELEASE_PURGE=none: no call (an install without Cloudflare)
if run --no-purge && [ ! -s "$XSH_LOG" ] && grep -q '^SKIP' "$WORK/out.log"; then pass "--no-purge skips"; else fail "--no-purge"; fi
if EXP_RELEASE_PURGE=none run && [ ! -s "$XSH_LOG" ]; then pass "EXP_RELEASE_PURGE=none skips"; else fail "EXP_RELEASE_PURGE=none"; fi

# 5. another base: that host is purged (and only if it is configured)
if run --base=https://install.example.org/ && grep -q ' install.example.org /installer.sh' "$XSH_LOG"; then pass "--base names the host"; else fail "--base host"; cat "$XSH_LOG"; fi

# 6. a wrong value is refused
if ! run --purge=maybe && grep -q '^FAIL' "$WORK/out.log"; then pass "--purge=maybe refused"; else fail "--purge=maybe accepted"; fi

# 7. a failing purge fails the step
printf '#!/bin/sh\nexit 1\n' >"$WORK/bin/xsh"
if ! run && grep -q 'FAIL: the Cloudflare purge' "$WORK/out.log"; then pass "a failed purge fails"; else fail "a failed purge passed"; fi

# 8. deploy-extension: the server extension into an install, its caches cleared one id at a time, the version checked
V=$(sed -n 's/.*<version>\(.*\)<\/version>.*/\1/p' "$ROOT/server/expinstaller/extension.xml")
SITE="$WORK/site"
mkdir -p "$SITE/extension" "$SITE/bin/php"
cat >"$SITE/bin/php/ezcache.php" <<'PHP'
<?php file_put_contents(__DIR__ . '/../../cleared.log', implode(' ', array_slice($argv, 1)) . "\n", FILE_APPEND);
PHP
if EXP_NODES_CONF="$WORK/none.conf" PATH="$WORK/bin:$PATH" sh "$ROOT/bin/publish-release" deploy-extension "$V" --site="$SITE" >"$WORK/out.log" 2>&1 && cmp -s "$SITE/extension/expinstaller/ezinfo.php" "$ROOT/server/expinstaller/ezinfo.php" \
    && [ "$(cut -d' ' -f1 "$SITE/cleared.log" | tr '\n' ' ')" = "--clear-tag=ini --clear-id=template-override --clear-id=template-block --clear-id=content " ]; then
    pass "deploy-extension copies the extension and clears its caches"; else fail "deploy-extension"; cat "$WORK/out.log"; fi
# the load gate: a node under its limit goes on at once (no nodes.conf, as above, is no gate)
printf '%s load=9999\n' "$(hostname -s)" >"$WORK/nodes.conf"
if EXP_NODES_CONF="$WORK/nodes.conf" PATH="$WORK/bin:$PATH" sh "$ROOT/bin/publish-release" deploy-extension "$V" --site="$SITE" >"$WORK/out.log" 2>&1 && ! grep -q WAIT "$WORK/out.log"; then
    pass "deploy-extension passes an open load gate"; else fail "deploy-extension behind an open gate"; cat "$WORK/out.log"; fi
if ! PATH="$WORK/bin:$PATH" sh "$ROOT/bin/publish-release" deploy-extension 9.9.9.9 --site="$SITE" >"$WORK/out.log" 2>&1 && grep -q 'does not say 9.9.9.9' "$WORK/out.log"; then
    pass "deploy-extension refuses a version the checkout does not carry"; else fail "deploy-extension took a wrong version"; fi

rm -r "$WORK"
echo "$fails failure(s)"
[ "$fails" = 0 ]
