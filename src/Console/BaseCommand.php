<?php

declare(strict_types=1);

namespace Exponential\Installer\Console;

use Exponential\Installer\Kernel;
use Exponential\Installer\Ui\Ui;
use Exponential\Installer\Ui\UiFactory;
use Exponential\Installer\Version;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

abstract class BaseCommand extends Command
{
    public const PASS = 0;
    public const FAIL = 1;
    public const USAGE = 2;
    public const REFUSED = 3;

    public function __construct(protected Kernel $kernel)
    {
        parent::__construct();
    }

    protected function commonOptions(): void
    {
        $this
            ->addOption('plain', null, InputOption::VALUE_NONE, 'One line per event, no colour or animation (CI, screen readers)')
            ->addOption('json', null, InputOption::VALUE_NONE, 'One JSON object on stdout, progress on stderr')
            ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Answer every question with its default')
            ->addOption('channel', null, InputOption::VALUE_REQUIRED, 'stable, beta or main')
            ->addOption('set', 's', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'A recipe parameter: name=value')
            ->addOption('exponential-version', null, InputOption::VALUE_REQUIRED, 'The Exponential version, written --version=<v>: dev-main, 6.0.14, 6.0.15 ... (exp-install versions lists them)')
            ->addOption('prompts', null, InputOption::VALUE_NONE, 'Linear questions instead of the full screen')
            ->addOption('ascii', null, InputOption::VALUE_NONE, 'ASCII borders and glyphs')
            ->addOption('theme', null, InputOption::VALUE_REQUIRED, 'dark or light')
            ->addOption('reduced-motion', null, InputOption::VALUE_NONE, 'No animation');
    }

    protected function ui(InputInterface $in, OutputInterface $out): Ui
    {
        $facts = $this->kernel->facts();
        self::signalStarted($this->kernel->env);
        $kind = UiFactory::choose($in, $out, $facts, $this->kernel->env);
        return UiFactory::make($kind, $in, $out, $this->kernel->facts(), $this->kernel->env);
    }

    /**
     * installer.sh covers the launcher's first seconds (loading, host detection) with a spinner and exports
     * EXP_INSTALL_STARTED_FILE. Creating that file tells it the interface takes over now; it prints its ok line and
     * answers with <file>.ack, which is awaited (at most a second) so no spinner frame lands on the interface.
     *
     * @param array<string,string> $env
     */
    public static function signalStarted(array $env, float $wait = 1.0): bool
    {
        static $done = false;
        $file = (string) ($env['EXP_INSTALL_STARTED_FILE'] ?? '');
        if ($done || $file === '' || !is_dir(dirname($file))) {
            return false;
        }
        $done = true;
        if (@file_put_contents($file, '') === false) {
            return false;
        }
        $until = microtime(true) + $wait;
        while (!is_file($file . '.ack') && microtime(true) < $until) {
            usleep(20000);
            clearstatcache(true, $file . '.ack');
        }
        return is_file($file . '.ack');
    }

    /**
     * The About or Credits page: [title, sections]. About lists the site packages of the default version's index.
     *
     * @return array{0:string,1:list<array{title:string,lines:list<string>}>}
     */
    protected function infoPage(string $which, string $channel): array
    {
        if ($which === 'credits') {
            return ['Credits', \Exponential\Installer\Ui\AboutPages::credits(\Exponential\Installer\Ui\AboutPages::creditsData())];
        }
        $version = (string) $this->kernel->exponentialVersions($channel)['default'];
        return ['About', \Exponential\Installer\Ui\AboutPages::about($this->kernel->sitePackages($version, $channel), $version)];
    }

    /** @return array<string,string> */
    protected function given(InputInterface $in): array
    {
        $given = [];
        foreach ((array) $in->getOption('set') as $pair) {
            if (!str_contains($pair, '=')) {
                throw new \InvalidArgumentException("--set wants name=value, not '$pair'");
            }
            [$k, $v] = explode('=', $pair, 2);
            $given[trim($k)] = $v;
        }
        return $given;
    }

    /**
     * --version=<v> as the recipe parameter "version", for recipes that have one.
     *
     * @param array<string,string> $given
     * @return array<string,string>
     */
    protected function withVersion(InputInterface $in, string $recipe, array $given): array
    {
        $v = $in->hasOption('exponential-version') ? (string) $in->getOption('exponential-version') : '';
        if ($in->hasOption('exponential-version') && $in->getOption('exponential-version') !== null && $v === '') {
            throw new \InvalidArgumentException('--version needs a value: dev-main, 6.0.14, 6.0.15 ... (the installer\'s own version: -V)');
        }
        if ($v !== '') {
            if (!preg_match('/^(dev-[A-Za-z0-9._\/-]+|v?\d+\.\d+\.\d+(\.\d+)?(-[A-Za-z0-9.]+)?)$/', $v)) {
                throw new \InvalidArgumentException("--version=$v is not a version (dev-main, 6.0.14, 6.0.15 ...)");
            }
            if (!isset($this->kernel->recipes()->get($recipe)->parameters()['version']) && !$this->recipeIncludesVersion($recipe)) {
                throw new \InvalidArgumentException("The recipe $recipe does not install Exponential, so --version does not apply");
            }
            $given['version'] = ltrim($v, 'v');
        }
        return $given;
    }

    private function recipeIncludesVersion(string $recipe): bool
    {
        foreach ($this->kernel->recipes()->get($recipe)->includes() as $inc) {
            if (isset($this->kernel->recipes()->get($inc)->parameters()['version']) || $this->recipeIncludesVersion($inc)) {
                return true;
            }
        }
        return false;
    }

