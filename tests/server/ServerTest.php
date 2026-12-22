<?php

declare(strict_types=1);

namespace Exponential\Installer\Tests\Server;

use PHPUnit\Framework\TestCase;

/**
 * The server extension's statistics, abuse and report classes on SQLite (DB-less: no Exponential needed): no IP
 * is stored, salts are dropped after the retention, aggregates are idempotent, abuse blocks and expires, the report
 * validator refuses anything outside the schema, and a verification-failure spike alerts once.
 */
final class ServerTest extends TestCase
{
    private \expInstallerPdoDb $db;

    public static function setUpBeforeClass(): void
    {
        $dir = dirname(__DIR__, 2) . '/server/expinstaller/classes';
        foreach (['expinstallerdb', 'expinstallerrequest', 'expinstallerstats', 'expinstallersecurity', 'expinstallerabuse', 'expinstallerreport'] as $f) {
            require_once "$dir/$f.php";
        }
    }

    protected function setUp(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec((string) file_get_contents(dirname(__DIR__, 2) . '/server/expinstaller/sql/sqlite/schema.sql'));
        $this->db = new \expInstallerPdoDb($pdo);
    }

    private function event(\expInstallerStats $s, string $route, string $ip, int $time, array $extra = []): string
    {
        return $s->record($extra + ['route' => $route, 'ip' => $ip, 'time' => $time, 'user_agent' => 'exp-install-sh/0.1.0 (linux; x86_64; php 8.3; sh; stable)', 'country' => 'DE']);
    }

    public function testUserAgentParsing(): void
    {
        $ua = \expInstallerRequest::parseUserAgent('exp-install/0.2.1 (darwin; aarch64; php 8.4; phar; beta)');
        self::assertSame(['client' => 'installer', 'installer_version' => '0.2.1', 'os' => 'darwin', 'arch' => 'aarch64', 'php' => '8.4', 'channel' => 'beta'], $ua);
        self::assertSame('curl', \expInstallerRequest::parseUserAgent('curl/8.5.0')['client']);
        self::assertSame('bot', \expInstallerRequest::parseUserAgent('zgrab/0.x')['client']);
        self::assertSame('installer.sh', \expInstallerRequest::route('/installer.sh'));
        self::assertSame('install.ps1', \expInstallerRequest::route('/install.ps1'));
        self::assertSame('installer.bat', \expInstallerRequest::route('/installer.bat'));
        self::assertSame('launcher', \expInstallerRequest::route('/dl/exp-install-0.1.0.phar'));
        self::assertTrue(\expInstallerRequest::isScannerPath('/.env'));
        self::assertFalse(\expInstallerRequest::isScannerPath('/api/v1/manifest'));
    }

    public function testNoIpIsStoredAndSaltsExpire(): void
    {
        $s = new \expInstallerStats($this->db);
        $t = gmmktime(12, 0, 0, 11, 1, 2026);
        $this->event($s, 'installer.sh', '203.0.113.7', $t);
        $this->event($s, 'installer.sh', '2001:db8::1', $t);
        $dump = json_encode($this->db->rows('SELECT * FROM expinstaller_event'));
        self::assertStringNotContainsString('203.0.113.7', (string) $dump);
        self::assertStringNotContainsString('2001:db8', (string) $dump);
        // same IP, other day: other hash (no linking across days)
        $h1 = $this->event($s, 'manifest', '203.0.113.7', $t);
        $h2 = $this->event($s, 'manifest', '203.0.113.7', $t + 86400);
        self::assertNotSame($h1, $h2);
        $deleted = $s->retention($t + 40 * 86400);
        self::assertSame(4, $deleted['expinstaller_event']);
        self::assertSame(2, $deleted['expinstaller_salt']);
        self::assertSame([], $this->db->rows('SELECT * FROM expinstaller_salt'));
    }

    public function testAggregatesAreIdempotentAndCountUniques(): void
    {
        $s = new \expInstallerStats($this->db);
        $t = gmmktime(12, 0, 0, 11, 1, 2026);
        foreach (['198.51.100.1', '198.51.100.1', '198.51.100.2'] as $ip) {
            $this->event($s, 'installer.sh', $ip, $t);
        }
        $this->event($s, 'launcher', '198.51.100.2', $t, ['version' => '0.1.0']);
        $s->aggregate('2026-11-01');
        $first = $this->db->rows('SELECT COUNT(*) AS n FROM expinstaller_daily')[0]['n'];
        $s->aggregate('2026-11-01');
        self::assertSame($first, $this->db->rows('SELECT COUNT(*) AS n FROM expinstaller_daily')[0]['n']);
        $route = $s->totals('route', 'route', '2026-11-01', '2026-11-01');
        self::assertSame(['key' => 'installer.sh', 'hits' => 3, 'uniques' => 2], $route[0]);
        $funnel = array_column($s->totals('funnel', 'stage', '2026-11-01', '2026-11-01'), 'hits', 'key');
        self::assertSame(3, $funnel['1-script']);
        self::assertSame(1, $funnel['3-launcher']);
        $s->retention(gmmktime(12, 0, 0, 12, 31, 2026));
        self::assertNotSame([], $s->series('route', '2026-11-01', '2026-11-01'), 'aggregates stay after the raw rows are gone');
    }

