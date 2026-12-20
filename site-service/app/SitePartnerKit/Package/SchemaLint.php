<?php

namespace App\SitePartnerKit\Package;

/**
 * schema.json 形状检查（Q2-包格式 §3）：只认 S1 子集里的关键字，不许任何 x- 键；字符串必须写 maxLength、数组必须写 maxItems；
 * pattern 限长并拒绝嵌套量词（防客户输入触发正则回溯 DoS——S1 校验器会拿服务商的 pattern 去匹配客户填的值）。
 */
final class SchemaLint
{
    public const KEYS = ['type', 'properties', 'required', 'additionalProperties', 'items', 'minItems', 'maxItems', 'minLength', 'maxLength',
        'minimum', 'maximum', 'enum', 'x-enumNames', 'pattern', 'default', 'format', 'title', 'description'];

    public const FORMATS = ['link', 'image', 'richtext', 'color', 'textarea', 'icon', 'date', 'email', 'phone'];

    private const F = 'schema.json';

    private int $props = 0;

    public function __construct(private readonly KitIssues $issues) {}

    public function check(mixed $schema): bool
    {
        $before = $this->issues->errorCount();
        if (! is_array($schema) || ($schema['type'] ?? null) !== 'object' || ! is_array($schema['properties'] ?? null)) {
            $this->issues->error('KIT_SCHEMA_INVALID', 'schema.json 顶层必须是 {"type": "object", "properties": {…}}', self::F);

            return false;
        }
        $this->node($schema, '', 0);
        if ($this->props > 80) {
            $this->issues->error('KIT_SCHEMA_INVALID', '参数总数超过 80 个', self::F);
        }

        return $this->issues->errorCount() === $before;
    }

    private function node(mixed $s, string $path, int $depth): void
    {
        $p = $path === '' ? '(根)' : $path;
        if (! is_array($s) || ($s !== [] && array_is_list($s))) {
            $this->issues->error('KIT_SCHEMA_INVALID', '参数定义必须是对象', self::F, null, $p);

            return;
        }
        if ($depth > 6) {
            $this->issues->error('KIT_SCHEMA_INVALID', '参数层级超过 6 层', self::F, null, $p);

            return;
        }
        foreach (array_keys($s) as $k) {
            if (! in_array($k, self::KEYS, true) && $k !== '$schema') {
                $this->issues->error('KIT_SCHEMA_INVALID', '不支持的关键字 '.mb_substr((string) $k, 0, 30).(str_starts_with((string) $k, 'x-') ? '（x- 扩展写在 manifest 里）' : ''), self::F, null, $p);
            }
        }
        if (array_key_exists('additionalProperties', $s) && $s['additionalProperties'] !== false) {
            $this->issues->error('KIT_SCHEMA_INVALID', 'additionalProperties 只能是 false', self::F, null, $p);
        }
        foreach (['title' => 40, 'description' => 200] as $k => $max) {
            if (isset($s[$k]) && (! is_string($s[$k]) || mb_strlen($s[$k]) > $max)) {
                $this->issues->error('KIT_SCHEMA_INVALID', $k.' 最多 '.$max.' 字', self::F, null, $p);
            }
        }
        $type = $s['type'] ?? null;
        if (! in_array($type, ['object', 'array', 'string', 'integer', 'number', 'boolean'], true)) {
            $this->issues->error('KIT_SCHEMA_INVALID', 'type 只能是 object array string integer number boolean', self::F, null, $p);

            return;
        }
        if (isset($s['format']) && ($type !== 'string' || ! in_array($s['format'], self::FORMATS, true))) {
            $this->issues->error('KIT_SCHEMA_INVALID', 'format 只能用在字符串上，且只能是 '.implode(' ', self::FORMATS), self::F, null, $p);
        }
        if (isset($s['pattern'])) {
            $pat = $s['pattern'];
            if (! is_string($pat) || strlen($pat) > 100 || preg_match('/\)[*+?{]|\\\\[1-9]|\(\?[=!<]/', $pat) === 1 || @preg_match('/'.str_replace('/', '\/', $pat).'/u', '') === false) {
                $this->issues->error('KIT_SCHEMA_INVALID', 'pattern 不合法（≤100 字符，不能对分组再加量词、不能用反向引用 / 断言）', self::F, null, $p);
            }
        }
        if (isset($s['enum']) && (! is_array($s['enum']) || ! array_is_list($s['enum']) || count($s['enum']) > 30)) {
            $this->issues->error('KIT_SCHEMA_INVALID', 'enum 最多 30 项', self::F, null, $p);
        }
        switch ($type) {
            case 'object':
                $props = $s['properties'] ?? [];
                if (! is_array($props) || ($props !== [] && array_is_list($props))) {
                    $this->issues->error('KIT_SCHEMA_INVALID', 'properties 必须是对象', self::F, null, $p);

                    return;
                }
                if (isset($s['required']) && (! is_array($s['required']) || array_diff($s['required'], array_keys($props)) !== [])) {
                    $this->issues->error('KIT_SCHEMA_INVALID', 'required 里有不存在的参数', self::F, null, $p);
                }
                foreach ($props as $k => $child) {
                    if (! is_string($k) || preg_match('/^[a-z_][a-z0-9_]{0,31}$/i', $k) !== 1) {
                        $this->issues->error('KIT_SCHEMA_INVALID', '参数名只能是字母、数字、下划线（≤32 位）', self::F, null, $p.'.'.mb_substr((string) $k, 0, 32));

                        continue;
                    }
                    $this->props++;
                    $this->node($child, ltrim($path.'.'.$k, '.'), $depth + 1);
                }
                break;
            case 'array':
                $max = $s['maxItems'] ?? null;
                if (! is_int($max) || $max < 1 || $max > 24) {
                    $this->issues->error('KIT_SCHEMA_INVALID', '数组必须写 maxItems（1–24）', self::F, null, $p);
                }
                if (! isset($s['items'])) {
                    $this->issues->error('KIT_SCHEMA_INVALID', '数组必须写 items', self::F, null, $p);
                } else {
                    $this->node($s['items'], $path.'[]', $depth + 1);
                }
                break;
            case 'string':
                if (! isset($s['enum'])) {
                    $max = $s['maxLength'] ?? null;
                    $cap = ($s['format'] ?? '') === 'richtext' ? 20000 : 2000;
                    if (! is_int($max) || $max < 1 || $max > $cap) {
                        $this->issues->error('KIT_SCHEMA_INVALID', '字符串必须写 maxLength（1–'.$cap.'）', self::F, null, $p);
                    }
                }
                break;
        }
    }
}
