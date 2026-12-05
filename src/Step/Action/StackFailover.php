<?php

declare(strict_types=1);

namespace Exponential\Installer\Step\Action;

use Exponential\Installer\Run\Journal;
use Exponential\Installer\Run\Report;
use Exponential\Installer\Stack\Failover;
use Exponential\Installer\Stack\PortHandover;
use Exponential\Installer\Step\Check;
use Exponential\Installer\Step\Context;
use Exponential\Installer\Step\Outcome;
use Exponential\Installer\Step\StepFailed;
use Exponential\Installer\Telemetry\ErrorClass;

/**
 * exp-install server failover enable <stack>: a fallback stack for the site on a side port, and a health watcher
 * (systemd timer, every 10 s) that redirects the front port to it when the primary fails its checks and back when the
 * primary is healthy again (Failover). Everything is journaled: uninstall removes the watcher, the fallback's vhost
 * and the redirect table.
 */
final class StackFailover extends BaseAction
{
    public function name(): string
    {
        return 'stack.failover';
    }

    public function schema(): array
    {
        return self::object([
            'path' => ['type' => 'string'],
            'fallback' => ['enum' => ['apache-fpm', 'nginx-fpm']],
            'side_port' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 65000],
        ], ['path', 'fallback']);
    }

    public function describe(array $with): string
    {
        return ($with['fallback'] === 'apache-fpm' ? 'Apache' : 'nginx') . ' with PHP-FPM as the fallback, and a health watcher that fails over to it';
    }

    public function check(array $with, Context $context): Check
    {
        $file = Failover::configFile(self::path($with));
        $c = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (is_array($c) && ($c['fallback'] ?? '') === $with['fallback'] && Failover::healthy(Failover::probe((int) $c['side']))) {
            return Check::done("failover to {$with['fallback']} on port {$c['side']} is set up");
        }
        return Check::needed();
    }

    private static function path(array $with): string
    {
        $p = rtrim((string) $with['path'], '/');
        return (string) (realpath($p) ?: $p);
    }

    public function apply(array $with, Context $context): Outcome
    {
        if (!$context->facts->get('root')) {
            throw new StepFailed('Failover needs root', ErrorClass::PERMISSION, 'Run it as root.');
        }
        $path = self::path($with);
        $report = Report::load($path);
        if ($report === null) {
            throw new StepFailed("No installer report in $path (an install made by exp-install has one)", ErrorClass::SERVE, 'Use --set=path=<install folder>.');
        }
        $primary = (string) ($report->data['installed']['web']['engine'] ?? '');
        $url = (string) ($report->data['installed']['web']['url'] ?? '');
        if (str_starts_with($url, 'https://')) {
            throw new StepFailed('Failover for a site served over TLS comes with the TLS work (14.11); this site is https', ErrorClass::SERVE);
        }
        if ($primary === $with['fallback']) {
            throw new StepFailed("The fallback must be another stack than the primary ($primary)", ErrorClass::SERVE);
        }
        $front = (int) (parse_url($url, PHP_URL_PORT) ?: 80);
        $handover = new PortHandover($context->runner, Journal::stateDir() . '/switch');
        if (!$handover->available()) {
            throw new StepFailed('Failover needs nftables to send the front port to the fallback', ErrorClass::SERVE, 'Install nftables (apt-get install nftables / dnf install nftables).');
        }
        $side = (int) ($with['side_port'] ?? 0) ?: PortHandover::freePort($front + 20000 > 64000 ? 30000 : $front + 20000);
        $id = StackServe::id($path);

        // the fallback stack beside the primary, verified on its port
        $serve = new StackServe();
        $started = $serve->apply(['path' => $path, 'url' => StackSwitch::withPort($url, $side), 'stack' => $with['fallback'], 'beside' => true], $context);
        if (!Failover::healthy(Failover::probe($side))) {
            throw new StepFailed("The fallback does not answer on port $side", ErrorClass::SERVE);
        }

        $config = ['id' => $id, 'front' => $front, 'side' => $side, 'primary' => $primary, 'fallback' => $with['fallback'],
            'fail_after' => Failover::FAIL_AFTER, 'recover_after' => Failover::RECOVER_AFTER, 'vhost' => (string) ($started->exports['vhost'] ?? '')];
        $file = Failover::configFile($path);
        file_put_contents($file, json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        $context->journal->log('created', ['kind' => 'files', 'files' => [$file]]);
        // the redirect table may exist when uninstall runs (the site is on its fallback): it goes with the install
        $context->journal->log('created', ['kind' => 'nft.table', 'table' => PortHandover::table($id)]);

        $command = self::watcherCommand($context, $path);
        $timer = '';
        if ($context->facts->get('systemd')) {
            $units = Failover::units($id, $command, $path);
            $service = "/etc/systemd/system/$id-failover.service";
            $timerFile = "/etc/systemd/system/$id-failover.timer";
            file_put_contents($service, $units['service']);
            file_put_contents($timerFile, $units['timer']);
            $context->journal->log('created', ['kind' => 'files', 'files' => [$service, $timerFile], 'unit' => "$id-failover.timer"]);
            $this->exec($context, ['systemctl', 'daemon-reload'], ErrorClass::SYSTEMD);
            $this->exec($context, ['systemctl', 'enable', '--now', "$id-failover.timer"], ErrorClass::SYSTEMD);
            $timer = "$id-failover.timer";
        } else {
            $context->line("no systemd here: run the watcher every 10 s from your own scheduler: $command");
        }
        $status = str_replace(' server failover check ', ' server failover status ', $command);
        $control = $timer !== ''
            ? ['start' => "systemctl start $timer", 'stop' => "systemctl stop $timer", 'restart' => "systemctl restart $timer", 'reload' => '', 'status' => $status]
            : ['start' => '', 'stop' => '', 'restart' => '', 'reload' => '', 'status' => $status];
        return new Outcome(
            ($with['fallback'] === 'apache-fpm' ? 'Apache' : 'nginx') . " is the fallback on port $side; the watcher fails over after " . Failover::FAIL_AFTER . ' failed checks and back after ' . Failover::RECOVER_AFTER . ' good ones',
            null,
            ['failover' => $config, 'services' => [[
                'name' => 'failover', 'what' => "health watcher: port $front fails over to {$with['fallback']} on port $side" . ($timer !== '' ? " (systemd timer $timer)" : ' (no systemd: run it from a scheduler)'),
                'kind' => 'failover', 'commands' => $control, 'logs' => [Failover::logFile(Journal::stateDir(), $id)],
            ]]],
        );
    }

    /** The command the watcher runs: this exp-install, through the PHP it runs on. */
    public static function watcherCommand(Context $context, string $path): string
    {
        $self = \Phar::running(false);
        if ($self === '') {
            $self = (string) (realpath((string) ($_SERVER['argv'][0] ?? '')) ?: 'exp-install');
        }
        return sprintf('%s %s server failover check --path=%s', escapeshellarg($context->php()), escapeshellarg($self), escapeshellarg($path));
    }
}
