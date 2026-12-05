<?php

declare(strict_types=1);

namespace Exponential\Installer\Console\Command;

use Exponential\Installer\Console\BaseCommand;
use Exponential\Installer\Run\Report;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * exp-install start|stop|restart|reload|status [service|all]: controls what the installer set up, from the install's
 * report (never by guessing). Every command prints the native command it runs, so people learn their platform.
 * status adds the live state: each service's own status command, then the front page.
 */
final class ServiceCommand extends BaseCommand
{
    public const VERBS = ['start', 'stop', 'restart', 'reload', 'status'];

    private string $verb;

    public function __construct(\Exponential\Installer\Kernel $kernel, string $verb)
    {
        $this->verb = $verb;
        parent::__construct($kernel);
    }

    protected function configure(): void
    {
        $what = ['start' => 'Start', 'stop' => 'Stop', 'restart' => 'Restart', 'reload' => 'Reload', 'status' => 'Show the state of'][$this->verb];
        $this->setName($this->verb)
            ->setDescription("$what the services of an install (web, cron or all); prints the native command it runs")
            ->addArgument('service', InputArgument::OPTIONAL, 'web, cron, ... or all', 'all')
            ->addOption('path', null, InputOption::VALUE_REQUIRED, 'The install folder', null)
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Print the native commands, run nothing');
        $this->commonOptions();
    }

    /** The install folder: --path, else the current folder when it is an install, else ./exponential. */
    public static function installPath(?string $given): string
    {
        if ($given !== null && $given !== '') {
            return rtrim($given, '/');
        }
        $cwd = (string) getcwd();
        return is_file($cwd . '/' . Report::DIR . '/report.json') ? $cwd : $cwd . '/exponential';
    }

    /**
     * The native commands for a verb, per chosen service.
     *
     * @return list<array{service:string,command:string}>
     */
    public static function commands(Report $report, string $verb, string $service): array
    {
        $list = [];
        foreach ($report->data['services'] ?? [] as $s) {
            if ($service !== 'all' && $s['name'] !== $service) {
                continue;
            }
            $cmd = (string) ($s['commands'][$verb] ?? '');
            if ($cmd === '' && $verb === 'reload') {
                $cmd = (string) ($s['commands']['restart'] ?? '');
            }
            if ($cmd !== '') {
                $list[] = ['service' => (string) $s['name'], 'command' => $cmd];
            }
        }
        return $list;
    }

    protected function execute(InputInterface $in, OutputInterface $out): int
    {
        $path = self::installPath($in->getOption('path'));
        $report = Report::load($path);
        if ($report === null) {
            $out->writeln("<error>No installer report in $path/" . Report::DIR . " (an install made by exp-install has one). Use --path=<install folder>.</error>");
            return self::USAGE;
        }
        $service = (string) $in->getArgument('service');
        $known = array_column($report->data['services'] ?? [], 'name');
        if ($service !== 'all' && !in_array($service, $known, true)) {
            $out->writeln("<error>No service \"$service\" in this install; it has: " . implode(', ', $known) . ' (or all)</error>');
            return self::USAGE;
        }
        $commands = self::commands($report, $this->verb, $service);
        $results = [];
        $ok = true;
        foreach ($commands as $c) {
            $out->writeln(sprintf('<comment>%s</comment> $ %s', $c['service'], $c['command']));
            if ($in->getOption('dry-run')) {
                $results[] = $c + ['exit' => null];
                continue;
            }
            $r = $this->kernel->runner->run(\Exponential\Installer\Support\Shell::argv($c['command']), null, [], fn (string $l) => $in->getOption('json') ? null : $out->writeln('  ' . $l), 120);
            $results[] = $c + ['exit' => $r->exit];
            // status of a stopped service exits non-zero: that is an answer, not a failure of this command
            if (!$r->ok() && $this->verb !== 'status') {
                $ok = false;
                $out->writeln("  <error>exit {$r->exit}</error>");
            }
        }
        if ($this->verb === 'status') {
            $site = (string) ($report->data['access']['site'] ?? '');
            if ($site !== '') {
                $t = microtime(true);
                $answer = $this->kernel->http()->request('GET', $site, null, [], ['follow' => true]);
                $line = sprintf('front page %s: %s in %d ms', $site, $answer['status'] ?: 'no answer', (int) ((microtime(true) - $t) * 1000));
                $out->writeln($line);
                $results[] = ['service' => 'site', 'command' => "GET $site", 'exit' => $answer['status'] === 200 ? 0 : 1];
            }
        }
        if ($commands === [] && $this->verb !== 'status') {
            $out->writeln("Nothing to {$this->verb} for \"$service\" (no native command for it).");
        }
        if ($in->getOption('json')) {
            return $this->json($out, $this->verb, $ok, $ok ? self::PASS : self::FAIL, ['path' => $path, 'service' => $service, 'commands' => $results]);
        }
        return $ok ? self::PASS : self::FAIL;
    }
}
