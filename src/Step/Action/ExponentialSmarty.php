<?php

declare(strict_types=1);

namespace Exponential\Installer\Step\Action;

use Exponential\Installer\Step\Check;
use Exponential\Installer\Step\Context;
use Exponential\Installer\Step\Outcome;
use Exponential\Installer\Telemetry\ErrorClass;

/**
 * Smarty templates on by default. Exponential 6.0.15 and later carry the engine in the kernel (lib/smarty), so
 * there is nothing to do; an older kernel gets the sevenx_smarty extension through Composer.
 */
final class ExponentialSmarty extends BaseAction
{
    public function name(): string
    {
        return 'exponential.smarty';
    }

    public function schema(): array
    {
        return self::object(['path' => ['type' => 'string']], ['path']);
    }

    public function describe(array $with): string
    {
        return 'Smarty templates (sevenx_smarty) on';
    }

    public function check(array $with, Context $context): Check
    {
        $path = rtrim($with['path'], '/');
        if (is_dir("$path/kernel") && !is_file("$path/bin/php/install.php")) {
            return Check::done('skipped: Smarty templates come with Exponential 6.0.15 and later');
        }
        if (is_dir("$path/lib/smarty")) {
            return Check::done('Smarty is built into this kernel');
        }
        if (is_dir("$path/extension/sevenx_smarty")) {
            return Check::done('sevenx_smarty is installed');
        }
        return Check::needed();
    }

    public function apply(array $with, Context $context): Outcome
    {
        $path = rtrim($with['path'], '/');
        $argv = $this->composerCommand($context);
        $this->exec($context, [...$argv, 'require', '--no-interaction', 'se7enxweb/sevenx_smarty:~1.0'], ErrorClass::COMPOSER, $path, ['COMPOSER_ALLOW_SUPERUSER' => '1']);
        return new Outcome('sevenx_smarty installed');
    }
}
