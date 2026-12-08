<?php

declare(strict_types=1);

namespace Exponential\Installer\Tests\Ui;

use Exponential\Installer\Console\Command\InstallCommand;
use Exponential\Installer\Ui\GoBack;
use Exponential\Installer\Ui\Keys;
use Laravel\Prompts\Key;
use PHPUnit\Framework\TestCase;

/** Esc goes back one level everywhere; Backspace and Left too on lists, while they keep editing in text input. */
final class BackNavigationTest extends TestCase
{
    public function testTheBackKeysOfListsAndTextInput(): void
    {
        foreach (["\e", "\e\e[D", "\e[1;3D", 'Esc', 'AltLeft'] as $k) {
            self::assertTrue(Keys::isBack($k, false), bin2hex($k) . ' on a list');
            self::assertTrue(Keys::isBack($k, true), bin2hex($k) . ' in text input');
        }
        foreach ([Key::BACKSPACE, Key::CTRL_H, Key::LEFT, Key::LEFT_ARROW, 'Backspace', 'Left'] as $k) {
            self::assertTrue(Keys::isBack($k, false), bin2hex($k) . ' on a list');
            self::assertFalse(Keys::isBack($k, true), bin2hex($k) . ' edits text');
        }
        foreach ([Key::ENTER, Key::UP, Key::DOWN, 'q', 'Enter'] as $k) {
            self::assertFalse(Keys::isBack($k, false));
        }
    }

    public function testEveryScreenHasAFooterHintWithAPlainFallback(): void
    {
        foreach (['mode', 'recipe', 'page', 'question', 'confirm', 'done', 'apply'] as $screen) {
            self::assertNotSame('', Keys::hint($screen, true));
            self::assertDoesNotMatchRegularExpression('/[^\x20-\x7e]/', Keys::hint($screen, false), "$screen: ASCII only");
        }
        foreach (['recipe', 'page', 'question'] as $screen) {
            self::assertStringContainsString('Esc back', Keys::hint($screen, true));
        }
    }

    public function testBackOnEveryStepReturnsToThePreviousQuestionWithItsAnswer(): void
    {
        $questions = [];
        foreach (['version', 'package', 'path', 'database', 'title'] as $n) {
            $questions[] = ['name' => $n, 'def' => ['type' => 'string'], 'default' => "default-$n"];
        }
        foreach (range(1, count($questions) - 1) as $backAt) {
            $seen = [];
            $wentBack = false;
            $answers = InstallCommand::wizard($questions, function (string $n, array $d, mixed $v) use (&$seen, &$wentBack, $questions, $backAt): mixed {
                $seen[] = "$n=$v";
                if ($n === $questions[$backAt]['name'] && !$wentBack) {
                    $wentBack = true;
                    throw new GoBack($n);
                }
                return "answer-$n";
            });
            $prev = $questions[$backAt - 1]['name'];
            self::assertContains("$prev=answer-$prev", $seen, "back on step $backAt shows step " . ($backAt - 1) . ' again with its answer');
            self::assertSame("answer-title", $answers['title'] ?? null);
        }
        self::assertNull(InstallCommand::wizard($questions, fn () => throw new GoBack('version')), 'back on the first question leaves the wizard');
    }
}
