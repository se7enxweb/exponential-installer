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
        // one bundle per PHP band (manifest "bundles"): the one whose range holds the PHP that runs the site
        [$bundle, $why] = self::chooseBundle($context->vars['manifest'] ?? [], (string) ($with['version'] ?? ''), (string) ($context->vars['channel'] ?? 'stable'), (string) $context->facts->get('php_version'));
        if ($bundle === null && $why !== '' && ($with['bundle'] ?? true) && $with['package'] === 'se7enxweb/exponential' && !is_file("$path/composer.json")) {
            $context->line("$why; getting Exponential with Composer instead");
            $context->journal->log('bundle.no-band', ['php' => (string) $context->facts->get('php_version'), 'reason' => $why]);
        }
        if (is_array($bundle) && ($with['bundle'] ?? true) && $with['package'] === 'se7enxweb/exponential' && !is_file("$path/composer.json")
            && ($bundle['version'] ?? '') === (string) ($with['version'] ?? '')) {
            try {
                return $this->fromBundle($bundle, $path, $context);
            } catch (BundleUnavailable $e) {
                // the bundle is only the fast path: when it cannot be fetched (a 404, a broken connection), Composer
                // builds the same installation. A checksum mismatch is never retried this way: it stays a failure.
                $context->line('the Exponential bundle is not available (' . $e->getMessage() . '); getting Exponential with Composer instead');
                $context->journal->log('bundle.fallback', ['url' => $bundle['url'] ?? '', 'reason' => $e->getMessage()]);
            }
        }
        $composer = $this->composerCommand($context);
        $prefer = '--prefer-' . ($with['prefer'] ?? 'dist');
        $noDev = !empty($with['no_dev']);
        $env = self::composerEnv($context, ['COMPOSER_NO_INTERACTION' => '1', 'COMPOSER_MEMORY_LIMIT' => '-1']);
        if (!is_dir($path)) {
            // the folder is the installer's: uninstall may remove it (it never removes a folder that was there before)
            $context->journal->log('created', ['kind' => 'dir', 'path' => $path]);
        }
        if (!is_file("$path/composer.json")) {
            // in stages, so an older version's composer.json can be brought up to date before anything resolves:
            // the code without dependencies first, then the fix-ups, then the resolution for the site's own PHP
            $argv = [...$composer, 'create-project', '--no-interaction', '--no-progress', $prefer, '--no-install', '--no-scripts', $with['package'], $path];
            if (!empty($with['version'])) {
                $argv[] = $with['version'];
            }
            $this->exec($context, $argv, ErrorClass::COMPOSER, null, $env, 1800);
            foreach (self::fixComposerJson("$path/composer.json", $noDev) as $change) {
                $context->line("composer.json: $change");
                $context->journal->log('file', ['path' => "$path/composer.json", 'change' => $change]);
            }
        }
        // without VCS data the root package has no version ("1.0.0+no-version-set"), and packages that require the
        // kernel itself (se7enxweb/exponential ^6.0.14) cannot resolve: give it the version that was asked for
        $root = self::rootVersion((string) @file_get_contents("$path/composer.json"), (string) ($with['version'] ?? ''));
        if ($root !== '') {
            $env['COMPOSER_ROOT_VERSION'] = $root;
        }
        $verb = is_file("$path/composer.lock") ? 'install' : 'update';
        $this->exec($context, [...$composer, $verb, '--no-interaction', '--no-progress', $prefer, ...($noDev ? ['--no-dev'] : [])], ErrorClass::COMPOSER, $path, $env, 1800);
        $json = json_decode((string) @file_get_contents("$path/composer.json"), true);
        if (is_array($json) && !empty($json['scripts']['post-create-project-cmd'])) {
            $this->exec($context, [...$composer, 'run-script', 'post-create-project-cmd', '--no-interaction', ...($noDev ? ['--no-dev'] : [])], ErrorClass::COMPOSER, $path, $env, 600);
        }
        if (!is_file("$path/composer.json") || !is_file("$path/vendor/autoload.php")) {
            throw new StepFailed("Composer ended without an installation in $path", ErrorClass::COMPOSER);
        }
        return new Outcome("{$with['package']} in $path", null, ['path' => realpath($path) ?: $path]);
    }

    /**
     * The root package's version for Composer: a tag as it is (v6.0.13 -> 6.0.13), a branch through its branch alias
     * (dev-main -> 6.0.x-dev), else the branch name; '' when nothing was asked for.
     */
    public static function rootVersion(string $composerJson, string $asked): string
    {
        $asked = trim($asked);
        if ($asked === '') {
            return '';
        }
        if (preg_match('/^v?(\d+\.\d+\.\d+(\.\d+)?)$/', $asked, $m)) {
            return $m[1];
        }
        $json = json_decode($composerJson, true);
        $alias = is_array($json) ? ($json['extra']['branch-alias'][$asked] ?? null) : null;
        return is_string($alias) && $alias !== '' ? $alias : $asked;
    }

    /** Packages that older Exponential versions require under names Packagist no longer has: old => new. */
    public const RENAMED = [
        'se7enxweb/ezgmaplocation-ls-extension' => 'se7enxweb/ezgmaplocation',
        'se7enxweb/ezmultiupload-ls' => 'se7enxweb/ezmultiupload',
        'se7enxweb/ezprestapiprovider-ls' => 'se7enxweb/ezprestapiprovider',
    ];

    /** Composer plugins of the Exponential kernel that must be allowed to run (the legacy extension installers). */
    public const ALLOWED_PLUGINS = ['se7enxweb/ezpublish-legacy-installer', 'se7enxweb/exponential-legacy-installer', 'ezsystems/ezpublish-legacy-installer', 'composer/installers'];

    /**
     * Brings an older version's composer.json up to date before it resolves: retired package names to their current
     * names (same constraint), and, for an install without development tools, no require-dev (its exact test-tool
     * pins, such as phpunit 10.0.0, are blocked by Composer's security advisories even under --no-dev).
     *
     * @return list<string> what was changed
     */
    public static function fixComposerJson(string $file, bool $noDev): array
    {
        $json = json_decode((string) @file_get_contents($file), true);
        if (!is_array($json)) {
            return [];
        }
        $changes = [];
        foreach (self::RENAMED as $old => $new) {
            if (isset($json['require'][$old])) {
                $json['require'][$new] ??= $json['require'][$old];
                unset($json['require'][$old]);
                $changes[] = "$old is now $new";
            }
        }
        // Composer 2.2+ runs no plugin that config.allow-plugins does not list; versions before 6.0.14 list none, and
        // their legacy installer plugin is what puts the kernel's extensions in place
        foreach (self::ALLOWED_PLUGINS as $plugin) {
            if (!isset($json['config']['allow-plugins'][$plugin]) && ($json['config']['allow-plugins'] ?? null) !== true) {
                $json['config']['allow-plugins'][$plugin] = true;
                $changes[] = "allow the plugin $plugin";
            }
        }
        if ($noDev && !empty($json['require-dev'])) {
            $changes[] = 'no development requirements (' . implode(', ', array_keys($json['require-dev'])) . ')';
            unset($json['require-dev']);
        }
        if ($changes !== []) {
            file_put_contents($file, json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        }
        return $changes;
    }

    /**
     * The prebuilt bundle for this install: by the asked version's key (exponential-<version>), else the channel's
     * (exponential-<channel>); among its PHP bands the one that holds $php (BundleBands::select). Pure.
     *
     * @param array<string,mixed> $manifest the manifest's variables (artifacts, bundles)
     * @return array{0:?array<string,mixed>,1:string} [bundle or null, why none fits ('' when none was listed)]
     */
    public static function chooseBundle(array $manifest, string $version, string $channel, string $php): array
    {
        $key = 'exponential-' . $version;
        if ($version === '' || !(isset($manifest['bundles'][$key]) || isset($manifest['artifacts'][$key]))) {
            $key = 'exponential-' . $channel;
        }
        [$bundle, $why] = \Exponential\Installer\Manifest\BundleBands::select($manifest, $key, $php);
        if ($bundle === null && !in_array($version, array_map(static fn ($b): string => is_array($b) ? (string) ($b['version'] ?? '') : '', (array) ($manifest['bundles'][$key] ?? [])), true)) {
            $why = '';   // the bands are of another version: Composer was the way anyway, nothing to explain
        }
        return [$bundle, $why];
    }

    /** @param array{url:string,sha256:string,version?:string,php_min?:string,php_max?:string} $bundle */
    private function fromBundle(array $bundle, string $path, Context $context): Outcome
    {
        $file = ($context->vars['cache_dir'] ?? sys_get_temp_dir()) . '/exponential-' . substr($bundle['sha256'], 0, 12) . '.tar.gz';
        @mkdir(dirname($file), 0700, true);
        if (!is_file($file) || hash_file('sha256', $file) !== $bundle['sha256']) {
            $context->line('downloading the Exponential bundle' . (isset($bundle['php_min']) ? ' for ' . \Exponential\Installer\Manifest\BundleBands::label((string) $bundle['php_min'], (string) ($bundle['php_max'] ?? '')) : ''));
            try {
                $context->http->download($bundle['url'], $file, $bundle['sha256'], $context->progress('Exponential ' . ($bundle['version'] ?? '')));
            } catch (\Exponential\Installer\Support\ChecksumMismatch $e) {
                throw new StepFailed($e->getMessage(), ErrorClass::CHECKSUM);
            } catch (\RuntimeException $e) {
                @unlink($file . '.part');
                throw new BundleUnavailable($e->getMessage(), 0, $e);
            }
        }
        if (!is_dir($path)) {
            $context->journal->log('created', ['kind' => 'dir', 'path' => $path]);
        }
        @mkdir($path, 0755, true);
        $r = $context->runner->run(['tar', '-xzf', $file, '-C', $path, '--strip-components=1'], null, [], null, 600);
        if (!$r->ok()) {
            throw new StepFailed('Cannot unpack the bundle: ' . $r->tail(3), ErrorClass::PERMISSION);
        }
        if (!is_file("$path/composer.json") || !is_file("$path/vendor/autoload.php")) {
            throw new StepFailed("The bundle holds no installation", ErrorClass::CHECKSUM);
        }
        return new Outcome('Exponential bundle' . (isset($bundle['php_min']) ? ' for ' . \Exponential\Installer\Manifest\BundleBands::label((string) $bundle['php_min'], (string) ($bundle['php_max'] ?? '')) : '') . ' in ' . $path . ' (sha256 checked)', null, ['path' => realpath($path) ?: $path]);
    }
}
