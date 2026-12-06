<?php

declare(strict_types=1);

namespace Exponential\Installer\Stack;

/**
 * The configuration files of the Apache and nginx stacks, as pure functions (site in, text out), so every one is
 * snapshot-tested. The rules are the kernel's own:
 *
 * - Apache: the install's .htaccess_root, placed in the virtual host's <Directory> with AllowOverride None. Rules in a
 *   <Directory> section behave exactly as in .htaccess, so every Exponential version gets its own rules, without the
 *   cost of .htaccess on every request (the kernel's hosting guide, "Apache with PHP-FPM").
 * - nginx: the kernel's translation of .htaccess_root (doc/eng-us/examples/web-servers/nginx.conf), rule for rule;
 *   front controllers an older version does not have are left out.
 * - PHP-FPM: one pool per site, its own socket, run as the install's owner.
 *
 * @phpstan-type Site array{
 *   id:string, root:string, server_name:string, port:int, socket:string, php_user:string, web_user:string,
 *   htaccess?:string, front_controllers?:list<string>, tls?:array{cert:string,key:string}|null, log_dir?:string,
 *   extra_ports?:list<int>, listen_default?:bool, web_group?:string,
 *   cluster?:bool, php_admin?:array<string,string>
 * }
 *
 * cluster: the site is a node of a DFS cluster (exp:cluster:enable): stored images and the public cache are answered by the
 * kernel's cluster gateway, index_cluster.php, from the shared storage (expClusterSetup::webServerRules()).
 * php_admin: php_admin_value lines of the site's PHP-FPM pool (a cluster keeps its sessions in Valkey this way).
 *
 * extra_ports: further ports the site answers on (a server switch serves the front port and its side port together
 * for a moment). listen_default: Apache declares Listen 80/443 itself, because the distribution's Listen was taken out
 * so the server could start beside another one.
 */
final class Vhost
{
    /** @param Site $site */
    public static function apache(array $site): string
    {
        $root = $site['root'];
        $name = $site['server_name'];
        $rules = trim((string) ($site['htaccess'] ?? ''));
        if ($rules === '') {
            // no .htaccess_root in this install: the essential rule, everything that is not a file to index.php
            $rules = "RewriteEngine On\nRewriteCond %{REQUEST_FILENAME} !-f\nRewriteRule ^ index.php [L]";
        }
        if (!empty($site['cluster'])) {
            $rules = self::clusterHtaccess($rules);
        }
        $rules = implode("\n", array_map(fn ($l) => $l === '' ? '' : '        ' . $l, explode("\n", $rules)));
        $log = rtrim((string) ($site['log_dir'] ?? ($root . '/var/log')), '/');
        $tls = $site['tls'] ?? null;
        $port = $tls ? 443 : $site['port'];
        $out = "# Exponential: $name, written by exp-install (removed by exp-install uninstall)\n";
        $ports = array_values(array_unique([$port, ...array_map('intval', $site['extra_ports'] ?? [])]));
        foreach ($ports as $p) {
            if (($p !== 80 && $p !== 443) || !empty($site['listen_default'])) {
                $out .= "Listen $p\n";
            }
        }
        if ($tls) {
            $out .= "<VirtualHost *:80>\n    ServerName $name\n    RewriteEngine On\n    RewriteCond %{REQUEST_URI} !^/\\.well-known/acme-challenge/\n    RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,L]\n    DocumentRoot $root\n</VirtualHost>\n\n";
        }
        $out .= '<VirtualHost ' . implode(' ', array_map(fn ($p) => "*:$p", $ports)) . ">\n";
        $out .= "    ServerName $name\n";
        $out .= "    # the installation root, where index.php is\n    DocumentRoot $root\n    DirectoryIndex index.php\n";
        if ($tls) {
            $out .= "    SSLEngine on\n    SSLCertificateFile {$tls['cert']}\n    SSLCertificateKeyFile {$tls['key']}\n";
        }
        $out .= "    ErrorLog $log/apache-error.log\n    CustomLog $log/apache-access.log combined\n";
        $out .= "    # PHP runs in the site's own PHP-FPM pool\n";
        $out .= "    <FilesMatch \"\\.php$\">\n        SetHandler \"proxy:unix:{$site['socket']}|fcgi://localhost\"\n    </FilesMatch>\n";
        $out .= "    <Directory $root>\n        Options -Indexes +FollowSymLinks\n        AllowOverride None\n        Require all granted\n";
        $out .= "        # the rules of this Exponential version (.htaccess_root), as the kernel ships them\n$rules\n";
        $out .= "    </Directory>\n</VirtualHost>\n";
        return $out;
    }

