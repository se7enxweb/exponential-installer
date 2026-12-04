<?php

declare(strict_types=1);

namespace Exponential\Installer\Support;

final class ProcessResult
{
    public function __construct(public readonly int $exit, public readonly string $out, public readonly string $err, public readonly float $seconds = 0.0)
    {
    }

    public function ok(): bool
    {
        return $this->exit === 0;
    }

    /** The last lines of stderr (or stdout), for messages; never the whole output. */
    public function tail(int $lines = 8): string
    {
        $text = trim($this->err !== '' ? $this->err : $this->out);
        $all = preg_split('/\R/', $text) ?: [];
        return implode("\n", array_slice($all, -$lines));
    }
}
