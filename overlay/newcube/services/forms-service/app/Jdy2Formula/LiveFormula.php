<?php

namespace App\Jdy2Formula;

/**
 * 「实时计算」公式（{标签} 写法，只有 LEN、CONCAT、ROUND、IF 和加减乘除、比较）。
 * 逐条对应电脑端 features/formula-editor/runtime/formula-evaluator.ts。
 */
final class LiveFormula
{
    /** @var list<array{0: string, 1: mixed}> */
    private array $tokens = [];

    private int $pos = 0;

    private int $depth = 0;

    /**
     * @param  array<string, mixed>  $model
     * @param  array<string, string>  $labels  标签 → 字段 id
     * @return array{0: bool, 1: mixed} 能不能算、结果（null = 有一项没填）
     */
    public static function evaluate(string $formula, array $model, array $labels): array
    {
        $raw = Js::trim($formula);
        if ($raw === '') {
            return [false, null];
        }
        foreach (FormulaText::braceLabels($raw) as $label) {
            if (! isset($labels[$label])) {
                return [false, null];
            }
            if (self::blank($model[$labels[$label]] ?? null)) {
                return [true, null];
            }
        }
        $expr = '';
        $i = 0;
        while (($open = strpos($raw, '{', $i)) !== false) {
            $expr .= substr($raw, $i, $open - $i);
            $close = strpos($raw, '}', $open + 1);
            $key = $close === false ? null : ($labels[Js::trim(substr($raw, $open + 1, $close - $open - 1))] ?? null);
            if ($key === null) {
                return [false, null];
            }
            $v = $model[$key] ?? null;
            if (self::blank($v)) {
                return [true, null];
            }
            $expr .= Js::isNum($v) && is_finite((float) $v) ? Js::str($v) : (is_bool($v) ? Js::str($v) : Js::json(Js::str($v)));
            $i = $close + 1;
        }
        $expr = Js::trim($expr.substr($raw, $i));
        if ($expr === '' || strpbrk($expr, '{}') !== false) {
            return [false, null];
        }
        try {
            $p = new self;
            $p->tokenize($expr);
            $v = $p->comparison();
            if ($p->pos < count($p->tokens)) {
                return [false, null];
            }
        } catch (\DomainException) {
            return [false, null];
        }
        if (is_bool($v)) {
            return [true, $v ? 1.0 : 0.0];
        }
        if (is_float($v) && ! is_finite($v)) {
            return [false, null];
        }

        return [true, $v];
    }

    private static function blank(mixed $v): bool
    {
        return Js::nil($v) || (is_string($v) && Js::trim($v) === '');
    }

    private function tokenize(string $e): void
    {
        $n = strlen($e);
        for ($i = 0; $i < $n;) {
            $c = $e[$i];
            if (preg_match('/\G['.Js::WS.']+/u', $e, $m, 0, $i) === 1) {
                $i += strlen($m[0]);
            } elseif ($c === '(' || $c === ')' || $c === ',') {
                $this->tokens[] = [$c, null];
                $i++;
            } elseif ($c === '"') {
                $s = '';
                for ($i++; $i < $n && $e[$i] !== '"'; $i++) {
                    if ($e[$i] === '\\' && $i + 1 < $n) {
                        $i++;
                    }
                    $s .= $e[$i];
                }
                $i++;
                $this->tokens[] = ['text', $s];
            } elseif (in_array(substr($e, $i, 2), ['>=', '<=', '==', '!='], true)) {
                $this->tokens[] = ['op', substr($e, $i, 2)];
                $i += 2;
            } elseif (str_contains('+-*/><', $c)) {
                $this->tokens[] = ['op', $c];
                $i++;
            } elseif (($len = strspn($e, '0123456789.', $i)) > 0) {
                $v = Js::numOf(substr($e, $i, $len));
                if (! is_finite($v)) {
                    throw new \DomainException;
                }
                $this->tokens[] = ['num', $v];
                $i += $len;
            } elseif (preg_match('/\G[A-Za-z_][A-Za-z0-9_]*/', $e, $m, 0, $i) === 1 && in_array($m[0], ['LEN', 'CONCAT', 'ROUND', 'IF'], true)) {
                $this->tokens[] = ['fn', $m[0]];
                $i += strlen($m[0]);
            } else {
                throw new \DomainException;
            }
        }
    }

