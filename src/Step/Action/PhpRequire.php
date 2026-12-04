<?php

declare(strict_types=1);

namespace Exponential\Installer\Step\Action;

use Exponential\Installer\Step\Check;
use Exponential\Installer\Step\Context;
use Exponential\Installer\Step\Outcome;
use Exponential\Installer\Step\StepFailed;
use Exponential\Installer\Telemetry\ErrorClass;

/** Checks the PHP that will run Exponential: version and extensions. It installs nothing (pkg.ensure does). */
final class PhpRequire extends BaseAction
{
    public function name(): string
    {
        return 'php.require';
    }

    public function schema(): array
    {
        return self::object(['version' => ['type' => 'string'], 'extensions' => ['type' => 'array', 'items' => ['type' => 'string']], 'any_of' => ['type' => 'array', 'items' => ['type' => 'array']]]);
    }

    public function describe(array $with): string
    {
        return 'PHP ' . ($with['version'] ?? '8.1') . '+ with ' . implode(', ', $with['extensions'] ?? []);
    }

    /** @return list<string> */
    public static function missing(array $with, \Exponential\Installer\Host\Facts $facts): array
    {
        $missing = [];
        foreach ($with['extensions'] ?? [] as $ext) {
            if (!$facts->hasExtension($ext)) {
                $missing[] = $ext;
            }
        }
        foreach ($with['any_of'] ?? [] as $group) {
            $has = false;
            foreach ($group as $ext) {
                $has = $has || $facts->hasExtension($ext);
            }
            if (!$has) {
                $missing[] = implode('|', $group);
            }
        }
        return $missing;
    }

    public function check(array $with, Context $context): Check
    {
        $v = $with['version'] ?? '8.1';
        if (!$context->facts->phpAtLeast($v)) {
            return Check::needed("PHP {$context->facts->get('php_version')} is older than $v");
        }
        $missing = self::missing($with, $context->facts);
        return $missing === [] ? Check::done('PHP ' . $context->facts->get('php_version') . ' has everything') : Check::needed('missing: ' . implode(', ', $missing));
    }

    public function apply(array $with, Context $context): Outcome
    {
        $v = $with['version'] ?? '8.1';
        if (!$context->facts->phpAtLeast($v)) {
            throw new StepFailed("PHP $v or later is needed, this is " . $context->facts->get('php_version'), ErrorClass::PHP_VERSION, 'Run installer.sh again with EXP_INSTALL_PHP=static to use the static PHP build.');
        }
        $missing = self::missing($with, $context->facts);
        throw new StepFailed('PHP extensions missing: ' . implode(', ', $missing), ErrorClass::PHP_EXTENSION, PkgEnsure::hintFor($context->facts, $missing));
    }
}
