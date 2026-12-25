<?php

namespace App\FormulaAssist;

use App\Domain\Generation\Contract\FormulaNormalizer;

/**
 * 公式给用户之前的最后一道：函数在白名单里、字段真的存在且不重名、类型对得上、结果能存进目标字段。
 * 固定规则得出的和模型写的走同一道，不过就不给用。
 */
final class FormulaChecker
{
    /**
     * 函数 → [各参数要什么, 结果是什么]。参数类型后面带 ? 可以省略，带 * 可以重复。
     * num 数字 / date 日期 / text 文字（什么都收） / cond 条件 / any 随便 / nums 数字或明细里的一列 / fmt、unit 引号里的固定写法
     * 结果 same = 跟着分支走。
     */
    public const SIGNATURES = [
        'SUM' => [['nums*'], 'num'], 'AVERAGE' => [['nums*'], 'num'], 'MAX' => [['nums*'], 'num'], 'MIN' => [['nums*'], 'num'],
        'COUNT' => [['nums*'], 'num'], 'PRODUCT' => [['nums*'], 'num'],
        'ROUND' => [['num', 'num?'], 'num'], 'ABS' => [['num'], 'num'], 'CEIL' => [['num'], 'num'], 'FLOOR' => [['num'], 'num'],
        'INT' => [['num'], 'num'], 'MOD' => [['num', 'num'], 'num'], 'SQRT' => [['num'], 'num'], 'POWER' => [['num', 'num'], 'num'],
        'FIXED' => [['num', 'num?'], 'text'],
        'IF' => [['cond', 'any', 'any'], 'same'], 'IFS' => [['cond', 'any*'], 'same'],
        'AND' => [['cond*'], 'bool'], 'OR' => [['cond*'], 'bool'], 'NOT' => [['cond'], 'bool'], 'ISEMPTY' => [['any'], 'bool'],
        'TRUE' => [[], 'bool'], 'FALSE' => [[], 'bool'],
        'CONCAT' => [['text*'], 'text'], 'LEFT' => [['text', 'num'], 'text'], 'RIGHT' => [['text', 'num'], 'text'],
        'MID' => [['text', 'num', 'num'], 'text'], 'LEN' => [['text'], 'num'], 'TRIM' => [['text'], 'text'], 'TEXT' => [['text', 'text?'], 'text'],
        'UPPER' => [['text'], 'text'], 'LOWER' => [['text'], 'text'],
        'TODAY' => [[], 'date'], 'NOW' => [[], 'date'], 'YEAR' => [['date'], 'num'], 'MONTH' => [['date'], 'num'], 'DAY' => [['date'], 'num'],
        'DAYS' => [['date', 'date'], 'num'], 'TIMESTAMP' => [['date'], 'num'], 'DATEDELTA' => [['date', 'num'], 'date'],
        'WORKDAY' => [['date', 'num'], 'date'], 'NETWORKDAYS' => [['date', 'date'], 'num'], 'DATE_FORMAT' => [['date', 'fmt'], 'date'],
        'EDATE' => [['date', 'num'], 'date'], 'DATEDIF' => [['date', 'date', 'unit'], 'num'], 'DATE' => [['date'], 'date'],
        'YEARBEGIN' => [['date'], 'date'], 'YEAREND' => [['date'], 'date'], 'TIMECOMPARE' => [['date', 'date'], 'bool'],
    ];

    private const AGGREGATES = ['SUM', 'AVERAGE', 'MAX', 'MIN', 'COUNT', 'PRODUCT'];

    public const KIND_LABELS = ['num' => '数字', 'date' => '日期', 'text' => '文字', 'choice' => '选项', 'multi' => '多选', 'bool' => '「是不是」的判断', 'empty' => '空'];

    public function __construct(private readonly FieldBook $book) {}

    /** @return list<string> 现在能用的函数：平台放行的，且这里知道怎么检查的 */
    public static function functions(): array
    {
        return array_values(array_intersect(FormulaNormalizer::ALLOWED_FUNCTIONS, array_keys(self::SIGNATURES)));
    }

    /**
     * @return array{ast: array<string, mixed>, type: string, refs: list<array<string, mixed>>}
     *
     * @throws AssistException
     */
    public function check(string $formula): array
    {
        if (mb_strlen($formula) > (int) config('formula_assist.max_formula', 800)) {
            throw new AssistException('公式太长了，拆成几个字段分步算会更清楚');
        }
        $ast = Ast::parse($formula);
        $type = $this->type($ast);
        $this->fitsTarget($type, $ast);
        $refs = [];
        foreach (Ast::refs($ast) as $ref) {
            $refs[] = $this->field($ref);
        }

        return ['ast' => $ast, 'type' => $type, 'refs' => $refs];
    }

