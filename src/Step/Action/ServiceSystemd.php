<?php

declare(strict_types=1);

namespace Exponential\Installer\Step\Action;

use Exponential\Installer\Step\Check;
use Exponential\Installer\Step\Context;
use Exponential\Installer\Step\Outcome;
use Exponential\Installer\Telemetry\ErrorClass;

/** Enables and starts (or reloads) a systemd unit. */
final class ServiceSystemd extends BaseAction
{
    public function name(): string
    {
        return 'service.systemd';
    }

    public function schema(): array
    {
        return self::object(['unit' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9@._-]+$'], 'state' => ['enum' => ['started', 'reloaded', 'restarted']]], ['unit']);
    }

    public function describe(array $with): string
    {
        return ($with['state'] ?? 'started') . ' ' . $with['unit'];
    }

    public function check(array $with, Context $context): Check
    {
        if (($with['state'] ?? 'started') !== 'started') {
            return Check::needed();
        }
        $r = $context->runner->run(['systemctl', 'is-active', $with['unit']], null, [], null, 30);
        return trim($r->out) === 'active' ? Check::done('active') : Check::needed();
    }

    public function apply(array $with, Context $context): Outcome
    {
        $state = $with['state'] ?? 'started';
        $verb = ['started' => 'start', 'reloaded' => 'reload', 'restarted' => 'restart'][$state];
        $this->exec($context, ['systemctl', 'enable', $with['unit']], ErrorClass::SYSTEMD);
        $this->exec($context, ['systemctl', $verb, $with['unit']], ErrorClass::SYSTEMD);
        return new Outcome("$verb {$with['unit']}");
    }
}