    /** The cluster gateway's rules of the kernel (expClusterSetup::webServerRules(), .htaccess form). */
    public const CLUSTER_HTACCESS = [
        'RewriteRule ^var/([^/]+/)?storage/images(-versioned)?/.* index_cluster.php [L]',
        'RewriteRule ^var/([^/]+/)?cache/(texttoimage|public)/.* index_cluster.php [L]',
        'RewriteRule ^index_cluster\\.php - [L]',
    ];

    /**
     * .htaccess_root rules for a cluster node: the kernel ships the gateway's three lines commented out; they are
     * switched on. A version whose file lacks them gets them after its first RewriteEngine On.
     */
    public static function clusterHtaccess(string $rules): string
    {
        $found = 0;
        $out = preg_replace_callback('/^(\s*)#\s*(' . implode('|', array_map(fn ($r) => preg_quote($r, '/'), self::CLUSTER_HTACCESS)) . ')\s*$/m', function ($m) use (&$found) {
            $found++;
            return $m[1] . $m[2];
        }, $rules);
        if ($found === count(self::CLUSTER_HTACCESS)) {
            return (string) $out;
        }
        $lines = "# the cluster gateway (exp-install): stored images and the public cache from the shared storage\n" . implode("\n", self::CLUSTER_HTACCESS);
        $n = 0;
        $with = preg_replace('/^(\s*RewriteEngine\s+On\s*)$/mi', "\$1\n" . $lines, $rules, 1, $n);
        return $n > 0 ? (string) $with : "RewriteEngine On\n$lines\n$rules";
    }

