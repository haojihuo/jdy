<?php

namespace App\Site\Render;

use App\Site\Catalog\SectionRegistry;
use App\Site\Catalog\ThemeRegistry;
use App\Site\Config\Formats;
use App\Site\Config\HtmlSanitizer;
use App\Site\Config\SchemaValidator;
use App\Site\Content\ContentReader;
use App\Site\Models\Site;
use App\Site\Models\SiteAsset;
use App\Site\Support\SiteException;
use App\SiteLibrary\LibraryCatalog;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\HtmlString;
use Throwable;

/**
 * 渲染器（H6；S1-接口 §4）：配置 + 区块 / 主题目录 → 一页完整 HTML。发布、预览、画廊共用。
 *
 * 所有站内链接、静态资源都生成**相对地址**（按当前页的目录深度加 ../），所以同一份静态文件放在
 * /site/<slug>/、<slug>.<域名>/、/site-preview/<token>/ 下面都能用（H1 base path）。
 */
class Renderer
{
    /** @var array<int, array<int, SiteAsset>> 每个站点的素材（按 id） */
    private array $assets = [];

    /** @var array<string, string> 发布模式下从模板里抽出来的内联脚本：_assets/<文件名> => 内容（StaticBuilder 写盘） */
    private array $scripts = [];

    /** @var array<string, string> 非发布模式内联 css 缓存（按配置哈希） */
    private array $cssCache = [];

    public function __construct(
        private readonly SectionRegistry $sections,
        private readonly ThemeRegistry $themes,
        private readonly ContentReader $content,
        private readonly AssetBundle $bundle,
    ) {}

    /** @return array<string, string> 取走抽出来的脚本文件 */
    public function takeScripts(): array
    {
        $s = $this->scripts;
        $this->scripts = [];

        return $s;
    }

    /**
     * 渲染一页。$opt：
     *   mode            publish / preview / gallery
     *   asset_version   _assets 的版本串（防缓存）
     *   items           预先读好的条目 [section_id => ['items'=>…, 'total'=>…]]（内容重渲时用，省一次读）
     *   strict          true = 区块渲染 / 取数失败就抛（发布）；false = 换成占位（预览）
     *
     * @param  array<string, mixed>  $config  已校验的整份配置
     */
    public function renderPage(Site $site, array $config, string $pageKey, array $opt = []): string
    {
        $page = $this->findPage($config, $pageKey);
        if ($page === null) {
            throw new SiteException(404, 'SITE_PAGE_NOT_FOUND', '页面不存在');
        }
        $mode = (string) ($opt['mode'] ?? 'publish');
        $n = max(1, (int) ($opt['list']['page'] ?? 1));
        if ($n > 1) {   // 列表第 2 页起：<page.path>/page/<n>/
            $t = (string) ($page['seo']['title'] ?? '');
            $page['seo'] = ['title' => ($t !== '' ? $t : $page['title'].' - '.($config['brand']['name'] ?? $config['info']['company'] ?? '')).' - 第'.$n.'页'] + (array) ($page['seo'] ?? []);
            $opt['canonical_path'] = $page['path'].'/page/'.$n.'/';
        }
        $ctx = $this->context($site, $config, $page, $this->depth($page['path']) + ($n > 1 ? 2 : 0), $mode, $opt);
        // 列表页（页面 template = list，FD7 接 S2 的 site-pages::list）：页内第一个可列表的区块作为主体（分类 + 区块变体 + 分页），
        // 其余区块照常排在后面；页内没有可列表的区块时退回 single
        $listSec = ($page['template'] ?? 'single') === 'list' && $page['key'] !== 'home' ? $this->listSection($page) : null;
        $listView = resource_path('views/site-pages/list.blade.php');
        $content = '';
        foreach ($page['sections'] as $sec) {
            if (! ($sec['visible'] ?? true) || ($listSec !== null && ($sec['id'] ?? null) === ($listSec['id'] ?? null))) {
                continue;
            }
            $content .= $this->renderSection($site, $sec, $ctx, $page, $opt);
        }
        if ($listSec !== null && is_file($listView)) {
            $list = $this->listData($site, $listSec, $ctx, $page, $opt);
            $content = $this->blade($listView, $ctx['vars'] + ['crumbs' => $this->crumbs($config, $page), 'list' => $list], ! empty($opt['strict'])).$content;

            return $this->wrap($site, $config, $ctx, $page, $content, $opt);
        }
        // 子页面：S2 的 site-pages::single（页头横幅 + 面包屑 + 区块）
        $single = resource_path('views/site-pages/single.blade.php');
        if ($page['key'] !== 'home' && is_file($single)) {
            $content = $this->blade($single, $ctx['vars'] + ['crumbs' => $this->crumbs($config, $page), 'body' => new HtmlString($content)], ! empty($opt['strict']));
        }

        return $this->wrap($site, $config, $ctx, $page, $content, $opt);
    }

