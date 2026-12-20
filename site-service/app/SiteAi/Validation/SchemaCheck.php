<?php

namespace App\SiteAi\Validation;

/**
 * JSON Schema 子集校验（区块参数用）。严格模式：对象上没声明的键一律算错（H7：未知参数拒），
 * 除非 Schema 显式写了 additionalProperties: true。
 *
 * 支持：type（含数组写法）、properties、required、additionalProperties、items、minItems、maxItems、
 * minLength、maxLength、enum、minimum、maximum、pattern、format（image / link / richtext / color / uri）。
 */
final class SchemaCheck
{
    public const RICH_TAGS = ['p', 'br', 'strong', 'b', 'em', 'i', 'u', 's', 'h3', 'h4', 'ul', 'ol', 'li', 'blockquote', 'a', 'span'];

    /**
     * @param  array<string, mixed>  $schema
     * @param  list<array{path: string, message: string}>  $errors
     * @param  list<string>  $links  收集到的 page:<键> 链接（站点级再查页面在不在）
     */
    public static function check(mixed $value, array $schema, string $path, array &$errors, array &$links = []): void
    {
        $type = $schema['type'] ?? null;
        if ($type !== null && ! self::typeOk($value, $type)) {
            $errors[] = ['path' => $path, 'message' => '类型应为 '.(is_array($type) ? implode('|', $type) : $type)];

            return;
        }
        if (isset($schema['enum']) && is_array($schema['enum']) && ! in_array($value, $schema['enum'], true)) {
            $errors[] = ['path' => $path, 'message' => '只能是 '.implode('、', array_map(fn ($v) => is_scalar($v) ? (string) $v : json_encode($v), $schema['enum']))];
        }
        if (is_string($value)) {
            self::checkString($value, $schema, $path, $errors, $links);
        } elseif (is_int($value) || is_float($value)) {
            if (isset($schema['minimum']) && $value < $schema['minimum']) {
                $errors[] = ['path' => $path, 'message' => '不能小于 '.$schema['minimum']];
            }
            if (isset($schema['maximum']) && $value > $schema['maximum']) {
                $errors[] = ['path' => $path, 'message' => '不能大于 '.$schema['maximum']];
            }
        } elseif (is_array($value) && array_is_list($value) && self::wants($type, 'array')) {
            $n = count($value);
            if (isset($schema['minItems']) && $n < $schema['minItems']) {
                $errors[] = ['path' => $path, 'message' => '至少 '.$schema['minItems'].' 项'];
            }
            if (isset($schema['maxItems']) && $n > $schema['maxItems']) {
                $errors[] = ['path' => $path, 'message' => '最多 '.$schema['maxItems'].' 项'];
            }
            if (isset($schema['items']) && is_array($schema['items'])) {
                foreach ($value as $i => $item) {
                    self::check($item, $schema['items'], $path.'['.$i.']', $errors, $links);
                }
            }
        } elseif (is_array($value)) {
            $props = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
            foreach ((array) ($schema['required'] ?? []) as $req) {
                if (! array_key_exists($req, $value) || $value[$req] === null || $value[$req] === '' || $value[$req] === []) {
                    $errors[] = ['path' => $path.'.'.$req, 'message' => '必填'];
                }
            }
            $extra = $schema['additionalProperties'] ?? false;
            foreach ($value as $k => $v) {
                if (isset($props[$k]) && is_array($props[$k])) {
                    self::check($v, $props[$k], $path.'.'.$k, $errors, $links);
                } elseif (is_array($extra)) {
                    self::check($v, $extra, $path.'.'.$k, $errors, $links);
                } elseif ($extra !== true) {
                    $errors[] = ['path' => $path.'.'.$k, 'message' => '未知参数'];
                }
            }
        }
    }

    private static function wants(mixed $type, string $t): bool
    {
        return $type === null || $type === $t || (is_array($type) && in_array($t, $type, true));
    }

