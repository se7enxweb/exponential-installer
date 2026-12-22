# Clean routes of install.exponential.earth

The front nginx sends the files the installer fetches itself, from the published folder (`var/expinstaller`), and
maps the other clean paths to the module expinstaller of the siteaccess install.exponential.earth (Plesk: the
vhost's "additional nginx directives", vhost_nginx.conf, above the block vcc manages). The static part is
[nginx-static-routes.conf](nginx-static-routes.conf): each of its requests is mirrored to the module view named in the
table, which counts the hit as before (route, channel, recipe) and whose answer is thrown away.

| Path | Sent by | Module view (serves or counts) |
|---|---|---|
| `/installer.sh` | nginx (`installer.sh`, `text/x-shellscript; charset=utf-8`, 300 s) | `/expinstaller/script` |
| `/install.ps1` | nginx (`install.ps1`, `text/plain; charset=utf-8`, 300 s) | `/expinstaller/script/ps1` |
| `/installer.bat` | nginx (`installer.bat`, `text/plain; charset=us-ascii`, 300 s, sent as `exp-installer.bat`) | `/expinstaller/script/bat` |
| any other `/expinstaller/script/<name>` | module | 404 (never another script) |
| `/minisign.pub` | nginx (`minisign.pub`, `text/plain; charset=utf-8`, 86400 s) | `/expinstaller/key` |
| `/api/v1/manifest` | nginx (`manifest-<channel>.json`, `application/json`, 60 s) | `/expinstaller/manifest` |
| `/api/v1/manifest.minisig` | nginx (`manifest-<channel>.json.minisig`, `text/plain`, 60 s) | `/expinstaller/manifest/minisig` |
| `/api/v1/channels` | module | `/expinstaller/channels` |
| `/api/v1/versions` | module | `/expinstaller/versions` |
| `/api/v1/recipes/<name>` | nginx (`recipes/<name>.yaml`, `application/yaml; charset=utf-8`, 300 s) | `/expinstaller/recipe/<name>` |
| `/api/v1/checksums` | module | `/expinstaller/checksums` |
| `/api/v1/report` | module | `/expinstaller/report` |
| `/api/v1/telemetry` | module | `/expinstaller/telemetry` (every install path; schema 1 and 2) |
| `/schema/telemetry.schema.json` | module | `/expinstaller/schema/telemetry` |
| `/api/v1/stats/<metric>` | module | `/expinstaller/stats/<metric>` |
| `/dl/<file>`, `/dl/php/<file>` | nginx (sendfile) | each request mirrored to `/expinstaller/download/count?file=<file>`, which counts it |

```nginx
# installer.sh, install.ps1, installer.bat, minisign.pub, the manifest, its signature and the recipes: the locations
# of nginx-static-routes.conf (never also a rewrite: a server-level rewrite runs before any location)
rewrite ^/api/v1/channels$ /expinstaller/channels last;
rewrite ^/api/v1/versions$ /expinstaller/versions last;
rewrite ^/api/v1/checksums$ /expinstaller/checksums last;
rewrite ^/api/v1/report$ /expinstaller/report last;
rewrite ^/api/v1/telemetry$ /expinstaller/telemetry last;
rewrite ^/schema/([a-z-]+)\.schema\.json$ /expinstaller/schema/$1 last;
rewrite ^/api/v1/stats/([a-z_]+)$ /expinstaller/stats/$1 last;
# /dl/: sent by nginx (sendfile), counted by a mirrored request to the module
location ~ ^/dl/(?<expi_dl>[A-Za-z0-9._-]+(?:/[A-Za-z0-9._-]+)?)$ {
	alias /path/to/exponential/var/expinstaller/dl/$expi_dl;
	sendfile on;
	default_type application/octet-stream;
	types { }
	mirror /expinstaller-count;
	mirror_request_body off;
}
location = /expinstaller-count {
	internal;
	proxy_pass http://127.0.0.1:<velocity port>/expinstaller/download/count?file=$expi_dl;
	proxy_set_header Host install.exponential.earth;
	proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
	proxy_pass_request_body off;
	proxy_set_header Content-Length "";
}
```

Apache (only when nginx hands a request back) has the same rules in vhost_ssl.conf, per-directory form:
`RewriteRule ^installer\.sh$ index.php/expinstaller/script [L]` and so on.

## `/install.ps1` and `/installer.bat`

In the vhost on cluster and web since 0.0.0.6 (the module addresses `/expinstaller/script/ps1` and
`/expinstaller/script/bat` keep working, and installer.bat itself fetches install.ps1 from the module address). A release publishes `install.ps1` and `installer.bat` beside `installer.sh` (served by the module) and
versioned copies `dl/install-<version>.ps1` and `dl/installer-<version>.bat`; never an unversioned name under `/dl/`.

The cmd and PowerShell one-liners:

    curl -fsSLo %TEMP%\exp-installer.bat https://install.exponential.earth/installer.bat && %TEMP%\exp-installer.bat
    irm https://install.exponential.earth/install.ps1 | iex

1. Two lines in the vhost's additional nginx directives, beside the other clean routes (cluster and web):

   ```nginx
   rewrite ^/install\.ps1$ /expinstaller/script/ps1 last;
   rewrite ^/installer\.bat$ /expinstaller/script/bat last;
   ```

   Apache, when nginx hands a request back: `RewriteRule ^install\.ps1$ index.php/expinstaller/script/ps1 [L]` and
   `RewriteRule ^installer\.bat$ index.php/expinstaller/script/bat [L]`. The rewrite must come before anything that
   answers a path with a file extension itself (Velocity sends static file types without PHP).
1b. The request-shield site block names the clean paths beside `/installer.sh` (doc/request-shield.rules carries
   them): `challenge-exempt` and the `installerapi` limit for `/install.ps1 /installer.bat`. Checked with
   `request-shield test`: the four paths (`/installer.bat`, `/install.ps1`, `/dl/installer-<V>.bat`,
   `/expinstaller/script/bat`) are answered under the live rules already.
2. Why the module and not `/dl/`: `/dl/` is sent with `Cache-Control: public, max-age=31536000, immutable` (right for
   content-hashed bundles and versioned phars), but `install.ps1` keeps its name and changes with every release, so a
   cache would hand out an old bootstrap for a year. The module sends it like `installer.sh`: `text/plain;
   charset=utf-8` (what `irm | iex` and `[scriptblock]::Create(irm ...)` expect), a five-minute cache, an ETag from
   its sha256, and the hit counted as route `install.ps1`.
   installer.bat the same way, as `text/plain; charset=us-ascii` with `Content-Disposition: attachment;
   filename="exp-installer.bat"` (a browser saves it under the name the one-liner uses; curl ignores it), counted
   as route `installer.bat`. installer.bat pins the sha256 of its release's install.ps1, so both must come from the
   same release: when the route still answers an older cached install.ps1, the launcher takes the versioned
   `dl/install-<version>.ps1` instead, and refuses (exit 3) when neither matches.
3. Check: `curl -sI https://install.exponential.earth/install.ps1` answers 200 with
   `content-type: text/plain; charset=utf-8`, `curl -sI https://install.exponential.earth/installer.bat` answers 200
   with `content-disposition: attachment; filename="exp-installer.bat"`, and each body's sha256 equals its line in
   `SHA256SUMS`. `bin/publish-release verify <version>` compares `/installer.bat` and `/install.ps1` with the release.
4. Undo: remove the lines, reload nginx.

## Static files (since 2026-12-22)

Why: on 2026-12-22, under a load of about 50 on the primary node, `/api/v1/manifest` waited on a busy PHP until the
front gave up (504 after a minute and more) and the one-liner hung at "checking the signed manifest", while `/dl/`
(already sent by nginx) stayed fast. Every file the installer fetches is now sent the same way.

1. Put [nginx-static-routes.conf](nginx-static-routes.conf) in the vhost's additional nginx directives on every node
   that serves the site, with `@EXP_ROOT@` and `@VC_PORT@` filled in, and take out the rewrites of the same paths
   (`installer.sh`, `install.ps1`, `installer.bat`, `minisign.pub`, `manifest`, `manifest.minisig`, `recipes/`).
2. `nginx -t`, then a graceful reload (`systemctl reload nginx`).
3. Check: each path answers 200 with the content type and Cache-Control in the table above, its body equals the
   published file byte for byte, `?channel=beta`/`main` give those manifests and anything else the stable one, and
   the counts on the module's statistics keep growing for each route.
4. What changes: nginx's own ETag (modification time and size) instead of the sha256, and no `X-Content-Sha256`
   header on these paths (the launchers never read either; the signed manifest and the pinned sha256s are what they
   trust). A missing recipe is nginx's 404. The module's abuse limits no longer hold back these files; nginx's
   per-client connection limit does.
5. Undo: remove the locations, put the rewrites back, `nginx -t`, reload.

## Releasing: the Cloudflare purge and the server extension (since 0.0.0.15)

install.exponential.earth is behind Cloudflare's cache, so a new `/installer.sh` (and the other unversioned
addresses) reached visitors only after the edge copies were purged by hand, and `bin/publish-release verify` failed
until then. The release now does both remaining steps itself:

