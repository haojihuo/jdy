<?php

namespace App\FormulaAssist;

/**
 * 公式 → 大白话。只看公式本身，不看用户原话、也不用模型写的解释：
 * 解释和公式对不上时，用户才能看出「它理解错了」。
 */
final class Explainer
{
    private const PERIODS = [
        'month_start' => '那个月的第一天', 'month_end' => '那个月的最后一天', 'quarter_start' => '那个季度的第一天',
        'quarter_end' => '那个季度的最后一天', 'year_start' => '那一年的第一天', 'year_end' => '那一年的最后一天',
    ];

    private const DIFFS = ['diff_days' => '相差几天', 'diff_months' => '满几个月', 'diff_years' => '满几年', 'diff_workdays' => '有几个工作日（两头都算，跳过周六周日）'];

    /** @var array<string, true> */
    private array $notes = [];

    private readonly Templates $templates;

    public function __construct(private readonly FieldBook $book)
    {
        $this->templates = new Templates;
    }

    /** @return array{text: string, notes: list<string>} */
    public function explain(array $ast): array
    {
        $this->notes = [];
        $text = (string) preg_replace('/(?<=」) +(?=[^\d ])| +(?=「)/u', '', $this->say($ast));

        return ['text' => $text.'。', 'notes' => array_keys($this->notes)];
    }

    private function say(array $n): string
    {
        if (($hit = $this->templates->recognize($n)) !== null) {
            return $this->sayTemplate($hit[0], $hit[1]);
        }
        switch ($n['k']) {
            case 'num': return $n['v'];
            case 'str': return $n['v'] === '' ? '空着' : '“'.$n['v'].'”';
            case 'ref':
                $f = $this->book->byRef($n['v']);

                return '「'.(is_array($f) ? FieldBook::name($f) : $n['v']).'」';
            case 'neg': return '负的'.$this->wrap($n['e']);
            case 'bin':
                $word = ['+' => '加', '-' => '减', '*' => '乘', '/' => '除以'][$n['o']];
                $mul = in_array($n['o'], ['*', '/'], true);
                $l = $mul && self::isSum($n['l']) ? '（'.$this->say($n['l']).'）' : $this->say($n['l']);
                $r = ($n['r']['k'] === 'bin' && ($mul || self::isSum($n['r']))) ? '（'.$this->say($n['r']).'）' : $this->say($n['r']);

                return $l.' '.$word.' '.$r;
            case 'cmp': return $this->sayCompare($n);
            case 'call': return $this->sayCall($n);
        }

        return '';
    }

    private static function isSum(array $n): bool
    {
        return $n['k'] === 'bin' && in_array($n['o'], ['+', '-'], true);
    }

    private function wrap(array $n): string
    {
        return $n['k'] === 'bin' ? '（'.$this->say($n).'）' : $this->say($n);
    }

    /** @param array<string, array<string, mixed>> $b */
    private function sayTemplate(string $key, array $b): string
    {
        if ($key === 'add_months') {
            [$back, $dur] = $this->months($b['n']);
            $this->notes['那个月没有这一天时，取当月最后一天（例如 1 月 31 日往后推 1 个月是 2 月最后一天）'] = true;

            return $this->from($b['d']).($back ? '往前推 ' : '往后推 ').$dur;
        }
        if ($key === 'add_days' || $key === 'add_workdays') {
            [$back, $dur] = $this->count($b['n'], $key === 'add_days' ? '天' : '个工作日');
            if ($key === 'add_workdays') {
                $this->notes['工作日只跳过周六周日，没有算法定节假日和调休'] = true;
            }

            return $this->from($b['d']).($back ? '往前推 ' : '往后推 ').$dur;
        }
        if (isset(self::PERIODS[$key])) {
            return $this->say($b['d']).self::PERIODS[$key];
        }
        if (isset(self::DIFFS[$key])) {
            if ($key === 'diff_workdays') {
                $this->notes['工作日只跳过周六周日，没有算法定节假日和调休'] = true;
            } else {
                $this->notes['后面的日期比前面的早时，得到负数'] = true;
            }

            return '从'.$this->say($b['a']).'到'.$this->say($b['b']).self::DIFFS[$key];
        }

        return $key === 'date_only' ? $this->say($b['d']).($b['d']['k'] === 'call' && in_array($b['d']['n'], ['TODAY', 'NOW'], true) ? '' : '（只要年月日）') : '';
    }

    /** 连着推时说「从……往后推 6 年，再往前推 1 天」 */
    private function from(array $d): string
    {
        $said = $this->say($d);

        return in_array($this->templates->recognize($d)[0] ?? '', ['add_months', 'add_days', 'add_workdays'], true) ? $said.'，再' : '从'.$said;
    }

