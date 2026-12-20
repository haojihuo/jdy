<?php

namespace App\Modules\Flow\Definition;

/**
 * 表单节点 / 审核人填写区的字段 schema：平台表单 PersistedFieldSchema 的子集（P2 §3.4、study/07 §2）。
 * 一期白名单字段类型；不支持子表、关联、成员/部门、公式、联动（依赖租户上下文）。
 * 数据按字段 code 存（没有 code 时用 id）。手机号 / 邮箱用 input_text + specialSettings.format = mobile|email。
 */
final class FormSchema
{
    public const TYPES = [
        'input_text', 'textarea', 'number', 'date_time', 'date_range', 'radio', 'checkbox', 'select', 'multi_select',
        'attachment', 'image_upload', 'divider',
    ];

    private const NO_VALUE = ['divider'];

    /** @return list<string> 错误 */
    public static function validateSchema(array $fields): array
    {
        $errs = [];
        $codes = [];
        foreach ($fields as $i => $f) {
            if (! is_array($f)) {
                $errs[] = "第 {$i} 个字段格式不对";

                continue;
            }
            $type = (string) ($f['type'] ?? '');
            $label = (string) ($f['label'] ?? $f['id'] ?? "#{$i}");
            if (! in_array($type, self::TYPES, true)) {
                $errs[] = "字段「{$label}」的类型 {$type} 不在一期支持范围";
            }
            if (! empty($f['parentId'])) {
                $errs[] = "字段「{$label}」不能放在容器里（一期不支持子表 / 标签页）";
            }
            $code = self::code($f);
            if ($code === '' && ! in_array($type, self::NO_VALUE, true)) {
                $errs[] = "字段「{$label}」缺少 id / code";
            }
            if ($code !== '' && isset($codes[$code])) {
                $errs[] = "字段 code 重复：{$code}";
            }
            $codes[$code] = true;
            if (in_array($type, ['radio', 'checkbox', 'select', 'multi_select'], true) && empty($f['specialSettings']['options'])) {
                $errs[] = "字段「{$label}」没有选项";
            }
        }

        return $errs;
    }

    public static function code(array $f): string
    {
        return (string) ($f['code'] ?? $f['id'] ?? '');
    }

    /**
     * 校验提交的数据，返回清洗后的值（只保留 schema 里的字段）。
     *
     * @return array{0: array<string, mixed>, 1: array<string, list<string>>}
     */
    public static function validateData(array $fields, array $data): array
    {
        $clean = [];
        $errs = [];
        foreach ($fields as $f) {
            $type = (string) ($f['type'] ?? '');
            if (in_array($type, self::NO_VALUE, true) || ($f['visible'] ?? true) === false) {
                continue;
            }
            $code = self::code($f);
            $label = (string) ($f['label'] ?? $code);
            $v = $data[$code] ?? null;
            $empty = $v === null || $v === '' || $v === [];
            if ($empty) {
                if (! empty($f['required'])) {
                    $errs[$code][] = "{$label}必填";
                }

                continue;
            }
            $opts = array_map(static fn ($o) => (string) ($o['value'] ?? $o['label'] ?? ''), (array) ($f['specialSettings']['options'] ?? []));
            switch ($type) {
                case 'number':
                    if (! is_numeric($v)) {
                        $errs[$code][] = "{$label}必须是数字";
                    } else {
                        $v = $v + 0;
                    }
                    break;
                case 'radio': case 'select':
                    if (! is_scalar($v) || ! in_array((string) $v, $opts, true)) {
                        $errs[$code][] = "{$label}的选项不对";
                    }
                    break;
                case 'checkbox': case 'multi_select':
                    if (! is_array($v) || array_diff(array_map('strval', $v), $opts) !== []) {
                        $errs[$code][] = "{$label}的选项不对";
                    }
                    break;
                case 'date_range':
                    if (! is_array($v) || count($v) !== 2) {
                        $errs[$code][] = "{$label}需要开始和结束日期";
                    }
                    break;
                case 'attachment': case 'image_upload':
                    if (! is_array($v)) {
                        $errs[$code][] = "{$label}格式不对";
                    } else {
                        // blob: 地址不落库，只留文件 id 等元信息
                        $v = array_values(array_map(static fn ($x) => is_array($x) ? array_intersect_key($x, array_flip(['id', 'name', 'size', 'type', 'uid'])) : ['id' => (string) $x], $v));
                    }
                    break;
                default:
                    if (! is_scalar($v)) {
                        $errs[$code][] = "{$label}格式不对";
                        break;
                    }
                    $v = (string) $v;
                    $fmt = (string) ($f['specialSettings']['format'] ?? '');
                    if ($fmt === 'mobile' && ! preg_match('/^1\d{10}$/', $v)) {
                        $errs[$code][] = "{$label}不是有效的手机号";
                    } elseif ($fmt === 'email' && filter_var($v, FILTER_VALIDATE_EMAIL) === false) {
                        $errs[$code][] = "{$label}不是有效的邮箱";
                    }
                    $max = (int) ($f['specialSettings']['maxLength'] ?? $f['maxLength'] ?? 0);
                    if ($max > 0 && mb_strlen($v) > $max) {
                        $errs[$code][] = "{$label}最多 {$max} 个字";
                    }
            }
            $clean[$code] = $v;
        }

        return [$clean, $errs];
    }
}
