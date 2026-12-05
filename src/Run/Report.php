<?php

declare(strict_types=1);

namespace Exponential\Installer\Run;

use Exponential\Installer\Host\Facts;
use Exponential\Installer\Plan\Plan;

/**
 * The results of an install, written to teach: what was installed and where, how to reach it, the exact native
 * commands that control each service, the logs, and the next steps. Saved in the install as
 * var/exp-install/report.json and report.txt (0600; never a password, only the file that holds it), shown again by
 * exp-install report and exp-install status, and read by the service commands (start, stop, restart, reload, status)
 * and by uninstall, so they act only on what the installer set up.
 */
final class Report
{
    public const DIR = 'var/exp-install';

    /** @param array<string,mixed> $data */
    private function __construct(public readonly array $data)
    {
    }

    /**
     * Exponential Velocity as a service of the report, with the kernel's own commands (exp:velocity); as root the
     * kernel's console refuses to run without --allow-root-user.
     *
     * @return array<string,mixed>
     */
    public static function velocityService(string $real, string $php, string $engine, int $port, bool $root): array
    {
        $console = is_file("$real/bin/php/console") ? "$real/bin/php/console" : "$real/console";
        $base = sprintf('cd %s && %s %s exp:velocity', escapeshellarg($real), escapeshellarg($php), escapeshellarg($console));
        $asRoot = $root ? ' --allow-root-user' : '';
        return [
            'name' => 'web', 'what' => 'Exponential Velocity (' . $engine . ' engine)' . ($port ? " on port $port" : ''), 'kind' => 'velocity',
            'commands' => [
                'start' => "$base start --engine=$engine$asRoot", 'stop' => "$base stop --engine=$engine$asRoot",
                'restart' => "$base restart --engine=$engine$asRoot", 'reload' => "$base restart --engine=$engine$asRoot", 'status' => "$base status --engine=$engine$asRoot",
            ],
            'logs' => [self::existing("$real/var/log/velocity.log")],
        ];
    }

