<?php

declare(strict_types=1);

namespace Exponential\Installer\Step\Action;

use Exponential\Installer\Step\Check;
use Exponential\Installer\Step\Context;
use Exponential\Installer\Step\Outcome;
use Exponential\Installer\Step\StepFailed;
use Exponential\Installer\Telemetry\ErrorClass;

/**
 * An HAProxy frontend and backend for the web nodes, in its own file (conf.d style), checked with
 * `haproxy -c` before it is kept. The old file comes back on undo.
 */
final class HaproxyBackend extends BaseAction
{
    public function name(): string
    {
        return 'haproxy.backend';
    }

    public function schema(): array
    {
        return self::object([
            'file' => ['type' => 'string'],
            'name' => ['type' => 'string', 'pattern' => '^[a-z0-9_]+$'],
            'servers' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9.:,\[\] -]+$'],
            'bind' => ['type' => 'string'],
            'check' => ['type' => 'string'],
        ], ['servers']);
    }

    public function describe(array $with): string
    {
        return 'HAProxy backend ' . ($with['name'] ?? 'exp_web') . ': ' . $with['servers'];
    }

    public static function config(array $with): string
    {
        $name = $with['name'] ?? 'exp_web';
        $lines = ["# written by exp-install (haproxy.backend); edit the recipe parameters, not this file", "frontend {$name}_front", '    bind ' . ($with['bind'] ?? ':80'), "    default_backend $name", '', "backend $name", '    balance roundrobin', '    option httpchk GET ' . ($with['check'] ?? '/'),
            // the visitor's address for the kernel (TrustedProxies) and which web node answered, for checks and support
            '    option forwardfor', '    http-response set-header X-Exp-Backend %[srv_name]'];
        $i = 1;
        foreach (array_filter(array_map('trim', explode(',', $with['servers']))) as $server) {
            $lines[] = sprintf('    server web%d %s check inter 5s fall 3 rise 2', $i++, $server);
        }
        return implode("\n", $lines) . "\n";
    }

    private static function file(array $with): string
    {
        return $with['file'] ?? '/etc/haproxy/conf.d/exp-install.cfg';
    }

    /** Debian's haproxy.service reads only haproxy.cfg; this drop-in adds the conf.d folder (EL's unit reads it already). */
    public const DEBIAN_DROPIN = '/etc/systemd/system/haproxy.service.d/exp-install.conf';
    public const DEBIAN_DROPIN_CONTENT = "# written by exp-install: read /etc/haproxy/conf.d as well\n[Service]\nEnvironment=\"CONFIG=/etc/haproxy/haproxy.cfg -f /etc/haproxy/conf.d\"\n";

    private static function needsDropin(array $with, Context $context): bool
    {
        return $context->facts->get('package_manager') === 'apt' && !isset($with['file']) && is_dir('/run/systemd/system');
    }

    public function check(array $with, Context $context): Check
    {
        $file = self::file($with);
        if (self::needsDropin($with, $context) && @file_get_contents(self::DEBIAN_DROPIN) !== self::DEBIAN_DROPIN_CONTENT) {
            return Check::needed('let haproxy.service read ' . dirname($file));
        }
        return is_file($file) && file_get_contents($file) === self::config($with) ? Check::done('unchanged') : Check::needed('write ' . $file);
    }

    public function apply(array $with, Context $context): Outcome
    {
        $file = self::file($with);
        $old = is_file($file) ? (string) file_get_contents($file) : null;
        @mkdir(dirname($file), 0755, true);
        if (@file_put_contents($file, self::config($with)) === false) {
            throw new StepFailed("Cannot write $file", ErrorClass::PERMISSION);
        }
        $r = $context->runner->run(['haproxy', '-c', '-f', '/etc/haproxy/haproxy.cfg', '-f', dirname($file)], null, [], null, 60);
        if (!$r->ok()) {
            $old === null ? @unlink($file) : file_put_contents($file, $old);
            throw new StepFailed('haproxy -c refused the configuration: ' . $r->tail(4), ErrorClass::SYSTEMD);
        }
        $dropin = false;
        if (self::needsDropin($with, $context) && @file_get_contents(self::DEBIAN_DROPIN) !== self::DEBIAN_DROPIN_CONTENT) {
            $dropin = !is_file(self::DEBIAN_DROPIN);
            @mkdir(dirname(self::DEBIAN_DROPIN), 0755, true);
            file_put_contents(self::DEBIAN_DROPIN, self::DEBIAN_DROPIN_CONTENT);
            $context->runner->run(['systemctl', 'daemon-reload'], null, [], null, 60);
            $context->journal->log('created', ['kind' => 'files', 'files' => [self::DEBIAN_DROPIN]]);
        }
        return new Outcome("written $file", ['file' => $file, 'old' => $old, 'dropin' => $dropin]);
    }

    public function undo(array $undo, Context $context): void
    {
        $undo['old'] === null ? @unlink($undo['file']) : file_put_contents($undo['file'], $undo['old']);
        if (!empty($undo['dropin'])) {
            @unlink(self::DEBIAN_DROPIN);
            @rmdir(dirname(self::DEBIAN_DROPIN));
            $context->runner->run(['systemctl', 'daemon-reload'], null, [], null, 60);
        }
    }
}
