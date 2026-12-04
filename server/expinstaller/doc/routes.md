# Clean routes of install.exponential.earth

The vhost maps the clean paths to the module installer of the siteaccess install.exponential.earth (prepared,
applied only with the owner's approval):

| Path | Module view |
|---|---|
| `/installer.sh` | `/installer/script` |
| `/minisign.pub` | `/installer/key` |
| `/api/v1/manifest` | `/installer/manifest` |
| `/api/v1/manifest.minisig` | `/installer/manifest/minisig` |
| `/api/v1/channels` | `/installer/channels` |
| `/api/v1/recipes/<name>` | `/installer/recipe/<name>` |
| `/api/v1/checksums` | `/installer/checksums` |
| `/api/v1/report` | `/installer/report` |
| `/api/v1/stats/<metric>` | `/installer/stats/<metric>` |
| `/dl/<file>` | `/installer/download/<file>` |

nginx (front proxy) form:

```nginx
location = /installer.sh            { rewrite ^ /index.php/installer/script last; }
location = /minisign.pub            { rewrite ^ /index.php/installer/key last; }
location = /api/v1/manifest         { rewrite ^ /index.php/installer/manifest last; }
location = /api/v1/manifest.minisig { rewrite ^ /index.php/installer/manifest/minisig last; }
location = /api/v1/channels         { rewrite ^ /index.php/installer/channels last; }
location = /api/v1/checksums        { rewrite ^ /index.php/installer/checksums last; }
location = /api/v1/report           { rewrite ^ /index.php/installer/report last; }
location ~ ^/api/v1/recipes/([a-z0-9-]+)$ { rewrite ^ /index.php/installer/recipe/$1 last; }
location ~ ^/api/v1/stats/([a-z_]+)$      { rewrite ^ /index.php/installer/stats/$1 last; }
location ~ ^/dl/([A-Za-z0-9._-]+)$        { rewrite ^ /index.php/installer/download/$1 last; }
```

Apache (`vhost_ssl.conf`) form:

```apache
RewriteRule ^/installer\.sh$ /index.php/installer/script [L,PT]
RewriteRule ^/minisign\.pub$ /index.php/installer/key [L,PT]
RewriteRule ^/api/v1/manifest\.minisig$ /index.php/installer/manifest/minisig [L,PT,QSA]
RewriteRule ^/api/v1/manifest$ /index.php/installer/manifest [L,PT,QSA]
RewriteRule ^/api/v1/channels$ /index.php/installer/channels [L,PT]
RewriteRule ^/api/v1/checksums$ /index.php/installer/checksums [L,PT]
RewriteRule ^/api/v1/report$ /index.php/installer/report [L,PT]
RewriteRule ^/api/v1/recipes/([a-z0-9-]+)$ /index.php/installer/recipe/$1 [L,PT]
RewriteRule ^/api/v1/stats/([a-z_]+)$ /index.php/installer/stats/$1 [L,PT,QSA]
RewriteRule ^/dl/([A-Za-z0-9._-]+)$ /index.php/installer/download/$1 [L,PT]
```
