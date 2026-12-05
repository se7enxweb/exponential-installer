<?php

declare(strict_types=1);

namespace Exponential\Installer\Console\Command;

use Exponential\Installer\Console\BaseCommand;
use Exponential\Installer\Console\RecipeRunner;
use Exponential\Installer\Run\Journal;
use Exponential\Installer\Ui\PlainUi;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The default command: quickstart unless the person chooses otherwise. On a TTY a 5-second countdown offers the
 * menu Quickstart / Custom install / Pick a recipe / Plan only. Without a TTY and without flags, quickstart runs.
 */
final class InstallCommand extends BaseCommand
{
    public const MODES = ['quickstart', 'custom', 'recipe', 'plan'];

    protected function configure(): void
    {
        $this->setName('install')
            ->setDescription('Install Exponential (quickstart by default)')
            ->setHelp(<<<'HELP'
Quickstart is the default: SQLite (or a local MySQL/PostgreSQL if one is found and you agree), the 7x demo site,
Smarty templates on, served by Exponential Velocity (else PHP's server), cronjobs, and a strong admin password shown
once. On a terminal you get 5 seconds to choose Custom install, a recipe or Plan only instead.

  exp-install                         quickstart (countdown on a terminal)
  exp-install --quickstart            quickstart, no menu
  exp-install --custom                answer the questions
  exp-install --recipe=multisite      run one recipe
  exp-install --plan                  show the steps, change nothing
  exp-install --domain=example.com    quickstart with a vhost and Let's Encrypt
  exp-install --version=6.0.14       this Exponential version: 6.0.0 ... 6.0.14 or dev-main (exp-install versions
                                      lists them; default: the newest stable tag with exp:install, else dev-main)
  EXP_INSTALL_MODE=quickstart|custom|recipe:<name>|plan sets the same. -V: exp-install's own version.

Afterwards (the install's folder with --path, or run inside it):
  exp-install report                  the results again: what is where, access, native commands, logs, next steps
  exp-install status|start|stop|restart|reload [web|cron|all]   each prints the native command it runs
  exp-install uninstall [--dry-run] [--keep-data] [--keep-db]   removes exactly what the installer added

Nothing waits silently: a heartbeat every 5 s in plain output, EXP_INSTALL_STEP_TIMEOUT (default 1800 s) per step,
Ctrl-C stops at the next clean point (run again to continue).

Privacy: the server counts downloads without storing IPs (a daily-salted hash, deleted after 30 days). Install
results are sent only if you say yes (asked once; off in --yes and CI unless EXP_INSTALL_TELEMETRY=1). A failed
signature or checksum check is always reported (version, mirror, hashes). Details: exp-install telemetry show,
https://install.exponential.earth/privacy
HELP)
            ->addOption('quickstart', null, InputOption::VALUE_NONE, 'Quickstart, no menu (the default)')
            ->addOption('custom', null, InputOption::VALUE_NONE, 'Custom install: answer the questions')
            ->addOption('recipe', null, InputOption::VALUE_REQUIRED, 'Run this recipe')
            ->addOption('plan', null, InputOption::VALUE_NONE, 'Plan only: show the steps, change nothing')
            ->addOption('path', null, InputOption::VALUE_REQUIRED, 'Install into this folder (quickstart: ./exponential)')
            ->addOption('db', null, InputOption::VALUE_REQUIRED, 'sqlite, mysql or pgsql')
            ->addOption('domain', null, InputOption::VALUE_REQUIRED, 'Public domain: vhost and Let\'s Encrypt where possible')
            ->addOption('port', null, InputOption::VALUE_REQUIRED, 'Port of the site (quickstart: 8087)')
            ->addOption('title', null, InputOption::VALUE_REQUIRED, 'Site title');
        $this->commonOptions();
    }

    /** @return array{0:string,1:?string} mode and recipe, from flags, then EXP_INSTALL_MODE */
    public static function modeFrom(InputInterface $in, array $env): array
    {
        if ($in->getOption('recipe')) {
            return ['recipe', (string) $in->getOption('recipe')];
        }
        foreach (['plan', 'custom', 'quickstart'] as $m) {
            if ($in->getOption($m)) {
                return [$m, null];
            }
        }
        $envMode = $env['EXP_INSTALL_MODE'] ?? '';
        if (str_starts_with($envMode, 'recipe:')) {
            return ['recipe', substr($envMode, 7)];
        }
        if (in_array($envMode, self::MODES, true)) {
            return [$envMode, null];
        }
        return ['', null];
    }

    protected function execute(InputInterface $in, OutputInterface $out): int
    {
        $channel = $this->kernel->channel($in->getOption('channel'));
        [$mode, $recipe] = self::modeFrom($in, $this->kernel->env);
        $ui = $this->ui($in, $out);
        $given = $this->given($in);
        foreach (['path' => 'path', 'db' => 'database', 'domain' => 'domain', 'port' => 'port', 'title' => 'title'] as $opt => $param) {
            if ($in->getOption($opt) !== null) {
                $given[$param] = (string) $in->getOption($opt);
            }
        }

        $ui->start('Exponential Installer');
        $ui->facts($this->kernel->facts());
        if ($mode === '') {
            // a TTY without flags gets the countdown menu; everything else is quickstart
            $mode = $ui->interactive() && !$this->unattended($in) ? $ui->chooseMode(5) : 'quickstart';
        }
        $runner = new RecipeRunner($this->kernel, $ui);
        try {
            if ($mode === 'recipe' && $recipe === null) {
                $recipe = $ui->chooseRecipe($this->kernel->recipes()->all(), 'single');
            }
            $recipe ??= $mode === 'custom' ? 'single' : 'quickstart';
            $given = $this->withVersion($in, $recipe, $given);
            if ($mode === 'custom' && !isset($given['version'])) {
                $versions = $this->kernel->exponentialVersions($channel);
                $given['version'] = (string) $ui->ask('version', ['type' => 'choice', 'choices' => array_column($versions['versions'], 'version'), 'prompt' => 'Exponential version'], $versions['default']);
            }
            $plan = $runner->plan($recipe, $given, $channel);
            if ($mode === 'custom') {
                foreach ($this->kernel->recipes()->get($recipe)->parameters() as $name => $def) {
                    if (!array_key_exists($name, $given) && isset($def['prompt'])) {
                        $given[$name] = (string) $ui->ask($name, $def, $plan->parameters[$name] ?? '');
                    }
                }
                $plan = $runner->plan($recipe, $given, $channel);
            }
        } catch (\Throwable $e) {
            $ui->finish();
            if ($in->getOption('json')) {
                return $this->json($out, 'install', false, self::USAGE, ['error' => $e->getMessage()]);
            }
            $out->writeln('<error>' . $e->getMessage() . '</error>');
            return self::USAGE;
        }
        // every answer is checked before the first change, whichever way it came (quickstart, questions, --set)
        if (array_key_exists('path', $plan->parameters) && ($this->kernel->env['EXP_INSTALL_SKIP_VALIDATION'] ?? '') !== '1') {
            $offered = null;
            if (isset($given['version'])) {
                $offered = array_column($this->kernel->exponentialVersions($channel)['versions'], 'version');
                $offered = array_values(array_filter($offered, fn ($v) => !str_starts_with($v, 'dev-')));
                $offered = $offered === [] ? null : $offered;
            }
            $check = (new \Exponential\Installer\Plan\InputValidator())->validate($plan->parameters, $this->kernel->facts(), $offered);
            foreach ($check['notes'] as $note) {
                $ui->notice('note', $note);
            }
            if ($check['problems'] !== [] && $mode !== 'plan') {
                $ui->finish();
                if ($in->getOption('json')) {
                    return $this->json($out, 'install', false, self::REFUSED, ['problems' => $check['problems'], 'notes' => $check['notes']]);
                }
                $out->writeln('<error>Nothing was changed. Please fix first:</error>');
                foreach ($check['problems'] as $n => $problem) {
                    $out->writeln(sprintf('  %d. %s', $n + 1, $problem));
                }
                return self::REFUSED;
            }
            foreach ($check['problems'] as $problem) {
                $ui->notice('warn', $problem);
            }
        }
        $ui->showPlan($plan);
        $dry = $mode === 'plan';
        if (!$dry && $mode !== 'quickstart' && !$this->unattended($in) && !$ui->confirm('Run these ' . count($plan->steps) . ' steps?', true)) {
            $ui->finish();
            return self::REFUSED;
        }
        $journal = $dry || ($this->kernel->env['EXP_INSTALL_NO_JOURNAL'] ?? '') === '1' ? Journal::memory() : Journal::open();
        $result = $runner->run($plan, $channel, $dry, $journal);
        $summary = RecipeRunner::summary($result, $journal->file);
        $report = $dry ? null : \Exponential\Installer\Run\Report::build($result, $plan, $this->kernel->facts(), $journal->file);
        $reportFile = $report?->save();
        if ($reportFile !== null) {
            $summary['Report'] = $reportFile . ' (exp-install report)';
        }
        $ui->summary($result->ok, $summary);
        if (!$dry) {
            $engine = null;
            foreach ($result->exports as $e) {
                $engine = $e['engine'] ?? $engine;
            }
            $runner->telemetry($result, $recipe, $mode, $this->unattended($in), array_filter(['db' => $plan->parameters['database'] ?? null, 'engine' => $engine]));
        }
        $ui->finish();
        if ($in->getOption('json')) {
            $res = $result->toArray() + ['mode' => $mode, 'recipe' => $recipe, 'summary' => $summary, 'report' => $report?->data];
            return $this->json($out, 'install', $result->ok, self::exitOf($result), $res);
        }
        if (!$ui instanceof PlainUi) {
            // the full screen is gone: keep the essentials in the scrollback
            (new PlainUi($out, true, (int) $this->kernel->facts()->get('colors') > 0))->summary($result->ok, $summary);
        }
        if ($report !== null) {
            // the full results: what is where, how to reach it, the native commands per service, logs, next steps
            $out->writeln('');
            foreach ($report->lines() as $line) {
                $out->writeln($line);
            }
        }
        return self::exitOf($result);
    }
}
