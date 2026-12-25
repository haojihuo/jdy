<?php

namespace App\Services\Flow;

/**
 * 清洗节点公式求值（内存计算）。
 *
 * 支持常用写法：CONCAT、ROUND、逻辑函数（IFS / IF / AND / OR / NOT / TRUE / FALSE / XOR）、数学函数（SUM / AVERAGE / CEILING / COUNTIF / SUMIF 等）、
 * 为安全起见，数值表达式在替换字段引用后仅允许数字与 + - * / ( )，不使用 eval。
 *
 * 顶层算术：支持「YEAR(NOW()) - YEAR([出生日期])」等多函数组合（先拆 + -，再拆 * /，再进入原子函数/纯算术），
 * 避免原先整句以 YEAR( 开头时只解析第一个 YEAR 而丢弃减号右侧的问题。
 */
final class CleanFormulaEvaluator
{
    /**
     * jdy2-g6: 后端真能算的函数。前端函数面板只列这些；保存/发布/运行时遇到别的函数名一律报错，不再静默按 0 算。
     * 改这里要同步 vueweb formulaFunctionCatalog.ts 的 DATA_FACTORY_SERVER_FUNCTIONS。
     */
    public const SUPPORTED_FUNCTIONS = [
        'ABS', 'AND', 'AVERAGE', 'CEIL', 'CEILING', 'CONCAT', 'CONCATENATE', 'COS', 'COT', 'COUNT', 'COUNTIF',
        'DATE_FORMAT', 'DAY', 'FALSE', 'FIXED', 'FLOOR', 'IF', 'IFS', 'INT', 'ISEMPTY', 'LARGE', 'LEFT', 'LEN',
        'LENGTH', 'LOG', 'LOWER', 'MAX', 'MID', 'MIN', 'MOD', 'MONTH', 'NOT', 'NOW', 'OR', 'POWER', 'PRODUCT',
        'RADIANS', 'RAND', 'RIGHT', 'ROUND', 'SIN', 'SMALL', 'SQRT', 'SUBSTRING', 'SUM', 'SUMIF', 'TODAY', 'TRIM',
        'TRUE', 'UPPER', 'VALUE', 'XOR', 'YEAR',
    ];

