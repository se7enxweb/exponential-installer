<?php

declare(strict_types=1);

namespace Exponential\Installer\Tests\Telemetry;

use Exponential\Installer\Kernel;
use Exponential\Installer\Run\RunResult;
use Exponential\Installer\Support\Http;
use Exponential\Installer\Telemetry\ErrorClass;
use Exponential\Installer\Telemetry\Payload;
use Exponential\Installer\Telemetry\Settings;
use Exponential\Installer\Tests\Fixtures;
use PHPUnit\Framework\TestCase;

final class TelemetryTest extends TestCase
{
    public function testOutcomeHoldsOnlySchemaFieldsAndNoPersonalData(): void
    {
        $run = new RunResult('r', false, ['code' => ['state' => 'ok', 'seconds' => 1.5, 'detail' => '/home/alice/site'], 'install' => ['state' => 'fail', 'seconds' => 2.0, 'detail' => 'db at secret.host.example failed']], [], 'install', ErrorClass::DATABASE, 'Access denied for user alice@secret.host.example');
        $facts = Fixtures::facts(['distro' => 'Ubuntu; rm -rf /', 'php_version' => '8.3.14-1+ubuntu22.04.1+deb.sury.org+1']);
        $p = Payload::outcome($run, $facts, 'quickstart', str_repeat('a', 32), ['mode' => 'quickstart', 'db' => 'sqlite', 'engine' => 'php']);
        self::assertSame([], Payload::validate($p));
        $json = json_encode($p) ?: '';
        foreach (['alice', 'secret.host', '/home', 'Access denied', 'rm -rf'] as $leak) {
            self::assertStringNotContainsString($leak, $json);
        }
        self::assertSame('db.connect', $p['error_class']);
        self::assertSame('8.3.14', $p['php']);
    }

    public function testVerifyFailureIsMinimal(): void
    {
        $p = Payload::verifyFailure('checksum', 'launcher', 'Install.Exponential.Earth', str_repeat('a', 64), 'not-hex!');
        self::assertSame([], Payload::validate($p));
        self::assertSame(['kind', 'schema', 'installer', 'check', 'object', 'mirror', 'expected', 'received'], array_keys($p));
        self::assertSame('', $p['received']);
    }

    public function testOptInNeverPreTicked(): void
    {
        $file = sys_get_temp_dir() . '/expi-tel-' . bin2hex(random_bytes(3)) . '/t.json';
        $s = Settings::load($file);
        self::assertFalse($s->enabled([]), 'not asked = off');
        self::assertFalse($s->asked());
        self::assertTrue($s->enabled(['EXP_INSTALL_TELEMETRY' => '1'], true), 'CI opt-in by variable');
        $s->set(true);
        self::assertTrue(Settings::load($file)->enabled([]));
        self::assertFalse(Settings::load($file)->enabled([], true), '--yes and CI: off unless EXP_INSTALL_TELEMETRY=1');
        self::assertSame('0600', substr(sprintf('%o', fileperms($file)), -4));
        $s->set(false);
        self::assertStringNotContainsString('install_id', (string) file_get_contents($file), 'turning off forgets the id');
        unlink($file);
        rmdir(dirname($file));
    }

    public function testRunStartAndResultShareOneRunIdAndValidate(): void
    {
        $id = Settings::runId();
        $start = Payload::run($id, 'install', ['start'], '6.0.15', false, ['php' => '8.5.1-dev', 'db' => 'sqlite']);
        $end = Payload::run($id, 'install', Payload::resultEvents(true, 'install'), 'v6.0.15', true, ['php' => '8.5.1', 'db' => 'pgsql']);
        self::assertNotNull($start);
        self::assertNotNull($end);
        self::assertSame([], Payload::validate($start));
        self::assertSame([], Payload::validate($end));
        self::assertSame($start['run_id'], $end['run_id']);
        self::assertSame('installer', $start['channel']);
        self::assertSame(['start'], $start['events']);
        self::assertSame(['auto.Final', 'result.success'], $end['events']);
        self::assertSame('8.5', $start['php']);
        self::assertSame('postgresql', $end['db']);
        self::assertTrue($end['internal']);
        self::assertSame(['kind', 'schema', 'run_id', 'type', 'channel', 'internal', 'exponential', 'via', 'events', 'php', 'db'], array_keys($end));
    }

