<?php

declare(strict_types=1);

namespace Exponential\Installer\Plan;

use Exponential\Installer\Host\Facts;
use Exponential\Installer\Manifest\ExponentialVersions;

/**
 * Every answer is checked before the first change, whatever path produced it (quickstart, custom questions, a recipe,
 * --set): the folder, the port, the database, the version and its PHP range. Each problem is one plain sentence
 * that says what to do. Problems stop the run before anything changes; notes are shown and the run goes on.
 *
 * The probes (is a port taken, does a database answer) are closures, so the rules are tested without a network.
 */
final class InputValidator
{
    /** @var \Closure(int):bool */
    private \Closure $portInUse;
    /** @var \Closure(array<string,mixed>):string */
    private \Closure $dbProbe;

    public function __construct(?\Closure $portInUse = null, ?\Closure $dbProbe = null)
    {
        $this->portInUse = $portInUse ?? static function (int $port): bool {
            foreach (['127.0.0.1', '::1'] as $host) {
                $fp = @fsockopen($host, $port, $errno, $errstr, 0.5);
                if ($fp) {
                    fclose($fp);
                    return true;
                }
            }
            return false;
        };
        $this->dbProbe = $dbProbe ?? self::defaultDbProbe(...);
    }

    /**
     * @param array<string,mixed> $p the plan's parameters
     * @param list<string>|null $versions the versions on offer (null: unknown, offline)
     * @return array{problems:list<string>,notes:list<string>}
     */
    public function validate(array $p, Facts $facts, ?array $versions = null): array
    {
        $problems = [];
        $notes = [];
        $path = (string) ($p['path'] ?? '');
        $installed = $path !== '' && (is_file("$path/var/exp-install.done") || is_file("$path/var/exp-install/report.json"));

        // the folder: free, or our own earlier install (a rerun continues it), and creatable
        if ($path !== '') {
            if (is_file($path)) {
                $problems[] = "The install folder $path is a file. Choose another --path.";
            } elseif (is_dir($path) && !$installed && !is_file("$path/composer.json") && (new \FilesystemIterator($path))->valid()) {
                $problems[] = "The install folder $path exists and is not empty. Choose another --path, or an empty folder.";
            } else {
                $parent = $path;
                while (!is_dir($parent) && dirname($parent) !== $parent) {
                    $parent = dirname($parent);
                }
                if (!is_writable($parent)) {
                    $problems[] = "Cannot create $path: $parent is not writable for this user. Choose another --path, or run as its owner.";
                }
            }
        }

        // the port: only when the site is served on a port of this machine
        $port = (int) ($p['port'] ?? 0);
        if (($p['domain'] ?? '') === '' && $port > 0) {
            if ($port < 1 || $port > 65535) {
                $problems[] = "Port $port is not a port number.";
            } elseif (!$installed && ($this->portInUse)($port)) {
                $problems[] = "Port $port is already in use on this machine. Choose another with --port=<port>.";
            } elseif ($port < 1024 && !$facts->get('root')) {
                $problems[] = "Port $port needs root. Choose a port above 1023 with --port=<port>.";
            }
        }

        // the version: on offer, and the PHP in its proven range
        $version = (string) ($p['version'] ?? '');
        if ($version !== '' && $versions !== null && !str_starts_with($version, 'dev-') && !in_array(ltrim($version, 'v'), $versions, true)) {
            $problems[] = "Exponential $version is not offered. exp-install versions lists them: " . implode(', ', array_slice($versions, 0, 8)) . (count($versions) > 8 ? ' ...' : '') . '.';
        }
        $php = (string) $facts->get('php_version');
        if ($version !== '' && $php !== '') {
            $s = ExponentialVersions::support($version);
            if (version_compare(implode('.', array_slice(explode('.', $php), 0, 2)), $s['php_min'], '<')) {
                $problems[] = "Exponential $version needs PHP {$s['php_min']} or newer; this is PHP $php.";
            } elseif (!ExponentialVersions::phpSupported($version, $php)) {
                $notes[] = "PHP $php is newer than the PHP Exponential $version was proven with ({$s['php_min']} to {$s['php_max']}); it may work.";
            }
        }

        // the database: SQLite where the version has it; a server must answer before anything is installed
        $db = (string) ($p['database'] ?? 'sqlite');
        if ($db === 'sqlite' && $version !== '' && preg_match('/^v?6\.0\.0$/', $version)) {
            $problems[] = 'Exponential 6.0.0 has no SQLite (it arrived with 6.0.1). Use --db=mysql or --db=pgsql with a running server, or --version=6.0.1 or newer.';
        } elseif ($db === 'sqlite' && !$facts->hasExtension('sqlite3') && !$facts->hasExtension('pdo_sqlite')) {
            $problems[] = 'This PHP has no SQLite extension. Install it (php-sqlite3), or use --db=mysql or --db=pgsql.';
        } elseif (in_array($db, ['mysql', 'pgsql'], true)) {
            $why = ($this->dbProbe)($p);
            if ($why !== '') {
                $problems[] = $why;
            }
        } elseif (!in_array($db, ['sqlite', 'mysql', 'pgsql'], true)) {
            $problems[] = "Unknown database \"$db\": sqlite, mysql or pgsql.";
        }

        // the domain: a name, without a scheme or a path
        $domain = (string) ($p['domain'] ?? '');
        if ($domain !== '' && !preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i', $domain)) {
            $problems[] = "\"$domain\" is not a domain name (example.com, without http:// or a path).";
        }
        return ['problems' => $problems, 'notes' => $notes];
    }

    /** '' when the database server answers with the given user, else what to do. @param array<string,mixed> $p */
    public static function defaultDbProbe(array $p): string
    {
        $host = (string) (($p['db_host'] ?? '') ?: 'localhost');
        $user = (string) ($p['db_user'] ?? '');
        $pass = (string) ($p['db_password'] ?? '');
        if (($p['database'] ?? '') === 'mysql') {
            if (!class_exists(\mysqli::class)) {
                return 'This PHP has no mysqli extension, needed for MySQL/MariaDB. Install it (php-mysql), or use --db=sqlite.';
            }
            mysqli_report(MYSQLI_REPORT_OFF);
            $socket = \Exponential\Installer\Step\Action\ExponentialInstall::mysqlSocket($p);
            $db = @new \mysqli($host, $user, $pass, '', 0, $socket ?: null);
            if ($db->connect_errno) {
                return "MySQL/MariaDB on $host does not accept " . ($user !== '' ? "the user $user" : 'the default user') . ': ' . $db->connect_error
                    . '. Give a user that may create databases: --set=db_user=... --set=db_password=... (or EXP_INSTALL_DB_PASSWORD).';
            }
            $db->close();
            return '';
        }
        if (!function_exists('pg_connect')) {
            return 'This PHP has no pgsql extension, needed for PostgreSQL. Install it (php-pgsql), or use --db=sqlite.';
        }
        $conn = @pg_connect(sprintf("host=%s user=%s password=%s dbname=postgres connect_timeout=5", $host, $user !== '' ? $user : 'postgres', $pass));
        if ($conn === false) {
            return "PostgreSQL on $host does not accept " . ($user !== '' ? "the user $user" : 'the user postgres') . '. Give a user that may create databases: --set=db_user=... --set=db_password=...';
        }
        pg_close($conn);
        return '';
    }
}
