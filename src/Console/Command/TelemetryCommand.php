<?php

declare(strict_types=1);

namespace Exponential\Installer\Console\Command;

use Exponential\Installer\Console\BaseCommand;
use Exponential\Installer\Run\RunResult;
use Exponential\Installer\Telemetry\Payload;
use Exponential\Installer\Telemetry\Settings;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class TelemetryCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this->setName('telemetry')->setDescription('Anonymous install results: on, off, status, or show (the exact JSON that would be sent)')
            ->addArgument('verb', InputArgument::OPTIONAL, 'on, off, status or show', 'status');
        $this->commonOptions();
    }

    protected function execute(InputInterface $in, OutputInterface $out): int
    {
        $settings = Settings::load();
        switch ($in->getArgument('verb')) {
            case 'on':
                $settings->set(true);
                break;
            case 'off':
                $settings->set(false);
                break;
            case 'show':
                $example = new RunResult('example', true, ['code' => ['state' => 'ok', 'seconds' => 21.4, 'detail' => ''], 'install' => ['state' => 'ok', 'seconds' => 38.2, 'detail' => '']], [], null, null, null, false, 64.1);
                $payload = Payload::outcome($example, $this->kernel->facts(), 'quickstart', str_repeat('0', 32), ['mode' => 'quickstart', 'db' => 'sqlite', 'engine' => 'php']);
                $runId = str_repeat('0', 32);
                $out->writeln("With telemetry on, POSTs to /api/v1/telemetry with a run_id that is new for each run (random; start and result count once):\n");
                $out->writeln('Before the steps run:');
                $out->writeln(json_encode(Payload::run($runId, 'install', ['start'], '6.0.15', false, ['php' => '8.4', 'db' => 'sqlite']), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '');
                $out->writeln("\nAfter them, the result:");
                $out->writeln(json_encode(Payload::run($runId, 'install', Payload::resultEvents(true, 'install'), '6.0.15', false, ['php' => '8.4', 'db' => 'sqlite']), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '');
                $out->writeln("\nAnd the outcome with the steps (install_id is random, made when you turn it on):");
                $out->writeln(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '');
                $out->writeln("\nNever sent: EXP_SETUP_TELEMETRY=0, DO_NOT_TRACK=1 or exp-install telemetry off. EXP_TELEMETRY_CHANNEL_INTERNAL=1 marks our own test runs.");
                $out->writeln("\nAlways sent, even with telemetry off, only when a signature or checksum check fails:\n");
                $out->writeln(json_encode(Payload::verifyFailure('checksum', 'launcher', 'install.exponential.earth', str_repeat('a', 64), str_repeat('b', 64)), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '');
                $out->writeln("\nSchema: schema/telemetry.schema.json. Privacy: https://install.exponential.earth/privacy");
                return self::PASS;
            case 'status':
                break;
            default:
                $out->writeln('<error>Use on, off, status or show</error>');
                return self::USAGE;
        }
        $status = Settings::load()->status();
        if ($in->getOption('json')) {
            return $this->json($out, 'telemetry', true, self::PASS, ['telemetry' => $status]);
        }
        $out->writeln("telemetry: $status");
        return self::PASS;
    }
}
