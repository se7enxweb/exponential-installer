<?php

declare(strict_types=1);

namespace Exponential\Installer\Tests\Plan;

use Exponential\Installer\Host\Facts;
use Exponential\Installer\Plan\Plan;
use Exponential\Installer\Run\Report;
use Exponential\Installer\Run\RunResult;
use Exponential\Installer\Run\Uninstaller;
use Exponential\Installer\Stack\PortHandover;
use Exponential\Installer\Stack\Vhost;
use Exponential\Installer\Step\Action\StackServe;
use Exponential\Installer\Step\Action\StackSwitch;
use PHPUnit\Framework\TestCase;

/** exp-install server switch: the handover rules, the two-port moment, the distribution defaults, the report. */
final class StackSwitchTest extends TestCase
{
    private function site(array $extra = []): array
    {
        return $extra + ['id' => 'exp1a2b3c4d', 'root' => '/srv/exponential', 'server_name' => 'localhost', 'port' => 8087,
            'socket' => '/run/exp1a2b3c4d-fpm.sock', 'php_user' => 'www-data', 'web_user' => 'www-data'];
    }

    public function testTheRedirectTouchesOnlyThisHostsOwnAddressesInATableOfItsOwn(): void
    {
        $rules = PortHandover::ruleset('exp1a2b3c4d', 8087, 18087);
        self::assertStringStartsWith('table inet exp_switch_exp1a2b3c4d {', $rules);
        self::assertSame(2, substr_count($rules, 'fib daddr type local tcp dport 8087 redirect to :18087'), 'incoming and local connections, never outgoing ones');
        self::assertStringContainsString('type nat hook prerouting', $rules);
        self::assertStringContainsString('type nat hook output', $rules);
    }

    public function testListenersAreReadFromProcNotThroughTheRedirect(): void
    {
        $f = tempnam(sys_get_temp_dir(), 'tcp');
        file_put_contents($f, "  sl  local_address rem_address   st\n   0: 00000000:1F97 00000000:0000 0A 00000000:00000000\n   1: 0100007F:4E97 0100007F:1F97 01 00000000:00000000\n");
        self::assertTrue(PortHandover::listening(8087, $f));
        self::assertFalse(PortHandover::listening(20119, $f), 'an established connection is not a listener');
        unlink($f);
    }

    public function testDuringTheSwitchTheSiteAnswersOnBothPorts(): void
    {
        $apache = Vhost::apache($this->site(['extra_ports' => [18087]]));
        self::assertStringContainsString("Listen 8087\nListen 18087\n<VirtualHost *:8087 *:18087>", $apache);
        $nginx = Vhost::nginx($this->site(['extra_ports' => [18087]]));
        self::assertStringContainsString("listen 8087;\n    listen [::]:8087;\n    listen 18087;\n    listen [::]:18087;", $nginx);
        // the distribution's Listen 80 was taken out: the vhost declares it itself
        self::assertStringContainsString("Listen 80\n<VirtualHost *:80>", Vhost::apache($this->site(['port' => 80, 'listen_default' => true])));
        self::assertStringNotContainsString('Listen 80', Vhost::apache($this->site(['port' => 80])));
    }

    public function testDistributionDefaultsThatCollideAreCommentedOutNothingElse(): void
    {
        $ports = "Listen 80\n\n<IfModule ssl_module>\n\tListen 443\n</IfModule>\nListen 8080\n";
        $out = StackServe::withoutListen($ports, [80, 443], 'apache');
        self::assertStringContainsString("# exp-install (another web server holds this port): Listen 80\n", $out);
        self::assertStringContainsString("\t# exp-install (another web server holds this port): Listen 443\n", $out);
        self::assertStringContainsString("\nListen 8080\n", $out);
        $nginx = "    server {\n        listen       80;\n        listen       [::]:80;\n        listen 8080;\n        server_name  _;\n";
        $n = StackServe::withoutListen($nginx, [80], 'nginx');
        self::assertSame(2, substr_count($n, '# exp-install'));
        self::assertSame(1, substr_count($n, 'listen unix:/run/exp-install-nginx-default.sock;'), 'a server block with no listen would take port 80 after all');
        self::assertStringContainsString("        listen 8080;\n", $n);
        self::assertSame(['/etc/nginx/sites-enabled/default' => 'link'], StackServe::defaultListenFiles('nginx-fpm', 'apt'));
        self::assertSame(['/etc/apache2/ports.conf' => 'apache'], StackServe::defaultListenFiles('apache-fpm', 'apt'));
    }

