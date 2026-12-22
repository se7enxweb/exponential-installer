<?php

declare(strict_types=1);

namespace Exponential\Installer;

use Exponential\Installer\Host\Detector;
use Exponential\Installer\Host\Facts;
use Exponential\Installer\Manifest\Manifest;
use Exponential\Installer\Manifest\ExponentialVersions;
use Exponential\Installer\Manifest\ManifestClient;
use Exponential\Installer\Plan\Planner;
use Exponential\Installer\Recipe\RecipeRepository;
use Exponential\Installer\Run\Executor;
use Exponential\Installer\Step\ActionRegistry;
use Exponential\Installer\Support\Http;
use Exponential\Installer\Support\ProcessRunner;
use Exponential\Installer\Support\SymfonyProcessRunner;
use Exponential\Installer\Telemetry\Reporter;
use Exponential\Installer\Telemetry\Settings;
use Exponential\Installer\Update\DeadlineHttp;
use Exponential\Installer\Update\UpdateCheck;

/** Builds and holds the services one command needs. Tests replace any of them. */
final class Kernel
{
    public ?Facts $facts = null;
    public ?Manifest $manifest = null;
    /** The HTTP client of the update check (tests replace it); by default a fresh one with a budget of a few seconds. */
    public ?Http $updateHttp = null;
    /** @var \Closure():int|null the update check's clock (tests) */
    public ?\Closure $clock = null;
    private ?RecipeRepository $recipes = null;
    private ?ActionRegistry $actions = null;

    /** @param array<string,string> $env */
    public function __construct(public array $env = [], public ?ProcessRunner $runner = null, public ?Http $http = null)
    {
        if ($this->env === []) {
            $this->env = getenv();
        }
        $this->runner ??= new SymfonyProcessRunner();
    }

    public function configHome(): string
    {
        $dir = ($this->env['XDG_CONFIG_HOME'] ?? (($this->env['HOME'] ?? $this->env['USERPROFILE'] ?? '/root') . '/.config')) . '/exp-install';
        if (!is_dir($dir) && ($this->env['EXP_INSTALL_NO_JOURNAL'] ?? '') !== '1') {
            // when ~/.config itself is new, a marker says so: installer.sh --uninstall then removes it too (if empty)
            $parentIsNew = !is_dir(dirname($dir));
            if (@mkdir($dir, 0700, true) && $parentIsNew) {
                @touch("$dir/.created-parent");
            }
        }
        return $dir;
    }

    public function facts(): Facts
    {
        return $this->facts ??= (new Detector($this->env))->detect();
    }

    public function channel(?string $given = null): string
    {
        $channel = $given ?? ($this->env['EXP_INSTALL_CHANNEL'] ?? null);
        if ($channel === null && is_file($this->configHome() . '/channel')) {
            $channel = trim((string) file_get_contents($this->configHome() . '/channel'));
        }
        return in_array($channel, ['stable', 'beta', 'main'], true) ? $channel : 'stable';
    }

    public function http(string $channel = 'stable'): Http
    {
        $f = $this->facts();
        return $this->http ??= new Http(Version::userAgent((string) $f->get('os'), (string) $f->get('arch'), $channel), 30.0, $this->requestHeaders());
    }

    /**
     * The headers of every request to the servers: X-Exp-Internal: 1 when this run is our own automation
     * (EXP_TELEMETRY_CHANNEL_INTERNAL=1), so the server keeps its downloads out of the public figures.
     *
     * @return array<string,string>
     */
    public function requestHeaders(): array
    {
        return Settings::internal($this->env) ? ['X-Exp-Internal' => '1'] : [];
    }

    public function manifestUrl(): string
    {
        return $this->env['EXP_INSTALL_MANIFEST_URL'] ?? Version::MANIFEST_URL;
    }

    public function reporter(string $channel = 'stable'): Reporter
    {
        $base = preg_replace('#/api/v1/manifest.*$#', '', $this->manifestUrl()) ?? '';
        // the one call-in address of every install path (schema 1 and 2, schema/telemetry.schema.json)
        return new Reporter($this->http($channel), $base . '/api/v1/telemetry');
    }

    /**
     * The reporter of the install and upgrade telemetry: its own client with a budget of a few seconds, so a slow or
     * unreachable receiver never holds the install up (tests inject $http and get theirs).
     */
    public function telemetryReporter(): Reporter
    {
        $base = preg_replace('#/api/v1/manifest.*$#', '', $this->manifestUrl()) ?? '';
        $f = $this->facts();
        $http = $this->http ?? new Http(Version::userAgent((string) $f->get('os'), (string) $f->get('arch'), 'stable'), 5.0, $this->requestHeaders());
        return new Reporter($http, $base . '/api/v1/telemetry');
    }

