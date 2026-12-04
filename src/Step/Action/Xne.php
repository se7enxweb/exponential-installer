<?php

declare(strict_types=1);

namespace Exponential\Installer\Step\Action;

use Exponential\Installer\Step\Check;
use Exponential\Installer\Step\Context;
use Exponential\Installer\Step\Outcome;
use Exponential\Installer\Step\StepFailed;
use Exponential\Installer\Telemetry\ErrorClass;

/**
 * Upgrades go through xne (Exponential Network), never through own steps: plan, upgrade (with its verified backup
 * and automatic rollback) and rollback. This action only calls xne and reads its JSON.
 */
final class Xne extends BaseAction
{
    public function name(): string
    {
        return 'xne.run';
    }

    public function schema(): array
    {
        return self::object([
            'command' => ['enum' => ['detect', 'plan', 'upgrade', 'rollback', 'check']],
            'root' => ['type' => 'string'],
            'channel' => ['enum' => ['stable', 'beta', 'main', 'security']],
            'to' => ['type' => 'string'],
            'backup' => ['type' => 'string'],
        ], ['command', 'root']);
    }

    public function describe(array $with): string
    {
        return "xne {$with['command']} --root={$with['root']}";
    }

    public function check(array $with, Context $context): Check
    {
        if ($with['command'] === 'upgrade') {
            $plan = self::call($context, ['plan', '--root=' . $with['root'], ...self::opts($with)]);
            if (($plan['result']['up_to_date'] ?? false) === true) {
                return Check::done('up to date on this channel');
            }
            if (!empty($plan['result']['blocked'])) {
                throw new StepFailed('xne refuses the upgrade: ' . json_encode($plan['result']['blocked']), ErrorClass::XNE);
            }
        }
        return Check::needed();
    }

    public function apply(array $with, Context $context): Outcome
    {
        $args = [$with['command'], '--root=' . $with['root'], ...self::opts($with)];
        if ($with['command'] === 'rollback' && !empty($with['backup'])) {
            $args[] = $with['backup'];
        }
        $json = self::call($context, $args);
        if (!($json['ok'] ?? false)) {
            throw new StepFailed('xne ' . $with['command'] . ' failed: ' . ($json['result']['error'] ?? 'exit ' . ($json['exit'] ?? '?')) . (($json['result']['rolled_back'] ?? false) ? ' (xne rolled back)' : ''), ErrorClass::XNE);
        }
        return new Outcome('xne ' . $with['command'] . ' PASS', null, ['xne' => $json['result'] ?? []]);
    }

    private static function opts(array $with): array
    {
        $o = [];
        if (!empty($with['channel'])) {
            $o[] = '--channel=' . $with['channel'];
        }
        if (!empty($with['to'])) {
            $o[] = '--to=' . $with['to'];
        }
        return $o;
    }

    private static function call(Context $context, array $args): array
    {
        $r = $context->runner->run(['xne', ...$args, '--json'], null, [], null, 3600);
        $json = json_decode($r->out, true);
        if (!is_array($json)) {
            throw new StepFailed('xne gave no JSON (is xne installed?): ' . $r->tail(3), ErrorClass::XNE);
        }
        return $json;
    }
}
