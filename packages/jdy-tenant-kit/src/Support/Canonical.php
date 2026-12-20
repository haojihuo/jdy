<?php

namespace Jdy2\TenantKit\Support;

/**
 * 规范化 JSON 与哈希。
 *
 * 逻辑包里每个对象都按「键排序后的 JSON」算 sha256：同一份内容不论从哪个库读出、数组键顺序如何，哈希都一样。
 * 回环测试（克隆 → 导出 → 与源导出逐对象比对）和冲突检测（生产指纹 vs 基线指纹）都靠它。
 * 只对「关联数组」排序；列表（0..n-1 连续键）保持原顺序 —— 字段顺序、审批节点顺序是有意义的内容。
 */
final class Canonical
{
    public static function normalize(mixed $value): mixed
    {
        if (is_array($value)) {
            if (array_is_list($value)) {
                return array_map([self::class, 'normalize'], $value);
            }
            ksort($value, SORT_STRING);
            foreach ($value as $k => $v) {
                $value[$k] = self::normalize($v);
            }

            return $value;
        }
        if (is_float($value) && floor($value) === $value && abs($value) < 1e15) {
            // MySQL JSON 列读出来 1.0 / Mongo 读出来 1：统一成整数，避免同一内容两个哈希
            return (int) $value;
        }

        return $value;
    }

    public static function json(mixed $value): string
    {
        return (string) json_encode(self::normalize($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }

    public static function hash(mixed $value): string
    {
        return 'sha256:'.hash('sha256', self::json($value));
    }
}
