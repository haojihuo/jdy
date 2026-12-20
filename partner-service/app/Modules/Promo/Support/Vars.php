<?php

namespace App\Modules\Promo\Support;

/**
 * 变量约定（方案 product/18 §2.1 表）。运营在帧印编辑器里按这些 key 命名变量，同步版本时自动识别；
 * 不认识的 key 要在映射里手选数据来源（下面的来源之一）或设固定值（fixed），可选变量也可以留空（none）。
 */
final class Vars
{
    /** 约定 key => [类型, 中文名] */
    public const CONVENTION = [
        'partner_name' => ['text', '服务商品牌名（已审核；没有就用主体简称）'],
        'partner_logo' => ['image', '服务商 Logo（已审核）'],
        'partner_slogan' => ['text', '服务商 slogan（已审核）'],
        'partner_phone' => ['text', '对外电话（推广设置）'],
        'partner_contact' => ['text', '对外联系人（推广设置）'],
        'promo_url' => ['text', '邀请短链（二维码内容写 {{promo_url}}）'],
        'partner_city' => ['text', '服务地区（推广设置）'],
    ];

    public const FIXED = 'fixed';

    public const NONE = 'none';

    /** @return list<string> 某类型变量可选的来源 */
    public static function sourcesFor(string $type): array
    {
        $out = [];
        foreach (self::CONVENTION as $k => [$t]) {
            if ($t === $type) {
                $out[] = $k;
            }
        }
        $out[] = self::FIXED;
        $out[] = self::NONE;

        return $out;
    }

    /** 同步版本时的自动映射：约定 key 且类型一致 → 同名来源；否则 none（必填的会挡住上架） */
    public static function auto(string $key, string $type): array
    {
        if (isset(self::CONVENTION[$key]) && self::CONVENTION[$key][0] === $type) {
            return ['source' => $key, 'auto' => true];
        }

        return ['source' => self::NONE, 'auto' => false];
    }

    /** 帧印 variables 数组 → 规范形状 */
    public static function normalizeSchema(array $vars): array
    {
        $out = [];
        foreach ($vars as $v) {
            if (! is_array($v) || ! isset($v['key']) || ! is_string($v['key'])) {
                continue;
            }
            $out[] = [
                'key' => (string) $v['key'],
                'label' => (string) ($v['label'] ?? $v['key']),
                'type' => in_array($v['type'] ?? 'text', ['text', 'image', 'audio'], true) ? (string) ($v['type'] ?? 'text') : 'text',
                'required' => (bool) ($v['required'] ?? true),
                'max_len' => isset($v['max_len']) ? (int) $v['max_len'] : null,
                'default' => isset($v['default']) ? (string) $v['default'] : null,
            ];
        }

        return $out;
    }

    /**
     * 映射是否完整：必填变量必须有来源；类型要对得上；固定值不能空。返回问题列表（空 = 可以上架）。
     *
     * @return list<array{key:string, message:string}>
     */
    public static function issues(array $schema, array $map): array
    {
        $issues = [];
        foreach ($schema as $v) {
            $m = $map[$v['key']] ?? ['source' => self::NONE];
            $src = (string) ($m['source'] ?? self::NONE);
            if (! in_array($src, self::sourcesFor($v['type']), true)) {
                $issues[] = ['key' => $v['key'], 'message' => '变量「'.$v['label'].'」（'.$v['type'].'）不能用来源 '.$src];

                continue;
            }
            if ($src === self::NONE && $v['required']) {
                $issues[] = ['key' => $v['key'], 'message' => '必填变量「'.$v['label'].'」还没有数据来源'];
            }
            if ($src === self::FIXED) {
                $val = trim((string) ($m['value'] ?? ''));
                if ($val === '') {
                    $issues[] = ['key' => $v['key'], 'message' => '变量「'.$v['label'].'」选了固定值但没填'];
                } elseif ($v['type'] === 'text' && $v['max_len'] && mb_strlen($val) > $v['max_len']) {
                    $issues[] = ['key' => $v['key'], 'message' => '变量「'.$v['label'].'」的固定值超过 '.$v['max_len'].' 字'];
                } elseif ($v['type'] !== 'text' && ! preg_match('#^(asset:[A-Za-z0-9_-]{1,64}|lib:[a-z0-9_]{1,32}|https://\S{1,2000})$#', $val)) {
                    $issues[] = ['key' => $v['key'], 'message' => '变量「'.$v['label'].'」的固定值要写 asset:<素材ID> 或 https 地址'];
                }
            }
        }

        return $issues;
    }

    /** 6 位素材短号 [a-z0-9]（契约 §2） */
    public static function shortCode(): string
    {
        $abc = 'abcdefghijklmnopqrstuvwxyz0123456789';
        $s = '';
        for ($i = 0; $i < 6; $i++) {
            $s .= $abc[random_int(0, 35)];
        }

        return $s;
    }

    /** 键排序后的 JSON（算哈希用） */
    public static function canonical(mixed $v): string
    {
        if (is_array($v)) {
            if (array_is_list($v)) {
                return '['.implode(',', array_map([self::class, 'canonical'], $v)).']';
            }
            ksort($v, SORT_STRING);
            $parts = [];
            foreach ($v as $k => $x) {
                $parts[] = json_encode((string) $k, JSON_UNESCAPED_UNICODE).':'.self::canonical($x);
            }

            return '{'.implode(',', $parts).'}';
        }

        return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
