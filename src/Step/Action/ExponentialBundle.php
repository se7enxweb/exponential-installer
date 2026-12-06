<?php

declare(strict_types=1);

namespace Exponential\Installer\Step\Action;

use Exponential\Installer\Step\Check;
use Exponential\Installer\Step\Context;
use Exponential\Installer\Step\Outcome;
use Exponential\Installer\Step\StepFailed;
use Exponential\Installer\Telemetry\ErrorClass;

/**
 * The same deployment on every web node of a cluster: the first web node installs Exponential and writes its
 * installation as a join bundle onto the shared storage (mode write); every further web node unpacks it into the same
 * path (mode read). Code, settings and extensions are then identical on all nodes, as the kernel's guide for several
 * web nodes asks; caches, logs and the installer's own files of the first node stay out (each node keeps its own var/,
 * the DFS cluster keeps the shared files in step). The bundle holds the site's settings, so it is written 0600 on the
 * share, which only the cluster's private network can mount.
 */
final class ExponentialBundle extends BaseAction
{
    /** What stays out of the bundle: per-node caches and logs, the first node's installer state. */
    public const EXCLUDE = ['./var/cache', './var/*/cache', './var/log', './var/*/log', './var/exp-install', './var/exp-install.lock', './var/*/storage', './var/storage'];

    public function name(): string
    {
        return 'exponential.bundle';
    }

    public function schema(): array
    {
        return self::object([
            'path' => ['type' => 'string', 'minLength' => 1],
            'file' => ['type' => 'string', 'pattern' => '^/[A-Za-z0-9._/-]+\\.tar\\.gz$'],
            'mode' => ['enum' => ['write', 'read']],
            'wait' => ['type' => 'integer'],
        ], ['path', 'file', 'mode']);
    }

    public function describe(array $with): string
    {
        return $with['mode'] === 'write' ? "installation of {$with['path']} -> {$with['file']}" : "installation from {$with['file']} -> {$with['path']}";
    }

    /** @return list<string> the tar command that writes the bundle (pure) */
    public static function packArgv(string $path, string $file): array
    {
        $argv = ['tar', '-C', rtrim($path, '/')];
        foreach (self::EXCLUDE as $e) {
            $argv[] = '--exclude=' . $e;
        }
        return [...$argv, '-czf', $file, '.'];
    }

    public function check(array $with, Context $context): Check
    {
        $path = rtrim($with['path'], '/');
        if ($with['mode'] === 'write') {
            return is_file($with['file']) && filesize($with['file']) > 0 ? Check::done('the join bundle is on the shared storage') : Check::needed();
        }
        return ExponentialInstall::installed($path) ? Check::done("Exponential is in $path") : Check::needed();
    }

    public function apply(array $with, Context $context): Outcome
    {
        $path = rtrim($with['path'], '/');
        $file = (string) $with['file'];
        if ($with['mode'] === 'write') {
            if (!ExponentialInstall::installed($path)) {
                throw new StepFailed("No installation in $path to bundle", ErrorClass::INSTALL);
            }
            @mkdir(dirname($file), 0700, true);
            $tmp = $file . '.tmp';
            $old = umask(0077);
            try {
                $this->exec($context, self::packArgv($path, $tmp), ErrorClass::INSTALL, null, [], 1800);
            } finally {
                umask($old);
            }
            @chmod($tmp, 0600);
            if (!@rename($tmp, $file)) {
                throw new StepFailed("Cannot move the bundle to $file", ErrorClass::PERMISSION);
            }
            return new Outcome('join bundle ' . $file . ' (' . round((int) filesize($file) / 1048576, 1) . ' MB)', ['file' => $file]);
        }
        // read: the first web node wrote it in the phase before this node's run
        $wait = (int) ($with['wait'] ?? 600);
        for ($i = 0; $i < $wait && !is_file($file); $i++) {
            \Exponential\Installer\Support\Heartbeat::sleep(1.0);
            clearstatcache(true, $file);
        }
        if (!is_file($file)) {
            throw new StepFailed("No join bundle at $file (the first web node writes it)", ErrorClass::INSTALL);
        }
        $created = !is_dir($path);
        if (!$created && count((array) scandir($path)) > 2) {
            throw new StepFailed("$path is not empty: the installation of the first web node goes there", ErrorClass::INSTALL);
        }
        @mkdir($path, 0755, true);
        $undo = ['path' => $path, 'created' => $created];
        try {
            $this->exec($context, ['tar', '-C', $path, '-xzf', $file], ErrorClass::INSTALL, null, [], 1800);
        } catch (StepFailed $e) {
            $this->undo($undo, $context);
            throw $e;
        }
        foreach (['var/cache', 'var/log', 'var/exp-install'] as $d) {
            @mkdir("$path/$d", $d === 'var/exp-install' ? 0700 : 0775, true);
        }
        return new Outcome("the first web node's installation unpacked into $path", $undo);
    }

    public function undo(array $undo, Context $context): void
    {
        if (isset($undo['file'])) {
            @unlink((string) $undo['file']);
            return;
        }
        // the unpacked installation: the folder is removed only when this step made it
        $path = (string) $undo['path'];
        if (!empty($undo['created']) && $path !== '' && $path !== '/' && is_dir($path)) {
            $context->runner->run(['rm', '-rf', '--one-file-system', $path], null, [], null, 600);
        } elseif ($path !== '' && is_dir($path)) {
            foreach ((array) scandir($path) as $f) {
                if ($f !== '.' && $f !== '..') {
                    $context->runner->run(['rm', '-rf', '--one-file-system', "$path/$f"], null, [], null, 600);
                }
            }
        }
    }
}
