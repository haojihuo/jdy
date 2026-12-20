<?php

namespace App\SiteAi\Draft;

use App\SiteAi\Catalog\SectionCatalog;

/**
 * 行业默认组合（resources/industry/*.json）+ 用它拼出整站配置。
 *
 * 两个用处：① 给模型当起点（「按这个骨架写，可以调」）；② 模型失败 / 输出修不好时直接用它（退回行业默认组合 + 模板文案）。
 * 模板文案里的 {company} {city} {phone} {business} {business_short} 用客户填的信息替换（替换前先转义，富文本里不会混进标签）。
 */
class IndustryLibrary
{
    /** 栏目键 → 页面键、导航标题、页面区块 */
    public const COLUMNS = [
        'services' => ['page' => 'services', 'title' => '业务范围', 'label' => '业务范围'],
        'cases' => ['page' => 'cases', 'title' => '经典案例', 'label' => '经典案例'],
        'disclosure' => ['page' => 'disclosure', 'title' => '项目公示', 'label' => '项目公示'],
        'news' => ['page' => 'news', 'title' => '资讯中心', 'label' => '资讯中心'],
        'about' => ['page' => 'about', 'title' => '关于我们', 'label' => '关于我们'],
        'qualification' => ['page' => 'qualification', 'title' => '资质荣誉', 'label' => '资质实力'],
        'jobs' => ['page' => 'jobs', 'title' => '人才招聘', 'label' => '招聘'],
        'downloads' => ['page' => 'downloads', 'title' => '法规下载', 'label' => '法规下载'],
        'contact' => ['page' => 'contact', 'title' => '联系我们', 'label' => '联系我们'],
    ];

    /** 首页区块 → 依赖哪个栏目（栏目没勾就不放这个区块） */
    private const NEEDS = ['case_wall' => 'cases', 'disclosure' => 'disclosure', 'news_list' => 'news', 'certificates' => 'qualification', 'jobs' => 'jobs', 'downloads' => 'downloads'];

    /** @var array<string, array<string, mixed>>|null */
    private ?array $all = null;

    public function __construct(private readonly SectionCatalog $catalog, private readonly ?string $dir = null) {}

    /** @return array<string, array<string, mixed>> */
    public function all(): array
    {
        if ($this->all !== null) {
            return $this->all;
        }
        $dir = $this->dir ?? resource_path('industry');
        $out = [];
        foreach (glob(rtrim($dir, '/').'/*.json') ?: [] as $f) {
            $j = json_decode((string) file_get_contents($f), true);
            if (is_array($j) && isset($j['key'], $j['copy'], $j['plans'])) {
                $out[(string) $j['key']] = $j;
            }
        }
        // general 排最后（兜底）
        uksort($out, fn ($a, $b) => ($a === 'general') <=> ($b === 'general') ?: strcmp($a, $b));

        return $this->all = $out;
    }

    /** 给向导下拉用：键、名称、默认勾选的栏目 @return list<array<string, mixed>> */
    public function options(): array
    {
        $out = [];
        foreach ($this->all() as $k => $j) {
            $out[] = ['key' => $k, 'name' => (string) $j['name'], 'default_columns' => array_values((array) ($j['default_columns'] ?? [])), 'style' => (string) ($j['style'] ?? '')];
        }

        return $out;
    }

    /** 行业键或中文说法 → 行业键（认不出 = general） */
    public function resolve(string $industry): string
    {
        $all = $this->all();
        if (isset($all[$industry])) {
            return $industry;
        }
        foreach ($all as $k => $j) {
            foreach ((array) ($j['aliases'] ?? []) as $alias) {
                if ($alias !== '' && str_contains($industry, (string) $alias)) {
                    return $k;
                }
            }
        }

        return isset($all['general']) ? 'general' : (string) array_key_first($all);
    }

    /** @return array<string, mixed> */
    public function get(string $key): array
    {
        return $this->all()[$this->resolve($key)] ?? [];
    }

