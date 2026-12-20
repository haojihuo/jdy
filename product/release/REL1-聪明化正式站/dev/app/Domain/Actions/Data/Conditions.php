<?php

namespace App\Domain\Actions\Data;

use App\Domain\Actions\ActionRefused;

/**
 * 「改 / 删 / 查哪些记录」的条件。模型只给出「字段 + 怎么比 + 值」，这里逐条核对后才能用：
 *
 *   - 字段必须真有、比较方式必须适合这种字段、值必须有（空值在表单服务里会变成「全部命中」）；
 *   - 改和删必须至少有一条能圈定范围的条件，只有「不等于」「不为空」这类等于没说范围，拒绝并追问；
 *   - 查回来的每一行在本地按存的值再判一遍（matches），以本地结果为准：表单服务会悄悄忽略它不认识的条件，
 *     日期比较还差着时区，只拿它当粗筛。
 */
final class Conditions
{
    private const LABELS = [
        'eq' => '是', 'ne' => '不是', 'contains' => '包含', 'gt' => '大于', 'gte' => '不小于', 'lt' => '小于', 'lte' => '不大于',
        'empty' => '没有填', 'not_empty' => '已经填了',
    ];

    private const DATE_LABELS = ['gt' => '晚于', 'gte' => '从', 'lt' => '早于', 'lte' => '到'];

    /** 能圈定范围的比较方式 */
    private const SPECIFIC = ['eq', 'contains', 'gt', 'gte', 'lt', 'lte', 'empty'];

    private const TEXT = ['input_text', 'textarea', 'serial_number'];

    private const SINGLE = ['radio', 'select'];

    private const MULTI = ['checkbox', 'multi_select'];

    private const PEOPLE = ['member_picker', 'member_multi', 'department_picker', 'department_multi'];

    /** @param  list<array{field: array<string, mixed>, op: string, value: mixed, text: string}>  $items */
    private function __construct(private readonly array $items, private readonly bool $any) {}

    /**
     * @param  array<int, mixed>  $raw  [{field, op, value}]
     */
    public static function parse(FormSchema $schema, array $raw, string $match, OrgLookup $org): self
    {
        $items = [];
        foreach (array_slice(array_values($raw), 0, 10) as $c) {
            if (! is_array($c)) {
                continue;
            }
            $field = $schema->resolve(is_scalar($c['field'] ?? null) ? (string) $c['field'] : '');
            $op = is_string($c['op'] ?? null) ? $c['op'] : '';
            if (! isset(self::LABELS[$op])) {
                throw ActionRefused::ask('没有听明白「'.FormSchema::label($field).'」要怎么比较，请换个说法，比如「'.FormSchema::label($field).'是××的」。');
            }
            $items[] = self::item($field, $op, $c['value'] ?? null, $org);
        }

        return new self($items, $match === 'any');
    }

    /** 改、删之前必须圈得出范围 */
    public function assertSpecific(string $verb): void
    {
        $specific = array_filter($this->items, static fn (array $i): bool => in_array($i['op'], self::SPECIFIC, true));
        // 「任一满足」时只要有一条是宽的，整体就是宽的
        if ($specific === [] || ($this->any && count($specific) !== count($this->items))) {
            throw ActionRefused::ask("要{$verb}哪些记录，还需要说清楚范围，比如「姓名是张三的」「日期在 2026 年 1 月以前的」。没有明确范围的批量{$verb}我不会做。");
        }
    }

    public function isEmpty(): bool
    {
        return $this->items === [];
    }

    public function text(): string
    {
        return implode($this->any ? '，或者' : '，并且', array_map(static function (array $i): string {
            $label = (string) ($i['field']['type'] ?? '') === 'date_time' ? (self::DATE_LABELS[$i['op']] ?? self::LABELS[$i['op']]) : self::LABELS[$i['op']];

            return '「'.FormSchema::label($i['field']).'」'.$label.($i['text'] !== '' ? '「'.$i['text'].'」' : '');
        }, $this->items));
    }

    /** @return list<string> 条件里的值（核对是不是用户说过的） */
    public function valueTexts(): array
    {
        return array_values(array_filter(array_column($this->items, 'text'), static fn (string $t): bool => $t !== ''));
    }

    public function matchMode(): string
    {
        return $this->any ? 'any' : 'all';
    }

    /** @return list<array<string, mixed>> 条件用到的字段 */
    public function fields(): array
    {
        return array_column($this->items, 'field');
    }