    public function testInternalSourcesMatchAddressesAndNetworks(): void
    {
        $sources = ['192.0.2.10', '198.51.100.0/24', '2001:db8:1::/64', '203.0.113.128/25', 'not an address', '10.0.0.0/99'];
        self::assertTrue(\expInstallerRequest::inSources('192.0.2.10', $sources));
        self::assertFalse(\expInstallerRequest::inSources('192.0.2.11', $sources));
        self::assertTrue(\expInstallerRequest::inSources('198.51.100.200', $sources));
        self::assertTrue(\expInstallerRequest::inSources('2001:db8:1::dc4', $sources));
        self::assertTrue(\expInstallerRequest::inSources('2001:DB8:1:0:a97:98ff:fe7e:630f', $sources));
        self::assertFalse(\expInstallerRequest::inSources('2001:db8:2::1', $sources));
        self::assertTrue(\expInstallerRequest::inSources('203.0.113.200', $sources));
        self::assertFalse(\expInstallerRequest::inSources('203.0.113.100', $sources));
        self::assertFalse(\expInstallerRequest::inSources('10.1.2.3', $sources), 'an invalid prefix never matches');
        self::assertFalse(\expInstallerRequest::inSources('', $sources));
        self::assertFalse(\expInstallerRequest::inSources('192.0.2.10', []));
    }

    public function testInternalRequestsStayOutOfThePublicFigures(): void
    {
        $s = new \expInstallerStats($this->db, ['198.51.100.0/24', '2001:db8:1::/64', ' ']);
        $t = gmmktime(12, 0, 0, 11, 1, 2026);
        $this->event($s, 'launcher', '203.0.113.9', $t, ['version' => '0.1.0']);
        $this->event($s, 'installer.sh', '203.0.113.9', $t);
        // our own automation: by its address (v4 and v6) or because it says so
        $this->event($s, 'launcher', '198.51.100.5', $t, ['version' => '0.1.0']);
        $this->event($s, 'launcher', '2001:db8:1::5', $t, ['version' => '0.1.0']);
        $this->event($s, 'launcher', '203.0.113.10', $t, ['version' => '0.1.0', 'internal' => true]);
        $this->event($s, 'installer.sh', '198.51.100.6', $t);
        self::assertSame(4, (int) $this->db->rows('SELECT COUNT(*) AS n FROM expinstaller_event WHERE internal = 1')[0]['n']);
        $s->aggregate('2026-11-01');
        $funnel = array_column($s->totals('funnel', 'stage', '2026-11-01', '2026-11-01'), 'hits', 'key');
        self::assertSame(1, $funnel['3-launcher']);
        self::assertSame(1, $funnel['1-script']);
        $route = array_column($s->totals('route', 'route', '2026-11-01', '2026-11-01'), 'hits', 'key');
        self::assertSame(1, $route['launcher']);
        self::assertSame(1, $route['installer.sh']);
        self::assertSame(1, array_column($s->totals('launcher_version', 'version', '2026-11-01', '2026-11-01'), 'hits', 'key')['0.1.0']);
        $internal = array_column($s->totals('internal', 'route', '2026-11-01', '2026-11-01'), 'hits', 'key');
        self::assertSame(3, $internal['launcher']);
        self::assertSame(1, $internal['installer.sh']);
        self::assertNotContains('internal', \expInstallerStats::PUBLIC_METRICS);
        // admin metrics still see every request
        self::assertSame(6, array_sum(array_column($s->totals('route_status', 'route', '2026-11-01', '2026-11-01'), 'hits')));
    }

