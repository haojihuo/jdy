<?php

namespace App\Domain\Generation\DemoData;

use DateTimeImmutable;

/**
 * 把模型编出来的行收拾成能直接写进表单的样子。
 *
 * 原则是「能修就修、修不了就留空」，而不是整行丢掉：选项写错一个字就改成最像的
 * 那个，日期格式不对就重排，数字带了单位就把数字抠出来。一行里只要还有一半以上
 * 的字段有值就算一行有效 —— 演示数据少一格无妨，少一行却可能让关联它的单据没得选。
 */
final class DemoDataRowValidator
{
    /** 复测 F12：关联字段补位时轮到第几条样例（按字段） @var array<string, int> */
    private array $relationTurn = [];

    /** @var array<int, string> */
    private array $notes = [];

    public function __construct(private readonly DateTimeImmutable $today) {}

    /**
     * @param  array<string, mixed>  $form  DemoDataPlan 里的一张表单
     * @param  array<string, array<int, array<string, mixed>>>  $samples  formKey → 父表样例（只用长度）
     * @param  mixed  $payload  模型输出
     * @return array{rows: array<int, array{values: array<string, mixed>, subforms: array<string, array<int, array<string, mixed>>>}>, notes: array<int, string>}
     */
    public function normalize(array $form, array $samples, mixed $payload, int $max = 10): array
    {
        $this->notes = [];
        $rows = is_array($payload) && is_array($payload['rows'] ?? null) ? $payload['rows'] : [];
        $out = [];
        $seen = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $values = is_array($row['values'] ?? null) ? $row['values'] : $row;
            // 复测 F12：主表的关联项没填 / 填错时按父表样例轮流补上（明细行不补：补错了物料，单价对不上更误导）
            $cleaned = $this->row($form['fields'], $values, $samples, $seen, 0.5, true);

            if ($cleaned === null) {
                continue;
            }

            $subforms = [];

            foreach ($form['subforms'] as $subform) {
                $lines = $row['subforms'][$subform['id']] ?? $row['subforms'][$subform['code']] ?? null;

                if (! is_array($lines)) {
                    continue;
                }

                $subSeen = [];

                foreach (array_slice($lines, 0, 8) as $line) {
                    if (! is_array($line)) {
                        continue;
                    }

                    $one = $this->row($subform['fields'], $line, $samples, $subSeen, 0.3);

                    if ($one !== null) {
                        $subforms[$subform['id']][] = $one;
                    }
                }
            }

            $out[] = ['values' => $cleaned, 'subforms' => $subforms];

            if (count($out) >= $max) {
                break;
            }
        }

