<?php

namespace App\Domain\Generation\DocRules;

/**
 * 生成条件的「其中之一」和「自相矛盾」（复测 F6 · S2）。
 *
 * 平台（docgen-service RecordChecks::conditionsMet）的条件是「全部满足才生成」，只有 eq / ne / empty / not_empty / 比大小，
 * 没有 in、没有「或」。客户说「拒收和让步接收都算不合格」，以前被配成「进料结论 = 拒收 并且 进料结论 = 让步接收」，
 * 同一项不可能同时等于两个值，规则永远不触发，回复和对账却打勾。
 *
 * 不改 docgen：单选项（select / radio）选项是有限的，「是 A 或 B」等价于「填了，并且不是其余每一个选项」，
 * 全用平台现有的 not_empty + ne 写出来；说明文字再还原成「是 A 或 B」。不是单选、或者选项不全的，只能按一个值配，照实说。
 */
final class DocRuleConditions
{
    /** 「A 或 B」「A、B」「A/B」「A 和 B」 */
    private const SPLIT = '/\s*(?:、|或者?|\/|,|，|以及|和|及)\s*/u';

    /**
     * 把同一项的几个 eq（或 in、或一个值里写了「A 或 B」）改写成平台能执行的写法。
     *
     * @param  list<array{field: string, op: string, value: string}>  $conditions
     * @param  array<string, array<string, mixed>>  $root  来源主表的项（按 id）
     * @return array{0: list<array{field: string, op: string, value: string}>, 1: list<string>}  [条件, 给人看的说明（只有降级时才有）]
     */
    public static function anyOf(array $conditions, array $root): array
    {
        $notes = [];
        $wanted = [];   // field => 想要的值（其中之一）
        $rest = [];

        foreach ($conditions as $c) {
            $field = (string) ($c['field'] ?? '');
            $op = (string) ($c['op'] ?? '');
            $value = trim((string) ($c['value'] ?? ''));
            $f = $root[$field] ?? null;

            if ($f !== null && in_array($op, ['eq', 'in'], true)) {
                $values = self::values($f, $value);

                if ($values !== []) {
                    $wanted[$field] = array_values(array_unique([...($wanted[$field] ?? []), ...$values]));

                    continue;
                }
            }
            $rest[] = ['field' => $field, 'op' => $op === 'in' ? 'eq' : $op, 'value' => $value];
        }

        $out = [];

        foreach ($wanted as $field => $values) {
            if (count($values) === 1) {
                $out[] = ['field' => $field, 'op' => 'eq', 'value' => $values[0]];

                continue;
            }
            $f = $root[$field];
            $options = DocRuleFields::options($f);
            $single = in_array((string) ($f['type'] ?? ''), DocRuleFields::CHOICE, true);

            if ($single && $options !== [] && array_diff($values, $options) === []) {
                // 「是 A 或 B」= 填了，并且不是其余的选项
                $out[] = ['field' => $field, 'op' => 'not_empty', 'value' => ''];

                foreach (array_values(array_diff($options, $values)) as $other) {
                    $out[] = ['field' => $field, 'op' => 'ne', 'value' => $other];
                }

                continue;
            }

            $out[] = ['field' => $field, 'op' => 'eq', 'value' => $values[0]];
            $notes[] = '「'.($f['label'] ?? '').'」不是单选项，平台的生成条件没法写「是「'.implode('」或「', $values).'」其中之一」，先按「'.$values[0].'」配；'
                .'其余情况要自动生成，可以把「'.($f['label'] ?? '').'」改成单选，再说一次';
        }

        // 已经是「填了 + 不是…」的老写法、又被追加了别的：去重
        $all = [];
        foreach ([...$out, ...$rest] as $c) {
            $all[$c['field'].'|'.$c['op'].'|'.$c['value']] = $c;
        }

        return [array_values($all), $notes];
    }

