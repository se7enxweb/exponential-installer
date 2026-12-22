<?php

declare(strict_types=1);

namespace Exponential\Installer\Step\Action;

use Exponential\Installer\Step\Check;
use Exponential\Installer\Step\Context;
use Exponential\Installer\Step\Outcome;
use Exponential\Installer\Step\StepFailed;
use Exponential\Installer\Telemetry\ErrorClass;

/**
 * The kernel's own unattended install: `console exp:install --apply` (6.0.15 and later), which builds the
 * kickstart configuration from options and runs the kickstarter in the same process. The generated administrator
 * password is read from var/log/initial-admin-password, which the kernel writes owner-only.
 */
final class ExponentialInstall extends BaseAction
{
    public function name(): string
    {
        return 'exponential.install';
    }

    public function schema(): array
    {
        $s = ['type' => 'string'];
        return self::object([
            'path' => $s, 'url' => $s, 'db' => $s, 'db_host' => $s, 'db_socket' => $s, 'db_name' => $s, 'db_user' => $s, 'db_password' => $s,
            'package' => $s, 'title' => $s, 'email' => $s, 'language' => $s, 'password' => $s,
            'access' => ['enum' => ['path', 'port', 'host']], 'host' => $s, 'admin_host' => $s, 'port' => $s, 'admin_port' => $s,
            'crontab' => ['type' => 'boolean'],
        ], ['path', 'url']);
    }

    public function describe(array $with): string
    {
        return 'Exponential install (' . ($with['db'] ?? 'sqlite') . ', ' . ($with['package'] ?? 'sevenx_multisite') . ") at {$with['url']}";
    }

    public static function installed(string $path): bool
    {
        return is_file("$path/settings/override/site.ini.append.php") && (is_file("$path/var/log/initial-admin-password") || is_file("$path/var/exp-install.done"));
    }

    public function check(array $with, Context $context): Check
    {
        $path = rtrim($with['path'], '/');
        if (self::installed($path)) {
            $pwFile = "$path/var/log/initial-admin-password";
            $password = is_file($pwFile) && preg_match('/^Password: (.+)$/m', (string) file_get_contents($pwFile), $m) ? rtrim($m[1]) : '';
            $url = rtrim($with['url'], '/');
            // a rerun: later steps still log in with the password, but it was shown once already, so the summary
            // names only its file (password_shown)
            return Check::done('Exponential is installed in ' . $path, self::exports($url, $pwFile) + ['password_shown' => '1'], $password !== '' ? ['admin_password' => $password] : []);
        }
        return Check::needed();
    }

    /** @return list<string> */
    public static function arguments(array $with, bool $root): array
    {
        $args = ['exp:install', '--apply'];
        $map = ['url' => 'url', 'db' => 'db', 'db_host' => 'db-host', 'db_name' => 'db-name', 'db_user' => 'db-user', 'package' => 'package',
                'title' => 'title', 'email' => 'email', 'language' => 'language', 'access' => 'access', 'host' => 'host',
                'admin_host' => 'admin-host', 'port' => 'port', 'admin_port' => 'admin-port'];
        foreach ($map as $key => $opt) {
            if (isset($with[$key]) && $with[$key] !== '') {
                $args[] = "--$opt=" . $with[$key];
            }
        }
        $args[] = empty($with['password']) ? '--random-password' : '--password=' . $with['password'];
        if (isset($with['crontab']) && $with['crontab'] === false) {
            $args[] = '--no-crontab';
        }
        if ($root) {
            $args[] = '--allow-root-user';
        }
        return $args;
    }

    /** The kernel's own FAIL lines of an install that finished, e.g. its migration run. */
    public static function kernelWarning(string $out): string
    {
        preg_match_all('/^\s*([A-Z][A-Za-z ]+): FAIL\b[^|\n]*/m', $out, $m);
        return implode('; ', array_map('trim', $m[0]));
    }

