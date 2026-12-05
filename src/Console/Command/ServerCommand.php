<?php

declare(strict_types=1);

namespace Exponential\Installer\Console\Command;

use Exponential\Installer\Console\BaseCommand;
use Exponential\Installer\Run\Journal;
use Exponential\Installer\Stack\Failover;
use Exponential\Installer\Stack\PortHandover;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * exp-install server switch <stack>             another web stack without a refused request (recipe server-switch)
 * exp-install server failover enable <stack>    a fallback stack and a health watcher (recipe server-failover)
 * exp-install server failover check|status|disable
 *
 * switch and enable are recipes, so they run through the one engine (plan, journal, report, rollback). check is one
 * tick of the watcher (the systemd timer runs it every 10 s), status shows the watcher's state and its last flips,
 * disable stops the watcher and gives the front port back to the primary.
 */
final class ServerCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this->setName('server')
            ->setDescription('server switch <apache-fpm|nginx-fpm|openlitespeed|caddy-frankenphp|velocity> | server failover enable <stack>|check|status|disable: web stack changes without downtime')
            ->addArgument('verb', InputArgument::REQUIRED, 'switch or failover')
            ->addArgument('what', InputArgument::REQUIRED, 'switch: the stack; failover: enable, check, status or disable')
            ->addArgument('stack', InputArgument::OPTIONAL, 'failover enable: the fallback stack')
            ->addOption('path', null, InputOption::VALUE_REQUIRED, 'The install folder', null);
        $this->commonOptions();
    }

    protected function execute(InputInterface $in, OutputInterface $out): int
    {
        $verb = (string) $in->getArgument('verb');
        $what = (string) $in->getArgument('what');
        $path = ServiceCommand::installPath($in->getOption('path') ?? ($this->given($in)['path'] ?? null));
        if ($verb === 'switch') {
            // Velocity by its name or by its engine's
            $what = ['velocity' => 'qbix', 'caddy' => 'caddy-frankenphp', 'apache' => 'apache-fpm', 'nginx' => 'nginx-fpm', 'ols' => 'openlitespeed'][$what] ?? $what;
            return $this->recipe($in, $out, 'server-switch', ['stack=' . $what, 'path=' . $path]);
        }
        if ($verb !== 'failover') {
            $out->writeln('<error>Use: exp-install server switch <stack> | server failover enable <stack>|check|status|disable</error>');
            return self::USAGE;
        }
        if ($what === 'enable') {
            $stack = (string) $in->getArgument('stack');
            if ($stack === '') {
                $out->writeln('<error>Use: exp-install server failover enable <apache-fpm|nginx-fpm></error>');
                return self::USAGE;
            }
            return $this->recipe($in, $out, 'server-failover', ['fallback=' . $stack, 'path=' . $path]);
        }
        $file = Failover::configFile($path);
        $config = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($config) || !isset($config['id'], $config['front'], $config['side'])) {
            $out->writeln("<error>No failover set up for $path ($file). Set it up with: exp-install server failover enable <stack> --path=$path</error>");
            return self::USAGE;
        }
        $stateDir = Journal::stateDir();
        $runner = $this->kernel->runner;
        if ($runner === null) {
            return self::FAIL;
        }
        switch ($what) {
            case 'check':
                $out->writeln(Failover::tick($config, $runner, $stateDir));
                return self::PASS;
            case 'status':
                $state = is_file(Failover::stateFile($stateDir, $config['id'])) ? (array) json_decode((string) file_get_contents(Failover::stateFile($stateDir, $config['id'])), true) : [];
                $handover = new PortHandover($runner, $stateDir . '/switch');
                $lines = [
                    sprintf('primary   %s on port %d: %d', $config['primary'] ?? '?', $config['front'], Failover::probe((int) $config['front'], true)),
                    sprintf('fallback  %s on port %d: %d', $config['fallback'] ?? '?', $config['side'], Failover::probe((int) $config['side'])),
                    sprintf('serving   %s (redirect table %s)', ($state['mode'] ?? 'primary') === 'fallback' ? 'the fallback' : 'the primary', $handover->active($config['id']) ? 'in place' : 'not set'),
                    sprintf('rules     fail over after %d failed checks, back after %d good ones', $config['fail_after'] ?? Failover::FAIL_AFTER, $config['recover_after'] ?? Failover::RECOVER_AFTER),
                ];
                $log = @file(Failover::logFile($stateDir, $config['id'])) ?: [];
                foreach (array_slice($log, -5) as $l) {
                    $e = json_decode($l, true);
                    if (is_array($e)) {
                        $lines[] = sprintf('flip      %s %s (primary %s, fallback %s)%s', $e['when'] ?? '', $e['action'] ?? '', $e['primary'] ?? '', $e['fallback'] ?? '', ($e['note'] ?? '') !== '' ? ': ' . $e['note'] : '');
                    }
                }
                if ($in->getOption('json')) {
                    return $this->json($out, 'server failover status', true, self::PASS, ['config' => $config, 'state' => $state, 'redirect' => $handover->active($config['id'])]);
                }
                foreach ($lines as $l) {
                    $out->writeln($l);
                }
                return self::PASS;
            case 'disable':
                $timer = $config['id'] . '-failover.timer';
                if ($this->kernel->facts()->get('systemd')) {
                    $out->writeln("\$ systemctl disable --now $timer");
                    $runner->run(['systemctl', 'disable', '--now', $timer], null, [], null, 60);
                }
                $out->writeln('$ nft delete table inet ' . PortHandover::table($config['id']));
                (new PortHandover($runner, $stateDir . '/switch'))->release($config['id']);
                @unlink(Failover::stateFile($stateDir, $config['id']));
                $out->writeln('The watcher is stopped and the primary has the front port. The fallback stays on port ' . $config['side'] . ' until uninstall (or enable it again).');
                return self::PASS;
        }
        $out->writeln('<error>Use: exp-install server failover enable <stack>|check|status|disable</error>');
        return self::USAGE;
    }

    /** @param list<string> $set */
    private function recipe(InputInterface $in, OutputInterface $out, string $recipe, array $set): int
    {
        $args = ['command' => 'apply', 'recipe' => $recipe, '--set' => array_merge(array_values(array_filter((array) $in->getOption('set'), fn ($p) => !str_starts_with((string) $p, 'path='))), $set)];
        foreach (['plain', 'json', 'yes'] as $o) {
            if ($in->getOption($o)) {
                $args["--$o"] = true;
            }
        }
        return $this->getApplication()?->find('apply')->run(new ArrayInput($args), $out) ?? self::FAIL;
    }
}
