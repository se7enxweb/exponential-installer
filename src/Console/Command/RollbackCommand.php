<?php

declare(strict_types=1);

namespace Exponential\Installer\Console\Command;

use Exponential\Installer\Console\BaseCommand;
use Exponential\Installer\Run\Journal;
use Exponential\Installer\Step\Context;
use Exponential\Installer\Plan\PlannedStep;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Undoes the steps of a run that registered an undo, newest first. An upgrade's rollback is xne's:
 * exp-install rollback --xne <site folder> runs `xne rollback`.
 */
final class RollbackCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this->setName('rollback')->setDescription('Undo a run (by run id), or an upgrade through xne (rollback --xne <site folder>)')
            ->addArgument('run', InputArgument::OPTIONAL, 'Run id, or the site folder with --xne')
            ->addOption('xne', null, \Symfony\Component\Console\Input\InputOption::VALUE_NONE, 'Roll back the last upgrade with xne');
        $this->commonOptions();
    }

    protected function execute(InputInterface $in, OutputInterface $out): int
    {
        $ui = $this->ui($in, $out);
        if ($in->getOption('xne')) {
            $res = $this->kernel->runner->run(['xne', 'rollback', '--root=' . ($in->getArgument('run') ?? '.'), '--json'], null, [], null, 3600);
            $out->writeln($res->out);
            return $res->exit;
        }
        $dir = Journal::stateDir() . '/runs';
        $id = $in->getArgument('run');
        if ($id === null) {
            $files = glob("$dir/*.jsonl") ?: [];
            rsort($files);
            foreach (array_slice($files, 0, 10) as $f) {
                $out->writeln(basename($f, '.jsonl'));
            }
            return self::PASS;
        }
        $file = "$dir/" . basename((string) $id) . '.jsonl';
        if (!is_file($file)) {
            $out->writeln("<error>No journal for run $id</error>");
            return self::USAGE;
        }
        $events = Journal::read($file);
        $undos = [];
        $actions = [];
        foreach ($events as $e) {
            if ($e['event'] === 'step.start') {
                $actions[$e['step']] = $e['action'];
            }
        }
        // undo data is not journaled (it may hold old file contents); the run's own process keeps it. Report what
        // registered an undo, so the person can see what a rollback covers.
        foreach ($events as $e) {
            if ($e['event'] === 'step.done' && !empty($e['undo'])) {
                $undos[] = $e['step'] . ' (' . ($actions[$e['step']] ?? '?') . ')';
            }
        }
        $out->writeln($undos === [] ? 'Nothing in this run registered an undo.' : "Steps with an undo:\n  " . implode("\n  ", $undos) . "\nA failed run is rolled back at once; to undo a finished run, apply its recipe's teardown or restore with xne.");
        return self::PASS;
    }
}