    public function apply(array $with, Context $context): Outcome
    {
        $path = rtrim($with['path'], '/');
        $console = self::console($path);
        $this->rootQuiet($path, $context);
        if (!is_file("$path/bin/php/install.php")) {
            // before 6.0.15: the setup wizard with a generated kickstart.ini
            return $this->wizardInstall($with, $path, $context);
        }
        // install.exponential.earth counts this run once, as one of the Exponential Installer's (or not at all)
        $env = \Exponential\Installer\Telemetry\Settings::load()->kernelEnv(array_map('strval', getenv()), (bool) ($context->vars['unattended'] ?? false));
        if (!empty($with['db_password'])) {
            $env['EXP_INSTALL_DB_PASSWORD'] = $with['db_password'];
            $context->journal->secret($with['db_password']);
        }
        if (!empty($with['password'])) {
            $context->journal->secret($with['password']);
        }
        $since = time() - 1;
        $tablesBefore = self::mysqlTables($with);
        $argv = [...$context->phpHeavy(), $console, ...self::arguments($with, (bool) $context->facts->get('root'))];
        if (!isset($with['crontab']) || $with['crontab'] !== false) {
            // the kernel adds a crontab line for this folder; uninstall removes the lines that name it
            $context->journal->log('created', ['kind' => 'crontab', 'match' => $path]);
        }
        $context->journal->log('exec', ['argv' => $argv, 'cwd' => $path]);
        $result = $context->runner->run($argv, $path, $env, fn (string $l) => $context->line($l), 1800);
        $context->journal->log('exec.done', ['exit' => $result->exit, 'seconds' => round($result->seconds, 3), 'tail' => $result->tail(4)]);
        $warning = '';
        if (!$result->ok()) {
            // the kernel ends with exit 1 when a follow-up (such as its migration run) failed after the site was
            // installed; the health checks after this step decide whether the site works
            if (!str_contains($result->out, 'Exponential is installed')) {
                throw new StepFailed('exp:install ended with exit ' . $result->exit . ":\n" . $result->tail(), ErrorClass::INSTALL);
            }
            $warning = self::kernelWarning($result->out);
        }
        $password = (string) ($with['password'] ?? '');
        $pwFile = "$path/var/log/initial-admin-password";
        clearstatcache();
        if ($password === '' && is_file($pwFile) && preg_match('/^Password: (.+)$/m', (string) file_get_contents($pwFile), $m)) {
            $password = rtrim($m[1]);
        }
        if ($password === '' && preg_match('/password[^:\n]*:\s*(\S{10,})/i', $result->out, $m)) {
            $password = $m[1];
        }
        if ($password === '') {
            throw new StepFailed('The install finished but no administrator password was recorded', ErrorClass::INSTALL);
        }
        @file_put_contents("$path/var/exp-install.done", gmdate('c') . "\n");
        $url = rtrim($with['url'], '/');
        // a database server of its own (a cluster's): undo drops exactly the tables this install made, so a rolled-back
        // install leaves the database as it found it (the kernel's own --db-action=remove only knows its schema)
        $made = $tablesBefore === null ? [] : array_values(array_diff(self::mysqlTables($with) ?? [], $tablesBefore));
        $undo = $made === [] ? null : ['mysql' => ['host' => (string) $with['db_host'], 'name' => (string) (($with['db_name'] ?? '') ?: 'exponential'), 'user' => (string) ($with['db_user'] ?? '')], 'tables' => $made];
        return new Outcome('installed at ' . $url . ($context->memoryNote() !== '' ? ' (' . $context->memoryNote() . ')' : '') . ($warning !== '' ? " (the kernel reported: $warning)" : ''), $undo, self::exports($url, $pwFile), ['admin_password' => $password]);
    }

    /**
     * The tables of the install's MySQL/MariaDB database on another host (a cluster's database node), or null when it
     * is not such an install or cannot be read. A local database is left to uninstall (it drops what it created).
     *
     * @return list<string>|null
     */
    public static function mysqlTables(array $with): ?array
    {
        if (($with['db'] ?? '') !== 'mysql' || in_array((string) ($with['db_host'] ?? 'localhost'), ['', 'localhost', '127.0.0.1'], true) || !class_exists(\mysqli::class)) {
            return null;
        }
        $db = self::mysqlConnect((string) $with['db_host'], (string) ($with['db_user'] ?? ''), (string) ($with['db_password'] ?? ''), (string) (($with['db_name'] ?? '') ?: 'exponential'));
        if ($db === null) {
            return null;
        }
        $out = [];
        $r = $db->query('SHOW TABLES');
        while ($r instanceof \mysqli_result && ($row = $r->fetch_row())) {
            $out[] = (string) $row[0];
        }
        $db->close();
        return $out;
    }

    private static function mysqlConnect(string $host, string $user, string $password, string $name): ?\mysqli
    {
        mysqli_report(MYSQLI_REPORT_OFF);
        $db = @new \mysqli($host, $user, $password, $name);
        return $db->connect_errno ? null : $db;
    }

