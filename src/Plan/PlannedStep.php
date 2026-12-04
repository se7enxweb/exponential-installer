<?php

declare(strict_types=1);

namespace Exponential\Installer\Plan;

final class PlannedStep
{
    /** @param array<string,mixed> $with */
    public function __construct(
        public readonly string $id,
        public readonly string $action,
        public readonly string $title,
        public readonly array $with,
        public readonly string $recipe,
        public readonly bool $continueOnError = false,
        /** @var list<string> ids this step runs after */
        public readonly array $after = [],
    ) {
    }
}
