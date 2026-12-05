<?php

declare(strict_types=1);

namespace Exponential\Installer\Tests\Plan;

use Exponential\Installer\Run\Uninstaller;
use Exponential\Installer\Stack\Vhost;
use Exponential\Installer\Step\Action\StackServe;
use PHPUnit\Framework\TestCase;

/** The openlitespeed stack: its configuration, its repository, and what uninstall takes back. */
final class OpenLiteSpeedTest extends TestCase
{
    private function site(array $extra = []): array
    {
        return $extra + ['id' => 'exp1a2b3c4d', 'root' => '/srv/exponential', 'server_name' => 'localhost', 'port' => 8087,
            'socket' => '/run/exp1a2b3c4d-fpm.sock', 'php_user' => 'www-data', 'web_user' => 'nobody', 'web_group' => 'nogroup',
            'front_controllers' => ['index_rest.php', 'index_treemenu.php', 'index_image.php']];
    }

    public function testTheServerFileMapsOneListenerPerPortToTheSite(): void
    {
        $conf = Vhost::olsServer($this->site(['extra_ports' => [18087]]), '/usr/local/lsws/conf/vhosts/exp1a2b3c4d/vhconf.conf');
        self::assertStringContainsString("virtualHost exp1a2b3c4d {\n    vhRoot                   /srv/exponential/\n    configFile               /usr/local/lsws/conf/vhosts/exp1a2b3c4d/vhconf.conf\n", $conf);
        self::assertStringContainsString("listener exp1a2b3c4d_8087 {\n    address                  *:8087\n", $conf);
        self::assertStringContainsString("listener exp1a2b3c4d_18087 {\n    address                  *:18087\n", $conf);
        self::assertSame(2, substr_count($conf, 'map                      exp1a2b3c4d *'));
        self::assertSame(1, substr_count(Vhost::olsServer($this->site(), '/x/vhconf.conf'), 'listener '));
    }

    public function testTheVirtualHostCarriesTheKernelsRulesAndReachesPhpFpm(): void
    {
        $v = Vhost::olsVhost($this->site());
        self::assertStringContainsString("type                    fcgi\n  address                 uds://run/exp1a2b3c4d-fpm.sock\n", $v, 'PHP through the site\'s PHP-FPM pool');
        self::assertStringContainsString('add                     fcgi:exp1a2b3c4d php', $v);
        self::assertStringContainsString('RewriteRule (^|/)\.(?!well-known(/|$)) - [R=404,L]', $v);
        self::assertStringContainsString('RewriteRule ^/?api/ /index_rest.php [L]', $v);
        self::assertStringContainsString('RewriteRule ^/?design/[^/]+/(stylesheets|images|javascript|fonts)/.* - [L]', $v);
        self::assertStringEndsWith("RewriteRule .* /index.php [L]\n  END_rules\n}\n", $v);
        self::assertStringContainsString("context /settings/ {\n  allowBrowse             0\n}", $v);
        $old = Vhost::olsVhost($this->site(['front_controllers' => []]));
        self::assertStringNotContainsString('index_rest.php', $old, 'an older version without the front controller');
        self::assertStringNotContainsString('index_image.php', $old);
    }

    public function testThePoolSocketGoesToTheWebServersGroup(): void
    {
        $fpm = Vhost::fpm($this->site(), '/run/x.pid', '/tmp/x.log');
        self::assertStringContainsString("listen.owner = nobody\nlisten.group = nogroup\n", $fpm);
        self::assertSame('nogroup', StackServe::layout('openlitespeed', 'apt', 'exp1a2b3c4d')['web_group']);
        self::assertSame('nobody', StackServe::layout('openlitespeed', 'dnf', 'exp1a2b3c4d')['web_group']);
    }

    public function testConfigFilesAreTheServerFileAndTheVhconf(): void
    {
        $l = StackServe::layout('openlitespeed', 'apt', 'exp1a2b3c4d');
        $files = StackServe::configFiles('openlitespeed', $l, $this->site());
        self::assertSame(['/usr/local/lsws/conf/vhosts/exp1a2b3c4d/vhconf.conf', '/usr/local/lsws/conf/exp-install/exp1a2b3c4d.conf'], array_keys($files));
        self::assertSame(['/usr/local/lsws/bin/openlitespeed', '-t'], $l['test']);
        self::assertSame(['/usr/local/lsws/bin/lswsctrl', 'restart'], $l['reload'], 'a graceful restart');
        foreach (array_keys($files) as $f) {
            self::assertTrue(Uninstaller::removableFile($f), $f);
        }
        foreach (['/etc/apt/keyrings/exp-install-litespeed.gpg', '/etc/apt/sources.list.d/exp-install-litespeed.list', '/etc/yum.repos.d/exp-install-litespeed.repo', '/etc/pki/rpm-gpg/RPM-GPG-KEY-exp-install-litespeed'] as $f) {
            self::assertTrue(Uninstaller::removableFile($f), $f);
        }
        self::assertFalse(Uninstaller::removableFile('/usr/local/lsws/conf/httpd_config.conf'), 'the server configuration is never removed, only its include line');
    }

    public function testTheRepositoryKeysArePinned(): void
    {
        foreach (StackServe::LITESPEED_REPO as $r) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $r['sha256']);
            self::assertStringStartsWith('https://rpms.litespeedtech.com/', $r['key']);
        }
    }

    public function testUninstallTakesTheIncludeLineOutOnlyWhenNoOtherSiteIsLeft(): void
    {
        $text = "listener Default {\n    address *:8088\n}\n";
        $added = rtrim($text, "\n") . "\n\n# exp-install: the Exponential sites it set up\n" . StackServe::OLS_INCLUDE . "\n";
        self::assertSame($text, Uninstaller::withoutLine($added, StackServe::OLS_INCLUDE, '# exp-install: the Exponential sites it set up'));
        $items = Uninstaller::plan('/nonexistent/site', ['installed' => ['path' => '/nonexistent/site'], 'services' => []],
            [['event' => 'changed', 'path' => '/usr/local/lsws/conf/httpd_config.conf', 'line_added' => StackServe::OLS_INCLUDE, 'unless_dir_has' => '/usr/local/lsws/conf/exp-install', 'own' => '/usr/local/lsws/conf/exp-install/exp1a2b3c4d.conf']]);
        self::assertSame('unline', $items[0]['kind']);
        $plan = Uninstaller::plan('/nonexistent/site', ['installed' => ['path' => '/nonexistent/site'], 'services' => []],
            [['event' => 'created', 'kind' => 'packages', 'pm' => 'apt', 'packages' => ['openlitespeed', 'lsphp83']]]);
        self::assertStringContainsString('lswsctrl stop', $plan[0]['native'], 'OpenLiteSpeed the installer brought stops before its packages go');
    }

    public function testWarningsOfTheConfigurationTestAreNoFailure(): void
    {
        $warn = new \Exponential\Installer\Support\ProcessResult(1, '', "[WARN] [5433] [config:server:vhosts:vhost:exp1] Uid of /srv/exponential/ is 0, smaller than minimum requirement 11, use server uid!\n");
        self::assertTrue(StackServe::configOk('openlitespeed', $warn));
        self::assertFalse(StackServe::configOk('openlitespeed', new \Exponential\Installer\Support\ProcessResult(1, '', "[ERROR] [config] unknown key\n")));
        self::assertFalse(StackServe::configOk('nginx-fpm', $warn));
    }
}
