<?php

declare(strict_types=1);

namespace Exponential\Installer\Support;

interface ProcessRunner
{
    /**
     * Runs a command without a shell (argv list). $onLine receives output lines as they come.
     *
     * @param list<string> $argv
     * @param array<string,string> $env
     * @param \Closure(string):void|null $onLine
     */
    public function run(array $argv, ?string $cwd = null, array $env = [], ?\Closure $onLine = null, ?float $timeout = 1800.0): ProcessResult;

    /** Starts a long-running command in the background, detached; returns its pid or null. */
    public function spawn(array $argv, ?string $cwd = null, array $env = [], string $logFile = '/dev/null'): ?int;
}
