<?php

namespace App\Domain\Forms;

/**
 * 校验本次提交的字段值。只看请求里出现的键，不回看库里已有的历史值。
 *
 * 单行文本超过最大长度、数字字段收到无法解析的文本时拒绝写入。
 * 空值允许通过（必填不在这里判断）。超过 15 位的数字字符串仍交给后续归一化原样保留。
 */
class FormSubmittedValueChecker
{
    private const NUMERIC_FIELD_TYPES = ['number', 'currency', 'percent'];

    /**
     * @param  array<int, array<string, mixed>>  $fieldSchema
     * @param  array<string, mixed>|null  $rootValues
     * @param  array<string|int, mixed>|null  $subformValues
     */
    public function assertValid(array $fieldSchema, ?array $rootValues, ?array $subformValues): void
    {
        if ($fieldSchema === []) {
            return;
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

        foreach ($byId as $id => $field) {
            $subformId = $this->ownerSubformId($field, $byId);
            if ($subformId === null) {
                if (is_array($rootValues)) {
                    $this->assertRow($field, $id, $rootValues, '');
                }
            } elseif (is_array($subformValues)) {
                $subform = $byId[$subformId];
                $subformLabel = $this->fieldLabel($subform, $subformId);
                foreach ($this->fieldKeys($subformId, $subform) as $subformKey => $_) {
                    if (! isset($subformValues[$subformKey]) || ! is_array($subformValues[$subformKey])) {
                        continue;
                    }
                    foreach ($subformValues[$subformKey] as $index => $row) {
                        if (! is_array($row)) {
                            continue;
                        }
                        $prefix = $subformLabel.'第 '.((int) $index + 1).' 行';
                        $this->assertRow($field, $id, $row, $prefix);
                    }
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, mixed>  $row
     */
    private function assertRow(array $field, string $id, array $row, string $prefix): void
    {
        $value = null;
        $present = false;
        foreach (array_keys($this->fieldKeys($id, $field)) as $key) {
            if (array_key_exists($key, $row)) {
                $value = $row[$key];
                $present = true;
                break;
            }
        }
        if (! $present) {
            return;
        }

        $type = (string) ($field['type'] ?? '');
        $label = $prefix.($prefix !== '' ? '的' : '').'「'.$this->fieldLabel($field, $id).'」';
        if ($type === 'input_text') {
            $max = $this->textMaxLength($field);
            if ($max !== null && is_string($value) && $this->utf16Length($value) > $max) {
                throw new \InvalidArgumentException($label.'不能超过 '.$max.' 个字符');
            }

            return;
        }

        if (in_array($type, self::NUMERIC_FIELD_TYPES, true) && ! $this->isAcceptableNumber($value)) {
            throw new \InvalidArgumentException($label.'必须是数字');
        }
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private function textMaxLength(array $field): ?int
    {
        $settings = $field['specialSettings'] ?? [];
        $raw = is_array($settings) ? ($settings['maxLength'] ?? 50) : 50;
        if (is_string($raw)) {
            $raw = trim($raw);
        }
        if (! is_numeric($raw)) {
            return null;
        }
        $max = (int) $raw;

        return $max > 0 ? $max : null;
    }

    private function isAcceptableNumber(mixed $value): bool
    {
        if ($value === null) {
            return true;
        }
        if (is_int($value) || is_float($value)) {
            return is_finite($value);
        }
        if (! is_string($value)) {
            return false;
        }
        $text = trim($value);
        if ($text === '') {
            return true;
        }

        return preg_match('/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?$/', $text) === 1;
    }

    private function utf16Length(string $value): int
    {
        $encoded = mb_convert_encoding($value, 'UTF-16LE', 'UTF-8');

        return intdiv(strlen($encoded), 2);
    }

    /**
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

    /**
     * @param  array<string, mixed>  $field
     */
    private function fieldLabel(array $field, string $id): string
    {
        $label = trim((string) ($field['label'] ?? ''));
        if ($label !== '') {
            return $label;
        }
        $code = trim((string) ($field['code'] ?? ''));

        return $code !== '' ? $code : $id;
    }
}
