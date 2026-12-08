<?php

declare(strict_types=1);

namespace Exponential\Installer\Run;

use Exponential\Installer\Host\Facts;
use Exponential\Installer\Plan\Plan;
use Exponential\Installer\Version;

/**
 * The plain-text record of one run, printed to the shell after the full screen has gone (so it stays in the
 * scrollback, selectable) and kept as a file: in the install's var/log and in the installer's history folder
 * (exp-install history). It never holds a password: only the path of the 0600 file that does.
 */
final class Summary
{
    /** Keys of the short summary that may hold a secret: never copied into the record. */
    private const SECRET_KEYS = ['Password'];

    /**
     * @param array<string,string> $short the done screen's summary (RecipeRunner::summary)
     */
    public static function text(RunResult $result, Plan $plan, Facts $facts, array $short, ?string $journal, ?\DateTimeInterface $at = null): string
    {
        $at ??= new \DateTimeImmutable();
        $p = $plan->parameters;
        $state = $result->ok ? 'OK' : ($result->errorClass === \Exponential\Installer\Telemetry\ErrorClass::USER_ABORT ? 'STOPPED' : 'FAILED');
        $lines = [
            '=== Exponential Installer ' . Version::VERSION . ' - ' . $plan->recipe . ' - ' . $state . ' ===',
            'Date          ' . $at->format('Y-m-d H:i:s T'),
            'Host          ' . trim($facts->get('distro') . ' ' . $facts->get('distro_version')) . ' ' . $facts->get('arch') . ', PHP ' . $facts->get('php_version'),
            'Run           ' . $result->runId,
        ];
        foreach (['version' => 'Exponential', 'package' => 'Site package', 'database' => 'Database', 'path' => 'Path'] as $k => $label) {
            if (isset($p[$k]) && is_scalar($p[$k]) && (string) $p[$k] !== '') {
                $lines[] = str_pad($label, 14) . $p[$k];
            }
        }
        foreach ($short as $k => $v) {
            if (in_array($k, self::SECRET_KEYS, true)) {
                continue;
            }
            $lines[] = str_pad($k, 14) . $v;
        }
        $lines[] = '';
        $lines[] = 'Steps:';
        foreach ($plan->steps as $i => $step) {
            $s = $result->steps[$step->id] ?? ['state' => 'not run', 'seconds' => 0.0, 'detail' => ''];
            $lines[] = rtrim(sprintf('  %2d. %-7s %-14s %7.1f s  %s', $i + 1, strtoupper((string) $s['state']), $step->id, (float) $s['seconds'],
                mb_strimwidth(str_replace("\n", ' ', (string) $s['detail']), 0, 110, '...')));
        }
        if (!$result->ok) {
            $lines[] = '';
            $lines[] = 'Error:';
            $lines[] = '  ' . ($result->failedStep ?? '?') . ' (' . ($result->errorClass ?? 'error') . '): ' . str_replace("\n", "\n  ", (string) $result->error);
            if ($journal !== null) {
                $lines[] = '  Everything it printed: ' . $journal;
            }
        }
        $lines[] = '';
        $lines[] = 'Next steps:';
        if ($result->ok) {
            if (isset($short['Site'])) {
                $lines[] = '  Open ' . $short['Site'] . ' and log in at ' . ($short['Admin login'] ?? 'the admin URL') . ' as ' . ($short['User'] ?? 'admin') . '.';
            }
            $lines[] = '  The password is in ' . ($short['Saved to'] ?? 'var/log/initial-admin-password') . '; change it after the first login, then delete the file.';
            $lines[] = '  exp-install report shows the results again; exp-install status the services.';
        } else {
            $lines[] = '  Run the same command again to continue: finished steps are skipped and it says where it continues.';
            $lines[] = '  exp-install rollback ' . $result->runId . ' undoes what this run did.';
        }
        $lines[] = '  exp-install history lists every run; exp-install history --last prints this record again.';
        $text = implode("\n", $lines) . "\n";
        return self::scrub($text, $result);
    }

    /** Takes out any secret value the run knew (passwords), whatever field it came in. */
    public static function scrub(string $text, RunResult $result): string
    {
        foreach ($result->exports as $exports) {
            foreach ($exports as $k => $v) {
                if (is_string($v) && strlen($v) >= 8 && preg_match('/password|secret|token/i', (string) $k) && !preg_match('/_file$|_shown$/', (string) $k)) {
                    $text = str_replace($v, '********', $text);
                }
            }
        }
        return $text;
    }

    /** The installer's own history folder. */
    public static function historyDir(): string
    {
        return Journal::stateDir() . '/history';
    }

    /**
     * Writes the record to the history folder and, when the install has a var/log, there too.
     *
     * @return list<string> the files written
     */
    public static function save(string $text, RunResult $result, ?string $installPath, ?\DateTimeInterface $at = null): array
    {
        $at ??= new \DateTimeImmutable();
        $name = 'exp-install-' . $at->format('Ymd-His') . '-' . preg_replace('/[^A-Za-z0-9_-]/', '', $result->runId) . '.txt';
        $files = [];
        foreach ([self::historyDir(), $installPath !== null && $installPath !== '' && is_dir("$installPath/var") ? "$installPath/var/log" : null] as $dir) {
            if ($dir === null || (!is_dir($dir) && !@mkdir($dir, 0700, true))) {
                continue;
            }
            if (@file_put_contents("$dir/$name", $text) !== false) {
                @chmod("$dir/$name", 0600);
                $files[] = "$dir/$name";
            }
        }
        return $files;
    }

    /** @return list<string> the records in the history folder, oldest first */
    public static function history(): array
    {
        $files = glob(self::historyDir() . '/exp-install-*.txt') ?: [];
        sort($files);
        return $files;
    }
}
