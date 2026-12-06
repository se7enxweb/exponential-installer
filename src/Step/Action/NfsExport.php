<?php

declare(strict_types=1);

namespace Exponential\Installer\Step\Action;

use Exponential\Installer\Step\Check;
use Exponential\Installer\Step\Context;
use Exponential\Installer\Step\Outcome;
use Exponential\Installer\Step\StepFailed;
use Exponential\Installer\Telemetry\ErrorClass;

/**
 * A folder exported over NFS to the cluster's private network only, in a file of the installer's own in
 * /etc/exports.d (never an edit of /etc/exports). Every client user is mapped to one owner (all_squash, anonuid and
 * anongid): the web nodes write as that owner whatever user their PHP runs as, and a client's root has no root
 * rights on the share. Undo removes the file and re-exports; the folder and its files stay (they are the site's data).
 *
 * server: kernel (the default, the kernel's NFS server) or ganesha (NFS-Ganesha in user space, NFSv4 only, for hosts
 * where the kernel's server cannot run, such as a container: its configuration file is the installer's, the old one
 * kept for undo).
 */
final class NfsExport extends BaseAction
{
    public const DIR = '/etc/exports.d';

    public function name(): string
    {
        return 'nfs.export';
    }

    public function schema(): array
    {
        return self::object([
            'path' => ['type' => 'string', 'pattern' => '^/[A-Za-z0-9._/-]+$'],
            'network' => ['type' => 'string', 'pattern' => '^(\d{1,3}\.){3}\d{1,3}/\d{1,2}$'],
            'uid' => ['type' => 'string', 'pattern' => '^[0-9]{1,10}$'],
            'server' => ['enum' => ['kernel', 'ganesha']],
        ], ['path', 'network']);
    }

    public function describe(array $with): string
    {
        return "NFS export {$with['path']} to {$with['network']}";
    }

