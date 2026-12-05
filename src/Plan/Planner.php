<?php

declare(strict_types=1);

namespace Exponential\Installer\Plan;

use Exponential\Installer\Host\Facts;
use Exponential\Installer\Recipe\Expression;
use Exponential\Installer\Recipe\Recipe;
use Exponential\Installer\Recipe\RecipeRepository;
use Exponential\Installer\Recipe\SchemaValidator;
use Exponential\Installer\Step\ActionRegistry;

/**
 * Recipe + host facts + given values -> an ordered list of steps. Nothing is changed while planning.
 *
 * - includes are resolved depth first, each recipe once (a cycle is an error);
 * - parameters of all recipes share one namespace; the outer recipe's default wins;
 * - values: --set, then the parameter's environment variable, then the default (which may be an expression over
 *   facts), then a generated value (generate: password);
 * - "when" drops a step; "after" moves a step behind the named ones;
 * - values that reference outputs of earlier steps ({{ out.<step>.<key> }}) are rendered when the step runs.
 */
final class Planner
{
    public function __construct(private RecipeRepository $recipes, private ActionRegistry $actions)
    {
    }

    /**
     * @param array<string,string> $given  --set name=value
     * @param array<string,string> $env
     * @param array<string,mixed>  $context extra variables (channel, manifest)
     */
    public function plan(string $recipeName, Facts $facts, array $given = [], array $env = [], array $context = []): Plan
    {
        $order = [];
        $this->collect($recipeName, $order, []);

        // parameters: inner recipes first, outer ones override their definitions
        $definitions = [];
        foreach ($order as $recipe) {
            foreach ($recipe->parameters() as $name => $def) {
                $definitions[$name] = $def;
            }
        }
        foreach (array_keys($given) as $name) {
            if (!isset($definitions[$name])) {
                throw new \InvalidArgumentException("Unknown parameter '$name' for recipe '$recipeName' (exp-install recipe show $recipeName)");
            }
        }

        $vars = ['facts' => $facts->toArray()] + $context;
        $values = [];
        $secretNames = [];
        foreach ($definitions as $name => $def) {
            if (($def['type'] ?? '') === 'secret') {
                $secretNames[] = $name;
            }
        }
        // defaults may refer to other parameters in any order: resolve until no progress is made
        $pending = $definitions;
        while ($pending !== []) {
            $progress = false;
            $lastError = null;
            foreach ($pending as $name => $def) {
                try {
                    $values[$name] = $this->value($name, $def, $given, $env, $vars + $values);
                    unset($pending[$name]);
                    $progress = true;
                } catch (\InvalidArgumentException $e) {
                    if (!str_starts_with($e->getMessage(), 'Unknown variable')) {
                        throw $e;
                    }
                    $lastError = $e;
                }
            }
            if (!$progress && $lastError !== null) {
                throw new \InvalidArgumentException('Parameter default: ' . $lastError->getMessage());
            }
        }
        $values = array_merge(array_intersect_key($values, $definitions), $values);
        $vars += $values;

        $steps = [];
        $skipped = [];
        $seen = [];
        foreach ($order as $recipe) {
            foreach ($recipe->steps() as $step) {
                $id = $step['id'];
                if (isset($seen[$id])) {
                    $id = $recipe->name() . '-' . $id;
                }
                $seen[$id] = true;
                $action = $this->actions->get($step['action']);
                if (array_key_exists('when', $step)) {
                    $when = is_bool($step['when']) ? $step['when'] : (bool) Expression::render($step['when'], $vars);
                    if (!$when) {
                        $skipped[] = $id;
                        continue;
                    }
                }
                $raw = $step['with'] ?? [];
                $with = self::renderNow($raw, $vars);
                $errors = (new SchemaValidator())->validate(self::stripDeferred($with), $action->schema());
                if ($errors !== []) {
                    throw new \InvalidArgumentException("Step '$id' ({$step['action']}): " . implode('; ', $errors));
                }
                $steps[] = new PlannedStep($id, $step['action'], (string) ($step['title'] ?? $action->describe($with)), $with, $recipe->name(), (bool) ($step['continue_on_error'] ?? false), $step['after'] ?? []);
            }
        }

        return new Plan($recipeName, self::order($steps), $values, $skipped, $secretNames);
    }

    /** @param list<Recipe> $order */
    private function collect(string $name, array &$order, array $stack): void
    {
        if (in_array($name, $stack, true)) {
            throw new \InvalidArgumentException('Recipe include cycle: ' . implode(' -> ', [...$stack, $name]));
        }
        foreach ($order as $r) {
            if ($r->name() === $name) {
                return;
            }
        }
        $recipe = $this->recipes->get($name);
        foreach ($recipe->includes() as $inc) {
            $this->collect($inc, $order, [...$stack, $name]);
        }
        $order[] = $recipe;
    }

