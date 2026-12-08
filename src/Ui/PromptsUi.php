<?php

declare(strict_types=1);

namespace Exponential\Installer\Ui;

use Exponential\Installer\Plan\Plan;
use Symfony\Component\Console\Output\OutputInterface;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\password;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

/**
 * The linear flow with Laravel Prompts: questions with arrow-key menus, output as plain coloured lines. Prompts
 * falls back to its own non-interactive behaviour without a TTY.
 */
final class PromptsUi extends PlainUi
{
    public function __construct(OutputInterface $out, bool $color)
    {
        parent::__construct($out, false, $color, false);
    }

    public function chooseMode(int $seconds): string
    {
        return (string) select(
            label: 'How do you want to install Exponential?',
            options: [
                'quickstart' => 'Quickstart (recommended): SQLite, demo site, served at once',
                'package' => 'Pick a site package: quickstart with another package of the setup wizard',
                'custom' => 'Custom install: answer a few questions',
                'recipe' => 'Pick a recipe: multisite, cluster, Velocity, headless ...',
                'plan' => 'Plan only: show what would happen, change nothing',
                'about' => 'About: what Exponential and this installer are',
                'credits' => 'Credits: the people and projects behind it',
            ],
            default: 'quickstart',
        );
    }

    public function chooseRecipe(array $recipes, string $default): string
    {
        $options = [];
        foreach ($recipes as $name => $r) {
            $options[$name] = $r->title() . ' - ' . $r->summary();
        }
        return (string) select(label: 'Recipe', options: $options, default: $default, scroll: 10);
    }

    public function ask(string $name, array $definition, mixed $default): mixed
    {
        $label = $definition['prompt'] ?? ucfirst(str_replace('_', ' ', $name));
        return match ($definition['type']) {
            'choice' => select(label: $label, options: $definition['labels'] ?? array_combine($definition['choices'], $definition['choices']), default: (string) $default, scroll: 14),
            'bool' => confirm(label: $label, default: (bool) $default),
            'secret' => password(label: $label, hint: 'Leave empty to generate one') ?: $default,
            default => text(label: $label, default: (string) $default, hint: $definition['help'] ?? ''),
        };
    }

    public function showPlan(Plan $plan): void
    {
        parent::showPlan($plan);
    }

    public function confirm(string $question, bool $default): bool
    {
        return confirm(label: $question, default: $default);
    }

    public function interactive(): bool
    {
        return true;
    }
}
