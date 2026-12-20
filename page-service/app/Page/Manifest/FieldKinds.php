<?php

namespace App\Page\Manifest;

/**
 * 字段类型 → 这个服务里认的几种「大类」。条件能用哪些比较、排序按数字还是按文字、
 * 传给表单服务的 field_types，都按大类定。
 *
 *   text        文字（单行、多行、下拉、单选、流水号……认不出来的也算它）
 *   number      数字
 *   date        日期、日期时间
 *   member      成员（单选、多选）：值是 {id: 组织成员号, name} 或它们的数组
 *   department  部门（单选、多选）：值是 {id: 部门号, name} 或它们的数组
 *   file        图片、附件：只能读出来，不能拿来比较和排序
 */
final class FieldKinds
{
    public const TEXT = 'text';

    public const NUMBER = 'number';

    public const DATE = 'date';

    public const MEMBER = 'member';

    public const DEPARTMENT = 'department';

    public const FILE = 'file';

    /** 表单里不装数据的类型：不能出现在清单里 */
    public const FORM_NON_DATA = ['divider', 'tabs', 'subform', 'query', 'description', 'button'];

    /** 表单字段类型（设计器 fieldSchema 里的 type）→ 大类 */
    public static function ofFormType(string $type): string
    {
        $t = strtolower(trim($type));
        if ($t === 'serial_number') {
            return self::TEXT;
        }
        if (str_contains($t, 'member')) {
            return self::MEMBER;
        }
        if (str_contains($t, 'dept') || str_contains($t, 'department')) {
            return self::DEPARTMENT;
        }
        if (in_array($t, ['number', 'amount', 'currency', 'percent', 'rate', 'money'], true) || str_starts_with($t, 'number')) {
            return self::NUMBER;
        }
        if (in_array($t, ['date_time', 'date', 'datetime', 'time'], true)) {
            return self::DATE;
        }
        foreach (['image', 'file', 'upload', 'attachment', 'signature', 'picture'] as $needle) {
            if (str_contains($t, $needle)) {
                return self::FILE;
            }
        }

        return self::TEXT;
    }

    /** 数据流输出表的字段类型（field_type）→ 大类 */
    public static function ofFlowType(string $type): string
    {
        $t = strtolower(trim($type));
        foreach (['int', 'decimal', 'number', 'float', 'double', 'numeric'] as $needle) {
            if (str_contains($t, $needle)) {
                return self::NUMBER;
            }
        }
        if (str_contains($t, 'date') || str_contains($t, 'time')) {
            return self::DATE;
        }

        return self::TEXT;
    }

    /** 传给表单服务 instances/query 的 field_types（上游前端 serverFieldType 的口径） */
    public static function formServerType(string $kind): string
    {
        return match ($kind) {
            self::NUMBER => 'number',
            self::DATE => 'date_time',
            self::MEMBER => 'member',
            self::DEPARTMENT => 'department',
            default => 'text',
        };
    }
}
