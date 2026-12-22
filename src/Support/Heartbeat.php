<?php

declare(strict_types=1);

namespace Exponential\Installer\Support;

/**
 * Nothing in a run may wait silently. Every loop that waits (a child process, a download, an HTTP request to the
 * setup wizard, a port) calls beat() a few times per second. The executor listens per step: it shows a heartbeat
 * (elapsed time and the last output line), ends a step that runs past its timeout, and ends the run on Ctrl-C.
 * A listener may throw: the waiting loop stops what it waits for (kills the child, closes the socket) and rethrows.
 *
 * Ctrl-C: SIGINT and SIGTERM only set a flag (async signals); the next beat, or the executor between steps, turns it
 * into an Aborted exception, so every abort happens at a clean point with the journal written.
 */
final class Heartbeat
{
    private static ?\Closure $listener = null;
    private static ?UiBudget $budget = null;
    private static bool $abort = false;
    private static bool $signals = false;

    /** @param \Closure():void|null $listener */
    public static function listen(?\Closure $listener): void
    {
        self::$listener = $listener;
        self::$budget = new UiBudget();
    }

    public static function beat(): void
    {
        if (self::$abort) {
            self::$abort = false;
            throw new Aborted();
        }
        // a few times per second, and never more than a tenth of the time however slow the listener draws
        if (self::$listener !== null) {
            (self::$budget ??= new UiBudget())->run(self::$listener);
        }
    }

    public static function requestAbort(): void
    {
        self::$abort = true;
    }

    public static function abortRequested(): bool
    {
        return self::$abort;
    }

    /** Ctrl-C (SIGINT) and SIGTERM end the run at the next clean point instead of killing PHP mid-write. */
    public static function trapSignals(): void
    {
        if (self::$signals || !function_exists('pcntl_async_signals') || !function_exists('pcntl_signal')) {
            return;
        }
        pcntl_async_signals(true);
        $handler = static function (int $signo, mixed $info = null): void {
            // a signal sent by one of our own children (a server that stops its process group, a pkill that matched
            // too much) is not the person cancelling: only Ctrl-C at the terminal (sent by the kernel, pid 0), a
            // signal from outside our process tree, or the full screen's own Ctrl-C key ends the run
            $from = is_array($info) ? (int) ($info['pid'] ?? 0) : 0;
            if ($from > 0 && self::isDescendant($from, getmypid() ?: 0)) {
                return;
            }
            if (self::$abort) {
                // a second Ctrl-C while the first is being handled: leave now
                exit(130);
            }
            self::$abort = true;
        };
        pcntl_signal(SIGINT, $handler);
        pcntl_signal(SIGTERM, $handler);
        self::$signals = true;
    }

    /** True when $pid is $ancestor or runs below it (/proc, Linux); false where that cannot be known. */
    public static function isDescendant(int $pid, int $ancestor, string $proc = '/proc'): bool
    {
        for ($i = 0; $i < 64 && $pid > 1; $i++) {
            if ($pid === $ancestor) {
                return true;
            }
            $stat = @file_get_contents("$proc/$pid/stat");
            if ($stat === false || !preg_match('/\)\s+\S\s+(\d+)/', $stat, $m)) {
                return false;
            }
            $pid = (int) $m[1];
        }
        return false;
    }

    /** Sleeps in short slices that keep beating (a port wait, a retry delay). */
    public static function sleep(float $seconds): void
    {
        $until = microtime(true) + $seconds;
        while (($left = $until - microtime(true)) > 0) {
            usleep((int) (min(0.1, $left) * 1e6));
            self::beat();
        }
    }
}