    /**
     * jdy2-g6: 公式里用到、但后端算不了的函数名（去重、按出现顺序，大写）。
     * 引号里的文字和 [字段] 里的名字不算函数。
     *
     * @return list<string>
     */
    public static function unsupportedFunctions(string $expression): array
    {
        $plain = (string) preg_replace('/\[[^\]]*\]/u', ' ', $expression);
        $plain = (string) preg_replace('/"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'/u', ' ', $plain);
        if (preg_match_all('/(?<![A-Za-z0-9_.\x{4e00}-\x{9fff}])([A-Za-z_][A-Za-z0-9_.]*)\s*\(/u', $plain, $m) === false) {
            return [];
        }
        $known = array_flip(self::SUPPORTED_FUNCTIONS);
        $out = [];
        foreach ($m[1] as $name) {
            $up = strtoupper((string) $name);
            if (! isset($known[$up]) && ! in_array($up, $out, true)) {
                $out[] = $up;
            }
        }

        return $out;
    }

    /** @var array{0: string, 1: array<string, mixed>, 2: mixed}|null 刚算过的开头那个函数，紧接着算整段时直接用，不重复算 */
    private ?array $leading = null;

    private int $pos = 0;

    private string $str = '';

    public function evaluate(string $expression, array $row, string $resultType = 'string'): mixed
    {
        $expr = trim($expression);
        if ($expr === '') {
            return null;
        }
        \App\Support\Jdy2DataFactoryLimits::assertFormulaWithinLimits($expr); // jdy2-audit: Z-083 formula limits
        $rt = strtolower(trim($resultType));
        if (($rt === 'string' || $rt === 'text') && $this->isPlainTextLiteral($expr)) {
            $q = $expr[0];
            if (($q === "'" || $q === '"') && strlen($expr) >= 2 && str_ends_with($expr, $q)) {
                return $this->stripQuotes($expr);
            }

            return $expr;
        }

        if (self::usesAmpersand($expr) && ! $this->isPlainTextLiteral($expr)) {
            return ''; // 保存、发布、运行前都会提示；这里和表单一样留空，不算出错数
        }

        return $this->evaluateWithArithmetic($expr, $row);
    }

    /** 公式里用了 & 连接文字（引号和 [字段] 里的不算） */
    public static function usesAmpersand(string $expression): bool
    {
        return str_contains($expression, '&') && self::scanFormula($expression)['ampersand'];
    }

    /**
     * 最外层（引号、[字段]、括号里面都不算）有没有函数、有没有比较；& 不分层
     *
     * @return array{call: bool, compare: bool, ampersand: bool}
     */
    private static function scanFormula(string $s): array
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
    private function isCallComparison(string $t): bool
    {
        if ($this->findTopLevelOp($t, '>') === null && $this->findTopLevelOp($t, '<') === null && $this->findTopLevelOp($t, '=') === null) {
            return false;
        }
        $found = self::scanFormula($t);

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
        if ($this->isCallComparison($t)) {
            return true;
        }
        $last = strlen($t) - 1;
        if (($this->findLastTopLevelBinaryChar($t, '+-') ?? $last) >= $last && ($this->findLastTopLevelBinaryChar($t, '*/') ?? $last) >= $last) {
            return false;
        }
        $text = $this->leadingCallText($t);
        $value = $this->evaluateAtomic($text, $row);
        if (is_string($value) && trim($value) !== '' && ! is_numeric(str_replace(',', '', (string) preg_replace('/\s*[%％]$/u', '', trim($value))))) {
            return false;
        }
        $this->leading = [$text, $row, $value];

        return true;
    }

    /** 开头那个函数，到它自己的右括号为止 */
    private function leadingCallText(string $t): string
    {
        $depth = 0;
        for ($end = (int) strpos($t, '('), $last = strlen($t) - 1; $end < $last; $end++) {
            $depth += $t[$end] === '(' ? 1 : ($t[$end] === ')' ? -1 : 0);
            if ($depth === 0) {
                break;
            }
        }

        return substr($t, 0, $end + 1);
    }

    /** 数字参数：里面有函数时按完整公式算，如 INT(SUM([甲],1)/3)；没有函数的算法不变 */
    private function evalNumericArg(string $expr, array $row): float
    {
        return preg_match('/[A-Za-z_]\w*\(/', (string) preg_replace('/\[[^\]]*\]/', '', $expr)) === 1
            ? $this->evaluateNumericExpr($expr, $row)
            : $this->evalNumeric($expr, $row);
    }

    private function isPlainTextLiteral(string $expr): bool
    {
        $t = trim($expr);
        if ($t === '') {
            return false;
        }
        $q = $t[0];
        if (($q === "'" || $q === '"') && strlen($t) >= 2 && str_ends_with($t, $q)) {
            return true;
        }
        if (preg_match('/\[[^\]]+\]/', $t)) {
            return false;
        }
        if (preg_match('/[A-Za-z_\x{4e00}-\x{9fff}][\w\x{4e00}-\x{9fff}]*\s*\(/u', $t)) {
            return false;
        }
        if (preg_match('/^[\d.+\-*\/()\s]+$/', $t)) {
            return false;
        }

        return true;
    }

    /**
     * 去掉外层成对括号（如 (YEAR(NOW())-YEAR([x]))），便于顶层运算符识别。
     */
    private function stripOuterParentheses(string $s): string
    {
        $s = trim($s);
        while ($s !== '' && $s[0] === '(' && $this->isWholeStringBalancedParens($s)) {
            $s = trim(substr($s, 1, -1));
        }

        return $s;
    }

    private function isWholeStringBalancedParens(string $s): bool
    {
        if ($s === '' || $s[0] !== '(') {
            return false;
        }
        $depth = 0;
        $len = strlen($s);
        for ($i = 0; $i < $len; $i++) {
            $c = $s[$i];
            if ($c === '(') {
                $depth++;
            } elseif ($c === ')') {
                $depth--;
                if ($depth === 0) {
                    return $i === $len - 1;
                }
            }
        }

        return false;
    }

    /**
     * 从右向左找 depth==0 处的单字符运算符（用于左结合的 + - 与 *、/）。
     *
     * @param  string  $ops  如 '+-' 或 '* /' 两个字符（勿在注释中写未转义的星斜组合以免截断块注释）
     */
    private function findLastTopLevelBinaryChar(string $s, string $ops): ?int
    {
        $depth = 0;
        $inQuote = null;
        $len = strlen($s);
        for ($i = $len - 1; $i >= 0; $i--) {
            $ch = $s[$i];
            if ($inQuote !== null) {
                if ($ch === $inQuote && ($i === 0 || $s[$i - 1] !== '\\')) {
                    $inQuote = null;
                }

                continue;
            }
            if ($ch === "'" || $ch === '"') {
                $inQuote = $ch;

                continue;
            }
            // 从右向左：先遇到 `)` 表示进入更内层括号；遇到 `(` 表示从内层退出
            if ($ch === ')') {
                $depth++;

                continue;
            }
            if ($ch === '(') {
                $depth = max(0, $depth - 1);

                continue;
            }
            if ($depth !== 0) {
                continue;
            }
            if (str_contains($ops, $ch)) {
                if ($ch === '-' && ! $this->isBinaryMinusAt($s, $i)) {
                    continue;
                }
                if ($ch === '+' && ! $this->isBinaryPlusAt($s, $i)) {
                    continue;
                }

                return $i;
            }
        }

        return null;
    }

    /** 减号在位置 $i 是否为二元减法（右侧为子式） */
    private function isBinaryMinusAt(string $s, int $i): bool
    {
        if ($s[$i] !== '-') {
            return false;
        }
        $j = $i - 1;
        while ($j >= 0 && ctype_space($s[$j])) {
            $j--;
        }
        if ($j < 0) {
            return false;
        }
        $prev = $s[$j];

        return ! in_array($prev, ['(', ',', '+', '-', '*', '/'], true);
    }

    /** 加号在位置 $i 是否为二元加法（排除一元正号） */
    private function isBinaryPlusAt(string $s, int $i): bool
    {
        if ($s[$i] !== '+') {
            return false;
        }
        $j = $i - 1;
        while ($j >= 0 && ctype_space($s[$j])) {
            $j--;
        }
        if ($j < 0) {
            return false;
        }
        $prev = $s[$j];

        return ! in_array($prev, ['(', ',', '+', '-', '*', '/'], true);
    }

    private function negateNumericish(mixed $v): float
    {
        return -1.0 * $this->toFloatish($v);
    }

    /**
     * 顶层 + - * / 与单目负号；无法再拆时进入 evaluateAtomic（单函数、纯字段、纯算术等）。
     */
    private function evaluateWithArithmetic(string $expr, array $row): mixed
    {
        $expr = $this->stripOuterParentheses(trim($expr));
        if ($expr === '') {
            return null;
        }
        $t = trim($expr);
        if ($this->isCallComparison($t)) {
            return $this->evalConditionOrNumeric($t, $row);
        }
        if ($t !== '' && $t[0] === '-' && strlen($t) > 1 && $this->findLastTopLevelBinaryChar($t, '+-') === null) {
            $rest = trim(substr($t, 1));
            if ($rest !== '') {
                return $this->negateNumericish($this->evaluateWithArithmetic($rest, $row));
            }
        }
        if (str_starts_with(trim($expr), '+') && $this->findLastTopLevelBinaryChar(trim($expr), '+-') === null) {
            return $this->evaluateWithArithmetic(trim(substr(trim($expr), 1)), $row);
        }

        $idx = $this->findLastTopLevelBinaryChar($expr, '+-');
        if ($idx !== null) {
            $lhs = trim(substr($expr, 0, $idx));
            $rhs = trim(substr($expr, $idx + 1));
            $op = $expr[$idx];
            if ($lhs !== '' && $rhs !== '') {
                $lv = $this->evaluateWithArithmetic($lhs, $row);
                $rv = $this->evaluateWithArithmetic($rhs, $row);

                return $op === '+'
                    ? ($this->toFloatish($lv) + $this->toFloatish($rv))
                    : ($this->toFloatish($lv) - $this->toFloatish($rv));
            }
        }

        $idx = $this->findLastTopLevelBinaryChar($expr, '*/');
        if ($idx !== null) {
            $lhs = trim(substr($expr, 0, $idx));
            $rhs = trim(substr($expr, $idx + 1));
            $op = $expr[$idx];
            if ($lhs !== '' && $rhs !== '') {
                $lv = $this->toFloatish($this->evaluateWithArithmetic($lhs, $row));
                $rv = $this->toFloatish($this->evaluateWithArithmetic($rhs, $row));

                return $op === '*' ? ($lv * $rv) : ($rv != 0.0 ? $lv / $rv : 0.0);
            }
        }

        return $this->evaluateAtomic($expr, $row);
    }

    /** ROUND/ABS 等参数位上的子表达式（可含 YEAR(...) - YEAR(...)） */
    private function evaluateNumericExpr(string $expr, array $row): float
    {
        return $this->toFloatish($this->evaluateWithArithmetic(trim($expr), $row));
    }

    private function isTruthy(mixed $v): bool
    {
        if ($v === null) {
            return false;
        }
        if (is_bool($v)) {
            return $v;
        }
        if (is_numeric($v)) {
            return abs((float) $v) > 1e-12;
        }
        if (is_string($v)) {
            $s = trim($v);

            return $s !== '' && strtolower($s) !== 'false' && $s !== '0';
        }

        return true;
    }

    /**
     * 原子公式：整段为单函数调用、CONCAT、IF 族、或退回纯算术 evalNumeric。
     */
    private function evaluateAtomic(string $expr, array $row): mixed
    {
        $expr = trim($expr);
        [$known, $this->leading] = [$this->leading, null];
        if ($known !== null && $known[0] === $expr && $known[1] === $row) {
            return $known[2];
        }
        if ($expr === '') {
            return null;
        }
        $up = strtoupper($expr);
        if (str_starts_with($up, 'CONCAT(')) {
            return $this->evalConcat($expr, $row);
        }
        $logic = $this->tryEvalLogicFunctions($expr, $row);
        if ($logic !== null) {
            return $logic;
        }
        if (str_starts_with($up, 'ROUND(')) {
            return $this->evalRound($expr, $row);
        }
        $math = $this->tryEvalMathFunctions($expr, $row);
        if ($math !== null) {
            return $math;
        }
        if (str_starts_with($up, 'ABS(')) {
            return abs($this->evaluateNumericExpr($this->balancedInner($expr, 'ABS'), $row));
        }
        if (str_starts_with($up, 'CEIL(')) {
            return ceil($this->evaluateNumericExpr($this->balancedInner($expr, 'CEIL'), $row));
        }
        if (str_starts_with($up, 'FLOOR(')) {
            return floor($this->evaluateNumericExpr($this->balancedInner($expr, 'FLOOR'), $row));
        }
        if (str_starts_with($up, 'LENGTH(')) {
            $inner = $this->balancedInner($expr, 'LENGTH');

            return strlen($this->evalStringy($inner, $row));
        }
        if (str_starts_with($up, 'SUBSTRING(')) {
            return $this->evalSubstring($expr, $row);
        }
        if (str_starts_with($up, 'DATE_FORMAT(')) {
            return $this->evalDateFormat($expr, $row);
        }
        if (str_starts_with($up, 'YEAR(')) {
            return $this->extractDatePart($this->balancedInner($expr, 'YEAR'), $row, 'Y');
        }
        if (str_starts_with($up, 'MONTH(')) {
            return $this->extractDatePart($this->balancedInner($expr, 'MONTH'), $row, 'm');
        }
        if (str_starts_with($up, 'DAY(')) {
            return $this->extractDatePart($this->balancedInner($expr, 'DAY'), $row, 'd');
        }
        if (str_starts_with($up, 'NOW(')) {
            return \App\Support\Jdy2DataFactoryLimits::businessNow(); // jdy2-audit: Z-113 business timezone
        }
        $extra = $this->tryEvalExtraFunctions($expr, $row);
        if ($extra !== null) {
            return $extra;
        }

        return $this->evalNumeric($expr, $row);
    }

    /**
     * jdy2-g6: 补的常用文本 / 日期函数（CONCATENATE、LEN、LEFT、RIGHT、MID、UPPER、LOWER、TRIM、TODAY、ISEMPTY、VALUE）。
     * 文本按字符（中文算 1 个）处理；TRIM 只去首尾空白；TODAY 与 NOW 相同（与前端预览一致）。不是这些函数时返回 null。
     */
    private function tryEvalExtraFunctions(string $expr, array $row): mixed
    {
        $t = trim($expr);
        $up = strtoupper($t);
        if (! preg_match('/^([A-Z]+)\(/', $up, $m) || ! $this->isWholeCall($t, strlen($m[1]))) {
            return null;
        }
        $name = $m[1];
        $inner = fn (): string => substr($t, strlen($name) + 1, -1);
        $args = fn (): array => array_map('trim', $this->splitTopLevelComma($inner()));
        $str = fn (string $a): string => $this->evalStringy($a, $row);
        $num = fn (string $a): float => $this->evaluateNumericExpr($a, $row);

        switch ($name) {
            case 'CONCATENATE':
                return implode('', array_map($str, $args()));
            case 'LEN':
                return mb_strlen($str($inner()), 'UTF-8');
            case 'LEFT':
            case 'RIGHT':
                $a = $args();
                $s = $str($a[0] ?? '');
                $n = isset($a[1]) ? max(0, (int) round($num($a[1]))) : 1;
                if ($n === 0) {
                    return '';
                }

                return $name === 'LEFT' ? mb_substr($s, 0, $n, 'UTF-8') : mb_substr($s, -$n, null, 'UTF-8');
            case 'MID':
                $a = $args();
                $s = $str($a[0] ?? '');
                $start = max(1, (int) round($num($a[1] ?? '1')));
                $len = isset($a[2]) ? max(0, (int) round($num($a[2]))) : mb_strlen($s, 'UTF-8');

                return mb_substr($s, $start - 1, $len, 'UTF-8');
            case 'UPPER':
                return mb_strtoupper($str($inner()), 'UTF-8');
            case 'LOWER':
                return mb_strtolower($str($inner()), 'UTF-8');
            case 'TRIM':
                return trim($str($inner()));
            case 'TODAY':
                // 与前端预览、函数说明一致：同 NOW，返回 Y-m-d H:i:s
                return \App\Support\Jdy2DataFactoryLimits::businessNow();
            case 'ISEMPTY':
                $a = trim($inner());
                $v = preg_match('/^\[[^\]]+\]$/', $a) ? $this->rowGet($row, trim($a, '[]')) : ($a === '' ? '' : $this->evalLeadingText(preg_match('/^[A-Za-z_]\w*\(/', $a) === 1 ? $this->leadingCallText($a) : $a, $row));

                return $v === null || (is_string($v) && trim($v) === '') || (is_array($v) && $v === []);
            case 'VALUE':
                $v = trim(str_replace([',', '，'], '', $str($inner())));

                return is_numeric($v) ? (float) $v : 0.0;
        }

        return null;
    }

    /** 整段就是一个函数调用：名字后的左括号和最后一个字符配对 */
    private function isWholeCall(string $t, int $nameLen): bool
    {
        if (! str_ends_with($t, ')')) {
            return false;
        }
        $depth = 0;
        $inQuote = null;
        $len = strlen($t);
        for ($i = $nameLen; $i < $len; $i++) {
            $ch = $t[$i];
            if ($inQuote !== null) {
                if ($ch === $inQuote && $t[$i - 1] !== '\\') {
                    $inQuote = null;
                }

                continue;
            }
            if ($ch === "'" || $ch === '"') {
                $inQuote = $ch;
            } elseif ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
                if ($depth === 0) {
                    return $i === $len - 1;
                }
            }
        }

        return false;
    }

