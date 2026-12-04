<?php

declare(strict_types=1);

namespace Exponential\Installer\Step;

final class Check
{
    private function __construct(public readonly bool $done, public readonly string $detail)
    {
    }

    public static function done(string $detail = 'already in place'): self
    {
        return new self(true, $detail);
    }

    public static function needed(string $detail = ''): self
    {
        return new self(false, $detail);
    }
}
