<?php

declare(strict_types=1);

namespace Exponential\Installer\Manifest;

final class ManifestError extends \RuntimeException
{
    public function __construct(string $message, public readonly string $check = 'signature')
    {
        parent::__construct($message);
    }
}
