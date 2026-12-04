<?php

declare(strict_types=1);

namespace Exponential\Installer\Support;

use Symfony\Component\Process\Process;

final class SymfonyProcessRunner implements ProcessRunner
{
    public function run(array $argv, ?string $cwd = null, array $env = [], ?\Closure $onLine = null, ?float $timeout = 1800.0): ProcessResult
    {
        $start = microtime(true);
        $process = new Process($argv, $cwd, $env === [] ? null : $env + getenv(), null, $timeout);
        $buffer = '';
        $process->run(static function (string $type, string $chunk) use ($onLine, &$buffer): void {
            if ($onLine === null) {
                return;
            }
            $buffer .= $chunk;
            while (($pos = strpos($buffer, "\n")) !== false) {
                $onLine(rtrim(substr($buffer, 0, $pos), "\r"));
                $buffer = substr($buffer, $pos + 1);
            }
        });
        if ($onLine !== null && $buffer !== '') {
            $onLine($buffer);
        }
        return new ProcessResult((int) $process->getExitCode(), $process->getOutput(), $process->getErrorOutput(), microtime(true) - $start);
    }

    public function spawn(array $argv, ?string $cwd = null, array $env = [], string $logFile = '/dev/null'): ?int
    {
        // nohup-style detach through sh, so the server keeps running after the installer exits
        $cmd = 'nohup ' . implode(' ', array_map('escapeshellarg', $argv)) . ' >>' . escapeshellarg($logFile) . ' 2>&1 & echo $!';
        $process = Process::fromShellCommandline($cmd, $cwd, $env === [] ? null : $env + getenv(), null, 30);
        $process->run();
        $pid = (int) trim($process->getOutput());
        return $pid > 0 ? $pid : null;
    }
}