    /** @return list<array{fieldId: string, operator: string, value: mixed}> 给表单服务的粗筛条件（只会比真实范围宽，不会窄） */
    public function filters(): array
    {
        $out = [];
        foreach ($this->items as $i) {
            $type = (string) ($i['field']['type'] ?? '');
            $op = $i['op'];
            $value = $i['value'];
            if ($type === 'date_time' && ! in_array($op, ['empty', 'not_empty'], true)) {
                if ($op === 'ne') {
                    continue; // 交给本地判断
                }
                [$from, $to] = $value;
                // 两头各放宽两天，抵掉时区差；准确的边界由 matches() 判
                $from = $op === 'eq' || $op === 'gte' || $op === 'gt' ? gmdate('Y-m-d', $from - 172800) : '';
                $to = $op === 'eq' || $op === 'lte' || $op === 'lt' ? gmdate('Y-m-d', $to + 172800) : '';
                $out[] = ['fieldId' => FormSchema::code($i['field']), 'operator' => 'range', 'value' => [$from, $to]];

                continue;
            }
            $out[] = ['fieldId' => FormSchema::code($i['field']), 'operator' => match (true) {
                $op === 'eq' && in_array($type, [...self::MULTI, ...self::PEOPLE], true) => 'contains_any',
                default => $op,
            }, 'value' => match (true) {
                in_array($op, ['empty', 'not_empty'], true) => '',
                in_array($type, self::PEOPLE, true) => [(string) $value['id']],
                is_array($value) => $value,
                default => (string) $value,
            }];
        }

        // 「任一满足」时少传一条就变窄了：有交给本地判断的条件时干脆不传，按全部取回再判
        return $this->any && count($out) !== count($this->items) ? [] : $out;
    }

    /** @return array<string, string> */
    public function fieldTypes(): array
    {
        $out = [];
        foreach ($this->items as $i) {
            $type = (string) ($i['field']['type'] ?? '');
            $out[FormSchema::code($i['field'])] = match (true) {
                str_starts_with($type, 'member') => 'member',
                str_starts_with($type, 'department') => 'department',
                default => $type,
            };
        }

        return $out;
    }

    /** 这一行的实际内容符不符合条件 @param array<string, mixed> $values */
    public function matches(array $values): bool
    {
        foreach ($this->items as $i) {
            $hit = self::hit($i, $values[FormSchema::code($i['field'])] ?? null);
            if ($hit === $this->any) {
                return $this->any;
            }
        }

        return ! $this->any;
    }

    // ---------- 内部 ----------

    /** @return array{field: array<string, mixed>, op: string, value: mixed, text: string} */
    private static function item(array $field, string $op, mixed $raw, OrgLookup $org): array
    {
        $label = FormSchema::label($field);
        $type = (string) ($field['type'] ?? '');
        $known = in_array($type, [...self::TEXT, ...self::SINGLE, ...self::MULTI, ...self::PEOPLE, 'number', 'date_time'], true);
        if (! $known) {
            throw new ActionRefused("还不能按「{$label}」来找记录，请换成名称、编号、状态、日期这类字段。");
        }
        if ($op === 'empty' || $op === 'not_empty') {
            return ['field' => $field, 'op' => $op, 'value' => null, 'text' => ''];
        }
        if (is_array($raw)) {
            $raw = count($raw) === 1 ? reset($raw) : null;
        }
        $text = is_scalar($raw) ? trim((string) $raw) : '';
        if ($text === '' || mb_strlen($text) > 100) {
            throw ActionRefused::ask("按「{$label}」找记录时，没有听明白要找的内容，请再说具体一点。");
        }
        $compare = in_array($op, ['gt', 'gte', 'lt', 'lte'], true);
        if ($compare && ! in_array($type, ['number', 'date_time'], true)) {
            throw ActionRefused::ask("「{$label}」不是数字或日期，不能按大小来找，请换个说法。");
        }

        if ($type === 'number') {
            if ($op === 'contains') {
                $op = 'eq';
            }
            [$n, $err] = ValueConverter::number($text);
            if ($err !== null) {
                throw ActionRefused::ask("「{$label}」要按数字来找，{$err}。");
            }

            return ['field' => $field, 'op' => $op, 'value' => $n, 'text' => $text];
        }
        if ($type === 'date_time') {
            [$from, $to] = self::dateSpan($text) ?? throw ActionRefused::ask("「{$label}」要按日期来找，请写成 2026-01-31 或 2026-01 这样。");

            return ['field' => $field, 'op' => $op === 'contains' ? 'eq' : $op, 'value' => [$from, $to], 'text' => $text];
        }
        if (in_array($type, [...self::SINGLE, ...self::MULTI], true)) {
            $value = ValueConverter::matchOption(FormSchema::allOptions($field), $text);
            if ($value === null) {
                throw ActionRefused::ask("「{$label}」里没有「{$text}」这个选项，现有：".implode('、', array_slice(array_column(FormSchema::options($field), 'label'), 0, 15)).'。');
            }

            return ['field' => $field, 'op' => $op === 'contains' ? 'eq' : $op, 'value' => $value, 'text' => $text];
        }
        if (in_array($type, self::PEOPLE, true)) {
            [$who, $err] = str_starts_with($type, 'member') ? $org->member($text) : $org->department($text);
            if ($err !== null) {
                throw ActionRefused::ask($err.'，请核对一下。');
            }

            return ['field' => $field, 'op' => $op === 'contains' ? 'eq' : $op, 'value' => $who, 'text' => $text];
        }

        return ['field' => $field, 'op' => $op, 'value' => $text, 'text' => $text];
    }

