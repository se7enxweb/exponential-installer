<?php

declare(strict_types=1);

namespace Exponential\Installer\Plan;

final class Plan
{
    /**
     * @param list<PlannedStep> $steps
     * @param array<string,mixed> $parameters resolved parameter values (secrets masked by the caller)
     * @param list<string> $skipped ids left out by their "when"
     * @param list<string> $secretNames parameter names of type secret
     */
    public function __construct(
        public readonly string $recipe,
        public readonly array $steps,
        public readonly array $parameters,
        public readonly array $skipped = [],
        public readonly array $secretNames = [],
    ) {
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        $params = $this->parameters;
        foreach ($this->secretNames as $n) {
            if (isset($params[$n]) && $params[$n] !== '') {
                $params[$n] = '***';
            }
        }
        return [
            'recipe' => $this->recipe,
            'parameters' => $params,
            'steps' => array_map(fn (PlannedStep $s) => ['id' => $s->id, 'action' => $s->action, 'title' => $s->title, 'recipe' => $s->recipe], $this->steps),
            'skipped' => $this->skipped,
        ];
    }
}
