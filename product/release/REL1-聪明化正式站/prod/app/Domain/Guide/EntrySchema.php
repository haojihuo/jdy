<?php

namespace App\Domain\Guide;

/**
 * 资料条目的结构校验（规范 product/guide/00-资料库规范.md；代码侧的检查是 resources/guide/kb_lint.py）。
 * 后台新增 / 编辑走这里：只留认识的字段，限制长度，来源与配图可空。
 */
final class EntrySchema
{
    public const SUPPORTS = ['yes', 'partial', 'no'];

    public const ROLES = ['super_admin', 'admin', 'member', 'partner', 'platform_admin'];

    public const PLANS = ['free', 'basic', 'pro', 'flagship'];

    private const LISTS = ['can' => 300, 'cannot' => 300, 'steps' => 400, 'alternatives' => 400, 'questions' => 200, 'keywords' => 60, 'related' => 100, 'switches' => 80];

    /**
     * @param  array<string, mixed>  $in
     * @return array{0: array<string, mixed>, 1: list<string>} [规整后的条目, 错误]
     */
    public static function clean(array $in): array
    {
        $err = [];
        $out = ['title' => self::text($in['title'] ?? '', 120), 'support' => (string) ($in['support'] ?? ''), 'summary' => self::text($in['summary'] ?? '', 500)];
        foreach (self::LISTS as $k => $max) {
            $out[$k] = [];
            foreach (is_array($in[$k] ?? null) ? array_slice($in[$k], 0, 40) : [] as $v) {
                if (is_string($v) && ($v = self::text($v, $max)) !== '') {
                    $out[$k][] = $v;
                }
            }
        }
        $out['plan_note'] = self::text($in['plan_note'] ?? '', 500);
        $out['audience'] = ($in['audience'] ?? '') === 'platform' ? 'platform' : 'tenant';
        $out['roles'] = array_values(array_intersect(self::ROLES, is_array($in['roles'] ?? null) ? $in['roles'] : []));
        $out['plans'] = array_values(array_intersect(self::PLANS, is_array($in['plans'] ?? null) ? $in['plans'] : []));
        $out['confidence'] = in_array($in['confidence'] ?? '', ['high', 'medium', 'low'], true) ? $in['confidence'] : 'medium';

        $out['nav'] = [];
        foreach (is_array($in['nav'] ?? null) ? array_slice($in['nav'], 0, 6) : [] as $n) {
            $label = self::text(is_array($n) ? ($n['label'] ?? '') : '', 40);
            $path = is_array($n) && is_string($n['path'] ?? null) ? trim($n['path']) : '';
            if ($label === '' && $path === '') {
                continue;
            }
            if ($label === '' || ! self::safePath($path)) {
                $err[] = '站内入口要有名称，路径必须是以 / 开头的站内地址';

                continue;
            }
            $out['nav'][] = ['label' => $label, 'path' => $path];
        }
        $out['images'] = [];
        foreach (is_array($in['images'] ?? null) ? array_slice($in['images'], 0, 6) : [] as $i) {
            $name = is_array($i) ? (string) ($i['name'] ?? '') : '';
            if (preg_match('/^[a-z0-9][a-z0-9._-]{0,110}\.(png|jpe?g|webp|mp4)$/', $name) === 1) {
                $out['images'][] = ['name' => $name, 'caption' => self::text($i['caption'] ?? '', 100)];
            }
        }
        $out['sources'] = [];
        foreach (is_array($in['sources'] ?? null) ? array_slice($in['sources'], 0, 12) : [] as $s) {
            $path = self::text(is_array($s) ? ($s['path'] ?? '') : '', 260);
            if ($path !== '') {
                $out['sources'][] = ['path' => $path, 'note' => self::text($s['note'] ?? '', 200)];
            }
        }

        if ($out['title'] === '') {
            $err[] = '请填写能力名称';
        }
        if ($out['summary'] === '') {
            $err[] = '请填写一句话结论';
        }
        if (! in_array($out['support'], self::SUPPORTS, true)) {
            $err[] = '请选择支持程度';
        }
        if ($out['support'] === 'partial' && ($out['can'] === [] || $out['cannot'] === [])) {
            $err[] = '部分支持要同时写清能做什么、不能做什么';
        }
        if ($out['support'] === 'no' && $out['cannot'] === []) {
            $err[] = '不支持要写清做不到什么';
        }
        if ($out['support'] !== 'yes' && $out['alternatives'] === []) {
            $err[] = '部分支持或不支持要写替代做法';
        }
        if ($out['questions'] === []) {
            $err[] = '至少写一个用户会怎么问';
        }

        return [$out, array_values(array_unique($err))];
    }

    /** 站内路径：/ 开头、不是 //、没有协议 / 反斜杠 / 控制字符 */
    public static function safePath(string $p): bool
    {
        return preg_match('#^/(?!/)[A-Za-z0-9_\-/?=&.%]*$#', $p) === 1 && ! str_contains($p, '..');
    }

    private static function text(mixed $v, int $max): string
    {
        $s = is_scalar($v) ? (string) $v : '';
        $s = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s);

        return trim(mb_substr($s, 0, $max));
    }
}