1. `bin/publish-release publish <version> --served=<published folder> <host ...>` purges, after the manifests have
   switched on every host, the edge copies of `/installer.sh`, `/install.ps1`, `/installer.bat` (with their
   `.sha256`), `/minisign.pub`, the static `/manifest-*`, `/recipes/`, `/api/v1/manifest*`, `/api/v1/recipes/` and
   the `/expinstaller/script/` routes, as prefixes. Before that, the node's own front cache (enterngx, on this node and
   every host given) drops its copies of the module's routes `/expinstaller/script/{sh,ps1,bat}`: otherwise it hands
   its stale copy to Cloudflare right after Cloudflare's purge (seen with 0.0.0.15) (every query and channel goes with them). It calls
   `xsh network:cloudflare:purge --if-configured <host> <paths>`: xcf on the load balancer node, IPv4, the token never
   leaves xcf, every purge logged. `/dl/` is versioned and immutable and is never purged. `verify` purges the same
   way before it fetches, so it passes without a manual purge.
   - `--purge=auto` (the default, or `EXP_RELEASE_PURGE`): purges when xsh is installed and the host is a configured
     Cloudflare site; otherwise a PASS that does nothing. `--purge=dry-run` shows the request.
     `--purge=none` or `--no-purge`: no purge, for an install without Cloudflare.
   - On its own: `bin/publish-release purge <version> [--base=https://install.exponential.earth]`.
