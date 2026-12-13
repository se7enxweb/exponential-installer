<?php

declare(strict_types=1);

namespace Exponential\Installer\Console;

use Exponential\Installer\Kernel;
use Exponential\Installer\Plan\Plan;
use Exponential\Installer\Run\Journal;
use Exponential\Installer\Run\RunResult;
use Exponential\Installer\Step\Context;
use Exponential\Installer\Telemetry\Payload;
use Exponential\Installer\Telemetry\Settings;
use Exponential\Installer\Ui\Ui;

/** Plan, confirm, run, summarise, and (opt-in) report one recipe. Shared by install, apply and the shortcuts. */
final class RecipeRunner
{
    public function __construct(private Kernel $kernel, private Ui $ui)
    {
    }

    /** @param array<string,string> $given */
    public function plan(string $recipe, array $given, string $channel): Plan
    {
        $manifest = $this->kernel->manifest($channel);
        $vars = ['channel' => $channel, 'manifest' => $manifest?->toVars() ?? ['exponential' => ['package' => 'se7enxweb/exponential', 'version' => ''], 'artifacts' => []]];
        // the default Exponential version: the newest stable tag with exp:install, else dev-main (server list, live)
        if (!isset($given['version'])) {
            $vars['manifest']['exponential']['version'] = $this->kernel->exponentialVersions($channel)['default'];
        }
        $plan = $this->kernel->planner()->plan($recipe, $this->kernel->facts(), $given, $this->kernel->env, $vars);
        // a site package given on the command line (or answered) must be one the setup wizard of that version offers
        if (isset($given['package']) && is_string($plan->parameters['package'] ?? null)) {
            \Exponential\Installer\Manifest\SitePackages::check($plan->parameters['package'],
                $this->kernel->sitePackages((string) ($plan->parameters['version'] ?? ''), $channel));
        }
        return $plan;
    }

    public function run(Plan $plan, string $channel, bool $dryRun, ?Journal $journal = null): RunResult
    {
        $journal ??= ($this->kernel->env['EXP_INSTALL_NO_JOURNAL'] ?? '') === '1' ? Journal::memory() : Journal::open();
        $manifest = $this->kernel->manifest;
        $context = new Context(
            $this->kernel->facts(),
            $this->kernel->runner,
            $this->kernel->http($channel),
            $journal,
            ['channel' => $channel, 'manifest' => $manifest?->toVars() ?? [], 'cache_dir' => Journal::stateDir() . '/cache'] + $plan->parameters,
            $dryRun,
            fn (string $line) => $this->ui->line($line),
            fn (string $label, int $done, int $total, float $seconds) => $this->ui->progress($label, $done, $total, $seconds),
        );
        return $this->kernel->executor()->run($plan, $context, $this->ui);
    }

    /** The done screen: URLs, login, password once, journal. @return array<string,string> */
    public static function summary(RunResult $result, ?string $journalFile): array
    {
        $out = [];
        foreach ($result->exports as $exports) {
            if (isset($exports['site_url'])) {
                $out['Site'] = $exports['site_url'];
            }
            if (isset($exports['admin_url'])) {
                $out['Admin login'] = $exports['admin_url'];
                $out['User'] = (string) ($exports['admin_user'] ?? 'admin');
            }
            if (isset($exports['admin_password']) && empty($exports['password_shown'])) {
                $out['Password'] = $exports['admin_password'] . '  (shown once; saved 0600)';
            } elseif (isset($exports['admin_password'])) {
                $out['Password'] = 'shown at the first install; in ' . (string) ($exports['password_file'] ?? 'var/log/initial-admin-password') . ' (0600)';
            }
            if (isset($exports['password_file'])) {
                $out['Saved to'] = (string) $exports['password_file'] . ' (0600, delete it after the first login)';
            }
            if (isset($exports['engine'])) {
                $out['Served by'] = self::servedBy((string) $exports['engine']);
            }
        }
        if (!$result->ok) {
            $out['Failed step'] = (string) $result->failedStep;
            $out['Error class'] = (string) $result->errorClass;
            if ($result->rolledBack) {
                $out['Rolled back'] = 'yes';
            }
        }
        if ($journalFile !== null) {
            $out['Journal'] = $journalFile;
        }
        $out['Time'] = number_format($result->seconds, 1) . ' s';
        return $out;
    }