    private static function hit(array $i, mixed $v): bool
    {
        $type = (string) ($i['field']['type'] ?? '');
        $op = $i['op'];
        $blank = FormSchema::blank($v);
        if ($op === 'empty' || $op === 'not_empty') {
            return $blank === ($op === 'empty');
        }
        if ($blank) {
            return $op === 'ne';
        }
        $want = $i['value'];

        if ($type === 'number') {
            if (! is_numeric($v)) {
                return false;
            }
            $c = (float) $v <=> (float) $want;

            return match ($op) {
                'eq' => $c === 0, 'ne' => $c !== 0, 'gt' => $c > 0, 'gte' => $c >= 0, 'lt' => $c < 0, 'lte' => $c <= 0, default => false,
            };
        }
        if ($type === 'date_time') {
            $ts = is_scalar($v) ? ValueConverter::parseDate((string) $v) : null;
            if ($ts === null) {
                return false;
            }
            [$from, $to] = $want;

            return match ($op) {
                'eq' => $ts >= $from && $ts <= $to, 'ne' => $ts < $from || $ts > $to,
                'gt' => $ts > $to, 'gte' => $ts >= $from, 'lt' => $ts < $from, 'lte' => $ts <= $to, default => false,
            };
        }
        if (in_array($type, self::PEOPLE, true)) {
            $has = false;
            foreach (is_array($v) && array_is_list($v) ? $v : [$v] as $one) {
                $id = is_array($one) ? ($one['id'] ?? '') : $one;
                $has = $has || (is_scalar($id) && (string) $id === (string) $want['id']);
            }

            return $op === 'ne' ? ! $has : $has;
        }
        $list = array_map(static fn ($x): string => is_scalar($x) ? trim((string) $x) : '', is_array($v) ? $v : [$v]);
        if ($op === 'contains') {
            return mb_stripos(implode(' ', $list), (string) $want) !== false;
        }
        $has = in_array((string) $want, $list, true);

        return $op === 'ne' ? ! $has : $has;
    }

    /** 「2026-01-31」是那一天，「2026-01」是那个月，「2026」是那一年，带时分的是那一分钟 @return array{0: int, 1: int}|null */
    private static function dateSpan(string $text): ?array
    {
        $t = \App\Support\Text::rtrim($text, '年 ');
        if (preg_match('/^\d{4}$/', $t) === 1) {
            return [gmmktime(0, 0, 0, 1, 1, (int) $t), gmmktime(23, 59, 59, 12, 31, (int) $t)];
        }
        $ts = ValueConverter::parseDate($text);
        if ($ts === null) {
            return null;
        }
        if (preg_match('/^\d{4}\s*[-\/.年]\s*\d{1,2}\s*月?$/u', $text) === 1) {
            return [$ts, gmmktime(23, 59, 59, (int) gmdate('n', $ts) + 1, 0, (int) gmdate('Y', $ts))];
        }
        if (preg_match('/[:：时点]/u', $text) === 1) {
            return [$ts, $ts + 59];
        }

        return [$ts, $ts + 86399];
    }
}