    /** @param Site $site */
    public static function nginx(array $site): string
    {
        $root = $site['root'];
        $name = $site['server_name'];
        $sock = $site['socket'];
        $fc = $site['front_controllers'] ?? ['index_rest.php', 'index_treemenu.php', 'index_image.php'];
        $tls = $site['tls'] ?? null;
        $log = rtrim((string) ($site['log_dir'] ?? ($root . '/var/log')), '/');
        $php = fn (string $script) => "        include fastcgi_params;\n        fastcgi_param SCRIPT_FILENAME \$document_root/$script;\n        fastcgi_param SCRIPT_NAME /$script;\n        fastcgi_pass unix:$sock;\n";
        $id = preg_replace('/[^a-z0-9_]/', '_', strtolower($site['id']));
        $o = "# Exponential: $name, written by exp-install (removed by exp-install uninstall)\n";
        $o .= "# The kernel's rules (doc/eng-us/examples/web-servers/nginx.conf), rule for rule.\n";
        foreach (['x_content_type_options' => ['xcto', 'nosniff'], 'x_frame_options' => ['xfo', 'SAMEORIGIN'],
                  'referrer_policy' => ['rp', 'strict-origin-when-cross-origin']] as $h => [$v, $value]) {
            $o .= "map \$upstream_http_$h \$exp_{$id}_$v {\n    \"\"      \"$value\";\n    default \"\";\n}\n";
        }
        if ($tls) {
            $o .= "server {\n    listen 80;\n    listen [::]:80;\n    server_name $name;\n    root $root;\n";
            $o .= "    location ^~ /.well-known/acme-challenge/ {\n        try_files \$uri =404;\n    }\n";
            $o .= "    location / {\n        return 301 https://\$host\$request_uri;\n    }\n}\n";
        }
        $o .= "server {\n";
        if ($tls) {
            $o .= "    listen 443 ssl;\n    listen [::]:443 ssl;\n    http2 on;\n    ssl_certificate {$tls['cert']};\n    ssl_certificate_key {$tls['key']};\n";
        } else {
            $o .= "    listen {$site['port']};\n    listen [::]:{$site['port']};\n";
        }
        foreach (array_map('intval', $site['extra_ports'] ?? []) as $p) {
            if ($p !== (int) $site['port']) {
                $o .= "    listen $p;\n    listen [::]:$p;\n";
            }
        }
        $o .= "    server_name $name;\n    root $root;\n    index index.php;\n    client_max_body_size 64m;\n";
        $o .= "    access_log $log/nginx-access.log;\n    error_log $log/nginx-error.log;\n";
        $o .= "    add_header X-Content-Type-Options \$exp_{$id}_xcto always;\n    add_header X-Frame-Options \$exp_{$id}_xfo always;\n    add_header Referrer-Policy \$exp_{$id}_rp always;\n";
        $o .= "    location ~ (^|/)\\.(?!well-known(/|$)) {\n        return 404;\n    }\n";
        $o .= "    location ~ ^/.+/[^/]+\\.(php[0-9]?|phtml|phar)$ {\n        return 404;\n    }\n";
        if (!empty($site['cluster'])) {
            // the kernel's cluster gateway (expClusterSetup::webServerRules()): stored images and the public cache
            // come from the shared storage, so a file another node made is answered here too
            $o .= "    location ~ ^/var/([^/]+/)?(storage/images(-versioned)?|cache/(texttoimage|public))/ {\n" . $php('index_cluster.php') . "    }\n";
        }
        if (in_array('index_rest.php', $fc, true)) {
            $o .= "    location ^~ /api/ {\n" . $php('index_rest.php') . "    }\n    location = /index_rest.php {\n" . $php('index_rest.php') . "    }\n";
        }
        if (in_array('index_treemenu.php', $fc, true)) {
            $o .= "    location ~ ^/([^/]+/)?content/treemenu {\n" . $php('index_treemenu.php') . "    }\n";
        }
        $missingImage = in_array('index_image.php', $fc, true) ? '/index_image.php$is_args$args' : '=404';
        if (in_array('index_image.php', $fc, true)) {
            $o .= "    location ~ ^/([^/]+/)?content/image/ {\n        rewrite ^ /index_image.php last;\n    }\n    location = /index_image.php {\n" . $php('index_image.php') . "    }\n";
        }
        $o .= "    location ~* ^/var/([^/]+/)?storage/(images(-versioned)?/.+\\.svgz?|original/image/.+\\.svg)$ {\n";
        $o .= "        add_header Content-Security-Policy \"sandbox; default-src 'none'; style-src 'unsafe-inline'\" always;\n        add_header X-Content-Type-Options \"nosniff\" always;\n        try_files \$uri =404;\n    }\n";
        $files = [
            '^/var/([^/]+/)?storage/images(-versioned)?/' => $missingImage,
            '^/var/([^/]+/)?storage/original/image/.+\\.(png|jpe?g|gif|webp|svg)$' => '=404',
            '^/var/([^/]+/)?storage/pdf/[A-Za-z0-9][A-Za-z0-9._-]*\\.pdf$' => '=404',
            '^/var/([^/]+/)?cache/(texttoimage|public)/' => '=404',
            '^/design/[^/]+/(stylesheets|images|javascript|fonts)/' => '=404',
            '^/share/icons/' => '=404',
            '^/extension/[^/]+/icons/[A-Za-z0-9_/-]+\\.(svg|png|gif)$' => '=404',
            '^/extension/[^/]+/design/[^/]+/(stylesheets|flash|images|lib|javascripts?|fonts|vendor|media)/' => '=404',
            '^/packages/styles/.+/(stylesheets|images|javascript)/[^/]+/' => '=404',
            '^/packages/styles/.+/thumbnail/' => '=404',
            '^/var/storage/packages/.+\\.(png|jpe?g|gif|webp)$' => '=404',
        ];
        foreach ($files as $re => $miss) {
            $o .= "    location ~ $re { try_files \$uri $miss; }\n";
        }
        foreach (['/favicon.ico', '/robots.txt', '/index.js', '/sw.js', '/w3c/p3p.xml'] as $f) {
            $o .= "    location = $f { try_files \$uri =404; }\n";
        }
        $o .= "    location / {\n" . $php('index.php') . "    }\n}\n";
        return $o;
    }

