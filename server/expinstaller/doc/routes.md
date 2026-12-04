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