    /** @return array<string, mixed> */
    private function field(string $ref): array
    {
        $f = $this->book->byRef($ref);
        if ($f === null) {
            if ($ref === $this->book->target['ref'] || $ref === $this->book->target['label']) {
                throw new AssistException("「{$this->book->target['label']}」不能用自己来算自己");
            }
            throw new AssistException("表单里没有「{$ref}」这个字段");
        }
        if ($f === false) {
            throw new AssistException("表单里有不止一个「{$ref}」，公式分不清是哪一个，请先改个名字");
        }
        if (($why = $this->book->unusable($f)) !== null) {
            throw new AssistException($why);
        }

        return $f;
    }

    private function type(array $n, bool $columnOk = false): string
    {
        switch ($n['k']) {
            case 'num': return 'num';
            case 'str': return $n['v'] === '' ? 'empty' : 'text';
            case 'ref':
                $f = $this->field($n['v']);
                if ($f['col'] && ! $columnOk) {
                    throw new AssistException("「{$f['group']}」有很多行，「{$f['label']}」要先合计、平均或取最大最小，才能用在这里");
                }

                return $f['kind'];
            case 'neg':
                $this->need($n['e'], 'num', '加减乘除');

                return 'num';
            case 'bin':
                $this->need($n['l'], 'num', '加减乘除');
                $this->need($n['r'], 'num', '加减乘除');

                return 'num';
            case 'cmp':
                return $this->comparison($n);
            case 'call':
                return $this->call($n);
        }
        throw new AssistException('公式里有看不懂的部分');
    }

    private function comparison(array $n): string
    {
        $l = $this->type($n['l']);
        $r = $this->type($n['r']);
        if ($l === 'bool' || $r === 'bool') {
            throw new AssistException('判断的结果不能再拿来比大小');
        }
        if ($l === 'multi' || $r === 'multi') {
            throw new AssistException('多选字段不能直接比较，只能判断填没填');
        }
        if ($l === 'empty' || $r === 'empty') {
            throw new AssistException('判断填没填要用 ISEMPTY');
        }
        if ($l === 'date' || $r === 'date') {
            throw new AssistException('比较两个日期的早晚要用 TIMECOMPARE 或 TIMESTAMP，直接比会算错');
        }
        $order = ! in_array($n['o'], ['=', '!='], true);
        if ($order && ($l !== 'num' || $r !== 'num')) {
            throw new AssistException('只有数字能比大小');
        }
        if (($l === 'num') !== ($r === 'num')) {
            throw new AssistException('数字和文字不能直接比');
        }
        foreach ([[$n['l'], $n['r']], [$n['r'], $n['l']]] as [$field, $lit]) {
            if ($field['k'] === 'ref' && $lit['k'] === 'str') {
                $f = $this->field($field['v']);
                if ($f['kind'] === 'choice' && $f['options'] !== [] && ! in_array($lit['v'], array_column($f['options'], 'value'), true)) {
                    throw new AssistException("「{$f['label']}」没有「{$lit['v']}」这个选项");
                }
            }
        }

        return 'bool';
    }

    private function call(array $n): string
    {
        $name = $n['n'];
        if (! in_array($name, self::functions(), true)) {
            throw new AssistException("用了表单里不能用的函数 {$name}");
        }
        [$params, $ret] = self::SIGNATURES[$name];
        $args = $n['a'];
        $min = count(array_filter($params, static fn (string $p): bool => ! str_ends_with($p, '?')));
        $repeat = $params !== [] && str_ends_with((string) end($params), '*');
        if (count($args) < $min || (! $repeat && count($args) > count($params)) || ($name === 'IFS' && count($args) % 2 !== 0)) {
            throw new AssistException("函数 {$name} 的参数个数不对");
        }
        // 汇总函数的括号里再套括号，运行时会算错
        if (in_array($name, self::AGGREGATES, true)) {
            foreach ($args as $a) {
                Ast::walk($a, static function (array $x) use ($name): void {
                    if ($x['k'] === 'call') {
                        throw new AssistException("函数 {$name} 里面不能再套函数");
                    }
                });
                $hasColumn = array_filter(Ast::refs($a), fn (string $r): bool => $this->field($r)['col']) !== [];
                if ($hasColumn && $a['k'] !== 'ref') {
                    throw new AssistException("{$name} 只能汇总明细里现成的一列。要先算再合计，请在明细里加一列算好，再合计那一列");
                }
            }
        }
        // 老引擎里这几个位置只认字段、数字和加减乘除，再套函数会算成 0
        foreach (['DATEDELTA' => [1], 'MOD' => [0, 1]][$name] ?? [] as $i) {
            Ast::walk($args[$i], static function (array $x) use ($name): void {
                if ($x['k'] === 'call') {
                    throw new AssistException("函数 {$name} 的数字里面不能再套函数");
                }
            });
        }
        $types = [];
        foreach ($args as $i => $a) {
            $want = rtrim($params[min($i, count($params) - 1)], '?*');
            if ($name === 'IFS') {
                $want = $i % 2 === 0 ? 'cond' : 'any';
            }
            $types[$i] = $this->need($a, $want, "函数 {$name}");
        }
        if ($ret !== 'same') {
            // 只要年份、月份这类片段时，结果是文字不是日期
            return $name === 'DATE_FORMAT' && preg_match('/^%Y-(%m|\d\d)-(%d|\d\d)( %H:(%i|\d\d)(:(%s|\d\d))?)?$/', $args[1]['v']) !== 1 ? 'text' : $ret;
        }
        $branches = $name === 'IF' ? [$types[1], $types[2]] : array_values(array_filter($types, static fn (int $i): bool => $i % 2 === 1, ARRAY_FILTER_USE_KEY));
        $kinds = array_values(array_unique(array_filter($branches, static fn (string $t): bool => $t !== 'empty')));
        if ($kinds === []) {
            return 'empty';
        }
        if (count($kinds) === 1) {
            return $kinds[0];
        }
        if (array_diff($kinds, ['text', 'choice', 'num', 'multi']) === []) {
            return 'text';
        }
        throw new AssistException('几种情况算出来的东西不一样（有的是日期、有的不是），存不进同一个字段');
    }