    private function evalRound(string $expr, array $row): float
    {
        $inner = $this->balancedInner($expr, 'ROUND');
        $parts = $this->splitTopLevelComma($inner);
        if ($parts === []) {
            return 0.0;
        }
        $x = $this->evaluateNumericExpr(trim($parts[0]), $row);
        $n = isset($parts[1]) ? (int) round($this->evaluateNumericExpr(trim($parts[1]), $row)) : 0;
        $n = max(0, min(20, $n));

        return round($x, $n);
    }

    private function evalConcat(string $expr, array $row): string
    {
        $inner = $this->balancedInner($expr, 'CONCAT');
        $parts = $this->splitTopLevelComma($inner);
        $out = '';
        foreach ($parts as $p) {
            $out .= $this->evalStringy(trim($p), $row);
        }

        return $out;
    }

    private function evalIf(string $expr, array $row): mixed
    {
        $inner = $this->balancedInner($expr, 'IF');
        $parts = $this->splitTopLevelComma($inner);
        if (count($parts) < 3) {
            return null;
        }
        $truth = $this->evalConditionOrNumeric(trim($parts[0]), $row);

        return $truth ? $this->evalGeneric(trim($parts[1]), $row) : $this->evalGeneric(trim($parts[2]), $row);
    }

    /**
     * 逻辑函数：IFS 须先于 IF；与标准逻辑函数语义（AND/FALSE/IF/IFS/NOT/OR/TRUE/XOR）对齐。
     *
     * @return mixed|null 非上述函数时返回 null
     */
    private function tryEvalLogicFunctions(string $expr, array $row): mixed
    {
        $t = trim($expr);
        $up = strtoupper($t);
        if (str_starts_with($up, 'IFS(')) {
            return $this->evalIfs($t, $row);
        }
        if (str_starts_with($up, 'IF(')) {
            return $this->evalIf($t, $row);
        }
        if (str_starts_with($up, 'AND(')) {
            return $this->evalAnd($t, $row);
        }
        if (str_starts_with($up, 'OR(')) {
            return $this->evalOr($t, $row);
        }
        if (str_starts_with($up, 'XOR(')) {
            return $this->evalXor($t, $row);
        }
        if (str_starts_with($up, 'NOT(')) {
            return $this->evalNot($t, $row);
        }
        if (str_starts_with($up, 'TRUE(')) {
            return true;
        }
        if (str_starts_with($up, 'FALSE(')) {
            return false;
        }

        return null;
    }