    public function testUninstallPutsBackALinkTheSwitchTookOut(): void
    {
        $items = Uninstaller::plan('/nonexistent/site', ['installed' => ['path' => '/nonexistent/site'], 'services' => []],
            [['event' => 'changed', 'path' => '/etc/nginx/sites-enabled/default', 'link_target' => '/etc/nginx/sites-available/default']]);
        self::assertSame('relink', $items[0]['kind']);
        self::assertSame('ln -s /etc/nginx/sites-available/default /etc/nginx/sites-enabled/default', $items[0]['native']);
    }

    public function testSideUrlKeepsTheSitesPath(): void
    {
        self::assertSame('http://localhost:18087/site/', StackSwitch::withPort('http://localhost:8087/site/', 18087));
        self::assertSame('http://localhost:18087/', StackSwitch::withPort('http://localhost', 18087));
    }

    public function testASwitchUpdatesTheReportInsteadOfReplacingIt(): void
    {
        $dir = sys_get_temp_dir() . '/exp-switch-' . bin2hex(random_bytes(3));
        mkdir("$dir/site", 0700, true);
        $install = new RunResult('r1', true, [], [
            'code' => ['path' => "$dir/site"], 'install' => ['url' => 'http://localhost:8087', 'site_url' => 'http://localhost:8087/site/'],
            'serve' => ['engine' => 'php'], 'cron' => ['unit' => 'exp-cron-1234abcd'],
        ]);
        $base = Report::build($install, new Plan('quickstart', [], ['path' => "$dir/site", 'url' => 'http://localhost:8087']), Facts::fromArray([]), null);
        $switch = new RunResult('r2', true, [], ['switch' => [
            'engine' => 'nginx-fpm', 'drop_services' => ['web', 'php'],
            'services' => [['name' => 'web', 'kind' => 'nginx-fpm', 'commands' => ['stop' => 'nginx -s quit']], ['name' => 'php', 'kind' => 'php-fpm', 'commands' => ['stop' => 'kill 1']]],
        ]]);
        $after = $base->updatedBy($switch, 'server-switch');
        self::assertSame('nginx-fpm', $after->data['installed']['web']['engine']);
        self::assertSame(['web', 'php', 'cron'], array_column($after->data['services'], 'name'));
        self::assertSame('nginx -s quit', $after->data['services'][0]['commands']['stop']);
        self::assertSame('http://localhost:8087/site/', $after->data['access']['site'], 'everything else stays');
        self::assertSame('server-switch', $after->data['history'][0]['recipe']);
        $failed = $base->updatedBy(new RunResult('r3', false, [], [], 'switch', 'serve.failed', 'boom'), 'server-switch');
        self::assertSame('php', $failed->data['installed']['web']['engine'], 'a failed switch leaves the old stack in the report');
        @rmdir("$dir/site");
        @rmdir($dir);
    }

    public function testListenersWithoutSsComeFromProc(): void
    {
        $proc = sys_get_temp_dir() . '/exp-proc-' . bin2hex(random_bytes(3));
        mkdir("$proc/net", 0700, true);
        mkdir("$proc/42/fd", 0700, true);
        file_put_contents("$proc/net/tcp", "  sl  local_address rem_address   st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode\n"
            . "   0: 00000000:0050 00000000:0000 0A 00000000:00000000 00:00000000 00000000     0        0 777 1 0000000000000000 100 0 0 10 0\n");
        file_put_contents("$proc/42/comm", "apache2\n");
        symlink('socket:[777]', "$proc/42/fd/3");
        self::assertSame([80 => 'apache2'], \Exponential\Installer\Stack\StackChooser::procListeners($proc));
        unlink("$proc/42/fd/3");
        unlink("$proc/42/comm");
        unlink("$proc/net/tcp");
        rmdir("$proc/42/fd");
        rmdir("$proc/42");
        rmdir("$proc/net");
        rmdir($proc);
    }

