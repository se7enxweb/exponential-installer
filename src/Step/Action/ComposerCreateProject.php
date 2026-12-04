<?php

declare(strict_types=1);

namespace Exponential\Installer\Step\Action;

use Exponential\Installer\Step\Check;
use Exponential\Installer\Step\Context;
use Exponential\Installer\Step\Outcome;
use Exponential\Installer\Step\StepFailed;
use Exponential\Installer\Support\ChecksumMismatch;
use Exponential\Installer\Telemetry\ErrorClass;

/**
 * composer create-project of the Exponential kernel (or any package). Composer comes from PATH, or as
 * composer.phar from the signed manifest (its sha256 checked before it runs).
 */
final class ComposerCreateProject extends BaseAction
{
    public function name(): string
    {
        return 'composer.create-project';
    }

    public function schema(): array
    {
        return self::object([
            'package' => ['type' => 'string', 'pattern' => '^[a-z0-9_.-]+/[a-z0-9_.-]+$'],
            'version' => ['type' => 'string'],
            'path' => ['type' => 'string', 'minLength' => 1],
            'prefer' => ['enum' => ['dist', 'source']],
            'no_dev' => ['type' => 'boolean'],
        ], ['package', 'path']);
    }

    public function describe(array $with): string
    {
        return "composer create-project {$with['package']}" . (!empty($with['version']) ? ':' . $with['version'] : '') . " into {$with['path']}";
    }

    public function check(array $with, Context $context): Check
    {
        $file = rtrim($with['path'], '/') . '/composer.json';
        if (!is_file($file)) {
            if (is_dir($with['path']) && (new \FilesystemIterator($with['path']))->valid()) {
                return Check::needed("{$with['path']} exists and is not empty");
            }
            return Check::needed();
        }
        $json = json_decode((string) file_get_contents($file), true);
        $name = is_array($json) ? ($json['name'] ?? '') : '';
        if (in_array($name, [$with['package'], 'se7enxweb/ezpublish', 'se7enxweb/exponential'], true) && is_file(rtrim($with['path'], '/') . '/vendor/autoload.php')) {
            return Check::done("{$with['path']} holds $name");
        }
        return Check::needed();
    }

    public function apply(array $with, Context $context): Outcome
    {
        $path = rtrim($with['path'], '/');
        if (is_dir($path) && (new \FilesystemIterator($path))->valid() && !is_file("$path/composer.json")) {
            throw new StepFailed("$path exists and is not empty; choose another --path", ErrorClass::PERMISSION);
        }
        // the fast path: a prebuilt bundle of the same create-project (vendor included) from the signed manifest
        $artifacts = $context->vars['manifest']['artifacts'] ?? [];
        $bundle = $artifacts['exponential-' . (string) ($with['version'] ?? '')] ?? $artifacts['exponential-' . ($context->vars['channel'] ?? 'stable')] ?? null;
        if (is_array($bundle) && ($with['bundle'] ?? true) && $with['package'] === 'se7enxweb/exponential' && !is_file("$path/composer.json")
            && ($bundle['version'] ?? '') === (string) ($with['version'] ?? '')) {
            return $this->fromBundle($bundle, $path, $context);
        }
        $composer = $this->composerCommand($context);
        $argv = [...$composer, 'create-project', '--no-interaction', '--no-progress', '--prefer-' . ($with['prefer'] ?? 'dist')];
        if (!empty($with['no_dev'])) {
            $argv[] = '--no-dev';
        }
        $argv[] = $with['package'];
        $argv[] = $path;
        if (!empty($with['version'])) {
            $argv[] = $with['version'];
        }
        $env = ['COMPOSER_ALLOW_SUPERUSER' => '1', 'COMPOSER_NO_INTERACTION' => '1', 'COMPOSER_MEMORY_LIMIT' => '-1'];
        if (is_dir("$path") && is_file("$path/composer.json")) {
            $this->exec($context, [...$composer, 'install', '--no-interaction', '--no-progress'], ErrorClass::COMPOSER, $path, $env, 1800);
        } else {
            $this->exec($context, $argv, ErrorClass::COMPOSER, null, $env, 1800);
        }
        if (!is_file("$path/composer.json") || !is_file("$path/vendor/autoload.php")) {
            throw new StepFailed("Composer ended without an installation in $path", ErrorClass::COMPOSER);
        }
        return new Outcome("{$with['package']} in $path", null, ['path' => realpath($path) ?: $path]);
    }

    /** @param array{url:string,sha256:string} $bundle */
    private function fromBundle(array $bundle, string $path, Context $context): Outcome
    {
        $file = ($context->vars['cache_dir'] ?? sys_get_temp_dir()) . '/exponential-' . substr($bundle['sha256'], 0, 12) . '.tar.gz';
        @mkdir(dirname($file), 0700, true);
        if (!is_file($file) || hash_file('sha256', $file) !== $bundle['sha256']) {
            $context->line('downloading the Exponential bundle');
            try {
                $context->http->download($bundle['url'], $file, $bundle['sha256'], $context->progress('Exponential ' . ($bundle['version'] ?? '')));
            } catch (\Exponential\Installer\Support\ChecksumMismatch $e) {
                throw new StepFailed($e->getMessage(), ErrorClass::CHECKSUM);
            } catch (\RuntimeException $e) {
                throw new StepFailed($e->getMessage(), ErrorClass::NETWORK);
            }
        }
        @mkdir($path, 0755, true);
        $r = $context->runner->run(['tar', '-xzf', $file, '-C', $path, '--strip-components=1'], null, [], null, 600);
        if (!$r->ok()) {
            throw new StepFailed('Cannot unpack the bundle: ' . $r->tail(3), ErrorClass::PERMISSION);
        }
        if (!is_file("$path/composer.json") || !is_file("$path/vendor/autoload.php")) {
            throw new StepFailed("The bundle holds no installation", ErrorClass::CHECKSUM);
        }
        return new Outcome('Exponential bundle in ' . $path . ' (sha256 checked)', null, ['path' => realpath($path) ?: $path]);
    }
}
