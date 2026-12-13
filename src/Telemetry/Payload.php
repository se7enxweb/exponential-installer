<?php

declare(strict_types=1);

namespace Exponential\Installer\Telemetry;

use Exponential\Installer\Host\Facts;
use Exponential\Installer\Recipe\SchemaValidator;
use Exponential\Installer\Run\RunResult;
use Exponential\Installer\Version;

/**
 * Builds the reports of schema/telemetry.schema.json. Every value is reduced to the schema's form here (an enum,
 * a version, a step id, milliseconds), and the result is validated before it can be sent.
 */
final class Payload
{
    /** @param array<string,mixed> $extra mode, exponential, db, engine, upgrade_from */
    public static function outcome(RunResult $run, Facts $facts, string $recipe, string $installId, array $extra = []): array
    {
        $steps = [];
        foreach ($run->steps as $id => $s) {
            $steps[] = ['id' => (string) $id, 'state' => $s['state'], 'ms' => (int) round($s['seconds'] * 1000)];
        }
        $arch = (string) $facts->get('arch');
        $payload = [
            'kind' => 'outcome',
            'schema' => 1,
            'install_id' => $installId,
            'run_id' => Settings::runId(),
            'recipe' => $recipe,
            'ok' => $run->ok,
            'seconds' => round($run->seconds, 1),
            'installer' => self::version(Version::VERSION),
            'php' => preg_replace('/^(\d+\.\d+(\.\d+)?).*/', '$1', (string) $facts->get('php_version')) ?? '0.0',
            'php_static' => (bool) $facts->get('php_static'),
            'os' => in_array($facts->get('os'), ['linux', 'darwin', 'freebsd'], true) ? $facts->get('os') : 'linux',
            'distro' => substr(preg_replace('/[^a-z0-9-]/', '', strtolower((string) $facts->get('distro'))) ?? '', 0, 24),
            'distro_version' => substr(preg_replace('/[^0-9.]/', '', (string) $facts->get('distro_version')) ?? '', 0, 12),
            'arch' => in_array($arch, ['x86_64', 'aarch64'], true) ? $arch : 'other',
            'steps' => $steps,
        ];
        if (!$run->ok) {
            $payload['error_class'] = in_array($run->errorClass, ErrorClass::all(), true) ? $run->errorClass : ErrorClass::UNKNOWN;
            if ($run->failedStep !== null && preg_match('/^[a-z][a-z0-9-]*$/', $run->failedStep)) {
                $payload['failed_step'] = $run->failedStep;
            }
        }
        if (isset($extra['mode']) && in_array($extra['mode'], ['quickstart', 'custom', 'recipe', 'plan'], true)) {
            $payload['mode'] = $extra['mode'];
        }
        if (isset($extra['exponential'])) {
            $payload['exponential'] = self::version((string) $extra['exponential']);
        }
        if (isset($extra['db'])) {
            $payload['db'] = in_array($extra['db'], ['sqlite', 'mysql', 'pgsql'], true) ? $extra['db'] : 'other';
        }
        if (isset($extra['engine'])) {
            $payload['engine'] = in_array($extra['engine'], ['qbix', 'php', 'frankenphp', 'apache', 'nginx', 'none'], true) ? $extra['engine'] : 'other';
        }
        return $payload;
    }

    public static function verifyFailure(string $check, string $object, string $mirror, string $expected, string $received): array
    {
        return [
            'kind' => 'verify-failure',
            'schema' => 1,
            'installer' => self::version(Version::VERSION),
            'check' => in_array($check, ['signature', 'checksum', 'expired', 'key'], true) ? $check : 'signature',
            'object' => in_array($object, ['manifest', 'launcher', 'php', 'recipe', 'composer'], true) ? $object : 'other',
            'mirror' => preg_match('/^[a-z0-9.-]{1,253}$/', strtolower($mirror)) ? strtolower($mirror) : 'unknown',
            'expected' => preg_match('/^[0-9a-f]{0,64}$/', $expected) ? $expected : '',
            'received' => preg_match('/^[0-9a-f]{0,64}$/', $received) ? $received : '',
        ];
    }

    /** @return list<string> schema errors, empty when the payload may be sent */
    public static function validate(array $payload): array
    {
        $schema = json_decode((string) file_get_contents(Version::root() . '/schema/telemetry.schema.json'), true);
        return (new SchemaValidator())->validate($payload, $schema);
    }

    private static function version(string $v): string
    {
        $v = preg_replace('/[^0-9A-Za-z.+-]/', '', $v) ?? '';
        return substr($v === '' ? '0' : $v, 0, 32);
    }
}
