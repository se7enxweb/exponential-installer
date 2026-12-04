<?php

declare(strict_types=1);

namespace Exponential\Installer\Console\Command;

use Exponential\Installer\Console\BaseCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** The Exponential versions --version=<v> accepts, from the server (live from Packagist), the default marked. */
final class VersionsCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this->setName('versions')->setDescription('List the Exponential versions to install with --version=<v> (default marked)');
        $this->commonOptions();
    }

    protected function execute(InputInterface $in, OutputInterface $out): int
    {
        $list = $this->kernel->exponentialVersions($this->kernel->channel($in->getOption('channel')));
        if ($in->getOption('json')) {
            return $this->json($out, 'versions', true, self::PASS, $list);
        }
        foreach ($list['versions'] as $v) {
            $out->writeln(sprintf('%s %-12s %s', $v['version'] === $list['default'] ? '*' : ' ', $v['version'],
                $v['unattended'] ? 'exp:install' : 'setup wizard with kickstart.ini'));
        }
        $out->writeln('* the default. Choose one: exp-install --version=<v>');
        return self::PASS;
    }
}
