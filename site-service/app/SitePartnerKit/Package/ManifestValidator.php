<?php

namespace App\SitePartnerKit\Package;

use App\SitePartnerKit\Css\CssValue;

/**
 * manifest.json（Q2-包格式 §2）。不认识的字段一律报错，返回规范化后的数组。
 */
final class ManifestValidator
{
    public const OFFICIAL_THEMES = ['steady-blue', 'tech-dark', 'clean-white'];

    public const CATEGORIES = ['展示', '介绍', '业务', '案例', '新闻', '资质', '团队', '联系', '转化', '其他'];

    public const BEHAVIORS = ['carousel', 'tabs', 'accordion', 'lightbox'];

    public const SLOT_TYPES = ['text', 'date', 'image', 'richtext', 'file', 'number'];

    private const SECTION_KEYS = ['format', 'kind', 'key', 'name', 'description', 'version', 'category', 'tags', 'variants', 'collection', 'slots', 'behaviors', 'themes'];

    private const THEME_KEYS = ['format', 'kind', 'key', 'name', 'description', 'version', 'base', 'dark', 'industry', 'tags', 'tokens', 'customizable', 'defaults'];

    private const F = 'manifest.json';

    /** @return array<string, mixed>|null */
    public static function validate(mixed $m, KitIssues $issues): ?array
    {
        $before = $issues->errorCount();
        if (! is_array($m) || array_is_list($m)) {
            $issues->error('KIT_MANIFEST_INVALID', 'manifest.json 必须是一个 JSON 对象', self::F);

            return null;
        }
        if (($m['format'] ?? null) !== 1) {
            $issues->error('KIT_MANIFEST_INVALID', 'format 必须是 1', self::F, null, 'format');
        }
        $kind = $m['kind'] ?? null;
        if (! in_array($kind, ['section', 'theme'], true)) {
            $issues->error('KIT_MANIFEST_INVALID', 'kind 只能是 section（区块）或 theme（主题）', self::F, null, 'kind');

            return null;
        }
        foreach (array_keys($m) as $k) {
            if (! in_array($k, $kind === 'section' ? self::SECTION_KEYS : self::THEME_KEYS, true)) {
                $issues->error('KIT_MANIFEST_INVALID', '不认识的字段 '.mb_substr((string) $k, 0, 30).'（'.($kind === 'section' ? '区块' : '主题').'）', self::F, null, (string) $k);
            }
        }
        $out = ['format' => 1, 'kind' => $kind];
        $keyRe = $kind === 'section' ? '/^[a-z][a-z0-9_]{1,19}$/' : '/^[a-z][a-z0-9-]{1,19}$/';
        $out['key'] = self::str($m, 'key', $issues, 2, 20, $keyRe, $kind === 'section' ? 'key 只能是小写字母开头的 2–20 位小写字母、数字、下划线' : 'key 只能是小写字母开头的 2–20 位小写字母、数字、-');
        $out['name'] = self::text($m, 'name', $issues, 1, 20);
        $out['description'] = self::text($m, 'description', $issues, 0, 200, '');
        $out['version'] = self::str($m, 'version', $issues, 5, 20, '/^(0|[1-9]\d{0,3})\.(0|[1-9]\d{0,3})\.(0|[1-9]\d{0,3})$/', 'version 写成 x.y.z（数字）');
        $out['tags'] = self::tags($m, 'tags', $issues);

        if ($kind === 'section') {
            $cat = $m['category'] ?? '其他';
            if (! in_array($cat, self::CATEGORIES, true)) {
                $issues->error('KIT_MANIFEST_INVALID', 'category 只能是：'.implode(' ', self::CATEGORIES), self::F, null, 'category');
            }
            $out['category'] = $cat;
            $out['variants'] = self::variants($m['variants'] ?? null, $issues);
            $out['collection'] = self::bool($m, 'collection', $issues, false);
            $out['slots'] = self::slots($m['slots'] ?? [], $out['collection'], $issues);
            $out['behaviors'] = self::enumList($m, 'behaviors', self::BEHAVIORS, $issues, []);
            $out['themes'] = self::enumList($m, 'themes', self::OFFICIAL_THEMES, $issues, self::OFFICIAL_THEMES);
            if ($out['themes'] === []) {
                $issues->error('KIT_MANIFEST_INVALID', 'themes 至少选一套官方主题', self::F, null, 'themes');
            }
        } else {
            $base = $m['base'] ?? null;
            if (! in_array($base, self::OFFICIAL_THEMES, true)) {
                $issues->error('KIT_MANIFEST_INVALID', 'base 必须是官方主题之一：'.implode(' / ', self::OFFICIAL_THEMES), self::F, null, 'base');
            }
            $out['base'] = $base;
            $out['dark'] = self::bool($m, 'dark', $issues, false);
            $out['industry'] = self::tags($m, 'industry', $issues);
            $out['tokens'] = self::tokens($m['tokens'] ?? [], $issues);
            $out['customizable'] = self::customizable($m['customizable'] ?? [], $out['tokens'], $issues);
            $out['defaults'] = self::defaults($m['defaults'] ?? [], $issues);
        }

        return $issues->errorCount() === $before ? $out : null;
    }

