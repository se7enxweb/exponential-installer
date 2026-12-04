<?php

declare(strict_types=1);

namespace Exponential\Installer\Host;

/**
 * What the installer knows about the machine it runs on. Collected once by Detector, immutable, serialisable;
 * tests build it from an array.
 */
final class Facts
{
    /** @param array<string,mixed> $data */
    private function __construct(private array $data)
    {
    }

    /** @param array<string,mixed> $data */
    public static function fromArray(array $data): self
    {
        $defaults = [
            'os' => 'linux',              // linux, darwin, freebsd
            'distro' => '',               // debian, ubuntu, rocky, almalinux, alpine, fedora, rhel, macos
            'distro_version' => '',
            'arch' => 'x86_64',           // x86_64, aarch64
            'libc' => 'glibc',            // glibc, musl, none
            'php_version' => PHP_VERSION,
            'php_binary' => PHP_BINARY,
            'php_extensions' => [],
            'php_static' => false,
            'package_manager' => '',      // apt, dnf, yum, apk, brew, pkg
            'systemd' => false,
            'root' => false,
            'tty' => false,
            'term' => '',
            'colors' => 0,                // 0, 16, 256, 16777216
            'utf8' => true,
            'columns' => 80,
            'lines' => 24,
            'ci' => false,
            'composer' => '',
            'web_servers' => [],          // apache, nginx, caddy, litespeed
            'databases' => [],            // mysql, pgsql (a local server answering)
            'velocity_supported' => false,
            'disk_free_mb' => 0,
            'memory_mb' => 0,
            'hostname_resolves' => true,
        ];
        return new self($data + $defaults);
    }

    public function get(string $key): mixed
    {
        return $this->data[$key] ?? null;
    }

    public function with(string $key, mixed $value): self
    {
        $copy = $this->data;
        $copy[$key] = $value;
        return new self($copy);
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return $this->data;
    }

    public function hasExtension(string $name): bool
    {
        return in_array(strtolower($name), array_map('strtolower', (array) $this->data['php_extensions']), true);
    }

    public function phpAtLeast(string $version): bool
    {
        return version_compare((string) $this->data['php_version'], $version, '>=');
    }
}
