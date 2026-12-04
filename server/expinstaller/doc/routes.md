# Clean routes of install.exponential.earth

The front nginx maps the clean paths to the module expinstaller of the siteaccess install.exponential.earth
(Plesk: the vhost's "additional nginx directives", vhost_nginx.conf, above the block vcc manages):

| Path | Module view |
|---|---|
| `/installer.sh` | `/expinstaller/script` |
| `/minisign.pub` | `/expinstaller/key` |
| `/api/v1/manifest` | `/expinstaller/manifest` |
| `/api/v1/manifest.minisig` | `/expinstaller/manifest/minisig` |
| `/api/v1/channels` | `/expinstaller/channels` |
| `/api/v1/versions` | `/expinstaller/versions` |
| `/api/v1/recipes/<name>` | `/expinstaller/recipe/<name>` |
| `/api/v1/checksums` | `/expinstaller/checksums` |
| `/api/v1/report` | `/expinstaller/report` |
| `/api/v1/stats/<metric>` | `/expinstaller/stats/<metric>` |
| `/dl/<file>`, `/dl/php/<file>` | `/expinstaller/download/<file>` (`.tar.gz` written as `~targz`) |

```nginx
rewrite ^/installer\.sh$ /expinstaller/script last;
rewrite ^/minisign\.pub$ /expinstaller/key last;
rewrite ^/api/v1/manifest\.minisig$ /expinstaller/manifest/minisig last;
rewrite ^/api/v1/manifest$ /expinstaller/manifest last;
rewrite ^/api/v1/channels$ /expinstaller/channels last;
rewrite ^/api/v1/versions$ /expinstaller/versions last;
rewrite ^/api/v1/checksums$ /expinstaller/checksums last;
rewrite ^/api/v1/report$ /expinstaller/report last;
rewrite ^/api/v1/recipes/([a-z0-9-]+)$ /expinstaller/recipe/$1 last;
rewrite ^/api/v1/stats/([a-z_]+)$ /expinstaller/stats/$1 last;
# .tar.gz downloads: Velocity answers static file types itself, so the module gets them as ~targz
rewrite ^/dl/php/([A-Za-z0-9._-]+)\.tar\.gz$ /expinstaller/download/php/$1~targz last;
rewrite ^/dl/([A-Za-z0-9._-]+)\.tar\.gz$ /expinstaller/download/$1~targz last;
# the module counts a download and hands the file to nginx ([InstallerSettings] AccelRedirectPrefix=/expinstaller-files)
location ^~ /expinstaller-files/ {
	internal;
	alias /path/to/exponential/var/expinstaller/;
}
rewrite ^/dl/php/([A-Za-z0-9._-]+)$ /expinstaller/download/php/$1 last;
rewrite ^/dl/([A-Za-z0-9._-]+)$ /expinstaller/download/$1 last;
```

Apache (only when nginx hands a request back) has the same rules in vhost_ssl.conf, per-directory form:
`RewriteRule ^installer\.sh$ index.php/expinstaller/script [L]` and so on.