    /** 月数：12 的倍数说成年 @return array{0: bool, 1: string} */
    private function months(array $n): array
    {
        if ($n['k'] === 'num') {
            $v = (float) $n['v'];
            $abs = abs($v);
            if ($abs > 0 && fmod($abs, 12.0) === 0.0) {
                return [$v < 0, self::plain($abs / 12).' 年'];
            }
            if ($abs > 12 && floor($abs) === $abs) {
                return [$v < 0, intdiv((int) $abs, 12).' 年零 '.((int) $abs % 12).' 个月'];
            }

            return [$v < 0, self::plain($abs).' 个月'];
        }
        if ($n['k'] === 'bin' && $n['o'] === '*' && $n['l']['k'] === 'num') {
            $v = (float) $n['l']['v'];
            $abs = abs($v);
            if ($abs === 12.0) {
                return [$v < 0, $this->say($n['r']).'年'];
            }
            if ($abs === 3.0) {
                return [$v < 0, $this->say($n['r']).'个季度'];
            }
            if ($abs === 1.0) {
                return [$v < 0, $this->say($n['r']).'个月'];
            }
        }
        if ($n['k'] === 'bin' && $n['o'] === '+' && $n['l']['k'] === 'bin') {
            [$back, $years] = $this->months($n['l']);
            if (! $back && str_ends_with($years, '年')) {
                return [false, $years.'零'.$this->months($n['r'])[1]];
            }
        }

        return [false, $this->wrap($n).'个月'];
    }

    /** @return array{0: bool, 1: string} */
    private function count(array $n, string $unit): array
    {
        if ($n['k'] === 'num') {
            return [(float) $n['v'] < 0, self::plain(abs((float) $n['v'])).' '.$unit];
        }
        if ($n['k'] === 'bin' && $n['o'] === '*' && $n['l']['k'] === 'num') {
            $v = (float) $n['l']['v'];
            if (abs($v) === 1.0) {
                return [$v < 0, $this->say($n['r']).$unit];
            }
            if (abs($v) === 7.0 && $unit === '天') {
                return [$v < 0, $this->say($n['r']).'周'];
            }
        }

        return [false, $this->wrap($n).$unit];
    }

    private static function plain(float $v): string
    {
        return rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.');
    }

    private function sayCompare(array $n): string
    {
        $word = ['>' => '大于', '<' => '小于', '>=' => '大于等于', '<=' => '小于等于', '=' => '是', '!=' => '不是'][$n['o']];
        $ts = static fn (array $x): ?array => $x['k'] === 'call' && $x['n'] === 'TIMESTAMP' ? $x['a'][0] : null;
        if (($a = $ts($n['l'])) !== null && ($b = $ts($n['r'])) !== null) {
            $word = ['>' => '晚于', '<' => '早于', '>=' => '不早于', '<=' => '不晚于', '=' => '和', '!=' => '不同于'][$n['o']];

            return $this->say($a).$word.$this->say($b).($n['o'] === '=' ? '是同一时间' : '');
        }
        if ($n['o'] === '=' && $n['l']['k'] === 'ref' && ($f = $this->book->byRef($n['l']['v'])) && $f['kind'] === 'num') {
            $word = '等于';
        }

        // 选项存的是值（可能是 opt_1），说给人听要用选项的名字
        if ($n['l']['k'] === 'ref' && $n['r']['k'] === 'str' && ($f = $this->book->byRef($n['l']['v']))) {
            foreach ($f['options'] as $o) {
                if ($o['value'] === $n['r']['v']) {
                    return $this->say($n['l']).$word.'“'.$o['label'].'”';
                }
            }
        }

        return $this->say($n['l']).$word.$this->say($n['r']);
    }

    /** ISEMPTY(甲)、OR(ISEMPTY(甲),ISEMPTY(乙)) → 甲、乙；不是这种回 null @return list<string>|null */
    private function emptyTest(array $c): ?array
    {
        if ($c['k'] !== 'call') {
            return null;
        }
        if ($c['n'] === 'ISEMPTY') {
            return [$this->say($c['a'][0])];
        }
        if ($c['n'] !== 'OR') {
            return null;
        }
        $out = [];
        foreach ($c['a'] as $a) {
            if ($a['k'] !== 'call' || $a['n'] !== 'ISEMPTY') {
                return null;
            }
            $out[] = $this->say($a['a'][0]);
        }

        return $out;
    }