    public function testFailoverHasHysteresisBothWays(): void
    {
        $s = [];
        foreach ([false, false] as $ok) {
            [$s, $a] = \Exponential\Installer\Stack\Failover::decide($s, $ok, true);
            self::assertNull($a);
        }
        [$s1, $a] = \Exponential\Installer\Stack\Failover::decide($s, true, true);
        self::assertNull($a);
        self::assertSame(0, $s1['fails'], 'one good check starts the count again');
        [$s, $a] = \Exponential\Installer\Stack\Failover::decide($s, false, false);
        self::assertNull($a, 'never to a fallback that is down itself');
        [$s, $a] = \Exponential\Installer\Stack\Failover::decide($s, false, true);
        self::assertSame('failover', $a);
        self::assertSame('fallback', $s['mode']);
        for ($n = 1; $n < 5; $n++) {
            [$s, $a] = \Exponential\Installer\Stack\Failover::decide($s, true, true);
            self::assertNull($a);
        }
        [$flap, $a] = \Exponential\Installer\Stack\Failover::decide($s, false, true);
        self::assertSame(0, $flap['oks'], 'a flapping primary does not come back');
        [$s, $a] = \Exponential\Installer\Stack\Failover::decide($s, true, true);
        self::assertSame('recover', $a);
        self::assertSame('primary', $s['mode']);
    }

    public function testTheWatchersOwnProbeGoesPastTheRedirect(): void
    {
        $rules = PortHandover::ruleset('exp1a2b3c4d', 8087, 28087, [61000, 61099]);
        self::assertStringContainsString("tcp sport 61000-61099 return\n        fib daddr type local tcp dport 8087 redirect to :28087", $rules);
        self::assertSame(1, substr_count($rules, 'sport'), 'only local connections (the output chain) may bypass');
        $u = \Exponential\Installer\Stack\Failover::units('exp1a2b3c4d', "'/php' '/exp-install' server failover check --path='/srv/x'", '/srv/x');
        self::assertStringContainsString('OnUnitActiveSec=10s', $u['timer']);
        self::assertStringContainsString('Type=oneshot', $u['service']);
    }

    public function testCaddyCarriesTheKernelsFrankenphpRulesNeverPhpServer(): void
    {
        $c = Vhost::caddy($this->site(['front_controllers' => ['index_rest.php', 'index_image.php']]), '/srv/exponential/var/exp-install/caddy-admin.sock');
        self::assertStringContainsString("\tadmin unix//srv/exponential/var/exp-install/caddy-admin.sock\n", $c);
        self::assertStringContainsString("http://:8087 {\n\troot * /srv/exponential\n", $c);
        self::assertStringNotContainsString('php_server', $c);
        self::assertStringContainsString('rewrite @image /index_image.php', $c);
        self::assertStringContainsString('rewrite @rest /index_rest.php', $c);
        self::assertStringNotContainsString('treemenu', $c, 'a front controller the version lacks is left out');
        self::assertStringContainsString('@front not path /index_rest.php /index_image.php', $c);
        self::assertStringContainsString("respond @dot 404", $c);
        self::assertStringContainsString('http://:8087, http://:18087 {', Vhost::caddy($this->site(['extra_ports' => [18087]]), '/a.sock'));
        $unit = \Exponential\Installer\Step\Action\CaddyServe::unit('exp1a2b3c4d', '/usr/local/lib/exp-install/frankenphp/1.13.6/frankenphp',
            \Exponential\Installer\Step\Action\CaddyServe::files('/srv/exponential'), '/srv/exponential', 'site');
        self::assertStringContainsString("User=site\n", $unit);
        self::assertStringContainsString('AmbientCapabilities=CAP_NET_BIND_SERVICE', $unit);
        self::assertStringContainsString('reload --config /srv/exponential/var/exp-install/Caddyfile --adapter caddyfile --address unix//srv/exponential/var/exp-install/caddy-admin.sock', $unit);
    }

