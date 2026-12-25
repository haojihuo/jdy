<?php

namespace App\Jdy2Counter;

use App\Jdy2Rules\ValueTools;

/**
 * jdy2 overlay 新增文件：照规则算「这张单现在应该算多少」。只算，不读库、不写库。
 *
 * 规则（存进版本时已经把字段编号换成了存储标识）：
 *   {each: "root"|子表键, where: [{in: root|row, code, id, label, op, value}], show_remaining: bool,
 *    lines: [{target: {by: self} | {by: field, in, code, id, label}, field_id, sign: "+"|"-", amount: {kind: const, value} | {kind: field, in, code, id, label}}]}
 */
final class CounterCalc
{
    /**
     * @param  list<array{id: int, version: int, config: array<string, mixed>}>  $rules
     * @param  array<int, object>  $fields  被改的数（编号 => jdy2_counter_fields 的一行）
     * @param  array<string, mixed>  $root
     * @param  array<string, list<array<string, mixed>>>  $subs
     * @return array{amounts: array<string, string>, rows: array<string, list<array{row: int, target: string}>>}
     *                                                                                                          amounts 键「规则:数:记录」=> 带正负号的数量；rows 键「数:记录」=> 哪几行用到
     */
    public static function run(array $rules, array $fields, string $recordId, array $root, array $subs): array
    {
        $amounts = [];
        $rows = [];
        foreach ($rules as $rule) {
            $c = $rule['config'];
            $each = (string) ($c['each'] ?? 'root');
            $list = $each === 'root' ? [0 => []] : array_values(array_filter((array) ($subs[$each] ?? []), 'is_array'));
            foreach ($list as $i => $row) {
                $no = $each === 'root' ? 0 : $i + 1;
                foreach ((array) ($c['where'] ?? []) as $w) {
                    if (! self::holds(self::pick($w, $root, $row), (string) $w['op'], $w['value'] ?? null)) {
                        continue 2;
                    }
                }
                foreach ((array) $c['lines'] as $line) {
                    $field = $fields[(int) $line['field_id']] ?? null;
                    if ($field === null) {
                        throw new CounterRejected(CounterRejected::PAUSED, '这张表单的加减规则出了问题，暂时不能提交，请联系管理员');
                    }
                    $n = self::amount($line['amount'], $root, $row, $no, (int) $field->decimals);
                    if (Dec::zero($n)) {
                        continue;
                    }
                    [$target, $title] = self::target($line['target'], $recordId, $root, $row, $no);
                    $k = $rule['id'].':'.$field->id.':'.$target;
                    $amounts[$k] = Dec::add($amounts[$k] ?? '0', $line['sign'] === '-' ? Dec::neg($n) : $n);
                    $rows[$field->id.':'.$target][] = ['row' => $no, 'target' => $title];
                }
            }
        }
        $amounts = array_filter($amounts, static fn (string $v): bool => ! Dec::zero($v));
        ksort($amounts);

        return ['amounts' => $amounts, 'rows' => $rows];
    }

    private static function holds(mixed $v, string $op, mixed $want): bool
    {
        if ($op === 'gte' || $op === 'lte') {
            return ! ValueTools::isEmpty($v) && ($c = ValueTools::compare($v, $want)) !== null && ($op === 'gte' ? $c >= 0 : $c <= 0);
        }

        return ValueTools::test($v, $op, $want);
    }

    /** 选中的记录编号；一个都没选、选了多个都不行 */
    public static function recordId(mixed $v): ?string
    {
        if (is_string($v) && $v !== '' && ($v[0] === '{' || $v[0] === '[')) {
            $v = json_decode($v, true);
        }
        if (is_array($v) && array_is_list($v)) {
            $v = count($v) === 1 ? $v[0] : null;
        }
        if (is_array($v)) {
            $v = $v['mongoInstanceId'] ?? $v['mongo_instance_id'] ?? $v['id'] ?? null;
        }
        $v = is_string($v) ? strtolower(trim($v)) : '';

        return preg_match('/^[0-9a-f]{24}$/', $v) === 1 ? $v : null;
    }

    public static function at(int $row): string
    {
        return $row > 0 ? "第 {$row} 行" : '';
    }

    private static function pick(array $f, array $root, array $row): mixed
    {
        $from = ($f['in'] ?? 'root') === 'row' ? $row : $root;
        foreach ([(string) ($f['code'] ?? ''), (string) ($f['id'] ?? '')] as $k) {
            if ($k !== '' && array_key_exists($k, $from)) {
                return $from[$k];
            }
        }

        return null;
    }

    private static function amount(array $a, array $root, array $row, int $no, int $decimals): string
    {
        if ($a['kind'] === 'const') {
            return (string) $a['value'];
        }
        $label = (string) ($a['label'] ?? '数量');
        $v = self::pick($a, $root, $row);
        $bad = static fn (string $why) => new CounterRejected(CounterRejected::INVALID_AMOUNT, self::at($no)."「{$label}」{$why}", [['row' => $no, 'field' => (string) ($a['code'] ?? '')]]);
        if (ValueTools::isEmpty($v)) {
            throw $bad('没有填');
        }
        $n = Dec::parse($v) ?? throw $bad('不是一个写得明白的数字');
        if (Dec::cmp($n, '0') < 0 || str_starts_with($n, '-')) {
            throw $bad('不能是负数');
        }
        if (Dec::decimals($n) > $decimals) {
            throw $bad($decimals === 0 ? '只能填整数' : "最多 {$decimals} 位小数");
        }

        return $n;
    }

    /** @return array{0: string, 1: string} */
    private static function target(array $t, string $recordId, array $root, array $row, int $no): array
    {
        if ($t['by'] === 'self') {
            return [strtolower($recordId), ''];
        }
        $label = (string) ($t['label'] ?? '记录');
        $v = self::pick($t, $root, $row);
        $bad = static fn (string $why) => new CounterRejected(CounterRejected::TARGET_INVALID, self::at($no).$why, [['row' => $no, 'field' => (string) ($t['code'] ?? '')]]);
        if (ValueTools::isEmpty($v)) {
            throw $bad("没有选「{$label}」");
        }
        $id = self::recordId($v) ?? throw $bad("「{$label}」只能选一条，请重新选");

        return [$id, self::title($v)];
    }

    private static function title(mixed $v): string
    {
        if (is_string($v)) {
            $v = json_decode($v, true);
        }
        if (is_array($v) && array_is_list($v)) {
            $v = $v[0] ?? null;
        }
        foreach (is_array($v['displaySnapshot'] ?? null) ? $v['displaySnapshot'] : [] as $t) {
            if (is_scalar($t) && trim((string) $t) !== '') {
                return mb_substr(trim((string) $t), 0, 60);
            }
        }
        foreach (['label', 'text', 'title', 'name', 'displayText'] as $k) {
            if (is_array($v) && is_scalar($v[$k] ?? null) && trim((string) $v[$k]) !== '') {
                return mb_substr(trim((string) $v[$k]), 0, 60);
            }
        }

        return '';
    }
}