    /**
     * The Caddyfile of the caddy-frankenphp stack: the shape of the kernel's own (doc/eng-us/examples/web-servers/
     * frankenphp.Caddyfile.example, the one exp:velocity generates for its FrankenPHP engine), for one site on one
     * port. Never php_server: it would serve every file that exists, settings and the SQLite database included. The
     * admin endpoint is a unix socket in the install, so several sites never meet on localhost:2019.
     *
     * @param Site $site
     */
    public static function caddy(array $site, string $adminSocket): string
    {
        $root = $site['root'];
        $log = rtrim((string) ($site['log_dir'] ?? ($root . '/var/log')), '/');
        $fc = $site['front_controllers'] ?? ['index_rest.php', 'index_treemenu.php', 'index_image.php'];
        $ports = array_values(array_unique([(int) $site['port'], ...array_map('intval', $site['extra_ports'] ?? [])]));
        $t = "\t";
        $o = "# Exponential: {$site['server_name']}, written by exp-install (removed by exp-install uninstall)\n";
        $o .= "# The kernel's FrankenPHP rules (doc/eng-us/examples/web-servers/frankenphp.Caddyfile.example).\n";
        $o .= "{\n{$t}admin unix/$adminSocket\n{$t}auto_https off\n{$t}grace_period 15s\n{$t}frankenphp {\n";
        foreach (['display_errors Off', 'log_errors On', 'memory_limit 512M', 'opcache.enable 1', 'post_max_size 64M', 'upload_max_filesize 32M', 'date.timezone UTC'] as $ini) {
            $o .= "{$t}{$t}php_ini $ini\n";
        }
        $o .= "{$t}}\n}\n\n";
        $o .= implode(', ', array_map(fn ($p) => "http://:$p", $ports)) . " {\n";
        $o .= "{$t}root * $root\n{$t}log {\n{$t}{$t}output file $log/caddy-access.log\n{$t}{$t}format json\n{$t}}\n{$t}encode zstd br gzip\n";
        $o .= "{$t}header {\n{$t}{$t}?X-Content-Type-Options \"nosniff\"\n{$t}{$t}?X-Frame-Options \"SAMEORIGIN\"\n{$t}{$t}?Referrer-Policy \"strict-origin-when-cross-origin\"\n{$t}}\n";
        $o .= "{$t}route {\n";
        $o .= "{$t}{$t}@dot {\n{$t}{$t}{$t}path_regexp dot /\\.\n{$t}{$t}{$t}not path /.well-known/*\n{$t}{$t}}\n{$t}{$t}respond @dot 404\n";
        $o .= "{$t}{$t}@script path_regexp script ^/.+/[^/]+\\.(php[0-9]?|phtml|phar)$\n{$t}{$t}respond @script 404\n";
        $o .= "{$t}{$t}@svg path_regexp svg (?i)\\.svgz?$\n{$t}{$t}header @svg Content-Security-Policy \"sandbox; default-src 'none'; style-src 'unsafe-inline'\"\n";
        if (in_array('index_image.php', $fc, true)) {
            $o .= "{$t}{$t}@image {\n{$t}{$t}{$t}path_regexp image ^/var/([^/]+/)?storage/images(-versioned)?/\n{$t}{$t}{$t}not file\n{$t}{$t}}\n{$t}{$t}rewrite @image /index_image.php\n";
            $o .= "{$t}{$t}@imageview path_regexp imageview ^/([^/]+/)?content/image/\n{$t}{$t}rewrite @imageview /index_image.php\n";
        }
        $static = '^/(design/[^/]+/(stylesheets|images|javascript|fonts)/|share/icons/|extension/[^/]+/icons/[A-Za-z0-9_/-]+\\.(svg|png|gif)$|extension/[^/]+/design/[^/]+/(stylesheets|flash|images|lib|javascripts?|fonts|vendor|media)/'
            . '|var/([^/]+/)?storage/images(-versioned)?/|var/([^/]+/)?storage/pdf/[A-Za-z0-9][A-Za-z0-9._-]*\\.pdf$|var/([^/]+/)?storage/original/image/.+\\.(png|jpe?g|gif|webp|svg)$'
            . '|var/([^/]+/)?cache/(texttoimage|public)/|packages/styles/.+/(stylesheets|images|javascript)/[^/]+/|packages/styles/.+/thumbnail/|var/storage/packages/.+\\.(png|jpe?g|gif|webp)$'
            . '|favicon\\.ico$|design/standard/images/favicon\\.ico$|robots\\.txt$|(index|sw)\\.js$|w3c/p3p\\.xml$)';
        $o .= "{$t}{$t}@static {\n{$t}{$t}{$t}path_regexp static $static\n{$t}{$t}{$t}not path_regexp (?i)(\\.(php\\d?|phtml|phar)$|/\\.)\n{$t}{$t}}\n";
        $o .= "{$t}{$t}header @static Cache-Control \"public, max-age=31536000\"\n{$t}{$t}file_server @static\n";
        $not = ['/index_rest.php', '/index_treemenu.php', '/index_image.php'];
        if (in_array('index_rest.php', $fc, true)) {
            $o .= "{$t}{$t}@rest path_regexp rest ^/(api/|index_rest\\.php)\n{$t}{$t}rewrite @rest /index_rest.php\n";
        }
        if (in_array('index_treemenu.php', $fc, true)) {
            $o .= "{$t}{$t}@treemenu path_regexp treemenu ^/([^/]+/)?content/treemenu\n{$t}{$t}rewrite @treemenu /index_treemenu.php\n";
        }
        $kept = array_values(array_filter($not, fn ($f) => in_array(ltrim($f, '/'), $fc, true)));
        $o .= "{$t}{$t}@front not path " . ($kept === [] ? '/index.php' : implode(' ', $kept)) . "\n{$t}{$t}rewrite @front /index.php\n";
        $o .= "{$t}{$t}php\n{$t}}\n}\n";
        return $o;
    }

