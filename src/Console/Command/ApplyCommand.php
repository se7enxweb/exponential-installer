<?php

declare(strict_types=1);

namespace Exponential\Installer\Console\Command;

use Exponential\Installer\Console\BaseCommand;
use Exponential\Installer\Console\RecipeRunner;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** plan and apply share this class: plan is apply --dry-run. */
class ApplyCommand extends BaseCommand
{
    protected bool $planOnly = false;

    protected function configure(): void
    {
        $this->setName($this->planOnly ? 'plan' : 'apply')
            ->setDescription($this->planOnly ? 'Show the steps of a recipe on this host; nothing changes' : 'Run a recipe: every step checked first, applied only when needed')
            ->addArgument('recipe', InputArgument::OPTIONAL, 'Recipe name', 'quickstart');
        if (!$this->planOnly) {
            $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Check every step, change nothing');
        }
        $this->commonOptions();
    }

    protected function execute(InputInterface $in, OutputInterface $out): int
    {
        $channel = $this->kernel->channel($in->getOption('channel'));
        $ui = $this->ui($in, $out);
        $runner = new RecipeRunner($this->kernel, $ui);
        $recipe = (string) $in->getArgument('recipe');
        try {
            $given = $this->withVersion($in, $recipe, $this->given($in));
            $plan = $runner->plan($recipe, $given, $channel);
        } catch (\Throwable $e) {
            if ($in->getOption('json')) {
                return $this->json($out, $this->getName() ?? 'apply', false, self::USAGE, ['error' => $e->getMessage()]);
            }
            $out->writeln('<error>' . $e->getMessage() . '</error>');
            return self::USAGE;
        }
        $ui->start('Exponential Installer');
        $ui->facts($this->kernel->facts());
        return $this->runPlan($in, $out, $ui, $runner, $plan, $channel, [
            'command' => $this->getName() ?? 'apply', 'recipe' => $recipe, 'mode' => 'recipe',
            'dry' => $this->planOnly || (bool) $in->getOption('dry-run'), 'confirm' => true, 'version_given' => isset($given['version']),
        ]);
    }
}
