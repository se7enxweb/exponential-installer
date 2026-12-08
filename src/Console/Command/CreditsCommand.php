<?php

declare(strict_types=1);

namespace Exponential\Installer\Console\Command;

use Exponential\Installer\Console\BaseCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** The Credits page: a pager in the full screen, plain text with --plain or without a terminal, data with --json. */
final class CreditsCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this->setName('credits')->setDescription('Credits: the people, companies and free software behind Exponential and this installer');
        $this->commonOptions();
    }

    protected function execute(InputInterface $in, OutputInterface $out): int
    {
        [$title, $sections] = $this->infoPage('credits', $this->kernel->channel($in->getOption('channel')));
        if ($in->getOption('json')) {
            return $this->json($out, 'credits', true, self::PASS, ['title' => $title, 'sections' => $sections]);
        }
        $ui = $this->ui($in, $out);
        $ui->page($title, $sections);
        $ui->finish();
        return self::PASS;
    }
}
