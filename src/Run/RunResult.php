<?php

declare(strict_types=1);

namespace Exponential\Installer\Run;

final class RunResult
{
    /**
     * @param array<string,array{state:string,seconds:float,detail:string}> $steps
     * @param array<string,array<string,mixed>> $exports by step id
     */
    public function __construct(
        public readonly string $runId,
        public readonly bool $ok,
        public readonly array $steps,
        public readonly array $exports,
        public readonly ?string $failedStep = null,
        public readonly ?string $errorClass = null,
        public readonly ?string $error = null,
        public readonly bool $rolledBack = false,
        public readonly float $seconds = 0.0,
    ) {
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'run' => $this->runId,
            'ok' => $this->ok,
            'seconds' => round($this->seconds, 2),
            'failed_step' => $this->failedStep,
            'error_class' => $this->errorClass,
            'error' => $this->error,
            'rolled_back' => $this->rolledBack,
            'steps' => $this->steps,
        ];
    }
}