    private function evalIfs(string $expr, array $row): mixed
    {
        $inner = $this->balancedInner($expr, 'IFS');
        $parts = $this->splitTopLevelComma($inner);
        if (count($parts) < 2 || count($parts) % 2 !== 0) {
            return null;
        }
        for ($i = 0; $i + 1 < count($parts); $i += 2) {
            if ($this->evalConditionOrNumeric(trim($parts[$i]), $row)) {
                return $this->evalGeneric(trim($parts[$i + 1]), $row);
            }
        }

        return null;
    }

    private function evalAnd(string $expr, array $row): bool
    {
        $inner = $this->balancedInner($expr, 'AND');
        $parts = $this->splitTopLevelComma($inner);
        if ($parts === []) {
            return false;
        }
        foreach ($parts as $p) {
            if (! $this->evalConditionOrNumeric(trim($p), $row)) {
                return false;
            }
        }

        return true;
    }

    private function evalOr(string $expr, array $row): bool
    {
        $inner = $this->balancedInner($expr, 'OR');
        $parts = $this->splitTopLevelComma($inner);
        foreach ($parts as $p) {
            if ($this->evalConditionOrNumeric(trim($p), $row)) {
                return true;
            }
        }

        return false;
    }

    private function evalXor(string $expr, array $row): bool
    {
        $inner = $this->balancedInner($expr, 'XOR');
        $parts = $this->splitTopLevelComma($inner);
        $n = 0;
        foreach ($parts as $p) {
            if ($this->evalConditionOrNumeric(trim($p), $row)) {
                $n++;
            }
        }

        return $n % 2 === 1;
    }

    private function evalNot(string $expr, array $row): bool
    {
        $inner = $this->balancedInner($expr, 'NOT');

        return ! $this->evalConditionOrNumeric(trim($inner), $row);
    }

    private function evalGeneric(string $expr, array $row): mixed
    {
        $t = trim($expr);
        if ($t === '') {
            return null;
        }
        if ($this->continuesAfterCall($t, $row)) {
            return $this->evaluateWithArithmetic($t, $row);
        }
        $up = strtoupper($t);
        if (str_starts_with($up, 'CONCAT(')) {
            return $this->evalConcat($t, $row);
        }
        if (str_starts_with($up, 'ROUND(')) {
            return $this->evalRound($t, $row);
        }
        $logic = $this->tryEvalLogicFunctions($t, $row);
        if ($logic !== null) {
            return $logic;
        }
        $math = $this->tryEvalMathFunctions($t, $row);
        if ($math !== null) {
            return $math;
        }
        if ($t[0] === "'" || $t[0] === '"') {
            return $this->stripQuotes($t);
        }
        if (preg_match('/^\[[^\]]+\]$/', $t)) {
            return $this->rowGet($row, trim($t, '[]'));
        }
        if (preg_match('/\[[^\]]+\]/', $t) || preg_match('#^[\d.+\-*/()\s]+$#', $t)) {
            return $this->evaluate($t, $row);
        }

        return $this->evalStringy($t, $row);
    }

