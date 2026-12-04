<?php

declare(strict_types=1);

namespace Exponential\Installer\Console\Command;

use Exponential\Installer\Console\BaseCommand;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Yaml\Yaml;

final class RecipeCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this->setName('recipe')
            ->setDescription('Recipes: list, show <name>, apply <name>, validate <file>')
            ->addArgument('verb', InputArgument::OPTIONAL, 'list, show, apply or validate', 'list')
            ->addArgument('name', InputArgument::OPTIONAL, 'Recipe name, or a file for validate');
        $this->commonOptions();
    }

    protected function execute(InputInterface $in, OutputInterface $out): int
    {
        $repo = $this->kernel->recipes();
        $verb = (string) $in->getArgument('verb');
        $name = (string) $in->getArgument('name');
        $json = (bool) $in->getOption('json');
        switch ($verb) {
            case 'list':
                $list = [];
                foreach ($repo->all() as $r) {
                    $list[] = ['name' => $r->name(), 'title' => $r->title(), 'summary' => $r->summary(), 'origin' => $r->origin];
                }
                if ($json) {
                    return $this->json($out, 'recipe list', true, self::PASS, ['recipes' => $list, 'errors' => $repo->errors()]);
                }
                foreach ($list as $r) {
                    $out->writeln(sprintf('<info>%-14s</info> %-28s %s', $r['name'], $r['title'], $r['origin'] !== 'shipped' ? "({$r['origin']})" : ''));
                }
                foreach ($repo->errors() as $e) {
                    $out->writeln("<comment>skipped: $e</comment>");
                }
                return self::PASS;
            case 'show':
                $r = $repo->get($name);
                if ($json) {
                    return $this->json($out, 'recipe show', true, self::PASS, ['recipe' => $r->data, 'sha256' => $r->sha256(), 'origin' => $r->origin]);
                }
                $out->writeln(Yaml::dump($r->data, 6, 2));
                return self::PASS;
            case 'validate':
                try {
                    $r = $repo->load($name, 'local');
                    foreach ($r->steps() as $s) {
                        $this->kernel->actions()->get($s['action']);
                    }
                } catch (\Throwable $e) {
                    return $json ? $this->json($out, 'recipe validate', false, self::FAIL, ['error' => $e->getMessage()]) : $this->fail($out, $e->getMessage());
                }
                return $json ? $this->json($out, 'recipe validate', true, self::PASS, ['name' => $r->name()]) : $this->pass($out, "{$r->name()} is valid");
            case 'apply':
                $args = ['command' => 'apply', 'recipe' => $name];
                foreach (['plain', 'json', 'yes'] as $o) {
                    if ($in->getOption($o)) {
                        $args["--$o"] = true;
                    }
                }
                $args['--set'] = (array) $in->getOption('set');
                return $this->getApplication()?->find('apply')->run(new ArrayInput($args), $out) ?? self::FAIL;
        }
        $out->writeln('<error>Unknown verb: use list, show, apply or validate</error>');
        return self::USAGE;
    }

    private function pass(OutputInterface $out, string $m): int
    {
        $out->writeln("PASS: $m");
        return self::PASS;
    }

    private function fail(OutputInterface $out, string $m): int
    {
        $out->writeln("FAIL: $m");
        return self::FAIL;
    }
}
