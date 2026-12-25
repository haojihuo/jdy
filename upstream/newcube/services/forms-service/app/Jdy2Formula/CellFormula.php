<?php

namespace App\Jdy2Formula;

/**
 * 「默认值公式」的求值。逐个函数对应电脑端
 * views/basic-settings/data-factory/utils/cleanNodePreview.ts，函数名、判断先后、出错时的取值都照原样，
 * 包括看起来奇怪的地方（例如只有日期的文字按 0 时区认、四舍五入的正好一半往大的方向进）。
 * 不要在这里「顺手改正」：算得和电脑端不一样，就会误拦正常的提交。
 */
final class CellFormula
{
    private const REF = '/^\[[^\]]+\]$/Du';

    private const MAX_TEXT = 1048576;

    public bool $usedNow = false;

    private int $ops = 0;

    /** 刚算过的开头那个函数，紧接着算整段时直接用，不重复算 @var array{0: string, 1: array<string, mixed>, 2: mixed}|null */
    private ?array $leading = null;

    /** @var array<string, string>|null */
    private static ?array $pinyin = null;

    /**
     * @param  float  $nowMs  「现在」，毫秒
     * @param  float  $deadline  最晚算到什么时候（hrtime 秒）
     * @param  (callable(): float)|null  $random  只有对照测试给
     */
    public function __construct(
        private readonly JsDate $dates,
        private readonly float $nowMs,
        private readonly float $deadline = INF,
        private readonly mixed $random = null,
    ) {}

    /** 返回 null / Undef 表示没有结果 */
    public function evaluate(string $expression, array $row, string $resultType): mixed
    {
        $expr = Js::trim($expression);
        if ($expr === '') {
            return null;
        }
        if ($resultType === 'string' && $this->isPlainText($expr)) {
            return $expr[0] === "'" || $expr[0] === '"' ? self::stripQuotes($expr) : $expr;
        }

        if (str_contains($expr, '&') && ! $this->isPlainText($expr) && self::scan($expr)['ampersand']) {
            return ''; // 不支持用 & 连接文字，和电脑端一样留空
        }

        return $this->arith($expr, $row);
    }

    public static function numberish(mixed $v): float
    {
        if (Js::nil($v)) {
            return 0.0;
        }
        if (is_bool($v)) {
            return $v ? 1.0 : 0.0;
        }
        if (Js::isNum($v)) {
            $v = (float) $v;

            return is_finite($v) ? $v : 0.0;
        }
        $s = Js::trim(Js::str($v));
        if ($s === '') {
            return 0.0;
        }
        if (preg_match('/^(-?[\d.,]+)['.Js::WS.']*[%％]$/Du', $s, $m) === 1) {
            $n = Js::numOf(str_replace(',', '', $m[1]));

            return is_finite($n) ? $n / 100 : 0.0;
        }
        $n = Js::numOf(str_replace(',', '', $s));

        return is_finite($n) ? $n : 0.0;
    }

    private function tick(int $cost = 1): void
    {
        $this->ops += $cost;
        if (($this->ops & 0xFF) < $cost && hrtime(true) / 1e9 > $this->deadline) {
            throw new CannotCompute(CannotCompute::TOO_HEAVY);
        }
    }

    private static function get(array $row, string $field): mixed
    {
        $f = Js::trim($field);

        return $f === '' ? null : ($row[$f] ?? null);
    }

    private function isPlainText(string $t): bool
    {
        if ($t[0] === "'" || $t[0] === '"') {
            return true;
        }

        return preg_match('/\[[^\]]+\]/u', $t) !== 1
            && preg_match('/[A-Za-z_\x{4E00}-\x{9FFF}][\w\x{4E00}-\x{9FFF}]*['.Js::WS.']*\(/u', $t) !== 1
            && preg_match('/^[\d.+\-*\/()'.Js::WS.']+$/Du', $t) !== 1;
    }

    private static function isRef(string $t): bool
    {
        return $t !== '' && $t[0] === '[' && preg_match(self::REF, $t) === 1;
    }

    private static function numberToken(float $f): string
    {
        if (! is_finite($f)) {
            return '0';
        }
        $s = preg_replace('/\.?0+$/D', '', Js::toFixed($f, 12)) ?? '0';

        return $s === '' || $s === '-' ? '0' : $s;
    }

    private function numeric(string $expr, array $row): float
    {
        $e = preg_replace_callback('/\[['.Js::WS.']*([^\]]+?)['.Js::WS.']*\]/u',
            static fn (array $m): string => self::numberToken(self::numberish(self::get($row, $m[1]))), Js::trim($expr)) ?? '';
        $e = preg_replace('/['.Js::WS.']+/u', '', $e) ?? '';
        if ($e === '' || preg_match('/^[0-9+\-*\/().]+$/D', $e) !== 1) {
            return 0.0;
        }
        $i = 0;
        $v = $this->addSub($e, $i);

        return $i < strlen($e) ? 0.0 : $v;
    }

    private function addSub(string $s, int &$i): float
    {
        $v = $this->mulDiv($s, $i);
        while ($i < strlen($s) && ($s[$i] === '+' || $s[$i] === '-')) {
            $op = $s[$i++];
            $r = $this->mulDiv($s, $i);
            $v = $op === '+' ? $v + $r : $v - $r;
        }

        return $v;
    }

    private function mulDiv(string $s, int &$i): float
    {
        $v = $this->unary($s, $i);
        while ($i < strlen($s) && ($s[$i] === '*' || $s[$i] === '/')) {
            $op = $s[$i++];
            $r = $this->unary($s, $i);
            $v = $op === '*' ? $v * $r : ($r != 0 ? fdiv($v, $r) : 0.0);
        }

        return $v;
    }

    private function unary(string $s, int &$i): float
    {
        $neg = false;
        while ($i < strlen($s) && ($s[$i] === '-' || $s[$i] === '+')) {
            $neg = $s[$i++] === '-' ? ! $neg : $neg;
        }
        $v = $this->primary($s, $i);

        return $neg ? -$v : $v;
    }

    private function primary(string $s, int &$i): float
    {
        $this->tick();
        if ($i >= strlen($s)) {
            return 0.0;
        }
        if ($s[$i] === '(') {
            $i++;
            $v = $this->addSub($s, $i);
            if ($i < strlen($s) && $s[$i] === ')') {
                $i++;
            }

            return $v;
        }
        $n = strspn($s, '0123456789.', $i);
        if ($n === 0) {
            return 0.0;
        }
        $v = Js::numOf(substr($s, $i, $n));
        $i += $n;

        return is_nan($v) ? 0.0 : $v;
    }

    /** 数字参数：里面有函数时按完整公式算，如 INT(SUM([甲],1)/3)；没有函数的算法不变 */
    private function numericArg(string $expr, array $row): float
    {
        return preg_match('/[A-Za-z_]\w*\(/', preg_replace('/\[[^\]]*\]/', '', $expr) ?? '') === 1
            ? $this->number($expr, $row)
            : $this->numeric($expr, $row);
    }

