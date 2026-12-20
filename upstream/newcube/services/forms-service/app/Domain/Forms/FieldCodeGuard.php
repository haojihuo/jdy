<?php

namespace App\Domain\Forms;

/**
 * 字段 code 是表单实例数据的存储键，落库前必须可用。
 *
 * 重复会让两个字段抢同一份数据；下划线开头会和 _subforms 这类元数据键撞车；
 * 缺失则这个字段的值根本无处安放。
 */
final class FieldCodeGuard
{
    /**
     * @param  array<int, mixed>  $fieldSchema
     *
     * @throws \InvalidArgumentException
     */
    public static function assertUsable(array $fieldSchema): void
    {
        $seen = [];

        foreach ($fieldSchema as $field) {
            if (! is_array($field)) {
                continue;
            }

            $code = trim((string) ($field['code'] ?? ''));
            $label = trim((string) ($field['label'] ?? ''));
            $name = $label !== '' ? $label : ($code !== '' ? $code : (string) ($field['id'] ?? '未命名字段'));

            if ($code === '') {
                throw new \InvalidArgumentException('字段「'.$name.'」缺少存储标识，请重新拖入该字段后再保存');
            }
            if (str_starts_with($code, '_')) {
                throw new \InvalidArgumentException('字段「'.$name.'」的存储标识 '.$code.' 不能以下划线开头');
            }
            if (isset($seen[$code])) {
                throw new \InvalidArgumentException(
                    '字段「'.$name.'」与「'.$seen[$code].'」的存储标识重复（'.$code.'），会让两个字段共用同一份数据'
                );
            }

            $seen[$code] = $name;
        }
    }
}