    /** Drops the tables the install made; the password comes from the environment of the rollback (never stored). */
    public function undo(array $undo, Context $context): void
    {
        $m = (array) ($undo['mysql'] ?? []);
        $password = (string) (getenv('EXP_SECRET_DB_PASSWORD') ?: getenv('EXP_INSTALL_DB_PASSWORD') ?: '');
        $db = self::mysqlConnect((string) ($m['host'] ?? ''), (string) ($m['user'] ?? ''), $password, (string) ($m['name'] ?? ''));
        if ($db === null) {
            throw new StepFailed('Cannot reach the database ' . ($m['name'] ?? '') . ' on ' . ($m['host'] ?? '') . ' to drop the install\'s tables (EXP_SECRET_DB_PASSWORD or EXP_INSTALL_DB_PASSWORD)', ErrorClass::DATABASE);
        }
        $db->query('SET FOREIGN_KEY_CHECKS=0');
        foreach ((array) ($undo['tables'] ?? []) as $t) {
            if (preg_match('/^[A-Za-z0-9_$]{1,64}$/', (string) $t)) {
                $db->query('DROP TABLE IF EXISTS `' . $t . '`');
            }
        }
        $db->close();
    }

    /** Site packages of the 6.0 package server before 6.0.15 (sevenx_multisite arrived with 6.0.15). */
    public const WIZARD_PACKAGES = ['sevenx_multisite' => 'sevenx_site'];

    /** @return array<string,array<string,string|array<string,string>>> the kickstart.ini blocks */
    public static function kickstartBlocks(array $with, string $password, string $url): array
    {
        $db = $with['db'] ?? 'sqlite';
        $type = ['sqlite' => 'sqlite3', 'mysql' => 'mysqli', 'pgsql' => 'postgresql'][$db] ?? 'sqlite3';
        $dbName = $db === 'sqlite' ? 'exponential.db' : (string) (($with['db_name'] ?? '') ?: 'exponential');
        $package = (string) (($with['package'] ?? '') ?: 'sevenx_site');
        return [
            'email_settings' => ['Type' => 'mta'],
            'database_choice' => ['Type' => $type],
            'database_init' => ['Server' => (string) ($with['db_host'] ?? 'localhost'), 'Port' => '', 'Database' => $dbName,
                                'User' => (string) ($with['db_user'] ?? ''), 'Password' => (string) ($with['db_password'] ?? ''), 'Socket' => $db === 'mysql' ? self::mysqlSocket($with) : ''],
            'language_options' => ['Primary' => (string) (($with['language'] ?? '') ?: 'eng-US'), 'Languages' => []],
            'site_types' => ['Site_package' => self::WIZARD_PACKAGES[$package] ?? $package],
            'site_access' => ['Access' => 'url'],
            'site_details' => ['Title' => (string) (($with['title'] ?? '') ?: 'Exponential'), 'URL' => $url, 'Access' => 'site', 'AdminAccess' => 'admin',
                               'Database' => $dbName, 'DatabaseAction' => 'remove'],
            'site_admin' => ['FirstName' => 'Administrator', 'LastName' => 'User', 'Email' => (string) (($with['email'] ?? '') ?: 'nospam@exponential.earth'), 'Password' => $password],
            'security' => [],
            'registration' => ['Comments' => '', 'Send' => 'false'],
        ];
    }

