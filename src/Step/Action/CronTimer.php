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
        return 'cronjobs every ' . ($with['every'] ?? '5min') . ' (systemd timer)';
    }

    private static function unit(array $with): string
    {
        return 'exp-cron-' . ($with['name'] ?? substr(sha1(rtrim($with['path'], '/')), 0, 8));
    }

    public function check(array $with, Context $context): Check
    {
        if (!$context->facts->get('systemd') || !$context->facts->get('root')) {
            return is_file(rtrim($with['path'], '/') . '/bin/php/install.php')
                ? Check::done('no systemd as root here: the kernel\'s crontab runs the cronjobs', ['mode' => 'crontab'])
                : Check::done('no systemd as root here: add the cronjobs yourself: */5 * * * * cd ' . rtrim($with['path'], '/') . ' && php runcronjobs.php -q', ['mode' => 'manual']);
        }
        return is_file('/etc/systemd/system/' . self::unit($with) . '.timer') ? Check::done('timer in place', ['unit' => self::unit($with)]) : Check::needed();
    }

    public function apply(array $with, Context $context): Outcome
    {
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

    public function undo(array $undo, Context $context): void
    {
        $context->runner->run(['systemctl', 'disable', '--now', $undo['unit'] . '.timer'], null, [], null, 60);
        @unlink('/etc/systemd/system/' . $undo['unit'] . '.timer');
        @unlink('/etc/systemd/system/' . $undo['unit'] . '.service');
    }
}