    public function testAReloadMeetsNoConnectionTheyWaitASecondInstead(): void
    {
        $h = PortHandover::holdRuleset('exp1a2b3c4d', 18087);
        self::assertStringStartsWith('table inet exp_hold_exp1a2b3c4d {', $h);
        self::assertSame(2, substr_count($h, 'tcp dport 18087 tcp sport != 61000-61099 ct state new drop'), 'incoming and local; the switch\'s own probes pass');
        self::assertStringContainsString('type filter hook input', $h);
    }

    public function testFoldersThePackageManagerMadeGoAfterThePackagesWhenEmpty(): void
    {
        $events = [
            ['event' => 'created', 'kind' => 'dir', 'path' => '/nonexistent/site'],
            ['event' => 'created', 'kind' => 'dirs', 'dirs' => ['/usr/share/vim/vimfiles', '/home/x', '/usr/lib64/nginx'], 'by' => 'the web server packages'],
            ['event' => 'created', 'kind' => 'packages', 'pm' => 'dnf', 'packages' => ['nginx-core']],
        ];
        $kinds = array_column(Uninstaller::plan('/nonexistent/site', ['services' => []], $events), 'kind');
        self::assertSame(['packages', 'dirs'], $kinds);
        $items = Uninstaller::plan('/nonexistent/site', ['services' => []], $events);
        self::assertSame(['/usr/share/vim/vimfiles', '/usr/lib64/nginx'], $items[1]['data']['dirs'], 'never outside the package manager\'s places');
    }

    public function testEveryStackIsATargetAndVelocityMovesThroughABridge(): void
    {
        self::assertSame(['apache-fpm', 'nginx-fpm', 'openlitespeed', 'caddy-frankenphp', 'qbix'], StackSwitch::TARGETS);
        self::assertSame('vhost', StackSwitch::kind('openlitespeed'));
        self::assertSame('vhost', StackSwitch::kind('nginx-fpm'));
        self::assertSame('caddy', StackSwitch::kind('caddy-frankenphp'));
        self::assertSame('velocity', StackSwitch::kind('qbix'));
        self::assertContains('caddy-frankenphp', StackSwitch::SOURCES);
        self::assertSame('Exponential Velocity', StackSwitch::label('qbix'));
        $bridge = StackSwitch::bridgeCommand('/usr/bin/php', 18089);
        self::assertSame(['-S', '0.0.0.0:18089', 'index.php'], array_slice($bridge, -3), 'redirected connections from outside arrive on the host address');
    }

    public function testVelocitysPortBlockIsReplacedNeverStacked(): void
    {
        $t = \Exponential\Installer\Step\Action\ExponentialServe::withPort('', 'ServerSettings', 18087);
        self::assertStringContainsString("[ServerSettings]\n# written by exp-install: the site's URL uses this port\nPort=18087\n", $t);
        $t = \Exponential\Installer\Step\Action\ExponentialServe::withPort($t, 'ServerSettings', 8087);
        self::assertSame(1, substr_count($t, '[ServerSettings]'));
        self::assertStringContainsString('Port=8087', $t);
        self::assertStringNotContainsString('Port=18087', $t);
        $own = "<?php /* #?ini charset=\"utf-8\"?\n\n[ServerSettings]\nWorkers=8\n\n*/ ?>\n";
        $t = \Exponential\Installer\Step\Action\ExponentialServe::withPort($own, 'ServerSettings', 18087);
        $back = \Exponential\Installer\Step\Action\ExponentialServe::withPort($t, 'ServerSettings', null);
        self::assertSame($own, $back, 'the default port again: only the installer\'s block goes, the owner\'s settings stay');
    }

    public function testAVelocityServiceCarriesTheKernelsCommands(): void
    {
        $s = Report::velocityService('/srv/exponential', '/usr/bin/php', 'qbix', 8087, true);
        self::assertSame('web', $s['name']);
        self::assertStringContainsString('exp:velocity stop --engine=qbix --allow-root-user', $s['commands']['stop']);
        self::assertStringContainsString('on port 8087', $s['what']);
    }
}