    private function evalStringy(string $expr, array $row): string
    {
        $t = trim($expr);
        if ($t === '') {
            return '';
        }
        if ($this->continuesAfterCall($t, $row)) {
            return $this->resultText($this->evaluateWithArithmetic($t, $row));
        }

        return $this->evalLeadingText($t, $row);
    }

    private function resultText(mixed $v): string
    {
        return is_bool($v) ? ($v ? 'true' : 'false') : ($v === -0.0 ? '0' : (string) $v);
    }

    /** 只看开头那个函数。ISEMPTY 判断的是它有没有值，后面接的加减乘除不参与 */
    private function evalLeadingText(string $t, array $row): string
    {
        $up = strtoupper($t);
        if (str_starts_with($up, 'CONCAT(')) {
            return $this->evalConcat($t, $row);
        }
        $logic = $this->tryEvalLogicFunctions($t, $row);
        if ($logic !== null) {
            return is_bool($logic) ? ($logic ? 'true' : 'false') : (string) $logic;
        }
        $math = $this->tryEvalMathFunctions($t, $row);
        if ($math !== null) {
            return (string) $math;
        }
        if ($t[0] === "'" || $t[0] === '"') {
            return $this->stripQuotes($t);
        }
        if (str_starts_with($up, 'SUBSTRING(')) {
            return (string) $this->evalSubstring($t, $row);
        }
        if (str_starts_with($up, 'DATE_FORMAT(')) {
            return (string) $this->evalDateFormat($t, $row);
        }
        if (str_starts_with($up, 'NOW(')) {
            return \App\Support\Jdy2DataFactoryLimits::businessNow(); // jdy2-audit: Z-113 business timezone
        }
        $extra = $this->tryEvalExtraFunctions($t, $row);
        if ($extra !== null) {
            return is_bool($extra) ? ($extra ? 'true' : 'false') : (string) $extra;
        }
        if (preg_match('/^\[[^\]]+\]$/', $t)) {
            $v = $this->rowGet($row, trim($t, '[]'));

            return $v === null ? '' : (string) $v;
        }
        if (is_numeric($t)) {
            return (string) $t;
        }

        return $this->resultText($this->evaluate($t, $row));
    }

    private function evalSubstring(string $expr, array $row): string
    {
        $inner = $this->balancedInner($expr, 'SUBSTRING');
        $parts = $this->splitTopLevelComma($inner);
        if ($parts === []) {
            return '';
        }
        $s = $this->evalStringy(trim($parts[0]), $row);
        $start = (int) round($this->evaluateNumericExpr(trim($parts[1] ?? '1'), $row));
        $len = isset($parts[2]) ? (int) round($this->evaluateNumericExpr(trim($parts[2]), $row)) : null;
        if ($start > 0) {
            $start -= 1;
        }
        if ($start < 0) {
            $start = 0;
        }
        if ($len === null) {
            return substr($s, $start);
        }
        if ($len < 0) {
            return '';
        }

        return substr($s, $start, $len);
    }

    private function evalDateFormat(string $expr, array $row): string
    {
        $inner = $this->balancedInner($expr, 'DATE_FORMAT');
        $parts = $this->splitTopLevelComma($inner);
        if (count($parts) < 2) {
            return '';
        }
        $raw = $this->evalStringy(trim($parts[0]), $row);
        $fmt = $this->stripQuotes(trim($parts[1]));
        $ts = strtotime($raw);

        if ($ts === false) {
            return '';
        }
        $map = [
            '%Y' => 'Y',
            '%m' => 'm',
            '%d' => 'd',
            '%H' => 'H',
            '%i' => 'i',
            '%s' => 's',
        ];
        $phpFmt = str_replace(array_keys($map), array_values($map), $fmt);

        return date($phpFmt, $ts);
    }

    private function extractDatePart(string $inner, array $row, string $part): ?int
    {
        $raw = $this->evalStringy(trim($inner), $row);
        /** Excel 导出常见 1995/3/20：将 / 规范为 - 便于 strtotime */
        $rawNorm = trim(str_replace('/', '-', $raw));
        if ($rawNorm === '') {
            return null;
        }
        $ts = strtotime($rawNorm);

        if ($ts === false) {
            return null;
        }

        return (int) date($part, $ts);
    }

    private function evalConditionOrNumeric(string $cond, array $row): bool
    {
        $cond = trim($cond);
        // == 必须写在单个 = 前面，否则 100==100 只会吃掉第一个 =，右边剩下 =100。
        foreach (['>=', '<=', '!=', '<>', '==', '=', '>', '<'] as $op) {
            $pos = $this->findTopLevelOp($cond, $op);
            if ($pos !== null) {
                $l = trim(substr($cond, 0, $pos));
                $r = trim(substr($cond, $pos + strlen($op)));

                return $this->cmpOp($l, $r, $op, $row);
            }
        }

        return $this->isTruthy($this->evaluate($cond, $row));
    }

    private function findTopLevelOp(string $s, string $op): ?int
    {
        $depth = 0;
        $inQuote = null;
        $len = strlen($s);
        $opLen = strlen($op);
        for ($i = 0; $i <= $len - $opLen; $i++) {
            $ch = $s[$i];
            if ($inQuote !== null) {
                if ($ch === $inQuote && ($i === 0 || $s[$i - 1] !== '\\')) {
                    $inQuote = null;
                }

                continue;
            }
            if ($ch === "'" || $ch === '"') {
                $inQuote = $ch;

                continue;
            }
            if ($ch === '(') {
                $depth++;

                continue;
            }
            if ($ch === ')') {
                $depth = max(0, $depth - 1);

                continue;
            }
            if ($depth === 0 && substr($s, $i, $opLen) === $op) {
                return $i;
            }
        }

        return null;
    }