    /**
     * Exponential before 6.0.15: kickstart.ini (0600, removed afterwards: it holds the password), PHP's own server on
     * the site's port (it stays as the site's server; exp:velocity arrived with 6.0.15), then the setup wizard walked
     * over HTTP. The password is saved like exp:install does, in var/log/initial-admin-password (0600).
     */
    private function wizardInstall(array $with, string $path, Context $context): Outcome
    {
        if (($with['db'] ?? 'sqlite') === 'sqlite' && !is_file("$path/lib/ezdb/classes/ezsqlite3db.php")) {
            // 6.0.0 has no SQLite driver (it arrived with 6.0.1); its wizard would fall back to MySQL without a user
            throw new StepFailed('This Exponential version has no SQLite support (it arrived with 6.0.1)', ErrorClass::INSTALL,
                'Use --db=mysql or --db=pgsql with a running database server (--set db_user=... --set db_password=...), or --version=6.0.1 or newer.');
        }
        $url = rtrim($with['url'], '/');
        $port = (int) (parse_url($url, PHP_URL_PORT) ?: 80);
        $password = (string) (($with['password'] ?? '') ?: \Exponential\Installer\Plan\Planner::password());
        $context->journal->secret($password);
        if (!empty($with['db_password'])) {
            $context->journal->secret((string) $with['db_password']);
        }
        self::fixPackageIndex($path, $context);
        self::ensureMysqlDatabase($with, $context);
        $kickstart = "$path/kickstart.ini";
        $old = umask(0077);
        $kernel = self::kernelVersion($path);
        if ($kernel === '6.0.0' && in_array((string) ($with['package'] ?? 'sevenx_multisite'), ['sevenx_multisite', 'sevenx_site', ''], true)) {
            // 6.0.0 cannot import the demo site's classes that the package server has today: the plain site
            $with['package'] = 'plain_site';
            $context->line('Exponential 6.0.0: the plain site (its demo site packages need a newer kernel)');
        }
        file_put_contents($kickstart, \Exponential\Installer\Support\SetupWizard::kickstartIni(self::kickstartBlocks($with, $password, $url)));
        umask($old);
        chmod($kickstart, 0600);
        try {
            @mkdir("$path/var/log", 0775, true);
            $tz = (string) (ini_get('date.timezone') ?: 'UTC');
            $local = "http://127.0.0.1:$port";
            $up = function () use ($local): bool {
                $fp = @fsockopen('127.0.0.1', (int) parse_url($local, PHP_URL_PORT), $errno, $errstr, 0.5);
                if ($fp) {
                    fclose($fp);
                    return true;
                }
                return false;
            };
            if (!$up()) {
                $pid = $context->runner->spawn([$context->php(), '-d', 'memory_limit=512M', '-d', 'max_execution_time=900', '-d', 'date.timezone=' . $tz,
                    ...self::QUIET_ERRORS, '-S', '127.0.0.1:' . $port, 'index.php'], $path, [], "$path/var/log/php-server.log");
                $context->journal->log('spawn', ['what' => 'php -S', 'port' => $port, 'pid' => $pid]);
                for ($i = 0; $i < 40 && !$up(); $i++) {
                    \Exponential\Installer\Support\Heartbeat::sleep(0.25);
                }
            }
            $wizard = new \Exponential\Installer\Support\SetupWizard($local);
            $wizard->run(fn (string $step) => $context->line("setup wizard: $step"));
        } catch (\RuntimeException $e) {
            throw new StepFailed($e->getMessage(), ErrorClass::INSTALL);
        } finally {
            @unlink($kickstart);
        }
        $pwFile = "$path/var/log/initial-admin-password";
        $old = umask(0077);
        file_put_contents($pwFile, "Exponential administrator login: admin\nPassword: $password\nGenerated " . gmdate('c') . " by exp-install (setup wizard).\nLog in, change it, then delete this file.\n");
        umask($old);
        chmod($pwFile, 0600);
        @file_put_contents("$path/var/exp-install.done", gmdate('c') . "\n");
        return new Outcome('installed at ' . $url . ' (setup wizard, kickstart.ini)', null, self::exports($url, $pwFile) + ['engine' => 'php'], ['admin_password' => $password]);
    }

    /**
     * PHP's own server for older versions: notices of newer PHP (E_STRICT is deprecated since 8.4, and 6.0.x names it
     * in index.php) go to the server's log, never into the pages, where they would also break the wizard's forms.
     */
    public const QUIET_ERRORS = ['-d', 'display_errors=stderr', '-d', 'error_reporting=' . (E_ALL & ~E_DEPRECATED)];

    /** Versions whose package folder lacks a package their site packages need (ezwt_extension): use this folder. */
    public const PACKAGE_FOLDER_FLOOR = '6.0.4';

    /** The package server of Exponential 6.0 today; it carries the site package index of every 6.0.x version. */
    public const PACKAGE_SERVER = 'https://exponential.packages.exponential.earth/exponential/6.0/';

    /** Package servers that 6.0.0 ... 6.0.9 name in settings/package.ini and that no longer answer. */
    public const RETIRED_PACKAGE_HOSTS = ['packages.ezpublishlegacy.se7enx.com', 'ezpublish.packages.ezpublish.one'];

    /**
     * The URL of the site package index to use instead of the version's own, or null when its own still serves.
     * The version folder is kept (.../6.0/6.0.7 stays 6.0.7): only the retired host is replaced.
     */
    public static function packageIndexOverride(string $packageIni): ?string
    {
        if (!preg_match('/^\s*RemotePackagesIndexURL\s*=\s*(\S+)/m', $packageIni, $m)) {
            return null;
        }
        if (!in_array((string) parse_url($m[1], PHP_URL_HOST), self::RETIRED_PACKAGE_HOSTS, true)) {
            return null;
        }
        if (!preg_match('#/6\.0/(6\.0\.\d+)/?$#', $m[1], $v)) {
            return null;
        }
        // 6.0.0 ... 6.0.3: their folders on the current server miss ezwt_extension; 6.0.4's packages are the same line
        return self::PACKAGE_SERVER . (version_compare($v[1], self::PACKAGE_FOLDER_FLOOR, '<') ? self::PACKAGE_FOLDER_FLOOR : $v[1]);
    }

