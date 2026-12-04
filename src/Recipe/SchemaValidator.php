<?php

declare(strict_types=1);

namespace Exponential\Installer\Recipe;

/**
 * A small JSON Schema (2020-12) validator: the subset the installer's own schemas use. Keywords: type, enum,
 * const, required, properties, additionalProperties, patternProperties, propertyNames, items, minItems,
 * minLength, maxLength, pattern, minimum, maximum, oneOf, anyOf, $ref (local #/$defs/...). Unknown keywords are
 * ignored, as the specification says. Errors are "path: message" strings.
 */
final class SchemaValidator
{
    /** @var array<string,mixed> */
    private array $root = [];

    /**
     * @param array<string,mixed> $schema
     * @return list<string>
     */
    public function validate(mixed $data, array $schema): array
    {
        $this->root = $schema;
        $errors = [];
        $this->check($data, $schema, '$', $errors);
        return $errors;
    }

    /** @param list<string> $errors */
    private function check(mixed $data, array|bool $schema, string $path, array &$errors): void
    {
        if ($schema === true) {
            return;
        }
        if ($schema === false) {
            $errors[] = "$path: not allowed";
            return;
        }
        if (isset($schema['$ref'])) {
            $this->check($data, $this->resolve((string) $schema['$ref']), $path, $errors);
        }
        if (isset($schema['type']) && !$this->typeMatches($data, (array) $schema['type'])) {
            $errors[] = "$path: expected " . implode('|', (array) $schema['type']) . ', got ' . self::typeOf($data);
            return;
        }
        if (array_key_exists('const', $schema) && $data !== $schema['const']) {
            $errors[] = "$path: must be " . json_encode($schema['const']);
        }
        if (isset($schema['enum']) && !in_array($data, $schema['enum'], true)) {
            $errors[] = "$path: must be one of " . implode(', ', array_map('json_encode', $schema['enum']));
        }
        if (is_string($data)) {
            if (isset($schema['minLength']) && mb_strlen($data) < $schema['minLength']) {
                $errors[] = "$path: shorter than {$schema['minLength']}";
            }
            if (isset($schema['maxLength']) && mb_strlen($data) > $schema['maxLength']) {
                $errors[] = "$path: longer than {$schema['maxLength']}";
            }
            if (isset($schema['pattern']) && !preg_match(self::regex($schema['pattern']), $data)) {
                $errors[] = "$path: does not match {$schema['pattern']}";
            }
        }
        if (is_int($data) || is_float($data)) {
            if (isset($schema['minimum']) && $data < $schema['minimum']) {
                $errors[] = "$path: below {$schema['minimum']}";
            }
            if (isset($schema['maximum']) && $data > $schema['maximum']) {
                $errors[] = "$path: above {$schema['maximum']}";
            }
        }
        if (is_array($data) && array_is_list($data) && $this->expectsList($schema)) {
            if (isset($schema['minItems']) && count($data) < $schema['minItems']) {
                $errors[] = "$path: fewer than {$schema['minItems']} items";
            }
            if (isset($schema['items'])) {
                foreach ($data as $i => $item) {
                    $this->check($item, $schema['items'], "{$path}[$i]", $errors);
                }
            }
        } elseif (is_array($data)) {
            foreach ((array) ($schema['required'] ?? []) as $req) {
                if (!array_key_exists($req, $data)) {
                    $errors[] = "$path: missing required '$req'";
                }
            }
            $props = $schema['properties'] ?? [];
            foreach ($data as $key => $value) {
                $key = (string) $key;
                $sub = "$path.$key";
                if (isset($schema['propertyNames'])) {
                    $this->check($key, $schema['propertyNames'], "$path{key $key}", $errors);
                }
                $matched = false;
                if (array_key_exists($key, $props)) {
                    $this->check($value, $props[$key], $sub, $errors);
                    $matched = true;
                }
                foreach ($schema['patternProperties'] ?? [] as $pattern => $ps) {
                    if (preg_match(self::regex((string) $pattern), $key)) {
                        $this->check($value, $ps, $sub, $errors);
                        $matched = true;
                    }
                }
                if (!$matched && array_key_exists('additionalProperties', $schema)) {
                    $ap = $schema['additionalProperties'];
                    if ($ap === false) {
                        $errors[] = "$path: unknown key '$key'";
                    } else {
                        $this->check($value, $ap, $sub, $errors);
                    }
                }
            }
        }
        foreach (['oneOf', 'anyOf'] as $kw) {
            if (!isset($schema[$kw])) {
                continue;
            }
            $passing = 0;
            foreach ($schema[$kw] as $alt) {
                $e = [];
                $this->check($data, $alt, $path, $e);
                if ($e === []) {
                    $passing++;
                }
            }
            if ($passing === 0 || ($kw === 'oneOf' && $passing > 1)) {
                $errors[] = "$path: must match " . ($kw === 'oneOf' ? 'exactly one' : 'at least one') . ' of the allowed forms';
            }
        }
    }

    /** A JSON Schema pattern as a PCRE: a delimiter that cannot occur in schema text, Unicode mode. */
    private static function regex(string $pattern): string
    {
        return "\x01" . $pattern . "\x01u";
    }

    private function expectsList(array $schema): bool
    {
        $t = (array) ($schema['type'] ?? []);
        return in_array('array', $t, true) || isset($schema['items']);
    }

    /** @param list<string> $types */
    private function typeMatches(mixed $data, array $types): bool
    {
        foreach ($types as $t) {
            $ok = match ($t) {
                'string' => is_string($data),
                'integer' => is_int($data),
                'number' => is_int($data) || is_float($data),
                'boolean' => is_bool($data),
                'null' => $data === null,
                'array' => is_array($data) && array_is_list($data),
                'object' => is_array($data) && ($data === [] || !array_is_list($data)),
                default => false,
            };
            if ($ok) {
                return true;
            }
        }
        return false;
    }

    private static function typeOf(mixed $data): string
    {
        return match (true) {
            is_array($data) => array_is_list($data) && $data !== [] ? 'array' : 'object',
            is_int($data) => 'integer',
            is_float($data) => 'number',
            is_bool($data) => 'boolean',
            $data === null => 'null',
            default => 'string',
        };
    }

    private function resolve(string $ref): array|bool
    {
        if (!str_starts_with($ref, '#/')) {
            throw new \InvalidArgumentException("Only local \$ref is supported: $ref");
        }
        $node = $this->root;
        foreach (explode('/', substr($ref, 2)) as $part) {
            $part = str_replace(['~1', '~0'], ['/', '~'], $part);
            if (!is_array($node) || !array_key_exists($part, $node)) {
                throw new \InvalidArgumentException("Unresolvable \$ref $ref");
            }
            $node = $node[$part];
        }
        return $node;
    }
}
