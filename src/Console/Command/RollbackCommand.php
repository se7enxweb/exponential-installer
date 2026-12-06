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
 * Undoes a run, finished or not: the undo of each step that registered one (kept beside the journal), newest
 * first, then what the run created, as uninstall removes it (only that run's journal events). An upgrade's rollback is xne's:
 * exp-install rollback --xne <site folder> runs `xne rollback`.
 */
final class RollbackCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this->setName('rollback')->setDescription('Undo a run (by run id; shows what it would undo, --yes undoes it), or an upgrade through xne (rollback --xne <site folder>)')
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
        $undoFile = \Exponential\Installer\Run\Executor::undoFile($file);
        $undos = is_file($undoFile) ? (array) json_decode((string) file_get_contents($undoFile), true) : [];
        $run = \Exponential\Installer\Run\Uninstaller::runEvents($file);
        $path = $run['path'];
        $report = $path !== '' ? \Exponential\Installer\Run\Report::load($path) : null;
        $items = $run['events'] === [] ? [] : \Exponential\Installer\Run\Uninstaller::plan($path !== '' ? $path : '/nonexistent', $report !== null ? $report->data : [], $run['events'], ['keep_data' => false]);
        // what the run did not create is never touched: a folder that was there before is only released
        $items = array_values(array_filter($items, fn ($i) => $i['kind'] !== 'release'));
        $out->writeln("Rollback of run $id:");
        foreach (array_reverse($undos) as $u) {
            $out->writeln('  undo ' . ($u['step'] ?? '?') . ' (' . ($u['action'] ?? '?') . ')');
        }
        foreach ($items as $n => $item) {
            $out->writeln(sprintf('  %2d. %s', $n + 1, $item['what']) . ($item['native'] !== '' ? "\n      \$ " . $item['native'] : ''));
        }
        if ($undos === [] && $items === []) {
            $out->writeln('Nothing in this run to undo.');
            return self::PASS;
        }
        if (!$in->getOption('yes')) {
            $out->writeln('Nothing changed yet: exp-install rollback ' . $id . ' --yes undoes it.');
            return self::PASS;
        }
        $journal = new Journal((string) $id, $file);
        $journal->log('rollback.start', ['undos' => count($undos), 'items' => count($items)]);
        $context = new \Exponential\Installer\Step\Context($this->kernel->facts(), $this->kernel->runner, $this->kernel->http('stable'), $journal);
        $actions = \Exponential\Installer\Step\ActionRegistry::builtin();
        $failed = 0;
        $un = new \Exponential\Installer\Run\Uninstaller($this->kernel->runner);
        $apply = function (array $item) use ($un, $out, &$failed): void {
            $why = $un->apply($item, fn (string $l) => $out->writeln('  ' . $l));
            $out->writeln(($why === '' ? 'removed: ' : '<error>kept: ') . $item['what'] . ($why === '' ? '' : " ($why)</error>"));
            $failed += $why === '' ? 0 : 1;
        };
        // services stop first (they may hold files on a mount a step's undo takes away), then the steps' own undos,
        // then the files, packages and folders the run created
        $first = array_values(array_filter($items, fn ($i) => in_array($i['kind'], ['stop', 'systemd'], true)));
        $rest = array_values(array_filter($items, fn ($i) => !in_array($i['kind'], ['stop', 'systemd'], true)));
        array_map($apply, $first);
        foreach (array_reverse($undos) as $u) {
            try {
                $actions->get((string) $u['action'])->undo((array) $u['undo'], $context);
                $journal->log('step.undo', ['step' => $u['step']]);
                $out->writeln('undone: ' . $u['step']);
            } catch (\Throwable $e) {
                $failed++;
                $journal->log('step.undo-fail', ['step' => $u['step'], 'error' => $e->getMessage()]);
                $out->writeln('<error>undo of ' . $u['step'] . ' failed: ' . $e->getMessage() . '</error>');
            }
        }
        @unlink($undoFile);
        array_map($apply, $rest);
        $journal->log($failed === 0 ? 'rollback.done' : 'rollback.partial', ['failed' => $failed]);
        $out->writeln($failed === 0 ? "PASS: run $id rolled back" : "FAIL: run $id rolled back in part ($failed left)");
        return $failed === 0 ? self::PASS : self::FAIL;
    }
}
