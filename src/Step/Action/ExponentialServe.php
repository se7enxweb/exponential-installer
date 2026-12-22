<?php

declare(strict_types=1);

namespace Exponential\Installer\Step\Action;

use Exponential\Installer\Step\Check;
use Exponential\Installer\Step\Context;
use Exponential\Installer\Step\Outcome;
use Exponential\Installer\Step\StepFailed;
use Exponential\Installer\Telemetry\ErrorClass;

/**
 * Serves the site: Exponential Velocity (`exp:velocity start`, engine qbix where the host supports it, else PHP's
 * own server through the same command). Done when the URL answers.
 */
final class ExponentialServe extends BaseAction
{
    public function name(): string
    {
        return 'exponential.serve';
    }

    public function schema(): array
    {
        return self::object([
            'path' => ['type' => 'string'],
            'url' => ['type' => 'string'],
            'engine' => ['enum' => ['auto', 'qbix', 'php', 'frankenphp', 'apache-fpm', 'nginx-fpm', 'openlitespeed', 'caddy-frankenphp', 'iis', 'none']],
            'wait' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 300],
        ], ['path', 'url']);
    }

    public function describe(array $with): string
    {
        return 'serve the site at ' . $with['url'] . ' (' . ($with['engine'] ?? 'auto') . ')';
    }

    public static function engine(array $with, \Exponential\Installer\Host\Facts $facts, string $path): string
    {
        $engine = $with['engine'] ?? 'auto';
        if ($engine !== 'auto') {
            return $engine;
        }
        return self::choice($with, $facts, $path)['engine'];
    }

    /**
     * The stack chooser's decision for this site, as an engine: qbix (Velocity), apache-fpm, nginx-fpm or php.
     *
     * @return array{engine:string,why:string,warning:string}
     */
    public static function choice(array $with, \Exponential\Installer\Host\Facts $facts, string $path): array
    {
        $hasVelocity = is_dir("$path/vendor/se7enxweb/exponential-velocity") || is_file("$path/bin/php/velocity.php");
        $asked = ['auto' => '', 'qbix' => 'velocity', 'php' => 'php-server'][(string) ($with['engine'] ?? 'auto')] ?? (string) $with['engine'];
        $d = \Exponential\Installer\Stack\StackChooser::choose($facts, ['velocity_in_kernel' => $hasVelocity, 'asked' => $asked]);
        $engine = ['velocity' => 'qbix', 'php-server' => 'php'][$d['stack']] ?? $d['stack'];
        return ['engine' => $engine, 'why' => $d['why'], 'warning' => $d['warning']];
    }

    /**
     * Each engine has its own default port (velocity.ini: php 8087, qbix 8088, frankenphp 8089). The site's URL
     * decides: when it differs, the engine's Port goes into settings/override/velocity.ini.append.php. A block the
     * installer wrote before (a server switch moves Velocity from a side port to the front port) is replaced, never
     * stacked; when the port is the engine's default again, the block goes.
     */
    public static function portSetting(string $path, string $engine, int $port): bool
    {
        $defaults = ['php' => 8087, 'qbix' => 8088, 'frankenphp' => 8089];
        $group = ['php' => 'PHPServerSettings', 'qbix' => 'ServerSettings', 'frankenphp' => 'FrankenPHPSettings'][$engine] ?? null;
        if ($group === null) {
            return false;
        }
        $file = "$path/settings/override/velocity.ini.append.php";
        $was = is_file($file) ? (string) file_get_contents($file) : '';
        $text = self::withPort($was, $group, ($defaults[$engine] ?? 0) === $port ? null : $port);
        if ($text === $was || ($was === '' && ($defaults[$engine] ?? 0) === $port)) {
            return false;
        }
        @mkdir(dirname($file), 0755, true);
        return file_put_contents($file, $text) !== false;
    }

    /**
     * The kernel caches the INI files it read, with the list of files it found then: an override file that is new
     * since is not seen until the INI cache goes (a site that ran before Velocity was set up for it).
     */
    public static function clearIniCache(Context $context, string $path): void
    {
        $script = "$path/bin/php/ezcache.php";
        if (!is_file($script)) {
            return;
        }
        $context->runner->run([...$context->phpHeavy(), ...ExponentialInstall::QUIET_ERRORS, $script, '--clear-tag=ini', ...($context->facts->get('root') ? ['--allow-root-user'] : [])], $path, [], null, 120);
    }

    /** The override's text with the installer's own Port block for $group replaced (pure, tested); null takes it out. */
    public static function withPort(string $text, string $group, ?int $port): string
    {
        $mark = "# written by exp-install: the site's URL uses this port";
        $text = (string) preg_replace('/^\[' . preg_quote($group, '/') . '\]\n' . preg_quote($mark, '/') . '\nPort=\d+\n\n?/m', '', $text);
        if ($port === null) {
            return $text;
        }
        if ($text === '') {
            $text = "<?php /* #?ini charset=\"utf-8\"?\n\n*/ ?>\n";
        }
        $block = "[$group]\n$mark\nPort=$port\n\n";
        return str_contains($text, '*/ ?>') ? (string) preg_replace('#\*/ \?>\s*$#', $block . '*/ ?>' . "\n", $text, 1) : $text . "\n" . $block;
    }

    private function answers(Context $context, string $url): bool
    {
        try {
            $r = $context->http->request('GET', $url, null, [], ['follow' => false]);
            return $r['status'] > 0 && $r['status'] < 500;
        } catch (\Throwable) {
            return false;
        }
    }

    public function check(array $with, Context $context): Check
    {
        if (($with['engine'] ?? 'auto') === 'none') {
            return Check::done('serving left to the web server');
        }
        $path = rtrim($with['path'], '/');
        $engine = self::engine($with, $context->facts, $path);
        if (in_array($engine, ['apache-fpm', 'nginx-fpm', 'openlitespeed'], true)) {
            return (new StackServe())->check($with + ['stack' => $engine], $context);
        }
        if ($engine === 'caddy-frankenphp') {
            return (new CaddyServe())->check(['path' => $with['path'], 'url' => $with['url']], $context);
        }
        if ($engine === 'iis') {
            return (new IisServe())->check(['path' => $with['path'], 'url' => $with['url']], $context);
        }
        return $this->answers($context, rtrim($with['url'], '/') . '/') ? Check::done($with['url'] . ' answers') : Check::needed();
    }

    public function apply(array $with, Context $context): Outcome
    {
        $path = rtrim($with['path'], '/');
        $choice = self::choice($with, $context->facts, $path);
        $engine = $choice['engine'];
        $context->line("web stack: {$choice['why']}");
        if ($choice['warning'] !== '') {
            $context->line($choice['warning']);
            $context->journal->log('warning', ['text' => $choice['warning']]);
        }
        if (in_array($engine, ['apache-fpm', 'nginx-fpm', 'openlitespeed'], true)) {
            // the setup wizard of an older version ran on PHP's own server on this port: it gives way to the stack
            $port = (int) (parse_url($with['url'], PHP_URL_PORT) ?: 80);
            $context->runner->run(['pkill', '-f', '--', "-S 127.0.0.1:$port index.php"], null, [], null, 15);
            return (new StackServe())->apply($with + ['stack' => $engine], $context);
        }
        if ($engine === 'iis') {
            return (new IisServe())->apply(['path' => $with['path'], 'url' => $with['url']], $context);
        }
        if ($engine === 'caddy-frankenphp') {
            $port = (int) (parse_url($with['url'], PHP_URL_PORT) ?: 80);
            $context->runner->run(['pkill', '-f', '--', "-S 127.0.0.1:$port index.php"], null, [], null, 15);
            return (new CaddyServe())->apply(['path' => $with['path'], 'url' => $with['url']], $context);
        }
        if (!is_file("$path/bin/php/velocity.php")) {
            // before 6.0.15 there is no exp:velocity: PHP's own server, detached, on the site's port
            $port = (int) (parse_url($with['url'], PHP_URL_PORT) ?: 80);
            $pid = $context->runner->spawn([$context->php(), '-d', 'memory_limit=512M', '-d', 'date.timezone=' . (ini_get('date.timezone') ?: 'UTC'), ...ExponentialInstall::QUIET_ERRORS, '-S', '127.0.0.1:' . $port, 'index.php'], $path, [], "$path/var/log/php-server.log");
            for ($i = 0; $i < 40; $i++) {
                if ($this->answers($context, rtrim($with['url'], '/') . '/')) {
                    return new Outcome("serving with PHP's own server (pid $pid)", null, ['engine' => 'php']);
                }
                \Exponential\Installer\Support\Heartbeat::sleep(0.25);
            }
            throw new StepFailed("PHP's server does not answer at {$with['url']}", ErrorClass::SERVE);
        }
        if (self::portSetting($path, $engine, (int) (parse_url($with['url'], PHP_URL_PORT) ?: 80))) {
            self::clearIniCache($context, $path);
        }
        $args = ['exp:velocity', 'start', '--engine=' . $engine];
        if ($context->facts->get('root')) {
            $args[] = '--allow-root-user';
        }
        $this->rootQuiet($path, $context);
        // Velocity sets up its own configuration tree on its first start (/etc/vc and the like, Debian style): what
        // appears there is journaled, so an uninstall removes exactly that and nothing a site had before
        $roots = self::velocityRoots($path);
        $before = self::snapshot($roots);
        $result = $context->runner->run([$context->php(), self::console($path), ...$args], $path, [], fn (string $l) => $context->line($l), 120);
        $created = array_values(array_diff(self::snapshot($roots), $before));
        if ($created !== []) {
            $context->journal->log('created', ['kind' => 'paths', 'roots' => $roots, 'paths' => $created, 'by' => 'exp:velocity start']);
        }
        $context->journal->log('exec.done', ['argv' => $args, 'exit' => $result->exit, 'tail' => $result->tail(4)]);
        $deadline = microtime(true) + (int) ($with['wait'] ?? 30);
        while (microtime(true) < $deadline) {
            if ($this->answers($context, rtrim($with['url'], '/') . '/')) {
                return new Outcome("serving with $engine", ['path' => $path, 'engine' => $engine], ['engine' => $engine]);
            }
            \Exponential\Installer\Support\Heartbeat::sleep(0.25);
        }
        $console = "$path/var/vc/$engine/run/console.log";
        throw new StepFailed("The site does not answer at {$with['url']} after start ($engine): " . $result->tail(4)
            . (is_file($console) ? "\n$console:\n" . implode("\n", array_slice(file($console, FILE_IGNORE_NEW_LINES) ?: [], -8)) : ''), ErrorClass::SERVE);
    }

    public function undo(array $undo, Context $context): void
    {
        $context->runner->run([$context->php(), self::console($undo['path']), 'exp:velocity', 'stop', '--engine=' . $undo['engine'], ...($context->facts->get('root') ? ['--allow-root-user'] : [])], $undo['path'], [], null, 60);
    }

    /** Where Velocity writes outside the install: its Debian-style tree, and its certificate folder. @return list<string> */
    public static function velocityRoots(string $path = ''): array
    {
        $roots = ['/etc/vc', '/var/lib/vc', '/var/log/vc', '/var/cache/vc', '/run/vc'];
        // its certificate folder is config/ beside the folder it runs in: the home, the current folder, and the
        // install's parent (the service commands run it from inside the install)
        foreach ([(string) getenv('HOME'), (string) getcwd(), $path !== '' ? dirname(rtrim($path, '/')) : ''] as $base) {
            if ($base !== '' && $base !== '/') {
                $roots[] = rtrim($base, '/') . '/config';
            }
        }
        return array_values(array_unique($roots));
    }

    /**
     * Every path under the roots (the roots themselves included when they exist), at most 20000.
     *
     * @param list<string> $roots
     * @return list<string>
     */
    public static function snapshot(array $roots): array
    {
        $out = [];
        foreach ($roots as $root) {
            if (!file_exists($root) && !is_link($root)) {
                continue;
            }
            $out[] = $root;
            if (!is_dir($root) || is_link($root)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
            foreach ($it as $f) {
                $out[] = $f->getPathname();
                if (count($out) > 20000) {
                    break 2;
                }
            }
        }
        sort($out);
        return $out;
    }
}