    /** The signed manifest of a channel, or null when offline use was asked for (EXP_INSTALL_OFFLINE=1). */
    public function manifest(string $channel): ?Manifest
    {
        if ($this->manifest !== null || ($this->env['EXP_INSTALL_OFFLINE'] ?? '') === '1') {
            return $this->manifest;
        }
        $key = $this->env['EXP_INSTALL_PUBLIC_KEY_FILE'] ?? null;
        $client = new ManifestClient($this->http($channel), $key ? (string) file_get_contents($key) : ManifestClient::publicKey(), $this->reporter($channel), $this->manifestUrl());
        $this->manifest = $client->fetch($channel);
        $client->syncRecipes($this->manifest, $this->configHome() . '/recipes');
        $this->recipes = null;
        return $this->manifest;
    }

    /**
     * The update notice's check of a channel (see UpdateCheck): the verified manifest this run already read, else the
     * channel's manifest fetched within a few seconds and verified like self-update does (no report is sent from here,
     * the check is silent). The state file lives in the exp-install home: <config>/exp-install/update-check.json.
     */
    public function updateCheck(string $channel, string $current = Version::VERSION): UpdateCheck
    {
        $fetch = function () use ($channel): ?Manifest {
            if ($this->manifest !== null) {
                return $this->manifest->channel() === $channel ? $this->manifest : null;
            }
            $key = $this->env['EXP_INSTALL_PUBLIC_KEY_FILE'] ?? null;
            $http = $this->updateHttp ?? new DeadlineHttp(Version::userAgent(PHP_OS_FAMILY, '', $channel), UpdateCheck::TIMEOUT, $this->requestHeaders());
            return (new ManifestClient($http, $key ? (string) file_get_contents($key) : ManifestClient::publicKey(), null, $this->manifestUrl()))->fetch($channel);
        };
        return new UpdateCheck($this->configHome() . '/update-check.json', $current, $channel, $fetch, $this->clock);
    }

    /**
     * The Exponential versions to choose from: the server's /api/v1/versions (when it carries the support data of
     * each version), else Packagist, else dev-main.
     *
     * @return array{default:string,versions:list<array<string,mixed>>}
     */
    public function exponentialVersions(string $channel = 'stable'): array
    {
        if (($this->env['EXP_INSTALL_OFFLINE'] ?? '') === '1') {
            return ExponentialVersions::build([]);
        }
        $base = preg_replace('#/api/v1/manifest.*$#', '', $this->manifestUrl()) ?? '';
        foreach ([$base . '/api/v1/versions', 'https://repo.packagist.org/p2/se7enxweb/exponential.json'] as $i => $url) {
            try {
                $r = $this->http($channel)->get($url);
                $json = $r['status'] === 200 ? json_decode($r['body'], true) : null;
                // a server from before 0.0.0.4 lists 6.0.14 and newer only and carries no support data per version:
                // then Packagist is asked directly, so every version from 6.0.0 on is offered
                if ($i === 0 && is_array($json) && isset($json['versions'], $json['default']) && isset($json['versions'][0]['install'])) {
                    return ['default' => (string) $json['default'], 'versions' => $json['versions']];
                }
                if ($i === 1 && is_array($json)) {
                    return ExponentialVersions::fromPackagist($json);
                }
            } catch (\Throwable) {
            }
        }
        return ExponentialVersions::build([]);
    }

    /** @var array<string,list<array{name:string,summary:string,description:string,thumbnail:string}>> */
    private array $sitePackages = [];

    /**
     * The site packages the setup wizard offers for an Exponential version, from the package index the wizard uses
     * (EXP_INSTALL_PACKAGE_SERVER for a mirror). Empty offline or when no index answers.
     *
     * @return list<array{name:string,summary:string,description:string,thumbnail:string}>
     */
    public function sitePackages(string $version, string $channel = 'stable'): array
    {
        if (($this->env['EXP_INSTALL_OFFLINE'] ?? '') === '1') {
            return [];
        }
        $server = (string) (($this->env['EXP_INSTALL_PACKAGE_SERVER'] ?? '') ?: \Exponential\Installer\Step\Action\ExponentialInstall::PACKAGE_SERVER);
        return $this->sitePackages[$version] ??= \Exponential\Installer\Manifest\SitePackages::fetch($this->http($channel), $version, $server);
    }

    public function recipes(): RecipeRepository
    {
        return $this->recipes ??= RecipeRepository::default($this->configHome());
    }

    public function actions(): ActionRegistry
    {
        if ($this->actions === null) {
            $this->actions = ActionRegistry::builtin();
            $this->actions->loadPlugins($this->configHome());
        }
        return $this->actions;
    }

    public function planner(): Planner
    {
        return new Planner($this->recipes(), $this->actions());
    }

    public function executor(): Executor
    {
        return new Executor($this->actions());
    }
}
