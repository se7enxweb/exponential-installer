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
     * The command line that runs Composer: a PHP file (phar or script) through the chosen PHP, anything else
     * (a distribution's shell wrapper) directly; the manifest's composer.phar when none is installed.
     *
     * @return list<string>
     */
    protected function composerCommand(Context $context): array
    {
        $found = (string) $context->facts->get('composer');
        if ($found !== '') {
            $head = (string) @file_get_contents($found, false, null, 0, 64);
            $isPhp = str_starts_with($head, '<?php') || (bool) preg_match('/^#!.*\bphp\b/', $head) || str_ends_with($found, '.phar');
            return $isPhp ? [$context->php(), $found] : [$found];
        }
        $artifact = $context->vars['manifest']['artifacts']['composer'] ?? null;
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

    protected static function console(string $path): string
    {
        return is_file($path . '/bin/php/console') ? $path . '/bin/php/console' : $path . '/console';
    }
}