        return ['rows' => $out, 'notes' => $this->notes];
    }

    /**
     * @param  array<int, array<string, mixed>>  $fields
     * @param  array<string, mixed>  $values
     * @param  array<string, array<int, array<string, mixed>>>  $samples
     * @param  array<string, array<int, string>>  $seen  编码类字段已经出现过的值
     * @return array<string, mixed>|null
     */
    private function row(array $fields, array $values, array $samples, array &$seen, float $minFill = 0.5, bool $fillRelations = false): ?array
    {
        $assigned = [];
        $out = [];
        $fillable = 0;
        $filled = 0;

        foreach ($fields as $field) {
            $code = $field['code'];
            $type = $field['type'];

            if (in_array($type, DemoDataPlan::GATEWAY_FILLED, true)) {
                continue;
            }

            $fillable++;
            $value = $this->value($field, $values[$code] ?? null, $samples);

            // 复测 F12（HK12）：关联字段没填（模型漏了、或写的名字对不上），按仓库分的图只剩「未分类」。
            // 父表有样例时轮流指一条，保证每行都挂上，看板按它分组时有分布
            if ($value === null && $fillRelations && $type === 'select_data') {
                $list = array_values($samples[(string) ($field['target_form_key'] ?? '')] ?? []);
                if ($list !== []) {
                    $this->relationTurn[$code] = ($this->relationTurn[$code] ?? -1) + 1;
                    // 补上的不算进「这行填了几项」，大半是空的行照旧丢掉
                    $assigned[$code] = ($this->relationTurn[$code] % count($list)) + 1;
                }
            }

            if ($value === null) {
                continue;
            }

            // 编码/编号类字段同一列不能重复，重复的那一行后缀递增
            if ($type === 'input_text' && $this->looksLikeCode($field)) {
                $value = $this->dedupe((string) $value, $seen[$code] ?? []);
                $seen[$code][] = $value;
            }

            $out[$code] = $value;
            $filled++;
        }

        if ($fillable === 0) {
            return $out;
        }

        return $filled >= max(1, (int) ceil($fillable * $minFill)) ? $out + $assigned : null;
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, array<int, array<string, mixed>>>  $samples
     */
    private function value(array $field, mixed $raw, array $samples): mixed
    {
        if ($raw === null || $raw === '' || $raw === []) {
            return null;
        }

        return match ($field['type']) {
            'input_text' => $this->text($raw, (int) ($field['max_length'] ?? 50)),
            'textarea' => $this->text($raw, 2000),
            'number' => $this->number($raw, (int) ($field['precision'] ?? 0), ! empty($field['percent'])),
            'date_time' => $this->date($raw, (string) ($field['format'] ?? 'YYYY-MM-DD')),
            'date_range' => $this->dateRange($raw),
            'select', 'radio' => $this->option($raw, $field['options'] ?? [], $field['label']),
            'multi_select', 'checkbox' => $this->options($raw, $field['options'] ?? [], $field['label']),
            'select_data' => $this->reference($raw, $field, $samples),
            default => null,
        };
    }

    private function text(mixed $raw, int $max): ?string
    {
        if (is_array($raw)) {
            $raw = implode('，', array_filter($raw, 'is_scalar'));
        }

        if (! is_scalar($raw)) {
            return null;
        }

        $text = trim((string) $raw);

        return $text === '' ? null : mb_substr($text, 0, max(1, $max));
    }

    private function number(mixed $raw, int $precision, bool $percent): int|float|null
    {
        if (is_string($raw)) {
            // 「¥1,280.00」「85%」这类带装饰的数字把数字抠出来
            if (preg_match('/-?\d+(?:[.,]\d+)*(?:\.\d+)?/', str_replace(',', '', $raw), $m) !== 1) {
                return null;
            }

            $raw = $m[0];
        }

        if (! is_numeric($raw)) {
            return null;
        }

        $number = round((float) $raw, max(0, min(6, $precision)));

        if ($percent) {
            $number = max(0, min(100, $number));
        }

        return $precision === 0 ? (int) $number : $number;
    }

    private function date(mixed $raw, string $format): ?string
    {
        $time = $this->parseDate($raw);

        if ($time === null) {
            return null;
        }

        // 太久以前的（模型偶尔写 2019）往近半年挪，演示系统要像「正在用」的
        $floor = $this->today->modify('-6 months');
        $ceil = $this->today->modify('+3 months');

        if ($time < $floor) {
            $time = $floor->modify('+'.random_int(0, 150).' days');
        } elseif ($time > $ceil) {
            $time = $ceil;
        }

        return $time->format(match ($format) {
            'YYYY-MM-DD HH:mm' => 'Y-m-d H:i',
            'YYYY-MM-DD HH:mm:ss' => 'Y-m-d H:i:s',
            default => 'Y-m-d',
        });
    }

    /** @return array{0: string, 1: string}|null */
    private function dateRange(mixed $raw): ?array
    {
        // 日期自己就带「-」，所以短横线只在两边有空格时才算分隔符
        if (is_string($raw) && preg_match('/^(.+?)(?:\s*(?:~|至|到|—|–|,|，)\s*|\s+-\s+)(.+)$/u', $raw, $m) === 1) {
            $raw = [$m[1], $m[2]];
        }

        if (! is_array($raw)) {
            return null;
        }

        $raw = array_values($raw);
        $start = $this->parseDate($raw[0] ?? null);
        $end = $this->parseDate($raw[1] ?? null);

        if ($start === null) {
            return null;
        }

        if ($end === null || $end < $start) {
            $end = $start->modify('+'.random_int(1, 30).' days');
        }

        return [$start->format('Y-m-d'), $end->format('Y-m-d')];
    }

    private function parseDate(mixed $raw): ?DateTimeImmutable
    {
        if (! is_scalar($raw)) {
            return null;
        }

        $text = trim((string) $raw);

        if ($text === '') {
            return null;
        }

        $text = str_replace(['年', '月', '/', '.'], ['-', '-', '-', '-'], \App\Support\Text::rtrim($text, '日'));

        try {
            return new DateTimeImmutable($text);
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param array<int, string> $options */
    private function option(mixed $raw, array $options, string $label): ?string
    {
        if (is_array($raw)) {
            $raw = $raw[0] ?? null;
        }

        if (! is_scalar($raw) || $options === []) {
            return null;
        }

        $text = trim((string) $raw);

        if (in_array($text, $options, true)) {
            return $text;
        }

        // 最像的那一个：包含关系优先，其次按编辑距离
        foreach ($options as $option) {
            if ($text !== '' && (str_contains($option, $text) || str_contains($text, $option))) {
                $this->notes[] = "「{$label}」的值「{$text}」已改成选项「{$option}」";

                return $option;
            }
        }

        $best = null;
        $bestDistance = PHP_INT_MAX;

        foreach ($options as $option) {
            $distance = levenshtein(mb_substr($text, 0, 20), mb_substr($option, 0, 20));

            if ($distance < $bestDistance) {
                $bestDistance = $distance;
                $best = $option;
            }
        }

        if ($best !== null && $bestDistance <= max(2, (int) (mb_strlen($best) * 0.6))) {
            $this->notes[] = "「{$label}」的值「{$text}」已改成选项「{$best}」";

            return $best;
        }

        $this->notes[] = "「{$label}」的值「{$text}」不在选项内，已留空";

        return null;
    }

    /**
     * @param  array<int, string>  $options
     * @return array<int, string>|null
     */
    private function options(mixed $raw, array $options, string $label): ?array
    {
        if (is_string($raw)) {
            $raw = preg_split('/[,，、;；]/u', $raw) ?: [];
        }

        if (! is_array($raw)) {
            return null;
        }

        $picked = [];

        foreach ($raw as $one) {
            $value = $this->option($one, $options, $label);

            if ($value !== null && ! in_array($value, $picked, true)) {
                $picked[] = $value;
            }
        }

        return $picked === [] ? null : $picked;
    }

    /**
     * 关联字段：序号必须落在样例范围内。模型偶尔会直接写名字，那就按名字找。
     *
     * @param  array<string, mixed>  $field
     * @param  array<string, array<int, array<string, mixed>>>  $samples
     */
    private function reference(mixed $raw, array $field, array $samples): ?int
    {
        $target = (string) ($field['target_form_key'] ?? '');
        $list = $target !== '' ? array_values($samples[$target] ?? []) : [];

        if ($list === []) {
            return null;
        }

        if (is_array($raw)) {
            $raw = $raw['index'] ?? $raw['n'] ?? $raw[0] ?? null;
        }

        if (is_numeric($raw)) {
            $index = (int) $raw;

            return $index >= 1 && $index <= count($list) ? $index : null;
        }

        if (is_string($raw) && trim($raw) !== '') {
            $needle = trim($raw);

            foreach ($list as $i => $sample) {
                foreach ($sample as $value) {
                    // 名字写短了（「一号成品仓」↔ 样例「一号成品仓库」）也认
                    if (is_scalar($value) && (string) $value !== '' && (str_contains($needle, (string) $value) || (mb_strlen($needle) >= 2 && str_contains((string) $value, $needle)))) {
                        return $i + 1;
                    }
                }
            }
        }

        return null;
    }

    /** @param array<string, mixed> $field */
    private function looksLikeCode(array $field): bool
    {
        $label = (string) ($field['label'] ?? '');
        $code = strtolower((string) ($field['code'] ?? ''));

        return str_contains($label, '编码') || str_contains($label, '编号') || str_contains($label, '代码')
            || str_ends_with($code, '_code') || str_ends_with($code, '_no') || str_ends_with($code, 'code');
    }

    /** @param array<int, string> $seen */
    private function dedupe(string $value, array $seen): string
    {
        if (! in_array($value, $seen, true)) {
            return $value;
        }

        for ($i = 2; $i < 100; $i++) {
            $candidate = $value.'-'.$i;

            if (! in_array($candidate, $seen, true)) {
                return $candidate;
            }
        }

        return $value.'-'.uniqid();
    }
}
