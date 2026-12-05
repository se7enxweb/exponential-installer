<?php

declare(strict_types=1);

namespace Exponential\Installer\Step\Action;

use Exponential\Installer\Step\Action;
use Exponential\Installer\Step\Context;
use Exponential\Installer\Telemetry\ErrorClass;
use Exponential\Installer\Step\StepFailed;
use Exponential\Installer\Support\ProcessResult;

abstract class BaseAction implements Action
{
    public function undo(array $undo, Context $context): void
    {
    }

    /** @param array<string,mixed> $properties */
    protected static function object(array $properties, array $required = []): array
    {
        return ['type' => 'object', 'properties' => $properties, 'required' => $required, 'additionalProperties' => false];
    }

    /** Runs a command and throws StepFailed with the error class when it fails. */
    protected function exec(Context $context, array $argv, string $errorClass, ?string $cwd = null, array $env = [], ?float $timeout = 1800.0): ProcessResult
    {
        $context->journal->log('exec', ['argv' => $argv, 'cwd' => $cwd]);
        $result = $context->runner->run($argv, $cwd, $env, fn (string $l) => $context->line($l), $timeout);
        $context->journal->log('exec.done', ['exit' => $result->exit, 'seconds' => round($result->seconds, 3), 'tail' => $result->tail(4)]);
        if (!$result->ok()) {
            throw new StepFailed(basename($argv[0]) . ' ended with exit ' . $result->exit . ":\n" . $result->tail(), $errorClass);
        }
        return $result;
    }

    /**
     * The command line that runs Composer, always under the site's PHP, because Composer resolves the dependencies
     * for the PHP it runs on: an installed PHP file (phar or script) through the chosen PHP; a distribution's shell
     * wrapper (which brings its own PHP, such as Plesk's) only when the manifest names no composer.phar.
     *
     * @return list<string>
     */
    protected function composerCommand(Context $context): array
    {
        $found = (string) $context->facts->get('composer');
        $artifact = $context->vars['manifest']['artifacts']['composer'] ?? null;
        if ($found !== '') {
            $head = (string) @file_get_contents($found, false, null, 0, 64);
            $isPhp = str_starts_with($head, '<?php') || (bool) preg_match('/^#!.*\bphp\b/', $head) || str_ends_with($found, '.phar');
            if ($isPhp) {
                return [$context->php(), $found];
            }
            if (!is_array($artifact)) {
                return [$found];
            }
        }
        if (!is_array($artifact)) {
            throw new StepFailed('Composer is not installed and the manifest names no composer.phar', ErrorClass::COMPOSER, 'Install Composer (https://getcomposer.org) or run through installer.sh, which brings it.');
        }
        $cache = ($context->vars['cache_dir'] ?? sys_get_temp_dir()) . '/composer-' . substr($artifact['sha256'], 0, 12) . '.phar';
        if (!is_file($cache) || hash_file('sha256', $cache) !== $artifact['sha256']) {
            @mkdir(dirname($cache), 0700, true);
            try {
                $context->http->download($artifact['url'], $cache, $artifact['sha256'], $context->progress('Composer'));
            } catch (\Exponential\Installer\Support\ChecksumMismatch $e) {
                throw new StepFailed($e->getMessage(), ErrorClass::CHECKSUM);
            }
        }
        return [$context->php(), $cache];
    }

    /**
     * The environment of every Composer run. When the person has no Composer home yet (~/.composer, ~/.config/composer
     * or COMPOSER_HOME), the installer's run gets one of its own under the installer's state folder, so a run leaves
     * no Composer folder in the home directory; an existing home (with its auth.json) is used as it is.
     *
     * @param array<string,string> $env
     * @return array<string,string>
     */
    protected static function composerEnv(Context $context, array $env = []): array
    {
        $home = (string) getenv('HOME');
        if (getenv('COMPOSER_HOME') === false && $home !== '' && !is_dir("$home/.composer") && !is_dir("$home/.config/composer")) {
            $env['COMPOSER_HOME'] = ($context->vars['cache_dir'] ?? sys_get_temp_dir()) . '/composer-home';
        }
        return $env + ['COMPOSER_ALLOW_SUPERUSER' => '1'];
    }

    /**
     * As root, the kernel's console sleeps [eZScriptSettings] RootDelay seconds (default 10) before every command.
     * For the installer's own run that is pure waiting: an override with RootDelay=0 is written when the site has
     * none, and removed again when the run ends, so the site keeps the kernel's safety delay for people.
     */
    protected function rootQuiet(string $path, Context $context): void
    {
        $file = rtrim($path, '/') . '/settings/override/ezscript.ini.append.php';
        if (!$context->facts->get('root') || isset($context->cleanups[$file]) || is_file($file) || !is_dir(rtrim($path, '/') . '/settings')) {
            return;
        }
        @mkdir(dirname($file), 0775, true);
        if (@file_put_contents($file, "<?php /* #?ini charset=\"utf-8\"?\n# exp-install: no root delay during the install run; removed when the run ends\n\n[eZScriptSettings]\nRootDelay=0\n*/ ?>\n") === false) {
            return;
        }
        $context->journal->log('file', ['path' => $file, 'why' => 'RootDelay=0 for the run']);
        $context->cleanups[$file] = static function () use ($file): void {
            if (is_file($file) && str_contains((string) file_get_contents($file), 'exp-install: no root delay')) {
                unlink($file);
            }
        };
    }

    protected static function console(string $path): string
    {
        return is_file($path . '/bin/php/console') ? $path . '/bin/php/console' : $path . '/console';
    }
}
