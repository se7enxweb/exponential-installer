<?php

declare(strict_types=1);

namespace Exponential\Installer\Console\Command;

use Exponential\Installer\Console\BaseCommand;
use Exponential\Installer\Plan\Plan;
use Exponential\Installer\Plan\PlannedStep;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * A recorded-style run of the interface with made-up steps and output: nothing is checked, installed or sent.
 * For the landing page's terminal demo and screenshots (asciinema rec -c "exp-install demo").
 */
final class DemoCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this->setName('demo')->setDescription('Show the interface with a simulated quickstart (changes nothing)')->setHidden(true);
        $this->commonOptions();
    }

    protected function execute(InputInterface $in, OutputInterface $out): int
    {
        $ui = $this->ui($in, $out);
        $ui->start('Exponential Installer');
        $ui->facts($this->kernel->facts());
        $mode = $ui->interactive() ? $ui->chooseMode(5) : 'quickstart';
        $script = [
            ['php', 'PHP 8.1+ with the extensions Exponential needs', 'skip', 0.0, ['PHP 8.4.15 has everything']],
            ['code', 'Get Exponential', 'ok', 6.2, ['downloading the Exponential bundle', 'sha256 3fec6585ee... ok', 'unpacking 41 812 files']],
            ['install', 'Install the site (exp:install)', 'ok', 57.5, ['[kickstart] Creating the database exponential.db', '[kickstart] Importing the package sevenx_multisite', '[kickstart] Installing content objects 291/291', '[kickstart] Kickstart setup complete']],
            ['smarty', 'Smarty templates on', 'skip', 0.0, ['Smarty is built into this kernel']],
            ['serve', 'Serve the site', 'ok', 2.1, ['Exponential Velocity started (qbix, 4 workers)', 'http://localhost:8087/ answers']],
            ['cron', 'Cronjobs', 'ok', 0.4, ['exp-cron-1a2b3c4d.timer enabled']],
            ['front-page', 'Front page answers', 'ok', 0.2, ['200 in 41 ms']],
            ['login', 'Administrator login works', 'ok', 0.3, ['logged in (302)']],
        ];
        $steps = array_map(fn ($s) => new PlannedStep($s[0], 'demo.step', $s[1], [], 'quickstart'), $script);
        $ui->showPlan(new Plan($mode === 'quickstart' ? 'quickstart' : $mode, $steps, []));
        foreach ($script as $i => [$id, $title, $state, $seconds, $lines]) {
            $ui->stepStarted($steps[$i], $i, count($steps));
            foreach ($lines as $line) {
                $ui->line($line);
                usleep(in_array('--reduced-motion', $_SERVER['argv'] ?? [], true) ? 50000 : 260000);
            }
            $ui->stepFinished($steps[$i], $state, '', $seconds);
        }
        $ui->summary(true, [
            'Site' => 'http://localhost:8087/site/',
            'Admin login' => 'http://localhost:8087/admin/user/login',
            'User' => 'admin',
            'Password' => 'demo-demo-demo-demo-demo  (shown once; saved 0600)',
            'Served by' => 'Exponential Velocity',
            'Time' => '66.7 s',
        ]);
        if ($ui->interactive()) {
            $ui->confirm('Share anonymous install results?', false);
        }
        $ui->finish();
        return self::PASS;
    }
}
