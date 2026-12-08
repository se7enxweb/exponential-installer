<?php

declare(strict_types=1);

namespace Exponential\Installer\Console\Command;

use Exponential\Installer\Console\BaseCommand;
use Exponential\Installer\Run\Summary;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** The records of past runs (the plain-text summary each run printed at its end): a list, or one of them again. */
final class HistoryCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this->setName('history')
            ->setDescription('List past installs and runs, or print one record again (--last, or its number or run id)')
            ->addArgument('which', InputArgument::OPTIONAL, 'The number from the list or a run id')
            ->addOption('last', null, InputOption::VALUE_NONE, 'Print the newest record');
        $this->commonOptions();
    }

    protected function execute(InputInterface $in, OutputInterface $out): int
    {
        $files = Summary::history();
        $which = (string) ($in->getArgument('which') ?? '');
        if ($in->getOption('last')) {
            $which = (string) count($files);
        }
        if ($which !== '') {
            $file = ctype_digit($which) ? ($files[(int) $which - 1] ?? null) : (array_values(array_filter($files, fn ($f) => str_contains(basename($f), $which)))[0] ?? null);
            if ($file === null) {
                $out->writeln("No record $which (exp-install history lists them).");
                return self::FAIL;
            }
            $text = (string) file_get_contents($file);
            if ($in->getOption('json')) {
                return $this->json($out, 'history', true, self::PASS, ['file' => $file, 'text' => $text]);
            }
            $out->write($text, false, OutputInterface::OUTPUT_RAW);
            $out->writeln("Record: $file");
            return self::PASS;
        }
        $rows = [];
        foreach ($files as $i => $f) {
            $first = strtok((string) @file_get_contents($f, false, null, 0, 300), "\n") ?: basename($f);
            $rows[] = ['n' => $i + 1, 'file' => $f, 'title' => trim($first, '= ')];
        }
        if ($in->getOption('json')) {
            return $this->json($out, 'history', true, self::PASS, ['records' => $rows]);
        }
        if ($rows === []) {
            $out->writeln('No runs recorded yet (' . Summary::historyDir() . ').');
            return self::PASS;
        }
        foreach ($rows as $r) {
            $out->writeln(sprintf('%3d  %s  %s', $r['n'], substr(basename($r['file']), 12, 15), $r['title']));
        }
        $out->writeln('Print one: exp-install history <number> (or --last). Folder: ' . Summary::historyDir());
        return self::PASS;
    }
}
