<?php

declare(strict_types=1);

namespace Exponential\Installer\Step;

final class Check
{
    /**
     * @param array<string,mixed> $exports what a step that is already done still tells later steps (e.g. URLs)
     * @param array<string,string> $secrets the same for secrets (never logged)
     */
    private function __construct(public readonly bool $done, public readonly string $detail, public readonly array $exports = [], public readonly array $secrets = [])
    {
    }

    public static function done(string $detail = 'already in place', array $exports = [], array $secrets = []): self
    {
        return new self(true, $detail, $exports, $secrets);
    }

    public static function needed(string $detail = ''): self
    {
        return new self(false, $detail);
    }
}
