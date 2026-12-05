#!/bin/sh
# Runs inside the container of server-in-container.sh, after the quickstart.
set -eu
SITE=/root/exponential
for PHP in /root/.exp-install/php/*/php; do break; done
URL=http://localhost:8087/site
fails=0
check() { if eval "$2"; then echo "ok   $1"; else echo "FAIL $1"; fails=$((fails + 1)); fi; }

cp -R /src/expinstaller "$SITE/extension/expinstaller"
mkdir -p "$SITE/var/expinstaller/recipes" "$SITE/var/expinstaller/dl"
cp /src/www/installer.sh /src/www/minisign.pub /src/www/manifest-* "$SITE/var/expinstaller/"
cp /src/www/recipes/*.yaml "$SITE/var/expinstaller/recipes/"
cp /src/www/dl/exp-install-*.phar "$SITE/var/expinstaller/dl/"
cp /src/www/install.ps1 /src/www/installer.bat "$SITE/var/expinstaller/"
# activate the extension and open the routes (Public=enabled only in this throwaway site)
OVR="$SITE/settings/override/site.ini.append.php"
sed -i '0,/^ActiveExtensions\[\]$/s/^ActiveExtensions\[\]$/ActiveExtensions[]\nActiveExtensions[]=expinstaller/' "$OVR"
grep -q 'ActiveExtensions\[\]=expinstaller' "$OVR" || printf '\n[ExtensionSettings]\nActiveExtensions[]=expinstaller\n' >>"$OVR"
printf '<?php /* #?ini charset="utf-8"?\n[InstallerSettings]\nPublic=enabled\nTrustForwardedFor=disabled\n*/ ?>\n' >"$SITE/settings/override/expinstaller.ini.append.php"
cd "$SITE"
"$PHP" bin/php/ezpgenerateautoloads.php -e --allow-root-user >/dev/null 2>&1 || true
"$PHP" bin/php/ezexec.php extension/expinstaller/bin/expinstaller_tables.php --allow-root-user
"$PHP" bin/php/ezcache.php --clear-all --allow-root-user >/dev/null 2>&1
"$PHP" bin/php/console exp:velocity restart --engine=qbix --allow-root-user >/dev/null 2>&1 || "$PHP" bin/php/console exp:velocity restart --engine=php --allow-root-user >/dev/null 2>&1 || true
sleep 2

UA='exp-install-sh/0.1.0 (linux; x86_64; php 8.4; sh; stable)'
check "installer.sh answers 200 with the script" "curl -fsS -A '$UA' $URL/expinstaller/script | head -1 | grep -q '^#!/bin/sh'"
check "install.ps1 answers as text at script/ps1" "curl -fsS -D - -o /dev/null $URL/expinstaller/script/ps1 | grep -qi '^content-type: text/plain' && curl -fsS $URL/expinstaller/script/ps1 | cmp -s - /src/www/install.ps1"
check "install.ps1 at script/ps1 is never installer.sh" "! curl -fsS $URL/expinstaller/script/ps1 | head -1 | grep -q '^#!/bin/sh'"
check "installer.bat answers at script/bat as a download, five-minute cache" "curl -fsS -D - -o /dev/null $URL/expinstaller/script/bat | tr -d '\\r' | grep -qi '^content-disposition: attachment; filename=\"exp-installer.bat\"' && curl -fsS -D - -o /dev/null $URL/expinstaller/script/bat | grep -qi '^cache-control: public, max-age=300' && curl -fsS $URL/expinstaller/script/bat | cmp -s - /src/www/installer.bat"
check "an unknown script name is 404, never another script" "[ \$(curl -s -o /dev/null -w '%{http_code}' $URL/expinstaller/script/nope) = 404 ] && [ \$(curl -s -o /dev/null -w '%{http_code}' $URL/expinstaller/script/sh) = 404 ]"
check "manifest answers with the signed JSON" "curl -fsS -A '$UA' '$URL/expinstaller/manifest?channel=stable' | grep -q '\"channel\": \"stable\"'"
check "signature answers" "curl -fsS '$URL/expinstaller/manifest/minisig?channel=stable' | grep -q 'trusted comment: channel=stable'"
check "recipe answers" "curl -fsS $URL/expinstaller/recipe/quickstart | grep -q '^name: quickstart'"
check "unknown recipe is 404" "[ \$(curl -s -o /dev/null -w '%{http_code}' $URL/expinstaller/recipe/nope) = 404 ]"
check "channels JSON" "curl -fsS $URL/expinstaller/channels | grep -q stable"
check "checksums list" "curl -fsS $URL/expinstaller/checksums | grep -q installer.sh"
REPORT='{"kind":"outcome","schema":1,"install_id":"0123456789abcdef0123456789abcdef","recipe":"quickstart","ok":true,"installer":"0.1.0","os":"linux","arch":"x86_64","php":"8.4","steps":[{"id":"code","state":"ok","ms":1200}]}'
check "outcome report is stored (204)" "[ \$(curl -s -o /dev/null -w '%{http_code}' -H 'Content-Type: application/json' --data '$REPORT' $URL/expinstaller/report) = 204 ]"
check "a report with an extra field is refused (400)" "[ \$(curl -s -o /dev/null -w '%{http_code}' -H 'Content-Type: application/json' --data '{\"kind\":\"outcome\",\"schema\":1,\"hostname\":\"x\"}' $URL/expinstaller/report) = 400 ]"
VF='{"kind":"verify-failure","schema":1,"installer":"0.1.0","check":"checksum","object":"launcher","mirror":"install.exponential.earth","expected":"aa","received":"bb"}'
check "verification failure is stored (204)" "[ \$(curl -s -o /dev/null -w '%{http_code}' -H 'Content-Type: application/json' --data '$VF' $URL/expinstaller/report) = 204 ]"
"$PHP" runcronjobs.php -q expinstaller --allow-root-user >/dev/null 2>&1 || true
DB=$(find var -name '*.db' -size +100k | head -1)
check "events were counted" "[ \$(sqlite3 '$DB' 'SELECT COUNT(*) FROM expinstaller_event') -gt 5 ]"
check "aggregates were written" "[ \$(sqlite3 '$DB' 'SELECT COUNT(*) FROM expinstaller_daily') -gt 3 ]"
check "the report is in the funnel" "sqlite3 '$DB' \"SELECT dims FROM expinstaller_daily WHERE metric='funnel'\" | grep -q 5-success"
check "the verification failure is a security event" "[ \$(sqlite3 '$DB' \"SELECT COUNT(*) FROM expinstaller_security WHERE type='verify-failure'\") = 1 ]"
check "no IP address in any table" "! sqlite3 '$DB' '.dump expinstaller_event expinstaller_security expinstaller_report' | grep -Eq '127\.0\.0\.1|::1'"
check "the stats API answers (public summary)" "curl -fsS $URL/expinstaller/stats/summary 2>/dev/null | grep -q funnel || curl -s -o /dev/null -w '%{http_code}' $URL/expinstaller/stats/summary | grep -q 403"
echo "$fails failure(s)"
[ "$fails" = 0 ]