    private function need(array $a, string $want, string $where): string
    {
        if (in_array($want, ['fmt', 'unit'], true)) {
            $ok = $a['k'] === 'str' && ($want === 'unit' ? in_array(strtoupper($a['v']), ['D', 'M', 'Y'], true) : preg_match('/^[%YmdHis0-9 :\/.年月日时分秒-]{2,30}$/u', $a['v']) === 1);
            if (! $ok) {
                throw new AssistException("{$where} 里的".($want === 'unit' ? '单位只能是 "D"、"M"、"Y"' : '日期格式不对'));
            }

            return 'text';
        }
        $t = $this->type($a, $want === 'nums');
        $label = self::KIND_LABELS[$t] ?? $t;
        $what = $a['k'] === 'ref' ? "「{$this->field($a['v'])['label']}」是{$label}" : "有一段算出来是{$label}";
        $ok = match ($want) {
            'num', 'nums' => $t === 'num',
            'date' => $t === 'date',
            'cond' => $t === 'bool',
            'text' => $t !== 'bool',
            default => $t !== 'bool',
        };
        if (! $ok) {
            throw new AssistException(match ($want) {
                'num', 'nums' => $t === 'date' ? "{$what}，不能直接加减乘除。日期往后推、算相差几天有专门的说法" : "{$what}，不能拿来做{$where}的计算，要用数字字段",
                'date' => "{$what}，这里要用日期字段",
                'cond' => '「如果」后面要是一个判断，例如大于、等于、没填',
                default => '判断的结果不能直接当内容用，请说清楚「是」的时候写什么、「不是」的时候写什么',
            });
        }

        return $t;
    }

    private function fitsTarget(string $type, array $ast): void
    {
        $t = $this->book->target;
        if ($t['kind'] === '') {
            throw new AssistException("「{$t['label']}」这种字段不支持自动计算");
        }
        $label = self::KIND_LABELS[$type] ?? $type;
        if ($type === 'bool') {
            throw new AssistException('这样算出来只有「是 / 不是」，请说清楚「是」的时候写什么、「不是」的时候写什么');
        }
        if ($type === 'empty') {
            throw new AssistException('这样算出来永远是空的');
        }
        if ($t['kind'] === 'num' && $type !== 'num') {
            throw new AssistException("「{$t['label']}」是数字字段，这样算出来的是{$label}，存不进去");
        }
        if ($t['kind'] === 'date' && $type !== 'date') {
            throw new AssistException("「{$t['label']}」是日期字段，这样算出来的是{$label}，存不进去");
        }
        if (in_array($t['kind'], ['choice', 'multi'], true)) {
            if ($type === 'date') {
                throw new AssistException("「{$t['label']}」是选项字段，存不了日期");
            }
            $values = array_column($t['options'], 'value');
            foreach (self::results($ast) as $lit) {
                if ($values !== [] && ! in_array($lit, $values, true)) {
                    throw new AssistException("「{$t['label']}」没有「{$lit}」这个选项");
                }
            }
        }
    }

    /** 公式可能直接给出的固定文字 @return list<string> */
    public static function results(array $n): array
    {
        if (in_array($n['k'], ['str', 'num'], true)) {
            return $n['v'] === '' ? [] : [$n['v']];
        }
        if ($n['k'] !== 'call' || ! in_array($n['n'], ['IF', 'IFS'], true)) {
            return [];
        }
        $out = [];
        foreach ($n['a'] as $i => $a) {
            if ($n['n'] === 'IF' ? $i > 0 : $i % 2 === 1) {
                $out = [...$out, ...self::results($a)];
            }
        }

        return $out;
    }
}
