<?php

declare(strict_types=1);

namespace Exponential\Installer\Telemetry;

use Exponential\Installer\Support\Http;

/** Sends a report to /api/v1/telemetry: at most one try, a short timeout, never blocks or fails the install. */
final class Reporter
{
    public function __construct(private Http $http, private string $url)
    {
    }

    public function send(array $payload): bool
    {
        if (Payload::validate($payload) !== []) {
            return false;
        }
        try {
            $r = $this->http->request('POST', $this->url, json_encode($payload, JSON_UNESCAPED_SLASHES) ?: '{}', ['Content-Type' => 'application/json']);
            return $r['status'] >= 200 && $r['status'] < 300;
        } catch (\Throwable) {
            return false;
        }
    }

    /** Verification failures are always reported: they may mean an attack on the download path. */
    public function verifyFailure(string $check, string $object, string $mirror, string $expected, string $received): void
    {
        $this->send(Payload::verifyFailure($check, $object, $mirror, $expected, $received));
    }
}
