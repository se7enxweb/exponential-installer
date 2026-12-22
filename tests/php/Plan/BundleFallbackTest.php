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

    /** @return array{0:?StepFailed,1:list<list<string>>,2:list<array<string,mixed>>} */
    private function applyBands(string $php): array
    {
        $runner = new FakeRunner();
        $dir = $this->dir;
        $band = static fn (string $name, string $min, string $max): array => ['url' => 'file://' . $dir . "/$name.tar.gz", 'sha256' => hash('sha256', $name), 'size' => 6, 'version' => 'dev-main', 'php_min' => $min, 'php_max' => $max];
        $low = $band('low', '8.1', '8.3');
        $context = Fixtures::context($runner, null, false, [
            'cache_dir' => $this->dir . '/cache',
            'channel' => 'main',
            'manifest' => [
                'artifacts' => ['exponential-main' => array_diff_key($low, ['php_min' => 1, 'php_max' => 1])],
                'bundles' => ['exponential-main' => [$low, $band('high', '8.4', '')]],
            ],
        ], ['composer' => $this->dir . '/composer', 'php_version' => $php]);
        try {
            (new ComposerCreateProject())->apply(['package' => 'se7enxweb/exponential', 'version' => 'dev-main', 'path' => $this->dir . '/site'], $context);
            $error = null;
        } catch (StepFailed $e) {
            $error = $e;
        }
        return [$error, $runner->calls, $context->journal->events()];
    }

    public function testThePhpOfTheSiteChoosesTheBand(): void
    {
        foreach (['8.1.31' => 'low', '8.3.14' => 'low', '8.4.1' => 'high', '8.5.8' => 'high'] as $php => $name) {
            [, , $events] = $this->applyBands($php);
            $fallback = array_values(array_filter($events, static fn (array $e): bool => $e['event'] === 'bundle.fallback'));
            self::assertCount(1, $fallback, $php);
            self::assertStringEndsWith("/$name.tar.gz", $fallback[0]['url'], "PHP $php downloads the $name band");
        }
    }

    public function testNoBandForThePhpMeansComposer(): void
    {
        [, $calls, $events] = $this->applyBands('8.0.30');
        self::assertContains('bundle.no-band', array_column($events, 'event'));
        self::assertNotContains('bundle.fallback', array_column($events, 'event'), 'no bundle download was tried');
        self::assertCount(1, array_filter($calls, static fn (array $argv): bool => in_array('create-project', $argv, true)));
    }
}
