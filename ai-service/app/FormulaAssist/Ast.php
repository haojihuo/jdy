<?php

namespace App\FormulaAssist;

/**
 * 公式文本 → 语法树。只用来检查和解释，不在这里计算（计算只有公式引擎一处）。
 *
 * 节点：num{v} str{v} ref{v} call{n,a[]} bin{o,l,r} neg{e} cmp{o,l,r}；hole{v} 只出现在写法模板里。
 */
final class Ast
{
    /** @var list<array{t: string, v: string, s: int, e: int}> */
    private array $tokens = [];

    private int $i = 0;

    private int $depth = 0;

    /** @return array<string, mixed> @throws AssistException */
    public static function parse(string $formula): array
    {
        $p = new self;
        $p->tokens = self::lex($formula);
        if ($p->tokens === []) {
            throw new AssistException('公式是空的');
        }
        $node = $p->comparison();
        if ($p->i < count($p->tokens)) {
            throw new AssistException('公式写得不完整，或者多了东西');
        }

        return $node;
    }

    /** @return list<array{t: string, v: string, s: int, e: int}> 位置按字节 */
    public static function lex(string $s): array
    {
        $out = [];
        $n = strlen($s);
        for ($i = 0; $i < $n;) {
            $c = $s[$i];
            if (ctype_space($c)) {
                $i++;

                continue;
            }
            if ($c === '[') {
                $end = $i + 1;
                for ($d = 1; $end < $n && $d > 0; $end++) {
                    $d += $s[$end] === '[' ? 1 : ($s[$end] === ']' ? -1 : 0);
                }
                if ($d !== 0) {
                    throw new AssistException('公式里的方括号没有成对');
                }
                $out[] = ['t' => 'ref', 'v' => trim(substr($s, $i + 1, $end - $i - 2)), 's' => $i, 'e' => $end];
                $i = $end;

                continue;
            }
            if ($c === '"' || $c === "'") {
                $end = strpos($s, $c, $i + 1);
                if ($end === false) {
                    throw new AssistException('公式里的引号没有成对');
                }
                $v = substr($s, $i + 1, $end - $i - 1);
                if (str_contains($v, '\\')) {
                    throw new AssistException('公式里的文字不能带反斜杠');
                }
                $out[] = ['t' => 'str', 'v' => $v, 's' => $i, 'e' => $end + 1];
                $i = $end + 1;

                continue;
            }
            if ($c === '{' && preg_match('/\G\{([a-z]+)\}/', $s, $m, 0, $i) === 1) {
                $out[] = ['t' => 'hole', 'v' => $m[1], 's' => $i, 'e' => $i + strlen($m[0])];
                $i += strlen($m[0]);

                continue;
            }
            if (preg_match('/\G(?:\d+(?:\.\d+)?|\.\d+)/', $s, $m, 0, $i) === 1) {
                $out[] = ['t' => 'num', 'v' => $m[0], 's' => $i, 'e' => $i + strlen($m[0])];
                $i += strlen($m[0]);

                continue;
            }
            if (preg_match('/\G[A-Za-z_][A-Za-z0-9_]*/', $s, $m, 0, $i) === 1) {
                $out[] = ['t' => 'name', 'v' => strtoupper($m[0]), 's' => $i, 'e' => $i + strlen($m[0])];
                $i += strlen($m[0]);

                continue;
            }
            if (preg_match('/\G(?:>=|<=|<>|!=|==|[-+*\/(),><=])/', $s, $m, 0, $i) === 1) {
                $out[] = ['t' => 'op', 'v' => $m[0], 's' => $i, 'e' => $i + strlen($m[0])];
                $i += strlen($m[0]);

                continue;
            }
            throw new AssistException('公式里有不认识的符号「'.mb_substr(mb_strcut($s, $i, 4), 0, 1).'」');
        }

        return $out;
    }

    private function peek(string ...$ops): bool
    {
        $t = $this->tokens[$this->i] ?? null;

        return $t !== null && $t['t'] === 'op' && in_array($t['v'], $ops, true);
    }

    private function comparison(): array
    {
        if (++$this->depth > 40) {
            throw new AssistException('公式套得太深了');
        }
        $l = $this->sum();
        if ($this->peek('>', '<', '>=', '<=', '=', '==', '!=', '<>')) {
            $o = $this->tokens[$this->i++]['v'];
            $l = ['k' => 'cmp', 'o' => ['==' => '=', '<>' => '!='][$o] ?? $o, 'l' => $l, 'r' => $this->sum()];
        }
        $this->depth--;

        return $l;
    }

    private function sum(): array
    {
        $l = $this->product();
        while ($this->peek('+', '-')) {
            $o = $this->tokens[$this->i++]['v'];
            $l = ['k' => 'bin', 'o' => $o, 'l' => $l, 'r' => $this->product()];
        }

        return $l;
    }

    private function product(): array
    {
        $l = $this->unary();
        while ($this->peek('*', '/')) {
            $o = $this->tokens[$this->i++]['v'];
            $l = ['k' => 'bin', 'o' => $o, 'l' => $l, 'r' => $this->unary()];
        }

        return $l;
    }

    private function unary(): array
    {
        if ($this->peek('-')) {
            $this->i++;
            $e = $this->unary();

            return $e['k'] === 'num' ? ['k' => 'num', 'v' => str_starts_with($e['v'], '-') ? substr($e['v'], 1) : '-'.$e['v']] : ['k' => 'neg', 'e' => $e];
        }

        return $this->atom();
    }

