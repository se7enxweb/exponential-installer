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
            ->addOption('prompts', null, InputOption::VALUE_NONE, 'Linear questions instead of the full screen')
            ->addOption('ascii', null, InputOption::VALUE_NONE, 'ASCII borders and glyphs')
            ->addOption('theme', null, InputOption::VALUE_REQUIRED, 'dark or light')
            ->addOption('reduced-motion', null, InputOption::VALUE_NONE, 'No animation');
    }

    protected function ui(InputInterface $in, OutputInterface $out): Ui
    {
        $kind = UiFactory::choose($in, $out, $this->kernel->facts(), $this->kernel->env);
        return UiFactory::make($kind, $in, $out, $this->kernel->facts(), $this->kernel->env);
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

    protected function json(OutputInterface $out, string $command, bool $ok, int $exit, array $result): int
    {
        $out->writeln(json_encode(['tool' => 'exp-install', 'version' => Version::VERSION, 'command' => $command, 'ok' => $ok, 'exit' => $exit, 'result' => $result], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?: '{}');
        return $exit;
    }

    protected function unattended(InputInterface $in): bool
    {
        return (bool) $in->getOption('yes') || (bool) $in->getOption('json') || (bool) $this->kernel->facts()->get('ci');
    }
}