    public static function build(RunResult $result, Plan $plan, Facts $facts, ?string $journalFile): self
    {
        $p = $plan->parameters;
        $ex = $result->exports;
        $path = (string) ($ex['code']['path'] ?? $ex['install']['path'] ?? $p['path'] ?? '');
        $real = $path !== '' ? (realpath($path) ?: $path) : '';
        $php = (string) ($facts->get('php_binary') ?: PHP_BINARY);
        $db = (string) ($p['database'] ?? 'sqlite');
        $url = (string) ($ex['install']['url'] ?? $p['url'] ?? '');
        $engine = '';
        foreach ($ex as $e) {
            $engine = (string) ($e['engine'] ?? $engine);
        }
        $port = (int) (parse_url($url, PHP_URL_PORT) ?: 0);

        $services = [];
        if ($engine === 'qbix' || $engine === 'frankenphp' || $engine === 'velocity') {
            $services[] = self::velocityService($real, $php, $engine, $port, (bool) $facts->get('root'));
        } elseif ($engine === 'php') {
            $cmd = sprintf('cd %s && nohup %s -S 127.0.0.1:%d index.php >> var/log/php-server.log 2>&1 &', escapeshellarg($real), escapeshellarg($php), $port ?: 8087);
            $services[] = [
                'name' => 'web', 'what' => "PHP's own server on port " . ($port ?: 8087) . ' (development only; use Velocity or a web server in production)', 'kind' => 'php-server',
                'commands' => [
                    'start' => $cmd, 'stop' => sprintf("pkill -f -- '-S 127.0.0.1:%d index[.]php'", $port ?: 8087),
                    'restart' => sprintf("pkill -f -- '-S 127.0.0.1:%d index[.]php'; %s", $port ?: 8087, $cmd), 'reload' => '',
                    'status' => sprintf("pgrep -af -- '-S 127.0.0.1:%d index[.]php'", $port ?: 8087),
                ],
                'logs' => ["$real/var/log/php-server.log"],
            ];
        }
        // services a step declares itself (the Apache and nginx stacks: the web server and the site's PHP-FPM)
        foreach ($ex as $e) {
            foreach ((array) ($e['services'] ?? []) as $s) {
                if (is_array($s) && isset($s['name'], $s['commands'])) {
                    $services[] = $s + ['what' => $s['name'], 'kind' => '', 'logs' => []];
                }
            }
        }
        $unit = (string) ($ex['cron']['unit'] ?? '');
        if ($unit !== '') {
            $services[] = [
                'name' => 'cron', 'what' => "Exponential cronjobs (systemd timer $unit.timer)", 'kind' => 'systemd-timer',
                'commands' => [
                    'start' => "systemctl start $unit.timer", 'stop' => "systemctl stop $unit.timer", 'restart' => "systemctl restart $unit.timer",
                    'reload' => '', 'status' => "systemctl list-timers $unit.timer --no-pager; systemctl status $unit.service --no-pager",
                ],
                'logs' => ["journalctl -u $unit.service"],
            ];
        } elseif (($task = (string) ($ex['cron']['task'] ?? '')) !== '') {
            // Windows: a scheduled task (schtasks.exe), not a crontab line
            $services[] = [
                'name' => 'cron', 'what' => "Exponential cronjobs (scheduled task $task)", 'kind' => 'scheduled-task',
                'commands' => [
                    'start' => "schtasks.exe /change /tn \"$task\" /enable", 'stop' => "schtasks.exe /change /tn \"$task\" /disable",
                    'restart' => "schtasks.exe /run /tn \"$task\"", 'reload' => '', 'status' => "schtasks.exe /query /tn \"$task\"",
                ],
                'logs' => [self::existing("$real/var/log/cron.log")],
            ];
        } elseif (isset($ex['cron'])) {
            $services[] = [
                'name' => 'cron', 'what' => 'Exponential cronjobs (a crontab line)', 'kind' => 'crontab',
                'commands' => ['start' => '', 'stop' => '', 'restart' => '', 'reload' => '', 'status' => 'crontab -l | grep -F ' . escapeshellarg($real)],
                'logs' => [self::existing("$real/var/log/cronjob.log")],
            ];
        }

        $database = ['engine' => $db];
        if ($db === 'sqlite') {
            $database['file'] = self::existing("$real/var/storage/sqlite3/exponential.db") ?: self::existing("$real/exponential.db") ?: "$real/var (SQLite file)";
        } else {
            $database += ['host' => (string) ($p['db_host'] ?? 'localhost'), 'name' => (string) (($p['db_name'] ?? '') ?: 'exponential'), 'user' => (string) ($p['db_user'] ?? '')];
        }

        $data = [
            'schema' => 1,
            'ok' => $result->ok,
            'run' => $result->runId,
            'recipe' => $plan->recipe,
            'when' => gmdate('c'),
            'seconds' => round($result->seconds, 1),
            'installed' => [
                'path' => $real,
                'owner' => self::owner($real),
                'exponential' => (string) ($p['version'] ?? ''),
                'php' => ['binary' => $php, 'version' => (string) $facts->get('php_version'), 'static' => (bool) $facts->get('php_static')],
                'database' => $database,
                'web' => ['engine' => $engine, 'url' => $url, 'port' => $port, 'domain' => (string) ($p['domain'] ?? ''), 'tls' => str_starts_with($url, 'https://')],
                'site_package' => (string) ($p['package'] ?? ''),
            ],
            'access' => [
                'site' => (string) ($ex['install']['site_url'] ?? ''),
                'admin' => (string) ($ex['install']['admin_url'] ?? ''),
                'user' => (string) ($ex['install']['admin_user'] ?? 'admin'),
                'password_file' => (string) ($ex['install']['password_file'] ?? ''),
            ],
            'services' => $services,
            'logs' => array_values(array_filter([
                $journalFile,
                self::existing("$real/var/log/error.log"),
                self::existing("$real/var/log/warning.log"),
                self::existing("$real/var/log/php-server.log"),
            ])),
            'next' => self::nextSteps($p, $engine, $result->ok),
        ];
        if (!$result->ok) {
            $data['failure'] = ['step' => $result->failedStep, 'class' => $result->errorClass, 'error' => $result->error, 'rolled_back' => $result->rolledBack];
        }
        return new self($data);
    }

