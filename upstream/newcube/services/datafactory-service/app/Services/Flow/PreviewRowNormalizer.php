<?php

namespace App\Services\Flow;

/**
 * 将样例行统一为「字符串键 => 值」的关联数组，避免 JSON 对象（stdClass）在预览/合并/物化中取值为空。
 */
final class PreviewRowNormalizer
{
    /**
     * @return array<string|int, mixed>
     */
    public static function toAssociativeArray(mixed $row): array
    {
        if ($row === null) {
            return [];
        }
        if (is_array($row)) {
            if ($row === []) {
                return [];
            }
            if (array_is_list($row)) {
                return $row;
            }
            $out = [];
            foreach ($row as $k => $v) {
                if (is_string($k) || is_int($k)) {
                    $out[$k] = $v;
                }
            }

            return $out;
        }
        if (is_object($row)) {
            $decoded = json_decode(json_encode($row), true);

            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }

    public static function isAssociativeShape(mixed $sample): bool
    {
        if ($sample === null) {
            return false;
        }
        $a = self::toAssociativeArray($sample);
        if ($a === []) {
            return false;
        }

        return ! array_is_list($a);
    }
}
