<?php

declare(strict_types=1);

namespace Exponential\Installer\Step\Action;

use Exponential\Installer\Step\Check;
use Exponential\Installer\Step\Context;
use Exponential\Installer\Step\Outcome;
use Exponential\Installer\Telemetry\ErrorClass;

/** Runs one command of the site's own console (`bin/php/console <command>`). */
final class ExponentialConsole extends BaseAction
{
    public function name(): string
    {
        return 'exponential.console';
    }

    public function schema(): array
    {
        return self::object([
            'path' => ['type' => 'string'],
            'args' => ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 1],
            'unless_file' => ['type' => 'string'],
        ], ['path', 'args']);
    }

    public function describe(array $with): string
    {
        return 'console ' . implode(' ', $with['args'] ?? []);
    }

    public function check(array $with, Context $context): Check
    {
        if (!empty($with['unless_file']) && file_exists(rtrim($with['path'], '/') . '/' . $with['unless_file'])) {
            return Check::done($with['unless_file'] . ' exists');
        }
        return Check::needed();
    }

    public function apply(array $with, Context $context): Outcome
    {
        $path = rtrim($with['path'], '/');
        $args = $with['args'];
        if ($context->facts->get('root') && !in_array('--allow-root-user', $args, true)) {
            $args[] = '--allow-root-user';
        }
        $this->rootQuiet($path, $context);
        $this->exec($context, [...$context->phpHeavy(), self::console($path), ...$args], ErrorClass::INSTALL, $path);
        return new Outcome('console ' . $with['args'][0]);
    }
}