    /** @param array<string,mixed> $p @return list<string> */
    private static function nextSteps(array $p, string $engine, bool $ok): array
    {
        if (!$ok) {
            return ['Read the failed step above and the journal; run the same command again to continue (finished steps are skipped).',
                'exp-install rollback <run> undoes the steps of this run that registered an undo.'];
        }
        $next = ['Log in to the admin, change the generated password, then delete the password file.'];
        if ($engine === 'php') {
            $next[] = 'PHP\'s own server is for development: for production run exp-install with --domain=<your domain> (a web server and TLS), or Exponential 6.0.15+ for Velocity.';
        }
        if (($p['domain'] ?? '') === '') {
            $next[] = 'To go public: exp-install --domain=example.com (a vhost and a Let\'s Encrypt certificate where the domain points here).';
        }
        $next[] = 'Control the services: exp-install start|stop|restart|status [web|cron|all] (each prints the native command it runs).';
        $next[] = 'See this again: exp-install report --path=<install>; remove everything the installer added: exp-install uninstall --path=<install>.';
        return $next;
    }

    private static function existing(string $file): string
    {
        return is_file($file) ? $file : '';
    }

    private static function owner(string $path): string
    {
        if ($path === '' || !file_exists($path)) {
            return '';
        }
        $uid = (int) @fileowner($path);
        if (function_exists('posix_getpwuid')) {
            $pw = posix_getpwuid($uid);
            if (is_array($pw)) {
                return (string) $pw['name'];
            }
        }
        return (string) $uid;
    }

    /**
     * A later run on an install (a server switch, a day-2 recipe) that is not an install itself: the install's report
     * stays, and what the run changed replaces its part. A service the run declares replaces the one of that name;
     * drop_services names services that go (a switch from Velocity to a stack drops nothing it does not replace, a
     * switch away from a stack drops its PHP-FPM entry). The web engine follows the run's engine. Each such run is
     * listed under history.
     */
    public function updatedBy(RunResult $result, string $recipe): self
    {
        $data = $this->data;
        $data['history'] = (array) ($data['history'] ?? []);
        $data['history'][] = ['run' => $result->runId, 'recipe' => $recipe, 'when' => gmdate('c'), 'ok' => $result->ok]
            + ($result->ok ? [] : ['failed_step' => $result->failedStep, 'error' => $result->error]);
        if (!$result->ok) {
            return new self($data);
        }
        foreach ($result->exports as $e) {
            $new = array_values(array_filter((array) ($e['services'] ?? []), fn ($s) => is_array($s) && isset($s['name'], $s['commands'])));
            $drop = array_merge((array) ($e['drop_services'] ?? []), array_column($new, 'name'));
            if ($new !== [] || isset($e['drop_services'])) {
                $data['services'] = array_values(array_filter((array) ($data['services'] ?? []), fn ($s) => !in_array($s['name'] ?? '', $drop, true)));
                foreach (array_reverse($new) as $s) {
                    array_unshift($data['services'], $s + ['what' => $s['name'], 'kind' => '', 'logs' => []]);
                }
            }
            if (isset($e['engine']) && is_string($e['engine'])) {
                $data['installed']['web']['engine'] = $e['engine'];
            }
        }
        $data['when'] = gmdate('c');
        return new self($data);
    }

