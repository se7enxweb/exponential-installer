<?php

declare(strict_types=1);

namespace Exponential\Installer\Recipe;

/** One recipe as read from its file, validated against schema/recipe.schema.json. */
final class Recipe
{
    /** @param array<string,mixed> $data */
    public function __construct(public readonly array $data, public readonly string $source, public readonly string $origin = 'shipped')
    {
    }

    public function name(): string
    {
        return (string) $this->data['name'];
    }

    public function title(): string
    {
        return (string) $this->data['title'];
    }

    public function summary(): string
    {
        return (string) ($this->data['summary'] ?? '');
    }

    public function hidden(): bool
    {
        return (bool) ($this->data['hidden'] ?? false);
    }

    /** @return array<string,array<string,mixed>> */
    public function parameters(): array
    {
        return $this->data['parameters'] ?? [];
    }

    /** @return list<string> */
    public function includes(): array
    {
        return $this->data['include'] ?? [];
    }

    /** @return list<array<string,mixed>> */
    public function steps(): array
    {
        return $this->data['steps'] ?? [];
    }

    /** @return array<string,mixed> */
    public function requires(): array
    {
        return $this->data['requires'] ?? [];
    }

    public function sha256(): string
    {
        return hash_file('sha256', $this->source) ?: '';
    }
}