    private function cmpOp(string $leftExpr, string $rightExpr, string $op, array $row): bool
    {
        $lv = $this->operandValue($leftExpr, $row);
        $rv = $this->operandValue($rightExpr, $row);
        $op = match ($op) {
            '<>' => '!=',
            '==' => '=',
            default => $op,
        };

        return match ($op) {
            '=' => $this->looseEq($lv, $rv),
            '!=' => ! $this->looseEq($lv, $rv),
            '>' => $this->cmpNumPair($lv, $rv) > 0,
            '>=' => $this->cmpNumPair($lv, $rv) >= 0,
            '<' => $this->cmpNumPair($lv, $rv) < 0,
            '<=' => $this->cmpNumPair($lv, $rv) <= 0,
            default => false,
        };
    }

    private function operandValue(string $expr, array $row): mixed
    {
        $e = trim($expr);
        if ($e === '') {
            return null;
        }
        if (preg_match('/^\[[^\]]+\]$/', $e)) {
            return $this->rowGet($row, trim($e, '[]'));
        }
        if (is_numeric($e)) {
            return 0 + (float) $e;
        }
        if ($e[0] === "'" || $e[0] === '"') {
            return $this->stripQuotes($e);
        }

        return $this->evaluate($e, $row);
    }

    private function looseEq(mixed $a, mixed $b): bool
    {
        if ($a === null && $b === null) {
            return true;
        }
        if ($a === null || $b === null) {
            return false;
        }
        if (is_numeric($a) && is_numeric($b)) {
            return abs(((float) $a) - ((float) $b)) < 1e-9;
        }

        return trim((string) $a) === trim((string) $b);
    }

    private function cmpNumPair(mixed $a, mixed $b): int
    {
        $fa = is_numeric($a) ? (float) $a : null;
        $fb = is_numeric($b) ? (float) $b : null;
        if ($fa !== null && $fb !== null) {
            return $fa < $fb ? -1 : ($fa > $fb ? 1 : 0);
        }

        return strcmp((string) $a, (string) $b);
    }

    private function evalNumeric(string $expr, array $row): float
    {
        $expr = trim($expr);
        $expr = (string) preg_replace_callback('/\[\s*([^\]]+?)\s*\]/', function ($m) use ($row) {
            return $this->numberToken($this->toFloatish($this->rowGet($row, trim($m[1]))));
        }, $expr);
        $expr = preg_replace('/\s+/', '', $expr) ?? '';
        if ($expr === '' || ! preg_match('#^[0-9+\-*/().]+$#', $expr)) {
            return 0.0;
        }
        $this->str = $expr;
        $this->pos = 0;
        $v = $this->parseAddSub();
        if ($this->pos < strlen($this->str)) {
            return 0.0;
        }

        return $v;
    }

    private function numberToken(float $f): string
    {
        if (! is_finite($f)) {
            return '0';
        }

        return rtrim(rtrim(sprintf('%.12F', $f), '0'), '.') ?: '0';
    }

    /**
     * 解析参与算术的数值；带 % / 全角 ％ 后缀时按百分比（14.0% → 0.14）。
     */
    private function toFloatish(mixed $v): float
    {
        if ($v === null || $v === '') {
            return 0.0;
        }
        if (is_bool($v)) {
            return $v ? 1.0 : 0.0;
        }
        if (is_int($v) || is_float($v)) {
            return (float) $v;
        }
        $s = trim((string) $v);
        if ($s === '') {
            return 0.0;
        }
        if (preg_match('/^(-?[\d.,]+)\s*[%％]$/u', $s, $m)) {
            $n = (float) str_replace(',', '', $m[1]);
            return is_finite($n) ? $n / 100.0 : 0.0;
        }
        $s = str_replace(',', '', $s);

        return is_numeric($s) ? (float) $s : 0.0;
    }

    private function parseAddSub(): float
    {
        $v = $this->parseMulDiv();
        while ($this->pos < strlen($this->str)) {
            $op = $this->str[$this->pos];
            if ($op !== '+' && $op !== '-') {
                break;
            }
            $this->pos++;
            $r = $this->parseMulDiv();
            $v = $op === '+' ? $v + $r : $v - $r;
        }

        return $v;
    }

    private function parseMulDiv(): float
    {
        $v = $this->parseUnary();
        while ($this->pos < strlen($this->str)) {
            $op = $this->str[$this->pos];
            if ($op !== '*' && $op !== '/') {
                break;
            }
            $this->pos++;
            $r = $this->parseUnary();
            $v = $op === '*' ? $v * $r : ($r != 0.0 ? $v / $r : 0.0);
        }

        return $v;
    }

    private function parseUnary(): float
    {
        if ($this->pos < strlen($this->str) && $this->str[$this->pos] === '-') {
            $this->pos++;

            return - $this->parseUnary();
        }
        if ($this->pos < strlen($this->str) && $this->str[$this->pos] === '+') {
            $this->pos++;

            return $this->parseUnary();
        }

        return $this->parsePrimary();
    }

    private function parsePrimary(): float
    {
        if ($this->pos >= strlen($this->str)) {
            return 0.0;
        }
        if ($this->str[$this->pos] === '(') {
            $this->pos++;
            $v = $this->parseAddSub();
            if ($this->pos < strlen($this->str) && $this->str[$this->pos] === ')') {
                $this->pos++;
            }

            return $v;
        }
        $start = $this->pos;
        while ($this->pos < strlen($this->str) && strpos('0123456789.', $this->str[$this->pos]) !== false) {
            $this->pos++;
        }
        if ($start === $this->pos) {
            return 0.0;
        }
        $num = substr($this->str, $start, $this->pos - $start);

        return (float) $num;
    }

    private function balancedInner(string $expr, string $funcName): string
    {
        $start = stripos($expr, $funcName);
        if ($start === false) {
            return '';
        }
        $open = $start + strlen($funcName);
        if ($open >= strlen($expr) || $expr[$open] !== '(') {
            return '';
        }
        $depth = 0;
        $end = null;
        for ($i = $open; $i < strlen($expr); $i++) {
            $c = $expr[$i];
            if ($c === '(') {
                $depth++;
            } elseif ($c === ')') {
                $depth--;
                if ($depth === 0) {
                    $end = $i;
                    break;
                }
            }
        }
        if ($end === null) {
            return '';
        }

        return substr($expr, $open + 1, $end - $open - 1);
    }