    public function testAbuseThrottlesAndBlocksExpire(): void
    {
        $s = new \expInstallerStats($this->db);
        $sec = new \expInstallerSecurity($this->db);
        $abuse = new \expInstallerAbuse($this->db, $sec);
        $abuse->limits['burst_binary'] = 3;
        $t = gmmktime(12, 0, 0, 11, 1, 2026);
        $decision = null;
        for ($i = 0; $i < 5; $i++) {
            $h = $this->event($s, 'launcher', '192.0.2.9', $t + $i);
            $decision = $abuse->decide($h, 64500, 'DE', 'launcher', '', $t + $i);
        }
        self::assertSame(429, $decision['status']);
        self::assertSame('burst', $this->db->rows('SELECT reason FROM expinstaller_block')[0]['reason']);
        self::assertSame('burst', $this->db->rows("SELECT type FROM expinstaller_security WHERE type = 'burst'")[0]['type']);
        $later = $this->event($s, 'launcher', '192.0.2.9', $t + 2000);
        self::assertNull($abuse->decide($later, 64500, 'DE', 'launcher', '', $t + 2000), 'the block expired');
    }

    public function testHotlinkAndBadNetworkAreLogged(): void
    {
        $s = new \expInstallerStats($this->db);
        $abuse = new \expInstallerAbuse($this->db, new \expInstallerSecurity($this->db));
        $abuse->badAsns = [64666];
        $t = gmmktime(12, 0, 0, 11, 1, 2026);
        $h = $this->event($s, 'php', '192.0.2.50', $t, ['referer' => 'https://elsewhere.example/page']);
        $abuse->decide($h, 64666, 'DE', 'php', 'elsewhere.example', $t);
        $types = array_column($this->db->rows('SELECT type FROM expinstaller_security'), 'type');
        sort($types);
        self::assertSame(['bad-network', 'hotlink'], $types);
    }

    public function testVerifyFailureSpikeAlertsOnceAnHour(): void
    {
        $alerts = [];
        $state = sys_get_temp_dir() . '/expi-alert-' . bin2hex(random_bytes(3));
        $sec = new \expInstallerSecurity($this->db, $state);
        $sec->alerter = function (string $subject) use (&$alerts): void {
            $alerts[] = $subject;
        };
        $t = time();
        for ($i = 0; $i < 8; $i++) {
            $sec->record('verify-failure', str_repeat('a', 64), 0, '', ['mirror' => 'install.exponential.earth'], $t + $i);
        }
        self::assertCount(1, $alerts);
        self::assertStringContainsString('possible MITM', $alerts[0]);
        @unlink($state);
    }

    public function testReportValidator(): void
    {
        $good = ['kind' => 'outcome', 'schema' => 1, 'install_id' => str_repeat('a', 32), 'recipe' => 'quickstart', 'ok' => true, 'installer' => '0.1.0',
                 'os' => 'linux', 'arch' => 'x86_64', 'php' => '8.3', 'steps' => [['id' => 'code', 'state' => 'ok', 'ms' => 12]]];
        self::assertNotNull(\expInstallerReport::parse((string) json_encode($good)));
        self::assertNull(\expInstallerReport::parse((string) json_encode($good + ['hostname' => 'box'])), 'unknown fields are refused');
        self::assertNull(\expInstallerReport::parse((string) json_encode(['steps' => [['id' => '/etc', 'state' => 'ok', 'ms' => 1]]] + $good)));
        self::assertNull(\expInstallerReport::parse(str_repeat('x', 5000)));
        $vf = ['kind' => 'verify-failure', 'schema' => 1, 'installer' => '0.1.0', 'check' => 'checksum', 'object' => 'launcher', 'mirror' => 'install.exponential.earth', 'expected' => str_repeat('a', 64), 'received' => str_repeat('b', 64)];
        self::assertNotNull(\expInstallerReport::parse((string) json_encode($vf)));
    }

    /** The client's payloads (built by exp-install) pass the server's validator: one contract. */
    public function testClientPayloadsPassTheServerValidator(): void
    {
        $run = new \Exponential\Installer\Run\RunResult('r', false, ['code' => ['state' => 'ok', 'seconds' => 1.0, 'detail' => ''], 'install' => ['state' => 'fail', 'seconds' => 2.0, 'detail' => '']], [], 'install', 'db.connect', 'x');
        $p = \Exponential\Installer\Telemetry\Payload::outcome($run, \Exponential\Installer\Tests\Fixtures::facts(), 'quickstart', str_repeat('b', 32), ['mode' => 'quickstart', 'db' => 'sqlite', 'engine' => 'qbix']);
        self::assertNotNull(\expInstallerReport::parse((string) json_encode($p)));
        $v = \Exponential\Installer\Telemetry\Payload::verifyFailure('signature', 'manifest', 'install.exponential.earth', '', str_repeat('c', 64));
        self::assertNotNull(\expInstallerReport::parse((string) json_encode($v)));
    }
}
