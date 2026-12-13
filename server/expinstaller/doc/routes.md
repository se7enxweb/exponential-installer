# Clean routes of install.exponential.earth

The front nginx maps the clean paths to the module expinstaller of the siteaccess install.exponential.earth
(Plesk: the vhost's "additional nginx directives", vhost_nginx.conf, above the block vcc manages):

| Path | Module view |
|---|---|
| `/installer.sh` | `/expinstaller/script` |
| `/install.ps1` | `/expinstaller/script/ps1` |
| `/installer.bat` | `/expinstaller/script/bat` |
| any other `/expinstaller/script/<name>` | 404 (never another script) |
| `/minisign.pub` | `/expinstaller/key` |
| `/api/v1/manifest` | `/expinstaller/manifest` |
| `/api/v1/manifest.minisig` | `/expinstaller/manifest/minisig` |
| `/api/v1/channels` | `/expinstaller/channels` |
| `/api/v1/versions` | `/expinstaller/versions` |
| `/api/v1/recipes/<name>` | `/expinstaller/recipe/<name>` |
| `/api/v1/checksums` | `/expinstaller/checksums` |
| `/api/v1/report` | `/expinstaller/report` |
| `/api/v1/telemetry` | `/expinstaller/telemetry` (every install path; schema 1 and 2) |
| `/schema/telemetry.schema.json` | `/expinstaller/schema/telemetry` |
| `/api/v1/stats/<metric>` | `/expinstaller/stats/<metric>` |
| `/dl/<file>`, `/dl/php/<file>` | sent by nginx itself (sendfile); each request mirrored to `/expinstaller/download/count?file=<file>`, which counts it |

```nginx
rewrite ^/installer\.sh$ /expinstaller/script last;
rewrite ^/minisign\.pub$ /expinstaller/key last;
rewrite ^/api/v1/manifest\.minisig$ /expinstaller/manifest/minisig last;
rewrite ^/api/v1/manifest$ /expinstaller/manifest last;
rewrite ^/api/v1/channels$ /expinstaller/channels last;
rewrite ^/api/v1/versions$ /expinstaller/versions last;
rewrite ^/api/v1/checksums$ /expinstaller/checksums last;
rewrite ^/api/v1/report$ /expinstaller/report last;
rewrite ^/api/v1/telemetry$ /expinstaller/telemetry last;
rewrite ^/schema/([a-z-]+)\.schema\.json$ /expinstaller/schema/$1 last;
rewrite ^/api/v1/recipes/([a-z0-9-]+)$ /expinstaller/recipe/$1 last;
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