    /**
     * The 6.0 setup wizard installs into an existing database and never creates one: for MySQL/MariaDB it is created
     * here (when missing) with the given user, and the journal records that the installer made it (uninstall drops
     * only what the journal says was created).
     */
    private static function ensureMysqlDatabase(array $with, Context $context): void
    {
        if (($with['db'] ?? '') !== 'mysql') {
            return;
        }
        if (!class_exists(\mysqli::class)) {
            throw new StepFailed('PHP has no mysqli extension, needed for MySQL/MariaDB', ErrorClass::PHP_EXTENSION);
        }
        $name = (string) (($with['db_name'] ?? '') ?: 'exponential');
        if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $name)) {
            throw new StepFailed("Not a database name: $name", ErrorClass::DATABASE);
        }
        mysqli_report(MYSQLI_REPORT_OFF);
        $db = @new \mysqli((string) ($with['db_host'] ?? 'localhost'), (string) ($with['db_user'] ?? ''), (string) ($with['db_password'] ?? ''), '', 0, self::mysqlSocket($with) ?: null);
        if ($db->connect_errno) {
            throw new StepFailed('Cannot connect to MySQL/MariaDB: ' . $db->connect_error, ErrorClass::DATABASE,
                'Give a user that may create databases: --set=db_user=... --set=db_password=... (or EXP_INSTALL_DB_PASSWORD).');
        }
        try {
            $exists = $db->query("SHOW DATABASES LIKE '" . $db->real_escape_string($name) . "'");
            if ($exists instanceof \mysqli_result && $exists->num_rows > 0) {
                $context->line("database $name exists");
                return;
            }
            if (!$db->query("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci")) {
                throw new StepFailed("Cannot create the database $name: " . $db->error, ErrorClass::DATABASE);
            }
            $context->journal->log('created', ['kind' => 'mysql.database', 'name' => $name, 'host' => (string) ($with['db_host'] ?? 'localhost')]);
            $context->line("database $name created");
        } finally {
            $db->close();
        }
    }

    /** The kernel's own version (lib/version.php), e.g. 6.0.13; '' when it cannot be read. */
    public static function kernelVersion(string $path): string
    {
        $src = (string) @file_get_contents(rtrim($path, '/') . '/lib/version.php');
        $v = [];
        foreach (['MAJOR', 'MINOR', 'RELEASE'] as $k) {
            if (!preg_match('/const\s+VERSION_' . $k . '\s*=\s*(\d+)/', $src, $m)) {
                return '';
            }
            $v[] = $m[1];
        }
        return implode('.', $v);
    }

    /** Where the local MySQL/MariaDB listens, for localhost: a PHP build's default socket path may differ. */
    public const MYSQL_SOCKETS = ['/run/mysqld/mysqld.sock', '/var/run/mysqld/mysqld.sock', '/var/lib/mysql/mysql.sock', '/tmp/mysql.sock'];

    public static function mysqlSocket(array $with): string
    {
        if (!in_array((string) ($with['db_host'] ?? 'localhost'), ['localhost', ''], true)) {
            return '';
        }
        if (!empty($with['db_socket'])) {
            return (string) $with['db_socket'];
        }
        foreach (self::MYSQL_SOCKETS as $s) {
            if (@filetype($s) === 'socket') {
                return $s;
            }
        }
        return '';
    }

    private static function fixPackageIndex(string $path, Context $context): void
    {
        $url = self::packageIndexOverride((string) @file_get_contents("$path/settings/package.ini"));
        if ($url === null) {
            return;
        }
        @mkdir("$path/settings/override", 0775, true);
        $file = "$path/settings/override/package.ini.append.php";
        if (is_file($file) && str_contains((string) file_get_contents($file), $url)) {
            return;
        }
        file_put_contents($file, "<?php /* #?ini charset=\"utf-8\"?\n# written by exp-install: the package server this version names has retired\n\n[RepositorySettings]\nRemotePackagesIndexURL=$url\nRemotePackagesIndexURLBase=" . rtrim(dirname(self::PACKAGE_SERVER), '/') . "\n*/ ?>\n");
        $context->journal->log('file', ['path' => $file, 'why' => 'package index ' . $url]);
        $context->line("site packages from $url");
    }

    /** @return array<string,string> */
    public static function exports(string $url, string $pwFile): array
    {
        return ['url' => $url, 'site_url' => $url . '/site/', 'admin_url' => $url . '/admin/user/login', 'admin_user' => 'admin', 'password_file' => $pwFile];
    }
}
