<?php

namespace App\Tools\Workflow;

use DateTimeImmutable;
use Throwable;

/**
 * 工作流里「按规则算」的部分：条件判断节点的分支、变量处理节点的各种算法。
 * 不调模型、没有副作用；每个结论都带一句人看得懂的解释，原样进执行记录和对照卡的「依据」。
 *
 * 比较口径：
 *  - 两边都是数 → 按数比；两边都是日期（YYYY-MM-DD 开头）→ 按日期比；否则按文字比。
 *  - 是 / 否 与 true / false、「是」「否」互通。
 *  - 任何一边为空时，大于 / 小于类一律不成立（不把空当成 0 或很早的日期）。
 */
final class RuleEvaluator
{
    public function value(array $op, VarPool $pool): mixed
    {
        return match ($op['kind']) {
            'ref' => $pool->value($op['ref']),
            'today' => now()->addDays((int) $op['days'])->format('Y-m-d'),
            default => $op['value'] ?? null,
        };
    }

    /** 把一个来源写成人话：「有效期至（2026-10-31）」「今天（2026-11-11）」「"低"」 */
    public function describe(array $op, VarPool $pool, WorkflowSpec $spec): string
    {
        if ($op['kind'] === 'ref') {
            $text = self::text($pool->value($op['ref']));

            return $spec->varLabel($op['ref']).'（'.($text === '' ? '空' : self::clip($text, 30)).'）';
        }
        if ($op['kind'] === 'today') {
            $days = (int) $op['days'];
            $date = now()->addDays($days)->format('Y-m-d');

            return ($days === 0 ? '今天' : '今天'.($days > 0 ? '后 ' : '前 ').abs($days).' 天').'（'.$date.'）';
        }

        return '「'.self::clip(self::text($op['value'] ?? null), 30).'」';
    }

    /**
     * 一组条件是否成立。
     *
     * @param  array{match: string, conditions: list<array{left: array, op: string, right: ?array}>}  $group
     * @return array{0: bool, 1: string} [是否成立, 解释]
     */
    public function group(array $group, VarPool $pool, WorkflowSpec $spec): array
    {
        $results = [];
        $parts = [];
        foreach ($group['conditions'] as $c) {
            $l = $this->value($c['left'], $pool);
            $r = $c['right'] !== null ? $this->value($c['right'], $pool) : null;
            $ok = $this->compare($c['op'], $l, $r);
            $results[] = $ok;
            $label = $this->opLabel($c['op'], $l, $r);
            $parts[] = $this->describe($c['left'], $pool, $spec).' '.$label
                .($c['right'] !== null ? ' '.$this->describe($c['right'], $pool, $spec) : '')
                .($ok ? '' : ' ✗');
        }
        $any = $group['match'] === 'any';
        $matched = $results !== [] && ($any ? in_array(true, $results, true) : ! in_array(false, $results, true));

        return [$matched, implode($any ? ' 或 ' : ' 且 ', $parts)];
    }