    /**
     * The first of the two reports of a run (schema 2, ['start']), sent before the steps run when telemetry is
     * already on; a run that ends without its result report still shows as started. One line says that it is sent.
     */
    public function telemetryStart(Plan $plan, string $recipe, bool $unattended): void
    {
        $settings = Settings::load();
        if (!$settings->enabled($this->kernel->env, $unattended)) {
            return;
        }
        $payload = $this->runPayload($plan->parameters, $recipe, ['start']);
        if ($payload === null) {
            return;
        }
        $this->ui->notice('info', 'Anonymous install report on (a random run id, no host or user data; off: exp-install telemetry off, EXP_SETUP_TELEMETRY=0 or DO_NOT_TRACK=1)');
        $this->kernel->telemetryReporter()->send($payload);
    }

    /**
     * Asks once (interactive only), then sends the result: the schema 2 result report of the run (start and result
     * carry one run_id and count once) and the schema 1 outcome with the steps, as before.
     *
     * @param array<string,mixed> $extra db, engine, exponential, upgrade_from
     * @param array<string,mixed> $parameters the plan's parameters (version, to)
     */
    public function telemetry(RunResult $result, string $recipe, string $mode, bool $unattended, array $extra = [], array $parameters = []): void
    {
        $settings = Settings::load();
        if (Settings::optedOut($this->kernel->env)) {
            return;
        }
        if (!$settings->asked() && !$unattended && $this->ui->interactive() && ($this->kernel->env['EXP_INSTALL_TELEMETRY'] ?? '') === '') {
            $settings->set($this->ui->confirm('Share anonymous install results?', false));
        }
        if (!$settings->enabled($this->kernel->env, $unattended)) {
            return;
        }
        $reporter = $this->kernel->telemetryReporter();
        $type = self::runType($recipe);
        $run = $this->runPayload($parameters + $extra, $recipe, Payload::resultEvents($result->ok, $type));
        if ($run !== null) {
            $reporter->send($run);
            $extra += ['exponential' => $run['exponential']] + (isset($run['upgrade_from']) ? ['upgrade_from' => $run['upgrade_from']] : []);
        }
        if ($type === 'upgrade') {
            $mode = 'upgrade';
        }
        $payload = Payload::outcome($result, $this->kernel->facts(), $recipe, $settings->installId(), ['mode' => $mode] + $extra);
        $reporter->send($payload);
    }

    /** An upgrade (the upgrade recipe, through xne) or an installation. */
    public static function runType(string $recipe): string
    {
        return $recipe === 'upgrade' ? 'upgrade' : 'install';
    }

    /**
     * @param array<string,mixed> $parameters
     * @param list<string> $events
     * @return array<string,mixed>|null
     */
    private function runPayload(array $parameters, string $recipe, array $events): ?array
    {
        $type = self::runType($recipe);
        $version = (string) ($type === 'upgrade' ? ($parameters['to'] ?? '') : ($parameters['exponential'] ?? $parameters['version'] ?? ''));
        return Payload::run(Settings::runId(), $type, $events, $version, Settings::internal($this->kernel->env), [
            'php' => (string) $this->kernel->facts()->get('php_version'),
            'db' => $parameters['db'] ?? $parameters['database'] ?? null,
            'upgrade_from' => $parameters['upgrade_from'] ?? null,
        ]);
    }

    /** The web stack in words, for the summary. */
    public static function servedBy(string $engine): string
    {
        return match ($engine) {
            'qbix' => 'Exponential Velocity',
            'frankenphp' => 'Exponential Velocity (FrankenPHP engine)',
            'apache-fpm' => 'Apache with PHP-FPM',
            'nginx-fpm' => 'nginx with PHP-FPM',
            'openlitespeed' => 'OpenLiteSpeed with PHP-FPM',
            'caddy-frankenphp' => 'Caddy with FrankenPHP',
            'php' => "PHP's own server (development only)",
            default => $engine,
        };
    }
}
