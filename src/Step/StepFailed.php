<?php

declare(strict_types=1);

namespace Exponential\Installer\Step;

use Exponential\Installer\Telemetry\ErrorClass;

/** A failed step: a message for the person, and an error class for reports (never paths or values). */
final class StepFailed extends \RuntimeException
{
    public function __construct(string $message, public readonly string $errorClass = ErrorClass::UNKNOWN, public readonly string $hint = '', ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