    /**
     * OpenLiteSpeed, server level: the site's virtual host and one listener per port, in a file of its own that the
     * server configuration includes (conf/exp-install/<id>.conf). OpenLiteSpeed maps a listener to a virtual host; a
     * server switch adds a second listener for the side port for a moment.
     *
     * @param Site $site
     */
    public static function olsServer(array $site, string $vhconf): string
    {
        $id = $site['id'];
        $o = "# Exponential: {$site['server_name']}, written by exp-install (removed by exp-install uninstall)\n";
        $o .= "virtualHost $id {\n    vhRoot                   " . rtrim($site['root'], '/') . "/\n    configFile               $vhconf\n";
        $o .= "    allowSymbolLink          1\n    enableScript             1\n    restrained               0\n    setUIDMode               0\n}\n";
        $ports = array_values(array_unique([(int) $site['port'], ...array_map('intval', $site['extra_ports'] ?? [])]));
        foreach ($ports as $p) {
            $o .= "listener {$id}_$p {\n    address                  *:$p\n    secure                   0\n    map                      $id *\n}\n";
        }
        return $o;
    }

    /**
     * OpenLiteSpeed, the virtual host (vhconf.conf): the kernel's own translation of .htaccess_root
     * (doc/eng-us/examples/web-servers/openlitespeed-vhost.conf), with PHP through the site's PHP-FPM pool (a FastCGI
     * external app on its socket) instead of LSAPI, so every stack runs the same PHP. Front controllers an older
     * version does not have are left out.
     *
     * @param Site $site
     */
    public static function olsVhost(array $site): string
    {
        $root = rtrim($site['root'], '/');
        $id = $site['id'];
        $log = rtrim((string) ($site['log_dir'] ?? ($root . '/var/log')), '/');
        $fc = $site['front_controllers'] ?? ['index_rest.php', 'index_treemenu.php', 'index_image.php'];
        $o = "# Exponential: {$site['server_name']}, written by exp-install (removed by exp-install uninstall)\n";
        $o .= "# The kernel's rules (doc/eng-us/examples/web-servers/openlitespeed-vhost.conf), PHP through PHP-FPM.\n";
        $o .= "docRoot                   $root/\nvhDomain                  {$site['server_name']}\nenableGzip                1\nenableBr                  1\n\n";
        $o .= "errorlog $log/ols-error.log {\n  useServer               0\n  logLevel                WARN\n  rollingSize             10M\n}\n\n";
        $o .= "accesslog $log/ols-access.log {\n  useServer               0\n  rollingSize             10M\n  keepDays                30\n}\n\n";
        $o .= "index  {\n  useServer               0\n  indexFiles              index.php\n  autoIndex               0\n}\n\n";
        $o .= "# PHP runs in the site's own PHP-FPM pool\nextprocessor $id {\n  type                    fcgi\n  address                 uds:/{$site['socket']}\n"
            . "  maxConns                10\n  initTimeout             60\n  retryTimeout            0\n  persistConn             1\n  respBuffer              0\n  autoStart               0\n}\n\n";
        $o .= "scripthandler  {\n  add                     fcgi:$id php\n}\n\n";
        $o .= "context / {\n  location                \$DOC_ROOT/\n  allowBrowse             1\n  extraHeaders            <<<END_extraHeaders\n"
            . "X-Content-Type-Options nosniff\nX-Frame-Options SAMEORIGIN\nReferrer-Policy strict-origin-when-cross-origin\n  END_extraHeaders\n}\n\n";
        foreach (['/.git/', '/settings/', '/vendor/', '/var/log/'] as $c) {
            $o .= "context $c {\n  allowBrowse             0\n}\n\n";
        }
        $r = [
            '# No dot file or dot directory; .well-known stays reachable',
            'RewriteRule (^|/)\.(?!well-known(/|$)) - [R=404,L]',
            '# No script below the root runs because its path was asked for',
            'RewriteCond %{DOCUMENT_ROOT}%{REQUEST_URI} -f',
            'RewriteRule ^/?.+/[^/]+\.(php[0-9]?|phtml|phar)$ - [R=404,L]',
        ];
        if (in_array('index_rest.php', $fc, true)) {
            $r[] = 'RewriteRule ^/?api/ /index_rest.php [L]';
            $r[] = 'RewriteRule ^/?index_rest\.php - [L]';
        }
        if (in_array('index_treemenu.php', $fc, true)) {
            $r[] = 'RewriteRule ^/?([^/]+/)?content/treemenu.* /index_treemenu.php [L]';
        }
        if (in_array('index_image.php', $fc, true)) {
            $r[] = 'RewriteCond %{DOCUMENT_ROOT}%{REQUEST_URI} !-f';
            $r[] = 'RewriteRule ^/?var/([^/]+/)?storage/images(-versioned)?/.* /index_image.php [L]';
            $r[] = 'RewriteRule ^/?([^/]+/)?content/image/ /index_image.php [L]';
            $r[] = 'RewriteRule ^/?index_image\.php - [L]';
        }
        foreach ([
            '^/?var/([^/]+/)?storage/images(-versioned)?/.*', '^/?var/([^/]+/)?storage/pdf/[A-Za-z0-9][A-Za-z0-9._-]*\.pdf$',
            '^/?var/([^/]+/)?storage/original/image/.+\.(png|jpe?g|gif|webp|svg)$', '^/?var/([^/]+/)?cache/(texttoimage|public)/.*',
            '^/?design/[^/]+/(stylesheets|images|javascript|fonts)/.*', '^/?share/icons/.*', '^/?extension/[^/]+/icons/[A-Za-z0-9_/-]+\.(svg|png|gif)$',
            '^/?extension/[^/]+/design/[^/]+/(stylesheets|flash|images|lib|javascripts?|fonts|vendor|media)/.*',
            '^/?packages/styles/.+/(stylesheets|images|javascript)/[^/]+/.*', '^/?packages/styles/.+/thumbnail/.*',
            '^/?var/storage/packages/.+\.(png|jpe?g|gif|webp)$', '^/?favicon\.ico', '^/?design/standard/images/favicon\.ico', '^/?robots\.txt',
            '^/?index\.js$', '^/?sw\.js$', '^/?w3c/p3p\.xml',
        ] as $re) {
            $r[] = "RewriteRule $re - [L]";
        }
        $r[] = '# Everything else, settings/, var/, vendor/ and composer.json included';
        $r[] = 'RewriteRule .* /index.php [L]';
        $o .= "rewrite  {\n  enable                  1\n  autoLoadHtaccess        0\n  logLevel                0\n  rules                   <<<END_rules\n"
            . implode("\n", $r) . "\n  END_rules\n}\n";
        return $o;
    }

