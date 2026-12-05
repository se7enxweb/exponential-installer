<?php

declare(strict_types=1);

namespace Exponential\Installer\Console\Command;

use Exponential\Installer\Console\BaseCommand;
use Exponential\Installer\Run\Report;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** exp-install report: the results of the install again (what is where, access, services, logs, next steps). */
final class ReportCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this->setName('report')
            ->setDescription('Show the results of an install again: what is where, how to reach it, the native commands per service, logs, next steps')
            ->addOption('path', null, InputOption::VALUE_REQUIRED, 'The install folder', null);
        $this->commonOptions();
    }

    protected function execute(InputInterface $in, OutputInterface $out): int
    {
        $path = ServiceCommand::installPath($in->getOption('path'));
        $report = Report::load($path);
        if ($report === null) {
            $out->writeln("<error>No installer report in $path/" . Report::DIR . '. Use --path=<install folder>.</error>');
            return self::USAGE;
        }
        if ($in->getOption('json')) {
            return $this->json($out, 'report', true, self::PASS, $report->data);
        }
        foreach ($report->lines() as $line) {
            $out->writeln($line);
        }
        return self::PASS;
    }
}