    public static function file(string $path): string
    {
        return self::DIR . '/exp-install-' . trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($path)), '-') . '.exports';
    }

    /** The exports line (pure). */
    public static function line(array $with): string
    {
        $uid = (string) ($with['uid'] ?? '65534');
        return "# written by exp-install (nfs.export); removed by its undo\n"
            . "{$with['path']} {$with['network']}(rw,sync,no_subtree_check,all_squash,anonuid=$uid,anongid=$uid,fsid=" . self::fsid($with['path']) . ")\n";
    }

    /**
     * A fixed fsid per path (never 0, the NFSv4 root): the export does not depend on the server reading its disk's
     * UUID, which it cannot in a container, and the file handles stay the same when the disk is replaced.
     */
    public static function fsid(string $path): int
    {
        return (crc32($path) % 2147483646) + 1;
    }

    public const GANESHA_CONF = '/etc/ganesha/ganesha.conf';

    /**
     * NFS-Ganesha's configuration (pure): the one export, NFSv4 over TCP, to the network only, every client mapped to
     * one owner. That owner is root (uid 0) by default here: Ganesha's VFS layer works with file handles, which Linux
     * opens only with the capability a process loses once it acts as another user, so a share squashed to nobody
     * answers "Remote I/O error" for every folder a client made. The private network is the boundary.
     */
    public static function ganesha(array $with): string
    {
        $uid = (string) ($with['uid'] ?? '0');
        return "# written by exp-install (nfs.export, server ganesha); the old file is put back by its undo\n"
            . "NFS_CORE_PARAM {\n    Protocols = 4;\n}\nNFSv4 {\n    Graceless = true;\n}\n"
            . "EXPORT {\n    Export_Id = " . (self::fsid($with['path']) % 65000 + 1) . ";\n    Path = \"{$with['path']}\";\n    Pseudo = \"{$with['path']}\";\n"
            . "    Access_Type = None;\n    Squash = All_Squash;\n    Anonymous_Uid = $uid;\n    Anonymous_Gid = $uid;\n    SecType = sys;\n    Protocols = 4;\n    Transports = TCP;\n"
            . "    CLIENT {\n        Clients = {$with['network']};\n        Access_Type = RW;\n    }\n    FSAL {\n        Name = VFS;\n    }\n}\n";
    }

    public function check(array $with, Context $context): Check
    {
        if (($with['server'] ?? 'kernel') === 'ganesha') {
            if (!is_file(self::GANESHA_CONF) || file_get_contents(self::GANESHA_CONF) !== self::ganesha($with)) {
                return Check::needed();
            }
            return $context->runner->run(['systemctl', 'is-active', '--quiet', 'nfs-ganesha'], null, [], null, 30)->ok()
                ? Check::done("{$with['path']} is exported to {$with['network']} (NFS-Ganesha)") : Check::needed('NFS-Ganesha is not running');
        }
        $file = self::file($with['path']);
        if (!is_file($file) || file_get_contents($file) !== self::line($with)) {
            return Check::needed();
        }
        $r = $context->runner->run(['exportfs', '-s'], null, [], null, 30);
        return $r->ok() && preg_match('#^' . preg_quote($with['path'], '#') . '\s+' . preg_quote($with['network'], '#') . '\(#m', $r->out)
            ? Check::done("{$with['path']} is exported to {$with['network']}") : Check::needed('not exported yet');
    }

    public function apply(array $with, Context $context): Outcome
    {
        $uid = (int) ($with['uid'] ?? (($with['server'] ?? 'kernel') === 'ganesha' ? '0' : '65534'));
        $created = !is_dir($with['path']);
        // the folders above stay searchable (0755): NFSv4 walks them as the squashed client
        if ($created && !is_dir(dirname($with['path'])) && !@mkdir(dirname($with['path']), 0755, true)) {
            throw new StepFailed('Cannot create ' . dirname($with['path']), ErrorClass::PERMISSION);
        }
        if ($created && !@mkdir($with['path'], 0770)) {
            throw new StepFailed("Cannot create {$with['path']}", ErrorClass::PERMISSION);
        }
        // the squashed owner owns the share, so every node may write; nobody else on this machine may
        @chown($with['path'], $uid);
        @chgrp($with['path'], $uid);
        @chmod($with['path'], 0770);
        if (($with['server'] ?? 'kernel') === 'ganesha') {
            $old = is_file(self::GANESHA_CONF) ? (string) file_get_contents(self::GANESHA_CONF) : null;
            @mkdir(dirname(self::GANESHA_CONF), 0755, true);
            if (@file_put_contents(self::GANESHA_CONF, self::ganesha($with)) === false) {
                throw new StepFailed('Cannot write ' . self::GANESHA_CONF, ErrorClass::PERMISSION);
            }
            $undo = ['file' => self::GANESHA_CONF, 'old' => $old, 'server' => 'ganesha'];
            try {
                $this->exec($context, ['systemctl', 'enable', 'nfs-ganesha'], ErrorClass::SYSTEMD);
                $this->exec($context, ['systemctl', 'restart', 'nfs-ganesha'], ErrorClass::SYSTEMD);
            } catch (StepFailed $e) {
                $this->undo($undo, $context);
                throw $e;
            }
            return new Outcome("{$with['path']} exported to {$with['network']} (NFS-Ganesha)", $undo);
        }
        $file = self::file($with['path']);
        $old = is_file($file) ? (string) file_get_contents($file) : null;
        @mkdir(self::DIR, 0755, true);
        if (@file_put_contents($file, self::line($with)) === false) {
            throw new StepFailed("Cannot write $file", ErrorClass::PERMISSION);
        }
        $undo = ['file' => $file, 'old' => $old];
        $unit = self::serverUnit($context);
        try {
            $this->exec($context, ['systemctl', 'enable', '--now', $unit], ErrorClass::SYSTEMD);
            $this->exec($context, ['exportfs', '-ra'], ErrorClass::SYSTEMD);
        } catch (StepFailed $e) {
            $this->undo($undo, $context);
            throw $e;
        }
        return new Outcome("{$with['path']} exported to {$with['network']} ($unit)", $undo);
    }

    /** The NFS server's unit: nfs-server everywhere (on Debian and Ubuntu nfs-kernel-server is only its alias, which systemctl will not enable). */
    public static function serverUnit(Context $context): string
    {
        return 'nfs-server';
    }

    public function undo(array $undo, Context $context): void
    {
        if ($undo['old'] === null) {
            @unlink((string) $undo['file']);
        } else {
            file_put_contents((string) $undo['file'], (string) $undo['old']);
        }
        if (($undo['server'] ?? 'kernel') === 'ganesha') {
            $context->runner->run(['systemctl', $undo['old'] === null ? 'stop' : 'restart', 'nfs-ganesha'], null, [], null, 120);
            return;
        }
        $context->runner->run(['exportfs', '-ra'], null, [], null, 60);
    }
}