    /** One PHP-FPM pool per site, its own master (a systemd unit of the installer), its own socket. @param Site $site */
    public static function fpm(array $site, string $pidFile, string $errorLog): string
    {
        return "; Exponential: {$site['server_name']}, written by exp-install (removed by exp-install uninstall)\n"
            . "[global]\npid = $pidFile\nerror_log = $errorLog\ndaemonize = no\n\n"
            . "[{$site['id']}]\nuser = {$site['php_user']}\ngroup = {$site['php_user']}\n"
            . "listen = {$site['socket']}\nlisten.owner = {$site['web_user']}\nlisten.group = " . ($site['web_group'] ?? $site['web_user']) . "\nlisten.mode = 0660\n"

            . "pm = dynamic\npm.max_children = 10\npm.start_servers = 2\npm.min_spare_servers = 1\npm.max_spare_servers = 4\n"
            . "pm.max_requests = 1000\nrequest_terminate_timeout = 300\ncatch_workers_output = yes\n"
            . "php_admin_value[memory_limit] = 512M\nphp_admin_value[date.timezone] = UTC\n"
            . implode('', array_map(fn ($k, $v) => "php_admin_value[$k] = \"" . addcslashes((string) $v, '"\\') . "\"\n", array_keys($site['php_admin'] ?? []), $site['php_admin'] ?? []));
    }

    /** The systemd unit that runs the site's PHP-FPM master. */
    public static function fpmUnit(string $id, string $fpmBinary, string $conf, string $root, bool $asRoot = false): string
    {
        return "[Unit]\nDescription=PHP-FPM for Exponential in $root (exp-install)\nAfter=network.target\n\n"
            . "[Service]\nType=simple\nExecStart=$fpmBinary --nodaemonize" . ($asRoot ? ' --allow-to-run-as-root' : '') . " --fpm-config $conf\nExecReload=/bin/kill -USR2 \$MAINPID\n"
            . "Restart=on-failure\n\n[Install]\nWantedBy=multi-user.target\n";
    }

    /** The front controllers an install has (older versions lack some). @return list<string> */
    public static function frontControllers(string $root): array
    {
        return array_values(array_filter(['index_rest.php', 'index_treemenu.php', 'index_image.php'], fn ($f) => is_file(rtrim($root, '/') . "/$f")));
    }
}
