<?php

declare(strict_types=1);

namespace Exponential\Installer\Step\Action;

use Exponential\Installer\Step\Check;
use Exponential\Installer\Step\Context;
use Exponential\Installer\Step\Outcome;
use Exponential\Installer\Step\StepFailed;
use Exponential\Installer\Telemetry\ErrorClass;

/** A URL answers with the expected status (and holds a text). Always re-checked: check() never says done. */
final class HttpCheck extends BaseAction
{
    public function name(): string
    {
        return 'http.check';
    }

    public function schema(): array
    {
        return self::object(['url' => ['type' => 'string'], 'expect' => ['type' => 'integer'], 'contains' => ['type' => 'string'], 'retries' => ['type' => 'integer']], ['url']);
    }

    public function describe(array $with): string
    {
        return "GET {$with['url']} -> " . ($with['expect'] ?? 200);
    }

    public function check(array $with, Context $context): Check
    {
        return Check::needed('GET ' . $with['url']);
    }

    public function apply(array $with, Context $context): Outcome
    {
        $expect = $with['expect'] ?? 200;
        $last = '';
        for ($i = 0; $i <= ($with['retries'] ?? 5); $i++) {
            try {
                $r = $context->http->get($with['url']);
                if ($r['status'] === $expect && (empty($with['contains']) || str_contains($r['body'], $with['contains']))) {
                    return new Outcome("{$r['status']} in {$r['ms']} ms", null, ['status' => $r['status'], 'ms' => $r['ms']]);
                }
                $last = "answered {$r['status']}";
            } catch (\Throwable $e) {
                $last = $e->getMessage();
            }
            \Exponential\Installer\Support\Heartbeat::sleep(0.5);
        }
        throw new StepFailed("{$with['url']}: $last (expected $expect)", ErrorClass::HTTP_CHECK);
    }
}