2. `bin/publish-release deploy-extension <version> --site=<Exponential root> <host ...>` copies `server/expinstaller`
   into `<site>/extension/expinstaller` (rsync, owner of the site's `extension/`, never removes a file) on this node
   and every host given, clears the `ini`, `template-override`, `template-block` and `content` caches one id at a time,
   and checks that `ezinfo.php` there says `<version>`, so the admin about page shows the release. Each node waits for
   its load gate first (load1 under its `load=` in xsh's nodes.conf, up to 30 minutes).
   For install.exponential.earth, from the canonical checkout on the cluster node:

       bin/publish-release deploy-extension <version> --site=/var/www/vhosts/ezpublish.se7enx.com/public_html/exponential.earth web

   `--served` and `--site` are resolved to their real path first: rsync 3.4 and later refuses a destination path
   that runs through a symbolic link (`doc/exponential.earth` is one), with "Too many levels of symbolic links".

3. The bundles `build` takes, one per PHP band (since 0.0.0.17): `--bundle=<file>` is the PHP 8.1 band (PHP 8.1 to
   8.3; also `artifacts.exponential-<channel>`, what older installers read), `--bundles=8.4:<file>` the PHP 8.4 band
   (PHP 8.4 and later). Each comes from `bin/release bundle --out=<file> --channel=main --band=<8.1|8.4>`, resolved for
   the band's lowest PHP; its lock holds the exponential-php-floor release of that range, so Composer must run on a
   PHP of the band (bundle stops otherwise):
   `--composer="/opt/plesk/php/8.1/bin/php /usr/local/psa/var/modules/composer/composer.phar"` for 8.1 and
   `--composer="/opt/plesk/php/8.4/bin/php /usr/local/psa/var/modules/composer/composer.phar"` for 8.4 on nas (the
   `composer` on PATH there is a shell wrapper, not the phar). Heavy: build them on nas, niced.
   `build` checks each bundle against its band (`bin/release bundle-check <file> --band=<min>`: the platform check
   accepts the band's lowest PHP, and above 8.1 demands it) and stops on a mismatch. The manifests then list both
   under `bundles` with `php_min`/`php_max`; the bundle of 8.4 is served as `dl/exponential-dev-main-php8.4-<sha>.tar.gz`.
4. Order of a release: `build`, `publish` (with its purge), `verify`, `deploy-extension`, then the tag and the GitHub
   release. Check: `curl -s https://install.exponential.earth/installer.sh | grep -m1 VERSION` names the release, and
   the about page row of expinstaller (admin, Setup, About) shows it.
