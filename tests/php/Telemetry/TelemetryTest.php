<?php

declare(strict_types=1);

namespace Exponential\Installer\Tests\Telemetry;

use Exponential\Installer\Run\RunResult;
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
}
