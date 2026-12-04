<?php

declare(strict_types=1);

namespace Exponential\Installer\Step\Action;

use Exponential\Installer\Step\Check;
use Exponential\Installer\Step\Context;
use Exponential\Installer\Step\Outcome;
use Exponential\Installer\Step\StepFailed;
use Exponential\Installer\Telemetry\ErrorClass;

/**
 * Serves the site: Exponential Velocity (`exp:velocity start`, engine qbix where the host supports it, else PHP's
 * own server through the same command). Done when the URL answers.
 */
final class ExponentialServe extends BaseAction
{
    public function name(): string
    {
        return 'exponential.serve';
    }

    public function schema(): array
    {
        return self::object([
            'path' => ['type' => 'string'],
            'url' => ['type' => 'string'],
            'engine' => ['enum' => ['auto', 'qbix', 'php', 'frankenphp', 'none']],
            'wait' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 300],
        ], ['path', 'url']);
    }

    public function describe(array $with): string
    {
        return 'serve the site at ' . $with['url'] . ' (' . ($with['engine'] ?? 'auto') . ')';
    }

    public static function engine(array $with, \Exponential\Installer\Host\Facts $facts, string $path): string
    {
        $engine = $with['engine'] ?? 'auto';
        if ($engine !== 'auto') {
            return $engine;
        }
        $hasVelocity = is_dir("$path/vendor/se7enxweb/exponential-velocity") || is_file("$path/bin/php/velocity.php");
        return $hasVelocity && $facts->get('velocity_supported') && $facts->hasExtension('sockets') ? 'qbix' : 'php';
    }

    private function answers(Context $context, string $url): bool
    {
        try {
            $r = $context->http->request('GET', $url, null, [], ['follow' => false]);
            return $r['status'] > 0 && $r['status'] < 500;
        } catch (\Throwable) {
            return false;
        }
    }

    public function check(array $with, Context $context): Check
    {
        if (($with['engine'] ?? 'auto') === 'none') {
            return Check::done('serving left to the web server');
        }
        return $this->answers($context, rtrim($with['url'], '/') . '/') ? Check::done($with['url'] . ' answers') : Check::needed();
    }

    public function apply(array $with, Context $context): Outcome
    {
        $path = rtrim($with['path'], '/');
        $engine = self::engine($with, $context->facts, $path);
        $args = ['exp:velocity', 'start', '--engine=' . $engine];
        if ($context->facts->get('root')) {
            $args[] = '--allow-root-user';
        }
        $result = $context->runner->run([$context->php(), self::console($path), ...$args], $path, [], fn (string $l) => $context->line($l), 120);
        $context->journal->log('exec.done', ['argv' => $args, 'exit' => $result->exit, 'tail' => $result->tail(4)]);
        $deadline = microtime(true) + (int) ($with['wait'] ?? 30);
        while (microtime(true) < $deadline) {
            if ($this->answers($context, rtrim($with['url'], '/') . '/')) {
                return new Outcome("serving with $engine", ['path' => $path, 'engine' => $engine], ['engine' => $engine]);
            }
            usleep(250000);
        }
        throw new StepFailed("The site does not answer at {$with['url']} after start ($engine): " . $result->tail(4), ErrorClass::SERVE);
    }

    public function undo(array $undo, Context $context): void
    {
        $context->runner->run([$context->php(), self::console($undo['path']), 'exp:velocity', 'stop', '--engine=' . $undo['engine']], $undo['path'], [], null, 60);
    }
}