    private function value(string $name, array $def, array $given, array $env, array $vars): mixed
    {
        $type = $def['type'];
        if (array_key_exists($name, $given)) {
            $v = $given[$name];
        } elseif (isset($def['env']) && isset($env[$def['env']]) && $env[$def['env']] !== '') {
            $v = $env[$def['env']];
        } elseif (array_key_exists('default', $def)) {
            $v = Expression::render($def['default'], $vars);
        } elseif (($def['generate'] ?? '') === 'password') {
            $v = self::password();
        } elseif (!empty($def['required'])) {
            throw new \InvalidArgumentException("Parameter '$name' needs a value: --set $name=...");
        } else {
            $v = $type === 'bool' ? false : '';
        }
        $v = match ($type) {
            'bool' => is_bool($v) ? $v : in_array(strtolower((string) $v), ['1', 'true', 'yes', 'on'], true),
            'int' => (int) $v,
            default => is_scalar($v) || $v === null ? (string) $v : $v,
        };
        if ($type === 'choice' && !in_array($v, $def['choices'] ?? [], false)) {
            throw new \InvalidArgumentException("Parameter '$name' must be one of " . implode(', ', $def['choices'] ?? []) . ", not '$v'");
        }
        if ($type === 'host' && $v !== '' && !preg_match('/^[A-Za-z0-9.-]+$/', (string) $v)) {
            throw new \InvalidArgumentException("Parameter '$name' is not a host name");
        }
        if ($type === 'path' && is_string($v) && $v !== '') {
            $v = self::absolute($v);
        }
        return $v;
    }

    /** Paths become absolute (from the working folder), without "." and ".." parts: steps run in other folders. */
    public static function absolute(string $path, ?string $cwd = null): string
    {
        // Windows: C:\\x and C:/x are absolute (kept with their drive, forward slashes), \\x is on the current drive
        $drive = '';
        $path = str_replace('\\', '/', $path);
        $cwd = str_replace('\\', '/', $cwd ?? (getcwd() ?: '.'));
        if (preg_match('#^([A-Za-z]:)(/.*)?$#', $path, $m)) {
            [$drive, $path] = [strtoupper($m[1]), $m[2] ?? '/'];
        } elseif (!str_starts_with($path, '/')) {
            $path = $cwd . '/' . $path;
            if (preg_match('#^([A-Za-z]:)(/.*)$#', $path, $m)) {
                [$drive, $path] = [strtoupper($m[1]), $m[2]];
            }
        } elseif (preg_match('#^([A-Za-z]:)/#', $cwd, $m)) {
            $drive = strtoupper($m[1]);
        }
        $parts = [];
        foreach (explode('/', $path) as $p) {
            if ($p === '' || $p === '.') {
                continue;
            }
            if ($p === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $p;
        }
        return $drive . '/' . implode('/', $parts);
    }

    /** A 24-character password from the secure random source (the kernel's alphabet). */
    public static function password(int $length = 24): string
    {
        $alphabet = './ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        return $out;
    }

    public static function isDeferred(mixed $v): bool
    {
        return is_string($v) && (bool) preg_match('/\{\{[^}]*\bout\./', $v);
    }

    private static function renderNow(mixed $value, array $vars): mixed
    {
        if (is_array($value)) {
            return array_map(fn ($v) => self::renderNow($v, $vars), $value);
        }
        return self::isDeferred($value) ? $value : Expression::render($value, $vars);
    }

    private static function stripDeferred(mixed $value): mixed
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = self::isDeferred($v) ? 'deferred' : self::stripDeferred($v);
            }
            return $out;
        }
        return $value;
    }

    /**
     * Keeps recipe order, but moves a step behind the steps its "after" names (stable topological sort).
     *
     * @param list<PlannedStep> $steps
     * @return list<PlannedStep>
     */
    private static function order(array $steps): array
    {
        $ids = array_map(fn (PlannedStep $s) => $s->id, $steps);
        $placed = [];
        $out = [];
        $pending = $steps;
        $guard = count($steps) * count($steps) + 1;
        while ($pending !== [] && $guard-- > 0) {
            foreach ($pending as $i => $s) {
                $deps = array_filter($s->after, fn (string $d) => in_array($d, $ids, true));
                if (array_diff($deps, $placed) === []) {
                    $out[] = $s;
                    $placed[] = $s->id;
                    unset($pending[$i]);
                    continue 2;
                }
            }
            throw new \InvalidArgumentException('Step "after" cycle among: ' . implode(', ', array_map(fn ($s) => $s->id, $pending)));
        }
        return $out;
    }
}
