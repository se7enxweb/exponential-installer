<?php

declare(strict_types=1);

namespace Exponential\Installer\Tests\Support;

use Exponential\Installer\Step\Action\ExponentialConsole;
use Exponential\Installer\Support\PhpMemory;
use Exponential\Installer\Support\ProcessResult;
use Exponential\Installer\Tests\FakeRunner;
use Exponential\Installer\Tests\Fixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A stock PHP CLI (memory_limit 128M) installs without a manual change: the heavy steps raise the limit themselves. */
final class PhpMemoryTest extends TestCase
{
    /** @return iterable<string,array{string,list<string>}> */
    public static function limits(): iterable
    {
        $raise = ['-d', 'memory_limit=1024M'];
        yield 'stock CLI 128M' => ['128M', $raise];
        yield '512M' => ['512M', $raise];
        yield 'bytes' => ['134217728', $raise];
        yield 'unknown' => ['', $raise];
        yield '1024M' => ['1024M', []];
        yield '1G' => ['1G', []];
        yield '2048m' => ['2048m', []];
        yield 'no limit' => ['-1', []];
    }

    /** @param list<string> $args */
    #[DataProvider('limits')]
    public function testTheLimitIsRaisedOnlyWhenTooLow(string $configured, array $args): void
    {
        self::assertSame($args, PhpMemory::args($configured));
    }

    /** The site's PHP is another binary than the installer's: its limit is asked once, the raise said once. */
    public function testAConsoleStepOnAStock128mCliRunsWithTheRaisedLimit(): void
    {
        $dir = sys_get_temp_dir() . '/exp-mem-' . bin2hex(random_bytes(4));
        mkdir("$dir/bin/php", 0700, true);
        $php = '/opt/php81/bin/php';
        $runner = new FakeRunner([$php . ' -r' => new ProcessResult(0, "128M", '')]);
        $lines = [];
        $context = new \Exponential\Installer\Step\Context(Fixtures::facts(['php_binary' => $php]), $runner, new \Exponential\Installer\Tests\FakeHttp(),
            \Exponential\Installer\Run\Journal::memory(), [], false, static function (string $l) use (&$lines): void {
                $lines[] = $l;
            });
        foreach (['exp:a', 'exp:b'] as $cmd) {
            (new ExponentialConsole())->apply(['path' => $dir, 'args' => [$cmd]], $context);
        }
        $console = array_values(array_filter($runner->calls, static fn (array $argv): bool => in_array('exp:a', $argv, true) || in_array('exp:b', $argv, true)));
        self::assertCount(2, $console);
        foreach ($console as $argv) {
            self::assertSame([$php, '-d', 'memory_limit=1024M'], array_slice($argv, 0, 3));
        }
        self::assertCount(1, array_filter($runner->calls, static fn (array $argv): bool => ($argv[1] ?? '') === '-r'), 'the limit is asked once');
        self::assertCount(1, array_filter($lines, static fn (string $l): bool => str_contains($l, 'memory_limit is 128M')), 'said once');
        self::assertSame('PHP memory_limit 128M, run with 1024M', $context->memoryNote(), 'for the result line of the step');
        rmdir("$dir/bin/php");
        rmdir("$dir/bin");
        rmdir($dir);
    }

    public function testASufficientLimitAddsNothing(): void
    {
        $php = '/opt/php85/bin/php';
        $runner = new FakeRunner([$php . ' -r' => new ProcessResult(0, '-1', '')]);
        $context = Fixtures::context($runner, null, false, [], ['php_binary' => $php]);
        self::assertSame([$php], $context->phpHeavy());
        self::assertSame('', $context->memoryNote());
    }
}