    protected function json(OutputInterface $out, string $command, bool $ok, int $exit, array $result): int
    {
        $out->writeln(json_encode(['tool' => 'exp-install', 'version' => Version::VERSION, 'command' => $command, 'ok' => $ok, 'exit' => $exit, 'result' => $result], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?: '{}');
        return $exit;
    }

    protected function unattended(InputInterface $in): bool
    {
        return (bool) $in->getOption('yes') || (bool) $in->getOption('json') || (bool) $this->kernel->facts()->get('ci');
    }

    /** 0 PASS, 1 FAIL, 130 when the person stopped the run (Ctrl-C), as any program stopped by SIGINT. */
    protected static function exitOf(\Exponential\Installer\Run\RunResult $result): int
    {
        if ($result->ok) {
            return self::PASS;
        }
        return $result->errorClass === \Exponential\Installer\Telemetry\ErrorClass::USER_ABORT ? 130 : self::FAIL;
    }

    /**
     * The one run flow of every path (quickstart, custom, recipe, apply, plan): every answer validated before the first
     * change, the plan shown, a confirmation when asked for, the journaled run, the results report saved and shown,
     * telemetry (opt-in), and the same output in full screen, plain and JSON. Paths differ only in how they build the plan.
     *
     * @param array{command:string,recipe:string,mode:string,dry:bool,confirm:bool,version_given:bool} $o
     */
    protected function runPlan(InputInterface $in, OutputInterface $out, Ui $ui, \Exponential\Installer\Console\RecipeRunner $runner, \Exponential\Installer\Plan\Plan $plan, string $channel, array $o): int
    {
        // every answer is checked before the first change, whichever way it came (quickstart, questions, --set)
        if (array_key_exists('path', $plan->parameters) && ($this->kernel->env['EXP_INSTALL_SKIP_VALIDATION'] ?? '') !== '1') {
            $offered = null;
            if ($o['version_given']) {
                $offered = array_column($this->kernel->exponentialVersions($channel)['versions'], 'version');
                $offered = array_values(array_filter($offered, fn ($v) => !str_starts_with($v, 'dev-')));
                $offered = $offered === [] ? null : $offered;
            }
            $check = (new \Exponential\Installer\Plan\InputValidator())->validate($plan->parameters, $this->kernel->facts(), $offered);
            foreach ($check['notes'] as $note) {
                $ui->notice('note', $note);
            }
            if ($check['problems'] !== [] && !$o['dry']) {
                $ui->finish();
                if ($in->getOption('json')) {
                    return $this->json($out, $o['command'], false, self::REFUSED, ['problems' => $check['problems'], 'notes' => $check['notes']]);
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
        $dry = $o['dry'];
        if (!$dry && $o['confirm'] && !$this->unattended($in) && !$ui->confirm('Run these ' . count($plan->steps) . ' steps?', true)) {
            $ui->finish();
            return self::REFUSED;
        }
        $journal = $dry || ($this->kernel->env['EXP_INSTALL_NO_JOURNAL'] ?? '') === '1' ? \Exponential\Installer\Run\Journal::memory() : \Exponential\Installer\Run\Journal::open();
        if (!$dry) {
            $runner->telemetryStart($plan, $o['recipe'], $this->unattended($in));
        }
        $result = $runner->run($plan, $channel, $dry, $journal);
        $summary = \Exponential\Installer\Console\RecipeRunner::summary($result, $journal->file);
        $report = $dry ? null : \Exponential\Installer\Run\Report::build($result, $plan, $this->kernel->facts(), $journal->file);
        // a run on an existing install that is not an install (a server switch, a day-2 recipe) updates its report
        $previous = $dry || isset($result->exports['install']) ? null : \Exponential\Installer\Run\Report::load((string) ($plan->parameters['path'] ?? ''));
        if ($previous !== null) {
            $report = $previous->updatedBy($result, $plan->recipe);
        }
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
            $runner->telemetry($result, $o['recipe'], $o['mode'], $this->unattended($in), array_filter(['db' => $plan->parameters['database'] ?? null, 'engine' => $engine]), $plan->parameters);
        }
        $ui->finish();
        if ($in->getOption('json')) {
            $res = $result->toArray() + ['mode' => $o['mode'], 'recipe' => $o['recipe'], 'summary' => $summary, 'report' => $report?->data, 'plan' => $plan->toArray()];
            return $this->json($out, $o['command'], $result->ok, self::exitOf($result), $res);
        }
        if (!$ui instanceof \Exponential\Installer\Ui\PlainUi) {
            // the full screen is gone: keep the essentials in the scrollback
            (new \Exponential\Installer\Ui\PlainUi($out, true, (int) $this->kernel->facts()->get('colors') > 0))->summary($result->ok, $summary);
        }
        if ($report !== null) {
            // the full results: what is where, how to reach it, the native commands per service, logs, next steps
            $out->writeln('');
            foreach ($report->lines() as $line) {
                $out->writeln($line);
            }
        }
        if (!$dry) {
            // the record of the run, in the shell's scrollback and in files (never a password): copy it from here
            $text = \Exponential\Installer\Run\Summary::text($result, $plan, $this->kernel->facts(), $summary, $journal->file);
            $files = \Exponential\Installer\Run\Summary::save($text, $result, is_string($plan->parameters['path'] ?? null) ? $plan->parameters['path'] : null);
            $out->writeln('');
            $out->write($text, false, OutputInterface::OUTPUT_RAW);
            $out->writeln($files !== [] ? 'Summary saved: ' . implode(' and ', $files) : 'Summary not saved (no writable folder).');
        }
        return self::exitOf($result);
        }
}
