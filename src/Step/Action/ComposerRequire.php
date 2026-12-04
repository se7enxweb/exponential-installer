<?php

declare(strict_types=1);

namespace Exponential\Installer\Step\Action;

use Exponential\Installer\Step\Check;
use Exponential\Installer\Step\Context;
use Exponential\Installer\Step\Outcome;
use Exponential\Installer\Telemetry\ErrorClass;

/** composer require of packages into an installation; done when every package is in vendor/composer/installed.json. */
final class ComposerRequire extends BaseAction
{
    public function name(): string
    {
        return 'composer.require';
    }

    public function schema(): array
    {
        return self::object(['path' => ['type' => 'string'], 'packages' => ['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'string', 'pattern' => '^[a-z0-9_.-]+/[a-z0-9_.-]+(:[^\s]+)?$']]], ['path', 'packages']);
    }

    public function describe(array $with): string
    {
        return 'composer require ' . implode(' ', $with['packages']);
    }

    /** @return list<string> */
    private function missing(array $with): array
    {
        $file = rtrim($with['path'], '/') . '/vendor/composer/installed.json';
        $installed = [];
        if (is_file($file)) {
            $data = json_decode((string) file_get_contents($file), true);
            foreach (($data['packages'] ?? $data ?? []) as $p) {
                if (isset($p['name'])) {
                    $installed[$p['name']] = true;
                }
            }
        }
        return array_values(array_filter($with['packages'], fn ($p) => !isset($installed[explode(':', $p)[0]])));
    }

    public function check(array $with, Context $context): Check
    {
        $missing = $this->missing($with);
        return $missing === [] ? Check::done('installed') : Check::needed('composer require ' . implode(' ', $missing));
    }

    public function apply(array $with, Context $context): Outcome
    {
        $argv = $this->composerCommand($context);
        $missing = $this->missing($with);
        $this->exec($context, [...$argv, 'require', '--no-interaction', '--no-progress', ...$missing], ErrorClass::COMPOSER, rtrim($with['path'], '/'), ['COMPOSER_ALLOW_SUPERUSER' => '1']);
        return new Outcome('required ' . implode(' ', $missing));
    }
}