    /**
     * 最外层（引号、[字段]、括号里面都不算）有没有函数、有没有比较；& 不分层
     *
     * @return array{call: bool, compare: bool, ampersand: bool}
     */
    private static function scan(string $s): array
    {
        $found = ['call' => false, 'compare' => false, 'ampersand' => false];
        $depth = 0;
        $n = strlen($s);
        for ($i = 0; $i < $n; $i++) {
            $c = $s[$i];
            if ($c === "'" || $c === '"') {
                for ($i++; $i < $n && ! ($s[$i] === $c && $s[$i - 1] !== '\\'); $i++);
            } elseif ($c === '[') {
                $i = strpos($s, ']', $i) ?: $i;
            } elseif ($c === '(') {
                $found['call'] = $found['call'] || ($depth === 0 && $i > 0 && preg_match('/\w/', $s[$i - 1]) === 1);
                $depth++;
            } elseif ($c === ')') {
                $depth = max(0, $depth - 1);
            } elseif ($c === '&') {
                $found['ampersand'] = true;
            } elseif ($depth === 0 && ($c === '>' || $c === '<' || $c === '=')) {
                $found['compare'] = true;
            }
        }

        return $found;
    }

    /** 有函数参与的比较，如 SUM([甲],1)>3：当结果用时是「是 / 否」 */
    private static function isCallComparison(string $t): bool
    {
        if (self::findOp($t, '>') === null && self::findOp($t, '<') === null && self::findOp($t, '=') === null) {
            return false;
        }
        $found = self::scan($t);

        return $found['call'] && $found['compare'];
    }

    /**
     * 以函数开头、后面还接着东西的一段，如 ROUND([甲]/3,0)+1、SUM([甲],1)>3：要整段一起算，不能只算开头那个函数。
     * 开头的函数算出来是文字或日期（不是数字）时，加减乘除没有意义，仍按原来的办法处理。
     */
    private function continuesAfterCall(string $t, array $row): bool
    {
        if (preg_match('/^[A-Za-z_]\w*\(/', $t) !== 1 || strpbrk($t, '+-*/<>=') === false) {
            return false;
        }
        if (self::isCallComparison($t)) {
            return true;
        }
        $last = strlen($t) - 1;
        if ((self::lastBinary($t, '+-') ?? $last) >= $last && (self::lastBinary($t, '*/') ?? $last) >= $last) {
            return false;
        }
        $depth = 0;
        for ($end = (int) strpos($t, '('); $end < $last; $end++) {
            $depth += $t[$end] === '(' ? 1 : ($t[$end] === ')' ? -1 : 0);
            if ($depth === 0) {
                break;
            }
        }
        $text = substr($t, 0, $end + 1);
        $value = $this->atomic($text, $row);
        if (is_string($value) && Js::trim($value) !== '' && ! self::isNumberText($value)) {
            return false;
        }
        $this->leading = [$text, $row, $value];

        return true;
    }

    private static function isNumberText(string $value): bool
    {
        $s = preg_replace('/['.Js::WS.']*[%％]$/Du', '', str_replace(',', '', Js::trim($value))) ?? '';

        return $s !== '' && is_finite(Js::numOf($s));
    }

    /** 某个函数最外层括号里的内容；括号不全时为空 */
    private static function inner(string $expr, string $fn): string
    {
        $at = stripos($expr, $fn);
        if ($at === false) {
            return '';
        }
        $open = $at + strlen($fn);
        $n = strlen($expr);
        if ($open >= $n || $expr[$open] !== '(') {
            return '';
        }
        $depth = 0;
        for ($i = $open; $i < $n; $i++) {
            $i += strcspn($expr, '()', $i);
            if ($i >= $n) {
                break;
            }
            $depth += $expr[$i] === '(' ? 1 : -1;
            if ($depth === 0) {
                return substr($expr, $open + 1, $i - $open - 1);
            }
        }

        return '';
    }

    /** @return list<string> */
    private static function split(string $inner): array
    {
        $parts = [];
        $start = 0;
        $depth = 0;
        $quote = null;
        $n = strlen($inner);
        for ($i = 0; $i < $n; $i++) {
            $i += strcspn($inner, $quote ?? "'\"(),", $i);
            if ($i >= $n) {
                break;
            }
            $c = $inner[$i];
            if ($quote !== null) {
                if ($i === 0 || $inner[$i - 1] !== '\\') {
                    $quote = null;
                }
            } elseif ($c === "'" || $c === '"') {
                if ($i === 0 || $inner[$i - 1] !== '\\') {
                    $quote = $c;
                }
            } elseif ($c === '(') {
                $depth++;
            } elseif ($c === ')') {
                $depth = max(0, $depth - 1);
            } elseif ($depth === 0) {
                $parts[] = substr($inner, $start, $i - $start);
                $start = $i + 1;
            }
        }
        if ($start < $n) {
            $parts[] = substr($inner, $start);
        }

        return $parts;
    }

    private static function stripQuotes(string $t): string
    {
        $q = $t[0] ?? '';

        return ($q === "'" || $q === '"') && strlen($t) >= 2 && $t[strlen($t) - 1] === $q ? substr($t, 1, -1) : $t;
    }

    private static function findOp(string $s, string $op): ?int
    {
        if (! str_contains($s, $op)) {
            return null;
        }
        $depth = 0;
        $quote = null;
        $n = strlen($s) - strlen($op);
        for ($i = 0; $i <= $n; $i++) {
            $c = $s[$i];
            if ($quote !== null) {
                if ($c === $quote && $s[$i - 1] !== '\\') {
                    $quote = null;
                }
            } elseif ($c === "'" || $c === '"') {
                $quote = $c;
            } elseif ($c === '(') {
                $depth++;
            } elseif ($c === ')') {
                $depth = max(0, $depth - 1);
            } elseif ($depth === 0 && substr_compare($s, $op, $i, strlen($op)) === 0) {
                return $i;
            }
        }

        return null;
    }

    private static function looseEq(mixed $a, mixed $b): bool
    {
        if (Js::nil($a) || Js::nil($b)) {
            return Js::nil($a) && Js::nil($b);
        }
        if (Js::isNum($a)) {
            $n = Js::numOf($b);
            if (Js::isNum($b) || ! is_nan($n)) {
                return abs((float) $a - $n) < 1e-9;
            }
        }

        return Js::trim(Js::str($a)) === Js::trim(Js::str($b));
    }

    private static function compare(mixed $a, mixed $b): int
    {
        $x = Js::isNum($a) ? (float) $a : Js::numOf(Js::trim(Js::str($a)));
        $y = Js::isNum($b) ? (float) $b : Js::numOf(Js::trim(Js::str($b)));

        return is_finite($x) && is_finite($y) ? $x <=> $y : Js::compareText(Js::str($a), Js::str($b));
    }

    private function operand(string $expr, array $row): mixed
    {
        $e = Js::trim($expr);
        if ($e === '') {
            return null;
        }
        if (self::isRef($e)) {
            return self::get($row, substr($e, 1, -1));
        }
        $n = Js::numOf($e);
        if (is_finite($n)) {
            return $n;
        }

        return $e[0] === "'" || $e[0] === '"' ? self::stripQuotes($e) : $this->arith($e, $row);
    }

    private static function truthy(mixed $v): bool
    {
        if (Js::nil($v)) {
            return false;
        }
        if (is_bool($v)) {
            return $v;
        }
        if (Js::isNum($v)) {
            return abs((float) $v) > 1e-12;
        }
        if (is_string($v)) {
            $s = Js::trim($v);

            return $s !== '' && strtolower($s) !== 'false' && $s !== '0';
        }

        return true;
    }

