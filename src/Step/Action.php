<?php

declare(strict_types=1);

namespace Exponential\Installer\Step;

/**
 * The plugin API of a step action. An action is stateless: check() tells whether the desired state already
 * exists (then apply() is skipped, which makes every recipe idempotent), apply() makes it so and may return undo
 * data, undo() reverts what apply() did. Names have a vendor prefix for plugins: "acme.mail-relay".
 */
interface Action
{
    public function name(): string;

    /** JSON Schema of the step's "with" mapping (validated before planning). */
    public function schema(): array;

    /** One line for plan output: what this step would do with these arguments. */
    public function describe(array $with): string;

    public function check(array $with, Context $context): Check;

    public function apply(array $with, Context $context): Outcome;

    public function undo(array $undo, Context $context): void;
}
