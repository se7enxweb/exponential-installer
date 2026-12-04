<?php

declare(strict_types=1);

namespace Exponential\Installer\Console\Command;

use Exponential\Installer\Console\BaseCommand;
use Exponential\Installer\Console\RecipeRunner;
use Exponential\Installer\Run\Journal;
use Exponential\Installer\Ui\PlainUi;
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
            $plan = $runner->plan($recipe, $this->withVersion($in, $recipe, $this->given($in)), $channel);
        } catch (\Throwable $e) {
            if ($in->getOption('json')) {
                return $this->json($out, $this->getName() ?? 'apply', false, self::USAGE, ['error' => $e->getMessage()]);
            }
            $out->writeln('<error>' . $e->getMessage() . '</error>');
            return self::USAGE;
        }
        $dry = $this->planOnly || $in->getOption('dry-run');
        $ui->start('Exponential Installer');
        $ui->facts($this->kernel->facts());
        $ui->showPlan($plan);
        if (!$dry && !$this->unattended($in) && !$ui->confirm('Run these ' . count($plan->steps) . ' steps?', true)) {
            $ui->finish();
            return self::REFUSED;
        }
        $journal = $dry || ($this->kernel->env['EXP_INSTALL_NO_JOURNAL'] ?? '') === '1' ? Journal::memory() : Journal::open();
        $result = $runner->run($plan, $channel, $dry, $journal);
        $summary = RecipeRunner::summary($result, $journal->file);
        $ui->summary($result->ok, $summary);
        if (!$dry) {
            $runner->telemetry($result, $recipe, 'recipe', $this->unattended($in));
        }
        $ui->finish();
        if ($in->getOption('json')) {
            return $this->json($out, $this->getName() ?? 'apply', $result->ok, $result->ok ? self::PASS : self::FAIL, $result->toArray() + ['plan' => $plan->toArray()]);
        }
        if (!$ui instanceof PlainUi) {
            (new PlainUi($out, true, (int) $this->kernel->facts()->get('colors') > 0))->summary($result->ok, $summary);
        }
        return $result->ok ? self::PASS : self::FAIL;
    }
}
