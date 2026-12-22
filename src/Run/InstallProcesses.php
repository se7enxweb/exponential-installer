<?php

declare(strict_types=1);

namespace Exponential\Installer\Run;

use Exponential\Installer\Support\Heartbeat;
use Exponential\Installer\Support\ProcessRunner;

/**
 * The processes an install started that still run inside its folder, and how the uninstall stops them before the
 * folder goes. An install leaves work running on its own: Exponential starts a background job (the help manual
 * rebuild, bin/php/expcontentjob.php) that keeps writing into var/ for minutes after the installer said PASS. Removing
 * the folder under it left files behind and an orphaned process (2026-12-22).
 *
 * A process belongs to the install when its working directory, its executable or one of its arguments is the install
 * folder or lies under it. The uninstaller itself and every process above it are never touched, nor are kernel
 * threads and zombies. Each is asked to stop (TERM), given a few seconds, and only then killed (KILL).
 *
 * Linux reads /proc; a system without it (Windows, macOS) has nothing to stop here: its services were stopped by the
 * report's own stop commands. under() and exclusions() are pure, so they are unit-tested on a made-up table.
 */
final class InstallProcesses
{
    /** Seconds a process is given to end after TERM before it is killed. */
    public const GRACE = 5.0;

    public function __construct(private ?ProcessRunner $runner = null, private string $proc = '/proc', private float $grace = self::GRACE)
    {
    }

    /**
     * Every process of the system as far as it can be read (another user's working directory needs root).
     *
     * @return list<array{pid:int,ppid:int,state:string,cwd:string,exe:string,argv:list<string>}>
     */
    public function table(): array
    {
        if (!is_dir($this->proc . '/self')) {
            return [];
        }
        $out = [];
        foreach (scandir($this->proc) ?: [] as $entry) {
            if (!ctype_digit($entry)) {
                continue;
            }
            $row = $this->read((int) $entry);
            if ($row !== null) {
                $out[] = $row;
            }
        }
        return $out;
    }

    /** @return array{pid:int,ppid:int,state:string,cwd:string,exe:string,argv:list<string>}|null */
    private function read(int $pid): ?array
    {
        $stat = @file_get_contents("{$this->proc}/$pid/stat");
        if ($stat === false) {
            return null;
        }
        // pid (comm) state ppid ...: comm may hold spaces and parentheses, so the fields start after the last ")"
        $rest = explode(' ', trim((string) substr($stat, (int) strrpos($stat, ')') + 2)));
        $cmdline = (string) @file_get_contents("{$this->proc}/$pid/cmdline");
        return [
            'pid' => $pid,
            'ppid' => (int) ($rest[1] ?? 0),
            'state' => (string) ($rest[0] ?? ''),
            'cwd' => (string) @readlink("{$this->proc}/$pid/cwd"),
            'exe' => (string) @readlink("{$this->proc}/$pid/exe"),
            'argv' => $cmdline === '' ? [] : explode("\0", rtrim($cmdline, "\0")),
        ];
    }

    /**
     * The given process and every process above it: never stopped (the uninstaller, the shell or installer.sh that
     * started it, a terminal whose working directory is the install).
     *
     * @param list<array{pid:int,ppid:int}> $table
     * @return list<int>
     */
    public static function exclusions(array $table, int $self): array
    {
        $parent = [];
        foreach ($table as $p) {
            $parent[$p['pid']] = $p['ppid'];
        }
        $out = [];
        for ($pid = $self; $pid > 0 && !in_array($pid, $out, true); $pid = $parent[$pid] ?? 0) {
            $out[] = $pid;
        }
        return $out;
    }

