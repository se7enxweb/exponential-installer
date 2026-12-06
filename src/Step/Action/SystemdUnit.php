<?php

declare(strict_types=1);

namespace Exponential\Installer\Step\Action;

use Exponential\Installer\Step\Check;
use Exponential\Installer\Step\Context;
use Exponential\Installer\Step\Outcome;
use Exponential\Installer\Step\StepFailed;
use Exponential\Installer\Telemetry\ErrorClass;

/**
 * A systemd unit of the installer's own (/etc/systemd/system/<name>), enabled and started. Done when the file has
 * this content and the unit is active. Undo stops and disables it and puts the old file back (or removes it), so a
 * rollback and an uninstall leave the host as it was. A cluster's Valkey on the private address and the shared
 * storage's mount are units like this.
 */
class SystemdUnit extends BaseAction
{
    public const DIR = '/etc/systemd/system';

    public function name(): string
    {
        return 'systemd.unit';
    }

    public function schema(): array
    {
        return self::object([
            'name' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9@._\\\\-]+\\.(service|mount|timer|socket)$'],
            'content' => ['type' => 'string', 'minLength' => 1],
        ], ['name', 'content']);
    }

    public function describe(array $with): string
    {
        return 'systemd unit ' . $with['name'];
    }

    public function check(array $with, Context $context): Check
    {
        $file = self::DIR . '/' . $with['name'];
        if (!is_file($file) || file_get_contents($file) !== $with['content']) {
            return Check::needed();
        }
        $r = $context->runner->run(['systemctl', 'is-active', '--quiet', $with['name']], null, [], null, 30);
        return $r->ok() ? Check::done($with['name'] . ' is active') : Check::needed($with['name'] . ' is not active');
    }

    public function apply(array $with, Context $context): Outcome
    {
        return $this->install((string) $with['name'], (string) $with['content'], $context);
    }

    protected function install(string $name, string $content, Context $context): Outcome
    {
        $file = self::DIR . '/' . $name;
        $old = is_file($file) ? (string) file_get_contents($file) : null;
        if (@file_put_contents($file, $content) === false) {
            throw new StepFailed("Cannot write $file", ErrorClass::PERMISSION);
        }
        @chmod($file, 0644);
        $undo = ['name' => $name, 'file' => $file, 'old' => $old];
        $this->exec($context, ['systemctl', 'daemon-reload'], ErrorClass::SYSTEMD);
        try {
            $this->exec($context, ['systemctl', 'enable', $name], ErrorClass::SYSTEMD);
            $this->exec($context, ['systemctl', 'restart', $name], ErrorClass::SYSTEMD, null, [], 300);
        } catch (StepFailed $e) {
            $status = $context->runner->run(['systemctl', 'status', '--no-pager', '-n', '8', $name], null, [], null, 30);
            $this->undo($undo, $context);
            throw new StepFailed($e->getMessage() . "\n" . $status->tail(8), ErrorClass::SYSTEMD);
        }
        return new Outcome("$name enabled and running", $undo);
    }

    public function undo(array $undo, Context $context): void
    {
        $context->runner->run(['systemctl', 'disable', '--now', (string) $undo['name']], null, [], null, 120);
        if ($undo['old'] === null) {
            @unlink((string) $undo['file']);
        } else {
            file_put_contents((string) $undo['file'], (string) $undo['old']);
        }
        $context->runner->run(['systemctl', 'daemon-reload'], null, [], null, 60);
    }

    /** The unit name systemd gives a path (systemd-escape --path): /mnt/exp-share -> mnt-exp\x2dshare. */
    public static function escapePath(string $path): string
    {
        $path = trim(preg_replace('#/+#', '/', $path) ?? $path, '/');
        if ($path === '') {
            return '-';
        }
        $out = '';
        foreach (explode('/', $path) as $i => $part) {
            $out .= ($i > 0 ? '-' : '');
            for ($k = 0, $n = strlen($part); $k < $n; $k++) {
                $c = $part[$k];
                $ok = ctype_alnum($c) || $c === '_' || ($c === '.' && $k > 0) || ($c === ':' );
                $out .= $ok ? $c : sprintf('\\x%02x', ord($c));
            }
        }
        return $out;
    }
}
