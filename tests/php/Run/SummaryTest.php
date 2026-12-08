<?php

declare(strict_types=1);

namespace Exponential\Installer\Tests\Run;

use Exponential\Installer\Host\Facts;
use Exponential\Installer\Plan\Plan;
use Exponential\Installer\Plan\PlannedStep;
use Exponential\Installer\Run\RunResult;
use Exponential\Installer\Run\Summary;
use Exponential\Installer\Telemetry\ErrorClass;
use PHPUnit\Framework\TestCase;

/** The record printed after the full screen and kept in files: every step, the URLs, never a password. */
final class SummaryTest extends TestCase
{
    private const SECRET = 'Zq7-very-secret-password-91';

    private static function plan(): Plan
    {
        $steps = [];
        foreach (['php', 'code', 'install', 'serve', 'cron'] as $id) {
            $steps[] = new PlannedStep($id, 'x', ucfirst($id), [], 'quickstart');
        }
        return new Plan('quickstart', $steps, ['version' => 'dev-main', 'package' => 'sevenx_multisite', 'database' => 'sqlite', 'path' => '/tmp/exponential']);
    }

    /** @return array<string,array{0:RunResult}> */
    public static function results(): array
    {
        $exports = ['install' => ['site_url' => 'http://localhost:8087/site/', 'admin_password' => self::SECRET, 'password_file' => '/tmp/exponential/var/log/initial-admin-password']];
        $done = ['php' => ['state' => 'skip', 'seconds' => 0.1, 'detail' => 'PHP 8.5 has everything'], 'code' => ['state' => 'ok', 'seconds' => 12.3, 'detail' => ''],
                 'install' => ['state' => 'ok', 'seconds' => 40.2, 'detail' => 'installed; password ' . self::SECRET]];
        return [
            'success' => [new RunResult('r1', true, $done + ['serve' => ['state' => 'ok', 'seconds' => 3.0, 'detail' => ''], 'cron' => ['state' => 'ok', 'seconds' => 1.0, 'detail' => '']], $exports, null, null, null, false, 57.0)],
            'failure' => [new RunResult('r2', false, $done + ['serve' => ['state' => 'fail', 'seconds' => 2.6, 'detail' => 'port taken']], $exports, 'serve', 'serve.port', 'port 8087 taken', false, 55.0)],
            'ctrl-c' => [new RunResult('r3', false, $done + ['serve' => ['state' => 'fail', 'seconds' => 1.0, 'detail' => 'Stopped by Ctrl-C']], $exports, 'serve', ErrorClass::USER_ABORT, 'Stopped by Ctrl-C during serve.', false, 54.0)],
        ];
    }

    /** @dataProvider results */
    public function testTheRecordHasEveryStepAndNoSecret(RunResult $result): void
    {
        $short = ['Site' => 'http://localhost:8087/site/', 'Admin login' => 'http://localhost:8087/admin/user/login', 'User' => 'admin',
                  'Password' => self::SECRET . '  (shown once; saved 0600)', 'Saved to' => '/tmp/exponential/var/log/initial-admin-password (0600)'];
        $text = Summary::text($result, self::plan(), Facts::fromArray(['distro' => 'debian', 'distro_version' => '12', 'arch' => 'x86_64', 'php_version' => '8.5.13']),
            $short, '/var/log/exp-install/runs/r.jsonl', new \DateTimeImmutable('2026-12-08 10:00:00 UTC'));
        self::assertStringNotContainsString(self::SECRET, $text);
        foreach (['php', 'code', 'install', 'serve', 'cron', 'sevenx_multisite', 'http://localhost:8087/site/', 'initial-admin-password', 'Next steps:'] as $needle) {
            self::assertStringContainsString($needle, $text);
        }
        self::assertStringContainsString($result->ok ? '- OK ===' : ($result->errorClass === ErrorClass::USER_ABORT ? '- STOPPED ===' : '- FAILED ==='), $text);
        $file = dirname(__DIR__, 2) . '/snapshots/summary-' . $result->runId . '.txt';
        $stable = preg_replace('/Exponential Installer \S+ /', 'Exponential Installer X ', $text);
        if (getenv('UPDATE_SNAPSHOTS') === '1' || !is_file($file)) {
            file_put_contents($file, $stable);
        }
        self::assertSame((string) file_get_contents($file), $stable);
    }
}
