<?php

declare(strict_types=1);

namespace Exponential\Installer\Console\Command;

use Exponential\Installer\Console\BaseCommand;
use Exponential\Installer\Kernel;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * site add, node add, cluster join: each is a recipe with one argument, so third parties extend them with recipes
 * (site-add, node-<role>, cluster-join) rather than code.
 */
final class ShortcutCommand extends BaseCommand
{
    /** @param array{verb:string,recipe:string,param:string,description:string} $spec */
    public function __construct(Kernel $kernel, private string $group, private array $spec)
    {
        parent::__construct($kernel);
    }

    protected function configure(): void
    {
        $this->setName($this->group)
            ->setDescription($this->spec['description'])
            ->addArgument('verb', InputArgument::REQUIRED, $this->spec['verb'])
            ->addArgument('value', InputArgument::REQUIRED, $this->spec['param']);
        $this->commonOptions();
    }

    protected function execute(InputInterface $in, OutputInterface $out): int
    {
        if ($in->getArgument('verb') !== $this->spec['verb']) {
            $out->writeln("<error>Use: exp-install {$this->group} {$this->spec['verb']} <{$this->spec['param']}></error>");
            return self::USAGE;
        }
        $value = (string) $in->getArgument('value');
        $recipe = str_replace('{value}', $value, $this->spec['recipe']);
        $args = ['command' => 'apply', 'recipe' => $recipe, '--set' => array_merge((array) $in->getOption('set'), $this->spec['param'] !== 'role' ? [$this->spec['param'] . '=' . $value] : [])];
        foreach (['plain', 'json', 'yes'] as $o) {
            if ($in->getOption($o)) {
                $args["--$o"] = true;
            }
        }
        return $this->getApplication()?->find('apply')->run(new ArrayInput($args), $out) ?? self::FAIL;
    }
}
