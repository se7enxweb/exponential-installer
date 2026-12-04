<?php

declare(strict_types=1);

namespace Exponential\Installer\Step\Action;

use Exponential\Installer\Host\Facts;
use Exponential\Installer\Step\Check;
use Exponential\Installer\Step\Context;
use Exponential\Installer\Step\Outcome;
use Exponential\Installer\Step\StepFailed;
use Exponential\Installer\Telemetry\ErrorClass;

/**
 * System packages through the host's package manager. The plan shows the exact command; apply runs it only as
 * root (or through sudo when "sudo: true"), non-interactively.
 */
final class PkgEnsure extends BaseAction
{
    public function name(): string
    {
        return 'pkg.ensure';
    }

    public function schema(): array
    {
        $list = ['type' => 'array', 'items' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9.+_:@\/-]+$']];
        return self::object(['apt' => $list, 'dnf' => $list, 'yum' => $list, 'apk' => $list, 'brew' => $list, 'pkg' => $list, 'sudo' => ['type' => 'boolean']]);
    }

    public function describe(array $with): string
    {
        $all = [];
        foreach (['apt', 'dnf', 'apk', 'brew'] as $pm) {
            if (!empty($with[$pm])) {
                $all[] = "$pm: " . implode(' ', $with[$pm]);
            }
        }
        return 'system packages (' . implode('; ', $all) . ')';
    }

    /** @return list<string> */
    public static function command(string $pm, array $packages): array
    {
        return match ($pm) {
            'apt' => ['apt-get', 'install', '-y', '--no-install-recommends', ...$packages],
            'dnf' => ['dnf', 'install', '-y', ...$packages],
            'yum' => ['yum', 'install', '-y', ...$packages],
            'apk' => ['apk', 'add', '--no-cache', ...$packages],
            'brew' => ['brew', 'install', ...$packages],
            'pkg' => ['pkg', 'install', '-y', ...$packages],
            default => throw new StepFailed("No supported package manager found", ErrorClass::PACKAGE_MANAGER),
        };
    }

    /** @return list<string> */
    private static function query(string $pm, string $package): array
    {
        return match ($pm) {
            'apt' => ['dpkg-query', '-W', '-f=${Status}', $package],
            'dnf', 'yum' => ['rpm', '-q', '--whatprovides', $package],
            'apk' => ['apk', 'info', '-e', $package],
            'brew' => ['brew', 'list', '--versions', $package],
            'pkg' => ['pkg', 'info', '-e', $package],
            default => ['false'],
        };
    }

    /** @return list<string> */
    private function missing(array $with, Context $context): array
    {
        $pm = (string) $context->facts->get('package_manager');
        $missing = [];
        foreach ($with[$pm] ?? [] as $p) {
            $r = $context->runner->run(self::query($pm, $p), null, [], null, 60);
            if (!$r->ok() || ($pm === 'apt' && !str_contains($r->out, 'install ok installed'))) {
                $missing[] = $p;
            }
        }
        return $missing;
    }

    public function check(array $with, Context $context): Check
    {
        $pm = (string) $context->facts->get('package_manager');
        if (empty($with[$pm])) {
            return Check::done("nothing to install with $pm");
        }
        $missing = $this->missing($with, $context);
        return $missing === [] ? Check::done('installed') : Check::needed(implode(' ', self::command($pm, $missing)));
    }

    public function apply(array $with, Context $context): Outcome
    {
        $pm = (string) $context->facts->get('package_manager');
        $missing = $this->missing($with, $context);
        $cmd = self::command($pm, $missing);
        if (!$context->facts->get('root') && $pm !== 'brew') {
            if (empty($with['sudo'])) {
                throw new StepFailed('Installing system packages needs root: ' . implode(' ', $cmd), ErrorClass::PERMISSION, 'Run it as root, or run: sudo ' . implode(' ', $cmd));
            }
            array_unshift($cmd, 'sudo', '-n');
        }
        if ($pm === 'apt') {
            $this->exec($context, array_merge(array_slice($cmd, 0, $cmd[0] === 'sudo' ? 2 : 0), ['apt-get', 'update', '-q']), ErrorClass::PACKAGE_MANAGER, null, ['DEBIAN_FRONTEND' => 'noninteractive']);
        }
        $this->exec($context, $cmd, ErrorClass::PACKAGE_MANAGER, null, ['DEBIAN_FRONTEND' => 'noninteractive']);
        return new Outcome('installed ' . implode(' ', $missing));
    }

    /** The package names of PHP extensions per package manager, for hints. */
    public static function hintFor(Facts $facts, array $extensions): string
    {
        $pm = (string) $facts->get('package_manager');
        $names = array_map(fn ($e) => match ($pm) {
            'apt' => 'php-' . $e,
            'dnf', 'yum' => 'php-' . $e,
            'apk' => 'php83-' . $e,
            default => $e,
        }, array_map(fn ($e) => explode('|', $e)[0], $extensions));
        return $pm !== '' ? 'Install them: ' . implode(' ', self::command($pm, $names)) . ' (or use the static PHP: EXP_INSTALL_PHP=static)' : 'Install the PHP extensions, or use the static PHP: EXP_INSTALL_PHP=static';
    }
}
