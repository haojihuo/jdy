<?php

namespace Tests\Feature\SectionsKit;

/**
 * S2 自测用的最小 JSON Schema 校验（draft-07 子集）：type / properties / additionalProperties:false / required /
 * maxLength / enum / minimum / maximum / minItems / maxItems / items，以及自定义 format：
 *   site-link（http(s)、page:<key>、/站内路径、#锚点）、image / media（http(s) 或 /站内路径，S1 可另加 asset:<id>）、
 *   date（YYYY-MM-DD）、email、color（#RRGGBB）、richtext（只查长度，内容由 S1 白名单过滤）。
 * 空字符串对可选的 site-link / image / media / date / email 视为「未填」。
 * S1 的正式校验器（H7）语义应不弱于此。
 */
class SchemaCheck
{
    public static function validate($value, array $schema, string $path = '$'): array
    {
        $errs = [];
        $type = $schema['type'] ?? null;
        $ok = match ($type) {
            'object' => is_array($value) && (array_is_list($value) ? $value === [] : true),
            'array' => is_array($value) && array_is_list($value),
            'string' => is_string($value),
            'integer' => is_int($value),
            'number' => is_int($value) || is_float($value),
            'boolean' => is_bool($value),
            default => true,
        };
        if (!$ok) {
            return ["$path: 应为 $type"];
        }
        if (isset($schema['enum']) && !in_array($value, $schema['enum'], true)) {
            $errs[] = "$path: 不在可选值内";
        }
        if ($type === 'string') {
            if (isset($schema['maxLength']) && mb_strlen($value) > $schema['maxLength']) {
                $errs[] = "$path: 超长";
            }
            $f = $schema['format'] ?? null;
            if ($f && $value !== '' && !self::format($f, $value)) {
                $errs[] = "$path: 格式不合法 ($f)";
            }
        }
        if (in_array($type, ['integer', 'number'], true)) {
            if (isset($schema['minimum']) && $value < $schema['minimum']) {
                $errs[] = "$path: 小于最小值";
            }
            if (isset($schema['maximum']) && $value > $schema['maximum']) {
                $errs[] = "$path: 大于最大值";
            }
        }
        if ($type === 'array') {
            if (isset($schema['minItems']) && count($value) < $schema['minItems']) {
                $errs[] = "$path: 条数太少";
            }
            if (isset($schema['maxItems']) && count($value) > $schema['maxItems']) {
                $errs[] = "$path: 条数太多";
            }
            foreach ($value as $i => $v) {
                $errs = array_merge($errs, self::validate($v, $schema['items'] ?? [], "{$path}[$i]"));
            }
        }
        if ($type === 'object') {
            $props = $schema['properties'] ?? [];
            foreach ($schema['required'] ?? [] as $r) {
                if (!array_key_exists($r, $value) || $value[$r] === '' || $value[$r] === null) {
                    $errs[] = "$path.$r: 必填";
                }
            }
            foreach ($value as $k => $v) {
                if (!isset($props[$k])) {
                    if (($schema['additionalProperties'] ?? true) === false) {
                        $errs[] = "$path.$k: 未知参数";
                    }
                    continue;
                }
                if ($v === null) {
                    continue;
                }
                $errs = array_merge($errs, self::validate($v, $props[$k], "$path.$k"));
            }
        }
        return $errs;
    }

    public static function format(string $f, string $v): bool
    {
        $h = new SiteRenderHelper(['base_url' => '/']);
        return match ($f) {
            'site-link' => $h->url($v) !== null,
            'image', 'media' => $h->media($v) !== null || (bool) preg_match('/^asset:\d+$/', $v),
            'date' => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $v),
            'email' => filter_var($v, FILTER_VALIDATE_EMAIL) !== false,
            'color' => (bool) preg_match('/^#[0-9a-fA-F]{6}$/', $v),
            default => true,
        };
    }
}
