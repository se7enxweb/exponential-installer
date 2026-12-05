<?php

declare(strict_types=1);

namespace Exponential\Installer\Host;

/**
 * Reads the host's facts without changing anything. Every probe is cheap (files, environment, a PATH lookup, a
 * socket check) so `doctor` and the TUI's Detect screen stay fast.
 */
final class Detector
{
    /** @param array<string,string> $env */
    public function __construct(private array $env = [], private string $osRelease = '/etc/os-release')
    {
        if ($this->env === []) {
            $this->env = getenv();
        }
    }

    public function detect(): Facts
    {
        $os = strtolower(PHP_OS_FAMILY === 'Darwin' ? 'darwin' : (PHP_OS_FAMILY === 'BSD' ? 'freebsd' : PHP_OS_FAMILY));
        [$distro, $distroVersion] = $this->distro($os);
        $tty = function_exists('posix_isatty') ? @posix_isatty(STDOUT) && @posix_isatty(STDIN) : false;
        [$cols, $lines] = $this->size();

        return Facts::fromArray([
            'os' => $os,
            'distro' => $distro,
            'distro_version' => $distroVersion,
            'arch' => self::normaliseArch(php_uname('m')),
            'libc' => $os === 'linux' ? (is_file('/etc/alpine-release') ? 'musl' : 'glibc') : 'none',
            'php_version' => PHP_VERSION,
            'php_binary' => PHP_BINARY,
            'php_extensions' => array_map('strtolower', get_loaded_extensions()),
            'php_static' => ($this->env['EXP_INSTALL_PHP_STATIC'] ?? '') === '1',
            'package_manager' => $this->packageManager($os),
            // EXP_INSTALL_NO_SYSTEMD=1: act as if there were no systemd (tests on a shared host, containers)
            'systemd' => is_dir('/run/systemd/system') && ($this->env['EXP_INSTALL_NO_SYSTEMD'] ?? '') !== '1',
            'root' => function_exists('posix_geteuid') && posix_geteuid() === 0,
            'tty' => $tty,
            'term' => $this->env['TERM'] ?? '',
            'colors' => self::colorDepth($this->env, $tty),
            'utf8' => self::isUtf8($this->env),
            'columns' => $cols,
            'lines' => $lines,
            'ci' => self::isCi($this->env),
            'composer' => $this->which('composer') ?? '',
            'web_servers' => array_values(array_filter(['apache2', 'httpd', 'nginx', 'caddy', 'lsws'], fn (string $b) => $this->which($b) !== null || is_dir("/etc/$b"))),
            'databases' => $this->localDatabases(),
            // listening TCP ports and their processes (names only as root): an Apache or nginx on 80/443 stays the front
            'listeners' => $this->listeners(),
            'velocity_supported' => $os === 'linux' && extension_loaded('pcntl') && extension_loaded('posix'),
            'disk_free_mb' => (int) (@disk_free_space(getcwd() ?: '.') / 1048576),
            'memory_mb' => $this->memoryMb(),
        ]);
    }

    public static function normaliseArch(string $machine): string
    {
        return match (strtolower($machine)) {
            'x86_64', 'amd64' => 'x86_64',
            'aarch64', 'arm64', 'armv8', 'armv8l' => 'aarch64',
            default => strtolower($machine),
        };
    }

    /** @param array<string,string> $env */
    public static function colorDepth(array $env, bool $tty): int
    {
        if (isset($env['NO_COLOR']) && $env['NO_COLOR'] !== '') {
            return 0;
        }
        if (!$tty && !isset($env['FORCE_COLOR'])) {
            return 0;
        }
        $term = $env['TERM'] ?? '';
        if ($term === 'dumb') {
            return 0;
        }
        $colorterm = strtolower($env['COLORTERM'] ?? '');
        if ($colorterm === 'truecolor' || $colorterm === '24bit') {
            return 16777216;
        }
        if (str_contains($term, '256color')) {
            return 256;
        }
        return 16;
    }

    /** @param array<string,string> $env */
    public static function isUtf8(array $env): bool
    {
        foreach (['LC_ALL', 'LC_CTYPE', 'LANG'] as $k) {
            if (!empty($env[$k])) {
                return (bool) preg_match('/utf-?8/i', $env[$k]);
            }
        }
        return PHP_OS_FAMILY === 'Darwin';
    }

