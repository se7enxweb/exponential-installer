<?php

declare(strict_types=1);

namespace Exponential\Installer\Console;

use Exponential\Installer\Console\Command;
use Exponential\Installer\Kernel;
use Exponential\Installer\Version;
use Exponential\Installer\Update\UpdateCheck;
use Symfony\Component\Console\Application as SymfonyApplication;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class Application extends SymfonyApplication
{
    private Kernel $kernel;

    public function __construct(?Kernel $kernel = null)
    {
        parent::__construct('Exponential Installer (exp-install)', Version::VERSION);
        $kernel ??= new Kernel();
        $this->kernel = $kernel;
        $commands = [
            new Command\InstallCommand($kernel),
            new Command\PlanCommand($kernel),
            new Command\ApplyCommand($kernel),
            new Command\DoctorCommand($kernel),
            new Command\RecipeCommand($kernel),
            new Command\ShortcutCommand($kernel, 'site', ['verb' => 'add', 'recipe' => 'site-add', 'param' => 'host', 'description' => 'site add <host>: a site (siteaccess, vhost, database) in an existing installation']),
            new Command\ShortcutCommand($kernel, 'node', ['verb' => 'add', 'recipe' => 'node-{value}', 'param' => 'role', 'description' => 'node add <role>: prepare this machine as web, db or cache node']),
            new Command\ClusterCommand($kernel),
            new Command\ServerCommand($kernel),
            new Command\ChannelCommand($kernel),
            new Command\UpgradeCommand($kernel),
            new Command\RollbackCommand($kernel),
            new Command\SelfUpdateCommand($kernel),
            new Command\TelemetryCommand($kernel),
            new Command\DemoCommand($kernel),
            new Command\SelfVersionCommand(),
            new Command\VersionsCommand($kernel),
            new Command\PackagesCommand($kernel),
            new Command\AboutCommand($kernel),
            new Command\CreditsCommand($kernel),
            new Command\HistoryCommand($kernel),
            new Command\ReportCommand($kernel),
            new Command\UninstallCommand($kernel),
            ...array_map(fn (string $verb) => new Command\ServiceCommand($kernel, $verb), Command\ServiceCommand::VERBS),
        ];
        foreach ($commands as $c) {
            if (method_exists($this, 'addCommand')) {
                $this->addCommand($c);
            } else {
                $this->add($c);
            }
        }
        $this->setDefaultCommand('install');
    }

    /**
     * --version=<v> chooses the Exponential version (dev-main, 6.0.14, 6.0.15 ...); the installer's own version is
     * -V, --self-version or the command self-version. Symfony reads --version itself, so the command line is
     * rewritten before it is parsed: --version=X and --version X become --exponential-version=X.
     *
     * @param list<string> $argv
     * @return list<string>
     */
    public static function rewriteArgv(array $argv): array
    {
        $out = [];
        $n = count($argv);
        for ($i = 0; $i < $n; $i++) {
            $a = $argv[$i];
            if (str_starts_with($a, '--version=')) {
                $out[] = '--exponential-version=' . substr($a, 10);
            } elseif ($a === '--version') {
                $next = $argv[$i + 1] ?? '';
                $out[] = '--exponential-version=' . ($next !== '' && !str_starts_with($next, '-') ? $argv[++$i] : '');
            } elseif ($a === '--self-version') {
                $out[] = '-V';
            } else {
                $out[] = $a;
            }
        }
        return $out;
    }

    public function run(?InputInterface $input = null, ?OutputInterface $output = null): int
    {
        $input ??= new ArgvInput(self::rewriteArgv($_SERVER['argv'] ?? []));
        return parent::run($input, $output);
    }

    protected function getDefaultInputDefinition(): InputDefinition
    {
        $definition = parent::getDefaultInputDefinition();
        $definition->addOption(new InputOption('no-update-check', null, InputOption::VALUE_NONE, 'No check for a newer exp-install (also EXP_INSTALL_NO_UPDATE_CHECK=1)'));
        return $definition;
    }

    /** After the command's own output: the update notice (one line on stderr, at most once a day, see UpdateCheck). */
    protected function doRunCommand(SymfonyCommand $command, InputInterface $input, OutputInterface $output): int
    {
        $exit = parent::doRunCommand($command, $input, $output);
        try {
            $line = $this->updateNotice((string) $command->getName(), $input);
            if ($line !== null) {
                ($output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output)->writeln($line, OutputInterface::OUTPUT_RAW);
            }
        } catch (\Throwable) {
            // the notice never breaks a run
        }
        return $exit;
    }

    public function updateNotice(string $command, InputInterface $input, string $current = Version::VERSION): ?string
    {
        $json = $input->hasParameterOption('--json', true);
        $skip = UpdateCheck::skipReason($this->kernel->env, $command, $input->hasParameterOption('--no-update-check', true), $json, $current);
        if ($skip !== null) {
            return null;
        }
        $given = $input->hasOption('channel') ? $input->getOption('channel') : null;
        return $this->kernel->updateCheck($this->kernel->channel(is_string($given) ? $given : null), $current)->run();
    }
}
