<?php

declare(strict_types=1);

namespace Exponential\Installer\Support;

/** The person pressed Ctrl-C (or the process got SIGTERM): the run stops at a clean point, the journal kept. */
final class Aborted extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Stopped by Ctrl-C');
    }
}
