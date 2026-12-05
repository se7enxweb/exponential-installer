<?php

declare(strict_types=1);

namespace Exponential\Installer\Tests\Plan;

use Exponential\Installer\Run\Uninstaller;
use Exponential\Installer\Stack\Vhost;
use Exponential\Installer\Step\Action\StackServe;
use PHPUnit\Framework\TestCase;

/** The Apache and nginx stacks: their configuration, their place per distribution, and how they are taken out. */
final class StackServeTest extends TestCase
{
    private function site(array $extra = []): array
    {
        return $extra + ['id' => 'exp1a2b3c4d', 'root' => '/srv/exponential', 'server_name' => 'localhost', 'port' => 8087,
            'socket' => '/run/exp1a2b3c4d-fpm.sock', 'php_user' => 'www-data', 'web_user' => 'www-data'];
    }

    public function testApacheCarriesTheVersionsOwnRulesWithoutHtaccess(): void
    {
        $conf = Vhost::apache($this->site(['htaccess' => "RewriteEngine On\nRewriteRule ^api/ index_rest.php [L]"]));
        self::assertStringContainsString("Listen 8087\n<VirtualHost *:8087>", $conf);
        self::assertStringContainsString('AllowOverride None', $conf);
        self::assertStringContainsString('        RewriteRule ^api/ index_rest.php [L]', $conf);
        self::assertStringContainsString('SetHandler "proxy:unix:/run/exp1a2b3c4d-fpm.sock|fcgi://localhost"', $conf);
        self::assertStringContainsString('RewriteRule ^ index.php [L]', Vhost::apache($this->site()), 'no .htaccess_root: the essential rule');
        $tls = Vhost::apache($this->site(['tls' => ['cert' => '/etc/ssl/a.pem', 'key' => '/etc/ssl/a.key']]));
        self::assertStringContainsString('<VirtualHost *:443>', $tls);
        self::assertStringContainsString('SSLCertificateFile /etc/ssl/a.pem', $tls);
        self::assertStringNotContainsString('Listen 443', $tls);
    }

    public function testNginxLeavesOutFrontControllersAnOlderVersionLacks(): void
    {
        $new = Vhost::nginx($this->site());
        self::assertStringContainsString('fastcgi_param SCRIPT_FILENAME $document_root/index_image.php', $new);
        self::assertStringContainsString('try_files $uri /index_image.php$is_args$args', $new);
        self::assertStringContainsString('listen 8087;', $new);
        self::assertStringContainsString('fastcgi_pass unix:/run/exp1a2b3c4d-fpm.sock;', $new);
        $old = Vhost::nginx($this->site(['front_controllers' => ['index_treemenu.php']]));
        self::assertStringNotContainsString('index_image.php', $old);
        self::assertStringNotContainsString('index_rest.php', $old);
        self::assertStringContainsString('index_treemenu.php', $old);
        self::assertStringContainsString('location ~ ^/var/([^/]+/)?storage/images(-versioned)?/ { try_files $uri =404; }', $old);
        // two sites in one http block: their header maps do not clash
        self::assertStringContainsString('$exp_exp1a2b3c4d_xcto', $new);
    }

    public function testThePoolRunsAsTheOwnerOnItsOwnSocket(): void
    {
        $pool = Vhost::fpm($this->site(['php_user' => 'site']), '/run/x.pid', '/srv/exponential/var/log/php-fpm.log');
        self::assertStringContainsString("[exp1a2b3c4d]\nuser = site\ngroup = site\nlisten = /run/exp1a2b3c4d-fpm.sock\nlisten.owner = www-data", $pool);
        self::assertStringContainsString('--allow-to-run-as-root', Vhost::fpmUnit('x', '/usr/sbin/php-fpm8.3', '/c', '/r', true));
        self::assertStringNotContainsString('--allow-to-run-as-root', Vhost::fpmUnit('x', '/usr/sbin/php-fpm8.3', '/c', '/r'));
    }

    public function testWhereThingsGoPerDistribution(): void
    {
        self::assertSame('/etc/apache2/sites-available/expX.conf', StackServe::layout('apache-fpm', 'apt', 'expX')['vhost']);
        self::assertSame('/etc/httpd/conf.d/expX.conf', StackServe::layout('apache-fpm', 'dnf', 'expX')['vhost']);
        self::assertSame('/etc/nginx/http.d/expX.conf', StackServe::layout('nginx-fpm', 'apk', 'expX')['vhost']);
        // without systemd the RHEL family's apachectl cannot start Apache (it calls systemctl): httpd itself does
        self::assertSame(['httpd', '-k', 'start'], StackServe::layout('apache-fpm', 'dnf', 'expX')['start']);
        self::assertSame(['httpd', '-t'], StackServe::layout('apache-fpm', 'dnf', 'expX')['test']);
        self::assertSame(['package' => 'php8.3-fpm', 'binary' => '/usr/sbin/php-fpm8.3'], StackServe::systemFpm('apt', '8.3.6'));
        self::assertSame(['package' => 'php-fpm', 'binary' => '/usr/sbin/php-fpm'], StackServe::systemFpm('dnf', '8.3.6'));
    }

    public function testUninstallTakesOutTheSiteButNeverStopsASharedWebServer(): void
    {
        $report = ['services' => [
            ['name' => 'web', 'shared' => true, 'commands' => ['stop' => 'systemctl stop nginx', 'reload' => 'systemctl reload nginx']],
            ['name' => 'php', 'commands' => ['stop' => 'systemctl stop exp1a2b3c4d-fpm']],
        ]];
        $events = [
            ['event' => 'created', 'kind' => 'packages', 'pm' => 'apt', 'packages' => ['nginx', 'nginx-common', 'php8.3-fpm']],
            ['event' => 'created', 'kind' => 'files', 'files' => ['/etc/systemd/system/exp1a2b3c4d-fpm.service'], 'unit' => 'exp1a2b3c4d-fpm.service'],
            ['event' => 'created', 'kind' => 'files', 'files' => ['/etc/nginx/conf.d/exp1a2b3c4d.conf', '/etc/passwd']],
        ];
        // nginx was there before: only the site goes, nginx reloads
        $events[0]['packages'] = ['nginx-extras-not-the-server', 'php8.3-fpm'];
        $items = Uninstaller::plan('/nonexistent/site', $report, $events);
        self::assertSame(['stop', 'files', 'files', 'reload', 'packages', 'release'], array_column($items, 'kind'));
        self::assertSame('systemctl stop exp1a2b3c4d-fpm', $items[0]['native'], 'the site\'s own PHP-FPM is stopped; nginx is not');
        self::assertSame(['/etc/nginx/conf.d/exp1a2b3c4d.conf'], $items[1]['data']['files'], 'never a file the installer did not write');
        self::assertSame('apt-get purge -y nginx-extras-not-the-server php8.3-fpm', $items[4]['native']);
        // the installer brought nginx: it stops before its packages go, and is not reloaded
        $events[0]['packages'] = ['nginx', 'nginx-common', 'php8.3-fpm'];
        $report['services'][0]['kind'] = 'nginx-fpm';
        $items = Uninstaller::plan('/nonexistent/site', $report, $events);
        self::assertSame(['stop', 'stop', 'files', 'files', 'packages', 'release'], array_column($items, 'kind'));
        self::assertSame('systemctl stop nginx 2>/dev/null || nginx -s quit', $items[0]['native']);
    }
}
