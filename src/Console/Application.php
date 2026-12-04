<?php

declare(strict_types=1);

namespace Exponential\Installer\Console;

use Exponential\Installer\Console\Command;
use Exponential\Installer\Kernel;
use Exponential\Installer\Version;
use Symfony\Component\Console\Application as SymfonyApplication;

final class Application extends SymfonyApplication
{
    public function __construct(?Kernel $kernel = null)
    {
        parent::__construct('Exponential Installer (exp-install)', Version::VERSION);
        $kernel ??= new Kernel();
        $commands = [
            new Command\InstallCommand($kernel),
            new Command\PlanCommand($kernel),
            new Command\ApplyCommand($kernel),
            new Command\DoctorCommand($kernel),
            new Command\RecipeCommand($kernel),
            new Command\ShortcutCommand($kernel, 'site', ['verb' => 'add', 'recipe' => 'site-add', 'param' => 'host', 'description' => 'site add <host>: a site (siteaccess, vhost, database) in an existing installation']),
            new Command\ShortcutCommand($kernel, 'node', ['verb' => 'add', 'recipe' => 'node-{value}', 'param' => 'role', 'description' => 'node add <role>: prepare this machine as web, db or cache node']),
            new Command\ShortcutCommand($kernel, 'cluster', ['verb' => 'join', 'recipe' => 'cluster-join', 'param' => 'token_file', 'description' => 'cluster join <token-file>: join a cluster (DFS, database, HAProxy backend, PgBouncer)']),
            new Command\ChannelCommand($kernel),
            new Command\UpgradeCommand($kernel),
            new Command\RollbackCommand($kernel),
            new Command\SelfUpdateCommand($kernel),
            new Command\TelemetryCommand($kernel),
            new Command\DemoCommand($kernel),
        ];
        foreach ($commands as $c) {
            if (method_exists($this, 'addCommand')) {
                $this->addCommand($c);
            } else {
                $this->add($c);
            }
        }
        $this->setDefaultCommand('install');
    }
}