    /**
     * 一组条件能不能同时满足。不能时返回给人看的原因。
     *
     * @param  list<array{field: string, op: string, value: string}>  $conditions
     * @param  array<string, array<string, mixed>>  $root
     */
    public static function conflict(array $conditions, array $root): ?string
    {
        $by = [];
        foreach ($conditions as $c) {
            $by[(string) ($c['field'] ?? '')][] = ['op' => (string) ($c['op'] ?? ''), 'value' => trim((string) ($c['value'] ?? ''))];
        }

        foreach ($by as $field => $cs) {
            $label = '「'.($root[$field]['label'] ?? '').'」';
            $ops = array_column($cs, 'op');
            $eq = array_values(array_unique(array_column(array_filter($cs, static fn (array $c): bool => $c['op'] === 'eq'), 'value')));
            $ne = array_values(array_unique(array_column(array_filter($cs, static fn (array $c): bool => $c['op'] === 'ne'), 'value')));

            if (count($eq) > 1) {
                return $label.'不可能同时是「'.implode('」和「', $eq).'」，这条永远不会生成';
            }
            if ($eq !== [] && in_array($eq[0], $ne, true)) {
                return $label.'既要是「'.$eq[0].'」又要不是「'.$eq[0].'」，这条永远不会生成';
            }
            if (in_array('empty', $ops, true) && array_diff($ops, ['empty', 'ne']) !== []) {
                return $label.'既要没填、又要填了某个值，这条永远不会生成';
            }

            $f = $root[$field] ?? null;
            if ($f !== null && in_array((string) ($f['type'] ?? ''), DocRuleFields::CHOICE, true)) {
                $options = DocRuleFields::options($f);
                if ($options !== [] && $eq === [] && in_array('not_empty', $ops, true) && array_diff($options, $ne) === []) {
                    return $label.'每个选项都被排除了，这条永远不会生成';
                }
                // 复测 F14（HK14 · B5）：「≠放行、≠隔离、≠退回」把三个选项全排除了——只有没填的才满足，实际不会按客户的意思生成
                if ($options !== [] && $eq === [] && ! in_array('empty', $ops, true) && array_diff($options, $ne) === []) {
                    return $label.'每个选项都被排除了（只有这一项没填的单子才满足），这条实际上不会生成';
                }
                if ($options !== [] && $eq !== [] && ! in_array($eq[0], $options, true)) {
                    return $label.'没有「'.$eq[0].'」这个选项，这条永远不会生成';
                }
            }

            // 数字范围：下限不能超过上限
            $low = null;
            $high = null;
            foreach ($cs as $c) {
                if (! is_numeric($c['value'])) {
                    continue;
                }
                $v = (float) $c['value'];
                [$lo, $hi] = match ($c['op']) {
                    'gt' => [[$v, false], null], 'gte' => [[$v, true], null],
                    'lt' => [null, [$v, false]], 'lte' => [null, [$v, true]],
                    'eq' => [[$v, true], [$v, true]],
                    default => [null, null],
                };
                if ($lo !== null && ($low === null || $lo[0] > $low[0] || ($lo[0] === $low[0] && ! $lo[1]))) {
                    $low = $lo;
                }
                if ($hi !== null && ($high === null || $hi[0] < $high[0] || ($hi[0] === $high[0] && ! $hi[1]))) {
                    $high = $hi;
                }
            }
            if ($low !== null && $high !== null && ($low[0] > $high[0] || ($low[0] === $high[0] && ! ($low[1] && $high[1])))) {
                return $label.'的范围自相矛盾（下限比上限还大），这条永远不会生成';
            }
        }

        return null;
    }

    /**
     * 「填了 + 不是其余选项」还原成「是 A 或 B」。不是这种写法时返回 null。
     *
     * @param  list<array{op: string, value: string}>  $cs  同一项上的条件
     * @param  array<string, mixed>|null  $f
     * @return list<string>|null
     */
    public static function asAnyOf(array $cs, ?array $f): ?array
    {
        if ($f === null || ! in_array((string) ($f['type'] ?? ''), DocRuleFields::CHOICE, true)) {
            return null;
        }
        $ops = array_values(array_unique(array_column($cs, 'op')));
        sort($ops);
        if ($ops !== ['ne', 'not_empty']) {
            return null;
        }
        $left = array_values(array_diff(DocRuleFields::options($f), array_column($cs, 'value')));

        return $left !== [] ? $left : null;
    }

    /** @return list<string> 一个 eq 的值里写的那几个选项（「拒收或让步接收」「拒收、让步接收」） */
    private static function values(array $f, string $value): array
    {
        if ($value === '') {
            return [];
        }
        $options = DocRuleFields::options($f);
        if ($options === [] || in_array($value, $options, true)) {
            return [$value];
        }
        $parts = array_values(array_filter(array_map('trim', preg_split(self::SPLIT, $value) ?: [])));

        return count($parts) > 1 && array_diff($parts, $options) === [] ? $parts : [$value];
    }
}