    private function sayCall(array $n): string
    {
        $a = $n['a'];
        $one = fn (int $i = 0): string => isset($a[$i]) ? $this->say($a[$i]) : '';
        $list = fn (string $glue): string => implode($glue, array_map(fn (array $x): string => $this->say($x), $a));
        switch ($n['n']) {
            case 'IF':
                $empty = $this->emptyTest($a[0]);
                if ($empty !== null) {
                    $who = implode('、', $empty).(count($empty) > 1 ? '有一个没填' : '没填');
                    if ($a[1]['k'] === 'str' && $a[1]['v'] === '') {
                        return $this->say($a[2]).'；'.$who.'就空着';
                    }
                    if ($a[0]['n'] === 'ISEMPTY' && $a[2] == $a[0]['a'][0]) {
                        return "{$empty[0]}填了就用填的；没填就用：".$this->say($a[1]);
                    }

                    return $who.'，就是：'.$this->say($a[1]).'；都填了，就是：'.$this->say($a[2]);
                }

                return '如果'.$this->say($a[0]).'，就是'.$this->say($a[1]).'；不然就是'.$this->say($a[2]);
            case 'IFS':
                $out = [];
                for ($i = 0; $i + 1 < count($a); $i += 2) {
                    $out[] = '如果'.$this->say($a[$i]).'，就是'.$this->say($a[$i + 1]);
                }

                return implode('；', $out);
            case 'AND': return $list('，并且');
            case 'OR': return $list('，或者');
            case 'NOT': return '不是（'.$one().'）';
            case 'ISEMPTY': return $one().'没填';
            case 'TRUE': return '总是';
            case 'FALSE': return '从不';
            case 'SUM': return $this->aggregate($a, '加起来', '合计');
            case 'AVERAGE': return $this->aggregate($a, '的平均数', '平均');
            case 'MAX': return $this->aggregate($a, '里最大的', '最大的');
            case 'MIN': return $this->aggregate($a, '里最小的', '最小的');
            case 'COUNT': return $this->aggregate($a, '里填了几个数', '有几行填了');
            case 'PRODUCT': return $this->aggregate($a, '乘起来', '连乘');
            case 'ROUND': return $this->wrap($a[0]).(isset($a[1]) && $one(1) !== '0' ? '，保留 '.$one(1).' 位小数' : '，四舍五入取整');
            case 'FIXED': return $this->wrap($a[0]).'，固定显示 '.(isset($a[1]) ? $one(1) : '2').' 位小数';
            case 'CEIL': return $this->wrap($a[0]).'，有零头就往上进一';
            case 'FLOOR':
            case 'INT': return $this->wrap($a[0]).'，去掉零头';
            case 'ABS': return $this->wrap($a[0]).'，不分正负';
            case 'MOD': return $this->wrap($a[0]).' 除以 '.$this->wrap($a[1]).' 的余数';
            case 'SQRT': return $this->wrap($a[0]).'的平方根';
            case 'POWER': return $this->wrap($a[0]).'的 '.$one(1).' 次方';
            case 'CONCAT': return '把'.$list('、').'依次连在一起';
            case 'LEFT': return $one().'的前 '.$one(1).' 个字';
            case 'RIGHT': return $one().'的后 '.$one(1).' 个字';
            case 'MID': return $one().'从第 '.$one(1).' 个字起取 '.$one(2).' 个字';
            case 'LEN': return $one().'有几个字';
            case 'TRIM': return $one().'去掉前后空格';
            case 'TEXT': return $one().'转成文字';
            case 'UPPER': return $one().'转成大写字母';
            case 'LOWER': return $one().'转成小写字母';
            case 'TODAY':
            case 'NOW':
                $this->notes['「今天」是填表、保存那一刻的日期，存下来以后不会每天自己变。要看实时的「还剩几天、有没有超期」，请用到期预警或看板'] = true;

                return $n['n'] === 'TODAY' ? '填表当天' : '填表那一刻';
            case 'YEAR': return $one().'的年份';
            case 'MONTH': return $one().'的月份';
            case 'DAY': return $one().'是几号';
            case 'DAYS': return '从'.$one(1).'到'.$one().'相差几天';
            case 'TIMESTAMP': return $one().'的时间（按秒数）';
            case 'DATE_FORMAT': return $one().'按“'.$a[1]['v'].'”的样子写出来';
            case 'TIMECOMPARE': return $one().'晚于'.$one(1);
        }

        return $n['n'].'（'.$list('，').'）';
    }

    private function aggregate(array $a, string $many, string $column): string
    {
        if (count($a) === 1 && $a[0]['k'] === 'ref' && ($f = $this->book->byRef($a[0]['v'])) && $f['col']) {
            return "「{$f['group']}」每一行的「{$f['label']}」{$column}";
        }

        return implode('、', array_map(fn (array $x): string => $this->say($x), $a)).$many;
    }
}