    private static function test(string $op, mixed $l, mixed $r): bool
    {
        return match ($op) {
            '=', '==' => self::looseEq($l, $r),
            '!=', '<>' => ! self::looseEq($l, $r),
            '>' => self::compare($l, $r) > 0,
            '>=' => self::compare($l, $r) >= 0,
            '<' => self::compare($l, $r) < 0,
            '<=' => self::compare($l, $r) <= 0,
            default => false,
        };
    }

    private function condition(string $cond, array $row): bool
    {
        $c = Js::trim($cond);
        foreach (['>=', '<=', '!=', '<>', '==', '=', '>', '<'] as $op) {
            $at = self::findOp($c, $op);
            if ($at !== null) {
                $l = $this->operand(substr($c, 0, $at), $row);
                $r = $this->operand(substr($c, $at + strlen($op)), $row);

                return self::test($op, $l, $r);
            }
        }

        return self::truthy($this->arith($c, $row));
    }

    private static function isEmpty(mixed $v): bool
    {
        return Js::nil($v) || $v === [] || (is_float($v) && is_nan($v)) || (is_string($v) && Js::trim($v) === '');
    }

    private function hasEmptyText(string $t, array $row): bool
    {
        $inner = Js::trim(self::inner($t, 'HASEMPTYTEXT'));
        if ($inner === '') {
            return false;
        }
        $v = $this->generic($inner, $row);
        if (is_string($v)) {
            $v = json_decode($v, true);
        }
        if (! is_array($v) || ! array_is_list($v)) {
            return false;
        }
        foreach ($v as $x) {
            if (Js::trim($x === null ? '' : Js::str($x)) === '') {
                return true;
            }
        }

        return false;
    }

    /** 逻辑类函数；不是逻辑函数（或算出来就是空）返回 null，由后面的分支接着认 */
    private function logic(string $expr, array $row): mixed
    {
        $t = Js::trim($expr);
        $fn = self::head($t);
        switch ($fn) {
            case 'IFS':
                $p = self::split(self::inner($t, 'IFS'));
                if (count($p) < 2 || count($p) % 2 !== 0) {
                    return null;
                }
                for ($i = 0; $i + 1 < count($p); $i += 2) {
                    if ($this->condition($p[$i], $row)) {
                        return $this->generic($p[$i + 1], $row);
                    }
                }

                return null;
            case 'IF':
                $p = self::split(self::inner($t, 'IF'));
                if (count($p) < 3) {
                    return null;
                }

                return $this->generic($this->condition($p[0], $row) ? $p[1] : $p[2], $row);
            case 'HASEMPTYTEXT':
                return $this->hasEmptyText($t, $row);
            case 'NUMBERCOMPARE':
                $p = self::split(self::inner($t, $fn));

                return $this->numericArg($p[0] ?? '0', $row) > $this->numericArg($p[1] ?? '0', $row);
            case 'TIMECOMPARE':
                $p = self::split(self::inner($t, $fn));
                $a = $this->dates->parse($this->text($p[0] ?? '', $row));
                $b = $this->dates->parse($this->text($p[1] ?? '', $row));

                return $a !== null && $b !== null && $a > $b;
            case 'ISEMPTY':
                return self::isEmpty($this->leadingCall(self::inner($t, $fn), $row));
            case 'ISNULL':
                return Js::nil($this->leadingCall(self::inner($t, $fn), $row));
            case 'GE': case 'GT': case 'LT': case 'NE': case 'EQ':
                $p = self::split(self::inner($t, $fn));
                if (count($p) < 2) {
                    return false;
                }
                $l = $this->generic($p[0], $row);
                $r = $this->generic($p[1], $row);

                return self::test(['GE' => '>=', 'GT' => '>', 'LT' => '<', 'NE' => '!=', 'EQ' => '='][$fn], $l, $r);
            case 'AND':
                $p = self::split(self::inner($t, $fn));
                foreach ($p as $x) {
                    if (! $this->condition($x, $row)) {
                        return false;
                    }
                }

                return $p !== [];
            case 'OR':
                foreach (self::split(self::inner($t, $fn)) as $x) {
                    if ($this->condition($x, $row)) {
                        return true;
                    }
                }

                return false;
            case 'XOR':
                $n = 0;
                foreach (self::split(self::inner($t, $fn)) as $x) {
                    $n += $this->condition($x, $row) ? 1 : 0;
                }

                return $n % 2 === 1;
            case 'NOT':
                return ! $this->condition(self::inner($t, $fn), $row);
            case 'TRUE':
                return true;
            case 'FALSE':
                return false;
            default:
                return null;
        }
    }