    /** Writes report.json and report.txt into the install (0600). Returns the JSON file, or null when not writable. */
    public function save(): ?string
    {
        $path = (string) ($this->data['installed']['path'] ?? '');
        if ($path === '' || !is_dir($path)) {
            return null;
        }
        $dir = "$path/" . self::DIR;
        if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
            return null;
        }
        $old = umask(0077);
        try {
            file_put_contents("$dir/report.json", json_encode($this->data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
            file_put_contents("$dir/report.txt", implode("\n", $this->lines()) . "\n");
        } finally {
            umask($old);
        }
        return "$dir/report.json";
    }

    public static function load(string $path): ?self
    {
        $file = rtrim($path, '/') . '/' . self::DIR . '/report.json';
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        return is_array($data) ? new self($data) : null;
    }

    /** The report as text, section by section, for the terminal and report.txt. @return list<string> */
    public function lines(): array
    {
        $d = $this->data;
        $i = $d['installed'];
        $l = [];
        $l[] = 'What was installed';
        $l[] = sprintf('  %-16s %s%s', 'Exponential', $i['exponential'] !== '' ? $i['exponential'] : '(channel default)', $i['site_package'] !== '' ? ', site package ' . $i['site_package'] : '');
        $l[] = sprintf('  %-16s %s%s', 'Folder', $i['path'], $i['owner'] !== '' ? " (owner {$i['owner']})" : '');
        $l[] = sprintf('  %-16s %s %s%s', 'PHP', $i['php']['version'], $i['php']['binary'], $i['php']['static'] ? ' (static build)' : '');
        $dbl = $i['database']['engine'] === 'sqlite' ? 'SQLite, ' . ($i['database']['file'] ?? '') : sprintf('%s, database %s on %s, user %s', $i['database']['engine'], $i['database']['name'] ?? '', $i['database']['host'] ?? '', ($i['database']['user'] ?? '') ?: '(default)');
        $l[] = sprintf('  %-16s %s', 'Database', $dbl);
        $l[] = sprintf('  %-16s %s%s%s', 'Web', $i['web']['engine'] !== '' ? $i['web']['engine'] : 'none started', $i['web']['port'] ? ', port ' . $i['web']['port'] : '', $i['web']['tls'] ? ', TLS' : ', no TLS');
        $a = $d['access'];
        $l[] = '';
        $l[] = 'How to reach it';
        $l[] = sprintf('  %-16s %s', 'Site', $a['site']);
        $l[] = sprintf('  %-16s %s', 'Admin', $a['admin']);
        $l[] = sprintf('  %-16s %s', 'Login', $a['user']);
        if ($a['password_file'] !== '') {
            $l[] = sprintf('  %-16s %s (0600; delete it after the first login)', 'Password in', $a['password_file']);
        }
        if ($d['services'] !== []) {
            $l[] = '';
            $l[] = 'Services and how to control them (exp-install start|stop|restart|status <name> runs these)';
            foreach ($d['services'] as $s) {
                $l[] = sprintf('  %-16s %s', $s['name'], $s['what']);
                foreach (['start', 'stop', 'restart', 'status'] as $verb) {
                    if (($s['commands'][$verb] ?? '') !== '') {
                        $l[] = sprintf('    %-8s %s', $verb, $s['commands'][$verb]);
                    }
                }
            }
        }
        $logs = $d['logs'];
        foreach ($d['services'] as $s) {
            foreach ($s['logs'] as $log) {
                if ($log !== '' && !in_array($log, $logs, true)) {
                    $logs[] = $log;
                }
            }
        }
        if ($logs !== []) {
            $l[] = '';
            $l[] = 'Logs';
            foreach ($logs as $log) {
                $l[] = '  ' . $log;
            }
        }
        if (isset($d['failure'])) {
            $l[] = '';
            $l[] = 'What failed';
            $l[] = sprintf('  %-16s %s (%s)', 'Step', (string) $d['failure']['step'], (string) $d['failure']['class']);
        }
        $l[] = '';
        $l[] = 'Next steps';
        foreach ($d['next'] as $n => $s) {
            $l[] = sprintf('  %d. %s', $n + 1, $s);
        }
        return $l;
    }
}
