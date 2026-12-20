<?php

namespace App\Domain\Generation\Plan;

use App\Domain\Generation\Contract\FieldTypeVocabulary;

/**
 * 平台叫法 ↔ 原型里的人话（方案 42 · 3.4 那张表）。不改 Contract/FieldTypeVocabulary。
 *
 * plain 给客户看；tech 是平台叫法，只在「看技术细节」打开时显示。
 */
final class PlainFieldType
{
    private const PLAIN = [
        'input_text' => '手写一行字',
        'textarea' => '写一段话',
        'rich_text' => '写一段带格式的话',
        'number' => '填数字',
        'date_time' => '选日期',
        'date_range' => '选一段日期',
        'radio' => '从几个固定选项里选一个',
        'select' => '从几个固定选项里选一个',
        'checkbox' => '从几个固定选项里选多个',
        'multi_select' => '从几个固定选项里选多个',
        'member_picker' => '选一个人',
        'member_multi' => '选几个人',
        'department_picker' => '选一个部门',
        'department_multi' => '选几个部门',
        'subform' => '一行一行填的明细',
        'image_upload' => '拍照或传图片',
        'attachment' => '传文件',
        'serial_number' => '自动编号',
        'query' => '查询区',
        'divider' => '分割线',
        'tabs' => '分页签',
    ];

    /**
     * @param  array<string, mixed>  $field
     * @param  callable(string): string  $formName  栏目 key → 单据名
     * @param  bool  $carried  这个字段是不是别的单「带入」过来的
     * @return array{plain: string, tech: string}
     */
    public static function describe(array $field, callable $formName, bool $carried = false, ?string $carriedFrom = null): array
    {
        $type = (string) ($field['type'] ?? '');
        $tech = FieldTypeVocabulary::label($type) ?: $type;

        if ($carried) {
            $from = $carriedFrom !== null ? $formName($carriedFrom) : '';

            return [
                'plain' => $from !== '' ? '从「'.$from.'」自动带出，不用填' : '从别的单自动带出，不用填',
                'tech' => $tech.'·带入',
            ];
        }

        if ($type === 'select_data') {
            $target = (string) ($field['specialSettings']['__targetFormKey'] ?? '');
            $name = $target !== '' ? $formName($target) : '';

            return ['plain' => $name !== '' ? '从「'.$name.'」里选' : '从另一张单里选', 'tech' => $tech];
        }

        if (($field['specialSettings']['defaultMode'] ?? null) === 'formula') {
            return ['plain' => '自动计算', 'tech' => $tech.'·公式'];
        }

        return ['plain' => self::PLAIN[$type] ?? '填写项', 'tech' => $tech];
    }

    public static function report(): array
    {
        return ['plain' => '统计数字', 'tech' => '数据工厂报表'];
    }
}
