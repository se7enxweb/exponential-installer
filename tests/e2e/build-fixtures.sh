#!/bin/sh
# Builds a complete test double of install.exponential.earth in build/www: a throwaway signing key, the phar,
# installer.sh, install.ps1, installer.bat, signed manifests for every channel, the recipes and (when given) local
# copies of the static PHP.
#   tests/e2e/build-fixtures.sh http://127.0.0.1:8099 [folder with php-*-cli-*.tar.gz]
set -eu
BASE=${1:-http://127.0.0.1:8099}
PHPDIR=${2:-}
ROOT=$(cd "$(dirname "$0")/../.." && pwd)
OUT="$ROOT/build/www"
KEYDIR="$ROOT/build/test-key"
mkdir -p "$OUT/dl" "$OUT/recipes"
[ -f "$KEYDIR/minisign.key" ] || php "$ROOT/bin/release" keygen --dir="$KEYDIR"
cp "$KEYDIR/minisign.pub" "$OUT/minisign.pub"
VERSION=0.1.0-e2e
# the test phar trusts the test key
php -d phar.readonly=0 "$ROOT/bin/release" phar --out="$OUT/dl/exp-install-$VERSION.phar" --version=$VERSION --pubkey="$KEYDIR/minisign.pub"
PHPBASE=""
if [ -n "$PHPDIR" ]; then
    mkdir -p "$OUT/dl/php"
    cp "$PHPDIR"/php-*-cli-*.tar.gz "$OUT/dl/php/"
    PHPBASE="$BASE/dl/php"
fi
php "$ROOT/bin/release" installer --out="$OUT/installer.sh" --base="$BASE" --pubkey="$KEYDIR/minisign.pub" --version=$VERSION ${PHPBASE:+--php-base=$PHPBASE}
php "$ROOT/bin/release" installer-ps1 --out="$OUT/install.ps1" --base="$BASE" --pubkey="$KEYDIR/minisign.pub" --version=$VERSION
cp "$OUT/install.ps1" "$OUT/dl/install-$VERSION.ps1"
# the cmd launcher, pinned to this install.ps1
php "$ROOT/bin/release" installer-bat --out="$OUT/installer.bat" --base="$BASE" --ps1="$OUT/install.ps1" --version=$VERSION
cp "$ROOT"/recipes/*.yaml "$OUT/recipes/"
BUNDLE_OPT=""
if [ -n "${EXP_E2E_BUNDLE:-}" ] && [ -f "$EXP_E2E_BUNDLE" ]; then
    cp "$EXP_E2E_BUNDLE" "$OUT/dl/"
    BUNDLE_OPT="--bundle=$OUT/dl/$(basename "$EXP_E2E_BUNDLE")"
fi
# EXP_E2E_BUNDLE_84: the bundle of the PHP 8.4 band; the manifests then list both bands (bundles)
BANDS_OPT=""
if [ -n "$BUNDLE_OPT" ] && [ -n "${EXP_E2E_BUNDLE_84:-}" ] && [ -f "$EXP_E2E_BUNDLE_84" ]; then
    cp "$EXP_E2E_BUNDLE_84" "$OUT/dl/exponential-php8.4-$(basename "$EXP_E2E_BUNDLE_84")"
    BANDS_OPT="--bundles=8.4:$OUT/dl/exponential-php8.4-$(basename "$EXP_E2E_BUNDLE_84")"
fi
for c in stable beta main; do
    php "$ROOT/bin/release" manifest --out="$OUT" --channel=$c --base="$BASE" --key="$KEYDIR/minisign.key" \
        --phar="$OUT/dl/exp-install-$VERSION.phar" --version=$VERSION ${PHPBASE:+--php-base=$PHPBASE} ${BUNDLE_OPT:+"$BUNDLE_OPT"} ${BANDS_OPT:+"$BANDS_OPT"}
done
echo "PASS: fixtures in $OUT"