    /** @param array<string,string> $env */
    public static function isCi(array $env): bool
    {
        foreach (['CI', 'GITHUB_ACTIONS', 'GITLAB_CI', 'BUILDKITE', 'JENKINS_URL'] as $k) {
            if (!empty($env[$k]) && $env[$k] !== 'false') {
                return true;
            }
        }
        return false;
    }

    /** @return array{0:string,1:string} */
    private function distro(string $os): array
    {
        if ($os === 'darwin') {
            return ['macos', php_uname('r')];
        }
        if (!is_readable($this->osRelease)) {
            return ['', ''];
        }
        return self::parseOsRelease((string) file_get_contents($this->osRelease));
    }

    /** @return array{0:string,1:string} */
    public static function parseOsRelease(string $text): array
    {
        $vals = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            if (preg_match('/^([A-Z_]+)=(.*)$/', trim($line), $m)) {
                $vals[$m[1]] = trim($m[2], "\"'");
            }
        }
        return [strtolower($vals['ID'] ?? ''), $vals['VERSION_ID'] ?? ''];
    }

    private function packageManager(string $os): string
    {
        foreach (['apt-get' => 'apt', 'dnf' => 'dnf', 'yum' => 'yum', 'apk' => 'apk', 'brew' => 'brew', 'pkg' => 'pkg'] as $bin => $name) {
            if ($this->which($bin) !== null) {
                return $name;
            }
        }
        return '';
    }

    public function which(string $bin): ?string
    {
        foreach (explode(PATH_SEPARATOR, $this->env['PATH'] ?? '/usr/local/bin:/usr/bin:/bin') as $dir) {
            $p = rtrim($dir, '/') . '/' . $bin;
            if ($dir !== '' && is_file($p) && is_executable($p)) {
                return $p;
            }
        }
        return null;
    }

    /** @return list<string> */
    private function localDatabases(): array
    {
        $found = [];
        foreach (['/run/mysqld/mysqld.sock', '/var/run/mysqld/mysqld.sock', '/var/lib/mysql/mysql.sock', '/tmp/mysql.sock'] as $s) {
            if (file_exists($s)) {
                $found[] = 'mysql';
                break;
            }
        }
        foreach (glob('/var/run/postgresql/.s.PGSQL.*') ?: [] as $s) {
            $found[] = 'pgsql';
            break;
        }
        return $found;
    }

    /** @return array{0:int,1:int} */
    private function size(): array
    {
        $cols = (int) ($this->env['COLUMNS'] ?? 0);
        $lines = (int) ($this->env['LINES'] ?? 0);
        if ($cols > 0 && $lines > 0) {
            return [$cols, $lines];
        }
        $out = @shell_exec('stty size 2>/dev/null </dev/tty');
        if (is_string($out) && preg_match('/^(\d+)\s+(\d+)/', trim($out), $m)) {
            return [(int) $m[2], (int) $m[1]];
        }
        return [80, 24];
    }

    private function memoryMb(): int
    {
        $info = @file_get_contents('/proc/meminfo');
        if (is_string($info) && preg_match('/MemTotal:\s+(\d+)/', $info, $m)) {
            return (int) ((int) $m[1] / 1024);
        }
        return 0;
    }

    /** @return array<int,string> port => process name ('' when not visible) */
    private function listeners(): array
    {
        if (($this->env['EXP_INSTALL_LISTENERS'] ?? null) !== null) {
            // tests and dry runs: "80=nginx,443=nginx"
            $out = [];
            foreach (array_filter(explode(',', (string) $this->env['EXP_INSTALL_LISTENERS'])) as $pair) {
                [$port, $name] = array_pad(explode('=', $pair, 2), 2, '');
                $out[(int) $port] = $name;
            }
            return $out;
        }
        if ($this->which('ss') === null || !function_exists('shell_exec')) {
            // no ss (a minimal container): the kernel's own tables
            return \Exponential\Installer\Stack\StackChooser::procListeners();
        }
        return \Exponential\Installer\Stack\StackChooser::parseSs((string) @shell_exec('ss -H -ltnp 2>/dev/null'));
    }
}
