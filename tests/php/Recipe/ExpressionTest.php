<?php

declare(strict_types=1);

namespace Exponential\Installer\Tests\Recipe;

use Exponential\Installer\Recipe\Expression;
use PHPUnit\Framework\TestCase;

final class ExpressionTest extends TestCase
{
    private array $vars = ['domain' => '', 'port' => 8087, 'facts' => ['os' => 'linux', 'root' => true, 'systemd' => false], 'list' => ['a', 'b']];

    public function testInterpolatesAndKeepsTypesOfWholeExpressions(): void
    {
        self::assertSame('port 8087 on linux', Expression::render('port {{ port }} on {{ facts.os }}', $this->vars));
        self::assertSame(8087, Expression::render('{{ port }}', $this->vars));
        self::assertTrue(Expression::render('{{ facts.root }}', $this->vars));
    }

    public function testConditionalsConcatAndLogic(): void
    {
        self::assertSame('http://localhost:8087', Expression::evaluate("('https://' ~ domain) if domain != '' else ('http://localhost:' ~ port)", $this->vars));
        self::assertSame('https://x.org', Expression::evaluate("('https://' ~ domain) if domain != '' else 'no'", ['domain' => 'x.org']));
        self::assertTrue(Expression::evaluate("not (facts.systemd and facts.root)", $this->vars));
        self::assertTrue(Expression::evaluate("'a' in list and port == 8087", $this->vars));
        self::assertFalse(Expression::evaluate("'c' in ['a', 'b']", $this->vars));
    }

    public function testUnknownVariablesAndGarbageAreErrors(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Expression::evaluate('nope.x', $this->vars);
    }

    public function testNoFunctionCalls(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Expression::evaluate("system('id')", $this->vars);
    }
}