    /**
     * 用行业默认组合拼一套完整站点配置。
     *
     * @param  array<string, mixed>  $input  DraftInput::toArray()
     * @param  array<string, mixed>  $plan  行业 json 里 plans[i]
     * @param  list<string>|null  $homeOrder  参考网站分析出的首页区块类型顺序（可选：有就按它排）
     * @return array<string, mixed>
     */
    public function build(array $input, int $planIndex, ?array $homeOrder = null): array
    {
        $ind = $this->get((string) ($input['industry'] ?? 'general'));
        $plans = array_values((array) ($ind['plans'] ?? []));
        $plan = $plans[$planIndex % max(1, count($plans))] ?? ['theme' => 'steady-blue', 'home' => [['hero', 'single']]];
        $copy = $this->fill((array) ($ind['copy'] ?? []), $input);
        $columns = $this->columns($input, $ind);
        $assets = (array) ($input['assets'] ?? []);
        $photos = array_values(array_filter(array_map(fn ($a) => ($a['kind'] ?? '') === 'photo' ? (string) $a['url'] : null, $assets)));
        $logo = null;
        foreach ($assets as $a) {
            if (($a['kind'] ?? '') === 'logo') {
                $logo = (string) $a['url'];
            }
        }
        $theme = (string) ($plan['theme'] ?? 'steady-blue');
        $palette = (array) (config('site_ai.themes.'.$theme) ?? []);

        $n = 0;
        $mk = function (string $type, ?string $variant = null) use (&$n, $copy, $photos, $columns): ?array {
            $type = $this->catalog->resolve($type);
            if (! $this->catalog->has($type)) {
                return null;
            }
            if (isset(self::NEEDS[$type]) && ! in_array(self::NEEDS[$type], $columns, true)) {
                return null;
            }
            $def = $this->catalog->get($type);
            $variant = in_array($variant, $def['variants'], true) ? $variant : $def['variants'][0];

            return ['id' => 's'.(++$n), 'type' => $type, 'variant' => $variant, 'visible' => true, 'props' => $this->props($type, $copy, $photos, $columns)];
        };

        $homeSpec = array_map(fn ($x) => [$this->catalog->resolve((string) $x[0]), (string) ($x[1] ?? '')], (array) ($plan['home'] ?? []));
        if ($homeOrder) {
            // 参考网站的区块顺序：它有、我们也认的类型按它的顺序排在前面，其余按方案原顺序接在后面
            $byType = [];
            foreach ($homeSpec as $h) {
                $byType[$h[0]] = $h;
            }
            $ordered = [];
            foreach ($homeOrder as $t) {
                $t = $this->catalog->resolve((string) $t);
                $ordered[$t] = $byType[$t] ?? [$t, ''];
            }
            foreach ($homeSpec as $h) {
                $ordered[$h[0]] ??= $h;
            }
            $homeSpec = array_values($ordered);
        }
        $home = array_values(array_filter(array_map(fn ($h) => $mk($h[0], $h[1] ?: null), $homeSpec)));
        $pages = [['key' => 'home', 'title' => '首页', 'path' => '', 'visible' => true, 'sections' => $home]];
        $nav = [['title' => '首页', 'link' => 'page:home']];
        foreach ($columns as $col) {
            $c = self::COLUMNS[$col] ?? null;
            if ($c === null) {
                continue;
            }
            $sections = match ($col) {
                'services' => [$mk('service_grid', 'side'), $mk('cta')],
                'cases' => [$mk('case_wall', 'grid')],
                'disclosure' => [$mk('disclosure')],
                'news' => [$mk('news_list', 'list')],
                'about' => [$mk('text_image', 'left'), $mk('stats', 'inline'), $mk('timeline', 'vertical')],
                'qualification' => [$mk('certificates', 'gallery')],
                'jobs' => [$mk('jobs')],
                'downloads' => [$mk('downloads')],
                'contact' => [$mk('contact', 'card'), $mk('lead_form', 'split')],
                default => [],
            };
            $pages[] = ['key' => $c['page'], 'title' => $c['title'], 'path' => $c['page'], 'visible' => true, 'sections' => array_values(array_filter($sections))];
            $nav[] = ['title' => $c['title'], 'link' => 'page:'.$c['page']];
        }

        $brand = ['name' => mb_substr((string) $input['company'], 0, 40),
            'primary' => (string) ($palette['primary'] ?? '#1F5FBF'), 'accent' => (string) ($palette['accent'] ?? '#F29B30')];
        if ($logo) {
            $brand['logo'] = $logo;
        }

        return [
            'schema' => 1,
            'theme' => $theme,
            'brand' => $brand,
            'nav' => $nav,
            'info' => array_filter([
                'company' => mb_substr((string) $input['company'], 0, 200),
                'address' => mb_substr((string) (($input['address'] ?? '') ?: ($input['city'] ?? '')), 0, 200),
                'phone' => mb_substr((string) ($input['phone'] ?? ''), 0, 200),
                'email' => mb_substr((string) ($input['email'] ?? ''), 0, 200),
                'copyright' => mb_substr('© '.date('Y').' '.$input['company'], 0, 200),
            ], fn ($v) => $v !== ''),
            'seo' => [
                'title' => mb_substr($input['company'].' - '.($copy['slogan'] ?? ''), 0, 60),
                'keywords' => mb_substr((string) ($copy['seo_keywords'] ?? ''), 0, 100),
                'description' => mb_substr((string) ($copy['seo_description'] ?? ''), 0, 200),
            ],
            'pages' => $pages,
        ];
    }

