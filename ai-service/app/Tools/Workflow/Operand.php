<?php

namespace App\Tools\Workflow;

/**
 * 「值从哪来」的三种写法，以及条件 / 赋值在内部形态和存储形态之间的转换。
 *
 *   存储（JSON）                 内部
 *   "节点id.变量名"              ['kind' => 'ref', 'ref' => '节点id.变量名']
 *   {"const": 任意标量或列表}     ['kind' => 'const', 'value' => …]
 *   {"today": N}                 ['kind' => 'today', 'days' => N]   今天 + N 天（N 可为负）
 */
final class Operand
{
    public const REF_PATTERN = '/^([a-z][a-z0-9_]{0,31})\.([a-z][a-z0-9_]{0,31})$/';

    /** 条件的比较方式 → 名称；值为 true 的不需要右值 */
    public const COMPARE_OPS = [
        'eq' => '等于', 'ne' => '不等于', 'gt' => '大于', 'gte' => '大于等于', 'lt' => '小于', 'lte' => '小于等于',
        'contains' => '包含', 'not_contains' => '不包含', 'in' => '属于', 'not_in' => '不属于',
        'empty' => '为空', 'not_empty' => '不为空',
    ];

    public const UNARY_OPS = ['empty', 'not_empty'];

    /** 变量处理的算法 */
    public const ASSIGN_OPS = [
        'value' => '取值', 'text' => '文本拼接', 'math' => '数值计算', 'date_add' => '日期加减', 'date_diff' => '相差天数',
        'count' => '列表计数', 'pick' => '取第几项', 'coalesce' => '取第一个有值的', 'case' => '按条件取值',
    ];

    /** 变量处理可以声明的结果类型（不声明就按算法 / 来源推断） */
    public const ASSIGN_TYPES = ['text', 'long_text', 'number', 'date', 'datetime', 'boolean'];

    /** @return array{kind: string, ref?: string, value?: mixed, days?: int}|null */
    public static function parse(mixed $raw): ?array
    {
        if (is_string($raw)) {
            $raw = trim($raw);

            return $raw === '' ? null : ['kind' => 'ref', 'ref' => $raw];
        }
        if (! is_array($raw)) {
            return null;
        }
        if (isset($raw['ref']) && is_string($raw['ref']) && trim($raw['ref']) !== '') {
            return ['kind' => 'ref', 'ref' => trim($raw['ref'])];
        }
        if (array_key_exists('today', $raw)) {
            return ['kind' => 'today', 'days' => max(-36500, min(36500, (int) $raw['today']))];
        }
        if (array_key_exists('const', $raw)) {
            $v = $raw['const'];
            if (is_array($v)) {
                $v = array_values(array_filter($v, static fn ($x): bool => is_scalar($x)));
            } elseif (! is_scalar($v) && $v !== null) {
                return null;
            }

            return ['kind' => 'const', 'value' => $v];
        }

        return null;
    }

    public static function toArray(array $op): mixed
    {
        return match ($op['kind']) {
            'ref' => $op['ref'],
            'today' => ['today' => (int) $op['days']],
            default => ['const' => $op['value'] ?? null],
        };
    }

    /** @return array{0: string, 1: string}|null [节点 id, 变量名] */
    public static function splitRef(string $ref): ?array
    {
        return preg_match(self::REF_PATTERN, $ref, $m) === 1 ? [$m[1], $m[2]] : null;
    }

    public static function conditionToArray(array $c): array
    {
        $out = ['left' => self::toArray($c['left']), 'op' => $c['op']];
        if (($c['right'] ?? null) !== null) {
            $out['right'] = self::toArray($c['right']);
        }

        return $out;
    }

    public static function assignToArray(array $a): array
    {
        $out = ['key' => $a['key'], 'label' => $a['label'], 'op' => $a['op']];
        if (($a['type'] ?? null) !== null) {
            $out['type'] = $a['type'];
        }
        switch ($a['op']) {
            case 'value':
                $out['value'] = self::toArray($a['value']);
                break;
            case 'text':
                $out['template'] = $a['template'];
                break;
            case 'math':
                $out += ['left' => self::toArray($a['left']), 'operator' => $a['operator'], 'right' => self::toArray($a['right'])];
                if ($a['digits'] !== null) {
                    $out['digits'] = $a['digits'];
                }
                break;
            case 'date_add':
                $out += ['date' => self::toArray($a['date']), 'days' => self::toArray($a['days'])];
                break;
            case 'date_diff':
                $out += ['from' => self::toArray($a['from']), 'to' => self::toArray($a['to'])];
                break;
            case 'count':
                $out['list'] = self::toArray($a['list']);
                break;
            case 'pick':
                $out += ['list' => self::toArray($a['list']), 'index' => $a['index']];
                if ($a['field'] !== null) {
                    $out['field'] = $a['field'];
                }
                break;
            case 'coalesce':
                $out['values'] = array_map([self::class, 'toArray'], $a['values']);
                break;
            case 'case':
                $out['cases'] = array_map(static fn (array $c): array => [
                    'match' => $c['match'],
                    'conditions' => array_map([self::class, 'conditionToArray'], $c['conditions']),
                    'then' => self::toArray($c['then']),
                ], $a['cases']);
                if ($a['else'] !== null) {
                    $out['else'] = self::toArray($a['else']);
                }
                break;
        }

        return $out;
    }
}
