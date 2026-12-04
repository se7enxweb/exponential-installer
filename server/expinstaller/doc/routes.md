# Clean routes of install.exponential.earth

The vhost maps the clean paths to the module expinstaller of the siteaccess install.exponential.earth (prepared,
applied only with the owner's approval):

| Path | Module view |
|---|---|
| `/installer.sh` | `/expinstaller/script` |
| `/minisign.pub` | `/expinstaller/key` |
| `/api/v1/manifest` | `/expinstaller/manifest` |
| `/api/v1/manifest.minisig` | `/expinstaller/manifest/minisig` |
| `/api/v1/channels` | `/expinstaller/channels` |
| `/api/v1/recipes/<name>` | `/expinstaller/recipe/<name>` |
| `/api/v1/checksums` | `/expinstaller/checksums` |
| `/api/v1/report` | `/expinstaller/report` |
| `/api/v1/stats/<metric>` | `/expinstaller/stats/<metric>` |
| `/dl/<file>` | `/expinstaller/download/<file>` |

nginx (front proxy) form:

```nginx
location = /installer.sh            { rewrite ^ /index.php/expinstaller/script last; }
location = /minisign.pub            { rewrite ^ /index.php/expinstaller/key last; }
location = /api/v1/manifest         { rewrite ^ /index.php/expinstaller/manifest last; }
location = /api/v1/manifest.minisig { rewrite ^ /index.php/expinstaller/manifest/minisig last; }
location = /api/v1/channels         { rewrite ^ /index.php/expinstaller/channels last; }
location = /api/v1/checksums        { rewrite ^ /index.php/expinstaller/checksums last; }
location = /api/v1/report           { rewrite ^ /index.php/expinstaller/report last; }
location ~ ^/api/v1/recipes/([a-z0-9-]+)$ { rewrite ^ /index.php/expinstaller/recipe/$1 last; }
location ~ ^/api/v1/stats/([a-z_]+)$      { rewrite ^ /index.php/expinstaller/stats/$1 last; }
location ~ ^/dl/([A-Za-z0-9._-]+)$        { rewrite ^ /index.php/expinstaller/download/$1 last; }
```

Apache (`vhost_ssl.conf`) form:

```apache
RewriteRule ^/installer\.sh$ /index.php/expinstaller/script [L,PT]
RewriteRule ^/minisign\.pub$ /index.php/expinstaller/key [L,PT]
RewriteRule ^/api/v1/manifest\.minisig$ /index.php/expinstaller/manifest/minisig [L,PT,QSA]
RewriteRule ^/api/v1/manifest$ /index.php/expinstaller/manifest [L,PT,QSA]
RewriteRule ^/api/v1/channels$ /index.php/expinstaller/channels [L,PT]
RewriteRule ^/api/v1/checksums$ /index.php/expinstaller/checksums [L,PT]
RewriteRule ^/api/v1/report$ /index.php/expinstaller/report [L,PT]
RewriteRule ^/api/v1/recipes/([a-z0-9-]+)$ /index.php/expinstaller/recipe/$1 [L,PT]
RewriteRule ^/api/v1/stats/([a-z_]+)$ /index.php/expinstaller/stats/$1 [L,PT,QSA]
RewriteRule ^/dl/([A-Za-z0-9._-]+)$ /index.php/expinstaller/download/$1 [L,PT]
```
