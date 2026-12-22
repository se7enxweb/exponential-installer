<?php

declare(strict_types=1);

namespace Exponential\Installer\Tests\Plan;

use Exponential\Installer\Support\Http;
use Exponential\Installer\Support\UiBudget;
use PHPUnit\Framework\TestCase;

/**
 * The interface never starves a waiting loop. On 2026-12-22 a full-screen frame slower than the 0.2 s tick made every
 * pass of the download loop draw again, and the bundle came in at 60 KB/s instead of 30 MB/s.
 */
final class UiBudgetTest extends TestCase
{
    public function testAFastInterfaceRunsEveryInterval(): void
    {
        $t = 0.0;
        $budget = new UiBudget(0.2, 9.0, static function () use (&$t): float {
            return $t;
        });
        $calls = 0;
        for ($i = 0; $i < 100; $i++) {
            $budget->run(static function () use (&$calls): void {
                $calls++;
            });
            $t += 0.01;
        }
        self::assertSame(5, $calls, 'one call per 0.2 s over 1 s');
    }

    public function testASlowInterfaceGetsAtMostATenthOfTheTime(): void
    {
        $t = 0.0;
        $budget = new UiBudget(0.2, 9.0, static function () use (&$t): float {
            return $t;
        });
        $ui = 0.0;
        $work = 0.0;
        while ($t < 60.0) {
            // each frame costs 0.5 s (a 320x90 terminal over a slow link); each loop pass of real work 1 ms
            $budget->run(static function () use (&$t, &$ui): void {
                $t += 0.5;
                $ui += 0.5;
            });
            $t += 0.001;
            $work += 0.001;
        }
        self::assertLessThan(0.11, $ui / $t, 'the interface used ' . round(100 * $ui / $t) . ' % of the time');
        self::assertGreaterThan(0.89, $work / $t);
    }

    public function testThrowingListenerKeepsTheBudget(): void
    {
        $t = 0.0;
        $budget = new UiBudget(0.2, 9.0, static function () use (&$t): float {
            return $t;
        });
        try {
            $budget->run(static function () use (&$t): void {
                $t += 0.1;
                throw new \RuntimeException('timeout');
            });
        } catch (\RuntimeException) {
        }
        self::assertFalse($budget->due(), 'booked even when the call threw');
        $t += 1.0;
        self::assertTrue($budget->due());
    }

    public function testASlowProgressDisplayDoesNotSlowTheDownload(): void
    {
        $dir = sys_get_temp_dir() . '/expi-budget-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $src = "$dir/src.bin";
        // a stream that hands out 8 KB per read, as the https:// wrapper does: 4 MB = 512 reads
        $data = random_bytes(4 << 20);
        file_put_contents($src, $data);
        stream_wrapper_register('expislow', SlowStream::class);
        try {
            // the same download without a display first: what the line alone allows on this machine
            $t0 = microtime(true);
            (new Http('test'))->download('expislow://' . $src, "$dir/base.bin", hash('sha256', $data));
            $base = microtime(true) - $t0;
            $calls = 0;
            $t0 = microtime(true);
            (new Http('test'))->download('expislow://' . $src, "$dir/out.bin", hash('sha256', $data), static function () use (&$calls): void {
                $calls++;
                usleep(250000); // a 250 ms frame, longer than the 0.2 s tick
            });
            $seconds = microtime(true) - $t0;
        } finally {
            stream_wrapper_unregister('expislow');
        }
        self::assertSame($data, file_get_contents("$dir/out.bin"));
        foreach (['src', 'base', 'out'] as $f) {
            @unlink("$dir/$f.bin");
        }
        @rmdir($dir);
        // before the budget every one of the 512 reads drew a 250 ms frame: two minutes instead of about a second.
        // Now the frames take at most a tenth of the time (plus the final one)
        self::assertLessThan($base * 1.25 + 0.6, $seconds, "download took $seconds s with $calls progress calls, $base s without a display");
    }
}

/** A stream of a local file that gives at most 8 KB per read and takes 2 ms for each, like a network socket. */
final class SlowStream
{
    /** @var resource|null */
    public $context;
    /** @var resource */
    private $fh;

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        $fh = fopen(substr($path, strlen('expislow://')), 'rb');
        if ($fh === false) {
            return false;
        }
        $this->fh = $fh;
        return true;
    }

    public function stream_read(int $count): string|false
    {
        usleep(2000);
        return fread($this->fh, min($count, 8192));
    }

    public function stream_eof(): bool
    {
        return feof($this->fh);
    }

    /** @return array<string,mixed> */
    public function stream_stat(): array
    {
        return fstat($this->fh) ?: [];
    }

    public function stream_close(): void
    {
        fclose($this->fh);
    }
}