    /**
     * 条目详情页（x-detail 区块）：<page.path>/item/<id>/。
     *
     * @param  array<string, mixed>  $item
     */
    public function renderDetail(Site $site, array $config, string $pageKey, array $section, array $item, array $opt = []): string
    {
        $page = $this->findPage($config, $pageKey);
        if ($page === null) {
            throw new SiteException(404, 'SITE_PAGE_NOT_FOUND', '页面不存在');
        }
        $depth = $this->depth($page['path']) + 2;
        $mode = (string) ($opt['mode'] ?? 'publish');
        $detailPage = $page + ['detail' => true];
        $detailPage['title'] = (string) ($item['title'] ?? $page['title']);
        $detailPage['seo'] = ['title' => ''] + (array) ($page['seo'] ?? []);   // 栏目自定义的搜索标题只给栏目页用，每篇用自己的标题
        $ctx = $this->context($site, $config, $detailPage, $depth, $mode, $opt);
        $view = resource_path('views/site-pages/detail.blade.php');
        $h = $ctx['vars']['h'];
        if (is_file($view)) {
            $back = ['title' => (string) $page['title'], 'url' => 'page:'.$page['key']];   // 「返回」两个字由模板加
            $record = [
                'title' => (string) ($item['title'] ?? $item['name'] ?? ''),
                'date' => $item['date'] ?? null,
                'category' => (string) ($item['category'] ?? ''),
                'cover' => $item['image'] ?? null,
                'body' => (string) ($item['body'] ?? $item['desc'] ?? $item['summary'] ?? ''),
                'meta' => [],
                'attachments' => isset($item['file']) && is_string($item['file']) ? [['title' => '附件', 'url' => $item['file']]] : [],
                'prev' => $opt['prev'] ?? null,
                'next' => $opt['next'] ?? null,
                'back' => $back,
            ];
            $crumbs = array_merge($this->crumbs($config, $page), [['title' => $record['title'], 'url' => null]]);
            $content = $this->blade($view, $ctx['vars'] + ['record' => $record, 'crumbs' => $crumbs, 'item' => $item, 'section' => ['id' => $section['id'], 'type' => $section['type'], 'variant' => $section['variant'], 'anchor' => 'sec-'.$section['id']]], ! empty($opt['strict']));
        } else {
            $content = $this->blade(resource_path('views/site/fallback-detail.blade.php'), $ctx['vars'] + ['item' => $item, 'section' => ['id' => $section['id'], 'type' => $section['type'], 'variant' => $section['variant'], 'anchor' => 'sec-'.$section['id']]], ! empty($opt['strict']));
        }
        unset($h);

        $opt['canonical_path'] = ($page['path'] === '' ? '' : $page['path'].'/').'item/'.($item['id'] ?? '').'/';

        return $this->wrap($site, $config, $ctx, $detailPage, $content, $opt + ['seo_description' => mb_substr(strip_tags((string) ($item['summary'] ?? '')), 0, 150)]);
    }

    /** site-pages::list 的区块类型 → 列表种类（与 S2 list.blade.php 的映射表一致） */
    private const LIST_KINDS = ['news_list' => 'news', 'case_wall' => 'cases', 'disclosure' => 'disclosure', 'jobs' => 'jobs', 'downloads' => 'downloads', 'certificates' => 'certificates'];

    /**
     * 列表页里要分页的区块和每页条数（区块自己的显示条数，不超过这种区块最多能显示的）。不是列表页、或没绑数据来源时是 null。
     *
     * @return array{id: string, per: int}|null
     */
    public function listPaging(array $page): ?array
    {
        $sec = ($page['template'] ?? 'single') === 'list' && $page['key'] !== 'home' ? $this->listSection($page) : null;
        if ($sec === null || ! isset($sec['source'])) {
            return null;
        }
        $cap = (int) ($this->sections->get((string) $sec['type'])['schema']['properties']['limit']['maximum'] ?? 20);

        return ['id' => (string) $sec['id'], 'per' => max(1, min($cap, (int) ($sec['source']['limit'] ?? 6)))];
    }

