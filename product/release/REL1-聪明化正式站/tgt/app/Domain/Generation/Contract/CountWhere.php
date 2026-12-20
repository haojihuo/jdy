<?php

namespace App\Domain\Generation\Contract;

/**
 * F4（HK4 N4）：「超差项数 = COUNT([核查点明细-单项判定])」—— COUNT 数的是明细的全部行，不是「超差」的行，
 * 只要有核查点，整单判定就永远是「超差」。平台公式没有 COUNTIF，聚合函数的括号里又只能放一列，
 * 所以带条件的计数要在明细里加一列 0/1 标记，再对它 SUM。
 *
 * 在字段摊平之前（模型给的嵌套树上）改：主表字段公式就是 COUNT([某明细列])，字段名里出现了那一列的某个取值
 * （选项或公式算出的结果，如「超差」「不合格」），就在那张明细里补一列「是否X」= IF([列]="X",1,0)，
 * 主表改成 SUM([是否X])。名字里没有取值的（「核查点数」）本来就是数全部行，不动。
 */
final class CountWhere
{
    private const COUNT = '/^\s*COUNT\s*\(\s*\[([^\[\]]+)\]\s*\)\s*$/iu';

    /**
     * @param  array<int, mixed>  $fields  模型给的字段树（可含 children）
     * @param  array<int, array{level: string, code: string, message: string}>  $notes
     * @return array<int, mixed>
     */
    public static function fix(array $fields, array &$notes = []): array
    {
        foreach ($fields as $i => $field) {
            if (! is_array($field) || ! is_string($field['formula'] ?? null)) {
                continue;
            }
            if (preg_match(self::COUNT, $field['formula'], $m) !== 1) {
                continue;
            }

            $label = trim((string) ($field['label'] ?? ''));
            $located = self::locate($fields, trim($m[1]));
            if ($located === null || $label === '') {
                continue;
            }
            [$subIndex, $column] = $located;

            $value = self::conditionIn($label, $column);
            if ($value === null) {
                continue;
            }

            $columnKey = (string) ($column['key'] ?? $column['code'] ?? $column['label'] ?? '');
            $flagKey = self::uniqueKey($fields[$subIndex]['children'], ($columnKey !== '' && preg_match('/^[a-z0-9_]+$/i', $columnKey) === 1 ? $columnKey : 'row').'_is_hit');
            $flagLabel = mb_substr('是否'.$value, 0, 12);

            $fields[$subIndex]['children'][] = [
                'key' => $flagKey,
                'label' => $flagLabel,
                'type' => 'number',
                'precision' => 0,
                'required' => false,
                'formula' => sprintf('IF([%s]="%s",1,0)', $columnKey, str_replace('"', '', $value)),
                'description' => '用来数「'.$value.'」的行，系统自动算',
            ];
            $fields[$i]['formula'] = 'SUM(['.$flagKey.'])';

            $notes[] = [
                'level' => 'info',
                'code' => 'field.formula.count_where',
                'message' => "字段「{$label}」原来数的是明细的全部行，已改成只数「{$value}」的行（明细里加了一列「{$flagLabel}」）。",
            ];
        }

        return $fields;
    }

    /**
     * 找到公式引用的明细列：写法可能是 key、名字、「明细名-列名」。
     *
     * @return array{0: int, 1: array<string, mixed>}|null  明细在主表里的下标、那一列
     */
    private static function locate(array $fields, string $ref): ?array
    {
        foreach ($fields as $index => $field) {
            if (! is_array($field) || ! is_array($field['children'] ?? null) || $field['children'] === []) {
                continue;
            }
            $subLabel = trim((string) ($field['label'] ?? ''));
            foreach ($field['children'] as $child) {
                if (! is_array($child)) {
                    continue;
                }
                $names = array_filter([
                    (string) ($child['key'] ?? ''),
                    (string) ($child['code'] ?? ''),
                    (string) ($child['label'] ?? ''),
                    $subLabel !== '' ? $subLabel.'-'.($child['label'] ?? '') : '',
                ], static fn (string $n): bool => trim($n) !== '');
                if (in_array($ref, array_map('trim', $names), true)) {
                    return [$index, $child];
                }
            }
        }

        return null;
    }

    /** 字段名里出现的那一列的取值（选项 + 公式里算出的文字）；取最长的（「不合格」优先于「合格」） */
    private static function conditionIn(string $label, array $column): ?string
    {
        $values = [];
        foreach (is_array($column['options'] ?? null) ? $column['options'] : [] as $option) {
            $text = is_array($option) ? (string) ($option['label'] ?? $option['text'] ?? $option['value'] ?? '') : (is_scalar($option) ? (string) $option : '');
            if (trim($text) !== '') {
                $values[] = trim($text);
            }
        }
        if (is_string($column['formula'] ?? null) && preg_match_all('/"([^"]{1,12})"/u', $column['formula'], $m) > 0) {
            array_push($values, ...$m[1]);
        }

        $best = null;
        foreach (array_unique($values) as $value) {
            if (mb_strlen($value) >= 2 && str_contains($label, $value) && ($best === null || mb_strlen($value) > mb_strlen($best))) {
                $best = $value;
            }
        }

        return $best;
    }

    private static function uniqueKey(array $children, string $key): string
    {
        $taken = array_map(static fn ($c): string => is_array($c) ? (string) ($c['key'] ?? $c['code'] ?? '') : '', $children);
        $candidate = $key;
        for ($n = 2; in_array($candidate, $taken, true); $n++) {
            $candidate = $key.'_'.$n;
        }

        return $candidate;
    }
}
