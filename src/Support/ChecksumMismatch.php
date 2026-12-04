<?php

declare(strict_types=1);

namespace Exponential\Installer\Support;

final class ChecksumMismatch extends \RuntimeException
{
    public function __construct(public readonly string $url, public readonly string $expected, public readonly string $actual)
    {
        parent::__construct("Checksum mismatch for $url: expected $expected, got $actual");
    }
}
