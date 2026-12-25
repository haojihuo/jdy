<?php

namespace App\Domain\Workflow\Runtime;

/**
 * 审批实例的表单数据读取口。
 *
 * 审批侧（条件分支、成员字段审批人、字段权限）配的都是字段 id，
 * 而 form_data 以字段的存储 code 为键，两者格式不同、直接取必然取空。
 * 这里用启流时存下的 field_map 做换算，调用方一律按字段 id 取值。
 */
final class ApprovalFormValues
{
    /**
     * @param  array<string, mixed>  $formData
     * @param  array<string, string>  $codes  字段 id → 存储 code
     * @param  array<string, string>  $subforms  字段 id → 所属子表字段 id
     */
    private function __construct(
        private readonly array $formData,
        private readonly array $codes,
        private readonly array $subforms,
    ) {}

    public static function fromInstance(object $instance): self
    {
        $formData = json_decode((string) ($instance->form_data ?? ''), true);

        return self::of(
            is_array($formData) ? $formData : [],
            (string) ($instance->field_map ?? '')
        );
    }

    /**
     * @param  array<string, mixed>  $formData
     */
    public static function of(array $formData, string $fieldMapJson): self
    {
        $map = json_decode($fieldMapJson, true);
        $map = is_array($map) ? $map : [];
        $formData = \App\Jdy2\FormulaValues::overlay($formData, $map); // jdy2-xi: verified values

        return new self(
            $formData,
            self::stringMap($map['codes'] ?? null),
            self::stringMap($map['subforms'] ?? null),
        );
    }

    /**
     * 字段 id → 存储 code。
     *
     * @return array<string, string>
     */
    public static function codesFromJson(string $fieldMapJson): array
    {
        $map = json_decode($fieldMapJson, true);

        return self::stringMap(is_array($map) ? ($map['codes'] ?? null) : null);
    }

    /**
     * @return array<string, mixed>
     */
    public function raw(): array
    {
        return $this->formData;
    }

    /**
     * 按字段 id 取根字段的值。
     */
    public function get(string $fieldId): mixed
    {
        if ($fieldId === '') {
            return null;
        }

        $code = $this->codes[$fieldId] ?? '';
        foreach (array_filter([$code, $fieldId]) as $key) {
            if (array_key_exists($key, $this->formData)) {
                return $this->formData[$key];
            }
        }

        // 兼容外部直接塞进来的 root_values 嵌套结构
        $root = $this->formData['root_values'] ?? null;
        if (is_array($root)) {
            foreach (array_filter([$code, $fieldId]) as $key) {
                if (array_key_exists($key, $root)) {
                    return $root[$key];
                }
            }
        }

        return null;
    }

    /**
     * 按字段 id 取它所在子表的全部行；字段本身就是子表时取自己的行。
     *
     * @return list<array<string, mixed>>
     */
    public function subformRows(string $fieldId): array
    {
        $subformId = $this->subforms[$fieldId] ?? $fieldId;
        $rows = $this->formData['_subforms'][$subformId] ?? null;
        if (! is_array($rows)) {
            return [];
        }

        return array_values(array_filter($rows, 'is_array'));
    }

    /**
     * 按字段 id 取子表某一行里的列值。
     *
     * @param  array<string, mixed>  $row
     */
    public function columnValue(array $row, string $fieldId): mixed
    {
        $code = $this->codes[$fieldId] ?? '';
        foreach (array_filter([$code, $fieldId]) as $key) {
            if (array_key_exists($key, $row)) {
                return $row[$key];
            }
        }

        // 历史简化结构：行里只有一个 value
        return $row['value'] ?? null;
    }

    /**
     * @return array<string, string>
     */
    private static function stringMap(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $key => $value) {
            $k = trim((string) $key);
            $v = is_scalar($value) ? trim((string) $value) : '';
            if ($k !== '' && $v !== '') {
                $out[$k] = $v;
            }
        }

        return $out;
    }
}
