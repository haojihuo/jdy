<?php

namespace App\Support\Jdy2;

/**
 * jdy2 合作伙伴 F 包（overlay 新增文件）：委托请求响应里的敏感字段打码（P5 §3.6「脱敏」）。
 *
 * 表单数据：按企业在委托单里勾的字段编码（field_code）打码。forms-service 的实例数据在 root_values / 子表 values 里，
 * 都是「字段编码 => 值」，所以这里递归走整棵 JSON，键名命中敏感集合、值是标量（或标量列表）就打码。
 * 组织目录：手机号、邮箱等固定键名打码。
 */
final class Jdy2DelegationMasker
{
    /**
     * @param  array<string, string>  $rules  field_code => mask_rule（mobile / id_card / bank_card / email / name / full）
     */
    public static function maskTree(mixed $data, array $rules): mixed
    {
        if ($rules === [] || ! is_array($data)) {
            return $data;
        }
        foreach ($data as $k => $v) {
            if (is_string($k) && array_key_exists($k, $rules) && ! (is_array($v) && ! array_is_list($v))) {
                $data[$k] = is_array($v)
                    ? array_map(static fn ($x) => is_scalar($x) ? self::mask((string) $x, $rules[$k]) : $x, $v)
                    : (is_scalar($v) ? self::mask((string) $v, $rules[$k]) : $v);
            } elseif (is_array($v)) {
                $data[$k] = self::maskTree($v, $rules);
            }
        }

        return $data;
    }

    public static function mask(string $value, string $rule): string
    {
        $len = mb_strlen($value);
        if ($len === 0) {
            return $value;
        }
        $keep = static fn (int $head, int $tail): string => $len <= $head + $tail
            ? str_repeat('*', $len)
            : mb_substr($value, 0, $head).str_repeat('*', $len - $head - $tail).mb_substr($value, -$tail);

        return match ($rule) {
            'mobile' => $keep(3, 4),
            'id_card' => $keep(3, 4),
            'bank_card' => $keep(0, 4),
            'email' => (static function () use ($value): string {
                $at = strpos($value, '@');

                return $at === false ? str_repeat('*', mb_strlen($value)) : mb_substr($value, 0, 1).'***'.substr($value, $at);
            })(),
            'name' => $keep(1, 0),
            default => '******',
        };
    }

    /**
     * 查询请求里涉及敏感字段的条件：只允许 eq（防逐位试探），也不许按它排序、做关键字模糊搜索。
     *
     * @param  array<string, mixed>  $input  请求参数
     * @param  array<string, string>  $rules
     * @return string|null 违规时返回原因
     */
    public static function queryViolation(array $input, array $rules): ?string
    {
        if ($rules === []) {
            return null;
        }
        foreach ((array) ($input['filters'] ?? []) as $f) {
            if (! is_array($f)) {
                continue;
            }
            $field = (string) ($f['fieldId'] ?? $f['field_id'] ?? '');
            if ($field !== '' && array_key_exists($field, $rules) && strtolower((string) ($f['operator'] ?? '')) !== 'eq') {
                return '敏感字段只能按「等于」筛选';
            }
        }
        $sort = (string) ($input['sort_field'] ?? '');
        if ($sort !== '' && array_key_exists($sort, $rules)) {
            return '不能按敏感字段排序';
        }
        $keyword = trim((string) ($input['keyword'] ?? ''));
        if ($keyword !== '') {
            $fields = array_map('strval', (array) ($input['keyword_field_ids'] ?? []));
            // 没指定字段 = 全字段模糊搜，必然包含敏感字段
            if ($fields === [] || array_intersect($fields, array_keys($rules)) !== []) {
                return '关键字搜索不能覆盖敏感字段，请指定其它字段';
            }
        }

        return null;
    }

    /** 组织目录打码 */
    public static function maskOrg(mixed $data): mixed
    {
        $rules = [];
        foreach ((array) config('jdy2_delegation.org_mask_keys', []) as $k) {
            $rules[(string) $k] = match ((string) $k) {
                'mobile', 'phone' => 'mobile',
                'email' => 'email',
                'id_card', 'idcard' => 'id_card',
                default => 'full',
            };
        }

        return self::maskTree($data, $rules);
    }
}
