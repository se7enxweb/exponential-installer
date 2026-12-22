<?php

declare(strict_types=1);

namespace Exponential\Installer\Console\Command;

use Exponential\Installer\Console\BaseCommand;
use Exponential\Installer\Run\InstallProcesses;
use Exponential\Installer\Run\Journal;
use Exponential\Installer\Run\Report;
use Exponential\Installer\Run\Uninstaller;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * exp-install uninstall (installer.sh --uninstall): removes exactly what the installer added, from the install's
 * journals, in reverse order; what still runs inside the folder (a background job the install started) is stopped
 * before it goes. --dry-run shows the full plan; --keep-data keeps var/storage and a database dump as an
 * archive; --keep-db keeps the database; --yes skips the confirmation. A final report says what was removed and kept.
 */
final class UninstallCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this->setName('uninstall')
            ->setDescription('Remove exactly what the installer added to an install (services, units, cron, database, folder), in reverse order')
            ->addOption('path', null, InputOption::VALUE_REQUIRED, 'The install folder', null)
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show the full plan, change nothing')
            ->addOption('keep-data', null, InputOption::VALUE_NONE, 'Keep var/storage and a database dump as an archive next to the folder')
            ->addOption('keep-db', null, InputOption::VALUE_NONE, 'Keep the database the installer created')
            ->addOption('keep-launcher', null, InputOption::VALUE_NONE, 'installer.sh --uninstall only: keep exp-install itself (~/.exp-install, its cache)');
        $this->commonOptions();
    }

    protected function execute(InputInterface $in, OutputInterface $out): int
    {
        $path = ServiceCommand::installPath($in->getOption('path'));
        $report = Report::load($path);
        if ($report === null) {
            $out->writeln("<error>No installer report in $path/" . Report::DIR . ': only an install made by exp-install can be uninstalled by it. Use --path=<install folder>.</error>');
            return self::USAGE;
        }
        $events = Uninstaller::events($path, Journal::stateDir() . '/runs');
        // what runs inside the folder now (a background job the install started), named in the plan
        $real = realpath($path) ?: $path;
        $running = array_map([InstallProcesses::class, 'describe'], (new InstallProcesses($this->kernel->runner))->find($real));
        $items = Uninstaller::plan($path, $report->data, $events, ['keep_data' => (bool) $in->getOption('keep-data'), 'keep_db' => (bool) $in->getOption('keep-db'), 'processes' => [$real => $running]]);
        $json = (bool) $in->getOption('json');
        if (!$json) {
            $out->writeln('Uninstall plan for ' . (realpath($path) ?: $path) . ' (only what the installer created):');
            foreach ($items as $n => $item) {
                $out->writeln(sprintf('  %2d. %s', $n + 1, $item['what']));
                if ($item['native'] !== '') {
                    $out->writeln('      $ ' . $item['native']);
                }
            }
        }
        if ($in->getOption('dry-run')) {
            return $json ? $this->json($out, 'uninstall', true, self::PASS, ['path' => $path, 'dry_run' => true, 'plan' => $items]) : self::PASS;
        }
        if (!$in->getOption('yes') && !$json) {
            $ui = $this->ui($in, $out);
            if (!$ui->interactive() || !$ui->confirm('Remove these ' . count($items) . ' things?', false)) {
                $ui->finish();
                $out->writeln('Nothing removed. (--yes answers yes; --dry-run only shows the plan)');
                return self::REFUSED;
            }
            $ui->finish();
        }
        $un = new Uninstaller($this->kernel->runner);
        $done = [];
        $kept = [];
        $failed = 0;
        foreach ($items as $item) {
            if (!$json) {
                $out->writeln('<comment>' . $item['what'] . '</comment>' . ($item['native'] !== '' ? "\n  \$ " . $item['native'] : ''));
            }
            $why = $un->apply($item, $json ? null : fn (string $l) => $out->writeln('  ' . $l));
            if ($why === '') {
                $done[] = $item['what'];
            } else {
                $kept[] = $item['what'] . ' (' . $why . ')';
                $failed++;
                if (!$json) {
                    $out->writeln("  <error>$why</error>");
                }
                // --keep-data promised a copy: without it nothing more is removed (only the services were stopped)
                if ($item['kind'] === 'archive') {
                    $kept[] = 'everything else: the data could not be kept, so nothing was removed';
                    break;
                }
            }
        }
        if ($in->getOption('keep-db')) {
            $kept[] = 'the database (--keep-db)';
        }
        foreach ($items as $item) {
            if ($item['kind'] === 'archive' && is_file((string) $item['data']['archive'])) {
                $kept[] = 'your data in ' . $item['data']['archive'];
            }
        }
        $ok = $failed === 0;
        if ($json) {
            return $this->json($out, 'uninstall', $ok, $ok ? self::PASS : self::FAIL, ['path' => $path, 'removed' => $done, 'kept' => $kept]);
        }
        $out->writeln('');
        $out->writeln($ok ? 'PASS' : 'FAIL');
        $out->writeln('Removed:');
        foreach ($done as $d) {
            $out->writeln("  - $d");
        }
        if ($kept !== []) {
            $out->writeln('Kept:');
            foreach ($kept as $k) {
                $out->writeln("  - $k");
            }
        }
        return $ok ? self::PASS : self::FAIL;
    }
}
