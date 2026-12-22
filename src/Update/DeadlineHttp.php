<?php

declare(strict_types=1);

namespace Exponential\Installer\Update;

use Exponential\Installer\Support\Http;

/**
 * HTTP for the update check: every request (the manifest and its signature) shares one budget of a few seconds,
 * connect included, so a slow or silent server never holds a run up for longer than that.
 */
final class DeadlineHttp extends Http
{
    private float $deadline;

    /** @param array<string,string> $headers sent with every request */
    public function __construct(private string $agent, float $budget = UpdateCheck::TIMEOUT, private array $always = [])
    {
        parent::__construct($agent, $budget, $always);
        $this->deadline = microtime(true) + $budget;
    }

    public function request(string $method, string $url, ?string $body = null, array $headers = [], array $options = []): array
    {
        $left = $this->deadline - microtime(true);
        if ($left <= 0.05) {
            throw new \RuntimeException('update check: out of time');
        }
        $old = ini_get('default_socket_timeout');
        ini_set('default_socket_timeout', (string) max(1, (int) ceil($left)));
        try {
            return (new Http($this->agent, $left, $this->always))->request($method, $url, $body, $headers, $options + ['follow' => true]);
        } finally {
            ini_set('default_socket_timeout', (string) $old);
        }
    }

    public function download(string $url, string $target, string $sha256, ?\Closure $progress = null): void
    {
        throw new \LogicException('the update check downloads nothing');
    }
}
