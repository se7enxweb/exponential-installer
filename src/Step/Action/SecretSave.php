<?php

declare(strict_types=1);

namespace Exponential\Installer\Step\Action;

use Exponential\Installer\Step\Check;
use Exponential\Installer\Step\Context;
use Exponential\Installer\Step\Outcome;
use Exponential\Installer\Step\StepFailed;
use Exponential\Installer\Telemetry\ErrorClass;

/** Saves a credential owner-only (0600 in a 0700 directory), never logged. */
final class SecretSave extends BaseAction
{
    public function name(): string
    {
        return 'secret.save';
    }

    public function schema(): array
    {
        return self::object(['file' => ['type' => 'string'], 'content' => ['type' => 'string']], ['file', 'content']);
    }

    public function describe(array $with): string
    {
        return 'save the credentials to ' . $with['file'] . ' (0600)';
    }

    public function check(array $with, Context $context): Check
    {
        return is_file($with['file']) ? Check::done('saved before') : Check::needed();
    }

    public function apply(array $with, Context $context): Outcome
    {
        $dir = dirname($with['file']);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
            throw new StepFailed("Cannot create $dir", ErrorClass::PERMISSION);
        }
        $old = umask(0077);
        $ok = @file_put_contents($with['file'], $with['content']);
        umask($old);
        if ($ok === false) {
            throw new StepFailed('Cannot write ' . $with['file'], ErrorClass::PERMISSION);
        }
        chmod($with['file'], 0600);
        return new Outcome('saved (0600)', null, ['file' => $with['file']]);
    }
}
