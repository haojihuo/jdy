<?php

namespace App\Jdy2Weixin;

/**
 * jdy2 overlay 新增文件（契约 product/31 第 4 节第 4 步）：默认菜单、现有菜单的展示形状、备份能不能原样恢复。
 * 展示和发布统一用微信自己的形状：[{name, type, url?, key?…, sub_button?: [...]}]。
 */
final class MenuTools
{
    private const KEY_TYPES = ['click', 'scancode_push', 'scancode_waitmsg', 'pic_sysphoto', 'pic_photo_or_album', 'pic_weixin', 'location_select'];

    /** @return list<array{type: string, name: string, url: string}> */
    public static function defaults(string $site, int $companyId): array
    {
        $url = static fn (string $page): string => $site.'/m/?cid='.$companyId.'#'.$page;

        return [
            ['type' => 'view', 'name' => '工作台', 'url' => $url('/pages/work/index')],
            ['type' => 'view', 'name' => '待办审批', 'url' => $url('/pages/approval/list?approvalType=1')],
            ['type' => 'view', 'name' => '我的', 'url' => $url('/pages/mine/index')],
        ];
    }

    /**
     * 是不是我们自己发的那份（不看域名：换过域名也认得出）。是的话不用备份，也不用问「要不要替换」。
     *
     * @param  array<string, mixed>  $raw
     */
    public static function isOurs(array $raw, int $companyId): bool
    {
        $want = array_map(static fn (array $b): string => $b['name'].'|'.$b['url'], self::defaults('', $companyId));
        $have = [];
        foreach (array_values($raw['button'] ?? []) as $b) {
            if (! is_array($b) || self::children($b) !== [] || ($b['type'] ?? '') !== 'view') {
                return false;
            }
            $have[] = ($b['name'] ?? '').'|'.preg_replace('#^https?://[^/]+#i', '', (string) ($b['url'] ?? ''));
        }

        return $have === $want;
    }

    /**
     * 给电脑端看的现有菜单。restorable=false 的那几项恢复时要去微信后台手动加。
     *
     * @param  array<string, mixed>  $raw
     * @return list<array<string, mixed>>
     */
    public static function display(array $raw): array
    {
        $one = static function (array $b): array {
            $out = ['name' => (string) ($b['name'] ?? ''), 'type' => (string) ($b['type'] ?? '')];
            if (isset($b['url']) && is_string($b['url']) && $b['url'] !== '') {
                $out['url'] = $b['url'];
            }

            return $out;
        };
        $list = [];
        foreach ($raw['button'] ?? [] as $b) {
            if (! is_array($b)) {
                continue;
            }
            $kids = self::children($b);
            if ($kids === []) {
                $list[] = $one($b) + ['restorable' => self::leaf($b) !== null];

                continue;
            }
            $list[] = ['name' => (string) ($b['name'] ?? ''), 'type' => 'group', 'sub_button' => array_map(
                static fn (array $k): array => $one($k) + ['restorable' => self::leaf($k) !== null], $kids)];
        }

        return $list;
    }

    /**
     * 备份 → 能重新提交给微信的菜单。读出来的形状和提交的形状不一样（子菜单多包一层 list；微信后台手工配的图文、图片是另一套类型名）。
     * 「发一段文字」「发视频」这两种只有微信后台能配，接口建不了：跳过，名字放进 skipped 告诉用户。
     *
     * @param  array<string, mixed>  $raw
     * @return array{buttons: list<array<string, mixed>>, skipped: list<string>}
     */
    public static function restorable(array $raw): array
    {
        $buttons = [];
        $skipped = [];
        foreach ($raw['button'] ?? [] as $b) {
            if (! is_array($b)) {
                continue;
            }
            $kids = self::children($b);
            if ($kids === []) {
                $leaf = self::leaf($b);
                $leaf === null ? $skipped[] = (string) ($b['name'] ?? '') : $buttons[] = $leaf;

                continue;
            }
            $subs = [];
            foreach ($kids as $k) {
                $leaf = self::leaf($k);
                $leaf === null ? $skipped[] = (string) ($k['name'] ?? '') : $subs[] = $leaf;
            }
            if ($subs !== []) {
                $buttons[] = ['name' => (string) ($b['name'] ?? ''), 'sub_button' => $subs];
            }
        }

        return ['buttons' => $buttons, 'skipped' => $skipped];
    }

    /**
     * @param  array<string, mixed>  $b
     * @return list<array<string, mixed>>
     */
    private static function children(array $b): array
    {
        $sub = $b['sub_button'] ?? [];
        $list = is_array($sub) ? ($sub['list'] ?? $sub) : [];

        return array_values(array_filter(is_array($list) ? $list : [], 'is_array'));
    }

    /**
     * @param  array<string, mixed>  $b
     * @return array<string, mixed>|null null = 接口建不了
     */
    private static function leaf(array $b): ?array
    {
        $type = (string) ($b['type'] ?? '');
        $base = ['type' => $type, 'name' => (string) ($b['name'] ?? '')];
        $pick = static fn (string ...$keys): string => (string) (array_values(array_filter(
            array_map(static fn (string $k) => is_scalar($b[$k] ?? null) ? trim((string) $b[$k]) : '', $keys)))[0] ?? '');

        if ($type === 'view') {
            return $pick('url') === '' ? null : $base + ['url' => $pick('url')];
        }
        if (in_array($type, self::KEY_TYPES, true)) {
            return $pick('key', 'value') === '' ? null : $base + ['key' => $pick('key', 'value')];
        }
        if ($type === 'miniprogram') {
            return $pick('appid') === '' || $pick('pagepath') === '' ? null
                : $base + ['appid' => $pick('appid'), 'pagepath' => $pick('pagepath'), 'url' => $pick('url')];
        }
        if (in_array($type, ['media_id', 'view_limited'], true)) {
            return $pick('media_id', 'value') === '' ? null : $base + ['media_id' => $pick('media_id', 'value')];
        }
        if (in_array($type, ['article_id', 'article_view_limited'], true)) {
            return $pick('article_id', 'value') === '' ? null : $base + ['article_id' => $pick('article_id', 'value')];
        }
        if (in_array($type, ['img', 'voice', 'news'], true)) {
            return $pick('value') === '' ? null : ['type' => 'media_id', 'name' => $base['name'], 'media_id' => $pick('value')];
        }

        return null;
    }
}