    private static function str(array $m, string $k, KitIssues $issues, int $min, int $max, string $re, string $msg): string
    {
        $v = $m[$k] ?? null;
        if (! is_string($v) || strlen($v) < $min || strlen($v) > $max || preg_match($re, $v) !== 1) {
            $issues->error('KIT_MANIFEST_INVALID', $msg, self::F, null, $k);

            return '';
        }

        return $v;
    }

    private static function text(array $m, string $k, KitIssues $issues, int $min, int $max, ?string $default = null): string
    {
        $v = $m[$k] ?? $default;
        if (! is_string($v) || preg_match('/[\x00-\x1F\x7F<>]/', $v) === 1 || mb_strlen(trim($v)) < $min || mb_strlen($v) > $max) {
            $issues->error('KIT_MANIFEST_INVALID', $k.' 必须是 '.$min.'–'.$max.' 字的纯文本（不能有 < >）', self::F, null, $k);

            return '';
        }

        return trim($v);
    }

    private static function bool(array $m, string $k, KitIssues $issues, bool $default): bool
    {
        $v = $m[$k] ?? $default;
        if (! is_bool($v)) {
            $issues->error('KIT_MANIFEST_INVALID', $k.' 必须是 true / false', self::F, null, $k);

            return $default;
        }

        return $v;
    }

    /** @return list<string> */
    private static function tags(array $m, string $k, KitIssues $issues): array
    {
        $v = $m[$k] ?? [];
        if (! is_array($v) || ! array_is_list($v) || count($v) > 5) {
            $issues->error('KIT_MANIFEST_INVALID', $k.' 最多 5 个', self::F, null, $k);

            return [];
        }
        $out = [];
        foreach ($v as $i => $t) {
            if (! is_string($t) || $t === '' || mb_strlen($t) > 8 || preg_match('/[\x00-\x1F\x7F<>"\'&]/', $t) === 1) {
                $issues->error('KIT_MANIFEST_INVALID', $k.' 每个 1–8 字纯文本', self::F, null, $k.'['.$i.']');

                continue;
            }
            $out[] = $t;
        }

        return array_values(array_unique($out));
    }

