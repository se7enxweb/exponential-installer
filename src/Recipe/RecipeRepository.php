<?php

declare(strict_types=1);

namespace Exponential\Installer\Recipe;

use Symfony\Component\Yaml\Yaml;

/**
 * The recipe catalogue: the shipped recipes, then plugin directories. A plugin recipe may not take the name of a
 * shipped one. Server recipes arrive as files written by the manifest client after their sha256 was checked.
 */
final class RecipeRepository
{
    /** @var array<string,Recipe> */
    private array $recipes = [];

    /** @var list<string> */
    private array $errors = [];

    /** @param list<array{0:string,1:string}> $dirs [directory, origin] in priority order */
    public function __construct(private array $dirs, private ?array $schema = null)
    {
        $this->schema ??= self::loadSchema();
        foreach ($this->dirs as [$dir, $origin]) {
            foreach (self::yamlFiles($dir) as $file) {
                try {
                    $recipe = $this->load($file, $origin);
                } catch (\Throwable $e) {
                    $this->errors[] = basename($file) . ': ' . $e->getMessage();
                    continue;
                }
                // server recipes are first-party and signed (by hash in the manifest): they replace the shipped copy
                $replaces = isset($this->recipes[$recipe->name()]) && $origin === 'server' && $this->recipes[$recipe->name()]->origin === 'shipped';
                if (isset($this->recipes[$recipe->name()]) && !$replaces) {
                    $this->errors[] = basename($file) . ": the name '{$recipe->name()}' is taken by a {$this->recipes[$recipe->name()]->origin} recipe";
                    continue;
                }
                $this->recipes[$recipe->name()] = $recipe;
            }
        }
        ksort($this->recipes);
    }

    /** The YAML files of a folder; scandir, because glob() cannot read inside a phar. */
    private static function yamlFiles(string $dir): array
    {
        $files = [];
        foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $name) {
            if (preg_match('/\.ya?ml$/', $name)) {
                $files[] = rtrim($dir, '/') . '/' . $name;
            }
        }
        sort($files);
        return $files;
    }

    public static function shippedDir(): string
    {
        return dirname(__DIR__, 2) . '/recipes';
    }

    public static function loadSchema(): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/schema/recipe.schema.json'), true, 64, JSON_THROW_ON_ERROR);
    }

    public static function default(?string $home = null): self
    {
        $dirs = [[self::shippedDir(), 'shipped']];
        $home ??= (getenv('XDG_CONFIG_HOME') ?: ((getenv('HOME') ?: '/root') . '/.config')) . '/exp-install';
        foreach (glob($home . '/plugins/*/exp-install-plugin.json') ?: [] as $pluginFile) {
            $meta = json_decode((string) file_get_contents($pluginFile), true);
            if (is_array($meta) && isset($meta['recipes'])) {
                $dirs[] = [dirname($pluginFile) . '/' . $meta['recipes'], 'plugin:' . basename(dirname($pluginFile))];
            }
        }
        if (is_dir($home . '/recipes')) {
            $dirs[] = [$home . '/recipes', 'server'];
        }
        return new self($dirs);
    }

    public function load(string $file, string $origin = 'local'): Recipe
    {
        $data = Yaml::parseFile($file);
        if (!is_array($data)) {
            throw new \InvalidArgumentException('not a YAML mapping');
        }
        $errors = (new SchemaValidator())->validate($data, $this->schema);
        if ($errors !== []) {
            throw new \InvalidArgumentException(implode('; ', $errors));
        }
        $ids = [];
        foreach ($data['steps'] as $step) {
            if (isset($ids[$step['id']])) {
                throw new \InvalidArgumentException("duplicate step id '{$step['id']}'");
            }
            $ids[$step['id']] = true;
        }
        return new Recipe($data, $file, $origin);
    }

    public function get(string $name): Recipe
    {
        if (!isset($this->recipes[$name])) {
            throw new \InvalidArgumentException("Unknown recipe '$name' (exp-install recipe list)");
        }
        return $this->recipes[$name];
    }

    public function has(string $name): bool
    {
        return isset($this->recipes[$name]);
    }

    /** @return array<string,Recipe> */
    public function all(bool $withHidden = false): array
    {
        return $withHidden ? $this->recipes : array_filter($this->recipes, fn (Recipe $r) => !$r->hidden());
    }

    /** @return list<string> */
    public function errors(): array
    {
        return $this->errors;
    }
}
