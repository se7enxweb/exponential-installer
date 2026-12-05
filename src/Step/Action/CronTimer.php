<?php

declare(strict_types=1);

namespace Exponential\Installer\Step\Action;

use Exponential\Installer\Step\Check;
use Exponential\Installer\Step\Context;
use Exponential\Installer\Step\Outcome;
use Exponential\Installer\Telemetry\ErrorClass;

/**
 * Cronjobs as a systemd timer (runcronjobs.php every 5 minutes, as the site's owner) where systemd runs and the
 * person is root. The kernel's installer writes a crontab otherwise; this step then has nothing to do.
 */
final class CronTimer extends BaseAction
{
    public function name(): string
    {
        return 'cron.timer';
    }

    public function schema(): array
    {
        return self::object(['path' => ['type' => 'string'], 'name' => ['type' => 'string', 'pattern' => '^[a-z0-9-]+$'], 'every' => ['type' => 'string', 'pattern' => '^[0-9]+min$']], ['path']);
    }

    public function describe(array $with): string
    {
        return 'cronjobs every ' . ($with['every'] ?? '5min') . ' (systemd timer, or a scheduled task on Windows)';
    }

    private static function unit(array $with): string
    {
        return 'exp-cron-' . ($with['name'] ?? substr(sha1(rtrim($with['path'], '/')), 0, 8));
    }

    /** The Windows task's name, in the task folder \Exponential. */
    public static function task(array $with): string
    {
        return '\\Exponential\\' . self::unit($with);
    }

    /** The script the Windows task runs: into the install, runcronjobs.php, its output to var/log/cron.log. */
    public static function cronCmd(string $path, string $php): string
    {
        return "@echo off\r\ncd /d \"$path\"\r\n\"$php\" runcronjobs.php -q >> \"$path\\var\\log\\cron.log\" 2>&1\r\n";
    }

    public function check(array $with, Context $context): Check
    {
        if ($context->facts->get('os') === 'windows') {
            if (!$context->facts->get('root')) {
                return Check::done('not Administrator: add a scheduled task yourself that runs php runcronjobs.php -q in ' . rtrim($with['path'], '/\\') . ' every 5 minutes', ['mode' => 'manual']);
            }
            $r = $context->runner->run(['schtasks.exe', '/query', '/tn', self::task($with)], null, [], null, 60);
            return $r->ok() ? Check::done('scheduled task in place', ['task' => self::task($with)]) : Check::needed();
        }
        if (!$context->facts->get('systemd') || !$context->facts->get('root')) {
            return is_file(rtrim($with['path'], '/') . '/bin/php/install.php')
                ? Check::done('no systemd as root here: the kernel\'s crontab runs the cronjobs', ['mode' => 'crontab'])
                : Check::done('no systemd as root here: add the cronjobs yourself: */5 * * * * cd ' . rtrim($with['path'], '/') . ' && php runcronjobs.php -q', ['mode' => 'manual']);
        }
        return is_file('/etc/systemd/system/' . self::unit($with) . '.timer') ? Check::done('timer in place', ['unit' => self::unit($with)]) : Check::needed();
    }

    public function apply(array $with, Context $context): Outcome
    {
        if ($context->facts->get('os') === 'windows') {
            return $this->applyWindows($with, $context);
        }
        $path = rtrim($with['path'], '/');
        $unit = self::unit($with);
        $owner = function_exists('posix_getpwuid') ? (posix_getpwuid((int) fileowner($path))['name'] ?? 'root') : 'root';
        $service = "[Unit]\nDescription=Exponential cronjobs for $path\n\n[Service]\nType=oneshot\nUser=$owner\nWorkingDirectory=$path\nExecStart={$context->php()} runcronjobs.php -q" . ($owner === 'root' ? ' --allow-root-user' : '') . "\nNice=10\n";
        $timer = "[Unit]\nDescription=Exponential cronjobs for $path\n\n[Timer]\nOnBootSec=2min\nOnUnitActiveSec=" . ($with['every'] ?? '5min') . "\nPersistent=true\n\n[Install]\nWantedBy=timers.target\n";
        file_put_contents("/etc/systemd/system/$unit.service", $service);
        file_put_contents("/etc/systemd/system/$unit.timer", $timer);
        // what uninstall removes: exactly these units
        $context->journal->log('created', ['kind' => 'systemd.unit', 'unit' => "$unit.timer", 'files' => ["/etc/systemd/system/$unit.timer", "/etc/systemd/system/$unit.service"], 'path' => $path]);
        $this->exec($context, ['systemctl', 'daemon-reload'], ErrorClass::SYSTEMD);
        $this->exec($context, ['systemctl', 'enable', '--now', "$unit.timer"], ErrorClass::SYSTEMD);
        return new Outcome("$unit.timer enabled", ['unit' => $unit], ['unit' => $unit]);
    }

    /** Windows: a scheduled task as SYSTEM every 5 minutes (the folder \Exponential), journaled for uninstall. */
    private function applyWindows(array $with, Context $context): Outcome
    {
        $path = rtrim((string) (realpath($with['path']) ?: $with['path']), '/\\');
        $every = (int) ($with['every'] ?? '5min');
        @mkdir("$path\\var\\exp-install", 0700, true);
        @mkdir("$path\\var\\log", 0775, true);
        $script = "$path\\var\\exp-install\\cron.cmd";
        file_put_contents($script, self::cronCmd($path, $context->php()));
        $task = self::task($with);
        $this->exec($context, ['schtasks.exe', '/create', '/tn', $task, '/tr', "\"$script\"", '/sc', 'minute', '/mo', (string) max(1, $every), '/ru', 'SYSTEM', '/rl', 'HIGHEST', '/f'], ErrorClass::SYSTEMD);
        $context->journal->log('created', ['kind' => 'files', 'files' => [$script]]);
        $context->journal->log('created', ['kind' => 'commands', 'what' => "the scheduled task $task", 'undo' => [['schtasks.exe', '/delete', '/tn', $task, '/f']]]);
        return new Outcome("scheduled task $task every {$every} minutes", ['task' => $task], ['task' => $task]);
    }

    public function undo(array $undo, Context $context): void
    {
        if (isset($undo['task'])) {
            $context->runner->run(['schtasks.exe', '/delete', '/tn', (string) $undo['task'], '/f'], null, [], null, 60);
            return;
        }
        $context->runner->run(['systemctl', 'disable', '--now', $undo['unit'] . '.timer'], null, [], null, 60);
        @unlink('/etc/systemd/system/' . $undo['unit'] . '.timer');
        @unlink('/etc/systemd/system/' . $undo['unit'] . '.service');
    }
}