    public function testUpgradeRunCarriesBothVersionsAndOnlyStartAndResult(): void
    {
        $p = Payload::run(str_repeat('b', 32), 'upgrade', Payload::resultEvents(false, 'upgrade'), '6.0.15', false, ['upgrade_from' => '6.0.14']);
        self::assertNotNull($p);
        self::assertSame([], Payload::validate($p));
        self::assertSame(['result.failure'], $p['events']);
        self::assertSame('6.0.14', $p['upgrade_from']);
        self::assertSame(['result.success'], Payload::resultEvents(true, 'upgrade'));
        self::assertNull(Payload::run(str_repeat('b', 32), 'install', ['start'], 'dev-main', false), 'no release number: the schema 1 outcome reports it');
        self::assertNull(Payload::run('not-a-run-id', 'install', ['start'], '6.0.15', false));
    }

    public function testOptOutsWinOverEverything(): void
    {
        $file = sys_get_temp_dir() . '/expi-tel-' . bin2hex(random_bytes(3)) . '/t.json';
        $s = Settings::load($file);
        $s->set(true);
        self::assertTrue($s->enabled([]));
        self::assertFalse($s->enabled(['DO_NOT_TRACK' => '1']));
        self::assertFalse($s->enabled(['DO_NOT_TRACK' => 'true', 'EXP_INSTALL_TELEMETRY' => '1']));
        self::assertFalse($s->enabled(['EXP_SETUP_TELEMETRY' => '0', 'EXP_INSTALL_TELEMETRY' => '1']));
        self::assertTrue($s->enabled(['DO_NOT_TRACK' => '0']));
        self::assertTrue($s->enabled(['DO_NOT_TRACK' => '']));
        self::assertSame('0', $s->kernelEnv(['DO_NOT_TRACK' => '1'])['EXP_SETUP_TELEMETRY'], 'the kernel is told too');
        self::assertSame('1', $s->kernelEnv(['EXP_TELEMETRY_CHANNEL_INTERNAL' => '1'])['EXP_TELEMETRY_CHANNEL_INTERNAL']);
        self::assertArrayNotHasKey('EXP_TELEMETRY_CHANNEL_INTERNAL', $s->kernelEnv([]));
        self::assertTrue(Settings::internal(['EXP_TELEMETRY_CHANNEL_INTERNAL' => '1']));
        self::assertFalse(Settings::internal([]));
        unlink($file);
        rmdir(dirname($file));
    }

    public function testOwnAutomationMarksEveryRequestInternal(): void
    {
        self::assertSame(['X-Exp-Internal' => '1'], (new Kernel(['EXP_TELEMETRY_CHANNEL_INTERNAL' => '1']))->requestHeaders());
        self::assertSame([], (new Kernel([]))->requestHeaders());
        self::assertSame([], (new Kernel(['EXP_TELEMETRY_CHANNEL_INTERNAL' => '0']))->requestHeaders());
        self::assertSame(['X-Exp-Internal' => '1'], (new Http('exp-install/test', 5.0, ['X-Exp-Internal' => '1']))->headers());
        self::assertSame([], (new Http('exp-install/test'))->headers());
    }

    public function testOutcomeOfAnUpgradeValidates(): void
    {
        $run = new RunResult('r', true, ['upgrade' => ['state' => 'ok', 'seconds' => 3.0, 'detail' => '']], [], null, null, null, false, 3.0);
        $p = Payload::outcome($run, Fixtures::facts([]), 'upgrade', str_repeat('a', 32), ['mode' => 'upgrade', 'exponential' => 'v6.0.15', 'upgrade_from' => '6.0.14']);
        self::assertSame([], Payload::validate($p));
        self::assertSame('6.0.15', $p['exponential']);
        self::assertSame('6.0.14', $p['upgrade_from']);
    }
}