    private static function typeOk(mixed $v, mixed $type): bool
    {
        foreach ((array) $type as $t) {
            $ok = match ($t) {
                'string' => is_string($v),
                'integer' => is_int($v) || (is_float($v) && floor($v) === $v && abs($v) < PHP_INT_MAX),
                'number' => is_int($v) || is_float($v),
                'boolean' => is_bool($v),
                'array' => is_array($v) && array_is_list($v),
                'object' => is_array($v) && ($v === [] || ! array_is_list($v)),
                'null' => $v === null,
                default => true,
            };
            if ($ok) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  list<array{path: string, message: string}>  $errors
     * @param  list<string>  $links
     */
    private static function checkString(string $v, array $schema, string $path, array &$errors, array &$links): void
    {
        $len = mb_strlen($v);
        if (isset($schema['maxLength']) && $len > $schema['maxLength']) {
            $errors[] = ['path' => $path, 'message' => '超长（最多 '.$schema['maxLength'].' 字）'];
        }
        if (isset($schema['minLength']) && $len < $schema['minLength']) {
            $errors[] = ['path' => $path, 'message' => '太短（至少 '.$schema['minLength'].' 字）'];
        }
        if (isset($schema['pattern']) && is_string($schema['pattern']) && @preg_match('~'.str_replace('~', '\~', $schema['pattern']).'~u', $v) !== 1) {
            $errors[] = ['path' => $path, 'message' => '格式不对'];
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $v)) {
            $errors[] = ['path' => $path, 'message' => '含控制字符'];
        }
        $format = $schema['format'] ?? null;
        if ($v === '') {
            return;
        }
        switch ($format) {
            case 'site-link':
            case 'link':
                if (! self::linkOk($v)) {
                    $errors[] = ['path' => $path, 'message' => '链接只能是站内页面（page:页面键）、站内路径或 http(s) 地址'];
                } elseif (str_starts_with($v, 'page:')) {
                    $links[] = explode('#', substr($v, 5))[0];
                }
                break;
            case 'uri':
                if (! self::httpOk($v)) {
                    $errors[] = ['path' => $path, 'message' => '只能是 http(s) 地址'];
                }
                break;
            case 'image':
                if (! self::imageOk($v)) {
                    $errors[] = ['path' => $path, 'message' => '图片只能是本站素材（asset:）、主题静态图（static:）或 https 地址'];
                }
                break;
            case 'color':
                if (! preg_match('/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $v)) {
                    $errors[] = ['path' => $path, 'message' => '颜色格式应为 #RRGGBB'];
                }
                break;
            case 'email':
                if (! filter_var($v, FILTER_VALIDATE_EMAIL)) {
                    $errors[] = ['path' => $path, 'message' => '邮箱格式不对'];
                }
                break;
            case 'date':
                if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
                    $errors[] = ['path' => $path, 'message' => '日期格式应为 YYYY-MM-DD'];
                }
                break;
            case 'icon':
                if (! preg_match('/^[a-z0-9-]{1,40}$/', $v)) {
                    $errors[] = ['path' => $path, 'message' => '图标名不对'];
                }
                break;
            case 'phone':
                if (! preg_match('/^[0-9+\-() ]{3,30}$/', $v)) {
                    $errors[] = ['path' => $path, 'message' => '电话格式不对'];
                }
                break;
            case 'richtext':
                foreach (self::richProblems($v) as $p) {
                    $errors[] = ['path' => $path, 'message' => $p];
                }
                break;
        }
    }

    public static function httpOk(string $v): bool
    {
        if (preg_match('/[\s<>"\'`\\\\]/', $v) || ! preg_match('#^https?://[^/?\#@]+#i', $v)) {
            return false;
        }
        $p = parse_url($v);

        return is_array($p) && in_array(strtolower($p['scheme'] ?? ''), ['http', 'https'], true) && ! empty($p['host']) && ! isset($p['user']) && ! isset($p['pass']);
    }

    /** 链接（S1-接口 §2.1）：page:<键>[#区块]、#区块、http(s)、tel:、mailto:；裸路径、javascript:、data:、//x 一律不认 */
    public static function linkOk(string $v): bool
    {
        $f = 'App\\Site\\Config\\Formats';
        if (class_exists($f)) {
            try {
                return $f::link($v);
            } catch (\Throwable) {
                // S1 的实现出错时退回本地规则（同口径）
            }
        }
        if ($v === '' || strlen($v) > 500 || preg_match('/[\x00-\x20\x7F<>"\'`\\\\]/', $v)) {
            return false;
        }

        return (bool) preg_match('/^page:[a-z][a-z0-9-]{0,31}(#[a-z0-9][a-z0-9_-]{0,23})?$/', $v)
            || (bool) preg_match('/^#[a-z0-9][a-z0-9_-]{0,23}$/', $v)
            || (bool) preg_match('/^tel:[0-9+\-()]{3,30}$/', $v)
            || (bool) preg_match('/^mailto:[A-Za-z0-9._%+\-]{1,64}@[A-Za-z0-9.\-]{1,190}\.[A-Za-z]{2,24}$/', $v)
            || self::httpOk($v);
    }

    /** 图片（S1-接口 §2.1）：asset:<id>（本站素材）、static:themes|sections/…、https:// */
    public static function imageOk(string $v): bool
    {
        $f = 'App\\Site\\Config\\Formats';
        if (class_exists($f)) {
            try {
                return $f::image($v);
            } catch (\Throwable) {
                // 同上
            }
        }

        return (bool) preg_match('/^asset:[1-9][0-9]{0,17}$/', $v)
            || ((bool) preg_match('#^static:(themes|sections)/[a-z0-9][a-z0-9_-]{0,40}/[A-Za-z0-9_\-/]{1,160}\.(png|jpe?g|webp|gif|svg)$#', $v) && ! str_contains($v, '//') && ! str_contains($v, '/.'))
            || (str_starts_with(strtolower($v), 'https://') && strlen($v) <= 500 && self::httpOk($v));
    }

    /** @return list<string> */
    public static function richProblems(string $html): array
    {
        $out = [];
        if (preg_match('/<\s*\/?\s*([a-zA-Z0-9]+)/', $html) && preg_match_all('/<\s*\/?\s*([a-zA-Z0-9]+)([^>]*)>/', $html, $m, PREG_SET_ORDER)) {
            foreach ($m as $tag) {
                $name = strtolower($tag[1]);
                if (! in_array($name, self::RICH_TAGS, true)) {
                    $out[] = '富文本不允许 <'.$name.'> 标签';

                    continue;
                }
                $attrs = trim($tag[2], " /\t\n\r");
                if ($attrs === '') {
                    continue;
                }
                if ($name !== 'a' || ! preg_match('/^href\s*=\s*"([^"]*)"$/i', $attrs, $am) || ! self::linkOk(html_entity_decode($am[1]))) {
                    $out[] = '富文本标签不允许带属性（只有 <a href="…"> 可以，且链接要合法）';
                }
            }
        }
        if (preg_match('/<!--|<!\[|javascript:|data:text/i', $html)) {
            $out[] = '富文本含不允许的内容';
        }

        return array_values(array_unique($out));
    }
}
