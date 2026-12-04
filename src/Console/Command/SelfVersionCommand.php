<?php

declare(strict_types=1);

namespace Exponential\Installer\Console\Command;

use Exponential\Installer\Version;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** The installer's own version (also -V and --self-version). --version=<v> chooses the Exponential version. */
final class SelfVersionCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('self-version')->setDescription('Show the version of exp-install itself (also -V)');
    }

    protected function execute(InputInterface $in, OutputInterface $out): int
    {
        $out->writeln('exp-install ' . Version::VERSION);
        return self::SUCCESS;
    }
}
