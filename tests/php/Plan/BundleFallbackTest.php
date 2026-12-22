<?php

declare(strict_types=1);

namespace Exponential\Installer\Tests\Plan;

use Exponential\Installer\Step\Action\ComposerCreateProject;
use Exponential\Installer\Step\StepFailed;
use Exponential\Installer\Telemetry\ErrorClass;
use Exponential\Installer\Tests\FakeRunner;
use Exponential\Installer\Tests\Fixtures;
use PHPUnit\Framework\TestCase;

/** The bundle is the fast path of "code": when it cannot be fetched, Composer builds the installation instead. */
final class BundleFallbackTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/expi-fallback-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/cache', 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/cache/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir . '/cache');
        @rmdir($this->dir . '/site');
        @rmdir($this->dir);
    }

    private function apply(string $bundleUrl, string $sha256): array
    {
        $runner = new FakeRunner();
        $context = Fixtures::context($runner, null, false, [
            'cache_dir' => $this->dir . '/cache',
            'channel' => 'main',
            'manifest' => ['artifacts' => ['exponential-main' => ['url' => $bundleUrl, 'sha256' => $sha256, 'size' => 6, 'version' => 'dev-main']]],
        ], ['composer' => $this->dir . '/composer']);
        $with = ['package' => 'se7enxweb/exponential', 'version' => 'dev-main', 'path' => $this->dir . '/site'];
        try {
            (new ComposerCreateProject())->apply($with, $context);
            $error = null;
        } catch (StepFailed $e) {
            $error = $e;
        }
        return [$error, $runner->calls, $context->journal->events()];
    }

    public function testAMissingBundleFallsBackToComposer(): void
    {
        // the outage of 2026-12-22: the signed manifest named a bundle the server answered 404 for
        [$error, $calls, $events] = $this->apply('file://' . $this->dir . '/gone.tar.gz', hash('sha256', 'bundle'));
        $creates = array_filter($calls, static fn (array $argv): bool => in_array('create-project', $argv, true));
        self::assertCount(1, $creates, 'Composer create-project runs after the bundle failed');
        self::assertContains('bundle.fallback', array_column($events, 'event'));
        // the fake Composer writes nothing, so the step ends at its own check, as a Composer failure, not a network one
        self::assertNotNull($error);
        self::assertSame(ErrorClass::COMPOSER, $error->errorClass);
    }

    public function testATamperedBundleIsNeverWorkedAround(): void
    {
        file_put_contents($this->dir . '/bundle.tar.gz', 'bundle');
        [$error, $calls] = $this->apply('file://' . $this->dir . '/bundle.tar.gz', hash('sha256', 'other'));
        @unlink($this->dir . '/bundle.tar.gz');
        self::assertNotNull($error);
        self::assertSame(ErrorClass::CHECKSUM, $error->errorClass);
        self::assertSame([], $calls, 'no Composer run after a checksum mismatch');
    }
}