    /**
     * @return list<string>
     */
    private function splitTopLevelComma(string $inner): array
    {
        $parts = [];
        $buf = '';
        $depth = 0;
        $inQuote = null;
        $len = strlen($inner);
        for ($i = 0; $i < $len; $i++) {
            $ch = $inner[$i];
            if ($inQuote !== null) {
                $buf .= $ch;
                if ($ch === $inQuote && ($i === 0 || $inner[$i - 1] !== '\\')) {
                    $inQuote = null;
                }

                continue;
            }
            if (($ch === "'" || $ch === '"') && ($i === 0 || $inner[$i - 1] !== '\\')) {
                $inQuote = $ch;
                $buf .= $ch;

                continue;
            }
            if ($ch === '(') {
                $depth++;
                $buf .= $ch;

                continue;
            }
            if ($ch === ')') {
                $depth = max(0, $depth - 1);
                $buf .= $ch;

                continue;
            }
            if ($ch === ',' && $depth === 0) {
                $parts[] = $buf;
                $buf = '';

                continue;
            }
            $buf .= $ch;
        }
        if ($buf !== '') {
            $parts[] = $buf;
        }

        return $parts;
    }

    private function stripQuotes(string $t): string
    {
        $q = $t[0] ?? '';
        if (($q === "'" || $q === '"') && strlen($t) >= 2 && substr($t, -1) === $q) {
            return substr($t, 1, -1);
        }

        return $t;
    }

    private function tryEvalMathFunctions(string $expr, array $row): mixed
    {
        $t = trim($expr);
        $up = strtoupper($t);
        if (str_starts_with($up, 'SUMIF(')) {
            return $this->evalSumIf($t, $row);
        }
        if (str_starts_with($up, 'COUNTIF(')) {
            return $this->evalCountIf($t, $row);
        }
        if (str_starts_with($up, 'SUM(')) {
            return $this->evalSumAgg($this->balancedInner($t, 'SUM'), $row);
        }
        if (str_starts_with($up, 'AVERAGE(')) {
            return $this->evalAverageAgg($this->balancedInner($t, 'AVERAGE'), $row);
        }
        if (str_starts_with($up, 'PRODUCT(')) {
            return $this->evalProductAgg($this->balancedInner($t, 'PRODUCT'), $row);
        }
        if (str_starts_with($up, 'MAX(')) {
            return $this->evalMaxMinAgg($this->balancedInner($t, 'MAX'), $row, true);
        }
        if (str_starts_with($up, 'MIN(')) {
            return $this->evalMaxMinAgg($this->balancedInner($t, 'MIN'), $row, false);
        }
        if (str_starts_with($up, 'COUNT(')) {
            return (float) $this->evalCountAgg($this->balancedInner($t, 'COUNT'), $row);
        }
        if (str_starts_with($up, 'MOD(')) {
            return $this->evalModFunc($t, $row);
        }
        if (str_starts_with($up, 'POWER(')) {
            return $this->evalPowerFunc($t, $row);
        }
        if (str_starts_with($up, 'SQRT(')) {
            $x = $this->evalNumericArg($this->balancedInner($t, 'SQRT'), $row);

            return ($x < 0.0 || ! is_finite($x)) ? 0.0 : sqrt($x);
        }
        if (str_starts_with($up, 'LOG(')) {
            return $this->evalLogFunc($t, $row);
        }
        if (str_starts_with($up, 'INT(')) {
            return (float) (int) floor($this->evalNumericArg($this->balancedInner($t, 'INT'), $row));
        }
        if (str_starts_with($up, 'CEILING(')) {
            return $this->evalCeilingFunc($t, $row);
        }
        if (str_starts_with($up, 'LARGE(')) {
            return $this->evalLargeSmallAgg($this->balancedInner($t, 'LARGE'), $row, true);
        }
        if (str_starts_with($up, 'SMALL(')) {
            return $this->evalLargeSmallAgg($this->balancedInner($t, 'SMALL'), $row, false);
        }
        if (str_starts_with($up, 'RAND(')) {
            return (float) mt_rand() / (float) mt_getrandmax();
        }
        if (str_starts_with($up, 'RADIANS(')) {
            return deg2rad($this->evalNumericArg($this->balancedInner($t, 'RADIANS'), $row));
        }
        if (str_starts_with($up, 'COS(')) {
            return cos($this->evalNumericArg($this->balancedInner($t, 'COS'), $row));
        }
        if (str_starts_with($up, 'SIN(')) {
            return sin($this->evalNumericArg($this->balancedInner($t, 'SIN'), $row));
        }
        if (str_starts_with($up, 'COT(')) {
            $x = $this->evalNumericArg($this->balancedInner($t, 'COT'), $row);
            $tan = tan($x);

            return ($tan == 0.0 || ! is_finite($tan)) ? 0.0 : 1.0 / $tan;
        }
        if (str_starts_with($up, 'FIXED(')) {
            return $this->evalFixedFunc($t, $row);
        }

        return null;
    }

    /** @return list<float> */
    private function evalNumericVarargs(string $inner, array $row): array
    {
        if (trim($inner) === '') {
            return [];
        }
        $out = [];
        foreach ($this->splitTopLevelComma($inner) as $p) {
            $out[] = $this->evaluateNumericExpr(trim($p), $row);
        }

        return $out;
    }

    private function evalSumAgg(string $inner, array $row): float
    {
        return array_sum($this->evalNumericVarargs($inner, $row));
    }

    private function evalAverageAgg(string $inner, array $row): float
    {
        $xs = $this->evalNumericVarargs($inner, $row);
        if ($xs === []) {
            return 0.0;
        }

        return array_sum($xs) / count($xs);
    }

    private function evalProductAgg(string $inner, array $row): float
    {
        $xs = $this->evalNumericVarargs($inner, $row);
        if ($xs === []) {
            return 0.0;
        }
        $p = 1.0;
        foreach ($xs as $x) {
            $p *= $x;
        }

        return $p;
    }

    private function evalMaxMinAgg(string $inner, array $row, bool $max): float
    {
        $xs = array_values(array_filter(
            $this->evalNumericVarargs($inner, $row),
            static fn (float $x): bool => is_finite($x)
        ));
        if ($xs === []) {
            return 0.0;
        }

        return $max ? max($xs) : min($xs);
    }

    private function isCountableForCount(mixed $v): bool
    {
        if (is_bool($v)) {
            return false;
        }
        if (is_int($v) || is_float($v)) {
            return is_finite((float) $v);
        }
        $s = trim((string) ($v ?? ''));
        if ($s === '') {
            return false;
        }

        return is_numeric($s);
    }