    /** @return array{name: string, theme: string, summary: string} */
    public function planMeta(string $industry, int $i): array
    {
        $plans = array_values((array) ($this->get($industry)['plans'] ?? []));
        $p = $plans[$i % max(1, count($plans))] ?? [];

        return ['name' => (string) ($p['name'] ?? '方案 '.chr(65 + $i)), 'theme' => (string) ($p['theme'] ?? 'steady-blue'), 'summary' => (string) ($p['summary'] ?? '')];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $ind
     * @return list<string>
     */
    public function columns(array $input, array $ind): array
    {
        $cols = array_values(array_filter((array) ($input['columns'] ?? []), fn ($c) => isset(self::COLUMNS[$c])));
        if ($cols === []) {
            $cols = array_values((array) ($ind['default_columns'] ?? ['services', 'about', 'contact']));
        }
        // 按固定顺序排，联系我们放最后
        $order = array_keys(self::COLUMNS);
        usort($cols, fn ($a, $b) => array_search($a, $order, true) <=> array_search($b, $order, true));

        return array_values(array_unique($cols));
    }

    /**
     * @param  array<string, mixed>  $copy
     * @param  list<string>  $photos
     * @param  list<string>  $columns
     * @return array<string, mixed>
     */
    private function props(string $type, array $copy, array $photos, array $columns): array
    {
        $photo = fn (int $i) => $photos[$i % max(1, count($photos))] ?? null;
        $withImg = fn (array $a, ?string $img, string $key = 'image') => $img ? $a + [$key => $img] : $a;
        $btn = fn (string $text, string $col) => ['text' => $text, 'link' => in_array($col, $columns, true) ? 'page:'.self::COLUMNS[$col]['page'] : 'page:home'];

        $head = fn (string $key, string $fallback) => mb_substr((string) ($copy[$key] ?? $fallback), 0, 40);

        return match ($type) {
            'hero' => ['height' => 560, 'autoplay' => true, 'slides' => array_values(array_map(
                fn ($s, $i) => $withImg(['title' => mb_substr((string) $s['title'], 0, 40), 'subtitle' => mb_substr((string) $s['subtitle'], 0, 120),
                    'button' => $btn('了解更多', 'services')], $photo($i)),
                (array) ($copy['hero'] ?? []), array_keys((array) ($copy['hero'] ?? [])),
            ))],
            'stats' => ['items' => array_values(array_map(fn ($s) => array_filter(['value' => (string) $s['value'], 'unit' => (string) ($s['unit'] ?? ''), 'label' => (string) $s['label'], 'icon' => (string) ($s['icon'] ?? '')], fn ($v) => $v !== ''), (array) ($copy['stats'] ?? [])))],
            'service_grid' => ['title' => $head('services_title', '我们的服务'), 'subtitle' => mb_substr((string) ($copy['services_subtitle'] ?? ''), 0, 60), 'columns' => 4,
                'items' => array_values(array_map(fn ($s) => array_filter(['icon' => (string) ($s['icon'] ?? ''), 'name' => mb_substr((string) $s['name'], 0, 20), 'desc' => mb_substr((string) $s['desc'], 0, 120)], fn ($v) => $v !== ''), (array) ($copy['services'] ?? [])))],
            'text_image' => $withImg(['title' => $head('about_title', '关于我们'), 'body' => mb_substr((string) ($copy['about'] ?? ''), 0, 3000),
                'button' => $btn('了解我们', 'about')], $photo(0)),
            'case_wall' => ['title' => $head('cases_title', '案例'), 'limit' => 6, 'show_logo' => false],
            'partners' => ['title' => $head('partners_title', '合作伙伴'), 'per_row' => 6, 'grayscale' => true],
            'news_list' => ['title' => $head('news_title', '新闻动态'), 'limit' => 6, 'show_date' => true],
            'disclosure' => ['title' => $head('disclosure_title', '项目公示'), 'limit' => 10, 'paginate' => true,
                'columns' => array_map(fn ($k) => ['key' => $k], ['name', 'client', 'category', 'date', 'report_no'])],
            'certificates' => ['title' => $head('certificates_title', '资质荣誉'), 'limit' => 8, 'zoom' => true],
            'team' => ['title' => '专业团队', 'per_row' => 4],
            'timeline' => ['title' => '发展历程', 'items' => array_values(array_map(fn ($t) => ['year' => mb_substr((string) $t['year'], 0, 10), 'title' => mb_substr((string) $t['event'], 0, 40)], (array) ($copy['timeline'] ?? [])))],
            'jobs' => ['title' => '人才招聘', 'limit' => 10],
            'downloads' => ['title' => '法规下载', 'limit' => 20],
            'lead_form' => ['title' => $head('lead_title', '在线留言'), 'intro' => mb_substr((string) ($copy['lead_subtitle'] ?? ''), 0, 200),
                'fields' => [['key' => 'name', 'required' => true], ['key' => 'phone', 'required' => true], ['key' => 'company'], ['key' => 'need']],
                'submit_text' => '提交', 'success_text' => '提交成功，我们会尽快与您联系'],
            'contact' => array_filter(['title' => '联系我们', 'address' => mb_substr((string) ($copy['_address'] ?? ''), 0, 100), 'phone' => mb_substr((string) ($copy['_phone'] ?? ''), 0, 30), 'email' => filter_var($copy['_email'] ?? '', FILTER_VALIDATE_EMAIL) ? (string) $copy['_email'] : ''], fn ($v) => $v !== ''),
            'cta' => ['title' => mb_substr((string) ($copy['cta_title'] ?? '联系我们'), 0, 40), 'subtitle' => mb_substr((string) ($copy['cta_subtitle'] ?? ''), 0, 120), 'button' => $btn('立即咨询', 'contact')],
            default => [],
        };
    }

    /**
     * 模板文案替换占位符。
     *
     * @param  array<string, mixed>  $copy
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function fill(array $copy, array $input): array
    {
        $business = trim((string) ($input['business'] ?? ''));
        $plain = [
            '{company}' => (string) $input['company'],
            '{city}' => (string) ($input['city'] ?: '本地'),
            '{phone}' => (string) ($input['phone'] ?: '见联系我们'),
            '{business}' => $business !== '' ? $business : '我们专注于本行业，为客户提供专业服务。',
            '{business_short}' => $business !== '' ? mb_substr($business, 0, 60).(mb_strlen($business) > 60 ? '…' : '').'。' : '',
        ];
        $html = array_map(fn ($v) => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $plain);
        $walk = function ($v, string $key) use (&$walk, $plain, $html) {
            if (is_array($v)) {
                $o = [];
                foreach ($v as $k => $x) {
                    $o[$k] = $walk($x, is_string($k) ? $k : $key);
                }

                return $o;
            }

            return is_string($v) ? strtr($v, $key === 'about' ? $html : $plain) : $v;
        };
        $out = $walk($copy, '');
        $out['_address'] = (string) (($input['address'] ?? '') ?: ($input['city'] ?? ''));
        $out['_phone'] = (string) ($input['phone'] ?? '');
        $out['_email'] = (string) ($input['email'] ?? '');

        return $out;
    }
}
