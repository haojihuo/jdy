<?php

namespace App\SiteAi\Catalog;

/**
 * S4 自带的区块清单（27 §3 的 16 个页面区块；导航栏 nav、页脚 footer 是站点级 header / footer，不在页面区块里）。
 *
 * 只在 S2 的 resources/sections/<type>/schema.json 还没交付时用：SectionCatalog 优先读目录，
 * 目录里有的类型以目录为准，这里的同名定义不再生效。参数 Schema 是 JSON Schema 子集，
 * format 口径同 S1-接口 §2.1（image：asset: / static: / https；link：page: / #id / http(s) / tel: / mailto:；richtext；color）。
 */
final class BuiltinSections
{
    private static function s(int $max, string $title = ''): array
    {
        return ['type' => 'string', 'maxLength' => $max] + ($title !== '' ? ['title' => $title] : []);
    }

    private static function img(): array
    {
        return ['type' => 'string', 'format' => 'image', 'maxLength' => 500];
    }

    private static function link(): array
    {
        return ['type' => 'string', 'format' => 'link', 'maxLength' => 500];
    }

    private static function int(int $min, int $max): array
    {
        return ['type' => 'integer', 'minimum' => $min, 'maximum' => $max];
    }

    private static function bool(): array
    {
        return ['type' => 'boolean'];
    }

    private static function obj(array $props, array $required = []): array
    {
        return ['type' => 'object', 'properties' => $props, 'required' => $required, 'additionalProperties' => false];
    }

    private static function arr(array $item, int $min, int $max): array
    {
        return ['type' => 'array', 'items' => $item, 'minItems' => $min, 'maxItems' => $max];
    }

    private static function button(): array
    {
        return self::obj(['text' => self::s(12), 'link' => self::link()]);
    }

    private static function bg(): array
    {
        return ['type' => 'string', 'enum' => ['default', 'alt']];
    }

    private static function icon(): array
    {
        return ['type' => 'string', 'enum' => self::ICONS];
    }

    public const ICONS = ['shield', 'flask', 'chart', 'leaf', 'bolt', 'factory', 'doc', 'users', 'award', 'clock', 'phone', 'mail', 'map', 'globe', 'gear', 'star', 'building', 'truck', 'heart', 'check', 'download', 'cpu', 'helmet'];

