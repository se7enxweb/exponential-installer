<?php

declare(strict_types=1);

namespace Exponential\Installer\Console\Command;

use Exponential\Installer\Console\BaseCommand;
use Exponential\Installer\Console\RecipeRunner;
use Exponential\Installer\Plan\PlannedStep;
use Exponential\Installer\Support\Heartbeat;
use Exponential\Installer\Ui\GoBack;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The default command: quickstart unless the person chooses otherwise. On a TTY a 5-second countdown offers the
 * menu Quickstart / Custom install / Pick a recipe / Plan only. Without a TTY and without flags, quickstart runs.
 */
final class InstallCommand extends BaseCommand
{
    public const MODES = ['quickstart', 'package', 'custom', 'recipe', 'plan'];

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
            ->addOption('title', null, InputOption::VALUE_REQUIRED, 'Site title')
            ->addOption('package', null, InputOption::VALUE_REQUIRED, 'Site package of the setup wizard (exp-install packages lists them)');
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

    /**
     * The package question of a custom install: a choice among the site packages of the version's index, each with its
     * summary (and its thumbnail's address in the help); the recipe's own definition when no index answers.
     *
     * @param array<string,mixed> $def
     * @param list<array{name:string,summary:string,description:string,thumbnail:string}> $packages
     * @return array<string,mixed>
     */
    public static function packageChoice(array $def, array $packages): array
    {
        if ($packages === []) {
            return $def;
        }
        $def['type'] = 'choice';
        $def['choices'] = array_column($packages, 'name');
        $def['labels'] = array_combine($def['choices'], array_map(
            static fn (array $p): string => $p['name'] . ($p['summary'] !== '' ? ' - ' . $p['summary'] : ''), $packages));
        $def['thumbnails'] = array_combine($def['choices'], array_column($packages, 'thumbnail'));
        if (!in_array($def['default'] ?? '', $def['choices'], true)) {
            $def['default'] = $def['choices'][0];
        }
        return $def;
    }

    /**
     * The questions of a custom install, one after another. A back key on a question returns to the one before it
     * with its earlier answer as the default; on the first question it leaves the wizard (null).
     *
     * @param list<array{name:string,def:array<string,mixed>,default:mixed}> $questions
     * @param \Closure(string,array<string,mixed>,mixed):mixed $ask
     * @return array<string,mixed>|null
     */
    public static function wizard(array $questions, \Closure $ask): ?array
    {
        $answers = [];
        $i = 0;
        while ($i < count($questions)) {
            $q = $questions[$i];
            try {
                $answers[$q['name']] = $ask($q['name'], $q['def'], $answers[$q['name']] ?? $q['default']);
                $i++;
            } catch (GoBack) {
                if ($i === 0) {
                    return null;
                }
                $i--;
            }
        }
        return $answers;
    }

