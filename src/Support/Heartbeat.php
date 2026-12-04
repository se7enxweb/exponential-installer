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
    private static float $last = 0.0;
    private static bool $abort = false;
    private static bool $signals = false;

    /** @param \Closure():void|null $listener */
    public static function listen(?\Closure $listener): void
    {
        self::$listener = $listener;
        self::$last = 0.0;
    }

    public static function beat(): void
    {
        if (self::$abort) {
            self::$abort = false;
            throw new Aborted();
        }
        $now = microtime(true);
        if (self::$listener !== null && $now - self::$last >= 0.2) {
            self::$last = $now;
            (self::$listener)();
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
        $handler = static function (): void {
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
