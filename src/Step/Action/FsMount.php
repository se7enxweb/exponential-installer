<?php

declare(strict_types=1);

namespace Exponential\Installer\Step\Action;

use Exponential\Installer\Step\Check;
use Exponential\Installer\Step\Context;
use Exponential\Installer\Step\Outcome;

/**
 * A network file system mounted as a systemd mount unit of the installer's own (never a line in /etc/fstab), so it is
 * mounted at boot after the network, and undo unmounts it and removes the unit. A cluster's web nodes mount the
 * storage node's NFS export this way (the kernel's DFS cluster keeps its files there).
 */
final class FsMount extends SystemdUnit
{
    public function name(): string
    {
        return 'fs.mount';
    }

    public function schema(): array
    {
        return self::object([
            'source' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9.:\\[\\]-]+:/[A-Za-z0-9._/-]*$'],
            'target' => ['type' => 'string', 'pattern' => '^/[A-Za-z0-9._/-]+$'],
            'type' => ['enum' => ['nfs', 'nfs4']],
            'options' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_=,.-]*$'],
            'after' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9@._ \\\\-]*$'],
        ], ['source', 'target']);
    }

    public function describe(array $with): string
    {
        return "mount {$with['source']} on {$with['target']}";
    }

    public static function unitName(string $target): string
    {
        return self::escapePath($target) . '.mount';
    }

    /** The mount unit (pure). */
    public static function unit(array $with): string
    {
        $after = trim('network-online.target ' . ($with['after'] ?? ''));
        return "# written by exp-install (fs.mount); removed by its undo\n[Unit]\nDescription=Shared storage {$with['source']} (exp-install)\n"
            . "Wants=network-online.target\nAfter=$after\n\n[Mount]\nWhat={$with['source']}\nWhere={$with['target']}\nType=" . ($with['type'] ?? 'nfs4') . "\n"
            . 'Options=' . (($with['options'] ?? '') !== '' ? $with['options'] : 'rw,hard,_netdev,noatime') . "\nTimeoutSec=60\n\n[Install]\nWantedBy=remote-fs.target\n";
    }

    public function check(array $with, Context $context): Check
    {
        return parent::check(['name' => self::unitName($with['target']), 'content' => self::unit($with)], $context);
    }

    public function apply(array $with, Context $context): Outcome
    {
        if (!is_dir($with['target'])) {
            @mkdir($with['target'], 0755, true);
        }
        $out = $this->install(self::unitName($with['target']), self::unit($with), $context);
        return new Outcome("{$with['source']} mounted on {$with['target']}", $out->undo);
    }
}
