<?php

declare(strict_types=1);

namespace Exponential\Installer\Console\Command;

use Exponential\Installer\Console\BaseCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class ChannelCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this->setName('channel')->setDescription('Show or set the channel: stable, beta or main')
            ->addArgument('channel', InputArgument::OPTIONAL);
        $this->commonOptions();
    }

    protected function execute(InputInterface $in, OutputInterface $out): int
    {
        $new = $in->getArgument('channel');
        if ($new !== null) {
            if (!in_array($new, ['stable', 'beta', 'main'], true)) {
                $out->writeln('<error>Channels: stable, beta, main</error>');
                return self::USAGE;
            }
            @mkdir($this->kernel->configHome(), 0700, true);
            file_put_contents($this->kernel->configHome() . '/channel', $new . "\n");
        }
        $channel = $this->kernel->channel();
        if ($in->getOption('json')) {
            return $this->json($out, 'channel', true, self::PASS, ['channel' => $channel]);
        }
        $out->writeln($channel);
        return self::PASS;
    }
}
