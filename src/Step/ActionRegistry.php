<?php

declare(strict_types=1);

namespace Exponential\Installer\Step;

/** Built-in and plugin actions by name. */
final class ActionRegistry
{
    /** @var array<string,Action> */
    private array $actions = [];

    public function add(Action $action): void
    {
        $name = $action->name();
        if (!preg_match('/^[a-z][a-z0-9-]*(\.[a-z][a-z0-9-]*)+$/', $name)) {
            throw new \InvalidArgumentException("Invalid action name '$name'");
        }
        if (isset($this->actions[$name])) {
            throw new \InvalidArgumentException("Action '$name' is registered twice");
        }
        $this->actions[$name] = $action;
    }

    public function get(string $name): Action
    {
        return $this->actions[$name] ?? throw new \InvalidArgumentException("Unknown action '$name'");
    }

    public function has(string $name): bool
    {
        return isset($this->actions[$name]);
    }

    /** @return array<string,Action> */
    public function all(): array
    {
        ksort($this->actions);
        return $this->actions;
    }

    public static function builtin(): self
    {
        $r = new self();
        foreach ([
            new Action\PhpRequire(),
            new Action\PkgEnsure(),
            new Action\MariadbCluster(),
            new Action\ComposerCreateProject(),
            new Action\ExponentialInstall(),
            new Action\ExponentialConsole(),
            new Action\ExponentialSmarty(),
            new Action\ExponentialServe(),
            new Action\StackServe(),
            new Action\StackSwitch(),
            new Action\StackFailover(),
            new Action\CaddyServe(),
            new Action\IisServe(),
            new Action\CronTimer(),
            new Action\HttpCheck(),
            new Action\AdminLogin(),
            new Action\ComposerRequire(),
            new Action\HaproxyBackend(),
            new Action\FileWrite(),
            new Action\SystemdUnit(),
            new Action\FsMount(),
            new Action\NfsExport(),
            new Action\ExponentialBundle(),
            new Action\ServiceSystemd(),
            new Action\Xne(),
            new Action\SecretSave(),
        ] as $a) {
            $r->add($a);
        }
        return $r;
    }

    /** Plugin actions: classes named in exp-install-plugin.json files ("actions": ["Vendor\\Action"]). */
    public function loadPlugins(string $home): void
    {
        foreach (glob($home . '/plugins/*/exp-install-plugin.json') ?: [] as $file) {
            $meta = json_decode((string) file_get_contents($file), true);
            if (!is_array($meta)) {
                continue;
            }
            $autoload = dirname($file) . '/vendor/autoload.php';
            if (is_file($autoload)) {
                require_once $autoload;
            }
            foreach ((array) ($meta['actions'] ?? []) as $class) {
                if (is_string($class) && class_exists($class) && is_subclass_of($class, Action::class)) {
                    $action = new $class();
                    if (!str_contains($action->name(), '.') || in_array(explode('.', $action->name())[0], ['php', 'pkg', 'composer', 'exponential', 'cron', 'http', 'admin', 'file', 'service', 'xne', 'secret'], true)) {
                        throw new \InvalidArgumentException("Plugin action '{$action->name()}' must use its own vendor prefix");
                    }
                    $this->add($action);
                }
            }
        }
    }
}