    /**
     * 形状照 S2 在制的 schema.json（2026-12-09）抄的最小版：S2 目录里有的类型以目录为准，这里只兜目录里还没有的。
     *
     * @return array<string, array{title: string, variants: list<string>, collection: bool, schema: array<string, mixed>}>
     */
    public static function all(): array
    {
        $head = fn (int $sub = 60) => ['title' => self::s(40), 'subtitle' => self::s($sub), 'intro' => self::s(200), 'background' => self::bg()];
        $more = self::obj(['text' => self::s(12), 'link' => self::link()]);

        return [
            'hero' => ['title' => '首屏大图', 'variants' => ['carousel', 'single', 'video'], 'collection' => false, 'schema' => self::obj([
                'slides' => self::arr(self::obj([
                    'image' => self::img(), 'image_alt' => self::s(80), 'title' => self::s(40), 'subtitle' => self::s(120), 'button' => self::button(),
                ], ['title']), 1, 6),
                'height' => self::int(320, 900), 'align' => ['type' => 'string', 'enum' => ['left', 'center']], 'autoplay' => self::bool(),
            ], ['slides'])],
            'stats' => ['title' => '数据亮点', 'variants' => ['inline', 'icon'], 'collection' => false, 'schema' => self::obj([
                'title' => self::s(40), 'subtitle' => self::s(60), 'background' => self::bg(),
                'items' => self::arr(self::obj(['value' => self::s(12), 'unit' => self::s(8), 'label' => self::s(20), 'icon' => self::icon()], ['value', 'label']), 2, 6),
            ], ['items'])],
            'service_grid' => ['title' => '服务/业务宫格', 'variants' => ['icon4', 'side', 'card'], 'collection' => false, 'schema' => self::obj($head() + [
                'columns' => self::int(2, 4), 'link_text' => self::s(10),
                'items' => self::arr(self::obj([
                    'icon' => self::icon(), 'image' => self::img(), 'name' => self::s(20), 'desc' => self::s(120), 'link' => self::link(),
                ], ['name']), 0, 12),
            ])],
            'text_image' => ['title' => '图文介绍', 'variants' => ['left', 'right', 'full'], 'collection' => false, 'schema' => self::obj([
                'title' => self::s(40), 'subtitle' => self::s(60), 'body' => ['type' => 'string', 'format' => 'richtext', 'maxLength' => 3000],
                'image' => self::img(), 'image_alt' => self::s(80), 'button' => self::button(), 'background' => self::bg(),
            ])],
            'case_wall' => ['title' => '案例墙', 'variants' => ['grid', 'scroll'], 'collection' => true, 'schema' => self::obj($head() + [
                'limit' => self::int(1, 24), 'columns' => self::int(2, 4), 'show_logo' => self::bool(), 'more' => $more,
            ])],
            'partners' => ['title' => '合作伙伴', 'variants' => ['wall', 'marquee'], 'collection' => false, 'schema' => self::obj($head() + [
                'per_row' => self::int(3, 8), 'grayscale' => self::bool(),
                'items' => self::arr(self::obj(['name' => self::s(40), 'logo' => self::img(), 'link' => self::link()], ['name']), 0, 48),
            ])],
            'news_list' => ['title' => '新闻列表', 'variants' => ['list', 'card', 'feature'], 'collection' => true, 'schema' => self::obj($head() + [
                'limit' => self::int(1, 20), 'show_date' => self::bool(), 'show_summary' => self::bool(), 'more' => $more,
            ])],
            'disclosure' => ['title' => '项目公示', 'variants' => ['table'], 'collection' => true, 'schema' => self::obj($head() + [
                'limit' => self::int(1, 100), 'paginate' => self::bool(),
                'columns' => self::arr(self::obj(['key' => ['type' => 'string', 'enum' => ['name', 'client', 'category', 'date', 'report_no', 'status', 'remark']], 'label' => self::s(12)], ['key']), 1, 7),
            ])],
            'certificates' => ['title' => '资质证书', 'variants' => ['gallery', 'carousel'], 'collection' => true, 'schema' => self::obj($head() + [
                'limit' => self::int(1, 40), 'per_row' => self::int(2, 6), 'zoom' => self::bool(),
            ])],
            'team' => ['title' => '团队/组织架构', 'variants' => ['cards', 'chart'], 'collection' => false, 'schema' => self::obj($head() + [
                'per_row' => self::int(2, 6), 'chart_image' => self::img(),
                'items' => self::arr(self::obj(['name' => self::s(20), 'role' => self::s(30), 'photo' => self::img(), 'bio' => self::s(120)], ['name']), 0, 24),
            ])],
            'timeline' => ['title' => '发展历程', 'variants' => ['vertical', 'horizontal'], 'collection' => false, 'schema' => self::obj($head() + [
                'items' => self::arr(self::obj(['year' => self::s(10), 'title' => self::s(40), 'desc' => self::s(200)], ['year', 'title']), 1, 30),
            ], ['items'])],
            'jobs' => ['title' => '招聘列表', 'variants' => ['accordion'], 'collection' => true, 'schema' => self::obj($head() + [
                'limit' => self::int(1, 50), 'contact_text' => self::s(120),
            ])],
            'downloads' => ['title' => '下载/法规文件', 'variants' => ['list'], 'collection' => true, 'schema' => self::obj($head() + [
                'limit' => self::int(1, 50), 'show_date' => self::bool(),
            ])],
            'lead_form' => ['title' => '留言/预约表单', 'variants' => ['split', 'single'], 'collection' => false, 'schema' => self::obj([
                'title' => self::s(40), 'intro' => self::s(200), 'background' => self::bg(),
                'fields' => self::arr(self::obj(['key' => ['type' => 'string', 'enum' => ['name', 'phone', 'company', 'email', 'need', 'message', 'address']], 'label' => self::s(12), 'required' => self::bool()], ['key']), 1, 8),
                'submit_text' => self::s(10), 'success_text' => self::s(100),
            ], ['fields'])],
            'contact' => ['title' => '联系方式+地图', 'variants' => ['card', 'full'], 'collection' => false, 'schema' => self::obj([
                'title' => self::s(40), 'subtitle' => self::s(60), 'address' => self::s(100), 'phone' => self::s(30), 'email' => ['type' => 'string', 'format' => 'email', 'maxLength' => 60],
                'hours' => self::s(40), 'qr_image' => self::img(), 'background' => self::bg(),
            ])],
            'cta' => ['title' => '号召横幅', 'variants' => ['banner'], 'collection' => false, 'schema' => self::obj([
                'title' => self::s(40), 'subtitle' => self::s(120), 'button' => self::button(), 'background_image' => self::img(),
            ], ['title'])],
        ];
    }
}