    /**
     * Mode, recipe and answers to a plan; throws GoBack when the person went back out of it.
     *
     * @param array<string,string> $given
     * @param-out string $recipe
     * @param-out array<string,string> $given
     */
    private function planFor(InputInterface $in, \Exponential\Installer\Ui\Ui $ui, RecipeRunner $runner, string $channel, string &$mode, ?string &$recipe, array &$given): \Exponential\Installer\Plan\Plan
    {
        if ($mode === 'recipe' && $recipe === null) {
            $recipe = $ui->chooseRecipe($this->kernel->recipes()->all(), 'single');
        }
        $recipe ??= $mode === 'custom' ? 'single' : 'quickstart';
        $given = $this->withVersion($in, $recipe, $given);
        if ($mode === 'package') {
            // quickstart with a site package chosen from the version's package index (summary, thumbnail)
            if (!isset($given['package'])) {
                $version = (string) ($given['version'] ?? $this->kernel->exponentialVersions($channel)['default']);
                $def = self::packageChoice(['type' => 'string', 'default' => 'sevenx_multisite', 'prompt' => 'Site package'],
                    $this->kernel->sitePackages($version, $channel));
                $given['package'] = (string) $ui->ask('package', $def, $def['default']);
            }
            $mode = 'quickstart';
        }
        // planning asks the server for the Exponential versions and probes ports: a second or more (half a minute on
        // a slow line), never silent. The HTTP and port waits beat; each beat is the UI's heartbeat (the full screen
        // redraws its spinner, plain output says "still running" every 5 s)
        $ui->notice('info', 'planning: looking up the Exponential versions');
        $planning = new PlannedStep('plan', 'plan', 'Planning', [], $recipe);
        $since = microtime(true);
        Heartbeat::listen(static function () use ($ui, $planning, $since): void {
            $ui->heartbeat($planning, microtime(true) - $since, 'looking up the Exponential versions');
        });
        if ($mode !== 'custom') {
            return $runner->plan($recipe, $given, $channel);
        }
        $questions = [];
        if (!isset($given['version'])) {
            $versions = $this->kernel->exponentialVersions($channel);
            $questions[] = ['name' => 'version', 'def' => ['type' => 'choice', 'choices' => array_column($versions['versions'], 'version'), 'prompt' => 'Exponential version'], 'default' => $versions['default']];
        }
        $draft = $runner->plan($recipe, $given, $channel);
        foreach ($this->kernel->recipes()->get($recipe)->parameters() as $name => $def) {
            if ($name === 'package') {
                $def = self::packageChoice($def, $this->kernel->sitePackages((string) ($draft->parameters['version'] ?? ''), $channel));
            }
            if (!array_key_exists($name, $given) && isset($def['prompt'])) {
                $questions[] = ['name' => $name, 'def' => $def, 'default' => $draft->parameters[$name] ?? ''];
            }
        }
        $answers = self::wizard($questions, static fn (string $n, array $d, mixed $v): mixed => $ui->ask($n, $d, $v));
        if ($answers === null) {
            throw new GoBack('custom');
        }
        foreach ($answers as $name => $value) {
            $given[$name] = (string) $value;
        }
        return $runner->plan($recipe, $given, $channel);
    }

    protected function execute(InputInterface $in, OutputInterface $out): int
    {
        $channel = $this->kernel->channel($in->getOption('channel'));
        [$mode, $recipe] = self::modeFrom($in, $this->kernel->env);
        $ui = $this->ui($in, $out);
        $given = $this->given($in);
        foreach (['path' => 'path', 'db' => 'database', 'domain' => 'domain', 'port' => 'port', 'title' => 'title', 'package' => 'package'] as $opt => $param) {
            if ($in->getOption($opt) !== null) {
                $given[$param] = (string) $in->getOption($opt);
            }
        }

        $ui->start('Exponential Installer');
        $ui->facts($this->kernel->facts());
        $fromMenu = $mode === '' && $ui->interactive() && !$this->unattended($in);
        if ($mode === '' && !$fromMenu) {
            $mode = 'quickstart';   // without a terminal or with --yes: no menu
        }
        $countdown = 5;
        $givenAtStart = $given;
        $recipeAtStart = $recipe;
        $runner = new RecipeRunner($this->kernel, $ui);
        $plan = null;
        try {
            // the menu and the questions after it: a back key (Esc, Backspace, Left, Alt+Left) returns one level,
            // from the first question to the menu; answers given before stay as the defaults
            while ($plan === null) {
                $given = $givenAtStart;
                $recipe = $recipeAtStart;
                if ($fromMenu) {
                    $mode = $ui->chooseMode($countdown);
                    $countdown = 0;
                    if ($mode === 'about' || $mode === 'credits') {
                        [$title, $sections] = $this->infoPage($mode, $channel);
                        $ui->page($title, $sections);
                        continue;
                    }
                }
                try {
                    $plan = $this->planFor($in, $ui, $runner, $channel, $mode, $recipe, $given);
                } catch (GoBack) {
                    Heartbeat::listen(null);
                    if (!$fromMenu && !$ui->interactive()) {
                        throw new \RuntimeException('Stopped.');
                    }
                    $fromMenu = true;
                }
            }
        } catch (\Throwable $e) {
            Heartbeat::listen(null);
            $ui->finish();
            if ($in->getOption('json')) {
                return $this->json($out, 'install', false, self::USAGE, ['error' => $e->getMessage()]);
            }
            $out->writeln('<error>' . $e->getMessage() . '</error>');
            return self::USAGE;
        }
        Heartbeat::listen(null);
        return $this->runPlan($in, $out, $ui, $runner, $plan, $channel, [
            'command' => 'install', 'recipe' => $recipe, 'mode' => $mode, 'dry' => $mode === 'plan',
            'confirm' => $mode !== 'quickstart', 'version_given' => isset($given['version']),
        ]);
    }
}
