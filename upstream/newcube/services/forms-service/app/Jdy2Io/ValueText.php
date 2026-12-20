<?php

namespace App\Jdy2Io;

/**
 * jdy2 overlay（第四波 Z1）：把一个存储值转成一段显示文字（选择数据的显示快照用；导出由前端按列表口径格式化，不走这里）。
 */
final class ValueText
{
    public static function of(array $field, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        $type = (string) ($field['type'] ?? '');
        if (in_array($type, ['radio', 'select', 'checkbox', 'multi_select'], true)) {
            $labels = [];
            foreach (FieldCatalog::options($field) as $opt) {
                $labels[$opt['value']] = $opt['label'];
            }
            $items = is_array($value) ? $value : [$value];

            return implode(', ', array_map(static fn ($v): string => is_scalar($v) ? ($labels[(string) $v] ?? (string) $v) : '', $items));
        }
        if (is_array($value)) {
            if (array_is_list($value)) {
                return implode(', ', array_filter(array_map(static fn ($v): string => self::objectText($v), $value)));
            }

            return self::objectText($value);
        }

        return is_bool($value) ? ($value ? '是' : '否') : (string) $value;
    }

    private static function objectText(mixed $v): string
    {
        if (is_scalar($v)) {
            return (string) $v;
        }
        if (is_array($v)) {
            foreach (['name', 'label', 'title'] as $k) {
                if (isset($v[$k]) && is_scalar($v[$k])) {
                    return (string) $v[$k];
                }
            }
        }

        return '';
    }
}