    /** 列表页的主体区块：页内第一个可见、类型可列表的区块 */
    private function listSection(array $page): ?array
    {
        foreach ((array) ($page['sections'] ?? []) as $sec) {
            if (is_array($sec) && ($sec['visible'] ?? true) && isset(self::LIST_KINDS[(string) ($sec['type'] ?? '')]) && $this->sections->get((string) $sec['type']) !== null) {
                return $sec;
            }
        }

        return null;
    }

    /**
     * site-pages::list 的 $list：{kind, variant, props, items[], categories[], pagination}。条目与区块自己渲染时取的一样
     * （绑了表单读表单，没绑用手填 props.items）。发布时 StaticBuilder 给 $opt['list'] = {items 本页条目, page, pages}，每页一个网址；预览没有，只出第 1 页。
     *
     * @return array<string, mixed>
     */
    private function listData(Site $site, array $sec, array $ctx, array $page, array $opt): array
    {
        $def = $this->sections->get((string) $sec['type']);
        $props = SchemaValidator::applyDefaults($def['schema'], (array) ($sec['props'] ?? []));
        $items = null;
        $id = (string) ($sec['id'] ?? $sec['type']);
        $mode = (string) ($opt['mode'] ?? 'publish');
        $pre = $opt['items'][$id] ?? null;
        if (is_array($opt['list']['items'] ?? null)) {
            $items = $opt['list']['items'];
        } elseif (is_array($pre)) {
            $items = $pre['items'];
        } elseif (isset($sec['source']) && is_array($sec['source']) && $mode !== 'gallery') {
            try {
                $items = $this->content->read($site, $sec['source'], $def['slots'])['items'];
            } catch (SiteException $e) {
                if (! empty($opt['strict'])) {
                    throw new SiteException(422, 'SITE_SOURCE_FAILED', '「'.($page['title'] ?? '').'」页的区块读数据失败：'.$e->getMessage());
                }
                $items = [];
            }
        }
        if (is_array($items) && $def['detail'] && isset($sec['source'])) {
            $base = $ctx['vars']['page']['path'] === '' ? '' : $ctx['vars']['page']['path'].'/';
            $prefix = $ctx['depth'] === 0 ? './' : str_repeat('../', $ctx['depth']);
            foreach ($items as &$it) {
                $it['url'] = preg_match('/^[A-Za-z0-9_-]{1,64}$/', (string) ($it['id'] ?? '')) === 1 ? $prefix.$base.'item/'.$it['id'].'/' : null;
            }
            unset($it);
        }
        if (! is_array($items)) {
            $items = array_values(array_filter((array) ($props['items'] ?? []), 'is_array'));
        }

        return [
            'kind' => self::LIST_KINDS[(string) $sec['type']],
            'variant' => (string) ($sec['variant'] ?? ''),
            'props' => $props,
            'items' => array_values($items),
            'categories' => [],
            'pagination' => $this->pagination($page, $ctx['vars']['h']->prefix(), (int) ($opt['list']['page'] ?? 1), (int) ($opt['list']['pages'] ?? 1)),
        ];
    }

    /** 页码：第一页、当前页前后各两页、最后一页 */
    private function pagination(array $page, string $prefix, int $n, int $total): array
    {
        $url = static fn (int $i): ?string => $i < 1 || $i > $total ? null : ($i === 1 ? 'page:'.$page['key'] : $prefix.$page['path'].'/page/'.$i.'/');
        $nums = $total > 1 ? array_unique([1, ...range(max(1, $n - 2), min($total, $n + 2)), $total]) : [];

        return ['current' => $n, 'total' => $total, 'prev' => $url($n - 1), 'next' => $url($n + 1), 'pages' => array_map(static fn (int $i): array => ['n' => $i, 'url' => $url($i)], array_values($nums))];
    }

    /** 面包屑（不含首页）：父级导航项 + 本页 */
    private function crumbs(array $config, array $page): array
    {
        foreach ((array) ($config['nav'] ?? []) as $n) {
            foreach ((array) ($n['children'] ?? []) as $c) {
                if (($c['link'] ?? '') === 'page:'.$page['key'] && ($n['link'] ?? '') !== 'page:'.$page['key']) {
                    return [['title' => (string) $n['title'], 'url' => (string) $n['link']], ['title' => (string) $page['title'], 'url' => 'page:'.$page['key']]];
                }
            }
        }

        return [['title' => (string) $page['title'], 'url' => 'page:'.$page['key']]];
    }

