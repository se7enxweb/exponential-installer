<?php

declare(strict_types=1);

namespace Exponential\Installer\Recipe;

/**
 * The template and condition language of recipes, deliberately tiny and side-effect free:
 * - `{{ name }}` and `{{ facts.os }}` in strings are replaced by values;
 * - a whole-string `{{ ... }}` keeps the value's type (bool, int, list);
 * - expressions: literals ('x', "x", 12, true, false, null), dotted names, ==, !=, in, not, and, or, ( ).
 * No function calls, no arithmetic, no access to anything but the given variables.
 */
final class Expression
{
    /** @param array<string,mixed> $vars */
    public static function render(mixed $value, array $vars): mixed
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = self::render($v, $vars);
            }
            return $out;
        }
        if (!is_string($value) || !str_contains($value, '{{')) {
            return $value;
        }
        if (preg_match('/^\{\{(.*?)\}\}$/s', $value, $m) && !str_contains($m[1], '{{')) {
            return self::evaluate($m[1], $vars);
        }
        return preg_replace_callback('/\{\{(.*?)\}\}/s', static function (array $m) use ($vars): string {
            $v = self::evaluate($m[1], $vars);
            return is_bool($v) ? ($v ? 'true' : 'false') : (is_scalar($v) || $v === null ? (string) $v : json_encode($v));
        }, $value);
    }

    /** @param array<string,mixed> $vars */
    public static function evaluate(string $expr, array $vars): mixed
    {
        $tokens = self::tokenize($expr);
        $pos = 0;
        $value = self::parseConditional($tokens, $pos, $vars);
        if ($pos !== count($tokens)) {
            throw new \InvalidArgumentException("Unexpected '" . $tokens[$pos][1] . "' in expression: $expr");
        }
        return $value;
    }

    /** @return list<array{0:string,1:string}> */
    private static function tokenize(string $expr): array
    {
        $tokens = [];
        $re = '/\s*(?:(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*")|(==|!=|~|\(|\)|\[|\]|,)|(-?\d+(?:\.\d+)?)|([A-Za-z_][A-Za-z0-9_.-]*))/A';
        $offset = 0;
        $len = strlen($expr);
        while ($offset < $len) {
            if (trim(substr($expr, $offset)) === '') {
                break;
            }
            if (!preg_match($re, $expr, $m, 0, $offset)) {
                throw new \InvalidArgumentException("Cannot read expression at '" . substr($expr, $offset) . "'");
            }
            $offset += strlen($m[0]);
            if (($m[1] ?? '') !== '') {
                $tokens[] = ['str', stripcslashes(substr($m[1], 1, -1))];
            } elseif (($m[2] ?? '') !== '') {
                $tokens[] = ['op', $m[2]];
            } elseif (($m[3] ?? '') !== '') {
                $tokens[] = ['num', $m[3]];
            } else {
                $word = $m[4];
                $tokens[] = in_array($word, ['and', 'or', 'not', 'in', 'if', 'else'], true) ? ['op', $word] : ['name', $word];
            }
        }
        return $tokens;
    }

    /** a if cond else b (the else part is required) */
    private static function parseConditional(array $t, int &$p, array $vars): mixed
    {
        $value = self::parseOr($t, $p, $vars);
        if (isset($t[$p]) && $t[$p] === ['op', 'if']) {
            $p++;
            $cond = self::parseOr($t, $p, $vars);
            self::expect($t, $p, 'else');
            $else = self::parseConditional($t, $p, $vars);
            return $cond ? $value : $else;
        }
        return $value;
    }

    private static function parseOr(array $t, int &$p, array $vars): mixed
    {
        $left = self::parseAnd($t, $p, $vars);
        while (isset($t[$p]) && $t[$p] === ['op', 'or']) {
            $p++;
            $right = self::parseAnd($t, $p, $vars);
            $left = (bool) $left || (bool) $right;
        }
        return $left;
    }

    private static function parseAnd(array $t, int &$p, array $vars): mixed
    {
        $left = self::parseNot($t, $p, $vars);
        while (isset($t[$p]) && $t[$p] === ['op', 'and']) {
            $p++;
            $right = self::parseNot($t, $p, $vars);
            $left = (bool) $left && (bool) $right;
        }
        return $left;
    }

    private static function parseNot(array $t, int &$p, array $vars): mixed
    {
        if (isset($t[$p]) && $t[$p] === ['op', 'not']) {
            $p++;
            return !self::parseNot($t, $p, $vars);
        }
        return self::parseCompare($t, $p, $vars);
    }

    private static function parseCompare(array $t, int &$p, array $vars): mixed
    {
        $left = self::parseConcat($t, $p, $vars);
        if (isset($t[$p]) && $t[$p][0] === 'op' && in_array($t[$p][1], ['==', '!=', 'in'], true)) {
            $op = $t[$p][1];
            $p++;
            $right = self::parseConcat($t, $p, $vars);
            return match ($op) {
                '==' => $left == $right,
                '!=' => $left != $right,
                'in' => is_array($right) ? in_array($left, $right, false) : (is_string($right) && is_string($left) && str_contains($right, $left)),
            };
        }
        return $left;
    }

    private static function parseConcat(array $t, int &$p, array $vars): mixed
    {
        $left = self::parseAtom($t, $p, $vars);
        while (isset($t[$p]) && $t[$p] === ['op', '~']) {
            $p++;
            $left = self::str($left) . self::str(self::parseAtom($t, $p, $vars));
        }
        return $left;
    }

    private static function str(mixed $v): string
    {
        return is_bool($v) ? ($v ? 'true' : 'false') : (is_scalar($v) || $v === null ? (string) $v : (string) json_encode($v));
    }

    private static function parseAtom(array $t, int &$p, array $vars): mixed
    {
        $tok = $t[$p] ?? null;
        if ($tok === null) {
            throw new \InvalidArgumentException('Expression ends too early');
        }
        $p++;
        if ($tok === ['op', '(']) {
            $v = self::parseConditional($t, $p, $vars);
            self::expect($t, $p, ')');
            return $v;
        }
        if ($tok === ['op', '[']) {
            $list = [];
            while (!(isset($t[$p]) && $t[$p] === ['op', ']'])) {
                $list[] = self::parseAtom($t, $p, $vars);
                if (isset($t[$p]) && $t[$p] === ['op', ',']) {
                    $p++;
                }
                if (!isset($t[$p])) {
                    throw new \InvalidArgumentException('Unclosed list');
                }
            }
            $p++;
            return $list;
        }
        return match ($tok[0]) {
            'str' => $tok[1],
            'num' => str_contains($tok[1], '.') ? (float) $tok[1] : (int) $tok[1],
            'name' => match ($tok[1]) {
                'true' => true,
                'false' => false,
                'null' => null,
                default => self::lookup($tok[1], $vars),
            },
            default => throw new \InvalidArgumentException("Unexpected '{$tok[1]}'"),
        };
    }

    private static function expect(array $t, int &$p, string $op): void
    {
        if (!isset($t[$p]) || $t[$p] !== ['op', $op]) {
            throw new \InvalidArgumentException("Expected '$op'");
        }
        $p++;
    }

    private static function lookup(string $name, array $vars): mixed
    {
        $node = $vars;
        foreach (explode('.', $name) as $part) {
            if (!is_array($node) || !array_key_exists($part, $node)) {
                throw new \InvalidArgumentException("Unknown variable '$name'");
            }
            $node = $node[$part];
        }
        return $node;
    }
}
