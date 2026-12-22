<?php

declare(strict_types=1);

namespace Exponential\Installer\Support;

/**
 * How often a waiting loop may hand time to the interface (a progress line, a heartbeat, a full-screen frame), so
 * that drawing never takes the loop's time away from the work it waits on.
 *
 * Every call is at least $interval apart, and after a call that took d seconds the next one waits at least
 * d * $ratio: the interface gets at most about 1 / (1 + $ratio) of the time however slow it is. Without this, a
 * frame slower than the interval (a large terminal, a slow SSH link) made every loop pass draw again, and the
 * download between frames shrank to one 8 KB read: 60 KB/s instead of the line's 30 MB/s (2026-12-22).
 */
final class UiBudget
{
    private float $next = 0.0;

    /** @param \Closure():float|null $clock seconds, for tests */
    public function __construct(private float $interval = 0.2, private float $ratio = 9.0, private ?\Closure $clock = null)
    {
    }

    /** True when the interface may run now. */
    public function due(): bool
    {
        return $this->now() >= $this->next;
    }

    /**
     * Runs $ui when it is due and books the time it took; returns whether it ran.
     *
     * @param \Closure():void $ui
     */
    public function run(\Closure $ui): bool
    {
        $start = $this->now();
        if ($start < $this->next) {
            return false;
        }
        // booked before the call too, so a listener that throws (a timeout, Ctrl-C) leaves a sane state
        $this->next = $start + $this->interval;
        try {
            $ui();
        } finally {
            $end = $this->now();
            $this->next = $end + max($this->interval - ($end - $start), ($end - $start) * $this->ratio);
        }
        return true;
    }

    public function reset(): void
    {
        $this->next = 0.0;
    }

    private function now(): float
    {
        return $this->clock !== null ? ($this->clock)() : microtime(true);
    }
}
