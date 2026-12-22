<?php

declare(strict_types=1);

namespace Exponential\Installer\Manifest;

use Exponential\Installer\Recipe\SchemaValidator;
use Exponential\Installer\Version;

/** The signed description of a channel: launcher, static PHP builds, artifacts, recipes. */
final class Manifest
{
    /** @param array<string,mixed> $data */
    private function __construct(public readonly array $data)
    {
    }

    public static function fromJson(string $json, ?\DateTimeImmutable $now = null): self
    {
        $data = json_decode($json, true);
        if (!is_array($data)) {
            throw new ManifestError('The manifest is not JSON');
        }
        $schema = json_decode((string) file_get_contents(Version::root() . '/schema/manifest.schema.json'), true);
        $errors = (new SchemaValidator())->validate($data, $schema);
        if ($errors !== []) {
            throw new ManifestError('The manifest is invalid: ' . implode('; ', array_slice($errors, 0, 5)));
        }
        $now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $expires = new \DateTimeImmutable($data['expires']);
        if ($expires < $now) {
            throw new ManifestError('The manifest expired on ' . $data['expires'] . ' (a stale copy, or a replay)', 'expired');
        }
        return new self($data);
    }

    public function channel(): string
    {
        return $this->data['channel'];
    }

    public function version(): string
    {
        return $this->data['version'];
    }

    /** @return array{url:string,sha256:string}|null */
    public function php(string $platform): ?array
    {
        return $this->data['php'][$platform] ?? null;
    }

    /** @return array<string,mixed> */
    public function exponential(): array
    {
        return ($this->data['exponential'] ?? []) + ['package' => 'se7enxweb/exponential', 'version' => ''];
    }

    /** @return array<string,array{url:string,sha256:string}> */
    public function recipes(): array
    {
        return $this->data['recipes'];
    }

    /** @return array<string,mixed> variables for recipes */
    public function toVars(): array
    {
        return ['channel' => $this->channel(), 'version' => $this->version(), 'exponential' => $this->exponential(), 'artifacts' => $this->data['artifacts'] ?? [], 'bundles' => $this->data['bundles'] ?? [], 'php_fpm' => $this->data['php_fpm'] ?? [], 'frankenphp' => $this->data['frankenphp'] ?? []];
    }
}