    /** @return list<array{key: string, name: string}> */
    private static function variants(mixed $v, KitIssues $issues): array
    {
        if (! is_array($v) || ! array_is_list($v) || $v === [] || count($v) > 4) {
            $issues->error('KIT_MANIFEST_INVALID', 'variants 必须有 1–4 个变体', self::F, null, 'variants');

            return [];
        }
        $out = [];
        $seen = [];
        foreach ($v as $i => $one) {
            $key = is_array($one) ? ($one['key'] ?? null) : null;
            $name = is_array($one) ? ($one['name'] ?? $key) : null;
            if (! is_array($one) || array_diff(array_keys($one), ['key', 'name']) !== []
                || ! is_string($key) || preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $key) !== 1 || isset($seen[$key])
                || ! is_string($name) || $name === '' || mb_strlen($name) > 10 || preg_match('/[\x00-\x1F\x7F<>]/', $name) === 1) {
                $issues->error('KIT_MANIFEST_INVALID', '变体写成 {"key": "wide", "name": "通栏"}：key 小写字母开头 ≤32 位且不重复，name ≤10 字', self::F, null, 'variants['.$i.']');

                continue;
            }
            $seen[$key] = true;
            $out[] = ['key' => $key, 'name' => $name];
        }

        return $out;
    }

    /** @return array<string, array{title: string, type: string, required: bool}> */
    private static function slots(mixed $v, bool $collection, KitIssues $issues): array
    {
        if (! is_array($v) || ($v !== [] && array_is_list($v))) {
            $issues->error('KIT_MANIFEST_INVALID', 'slots 必须是对象', self::F, null, 'slots');

            return [];
        }
        if (! $collection && $v !== []) {
            $issues->error('KIT_MANIFEST_INVALID', '只有 collection=true 的区块才能写 slots', self::F, null, 'slots');

            return [];
        }
        if ($collection && $v === []) {
            $issues->error('KIT_MANIFEST_INVALID', 'collection=true 时至少声明一个槽位（slots）', self::F, null, 'slots');

            return [];
        }
        if (count($v) > 12) {
            $issues->error('KIT_MANIFEST_INVALID', 'slots 最多 12 个', self::F, null, 'slots');

            return [];
        }
        $out = [];
        foreach ($v as $k => $spec) {
            if (! is_string($k) || preg_match('/^[a-z][a-z0-9_]{0,31}$/', $k) !== 1 || in_array($k, ['id', 'url'], true)
                || ! is_array($spec) || array_diff(array_keys($spec), ['title', 'type', 'required']) !== []
                || ! in_array($spec['type'] ?? 'text', self::SLOT_TYPES, true)
                || (isset($spec['title']) && (! is_string($spec['title']) || mb_strlen($spec['title']) > 12 || preg_match('/[<>]/', $spec['title']) === 1))
                || (isset($spec['required']) && ! is_bool($spec['required']))) {
                $issues->error('KIT_MANIFEST_INVALID', '槽位写成 {"title": "标题", "type": "text", "required": true}；名字小写字母开头，不能叫 id / url；type ∈ '.implode(' ', self::SLOT_TYPES), self::F, null, 'slots.'.mb_substr((string) $k, 0, 32));

                continue;
            }
            $out[$k] = ['title' => (string) ($spec['title'] ?? $k), 'type' => (string) ($spec['type'] ?? 'text'), 'required' => (bool) ($spec['required'] ?? false)];
        }

        return $out;
    }

    /** @return list<string> */
    private static function enumList(array $m, string $k, array $allowed, KitIssues $issues, array $default): array
    {
        $v = $m[$k] ?? $default;
        if (! is_array($v) || ! array_is_list($v)) {
            $issues->error('KIT_MANIFEST_INVALID', $k.' 必须是数组', self::F, null, $k);

            return $default;
        }
        foreach ($v as $x) {
            if (! in_array($x, $allowed, true)) {
                $issues->error('KIT_MANIFEST_INVALID', $k.' 只能从 '.implode(' ', $allowed).' 里选', self::F, null, $k);

                return $default;
            }
        }

        return array_values(array_unique($v));
    }

    /** @return array<string, string> */
    private static function tokens(mixed $v, KitIssues $issues): array
    {
        if (! is_array($v) || ($v !== [] && array_is_list($v)) || count($v) > 40) {
            $issues->error('KIT_MANIFEST_INVALID', 'tokens 必须是对象，最多 40 个变量', self::F, null, 'tokens');

            return [];
        }
        $out = [];
        foreach ($v as $k => $val) {
            if (! is_string($k) || preg_match('/^--[a-z][a-z0-9-]{0,30}$/', $k) !== 1) {
                $issues->error('KIT_MANIFEST_INVALID', 'CSS 变量名写成 --xxx（小写）', self::F, null, 'tokens.'.mb_substr((string) $k, 0, 32));

                continue;
            }
            if (! is_string($val) || ! CssValue::token($val)) {
                $issues->error('CSS_PROPERTY_FORBIDDEN', 'CSS 变量 '.$k.' 的值不合法（只能是颜色、长度、var()、字体栈、关键字）', self::F, null, 'tokens.'.$k);

                continue;
            }
            $out[$k] = trim($val);
        }

        return $out;
    }

    /** @param  array<string, string>  $tokens */
    private static function customizable(mixed $v, array $tokens, KitIssues $issues): array
    {
        if (! is_array($v) || ($v !== [] && array_is_list($v))) {
            $issues->error('KIT_MANIFEST_INVALID', 'customizable 必须是对象', self::F, null, 'customizable');

            return [];
        }
        $out = [];
        foreach ($v as $k => $spec) {
            if (! in_array($k, ['primary', 'accent', 'font'], true) || ! is_array($spec)) {
                $issues->error('KIT_MANIFEST_INVALID', 'customizable 只认 primary accent font', self::F, null, 'customizable.'.mb_substr((string) $k, 0, 20));

                continue;
            }
            $allowed = $k === 'font' ? ['title', 'var', 'default', 'enum', 'x-enumNames'] : ['title', 'var', 'default', 'format'];
            $var = $spec['var'] ?? null;
            $okVar = is_string($var) && (isset($tokens[$var]) || ($k === 'font' && $var === '--hf'));
            $title = $spec['title'] ?? '';
            $bad = array_diff(array_keys($spec), $allowed) !== [] || ! $okVar || ! is_string($title) || mb_strlen($title) > 10 || preg_match('/[<>]/', $title) === 1;
            if ($k === 'font') {
                $enum = $spec['enum'] ?? ['sans', 'serif'];
                $bad = $bad || ! is_array($enum) || array_diff($enum, ['sans', 'serif']) !== [] || ! in_array($spec['default'] ?? 'sans', $enum, true);
                $names = $spec['x-enumNames'] ?? [];
                $bad = $bad || ! is_array($names) || count($names) > 2 || array_filter($names, static fn ($n) => ! is_string($n) || mb_strlen($n) > 12 || preg_match('/[<>]/', $n) === 1) !== [];
            } else {
                $bad = $bad || ! is_string($spec['default'] ?? null) || preg_match('/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $spec['default']) !== 1 || ($spec['format'] ?? 'color') !== 'color';
            }
            if ($bad) {
                $issues->error('KIT_MANIFEST_INVALID', 'customizable.'.$k.' 写法不对（var 必须是 tokens 里有的变量；颜色默认值 #RRGGBB；字体只能 sans / serif）', self::F, null, 'customizable.'.$k);

                continue;
            }
            $out[$k] = $spec;
        }

        return $out;
    }

    /** @return array<string, string> */
    private static function defaults(mixed $v, KitIssues $issues): array
    {
        if (! is_array($v) || ($v !== [] && array_is_list($v)) || count($v) > 30) {
            $issues->error('KIT_MANIFEST_INVALID', 'defaults 必须是对象', self::F, null, 'defaults');

            return [];
        }
        $out = [];
        foreach ($v as $k => $val) {
            if (! is_string($k) || preg_match('/^[a-z][a-z0-9_]{1,40}$/', $k) !== 1 || ! is_string($val) || preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $val) !== 1) {
                $issues->error('KIT_MANIFEST_INVALID', 'defaults 写成 {"官方区块类型": "变体"}', self::F, null, 'defaults.'.mb_substr((string) $k, 0, 32));

                continue;
            }
            $out[$k] = $val;
        }

        return $out;
    }
}
