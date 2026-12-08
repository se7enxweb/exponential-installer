<?php

declare(strict_types=1);

namespace Exponential\Installer\Console\Command;

use Exponential\Installer\Console\BaseCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The site packages the setup wizard can install for an Exponential version, from the package index the wizard
 * uses: name, summary and thumbnail. Any of them goes to install --package=<name> (or --set package=<name>).
 */
final class PackagesCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this->setName('packages')
            ->setDescription('List the site packages of the setup wizard to install with --package=<name>')
            ->addOption('for', null, InputOption::VALUE_REQUIRED, 'For this Exponential version (default: the default version)');
        $this->commonOptions();
    }

    protected function execute(InputInterface $in, OutputInterface $out): int
    {
        $channel = $this->kernel->channel($in->getOption('channel'));
        $version = (string) ($in->getOption('for') ?? $this->kernel->exponentialVersions($channel)['default']);
        $list = $this->kernel->sitePackages($version, $channel);
        if ($in->getOption('json')) {
            return $this->json($out, 'packages', $list !== [], $list !== [] ? self::PASS : self::FAIL, ['version' => $version, 'packages' => $list]);
        }
        if ($list === []) {
            $out->writeln("No package index answered for Exponential $version (offline?). --package=<name> is passed to the setup wizard as given.");
            return self::FAIL;
        }
        $out->writeln("Site packages of the setup wizard for Exponential $version:");
        foreach ($list as $p) {
            $out->writeln(sprintf('  %-26s %s', $p['name'], $p['summary']));
            if ($out->isVerbose() && $p['thumbnail'] !== '') {
                $out->writeln(sprintf('  %-26s %s', '', $p['thumbnail']));
            }
        }
        $out->writeln('Choose one: exp-install --package=<name> (thumbnails with -v; also "Site package" in the menu)');
        return self::PASS;
    }
}
