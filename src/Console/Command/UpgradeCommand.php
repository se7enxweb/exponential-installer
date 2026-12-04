<?php

declare(strict_types=1);

namespace Exponential\Installer\Console\Command;

use Exponential\Installer\Console\BaseCommand;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** Upgrades and their rollbacks go through xne, never through steps of this tool. */
final class UpgradeCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this->setName('upgrade')->setDescription('Upgrade an Exponential site through xne (plan, backup, upgrade, automatic rollback)')
            ->addArgument('root', InputArgument::OPTIONAL, 'The site folder', '.')
            ->addOption('to', null, InputOption::VALUE_REQUIRED, 'A version tag')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show the xne plan only');
        $this->commonOptions();
    }

    protected function execute(InputInterface $in, OutputInterface $out): int
    {
        $set = ['root=' . (realpath((string) $in->getArgument('root')) ?: $in->getArgument('root')), 'channel=' . $this->kernel->channel($in->getOption('channel'))];
        if ($in->getOption('to')) {
            $set[] = 'to=' . $in->getOption('to');
        }
        $args = ['command' => $in->getOption('dry-run') ? 'plan' : 'apply', 'recipe' => 'upgrade', '--set' => $set];
        foreach (['plain', 'json', 'yes'] as $o) {
            if ($in->getOption($o)) {
                $args["--$o"] = true;
            }
        }
        return $this->getApplication()?->find($args['command'])->run(new ArrayInput($args), $out) ?? self::FAIL;
    }
}
