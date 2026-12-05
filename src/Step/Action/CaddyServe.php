<?php

declare(strict_types=1);

namespace Exponential\Installer\Step\Action;

use Exponential\Installer\Stack\Vhost;
use Exponential\Installer\Step\Check;
use Exponential\Installer\Step\Context;
use Exponential\Installer\Step\Outcome;
use Exponential\Installer\Step\StepFailed;
use Exponential\Installer\Support\Heartbeat;
use Exponential\Installer\Telemetry\ErrorClass;

/**
 * Serves a site with Caddy and FrankenPHP (stack caddy-frankenphp): one static binary with PHP built in, pinned by
 * sha256 in the signed manifest (frankenphp), no PHP-FPM. Every Exponential version, including those before
 * Velocity (6.0.0-6.0.14), runs on it.
 *
 * - The binary goes to /usr/local/lib/exp-install/frankenphp/<version>/ as root (readable by the site's owner), else
 *   to ~/.exp-install/frankenphp/<version>/; journaled, removed by uninstall.
 * - The Caddyfile is the kernel's own FrankenPHP rules (Vhost::caddy) in var/exp-install/Caddyfile, validated before
 *   it is used; Caddy's state stays in var/exp-install/caddy, its admin endpoint is a unix socket in the install.
 * - It runs as the install's owner: a systemd unit of its own (with the capability to bind a low port), or a plain
 *   process where there is no systemd.
 */
final class CaddyServe extends BaseAction
{
    public function name(): string
    {
        return 'stack.caddy';
    }

    public function schema(): array
    {
        $s = ['type' => 'string'];
        return self::object(['path' => $s, 'url' => $s, 'server_name' => $s], ['path', 'url']);
    }

    public function describe(array $with): string
    {
        return "Caddy with FrankenPHP serves {$with['url']}";
    }

    /** The files of the stack in the install. @return array{conf:string,data:string,admin:string,pid:string,log:string} */
    public static function files(string $path): array
    {
        $d = rtrim($path, '/') . '/var/exp-install';
        return ['conf' => "$d/Caddyfile", 'data' => "$d/caddy", 'admin' => "$d/caddy-admin.sock", 'pid' => "$d/caddy.pid", 'log' => rtrim($path, '/') . '/var/log/caddy.log'];
    }

    public static function unit(string $id, string $binary, array $f, string $root, string $user): string
    {
        return "[Unit]\nDescription=Caddy with FrankenPHP for Exponential in $root (exp-install)\nAfter=network.target\n\n"
            . "[Service]\nType=simple\n" . ($user !== 'root' ? "User=$user\nGroup=$user\n" : '')
            . "Environment=XDG_DATA_HOME={$f['data']} XDG_CONFIG_HOME={$f['data']}\nWorkingDirectory=$root\n"
            . "ExecStart=$binary run --config {$f['conf']} --adapter caddyfile\n"
            . "ExecReload=$binary reload --config {$f['conf']} --adapter caddyfile --address unix/{$f['admin']}\n"
            . "AmbientCapabilities=CAP_NET_BIND_SERVICE\nRestart=on-failure\n\n[Install]\nWantedBy=multi-user.target\n";
    }

    public function check(array $with, Context $context): Check
    {
        $path = (string) (realpath($with['path']) ?: $with['path']);
        if (is_file(self::files($path)['conf']) && $this->answers($context, rtrim($with['url'], '/') . '/')) {
            return Check::done('Caddy with FrankenPHP serves the site', ['engine' => 'caddy-frankenphp', 'services' => $this->services($path, $with['url'], $context)]);
        }
        return Check::needed();
    }