    /** @return array<string, mixed>|null */
    public function findPage(array $config, string $key): ?array
    {
        foreach ((array) ($config['pages'] ?? []) as $p) {
            if (($p['key'] ?? null) === $key) {
                return $p;
            }
        }

        return null;
    }

    /** 路径 → 目录深度：'' → 0，'about' → 1 */
    public function depth(string $path): int
    {
        return $path === '' ? 0 : substr_count(trim($path, '/'), '/') + 1;
    }

    /** @return array{vars: array<string, mixed>, depth: int} */
    private function context(Site $site, array $config, array $page, int $depth, string $mode, array $opt): array
    {
        $prefix = $depth === 0 ? './' : str_repeat('../', $depth);
        $pages = [];
        foreach ((array) ($config['pages'] ?? []) as $p) {
            $pages[$p['key']] = $p['path'];
        }
        $theme = $this->themes->get((string) ($config['theme'] ?? '')) ?? $this->themes->get($this->themes->defaultKey());
        $assetVersion = (string) ($opt['asset_version'] ?? '1');
        $assets = $this->assetsOf($site);
        $library = app(LibraryCatalog::class);

        $url = function (mixed $link) use ($prefix, $pages): string {
            $link = is_string($link) ? trim($link) : '';
            if ($link === '' || ! Formats::link($link)) {
                return '#';
            }
            if (preg_match('/^page:([a-z][a-z0-9-]{0,31})(?:#([a-z0-9][a-z0-9_-]{0,23}))?$/', $link, $m) === 1) {
                if (! array_key_exists($m[1], $pages)) {
                    return '#';
                }
                $path = $pages[$m[1]];
                $u = $path === '' ? $prefix : $prefix.$path.'/';

                return isset($m[2]) && $m[2] !== '' ? $u.'#sec-'.$m[2] : $u;
            }
            if (str_starts_with($link, '#')) {
                return '#sec-'.substr($link, 1);
            }

            return $link;
        };
        $img = function (mixed $ref, ?int $width = null) use ($prefix, $assets, $library): string {
            $ref = is_string($ref) ? trim($ref) : '';
            if ($ref === '') {
                return '';
            }
            if (str_starts_with($ref, 'lib:')) {
                $item = $library->byRef($ref);

                return $item === null ? '' : (string) $library->url($item, $width !== null && $width <= 480 ? 'thumb' : 'pc');
            }
            if (str_starts_with($ref, 'asset:')) {
                $a = $assets[(int) substr($ref, 6)] ?? null;
                if ($a === null) {
                    return '';
                }
                $file = basename((string) $a->path);
                if ($width !== null && is_array($a->variants)) {
                    $ws = array_map('intval', array_keys($a->variants));
                    sort($ws);
                    foreach ($ws as $w) {
                        if ($w >= $width) {
                            $file = basename((string) ($a->variants[$w] ?? $file));
                            break;
                        }
                    }
                }

                return $prefix.'_media/'.rawurlencode($file);
            }
            if (str_starts_with($ref, 'static:') && Formats::image($ref)) {
                return $prefix.'_assets/static/'.substr($ref, 7);
            }
            if (Formats::image($ref)) {
                return $ref;
            }
            // 条目里来的站内地址（/api/v1/oss/… 之类）
            if (str_starts_with($ref, '/') && ! str_starts_with($ref, '//') && preg_match('/[\s<>"\'`\\\\]/', $ref) !== 1) {
                return $ref;
            }

            return '';
        };
        $srcset = function (mixed $ref) use ($prefix, $assets): string {
            if (! is_string($ref) || ! str_starts_with($ref, 'asset:')) {
                return '';
            }
            $a = $assets[(int) substr($ref, 6)] ?? null;
            if ($a === null || ! is_array($a->variants) || $a->variants === []) {
                return '';
            }
            $parts = [];
            foreach ($a->variants as $w => $path) {
                $parts[(int) $w] = htmlspecialchars($prefix.'_media/'.rawurlencode(basename((string) $path)), ENT_QUOTES, 'UTF-8').' '.(int) $w.'w';
            }
            ksort($parts);

            return implode(', ', $parts);
        };
        $asset = fn (string $path): string => $prefix.'_assets/'.ltrim(str_replace('..', '', $path), '/').(str_ends_with($path, '.css') || str_ends_with($path, '.js') ? '?v='.$assetVersion : '');
        $rich = fn (mixed $html): string => is_string($html) ? HtmlSanitizer::clean($html, fn (string $href): ?string => $url($href)) : '';
        $nl2br = fn (mixed $text): string => is_scalar($text) ? nl2br(htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'), false) : '';
        $json = fn (mixed $v): string => (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        $info = (array) ($config['info'] ?? []);
        $api = rtrim((string) config('site.api_prefix', '/site-api/v1'), '/').'/s/'.$site->public_key;
        $nav = [];
        foreach ((array) ($config['nav'] ?? []) as $n) {
            $children = [];
            foreach ((array) ($n['children'] ?? []) as $c) {
                $children[] = ['title' => (string) $c['title'], 'link' => (string) $c['link'], 'url' => $url($c['link']), 'external' => Formats::isExternal((string) $c['link']), 'active' => $c['link'] === 'page:'.$page['key']];
            }
            $active = ($n['link'] ?? '') === 'page:'.$page['key'];
            foreach ($children as $c) {
                $active = $active || $c['active'];
            }
            $nav[] = ['title' => (string) $n['title'], 'link' => (string) $n['link'], 'url' => $url($n['link']), 'external' => Formats::isExternal((string) $n['link']), 'active' => $active, 'children' => $children];
        }
        $brand = (array) ($config['brand'] ?? []);
        $leadEnabled = isset($config['lead_form']) && (bool) config('site.public_form_enabled', true);

        $apiMap = ['lead' => $api.'/leads', 'visit' => $api.'/visit', 'items' => $api.'/items'];
        $h = new RenderHelper($prefix, $pages, $assets, $apiMap, $library);
        $name = (string) ($brand['name'] ?? ($info['company'] ?? ''));
        $logo = (string) ($brand['logo'] ?? '');

        $vars = [
            'site' => [
                'id' => $site->id,
                'slug' => $site->slug,
                'name' => $name,
                'short_name' => (string) ($brand['short_name'] ?? mb_substr($name, 0, 6)),
                'lang' => 'zh-CN',
                'logo' => $logo,
                // S2 模板读的品牌段：logo / logo_text / primary / accent / font / favicon
                'brand' => [
                    'logo' => $logo !== '' ? $logo : null,
                    'logo_text' => (string) ($brand['logo_text'] ?? mb_substr($name, 0, 1)),
                    'primary' => $brand['primary'] ?? null,
                    'accent' => $brand['accent'] ?? null,
                    'font' => $brand['font'] ?? null,
                    'favicon' => $brand['favicon'] ?? null,
                ] + $brand,
                'info' => $info,
                'contact' => [
                    'phone' => $info['phone'] ?? null, 'email' => $info['email'] ?? null, 'address' => $info['address'] ?? null,
                    'hours' => $info['hours'] ?? null, 'lng' => $info['lng'] ?? null, 'lat' => $info['lat'] ?? null, 'wechat_qr' => $info['wechat_qr'] ?? null,
                ],
                'footer' => [
                    'icp' => $info['icp'] ?? null, 'police' => $info['police'] ?? null,
                    'copyright' => ($info['copyright'] ?? '') !== '' ? $info['copyright'] : ('Copyright © '.date('Y').' '.$name),
                    'tech_support' => true,
                ],
                'nav' => $nav,
                'seo' => (array) ($config['seo'] ?? []),
                'public_key' => $site->public_key,
                'api' => $apiMap,
                'api_base' => $api,
                'lead_enabled' => $leadEnabled,
                // 站点根（相对当前页）；对外绝对地址见 public_url
                'base_url' => $prefix,
                'public_url' => SiteUrls::forSite($site),
            ],
            'theme' => ($theme ?? []) + ['key' => '', 'name' => '', 'tokens' => [], 'dark' => false],
            'page' => [
                'key' => $page['key'], 'title' => $page['title'], 'path' => $page['path'], 'depth' => $depth,
                'is_home' => $page['key'] === 'home', 'detail' => (bool) ($page['detail'] ?? false),
                'seo' => (array) ($page['seo'] ?? []), 'banner' => (array) ($page['banner'] ?? []),
            ],
            'mode' => $mode,
            'h' => $h,
            'url' => $url,
            'img' => $img,
            'srcset' => $srcset,
            'asset' => $asset,
            'rich' => $rich,
            'nl2br' => $nl2br,
            'json' => $json,
        ];

        return ['vars' => $vars, 'depth' => $depth, 'theme' => $theme];
    }

    /** 一个区块实例 → HTML */
    public function renderSection(Site $site, array $sec, array $ctx, array $page, array $opt): string
    {
        $strict = ! empty($opt['strict']);
        $mode = (string) ($opt['mode'] ?? 'publish');
        $def = $this->sections->get((string) $sec['type']);
        if ($def === null) {
            if ($strict) {
                throw new SiteException(422, 'SITE_RENDER_FAILED', '区块类型不存在：'.$sec['type']);
            }

            return '<!-- section '.htmlspecialchars((string) $sec['type'], ENT_QUOTES).' missing -->';
        }
        $variant = in_array($sec['variant'] ?? '', $def['variants'], true) ? $sec['variant'] : $def['variants'][0];
        $props = SchemaValidator::applyDefaults($def['schema'], (array) ($sec['props'] ?? []));
        $items = [];
        $total = 0;
        $more = null;
        $id = (string) ($sec['id'] ?? $sec['type']);
        if ($def['collection']) {
            $pre = $opt['items'][$id] ?? null;
            if (is_array($pre)) {
                $items = $pre['items'];
                $total = $pre['total'];
            } elseif (isset($sec['source']) && is_array($sec['source']) && $mode !== 'gallery') {
                try {
                    $r = $this->content->read($site, $sec['source'], $def['slots']);
                    $items = $r['items'];
                    $total = $r['total'];
                } catch (SiteException $e) {
                    if ($strict) {
                        throw new SiteException(422, 'SITE_SOURCE_FAILED', '「'.($page['title'] ?? '').'」页的区块读数据失败：'.$e->getMessage());
                    }
                    Log::info('site.render.source_failed', ['site_id' => $site->id, 'section' => $id, 'code' => $e->errorCode]);
                }
            } elseif ($mode === 'gallery' && empty($props['items'])) {
                $items = array_values(array_filter((array) ($def['fixture']['items'] ?? []), 'is_array'));
                $total = count($items);
            } else {
                // 没绑数据源：S2 模板用 props.items（手填条目）
                $items = null;
            }
            if ($def['detail'] && isset($sec['source']) && is_array($items)) {
                $base = $ctx['vars']['page']['path'] === '' ? '' : $ctx['vars']['page']['path'].'/';
                $prefix = $ctx['depth'] === 0 ? './' : str_repeat('../', $ctx['depth']);
                foreach ($items as &$it) {
                    $it['url'] = preg_match('/^[A-Za-z0-9_-]{1,64}$/', (string) ($it['id'] ?? '')) === 1 ? $prefix.$base.'item/'.$it['id'].'/' : null;
                }
                unset($it);
            }
            $limit = (int) ($sec['source']['limit'] ?? count((array) $items));
            if (isset($sec['source']) && $total > $limit && $limit > 0) {
                $more = ['endpoint' => $ctx['vars']['site']['api_base'].'/items', 'page' => $page['key'], 'section' => $id, 'next' => 2];
            }
        }
        $vars = $ctx['vars'] + [
            'props' => $props,
            'section' => ['id' => $id, 'type' => $sec['type'], 'variant' => $variant, 'anchor' => 'sec-'.$id],
            'items' => $items,
            'total' => $total,
            'more' => $more,
        ];

        // 官网模板：一条内容都没有的列表区块不出空标题。只留锚点（菜单里指过来的链接不坏）；编辑时给一句提示，免得找不到这一块。旧主题不变
        if (isset($ctx['theme']['sections'][$sec['type']]) && $this->hasNothingToList($def, $props, $items, $page, $sec)) {
            $hint = $mode === 'publish' ? '' : '<p style="margin:0;padding:18px;text-align:center;border:1px dashed #9aa3af;color:#4b5563;background:#f9fafb;font-size:14px">「'
                .htmlspecialchars((string) (($props['title'] ?? '') ?: ($def['schema']['title'] ?? '这一块')), ENT_QUOTES, 'UTF-8').'」还没有内容，发布后不显示；添加内容后会自动出现</p>';

            return '<div id="sec-'.htmlspecialchars($id, ENT_QUOTES, 'UTF-8').'" class="sec-wrap" data-sec="'.htmlspecialchars((string) $sec['type'], ENT_QUOTES, 'UTF-8').'">'.$hint.'</div>';
        }
        // 官网模板（契约 74）自带的版式；旧主题没有 sections，还用区块自己的
        $html = $this->blade($ctx['theme']['sections'][$sec['type']] ?? $def['variant_files'][$variant], $vars, $strict);
        if (($def['slot'] ?? 'main') !== 'main' || ! empty($opt['no_wrap'])) {
            return $html;
        }

        // 页内锚点（#<id> / page:x#<id>）落在这层；S2 脚本按「main 的第一个子元素或其直接子元素」找横幅，包一层不影响
        return '<div id="sec-'.htmlspecialchars($id, ENT_QUOTES, 'UTF-8').'" class="sec-wrap" data-sec="'.htmlspecialchars((string) $sec['type'], ENT_QUOTES, 'UTF-8').'">'.$html.'</div>';
    }

    /** 列表类区块（参数里有 items）一条都没有，客户也没写介绍、没传组织架构图；这一页除了列表没有别的区块时仍照常显示，不出空白页 */
    private function hasNothingToList(array $def, array $props, ?array $items, array $page, array $sec): bool
    {
        if (! isset($def['schema']['properties']['items'])) {
            return false;
        }
        if (array_filter($def['collection'] && $items !== null ? $items : (array) ($props['items'] ?? [])) !== []) {
            return false;
        }
        foreach (['intro', 'body', 'chart_image', 'contact_text'] as $k) {
            if (trim(strip_tags((string) (is_scalar($props[$k] ?? '') ? ($props[$k] ?? '') : 'x'))) !== '') {
                return false;
            }
        }
        foreach ((array) ($page['sections'] ?? []) as $o) {
            if (($o['visible'] ?? true) && ($o['id'] ?? null) !== ($sec['id'] ?? null) && ! isset($this->sections->get((string) ($o['type'] ?? ''))['schema']['properties']['items'])) {
                return true;
            }
        }

        return false;
    }

    /** 骨架：主题 layout.blade.php（S2：$css $header $content $footer $canonical $head_extra；S1 兜底：$head … $foot） */
    private function wrap(Site $site, array $config, array $ctx, array $page, string $content, array $opt): string
    {
        $vars = $ctx['vars'];
        $strict = ! empty($opt['strict']);
        $publish = $vars['mode'] === 'publish';
        $header = '';
        $footer = '';
        foreach (['header', 'footer'] as $slot) {
            $inst = $config[$slot] ?? null;
            if (is_array($inst) && ($inst['visible'] ?? true) && $this->sections->get($inst['type'] ?? '') !== null) {
                $html = $this->renderSection($site, ['id' => $slot] + $inst, $ctx, $page, $opt + ['no_wrap' => true]);
                $slot === 'header' ? $header = $html : $footer = $html;
            }
        }
        $seo = (array) ($config['seo'] ?? []);
        $pseo = (array) ($page['seo'] ?? []);
        $siteName = $vars['site']['name'];
        $title = $pseo['title'] ?? '';
        if ($title === '') {
            $title = $page['key'] === 'home' && empty($page['detail']) ? (($seo['title'] ?? '') !== '' ? $seo['title'] : $siteName) : $page['title'].' - '.(($seo['title'] ?? '') !== '' ? $seo['title'] : $siteName);
        }
        $desc = ($opt['seo_description'] ?? '') !== '' ? $opt['seo_description'] : (($pseo['description'] ?? '') !== '' ? $pseo['description'] : ($seo['description'] ?? ''));
        $kw = ($pseo['keywords'] ?? '') !== '' ? $pseo['keywords'] : ($seo['keywords'] ?? '');
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $canonical = $publish ? $vars['site']['public_url'].($opt['canonical_path'] ?? ($page['path'] === '' ? '' : $page['path'].'/')) : '';
        $analytics = (array) ($config['analytics'] ?? []);
        // 发布：样式 / 脚本走 _assets 外链（CSP 不放内联脚本）；预览 / 画廊：样式内联（预览地址下没有 _assets）
        $css = '';
        $link = '';
        if ($publish) {
            $link = '<link rel="stylesheet" href="'.$e(($vars['asset'])('site.css')).'">';
        } else {
            $key = sha1(json_encode([$config['theme'] ?? '', $config['brand'] ?? [], $config['custom_css'] ?? '', $this->bundle->usedTypes($config), LibraryCatalog::used($config)]) ?: '');
            $css = $this->cssCache[$key] ??= $this->bundle->build($site, $config)['css'];
        }
        $script = '<script src="'.$e(($vars['asset'])('site.js')).'" defer'
            .($publish && isset($analytics['provider'], $analytics['id']) ? ' data-analytics="'.$e($analytics['provider']).'" data-analytics-id="'.$e($analytics['id']).'"' : '')
            .($publish ? ' data-beacon="1"' : '')
            .'></script>';
        $meta = '<meta name="site-api" content="'.$e($vars['site']['api_base']).'">'
            .'<meta name="site-page" content="'.$e($page['key']).'">'
            .(! $publish ? '<meta name="robots" content="noindex">' : '')
            .($canonical !== '' ? '<meta property="og:url" content="'.$e($canonical).'">' : '');
        // 动效脚本：发布时已并进 site.js；预览没有 site.js，直接内联（内容是平台自己的文件）
        $motion = ! $publish && ! empty($ctx['theme']['motion']) ? '<script>'.AssetBundle::motion().'</script>' : '';
        $headExtra = $meta.$link.($publish ? $script : '').$motion;
        $head = '<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            .'<title>'.$e($title).'</title>'
            .($desc !== '' ? '<meta name="description" content="'.$e($desc).'">' : '')
            .($kw !== '' ? '<meta name="keywords" content="'.$e($kw).'">' : '')
            .($canonical !== '' ? '<link rel="canonical" href="'.$e($canonical).'">' : '')
            .'<meta property="og:title" content="'.$e($title).'">'
            .$headExtra
            .($css !== '' ? '<style>'.$css.'</style>' : '');
        $layout = $ctx['theme']['layout'] ?? null;
        $fallback = ! is_string($layout) || ! is_file($layout);
        if ($fallback) {
            $layout = resource_path('views/site/fallback-layout.blade.php');
        }
        $pageVars = $vars['page'];
        if (($pseo['title'] ?? '') === '' && ! empty($page['detail'])) {
            $pageVars['seo'] = ['title' => $title, 'description' => $desc] + $pseo;
        }
        $html = $this->blade($layout, ['page' => $pageVars] + $vars + [
            'head' => $head, 'foot' => '', 'header' => $header, 'content' => $content, 'footer' => $footer,
            'css' => $css, 'canonical' => $canonical, 'head_extra' => $fallback ? $head : $headExtra, // 兜底骨架只认 $head_extra（S2 的原样输出白名单）
        ], $strict);

        return $publish ? $this->externalizeScripts($html, $vars['h']->prefix()) : $html;
    }

    /**
     * 发布模式：模板里的内联 <script>（S2 主题的公共交互脚本）抽成 _assets/inline-<哈希>.js 外链，
     * 这样线上 CSP 可以是 script-src 'self'。内容来自平台审核过的模板（区块参数一律 {{ }} 转义进不来）。
     */
    private function externalizeScripts(string $html, string $prefix): string
    {
        return (string) preg_replace_callback('#<script(\s[^>]*)?>(.*?)</script>#is', function (array $m) use ($prefix): string {
            $attrs = (string) ($m[1] ?? '');
            if (preg_match('/\bsrc\s*=/i', $attrs) === 1) {
                return $m[0];
            }
            if (preg_match('/\btype\s*=\s*["\']?application\/(ld\+)?json/i', $attrs) === 1) {
                return $m[0];   // 结构化数据不执行
            }
            $code = trim($m[2]);
            if ($code === '') {
                return '';
            }
            $name = 'inline-'.substr(sha1($code), 0, 12).'.js';
            $this->scripts[$name] = $code;

            return '<script src="'.htmlspecialchars($prefix.'_assets/'.$name, ENT_QUOTES, 'UTF-8').'"></script>';
        }, $html);
    }

    private function blade(string $file, array $vars, bool $strict): string
    {
        try {
            return view()->file($file, $vars)->render();
        } catch (Throwable $e) {
            Log::warning('site.render.blade_failed', ['file' => basename(dirname($file, 2)).'/'.basename($file), 'error' => mb_substr($e->getMessage(), 0, 300)]);
            if ($strict) {
                throw new SiteException(422, 'SITE_RENDER_FAILED', '页面生成失败（'.basename(dirname($file, 2)).'/'.basename($file, '.blade.php').'）');
            }

            return '<!-- render failed: '.htmlspecialchars(basename($file), ENT_QUOTES).' -->';
        }
    }

    /** @return array<int, SiteAsset> */
    private function assetsOf(Site $site): array
    {
        if (! isset($this->assets[$site->id])) {
            $this->assets[$site->id] = SiteAsset::query()->where('site_id', $site->id)->get()->keyBy('id')->all();
        }

        return $this->assets[$site->id];
    }

    public function forgetAssets(int $siteId): void
    {
        unset($this->assets[$siteId]);
    }
}