    /**
     * The processes of $table that run inside $path (pure).
     *
     * @param list<array{pid:int,ppid:int,state:string,cwd:string,exe:string,argv:list<string>}> $table
     * @param list<int> $exclude
     * @return list<array{pid:int,ppid:int,state:string,cwd:string,exe:string,argv:list<string>}>
     */
    public static function under(string $path, array $table, array $exclude): array
    {
        $path = rtrim($path, '/');
        // never "/" or a top folder such as /tmp: far more than the install would match
        if ($path === '' || $path[0] !== '/' || substr_count(trim($path, '/'), '/') < 1) {
            return [];
        }
        $inside = fn (string $p): bool => $p !== '' && ($p === $path || str_starts_with($p, $path . '/'));
        // the folder named inside an argument: '/srv/x/bin/php/console', --path=/srv/x, cd '/srv/x' && ...
        $named = '#(^|[\s\'"=:])' . preg_quote($path, '#') . '($|[/\s\'"])#';
        $out = [];
        foreach ($table as $p) {
            if (in_array($p['pid'], $exclude, true) || $p['state'] === 'Z' || ($p['argv'] === [] && $p['exe'] === '')) {
                continue;
            }
            $match = $inside($p['cwd']) || $inside(preg_replace('# \(deleted\)$#', '', $p['exe']) ?? '');
            foreach ($p['argv'] as $a) {
                if ($match) {
                    break;
                }
                $match = $inside($a) || preg_match($named, $a) === 1;
            }
            if ($match) {
                $out[] = $p;
            }
        }
        return $out;
    }

    /** "pid 123: php bin/php/expcontentjob.php ..." for the plan and the output. */
    public static function describe(array $p): string
    {
        $cmd = implode(' ', $p['argv'] !== [] ? $p['argv'] : [$p['exe']]);
        return 'pid ' . $p['pid'] . ': ' . (strlen($cmd) > 120 ? substr($cmd, 0, 117) . '...' : $cmd);
    }

    /** What runs inside $path now, without this process and its parents. @return list<array{pid:int,ppid:int,state:string,cwd:string,exe:string,argv:list<string>}> */
    public function find(string $path): array
    {
        $table = $this->table();
        return self::under($path, $table, self::exclusions($table, (int) getmypid()));
    }

    /**
     * Stops every process that runs inside $path: TERM, the grace time, then KILL. What started meanwhile (a job a
     * stopping process spawned) is found again on the next round. Returns '' when none is left, or the reason.
     */
    public function stop(string $path, ?\Closure $onLine = null): string
    {
        $how = [];
        for ($round = 0; $round < 3; $round++) {
            $found = $this->find($path);
            if ($found === []) {
                return '';
            }
            $pids = array_column($found, 'pid');
            foreach ($found as $p) {
                if (!isset($how[$p['pid']])) {
                    $how[$p['pid']] = 'TERM';
                    $onLine && $onLine('stopping ' . self::describe($p));
                }
            }
            $this->signal($pids, 'TERM');
            $left = $this->wait($pids, $this->grace);
            if ($left !== []) {
                foreach ($left as $pid) {
                    $how[$pid] = 'KILL';
                    $onLine && $onLine("pid $pid did not end within " . $this->grace . ' s: killed');
                }
                $this->signal($left, 'KILL');
                $left = $this->wait($left, 3.0);
                if ($left !== []) {
                    return 'still running inside ' . $path . ': pid ' . implode(', ', $left);
                }
            }
        }
        $left = array_column($this->find($path), 'pid');
        return $left === [] ? '' : 'still running inside ' . $path . ': pid ' . implode(', ', $left);
    }

    /** @param list<int> $pids */
    private function signal(array $pids, string $sig): void
    {
        if (function_exists('posix_kill')) {
            foreach ($pids as $pid) {
                @posix_kill($pid, $sig === 'KILL' ? 9 : 15);
            }
            return;
        }
        $this->runner?->run(['kill', '-' . $sig, ...array_map('strval', $pids)], null, [], null, 30);
    }

    /** The pids still alive after waiting up to $seconds (a zombie counts as ended: it holds no file). @param list<int> $pids @return list<int> */
    private function wait(array $pids, float $seconds): array
    {
        $until = microtime(true) + $seconds;
        do {
            $pids = array_values(array_filter($pids, function (int $pid): bool {
                $stat = @file_get_contents("{$this->proc}/$pid/stat");
                return $stat !== false && !str_starts_with(trim((string) substr($stat, (int) strrpos($stat, ')') + 1)), 'Z');
            }));
            if ($pids === [] || microtime(true) >= $until) {
                return $pids;
            }
            Heartbeat::sleep(0.1);
        } while (true);
    }
}