    public function apply(array $with, Context $context): Outcome
    {
        $path = (string) (realpath($with['path']) ?: $with['path']);
        $id = StackServe::id($path);
        $root = (bool) $context->facts->get('root');
        $systemd = $root && (bool) $context->facts->get('systemd');
        $binary = $this->binary($context);
        $f = self::files($path);
        @mkdir($f['data'], 0700, true);
        @mkdir(dirname($f['log']), 0775, true);
        $port = (int) (parse_url($with['url'], PHP_URL_PORT) ?: 80);
        $owner = function_exists('posix_getpwuid') ? (string) (posix_getpwuid((int) @fileowner($path))['name'] ?? 'root') : 'root';
        $site = StackServe::site($with, $path, $owner, false);
        file_put_contents($f['conf'], Vhost::caddy($site, $f['admin']));
        if ($root && $owner !== 'root') {
            @chown($f['data'], $owner);
        }
        $env = ['XDG_DATA_HOME' => $f['data'], 'XDG_CONFIG_HOME' => $f['data']];
        $test = $context->runner->run([$binary, 'validate', '--config', $f['conf'], '--adapter', 'caddyfile'], $path, $env, null, 60);
        if (!$test->ok()) {
            throw new StepFailed('Caddy refuses the configuration: ' . $test->tail(4), ErrorClass::SERVE);
        }
        if ($systemd) {
            $unit = "/etc/systemd/system/$id-caddy.service";
            file_put_contents($unit, self::unit($id, $binary, $f, $path, $owner));
            $context->journal->log('created', ['kind' => 'files', 'files' => [$unit], 'unit' => "$id-caddy.service"]);
            $this->exec($context, ['systemctl', 'daemon-reload'], ErrorClass::SYSTEMD);
            $this->exec($context, ['systemctl', 'enable', '--now', "$id-caddy.service"], ErrorClass::SYSTEMD);
        } else {
            $pid = $context->runner->spawn([$binary, 'run', '--config', $f['conf'], '--adapter', 'caddyfile', '--pidfile', $f['pid']], $path, $env, $f['log']);
            $context->journal->log('spawn', ['what' => 'frankenphp', 'pid' => $pid]);
        }
        for ($i = 0; $i < 80; $i++) {
            if ($this->answers($context, rtrim($with['url'], '/') . '/')) {
                return new Outcome("Caddy with FrankenPHP serves {$with['url']}", null, ['engine' => 'caddy-frankenphp', 'services' => $this->services($path, $with['url'], $context)]);
            }
            Heartbeat::sleep(0.25);
        }
        throw new StepFailed("The site does not answer at {$with['url']} through Caddy (see {$f['log']})", ErrorClass::SERVE);
    }

    /**
     * Writes the Caddyfile for the site on its port and $extraPorts, has Caddy validate it and reload gracefully
     * through its admin socket (a server switch: the front port and the side port for a moment).
     *
     * @param list<int> $extraPorts
     */
    public function reconfigure(Context $context, string $path, string $url, array $extraPorts): void
    {
        $f = self::files($path);
        $binary = $this->binary($context);
        $owner = function_exists('posix_getpwuid') ? (string) (posix_getpwuid((int) @fileowner($path))['name'] ?? 'root') : 'root';
        $site = StackServe::site(['url' => $url, 'extra_ports' => $extraPorts], $path, $owner, false);
        $before = (string) @file_get_contents($f['conf']);
        file_put_contents($f['conf'], Vhost::caddy($site, $f['admin']));
        $env = ['XDG_DATA_HOME' => $f['data'], 'XDG_CONFIG_HOME' => $f['data']];
        $test = $context->runner->run([$binary, 'validate', '--config', $f['conf'], '--adapter', 'caddyfile'], $path, $env, null, 60);
        if (!$test->ok()) {
            file_put_contents($f['conf'], $before);
            throw new StepFailed('Caddy refuses the configuration: ' . $test->tail(4), ErrorClass::SERVE);
        }
        $argv = [$binary, 'reload', '--config', $f['conf'], '--adapter', 'caddyfile', '--address', 'unix/' . $f['admin']];
        $context->line('$ ' . implode(' ', $argv));
        $r = $context->runner->run($argv, $path, $env, null, 60);
        if (!$r->ok()) {
            throw new StepFailed('Caddy did not reload: ' . $r->tail(3), ErrorClass::SERVE);
        }
    }