    private function evalCountAgg(string $inner, array $row): int
    {
        $n = 0;
        foreach ($this->splitTopLevelComma($inner) as $p) {
            if ($this->isCountableForCount($this->operandValue(trim($p), $row))) {
                $n++;
            }
        }

        return $n;
    }

    private function criteriaMatch(mixed $cell, string $criteriaDisplay, array $row): bool
    {
        $c = trim($criteriaDisplay);
        if ($c === '') {
            return false;
        }
        foreach (['>=', '<=', '<>', '!=', '==', '=', '>', '<'] as $op) {
            if (str_starts_with($c, $op)) {
                $rhsRaw = trim(substr($c, strlen($op)));
                $rv = $this->operandValue($rhsRaw, $row);
                $useOp = match ($op) {
                    '<>' => '!=',
                    '==' => '=',
                    default => $op,
                };

                return match ($useOp) {
                    '=' => $this->looseEq($cell, $rv),
                    '!=' => ! $this->looseEq($cell, $rv),
                    '>' => $this->cmpNumPair($cell, $rv) > 0,
                    '>=' => $this->cmpNumPair($cell, $rv) >= 0,
                    '<' => $this->cmpNumPair($cell, $rv) < 0,
                    '<=' => $this->cmpNumPair($cell, $rv) <= 0,
                    default => false,
                };
            }
        }

        return $this->looseEq($cell, $this->operandValue($c, $row));
    }

    private function evalCountIf(string $expr, array $row): float
    {
        $inner = $this->balancedInner($expr, 'COUNTIF');
        $parts = $this->splitTopLevelComma($inner);
        if (count($parts) < 2) {
            return 0.0;
        }
        $cell = $this->operandValue(trim($parts[0]), $row);
        $crit = $this->evalStringy(trim($parts[1]), $row);

        return $this->criteriaMatch($cell, $crit, $row) ? 1.0 : 0.0;
    }

    private function evalSumIf(string $expr, array $row): float
    {
        $inner = $this->balancedInner($expr, 'SUMIF');
        $parts = $this->splitTopLevelComma($inner);
        if (count($parts) < 3) {
            return 0.0;
        }
        $testVal = $this->operandValue(trim($parts[0]), $row);
        $crit = $this->evalStringy(trim($parts[1]), $row);
        if (! $this->criteriaMatch($testVal, $crit, $row)) {
            return 0.0;
        }

        return $this->evaluateNumericExpr(trim($parts[2]), $row);
    }

    private function evalLargeSmallAgg(string $inner, array $row, bool $largest): float
    {
        $parts = $this->splitTopLevelComma($inner);
        if (count($parts) < 2) {
            return 0.0;
        }
        $k = max(1, (int) round($this->evalNumericArg(trim($parts[count($parts) - 1]), $row)));
        $vals = [];
        for ($i = 0; $i < count($parts) - 1; $i++) {
            $x = $this->evalNumericArg(trim($parts[$i]), $row);
            if (is_finite($x)) {
                $vals[] = $x;
            }
        }
        if ($k < 1 || $k > count($vals)) {
            return 0.0;
        }
        sort($vals, SORT_NUMERIC);
        if ($largest) {
            $vals = array_reverse($vals);
        }

        return $vals[$k - 1];
    }

    private function excelMod(float $n, float $d): float
    {
        if ($d == 0.0 || ! is_finite($n) || ! is_finite($d)) {
            return 0.0;
        }

        return $n - $d * floor($n / $d);
    }

    private function evalModFunc(string $expr, array $row): float
    {
        $parts = $this->splitTopLevelComma($this->balancedInner($expr, 'MOD'));

        return $this->excelMod(
            $this->evalNumericArg(trim($parts[0] ?? '0'), $row),
            $this->evalNumericArg(trim($parts[1] ?? '1'), $row)
        );
    }

    private function evalPowerFunc(string $expr, array $row): float
    {
        $parts = $this->splitTopLevelComma($this->balancedInner($expr, 'POWER'));
        $a = $this->evalNumericArg(trim($parts[0] ?? '0'), $row);
        $b = $this->evalNumericArg(trim($parts[1] ?? '1'), $row);

        return $a ** $b;
    }

    private function evalLogFunc(string $expr, array $row): float
    {
        $parts = $this->splitTopLevelComma($this->balancedInner($expr, 'LOG'));
        $x = $this->evalNumericArg(trim($parts[0] ?? '0'), $row);
        if ($x <= 0.0 || ! is_finite($x)) {
            return 0.0;
        }
        if (count($parts) < 2) {
            return log10($x);
        }
        $base = $this->evalNumericArg(trim($parts[1]), $row);
        if ($base <= 0.0 || $base == 1.0 || ! is_finite($base)) {
            return 0.0;
        }

        return log($x) / log($base);
    }

    private function evalCeilingFunc(string $expr, array $row): float
    {
        $parts = $this->splitTopLevelComma($this->balancedInner($expr, 'CEILING'));
        $x = $this->evalNumericArg(trim($parts[0] ?? '0'), $row);
        if (count($parts) < 2) {
            return ceil($x);
        }
        $sig = $this->evalNumericArg(trim($parts[1] ?? '1'), $row);
        if (! is_finite($sig) || $sig == 0.0) {
            return ceil($x);
        }
        $m = abs($sig);
        $ax = abs($x);
        $rounded = ceil($ax / $m) * $m;

        return $x < 0.0 ? -$rounded : $rounded;
    }

    private function evalFixedFunc(string $expr, array $row): string
    {
        $parts = $this->splitTopLevelComma($this->balancedInner($expr, 'FIXED'));
        $x = $this->evalNumericArg(trim($parts[0] ?? '0'), $row);
        $dec = max(0, min(20, (int) round($this->evalNumericArg(trim($parts[1] ?? '2'), $row))));
        if (! is_finite($x)) {
            $x = 0.0;
        }

        return number_format($x, $dec, '.', '');
    }

    private function rowGet(array $row, string $field): mixed
    {
        $field = trim($field);
        if ($field === '') {
            return null;
        }
        if (array_key_exists($field, $row)) {
            return $row[$field];
        }
        foreach ($row as $k => $v) {
            if ((string) $k === $field) {
                return $v;
            }
        }

        return null;
    }
}