    /** 开头的函数名（大写），后面必须紧跟左括号；不是就返回空 */
    private static function head(string $t): string
    {
        $n = strspn($t, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_');

        return $n > 0 && $n < 24 && ($t[$n] ?? '') === '(' ? strtoupper(substr($t, 0, $n)) : '';
    }

    private function int(string $expr, array $row): float
    {
        return Js::round($this->numericArg($expr, $row));
    }

    /** 文本类函数；不是返回 null */
    private function textFn(string $expr, array $row): mixed
    {
        $t = Js::trim($expr);
        $fn = self::head($t);
        $known = ['CONCATENATE', 'ARRAYGET', 'PINYINHEADCHAR', 'REPLACE', 'REPT', 'RMBFORMAT', 'SEARCH', 'SPLIT', 'MID', 'LEFT', 'RIGHT',
            'TEXT', 'TRIM', 'UUID', 'UPPER', 'LOWER', 'LENGTH', 'LEN', 'VALUE'];
        if (! in_array($fn, $known, true)) {
            return null;
        }
        $inner = self::inner($t, $fn);
        $p = self::split($inner);
        switch ($fn) {
            case 'CONCATENATE':
                return $this->concat($p, $row);
            case 'ARRAYGET':
                $raw = $this->text($p[0] ?? '', $row);
                $i = (int) min(1e9, max(1, $this->int($p[1] ?? '1', $row))) - 1;
                $j = json_decode($raw, true);
                if (is_array($j) && array_is_list($j) && ! str_starts_with(Js::trim($raw), '{')) {
                    return isset($j[$i]) ? Js::str($j[$i]) : '';
                }

                return Js::trim(explode(',', $raw)[$i] ?? '');
            case 'PINYINHEADCHAR':
                return self::pinyin($this->text($inner, $row));
            case 'REPLACE':
                $s = mb_str_split($this->text($p[0] ?? '', $row));
                $at = (int) min(1e9, max(1, $this->int($p[1] ?? '1', $row))) - 1;
                $n = (int) min(1e9, max(0, $this->int($p[2] ?? '0', $row)));
                $new = $this->text($p[3] ?? '', $row);

                return implode('', array_slice($s, 0, $at)).$new.implode('', array_slice($s, $at + $n));
            case 'REPT':
                $s = $this->text($p[0] ?? '', $row);
                $n = (int) max(0, min(2000, floor($this->numericArg($p[1] ?? '0', $row))));
                if (strlen($s) * $n > self::MAX_TEXT) {
                    throw new CannotCompute(CannotCompute::TOO_HEAVY);
                }

                return str_repeat($s, $n);
            case 'RMBFORMAT':
                return self::rmb($this->numericArg($inner, $row));
            case 'SEARCH':
                $find = $this->text($p[0] ?? '', $row);
                $within = $this->text($p[1] ?? '', $row);
                $from = isset($p[2]) ? max(1, $this->int($p[2], $row)) : 1;

                return (float) (Js::indexOf16(mb_strtolower($within), mb_strtolower($find), $from - 1) + 1);
            case 'SPLIT':
                $s = $this->text($p[0] ?? '', $row);
                $by = $this->text($p[1] ?? ',', $row);

                return Js::json($by === '' ? [$s] : explode($by, $s));
            case 'MID':
                return $this->middle($p, fn (string $e): float => $this->int($e, $row), $row);
            case 'LEFT':
                $s = mb_str_split($this->text($p[0] ?? '', $row));

                return implode('', array_slice($s, 0, (int) min(1e9, max(0, $this->int($p[1] ?? '0', $row)))));
            case 'RIGHT':
                $s = mb_str_split($this->text($p[0] ?? '', $row));
                $n = (int) min(1e9, max(0, $this->int($p[1] ?? '0', $row)));

                return implode('', array_slice($s, max(0, count($s) - $n)));
            case 'TEXT':
                return $this->format($p, $row);
            case 'TRIM':
                return Js::trim($this->text($inner, $row));
            case 'UUID':
                throw new CannotCompute(CannotCompute::RANDOM);
            case 'UPPER':
                return mb_strtoupper($this->text($inner, $row));
            case 'LOWER':
                return mb_strtolower($this->text($inner, $row));
            case 'VALUE':
                $n = Js::numOf(str_replace(',', '', $this->text($inner, $row)));

                return is_finite($n) ? $n : 0.0;
            default: // LENGTH、LEN
                return (float) mb_strlen($this->text($inner, $row));
        }
    }

    /** @param list<string> $p */
    private function concat(array $p, array $row): string
    {
        $out = '';
        foreach ($p as $x) {
            $out .= $this->text($x, $row);
            if (strlen($out) > self::MAX_TEXT) {
                throw new CannotCompute(CannotCompute::TOO_HEAVY);
            }
        }

        return $out;
    }

    /** MID 和 SUBSTRING：从第几个字起取几个，按 UTF-16 的位置数 */
    private function middle(array $p, callable $int, array $row): string
    {
        $s = $this->text($p[0] ?? '', $row);
        $start = $int($p[1] ?? '1');
        $start = $start > 0 ? $start - 1 : 0;

        return Js::slice16($s, $start, isset($p[2]) ? $start + max(0, $int($p[2])) : null);
    }

    /** @param list<string> $p */
    private function format(array $p, array $row): string
    {
        $raw = $this->text($p[0] ?? '', $row);
        if (count($p) < 2) {
            return $raw;
        }
        $fmt = self::stripQuotes(Js::trim($p[1]));
        $n = Js::numOf(str_replace(',', '', $raw));
        if (! is_finite($n)) {
            return $raw;
        }
        if ($fmt === '0' || $fmt === '0.') {
            return Js::numStr(Js::round($n));
        }
        if ($fmt === '0.00' || $fmt === '0.0') {
            return Js::toFixed($n, 2);
        }

        return str_contains($fmt, '%') ? Js::toFixed($n * 100, 0).'%' : $raw;
    }

    private static function pinyin(string $s): string
    {
        if (self::$pinyin === null) {
            self::$pinyin = [];
            foreach (require __DIR__.'/pinyin.php' as $letter => $chars) {
                foreach (mb_str_split($chars) as $c) {
                    self::$pinyin[$c] = $letter;
                }
            }
        }
        $out = '';
        foreach (mb_str_split($s) as $c) {
            $out .= strlen($c) === 1 && ctype_alpha($c) ? strtoupper($c) : (self::$pinyin[$c] ?? '');
        }

        return $out;
    }

    /** ¥1,234.50；按最短十进制写法取两位，正好一半往绝对值大的方向进 */
    private static function rmb(float $v): string
    {
        if (! is_finite($v)) {
            throw new CannotCompute(CannotCompute::TOO_HEAVY);
        }
        $neg = $v < 0 || ($v === 0.0 && fdiv(1.0, $v) < 0);
        [, $digits, $point] = Js::shortest($v);
        if ($point < 0) {
            $digits = str_repeat('0', -$point).$digits;
            $point = 0;
        }
        $digits = str_pad($digits, $point + 3, '0');
        $up = $digits[$point + 2] >= '5';
        $cents = str_pad(substr($digits, 0, $point + 2), 3, '0', STR_PAD_LEFT);
        $cents = $up ? Js::increment($cents) : $cents;
        $whole = preg_replace('/(?<=\d)(?=(\d{3})+$)/D', ',', substr($cents, 0, -2)) ?? '0';

        return ($neg ? '-' : '').'¥'.$whole.'.'.substr($cents, -2);
    }

    /** 日期类函数；不是返回 null */
    private function dateFn(string $expr, array $row): mixed
    {
        $t = Js::trim($expr);
        $fn = self::head($t);
        $known = ['CASCADEDATEINTERVALV2', 'CASCADEDATEINTERVAL', 'DATE_FORMAT', 'EDATE', 'DATEDIF', 'DATEDELTA', 'DAYBEGIN', 'DAYEND', 'DAYS360', 'NETWORKDAYS',
            'ISOWEEKNUM', 'YEARBEGIN', 'YEAREND', 'TIMESTAMP', 'TIMED', 'TIMEH', 'TIMEM', 'TIMES', 'SYSTIME', 'NOW', 'TODAY', 'WORKDAY', 'WEEKNUM',
            'MINUTE', 'SECOND', 'DATE', 'DAYS', 'TIME', 'HOUR', 'MONTH', 'YEAR', 'DAY'];
        if (! in_array($fn, $known, true)) {
            return null;
        }
        $inner = self::inner($t, $fn);
        $p = self::split($inner);
        $date = fn (?string $e): ?float => $this->dates->parse($this->text($e ?? '', $row));
        $D = $this->dates;
        switch ($fn) {
            case 'CASCADEDATEINTERVALV2': case 'CASCADEDATEINTERVAL':
                [$a, $b] = $this->interval($p, $row);

                return $a === null || $b === null ? 0.0 : (float) abs($this->dayDiff($a, $b));
            case 'DATE_FORMAT':
                $d = $date($p[0] ?? null);
                if ($d === null) {
                    return '';
                }
                $x = $D->parts($d);
                $fmt = str_replace(['%Y', '%m', '%d', '%H', '%i', '%s'], ['Y', 'm', 'd', 'H', 'M', 'S'], self::stripQuotes(Js::trim($p[1] ?? '')));

                return str_replace(['Y', 'm', 'd', 'H', 'M', 'S'],
                    array_map(static fn (int $v, string $f): string => sprintf($f, $v), [$x['y'], $x['m'], $x['d'], $x['h'], $x['i'], $x['s']], ['%d', '%02d', '%02d', '%02d', '%02d', '%02d']), $fmt);
            case 'DATEDELTA':
                $d = $date($p[0] ?? null);

                if ($d === null) {
                    return '';
                }
                $delta = $this->int($p[1] ?? '0', $row);
                $to = $d + $delta * 864e5;
                $off = $this->dayOf($d) + $delta - $this->dayOf($to);
                if ($off != 0) { // 有夏令时的时区按 24 小时加会差出一天，这时按日历加
                    $x = $D->parts($d);
                    $to = $D->make($x['y'], $x['m'], $x['d'] + (int) $delta, $x['h'], $x['i'], $x['s'], $x['ms']);
                }

                return $D->ymdHms($to);
            case 'EDATE':
                return $this->edate($p, $row);
            case 'DATEDIF':
                return $this->datedif($p, $row);
            case 'DAYBEGIN': case 'DAYEND':
                $d = $date($inner);
                if ($d === null) {
                    return 0.0;
                }
                $x = $D->parts($d);

                return floor(($fn === 'DAYBEGIN' ? $D->make($x['y'], $x['m'], $x['d']) : $D->make($x['y'], $x['m'], $x['d'], 23, 59, 59)) / 1000);
            case 'DAYS360':
                $a = $date($p[0] ?? null);
                $b = $date($p[1] ?? null);

                return $a === null || $b === null ? 0.0 : $this->days360($a, $b);
            case 'NETWORKDAYS':
                return $this->networkDays($p, $row, $date);
            case 'ISOWEEKNUM':
                $d = $date($inner);

                return $d === null ? 0.0 : $this->isoWeek($d);
            case 'YEARBEGIN': case 'YEAREND':
                $d = $date($inner);

                return $d === null ? '' : $D->parts($d)['y'].($fn === 'YEARBEGIN' ? '-01-01' : '-12-31');
            case 'TIMESTAMP':
                $d = $date($inner);

                return $d === null ? 0.0 : floor($d / 1000);
            case 'TIMED': return $this->timeDiff($inner, $row, 864e5);
            case 'TIMEH': return $this->timeDiff($inner, $row, 36e5);
            case 'TIMEM': return $this->timeDiff($inner, $row, 6e4);
            case 'TIMES': return $this->timeDiff($inner, $row, 1e3);
            case 'SYSTIME': case 'NOW': case 'TODAY':
                $this->usedNow = true;

                return $D->ymdHms($this->nowMs);
            case 'WORKDAY':
                return $this->workday($p, $row, $date);
            case 'WEEKNUM':
                $d = $date($inner);
                if ($d === null) {
                    return 0.0;
                }
                $x = $D->parts($d);
                $jan1 = JsDate::dayNumber($x['y'], 1, 1);

                return floor((JsDate::dayNumber($x['y'], $x['m'], $x['d']) - $jan1 + self::weekday($jan1)) / 7) + 1;
            case 'DATE':
                $d = $date($inner);

                return $d === null ? '' : $D->ymd($d);
            case 'DAYS':
                $a = $date($p[0] ?? null);
                $b = $date($p[1] ?? null);

                return $a === null || $b === null ? 0.0 : (float) $this->dayDiff($a, $b);
            case 'TIME':
                return (floor($this->numericArg($p[0] ?? '0', $row)) * 3600 + floor($this->numericArg($p[1] ?? '0', $row)) * 60
                    + floor($this->numericArg($p[2] ?? '0', $row))) / 86400;
            case 'HOUR': case 'MINUTE': case 'SECOND':
                $d = $date($inner);

                return $d === null ? 0.0 : (float) $D->parts($d)[['HOUR' => 'h', 'MINUTE' => 'i', 'SECOND' => 's'][$fn]];
            default: // MONTH、YEAR、DAY：不是日期时没有结果
                $d = $date($inner);

                return $d === null ? null : (float) $D->parts($d)[['MONTH' => 'm', 'YEAR' => 'y', 'DAY' => 'd'][$fn]];
        }
    }

    /**
     * 公式里的日期，只取年月日和时间文字，和时区无关。没填返回 null，不对返回 false。
     *
     * @return array{y: int, m: int, d: int, time: string}|null|false
     */
    private function calendar(string $expr, array $row): array|null|false
    {
        $s = Js::trim($this->text($expr, $row));
        if ($s === '') {
            return null;
        }
        if (preg_match('#^(\d{4})[-/](\d{1,2})[-/](\d{1,2})(?:[T'.Js::WS.']+(\d{1,2}):(\d{1,2})(?::(\d{1,2})(?:\.\d+)?)?)?$#Du', $s, $m) === 1) {
            [$y, $mo, $d, $h, $i, $sec] = [(int) $m[1], (int) $m[2], (int) $m[3], (int) ($m[4] ?? 0), (int) ($m[5] ?? 0), (int) ($m[6] ?? 0)];
            if ($y < 1000 || $mo < 1 || $mo > 12 || $d < 1 || $d > JsDate::monthDays($y, $mo) || $h > 23 || $i > 59 || $sec > 59) {
                return false;
            }

            return ['y' => $y, 'm' => $mo, 'd' => $d, 'time' => isset($m[4]) ? sprintf('%02d:%02d:%02d', $h, $i, $sec) : ''];
        }
        if (preg_match('/^(\d{4})-(\d\d)-(\d\d)T(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d(?:\.\d{1,9})?)?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/D', $s, $m) === 1) {
            if ($m[1] < 1000 || $m[2] < 1 || $m[2] > 12 || $m[3] < 1 || $m[3] > JsDate::monthDays((int) $m[1], (int) $m[2])) {
                return false;
            }
        } elseif (preg_match('/^-?\d+(\.\d+)?$/D', $s) !== 1 || abs((float) $s) > 2.6e14) {
            return false;
        }
        $at = $this->dates->parse($s);
        if ($at === null || abs($at) > 2.0e14) {
            return false;
        }
        $x = $this->dates->parts($at);

        return ['y' => $x['y'], 'm' => $x['m'], 'd' => $x['d'], 'time' => sprintf('%02d:%02d:%02d', $x['h'], $x['i'], $x['s'])];
    }

    /** 月数：没填返回 null，不是数字返回 false。规则同电脑端 evalAmount */
    private function amount(string $expr, array $row): float|null|false
    {
        $this->tick();
        $t = self::stripParens(Js::trim($expr));
        if ($t === '') {
            return null;
        }
        foreach (['+-', '*/'] as $ops) {
            $at = self::lastBinary($t, $ops);
            if ($at !== null && Js::trim(substr($t, 0, $at)) !== '' && Js::trim(substr($t, $at + 1)) !== '') {
                $l = $this->amount(substr($t, 0, $at), $row);
                if ($l === false) {
                    return false;
                }
                $r = $this->amount(substr($t, $at + 1), $row);
                if ($r === false) {
                    return false;
                }
                if ($ops === '+-') {
                    return $l === null && $r === null ? null : ($t[$at] === '+' ? ($l ?? 0.0) + ($r ?? 0.0) : ($l ?? 0.0) - ($r ?? 0.0));
                }
                if ($l === null || $r === null) {
                    return null;
                }

                return $t[$at] === '*' ? $l * $r : ($r == 0 ? false : fdiv($l, $r));
            }
            if ($ops === '+-' && ($t[0] === '-' || $t[0] === '+') && strlen($t) > 1) {
                $v = $this->amount(substr($t, 1), $row);

                return is_float($v) && $t[0] === '-' ? -$v : $v;
            }
        }
        $fn = self::head($t);
        if ($fn === 'IFS' || $fn === 'IF') {
            $p = self::split(self::inner($t, $fn));
            if ($fn === 'IF') {
                return $this->amount(($this->condition($p[0] ?? '', $row) ? $p[1] ?? null : $p[2] ?? null) ?? '', $row);
            }
            for ($i = 0; $i + 1 < count($p); $i += 2) {
                if ($this->condition($p[$i], $row)) {
                    return $this->amount($p[$i + 1], $row);
                }
            }

            return null;
        }
        $v = $this->generic($t, $row);
        if (self::isEmpty($v)) {
            return null;
        }
        if (! Js::isNum($v)) {
            $s = Js::trim(str_replace(',', '', Js::str($v)));
            if (preg_match('/^[+-]?(\d+(\.\d*)?|\.\d+)$/D', $s) !== 1) {
                return false;
            }
            $v = Js::numOf($s);
        }

        return is_finite((float) $v) ? (float) $v : false;
    }

    /** EDATE(日期, 月数)：往后推几个月，目标月没有这一天就取最后一天；没填或不对都为空，不得 0 */
    private function edate(array $p, array $row): string
    {
        $from = $this->calendar($p[0] ?? '', $row);
        $n = $from === false ? false : $this->amount($p[1] ?? '', $row);
        if (! is_array($from) || ! is_float($n)) {
            return '';
        }
        $total = $from['y'] * 12 + $from['m'] - 1 + ($n < 0 ? ceil($n - 1e-9) : floor($n + 1e-9));
        $y = floor($total / 12);
        if (! ($y >= 1000 && $y <= 9999)) {
            return '';
        }
        $m = (int) ($total - $y * 12) + 1;
        $date = sprintf('%d-%02d-%02d', $y, $m, min($from['d'], JsDate::monthDays((int) $y, $m)));

        return $from['time'] === '' ? $date : $date.' '.$from['time'];
    }

    /** DATEDIF(开始, 结束, "D" | "M" | "Y")：相差几天、满几个月、满几年，只看日期 */
    private function datedif(array $p, array $row): float|string
    {
        $unit = strtoupper(Js::trim($this->text($p[2] ?? '', $row)));
        if (! in_array($unit, ['D', 'M', 'Y'], true)) {
            return '';
        }
        $a = $this->calendar($p[0] ?? '', $row);
        $b = $a === false ? false : $this->calendar($p[1] ?? '', $row);
        if (! is_array($a) || ! is_array($b)) {
            return '';
        }
        if ($unit === 'D') {
            return (float) (JsDate::dayNumber($b['y'], $b['m'], $b['d']) - JsDate::dayNumber($a['y'], $a['m'], $a['d']));
        }
        $back = [$a['y'], $a['m'], $a['d']] > [$b['y'], $b['m'], $b['d']];
        if ($back) {
            [$a, $b] = [$b, $a];
        }
        $n = ($b['y'] - $a['y']) * 12 + $b['m'] - $a['m'];
        $n -= $b['d'] < min($a['d'], JsDate::monthDays($b['y'], $b['m'])) ? 1 : 0;
        $n = $unit === 'Y' ? intdiv($n, 12) : $n;

        return (float) ($back ? -$n : $n);
    }

    /** 0 = 星期日；1970-01-01 是星期四 */
    private static function weekday(int $day): int
    {
        return (($day + 4) % 7 + 7) % 7;
    }

    private function dayOf(float $ms): int
    {
        $x = $this->dates->parts($ms);

        return JsDate::dayNumber($x['y'], $x['m'], $x['d']);
    }

    private function dayDiff(float $a, float $b): int
    {
        return $this->dayOf($a) - $this->dayOf($b);
    }

    private function days360(float $a, float $b): float
    {
        $x = $this->dates->parts($a);
        $y = $this->dates->parts($b);
        $d1 = min(30, $x['d']);
        $d2 = $y['d'] === 31 && $d1 !== 30 ? 31 : min(30, $y['d']);

        return (float) (($y['y'] - $x['y']) * 360 + ($y['m'] - $x['m']) * 30 + $d2 - $d1);
    }

    private function isoWeek(float $ms): float
    {
        $day = $this->dayOf($ms);
        $thursday = $day - (self::weekday($day) + 6) % 7 + 3;
        $year = (int) gmdate('Y', $thursday * 86400);
        $first = JsDate::dayNumber($year, 1, 1);
        $first += (4 - self::weekday($first) + 7) % 7;

        return 1 + ceil(($thursday - $first) / 7);
    }

    /** @return array<int, true> 节假日的天序号 */
    private function holidays(?string $expr, array $row): array
    {
        $s = $expr === null ? '' : Js::trim($this->text($expr, $row));
        if ($s === '') {
            return [];
        }
        $j = json_decode($s, true);
        $list = is_array($j) && array_is_list($j) && $s[0] === '[' ? $j : (preg_split('/[,;|]/', $s) ?: []);
        $out = [];
        foreach ($list as $x) {
            $d = $this->dates->parse($x === null ? '' : Js::str($x));
            if ($d !== null) {
                $out[$this->dayOf($d)] = true;
            }
        }

        return $out;
    }

    private static function isWorkday(int $day, array $holidays): bool
    {
        $w = self::weekday($day);

        return $w !== 0 && $w !== 6 && ! isset($holidays[$day]);
    }

    private function networkDays(array $p, array $row, callable $date): float
    {
        $a = $date($p[0] ?? null);
        $b = $date($p[1] ?? null);
        if ($a === null || $b === null) {
            return 0.0;
        }
        $off = $this->holidays($p[2] ?? null, $row);
        [$x, $y] = [$this->dayOf($a), $this->dayOf($b)];
        $n = 0;
        for ($d = min($x, $y); $d <= max($x, $y); $d++) {
            $this->tick();
            $n += self::isWorkday($d, $off) ? 1 : 0;
        }

        return (float) $n;
    }

    private function workday(array $p, array $row, callable $date): string
    {
        $start = $date($p[0] ?? null);
        $num = $this->int($p[1] ?? '0', $row);
        if ($start === null) {
            return '';
        }
        $off = $this->holidays($p[2] ?? null, $row);
        if (abs($num) > 1000000) {
            throw new CannotCompute(CannotCompute::TOO_HEAVY);
        }
        $x = $this->dates->parts($start);
        $first = $this->dayOf($start);
        $day = $first;
        for ($left = abs($num); $left > 0;) {
            $this->tick();
            $day += $num >= 0 ? 1 : -1;
            $left -= self::isWorkday($day, $off) ? 1 : 0;
        }

        return $this->dates->ymdHms($this->dates->make($x['y'], $x['m'], $x['d'] + $day - $first, $x['h'], $x['i'], $x['s']));
    }

    /** @return array{0: ?float, 1: ?float} */
    private function interval(array $p, array $row): array
    {
        if (count($p) >= 2) {
            return [$this->dates->parse($this->text($p[0], $row)), $this->dates->parse($this->text($p[1], $row))];
        }
        $o = count($p) === 1 ? json_decode(Js::trim($this->text($p[0], $row)), true) : null;
        if (! is_array($o)) {
            return [null, null];
        }
        $pick = fn (array $keys): ?float => $this->dates->parse(array_reduce($keys, static fn (mixed $c, string $k): mixed => $c ?? ($o[$k] ?? null)) ?? '');

        return [$pick(['start', 'startDate', 'begin', 'Start']), $pick(['end', 'endDate', 'finish', 'End'])];
    }

    private function timeDiff(string $inner, array $row, float $unit): float
    {
        $inner = Js::trim($inner);
        $at = self::lastBinary($inner, '-');
        if ($at !== null) {
            $a = $this->dates->parse($this->text(substr($inner, 0, $at), $row));
            $b = $this->dates->parse($this->text(substr($inner, $at + 1), $row));
            if ($a !== null && $b !== null) {
                return self::trunc(($a - $b) / $unit);
            }
        }
        $n = $this->numeric($inner, $row);

        return is_finite($n) ? self::trunc($n) : 0.0;
    }

    private static function trunc(float $n): float
    {
        $v = $n < 0 ? ceil($n) : floor($n);

        return $v === 0.0 ? 0.0 : $v;
    }

    /** 求和、取最大一类的数学函数；不是返回 null */
    private function mathFn(string $expr, array $row): mixed
    {
        $t = Js::trim($expr);
        $fn = self::head($t);
        $known = ['SUMIF', 'COUNTIF', 'SUM', 'AVERAGE', 'PRODUCT', 'MAX', 'MIN', 'COUNT', 'MOD', 'POWER', 'SQRT', 'LOG', 'INT', 'CEILING', 'LARGE', 'SMALL',
            'RAND', 'RADIANS', 'COS', 'SIN', 'COT', 'FIXED'];
        if (! in_array($fn, $known, true)) {
            return null;
        }
        $inner = self::inner($t, $fn);
        $num = fn (string $e): float => $this->numericArg($e, $row);
        switch ($fn) {
            case 'SUMIF':
                $p = self::split($inner);
                if (count($p) < 3 || ! $this->meets($this->operand($p[0], $row), $this->text($p[1], $row), $row)) {
                    return 0.0;
                }

                return $this->number($p[2], $row);
            case 'COUNTIF':
                $p = self::split($inner);

                return count($p) >= 2 && $this->meets($this->operand($p[0], $row), $this->text($p[1], $row), $row) ? 1.0 : 0.0;
            case 'SUM':
                return array_reduce($this->numbers($inner, $row), static fn (float $a, float $b): float => $a + $b, 0.0);
            case 'AVERAGE':
                $xs = $this->numbers($inner, $row);

                return $xs === [] ? 0.0 : array_reduce($xs, static fn (float $a, float $b): float => $a + $b, 0.0) / count($xs);
            case 'PRODUCT':
                $xs = $this->numbers($inner, $row);

                return $xs === [] ? 0.0 : array_reduce($xs, static fn (float $a, float $b): float => $a * $b, 1.0);
            case 'MAX': case 'MIN':
                $xs = $this->numbers($inner, $row);

                return $xs === [] ? 0.0 : ($fn === 'MAX' ? max($xs) : min($xs));
            case 'COUNT':
                $n = 0;
                foreach (self::split($inner) as $x) {
                    $v = $this->operand($x, $row);
                    $n += ! Js::nil($v) && Js::trim(Js::str($v)) !== '' && is_finite(Js::numOf(Js::str($v))) ? 1 : 0;
                }

                return (float) $n;
            case 'MOD':
                $p = self::split($inner);
                $n = $num($p[0] ?? '0');
                $d = $num($p[1] ?? '1');

                return ! is_finite($n) || ! is_finite($d) || $d == 0 ? 0.0 : $n - $d * floor($n / $d);
            case 'POWER':
                $p = self::split($inner);
                $base = $num($p[0] ?? '0');
                $e = $num($p[1] ?? '1');

                return $base == 0 && $e < 0 ? INF : pow($base, $e);
            case 'SQRT':
                $x = $num($inner);

                return $x < 0 || ! is_finite($x) ? 0.0 : sqrt($x);
            case 'LOG':
                $p = self::split($inner);
                $x = $num($p[0] ?? '0');
                if ($x <= 0 || ! is_finite($x)) {
                    return 0.0;
                }
                if (count($p) < 2) {
                    return log10($x);
                }
                $base = $num($p[1]);

                return $base <= 0 || $base == 1 || ! is_finite($base) ? 0.0 : log($x) / log($base);
            case 'INT':
                return floor($num($inner));
            case 'CEILING':
                $p = self::split($inner);
                $x = $num($p[0] ?? '0');
                $sig = count($p) < 2 ? 0.0 : $num($p[1]);
                if (! is_finite($sig) || $sig == 0) {
                    return ceil($x);
                }
                $m = abs($sig);
                $r = ceil(abs($x) / $m) * $m;

                return $x < 0 ? -$r : $r;
            case 'LARGE': case 'SMALL':
                $p = self::split($inner);
                if (count($p) < 2) {
                    return 0.0;
                }
                $k = max(1, Js::round($this->number(array_pop($p), $row)));
                $xs = array_map(fn (string $e): float => $this->number($e, $row), $p);
                $fn === 'LARGE' ? rsort($xs) : sort($xs);

                return $k > count($xs) ? 0.0 : $xs[(int) $k - 1];
            case 'RAND':
                if ($this->random === null) {
                    throw new CannotCompute(CannotCompute::RANDOM);
                }

                return ($this->random)();
            case 'RADIANS':
                return $num($inner) * M_PI / 180;
            case 'COS':
                return cos($num($inner));
            case 'SIN':
                return sin($num($inner));
            case 'COT':
                $tan = tan($num($inner));

                return ! is_finite($tan) || $tan == 0 ? 0.0 : 1 / $tan;
            default: // FIXED
                $p = self::split($inner);
                $x = $num($p[0] ?? '0');
                $dec = (int) max(0, min(20, $this->int($p[1] ?? '2', $row)));

                return Js::toFixed(is_finite($x) ? $x : 0.0, $dec);
        }
    }

    private function meets(mixed $cell, string $criteria, array $row): bool
    {
        $c = Js::trim($criteria);
        if ($c === '') {
            return false;
        }
        foreach (['>=', '<=', '<>', '!=', '=', '>', '<'] as $op) {
            if (str_starts_with($c, $op)) {
                return self::test($op, $cell, $this->operand(substr($c, strlen($op)), $row));
            }
        }

        return self::looseEq($cell, $this->operand($c, $row));
    }

    /** @return list<float> */
    private function numbers(string $inner, array $row): array
    {
        return Js::trim($inner) === '' ? [] : array_map(fn (string $e): float => $this->number($e, $row), self::split($inner));
    }

    private function roundFn(string $expr, array $row): float
    {
        $p = self::split(self::inner($expr, 'ROUND'));
        $operand = Js::trim($p[0] ?? '0');
        $ref = self::stripParens($operand);
        $x = self::isRef($ref) ? self::numberish(self::get($row, substr($ref, 1, -1))) : $this->number($operand, $row);
        $n = isset($p[1]) ? (int) max(0, min(20, Js::round($this->number($p[1], $row)))) : 0;
        if (! is_finite($x) || $n === 0 || $x == 0) {
            return Js::round($x);
        }
        // 在十进制文本上进位，不经过浮点数；正好一半时往大的方向进
        [$neg, $digits, $point] = Js::shortest($x);
        if (strlen($digits) - $point <= $n) {
            return $x;
        }
        $keep = $point + $n;
        if ($keep < 0) {
            $digits = str_repeat('0', -$keep).$digits;
            $keep = 0;
        }
        $rest = substr($digits, $keep);
        $kept = $keep === 0 ? '0' : substr($digits, 0, $keep);
        if ($rest[0] > '5' || ($rest[0] === '5' && (strlen(rtrim($rest, '0')) > 1 || ! $neg))) {
            $kept = Js::increment($kept);
        }

        return (float) (($neg ? '-' : '').$kept.'e-'.$n);
    }

    private function generic(string $expr, array $row): mixed
    {
        $t = Js::trim($expr);

        return $this->continuesAfterCall($t, $row) ? $this->arith($t, $row) : $this->leadingCall($t, $row);
    }

    /** 只看开头那个函数。ISEMPTY / ISNULL 判断的是它有没有值，后面接的加减乘除不参与 */
    private function leadingCall(string $expr, array $row): mixed
    {
        $t = Js::trim($expr);
        if ($t === '') {
            return null;
        }
        $this->tick();
        $fn = self::head($t);
        if ($fn !== '') {
            if ($fn === 'CONCAT') {
                return $this->text($t, $row);
            }
            if ($fn === 'ROUND') {
                return $this->roundFn($t, $row);
            }
            $v = $this->logic($t, $row) ?? $this->textFn($t, $row) ?? $this->dateFn($t, $row) ?? $this->mathFn($t, $row);
            if ($v !== null) {
                return $v;
            }
        }
        if ($t[0] === "'" || $t[0] === '"') {
            return self::stripQuotes($t);
        }
        if (self::isRef($t)) {
            return self::get($row, substr($t, 1, -1));
        }
        if (preg_match('/\[[^\]]+\]/u', $t) === 1 || preg_match('/^[\d.+\-*\/()'.Js::WS.']+$/Du', $t) === 1) {
            return $this->arith($t, $row);
        }

        return $this->text($t, $row);
    }

    private function text(string $expr, array $row): string
    {
        $t = Js::trim($expr);
        if ($t === '') {
            return '';
        }
        if ($this->continuesAfterCall($t, $row)) {
            return Js::str($this->arith($t, $row));
        }
        $this->tick();
        $fn = self::head($t);
        if ($fn !== '') {
            if ($fn === 'CONCAT') {
                return $this->concat(self::split(self::inner($t, 'CONCAT')), $row);
            }
            $v = $this->logic($t, $row) ?? $this->textFn($t, $row) ?? $this->dateFn($t, $row) ?? $this->mathFn($t, $row);
            if ($v !== null) {
                return Js::str($v);
            }
        }
        if ($t[0] === "'" || $t[0] === '"') {
            return self::stripQuotes($t);
        }
        if ($fn === 'SUBSTRING') {
            return $this->substring($t, $row);
        }
        if (self::isRef($t)) {
            $v = self::get($row, substr($t, 1, -1));

            return Js::nil($v) ? '' : Js::str($v);
        }
        if (is_finite(Js::numOf($t))) {
            return $t;
        }

        return Js::str($this->arith($t, $row));
    }

    private function substring(string $t, array $row): string
    {
        return $this->middle(self::split(self::inner($t, 'SUBSTRING')), fn (string $e): float => Js::round($this->number($e, $row)), $row);
    }

    private static function stripParens(string $s): string
    {
        $t = Js::trim($s);
        while ($t !== '' && $t[0] === '(') {
            $depth = 0;
            $n = strlen($t);
            for ($i = 0; $i < $n; $i++) {
                $i += strcspn($t, '()', $i);
                if ($i >= $n) {
                    break;
                }
                $depth += $t[$i] === '(' ? 1 : -1;
                if ($depth === 0) {
                    break;
                }
            }
            if ($i !== $n - 1) {
                break;
            }
            $t = Js::trim(substr($t, 1, -1));
        }

        return $t;
    }

    /** 最后一个最外层的二元运算符 */
    private static function lastBinary(string $s, string $ops): ?int
    {
        if (strpbrk($s, $ops) === false) {
            return null;
        }
        $depth = 0;
        $quote = null;
        for ($i = strlen($s) - 1; $i >= 0; $i--) {
            $c = $s[$i];
            if ($quote !== null) {
                if ($c === $quote && ($i === 0 || $s[$i - 1] !== '\\')) {
                    $quote = null;
                }
            } elseif ($c === "'" || $c === '"') {
                $quote = $c;
            } elseif ($c === ')') {
                $depth++;
            } elseif ($c === '(') {
                $depth = max(0, $depth - 1);
            } elseif ($depth === 0 && str_contains($ops, $c)) {
                if ($c === '-' || $c === '+') {
                    $before = preg_replace('/['.Js::WS.']+$/uD', '', substr($s, 0, $i)) ?? '';
                    if ($before === '' || str_contains('(,+-*/', $before[strlen($before) - 1])) {
                        continue;
                    }
                }

                return $i;
            }
        }

        return null;
    }

    private function arith(string $expr, array $row): mixed
    {
        $this->tick();
        $t = self::stripParens($expr);
        if ($t === '') {
            return null;
        }
        if (self::isCallComparison($t)) {
            return $this->condition($t, $row);
        }
        $at = self::lastBinary($t, '+-');
        if ($at === null && $t[0] === '-' && strlen($t) > 1) {
            return -self::numberish($this->arith(substr($t, 1), $row));
        }
        if ($at === null && $t[0] === '+') {
            return $this->arith(substr($t, 1), $row);
        }
        foreach ([$at, false] as $pos) {
            $pos = $pos === false ? self::lastBinary($t, '*/') : $pos;
            if ($pos === null) {
                continue;
            }
            $l = Js::trim(substr($t, 0, $pos));
            $r = Js::trim(substr($t, $pos + 1));
            if ($l === '' || $r === '') {
                continue;
            }
            $x = self::numberish($this->arith($l, $row));
            $y = self::numberish($this->arith($r, $row));

            return match ($t[$pos]) {
                '+' => $x + $y,
                '-' => $x - $y,
                '*' => $x * $y,
                default => $y == 0 ? 0.0 : $x / $y,
            };
        }

        return $this->atomic($t, $row);
    }

    private function number(string $e, array $row): float
    {
        return self::numberish($this->arith($e, $row));
    }

    private function atomic(string $expr, array $row): mixed
    {
        [$known, $this->leading] = [$this->leading, null];
        if ($known !== null && $known[0] === $expr && $known[1] === $row) {
            return $known[2];
        }
        $fn = self::head($expr);
        if ($fn !== '') {
            if ($fn === 'CONCAT') {
                return $this->text($expr, $row);
            }
            $v = $this->logic($expr, $row);
            if ($v !== null) {
                return $v;
            }
            if ($fn === 'ROUND') {
                return $this->roundFn($expr, $row);
            }
            $v = $this->textFn($expr, $row) ?? $this->dateFn($expr, $row) ?? $this->mathFn($expr, $row);
            if ($v !== null) {
                return $v;
            }
            switch ($fn) {
                case 'ABS': return abs($this->number(self::inner($expr, $fn), $row));
                case 'CEIL': return ceil($this->number(self::inner($expr, $fn), $row));
                case 'FLOOR': return floor($this->number(self::inner($expr, $fn), $row));
                case 'SUBSTRING': return $this->substring($expr, $row);
            }
        }

        return $this->numeric($expr, $row);
    }
}