    /** Stops the site's Caddy (and keeps it from starting at boot); start() brings it back. */
    public function stop(Context $context, string $path): void
    {
        $id = StackServe::id($path);
        if ($context->facts->get('root') && $context->facts->get('systemd')) {
            $context->line("\$ systemctl disable --now $id-caddy");
            $context->runner->run(['systemctl', 'disable', '--now', "$id-caddy"], null, [], null, 60);
            return;
        }
        $pid = (int) trim((string) @file_get_contents(self::files($path)['pid']));
        if ($pid > 1 && function_exists('posix_kill')) {
            $context->line("\$ kill $pid");
            posix_kill($pid, 15);
            for ($i = 0; $i < 60 && posix_kill($pid, 0); $i++) {
                Heartbeat::sleep(0.25);
            }
        }
    }

    /** The pinned FrankenPHP binary: downloaded once, checked against the manifest's sha256. */
    public function binary(Context $context): string
    {
        $platform = $context->facts->get('os') . '-' . $context->facts->get('arch');
        $pin = $context->vars['manifest']['frankenphp'][$platform] ?? null;
        if (!is_array($pin)) {
            throw new StepFailed("The manifest names no FrankenPHP build for $platform", ErrorClass::PACKAGE_MANAGER, 'Use another stack (--set=serve=apache-fpm or nginx-fpm).');
        }
        $base = $context->facts->get('root') ? '/usr/local/lib/exp-install' : ((string) getenv('HOME') . '/.exp-install');
        $binary = "$base/frankenphp/{$pin['version']}/frankenphp";
        if (is_file($binary) && hash_file('sha256', $binary) === $pin['sha256']) {
            return $binary;
        }
        $before = ExponentialServe::snapshot([$base]);
        @mkdir(dirname($binary), 0755, true);
        try {
            $context->http->download($pin['url'], $binary, $pin['sha256'], $context->progress('FrankenPHP'));
        } catch (\Exponential\Installer\Support\ChecksumMismatch $e) {
            throw new StepFailed($e->getMessage(), ErrorClass::CHECKSUM);
        }
        chmod($binary, 0755);
        $context->journal->log('created', ['kind' => 'paths', 'roots' => [$base], 'paths' => array_values(array_diff(ExponentialServe::snapshot([$base]), $before)), 'by' => 'the FrankenPHP download']);
        return $binary;
    }

    /** @return list<array<string,mixed>> */
    public function services(string $path, string $url, Context $context): array
    {
        $id = StackServe::id($path);
        $f = self::files($path);
        $port = (int) (parse_url($url, PHP_URL_PORT) ?: 80);
        $systemd = $context->facts->get('root') && $context->facts->get('systemd');
        $commands = $systemd
            ? ['start' => "systemctl start $id-caddy", 'stop' => "systemctl stop $id-caddy", 'restart' => "systemctl restart $id-caddy", 'reload' => "systemctl reload $id-caddy", 'status' => "systemctl status $id-caddy --no-pager"]
            : ['start' => '', 'stop' => "kill \$(cat {$f['pid']})", 'restart' => '', 'reload' => '', 'status' => "ls -l {$f['admin']}"];
        return [['name' => 'web', 'what' => "Caddy with FrankenPHP on port $port (configuration {$f['conf']})", 'kind' => 'caddy-frankenphp', 'commands' => $commands, 'logs' => [$f['log'], "$path/var/log/caddy-access.log"]]];
    }

    private function answers(Context $context, string $url): bool
    {
        try {
            return in_array((int) $context->http->request('GET', $url, null, [], ['follow' => true])['status'], [200, 301, 302], true);
        } catch (\Throwable) {
            return false;
        }
    }
}
