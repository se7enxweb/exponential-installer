<?php

declare(strict_types=1);

namespace Exponential\Installer\Step;

/** What apply() did. $exports become variables of later steps (e.g. the site URL); $secrets are never logged. */
final class Outcome
{
    /**
     * @param array<string,mixed>|null $undo
     * @param array<string,mixed> $exports
     * @param array<string,string> $secrets
     */
    public function __construct(
        public readonly string $detail = '',
        public readonly ?array $undo = null,
        public readonly array $exports = [],
        public readonly array $secrets = [],
    ) {
    }
}
