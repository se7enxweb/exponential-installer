<?php

declare(strict_types=1);

namespace Exponential\Installer\Console\Command;

use Exponential\Installer\Console\BaseCommand;
use Exponential\Installer\Update\UpdateCheck;
use Exponential\Installer\Version;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Replaces the running phar with the channel's launcher from the signed manifest (sha256 checked). The manifest it
 * read counts as the day's update check, and after an update the changelog highlights of the versions in between are
 * shown when the manifest carries them, else the link to the release.
 */
final class SelfUpdateCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this->setName('self-update')->setDescription('Update exp-install from the signed manifest of the channel');
        $this->commonOptions();
    }

    protected function execute(InputInterface $in, OutputInterface $out): int
    {
        $phar = \Phar::running(false);
        $channel = $this->kernel->channel($in->getOption('channel'));
        $manifest = $this->kernel->manifest($channel);
        if ($manifest === null) {
            $out->writeln('<error>No manifest (offline)</error>');
            return self::FAIL;
        }
        $latest = $manifest->version();
        $this->kernel->updateCheck($channel)->record($latest);
        if (version_compare($latest, Version::VERSION, '<=')) {
            $out->writeln('exp-install ' . Version::VERSION . ' is current on ' . $channel);
            return self::PASS;
        }
        if ($phar === '') {
            $out->writeln("<comment>$latest is available; this is a source checkout: git pull</comment>");
            return self::PASS;
        }
        $launcher = $manifest->data['launcher'];
        try {
            $this->kernel->http($channel)->download($launcher['url'], $phar . '.new', $launcher['sha256']);
        } catch (\Exponential\Installer\Support\ChecksumMismatch $e) {
            $this->kernel->reporter($channel)->verifyFailure('checksum', 'launcher', (string) parse_url($launcher['url'], PHP_URL_HOST), $e->expected, $e->actual);
            $out->writeln('<error>' . $e->getMessage() . '</error>');
            return self::REFUSED;
        }
        chmod($phar . '.new', 0755);
        rename($phar . '.new', $phar);
        $out->writeln('PASS: exp-install ' . Version::VERSION . " -> $latest");
        foreach (self::whatsNew($manifest->data['highlights'] ?? null, Version::VERSION, $latest) as $line) {
            $out->writeln($line);
        }
        return self::PASS;
    }

    /**
     * What changed between the old and the new version: the manifest's highlights per version (newest last) when it
     * carries them, then the link to the release notes.
     *
     * @return list<string>
     */
    public static function whatsNew(mixed $highlights, string $from, string $to): array
    {
        $lines = [];
        foreach (UpdateCheck::highlights($highlights, $from, $to) as $version => $items) {
            $lines[] = '';
            $lines[] = "What is new in $version:";
            foreach ($items as $item) {
                $lines[] = '  - ' . $item;
            }
        }
        if ($lines !== []) {
            $lines[] = '';
        }
        $lines[] = 'Release notes: ' . UpdateCheck::RELEASES . $to;
        return $lines;
    }
}