    /**
     * 算一个变量。
     *
     * @return array{value: mixed, explain: string, source: ?array} source = 原样带过来的上游变量（把握 / 依据跟着走）
     */
    public function assign(array $a, VarPool $pool, WorkflowSpec $spec): array
    {
        $source = null;
        $value = null;
        $explain = '';

        switch ($a['op']) {
            case 'value':
                $value = $this->value($a['value'], $pool);
                if ($a['value']['kind'] === 'ref') {
                    $source = $pool->entry($a['value']['ref']);
                    $explain = '取自 '.$spec->varLabel($a['value']['ref']);
                } else {
                    $explain = $a['value']['kind'] === 'today' ? $this->describe($a['value'], $pool, $spec) : '固定值';
                }
                break;
            case 'text':
                $value = preg_replace_callback(
                    '/\{\{\s*([a-z][a-z0-9_]*\.[a-z][a-z0-9_]*)\s*\}\}/',
                    static fn (array $m): string => self::text($pool->value($m[1])),
                    $a['template'],
                ) ?? $a['template'];
                $explain = '按模板拼接';
                break;
            case 'math':
                $l = $this->value($a['left'], $pool);
                $r = $this->value($a['right'], $pool);
                $sign = ['+' => '+', '-' => '−', '*' => '×', '/' => '÷'][$a['operator']] ?? $a['operator'];
                if (! is_numeric($l) || ! is_numeric($r)) {
                    $explain = $this->describe($a['left'], $pool, $spec).' '.$sign.' '.$this->describe($a['right'], $pool, $spec).'：有一边不是数，算不出来';
                    break;
                }
                [$l, $r] = [$l + 0, $r + 0];
                if ($a['operator'] === '/' && (float) $r === 0.0) {
                    $explain = '除数为 0，算不出来';
                    break;
                }
                $value = match ($a['operator']) {
                    '+' => $l + $r, '-' => $l - $r, '*' => $l * $r, default => $l / $r,
                };
                if ($a['digits'] !== null) {
                    $value = round($value, (int) $a['digits']);
                } elseif (is_float($value)) {
                    $value = round($value, 6);
                }
                $explain = $this->describe($a['left'], $pool, $spec).' '.$sign.' '.$this->describe($a['right'], $pool, $spec).' = '.self::text($value);
                break;
            case 'date_add':
                $d = self::date($this->value($a['date'], $pool));
                $n = $this->value($a['days'], $pool);
                if ($d === null || ! is_numeric($n)) {
                    $explain = $this->describe($a['date'], $pool, $spec).'：日期或天数为空，算不出来';
                    break;
                }
                $n = (int) round((float) $n);
                $value = $d->modify(($n >= 0 ? '+' : '').$n.' days')->format('Y-m-d');
                $explain = $this->describe($a['date'], $pool, $spec).($n >= 0 ? ' 加 ' : ' 减 ').abs($n).' 天 = '.$value;
                break;
            case 'date_diff':
                $from = self::date($this->value($a['from'], $pool));
                $to = self::date($this->value($a['to'], $pool));
                if ($from === null || $to === null) {
                    $explain = '有一个日期为空，算不出相差天数';
                    break;
                }
                $value = (int) $from->setTime(0, 0)->diff($to->setTime(0, 0))->format('%r%a');
                $explain = $this->describe($a['from'], $pool, $spec).' 到 '.$this->describe($a['to'], $pool, $spec).' 相差 '.$value.' 天';
                break;
            case 'count':
                $list = $this->value($a['list'], $pool);
                $value = is_array($list) ? count($list) : (VarPool::isEmpty($list) ? 0 : 1);
                $explain = $this->labelOf($a['list'], $spec).' 共 '.$value.' 项';
                break;
            case 'pick':
                $list = $this->value($a['list'], $pool);
                $index = (int) $a['index'];
                if (is_array($list) && $list !== []) {
                    $list = array_values($list);
                    $at = $index > 0 ? $index - 1 : count($list) + $index;
                    $value = $list[$at] ?? null;
                    if ($a['field'] !== null) {
                        $value = is_array($value) ? ($value[$a['field']] ?? null) : null;
                    }
                }
                $explain = $this->labelOf($a['list'], $spec).' 的'.($index > 0 ? "第 {$index} 项" : '倒数第 '.abs($index).' 项');
                break;
            case 'coalesce':
                foreach ($a['values'] as $op) {
                    $v = $this->value($op, $pool);
                    if (! VarPool::isEmpty($v)) {
                        $value = $v;
                        if ($op['kind'] === 'ref') {
                            $source = $pool->entry($op['ref']);
                            $explain = '取自 '.$spec->varLabel($op['ref']);
                        } else {
                            $explain = '前面的来源都没有值，取'.$this->describe($op, $pool, $spec);
                        }
                        break;
                    }
                }
                if ($value === null) {
                    $explain = '所有来源都没有值';
                }
                break;
            case 'case':
                $matched = false;
                $tried = [];
                foreach ($a['cases'] as $c) {
                    [$ok, $why] = $this->group($c, $pool, $spec);
                    if ($ok) {
                        $value = $this->value($c['then'], $pool);
                        $explain = $why.' → '.self::clip(self::text($value), 40);
                        $matched = true;
                        break;
                    }
                    $tried[] = $why;
                }
                if (! $matched) {
                    if ($a['else'] !== null) {
                        $value = $this->value($a['else'], $pool);
                        $explain = '其它情况（'.self::clip(implode('；', $tried), 60).'）→ '.self::clip(self::text($value), 40);
                    } else {
                        $explain = '没有符合的情况：'.self::clip(implode('；', $tried), 80);
                    }
                }
                break;
        }

        return ['value' => $value, 'explain' => $explain, 'source' => $source];
    }

    /** 按变量声明的类型把结果收一下口（算出来的数别变成字符串、是 / 否别变成文字） */
    public static function coerce(string $type, mixed $v): mixed
    {
        if ($v === null) {
            return null;
        }

        return match ($type) {
            'number' => is_numeric($v) ? $v + 0 : null,
            'boolean' => self::bool($v),
            'date' => self::date($v)?->format('Y-m-d'),
            'datetime' => self::date($v)?->format('Y-m-d H:i:s'),
            'text', 'long_text', 'enum' => is_scalar($v) ? self::text($v) : (is_array($v) ? self::text($v) : null),
            default => $v,
        };
    }

    public function compare(string $op, mixed $l, mixed $r = null): bool
    {
        switch ($op) {
            case 'empty':
                return VarPool::isEmpty($l);
            case 'not_empty':
                return ! VarPool::isEmpty($l);
            case 'eq':
                return $this->equals($l, $r);
            case 'ne':
                return ! $this->equals($l, $r);
            case 'gt':
            case 'gte':
            case 'lt':
            case 'lte':
                $c = $this->order($l, $r);
                if ($c === null) {
                    return false;
                }

                return match ($op) {
                    'gt' => $c > 0, 'gte' => $c >= 0, 'lt' => $c < 0, default => $c <= 0,
                };
            case 'contains':
                return $this->contains($l, $r);
            case 'not_contains':
                return ! $this->contains($l, $r);
            case 'in':
                return $this->in($l, $r);
            case 'not_in':
                return ! $this->in($l, $r);
        }

        return false;
    }

