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
        $callback = static function (string $type, string $chunk) use ($onLine, &$buffer): void {
            if ($onLine === null) {
                return;
            }
            $buffer .= $chunk;
            // a carriage return (a progress line redrawn in place) ends a line too
            while (preg_match('/\r\n|\r|\n/', $buffer, $m, PREG_OFFSET_CAPTURE)) {
                $pos = (int) $m[0][1];
                $line = substr($buffer, 0, $pos);
                if (trim($line) !== '') {
                    $onLine($line);
                }
                $buffer = substr($buffer, $pos + strlen($m[0][0]));
            }
        };
        // both pipes are read without blocking while the child runs (isRunning() drains them into the callback), and
        // the heartbeat runs, so a quiet child still shows it is alive and a step timeout or Ctrl-C can end it
        $process->start($callback);
        try {
            while ($process->isRunning()) {
                $process->checkTimeout();
                Heartbeat::beat();
                usleep(50000);
            }
            $process->wait();
        } finally {
            if ($process->isRunning()) {
                $process->stop(3);
            }
        }
        if ($onLine !== null && $buffer !== '') {
            $onLine($buffer);
        }
        return new ProcessResult((int) $process->getExitCode(), $process->getOutput(), $process->getErrorOutput(), microtime(true) - $start);
    }

    public function spawn(array $argv, ?string $cwd = null, array $env = [], string $logFile = '/dev/null'): ?int
    {
        if (PHP_OS_FAMILY === 'Windows') {
            // Windows: a hidden process of its own through PowerShell's Start-Process, which outlives the installer
            $q = fn (string $s) => "'" . str_replace("'", "''", $s) . "'";
            $log = $logFile === '/dev/null' ? 'NUL' : $logFile;
            $ps = sprintf('(Start-Process -FilePath %s -ArgumentList %s -WorkingDirectory %s -WindowStyle Hidden -PassThru -RedirectStandardOutput %s -RedirectStandardError %s).Id',
                $q($argv[0]), implode(',', array_map(fn (string $a) => $q(str_contains($a, ' ') ? '"' . $a . '"' : $a), array_slice($argv, 1)) ?: ["''"]), $q($cwd ?? (getcwd() ?: '.')),
                $q($log === 'NUL' ? (sys_get_temp_dir() . '\\exp-install-spawn.log') : $log), $q(($log === 'NUL' ? sys_get_temp_dir() . '\\exp-install-spawn' : $log) . '.err'));
            $process = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-Command', $ps], $cwd, $env === [] ? null : $env + getenv(), null, 60);
            $process->run();
            $pid = (int) trim($process->getOutput());
            return $pid > 0 ? $pid : null;
        }
        // nohup-style detach through sh, so the server keeps running after the installer exits
        $cmd = 'nohup ' . implode(' ', array_map('escapeshellarg', $argv)) . ' >>' . escapeshellarg($logFile) . ' 2>&1 & echo $!';
        $process = Process::fromShellCommandline($cmd, $cwd, $env === [] ? null : $env + getenv(), null, 30);
        $process->run();
        $pid = (int) trim($process->getOutput());
        return $pid > 0 ? $pid : null;
    }
}
