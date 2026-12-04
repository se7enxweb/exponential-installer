<?php

declare(strict_types=1);

namespace Exponential\Installer\Ui;

use Symfony\Component\Console\Output\OutputInterface;

/** --json: progress as plain lines on stderr; the command prints the one JSON envelope on stdout. */
final class JsonUi extends PlainUi
{
    public function __construct(OutputInterface $stderr)
    {
        parent::__construct($stderr, true, false, false);
    }

    public function summary(bool $ok, array $summary): void
    {
    }
}