    private function equals(mixed $l, mixed $r): bool
    {
        $le = VarPool::isEmpty($l);
        $re = VarPool::isEmpty($r);
        if ($le || $re) {
            return $le && $re;
        }
        if (is_bool($l) || is_bool($r)) {
            $lb = self::bool($l);
            $rb = self::bool($r);
            if ($lb !== null && $rb !== null) {
                return $lb === $rb;
            }
        }
        if (is_numeric($l) && is_numeric($r)) {
            return (float) $l === (float) $r;
        }
        if (is_array($l) || is_array($r)) {
            $a = array_map([self::class, 'text'], is_array($l) ? array_values($l) : [$l]);
            $b = array_map([self::class, 'text'], is_array($r) ? array_values($r) : [$r]);
            sort($a);
            sort($b);

            return $a === $b;
        }

        return trim(self::text($l)) === trim(self::text($r));
    }

    /** @return int|null 负 / 0 / 正；比不了（有一边为空）返回 null */
    private function order(mixed $l, mixed $r): ?int
    {
        if (VarPool::isEmpty($l) || VarPool::isEmpty($r) || is_array($l) || is_array($r)) {
            return null;
        }
        if (is_numeric($l) && is_numeric($r)) {
            return (float) $l <=> (float) $r;
        }
        $ld = self::date($l);
        $rd = self::date($r);
        if ($ld !== null && $rd !== null) {
            return $ld <=> $rd;
        }

        return strcmp(trim(self::text($l)), trim(self::text($r))) <=> 0;
    }

    private function contains(mixed $l, mixed $r): bool
    {
        if (VarPool::isEmpty($l) || VarPool::isEmpty($r)) {
            return false;
        }
        $needle = trim(self::text($r));
        if (is_array($l)) {
            foreach ($l as $item) {
                if (is_scalar($item) ? trim(self::text($item)) === $needle : str_contains((string) json_encode($item, JSON_UNESCAPED_UNICODE), $needle)) {
                    return true;
                }
            }

            return false;
        }

        return str_contains(self::text($l), $needle);
    }

    private function in(mixed $l, mixed $r): bool
    {
        if (VarPool::isEmpty($l) || VarPool::isEmpty($r)) {
            return false;
        }
        $list = is_array($r) ? $r : (preg_split('/[,，、;；\n]+/u', self::text($r)) ?: []);
        $list = array_values(array_filter(array_map(static fn ($x): string => trim(self::text($x)), $list), static fn (string $s): bool => $s !== ''));
        foreach (is_array($l) ? $l : [$l] as $item) {
            if (in_array(trim(self::text($item)), $list, true)) {
                return true;
            }
        }

        return false;
    }

    private function opLabel(string $op, mixed $l, mixed $r): string
    {
        $dates = ! is_numeric($l) && ! is_numeric($r) && self::date($l) !== null && self::date($r) !== null;
        if ($dates) {
            $byDate = ['gt' => '晚于', 'gte' => '不早于', 'lt' => '早于', 'lte' => '不晚于'];
            if (isset($byDate[$op])) {
                return $byDate[$op];
            }
        }

        return Operand::COMPARE_OPS[$op] ?? $op;
    }

    private function labelOf(array $op, WorkflowSpec $spec): string
    {
        return $op['kind'] === 'ref' ? $spec->varLabel($op['ref']) : '固定值';
    }

    public static function bool(mixed $v): ?bool
    {
        if (is_bool($v)) {
            return $v;
        }
        $s = mb_strtolower(trim(self::text($v)));
        if (in_array($s, ['true', '1', 'yes', 'y', '是', '对', '有'], true)) {
            return true;
        }
        if (in_array($s, ['false', '0', 'no', 'n', '否', '错', '无'], true)) {
            return false;
        }

        return null;
    }

    public static function date(mixed $v): ?DateTimeImmutable
    {
        if (! is_string($v) || preg_match('/^\d{4}-\d{1,2}-\d{1,2}(?:[ T]\d{1,2}:\d{2}(?::\d{2})?)?$/', trim($v)) !== 1) {
            return null;
        }
        try {
            return new DateTimeImmutable(trim($v));
        } catch (Throwable) {
            return null;
        }
    }

    /** 任意值 → 给人看 / 拼进文字的写法 */
    public static function text(mixed $v): string
    {
        if ($v === null) {
            return '';
        }
        if (is_bool($v)) {
            return $v ? '是' : '否';
        }
        if (is_scalar($v)) {
            return (string) $v;
        }
        if (is_array($v)) {
            $scalars = array_filter($v, 'is_scalar');
            if (count($scalars) === count($v)) {
                return implode('、', array_map([self::class, 'text'], array_values($v)));
            }

            return (string) json_encode($v, JSON_UNESCAPED_UNICODE);
        }

        return '';
    }

    private static function clip(string $s, int $max): string
    {
        return mb_strlen($s) > $max ? mb_substr($s, 0, $max).'…' : $s;
    }
}
