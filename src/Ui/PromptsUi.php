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
        $labels = [];
        foreach ($recipes as $name => $r) {
            $labels[$name] = $r->title() . ' - ' . $r->summary();
        }
        // a question like the others: Esc, Backspace or Left go back to the menu
        return (string) $this->ask('recipe', ['type' => 'choice', 'choices' => array_keys($labels), 'labels' => $labels, 'prompt' => 'Recipe'], $default);
    }

    /**
     * One question. Esc and Alt+Left go back to the previous question (GoBack); on a list Backspace and Left do too,
     * in text input they edit. The answer given before is the default when the question comes again.
     */
    public function ask(string $name, array $definition, mixed $default): mixed
    {
        $label = $definition['prompt'] ?? ucfirst(str_replace('_', ' ', $name));
        $back = Keys::hint('question', true);
        $prompt = match ($definition['type']) {
            'choice' => new \Laravel\Prompts\SelectPrompt(label: $label, options: $definition['labels'] ?? array_combine($definition['choices'], $definition['choices']), default: (string) $default, scroll: 14, hint: $back),
            'bool' => new \Laravel\Prompts\ConfirmPrompt(label: $label, default: (bool) $default, hint: $back),
            'secret' => new \Laravel\Prompts\PasswordPrompt(label: $label, hint: 'Leave empty to generate one · ' . $back),
            default => new \Laravel\Prompts\TextPrompt(label: $label, default: (string) $default, hint: trim(($definition['help'] ?? '') . ' · ' . $back, ' ·')),
        };
        $text = $definition['type'] !== 'choice';
        $wentBack = false;
        $prompt->on('key', function (string $key) use ($prompt, $text, &$wentBack): void {
            if (Keys::isBack($key, $text)) {
                $wentBack = true;
                $prompt->state = 'submit';
            }
        });
        $value = $prompt->prompt();
        if ($wentBack) {
            throw new GoBack($name);
        }
        return $definition['type'] === 'secret' ? ($value ?: $default) : $value;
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