    private function peek(string $kind, string ...$values): bool
    {
        $t = $this->tokens[$this->pos] ?? null;

        return $t !== null && $t[0] === $kind && ($values === [] || in_array($t[1], $values, true));
    }

    private function take(string $kind): void
    {
        if (! $this->peek($kind)) {
            throw new \DomainException;
        }
        $this->pos++;
    }

    private static function num(mixed $v): float
    {
        $n = Js::numOf($v);
        if (! is_finite($n)) {
            throw new \DomainException;
        }

        return $n;
    }

    private function comparison(): mixed
    {
        if (++$this->depth > 200) {
            throw new CannotCompute(CannotCompute::TOO_HEAVY);
        }
        $l = $this->additive();
        while ($this->peek('op', '>', '<', '>=', '<=', '==', '!=')) {
            $op = $this->tokens[$this->pos++][1];
            $l = self::compare($op, $l, $this->additive());
        }
        $this->depth--;

        return $l;
    }

    private static function compare(string $op, mixed $l, mixed $r): bool
    {
        $numeric = static fn (mixed $v): bool => is_float($v) || (is_string($v) && Js::trim($v) !== '');
        if ($numeric($l) && $numeric($r)) {
            $a = self::num($l);
            $b = self::num($r);

            return match ($op) {
                '>' => $a > $b, '<' => $a < $b, '>=' => $a >= $b, '<=' => $a <= $b, '==' => $a === $b || $a == $b, default => $a != $b,
            };
        }
        if ($op !== '==' && $op !== '!=') {
            throw new \DomainException;
        }

        return (Js::str($l) === Js::str($r)) === ($op === '==');
    }

    private function additive(): mixed
    {
        $l = $this->multiplicative();
        while ($this->peek('op', '+', '-')) {
            $op = $this->tokens[$this->pos++][1];
            $r = self::num($this->multiplicative());
            $l = $op === '+' ? self::num($l) + $r : self::num($l) - $r;
        }

        return $l;
    }

    private function multiplicative(): mixed
    {
        $l = $this->unary();
        while ($this->peek('op', '*', '/')) {
            $op = $this->tokens[$this->pos++][1];
            $r = self::num($this->unary());
            $l = $op === '*' ? self::num($l) * $r : fdiv(self::num($l), $r);
        }

        return $l;
    }

    private function unary(): mixed
    {
        if ($this->peek('op', '+', '-')) {
            $op = $this->tokens[$this->pos++][1];
            $v = self::num($this->unary());

            return $op === '-' ? -$v : $v;
        }

        return $this->primary();
    }

    private function primary(): mixed
    {
        $t = $this->tokens[$this->pos] ?? null;
        if ($t === null) {
            throw new \DomainException;
        }
        $this->pos++;
        if ($t[0] === 'num' || $t[0] === 'text') {
            return $t[1];
        }
        if ($t[0] === '(') {
            $v = $this->comparison();
            $this->take(')');

            return $v;
        }
        if ($t[0] !== 'fn') {
            throw new \DomainException;
        }
        $this->take('(');
        $args = [];
        if (! $this->peek(')')) {
            $args[] = $this->comparison();
            while ($this->peek(',')) {
                $this->pos++;
                $args[] = $this->comparison();
            }
        }
        $this->take(')');

        return self::call($t[1], $args);
    }

    private static function call(string $fn, array $a): mixed
    {
        $want = ['LEN' => 1, 'ROUND' => 2, 'IF' => 3][$fn] ?? count($a);
        if (count($a) !== $want) {
            throw new \DomainException;
        }
        switch ($fn) {
            case 'LEN':
                return (float) Js::len16(Js::str($a[0]));
            case 'CONCAT':
                return implode('', array_map(Js::str(...), $a));
            case 'ROUND':
                $x = self::num($a[0]);
                $d = self::num($a[1]);
                $factor = 10.0 ** max(0, min(20, (int) ($d < 0 ? ceil(max($d, -99)) : floor(min($d, 99)))));

                return Js::round($x * $factor) / $factor;
            default: // IF
                $yes = is_bool($a[0]) ? $a[0] : (is_float($a[0]) ? $a[0] != 0 && is_finite($a[0]) : $a[0] !== '');

                return $yes ? $a[1] : $a[2];
        }
    }
}
