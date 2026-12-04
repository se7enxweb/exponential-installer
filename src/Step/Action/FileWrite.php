<?php

declare(strict_types=1);

namespace Exponential\Installer\Step\Action;

use Exponential\Installer\Step\Check;
use Exponential\Installer\Step\Context;
use Exponential\Installer\Step\Outcome;
use Exponential\Installer\Step\StepFailed;
use Exponential\Installer\Telemetry\ErrorClass;

/** Writes a file with the given content and mode; the old file is kept for undo. Done when the content is equal. */
final class FileWrite extends BaseAction
{
    public function name(): string
    {
        return 'file.write';
    }

    public function schema(): array
    {
        return self::object(['path' => ['type' => 'string', 'minLength' => 1], 'content' => ['type' => 'string'], 'mode' => ['type' => 'string', 'pattern' => '^0[0-7]{3}$']], ['path', 'content']);
    }

    public function describe(array $with): string
    {
        return "write {$with['path']}";
    }

    public function check(array $with, Context $context): Check
    {
        return is_file($with['path']) && file_get_contents($with['path']) === $with['content'] ? Check::done('unchanged') : Check::needed();
    }

    public function apply(array $with, Context $context): Outcome
    {
        $old = is_file($with['path']) ? (string) file_get_contents($with['path']) : null;
        if (!is_dir(dirname($with['path'])) && !@mkdir(dirname($with['path']), 0755, true)) {
            throw new StepFailed('Cannot create ' . dirname($with['path']), ErrorClass::PERMISSION);
        }
        if (@file_put_contents($with['path'], $with['content']) === false) {
            throw new StepFailed('Cannot write ' . $with['path'], ErrorClass::PERMISSION);
        }
        if (isset($with['mode'])) {
            chmod($with['path'], octdec($with['mode']));
        }
        return new Outcome('written', ['path' => $with['path'], 'old' => $old]);
    }

    public function undo(array $undo, Context $context): void
    {
        if ($undo['old'] === null) {
            @unlink($undo['path']);
        } else {
            file_put_contents($undo['path'], $undo['old']);
        }
    }
}
