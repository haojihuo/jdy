<?php

namespace Jdy2\TenantKit\Diff;

/**
 * 字段类型变更兼容矩阵（P5 §3.4「类型变更只允许兼容矩阵内」，口径照 docgen RuleValidator::compatible）：
 * 旧数据按字段 code 存在 Mongo，类型换了以后旧值仍要能被新类型读懂。矩阵外的变更 lint 拦截，
 * 要求伙伴「新增字段 + 隐藏旧字段」。
 */
final class FieldTypes
{
    private const GROUPS = [
        'text' => ['input_text', 'text', 'textarea', 'multi_text', 'rich_text', 'input_textarea'],
        'number' => ['number', 'currency', 'percent', 'input_number'],
        'choice' => ['radio', 'select'],
        'multi' => ['checkbox', 'multi_select'],
        'date' => ['date', 'datetime', 'date_time'],
        'member' => ['member', 'member_picker'],
        'members' => ['members', 'member_multi', 'member_multi_picker'],
        'dept' => ['department', 'department_picker'],
    ];

    /** 单向放宽：单行→多行、单选→下拉/多选、数字→文本 */
    private const WIDEN = [
        'choice' => ['multi', 'text'],
        'number' => ['text'],
        'date' => ['text'],
        'member' => ['members'],
    ];

    public static function compatible(string $from, string $to): bool
    {
        if ($from === $to) {
            return true;
        }
        $gf = self::group($from);
        $gt = self::group($to);
        if ($gf === null || $gt === null) {
            return false;
        }
        if ($gf === $gt) {
            // 同组里：text 组内互转、number 组内互转都安全；choice 组 radio↔select 安全
            return true;
        }

        return in_array($gt, self::WIDEN[$gf] ?? [], true);
    }

    private static function group(string $type): ?string
    {
        foreach (self::GROUPS as $g => $types) {
            if (in_array($type, $types, true)) {
                return $g;
            }
        }

        return null;
    }
}
