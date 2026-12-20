<?php

namespace App\Domain\Forms;

/**
 * 表单实例写入前，把数字字段提交的数字字符串转成数值。
 *
 * 数字字段限定最多 15 位有效数字，该范围内的十进制数存成 double 再读出与原文一致，
 * 统一存数值后排序、比较、统计、导出不必再兼容字符串。
 * 超过 15 位的数字字符串原样保留，避免静默丢精度；非数字内容同样不动。
 */
class FormNumberValueNormalizer
{
    public const MAX_SIGNIFICANT_DIGITS = 15;

    private const NUMERIC_FIELD_TYPES = ['number', 'currency', 'percent'];

    /**
     * @param  array<int, array<string, mixed>>  $fieldSchema  扁平的 PersistedFieldSchema 列表
     * @param  array<string, mixed>|null  $rootValues
     * @param  array<string|int, mixed>|null  $subformValues  子表字段 id => 行列表
     * @return array{0: array<string, mixed>|null, 1: array<string|int, mixed>|null}
     */
    public function normalize(array $fieldSchema, ?array $rootValues, ?array $subformValues): array
    {
        if ($fieldSchema === []) {
            return [$rootValues, $subformValues];
        }

        $byId = [];
        foreach ($fieldSchema as $field) {
            if (is_array($field)) {
                $id = trim((string) ($field['id'] ?? ''));
                if ($id !== '') {
                    $byId[$id] = $field;
                }
            }
        }

        $rootKeys = [];
        $columnKeysBySubform = [];
        foreach ($byId as $id => $field) {
            if (! in_array((string) ($field['type'] ?? ''), self::NUMERIC_FIELD_TYPES, true)) {
                continue;
            }
            $subformId = $this->ownerSubformId($field, $byId);
            if ($subformId === null) {
                $rootKeys += $this->fieldKeys($id, $field);
            } else {
                $columnKeysBySubform[$subformId] = ($columnKeysBySubform[$subformId] ?? []) + $this->fieldKeys($id, $field);
            }
        }

        if (is_array($rootValues)) {
            $rootValues = $this->normalizeRow($rootValues, $rootKeys);
        }
        if (is_array($subformValues)) {
            foreach ($columnKeysBySubform as $subformId => $columnKeys) {
                foreach ($this->fieldKeys($subformId, $byId[$subformId]) as $subformKey => $_) {
                    if (isset($subformValues[$subformKey]) && is_array($subformValues[$subformKey])) {
                        $subformValues[$subformKey] = array_map(
                            fn (mixed $row): mixed => is_array($row) ? $this->normalizeRow($row, $columnKeys) : $row,
                            $subformValues[$subformKey]
                        );
                    }
                }
            }
        }

        return [$rootValues, $subformValues];
    }

    /**
     * 合法数字文本且不超过 15 位有效数字时转成 int/float，其余原样返回。
     */
    public function toNumber(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }
        $text = trim($value);
        if (! preg_match('/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?$/', $text)) {
            return $value;
        }
        if ($this->significantDigits($text) > self::MAX_SIGNIFICANT_DIGITS) {
            return $value;
        }
        // 整数在 int64 范围内存 int；末尾零很多的大整数（如 1 后接 20 个 0）走 float
        if (preg_match('/^([+-]?)0*(\d+)$/', $text, $m) && strlen($m[2]) <= 18) {
            return (int) ($m[1].$m[2]);
        }

        return (float) $text;
    }

    /**
     * 有效数字位数：去掉符号、指数、小数点后，再去掉首尾的零。
     */
    private function significantDigits(string $text): int
    {
        $mantissa = preg_split('/[eE]/', ltrim($text, '+-'))[0] ?? '';
        $digits = trim(str_replace('.', '', $mantissa), '0');

        return strlen($digits);
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, true>  $keys
     * @return array<string, mixed>
     */
    private function normalizeRow(array $row, array $keys): array
    {
        foreach (array_keys($keys) as $key) {
            if (array_key_exists($key, $row)) {
                $row[$key] = $this->toNumber($row[$key]);
            }
        }

        return $row;
    }

    /**
     * 沿 parentId 上溯找到所属子表，主表字段返回 null。
     *
     * @param  array<string, mixed>  $field
     * @param  array<string, array<string, mixed>>  $byId
     */
    private function ownerSubformId(array $field, array $byId): ?string
    {
        $guard = 0;
        $parentId = trim((string) ($field['parentId'] ?? ''));
        while ($parentId !== '' && isset($byId[$parentId]) && $guard < 32) {
            $parent = $byId[$parentId];
            if ((string) ($parent['type'] ?? '') === 'subform') {
                return $parentId;
            }
            $parentId = trim((string) ($parent['parentId'] ?? ''));
            $guard++;
        }

        return null;
    }

    /**
     * 提交数据的键：前端优先用 code，其次 name，子表按字段 id；三者都收集。
     *
     * @param  array<string, mixed>  $field
     * @return array<string, true>
     */
    private function fieldKeys(string $id, array $field): array
    {
        $keys = [$id => true];
        foreach (['code', 'name'] as $attr) {
            $value = trim((string) ($field[$attr] ?? ''));
            if ($value !== '') {
                $keys[$value] = true;
            }
        }

        return $keys;
    }
}