    private function atom(): array
    {
        $t = $this->tokens[$this->i++] ?? null;
        if ($t === null) {
            throw new AssistException('公式没有写完');
        }
        if (in_array($t['t'], ['num', 'str', 'ref', 'hole'], true)) {
            return ['k' => $t['t'], 'v' => $t['v']];
        }
        if ($t['t'] === 'op' && $t['v'] === '(') {
            $e = $this->comparison();
            $this->expect(')');

            return $e;
        }
        if ($t['t'] === 'name') {
            $this->expect('(');
            $args = [];
            if (! $this->peek(')')) {
                do {
                    $args[] = $this->comparison();
                } while ($this->peek(',') && ++$this->i);
            }
            $this->expect(')');

            return ['k' => 'call', 'n' => $t['v'], 'a' => $args];
        }
        throw new AssistException('公式在「'.$t['v'].'」附近写错了');
    }

    private function expect(string $op): void
    {
        if (! $this->peek($op)) {
            throw new AssistException('公式里的括号没有成对');
        }
        $this->i++;
    }

    /**
     * 拿写法模板去对：对上了回各个空填的是什么（节点），对不上回 null。
     *
     * @return array<string, array<string, mixed>>|null
     */
    public static function match(array $tpl, array $node, array $bind = []): ?array
    {
        if ($tpl['k'] === 'hole') {
            if (isset($bind[$tpl['v']])) {
                return $bind[$tpl['v']] == $node ? $bind : null;
            }
            $bind[$tpl['v']] = $node;

            return $bind;
        }
        if ($tpl['k'] !== $node['k']) {
            return null;
        }
        switch ($tpl['k']) {
            case 'call':
                if ($tpl['n'] !== $node['n'] || count($tpl['a']) !== count($node['a'])) {
                    return null;
                }
                foreach ($tpl['a'] as $i => $a) {
                    if (($bind = self::match($a, $node['a'][$i], $bind)) === null) {
                        return null;
                    }
                }

                return $bind;
            case 'bin':
            case 'cmp':
                if ($tpl['o'] !== $node['o'] || ($bind = self::match($tpl['l'], $node['l'], $bind)) === null) {
                    return null;
                }

                return self::match($tpl['r'], $node['r'], $bind);
            case 'neg':
                return self::match($tpl['e'], $node['e'], $bind);
            default:
                return $tpl['v'] === $node['v'] ? $bind : null;
        }
    }

    /**
     * 语法树 → 公式文本，写成引擎一定算得对的样子：
     *  - 函数的参数是一段加减乘除、又以函数开头时（IF(x,ROUND(a,0)+1,0)），引擎只算那个函数、把后面的丢掉，
     *    整段加上括号就对了。手写公式也有这个问题，见 product/smart-handoff/E2.md。
     */
    public static function render(array $n): string
    {
        switch ($n['k']) {
            case 'num': return $n['v'];
            case 'str': return str_contains($n['v'], '"') ? "'{$n['v']}'" : '"'.$n['v'].'"';
            case 'ref': return '['.$n['v'].']';
            case 'hole': return '{'.$n['v'].'}';
            case 'neg': return '-1*'.self::paren($n['e'], 2);
            case 'cmp': return self::render($n['l']).$n['o'].self::render($n['r']);
            case 'call':
                return $n['n'].'('.implode(',', array_map(static fn (array $a): string => $a['k'] === 'bin' && self::startsWithCall($a) ? '('.self::render($a).')' : self::render($a), $n['a'])).')';
        }
        $mul = in_array($n['o'], ['*', '/'], true);
        // 减、除的右边同级也要括号；加、乘的右边同级去掉括号结果一样，但保留原来的算法顺序更稳妥
        return self::paren($n['l'], $mul ? 2 : 1).$n['o'].self::paren($n['r'], $mul ? 3 : 2);
    }

    /** 只有真的会被引擎算漏的公式才改写，其余（包括看不懂的）原样还回去。给 AI 生成系统用 */
    public static function engineSafe(string $formula): string
    {
        try {
            $ast = self::parse($formula);
        } catch (AssistException) {
            return $formula;
        }
        $hit = false;
        self::walk($ast, static function (array $n) use (&$hit): void {
            foreach ($n['a'] ?? [] as $a) {
                $hit = $hit || ($a['k'] === 'bin' && self::startsWithCall($a));
            }
        });

        // 本来就加了括号的，语法树里看不出来：改写后和原文一样就等于没改
        return $hit ? self::render($ast) : $formula;
    }

    private static function paren(array $n, int $need): string
    {
        $level = $n['k'] === 'bin' ? (in_array($n['o'], ['*', '/'], true) ? 2 : 1) : ($n['k'] === 'cmp' ? 0 : 3);
        if ($n['k'] === 'neg') {
            $level = 2;
        }

        return $level < $need ? '('.self::render($n).')' : self::render($n);
    }

    private static function startsWithCall(array $n): bool
    {
        while ($n['k'] === 'bin') {
            $n = $n['l'];
        }

        return $n['k'] === 'call';
    }

    /** 深度优先走一遍 */
    public static function walk(array $node, callable $fn): void
    {
        $fn($node);
        foreach ($node['a'] ?? [] as $a) {
            self::walk($a, $fn);
        }
        foreach (['l', 'r', 'e'] as $k) {
            if (isset($node[$k])) {
                self::walk($node[$k], $fn);
            }
        }
    }

    /** 公式里引用到的写法，按出现顺序去重 @return list<string> */
    public static function refs(array $node): array
    {
        $out = [];
        self::walk($node, static function (array $n) use (&$out): void {
            if ($n['k'] === 'ref' && ! in_array($n['v'], $out, true)) {
                $out[] = $n['v'];
            }
        });

        return $out;
    }
}
