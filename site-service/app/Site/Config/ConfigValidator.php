<?php

namespace App\Site\Config;

use App\Site\Catalog\SectionRegistry;
use App\Site\Catalog\ThemeRegistry;
use App\Site\Support\SiteException;

/**
 * 站点配置校验器（H7 保存即校验；S1-接口 §2）。企业端保存、AI 起稿输出（S4）、平台代客调整、发布前检查都走这一个。
 *
 *   $clean = $validator->validate($config, ['publish' => false, 'operator' => false, 'asset' => fn (int $id): bool => …]);
 *
 * 选项：
 *   strict_links  true = 链到不存在页面（dead_link）算错误；默认只告警，用 deadLinks() 取告警
 *   publish   true = 发布口径（ICP 必填、有留言区块就必须绑定留言表单）
 *   operator  true = 平台 / 服务商身份（可以写 custom_css）
 *   keep_css  企业端保存时原来的 custom_css（企业端可以原样带回，不能改）
 *   asset     callable(int $assetId): bool —— asset:<id> 是不是本站的素材；不给就不查
 * 失败抛 SiteException 422 SITE_INVALID（data.errors 全部错误）；成功返回清洗过、pages 已转成数组的配置。
 */
final class ConfigValidator
{
    public const TOP_KEYS = ['schema', 'theme', 'brand', 'nav', 'header', 'footer', 'info', 'seo', 'analytics', 'lead_form', 'pages', 'custom_css'];

    public const RESERVED_PATHS = ['_assets', '_media', 'site-api', 'site-preview', 'item', 'p', 'index', 'static'];

    public const LEAD_FIELDS = ['name', 'phone', 'company', 'email', 'need', 'message', 'address', 'source'];

    public const FILTER_OPS = ['eq', 'ne', 'in', 'contains', 'gt', 'gte', 'lt', 'lte', 'empty', 'not_empty'];

    public function __construct(
        private readonly SectionRegistry $sections,
        private readonly ThemeRegistry $themes,
    ) {}

    /**
     * @param  array<string, mixed>  $config
     * @param  array{publish?: bool, operator?: bool, keep_css?: string|null, asset?: callable|null}  $opt
     * @return array<string, mixed>
     */
    public function validate(array $config, array $opt = []): array
    {
        $errors = [];
        $clean = $this->check($config, $opt, $errors);
        if ($errors !== []) {
            throw SiteException::invalid($errors);
        }

        return $clean;
    }

    /**
     * 只返回错误（不抛）：发布前检查、/site/validate 用。
     *
     * @return list<array{path: string, code: string, message: string}>
     */
    public function errors(array $config, array $opt = []): array
    {
        $errors = [];
        $this->check($config, $opt, $errors);

        return $errors;
    }

    /** @param  list<array{path: string, code: string, message: string}>  $errors */
    private function check(array $config, array $opt, array &$errors): array
    {
        $publish = (bool) ($opt['publish'] ?? false);
        $operator = (bool) ($opt['operator'] ?? false);
        $assetCheck = $opt['asset'] ?? null;
        $schemaValidator = new SchemaValidator(static function (string $format, string $value) use ($assetCheck): ?string {
            if ($format === 'image' && $assetCheck !== null && str_starts_with($value, 'asset:') && ! $assetCheck((int) substr($value, 6))) {
                return '图片素材不存在或不属于本站';
            }

            return null;
        });

        $size = strlen((string) json_encode($config, JSON_UNESCAPED_UNICODE));
        if ($size > (int) config('site.max_config_bytes', 524288)) {
            $errors[] = SchemaValidator::err('', 'too_large', '站点配置太大');

            return [];
        }
        foreach (array_keys($config) as $k) {
            if (! in_array($k, self::TOP_KEYS, true)) {
                $errors[] = SchemaValidator::err((string) $k, 'unknown_key', '不认识的配置项');
            }
        }
        $out = ['schema' => 1];

        // theme
        $theme = is_string($config['theme'] ?? null) ? $config['theme'] : '';
        $themeDef = $this->themes->get($theme);
        if ($themeDef === null || $themeDef['status'] === 'offline') {
            $errors[] = SchemaValidator::err('theme', 'bad_theme', '主题不存在或已下架');
        }
        $out['theme'] = $theme;

        // brand
        $out['brand'] = $schemaValidator->validate([
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'maxLength' => 40],
                'logo' => ['type' => 'string', 'format' => 'image'],
                'primary' => ['type' => 'string', 'format' => 'color'],
                'accent' => ['type' => 'string', 'format' => 'color'],
                'font' => ['type' => 'string', 'maxLength' => 32],
            ],
        ], $config['brand'] ?? [], 'brand', $errors) ?? [];
        if (isset($out['brand']['font']) && $out['brand']['font'] !== '' && $themeDef !== null) {
            $fonts = (array) ($themeDef['customizable']['font']['enum'] ?? []);
            if (! in_array($out['brand']['font'], $fonts, true)) {
                $errors[] = SchemaValidator::err('brand.font', 'not_in_enum', '这个主题没有这种字体');
            }
        }

        // nav
        $linkItem = fn (bool $children) => [
            'type' => 'object',
            'properties' => array_filter([
                'title' => ['type' => 'string', 'maxLength' => 12, 'minLength' => 1],
                'link' => ['type' => 'string', 'format' => 'link'],
                'children' => $children ? ['type' => 'array', 'maxItems' => 12, 'items' => null] : null,
            ]),
            'required' => ['title', 'link'],
        ];
        $navSchema = ['type' => 'array', 'maxItems' => 12, 'items' => $linkItem(true)];
        $navSchema['items']['properties']['children']['items'] = $linkItem(false);
        $out['nav'] = $schemaValidator->validate($navSchema, $config['nav'] ?? [], 'nav', $errors) ?? [];

        // header / footer（站点级区块）
        foreach (['header' => 'header', 'footer' => 'footer'] as $slot => $fixedType) {
            if (! isset($config[$slot]) || $config[$slot] === null || $config[$slot] === []) {
                continue;
            }
            $inst = $this->sectionInstance($config[$slot], $slot, $errors, $schemaValidator, true, $fixedType);
            if ($inst !== null) {
                $out[$slot] = $inst;
            }
        }

        // info
        $str = fn (int $max) => ['type' => 'string', 'maxLength' => $max];
        $out['info'] = $schemaValidator->validate([
            'type' => 'object',
            'properties' => [
                'company' => $str(100), 'address' => $str(200), 'phone' => $str(60), 'email' => $str(100), 'icp' => $str(60),
                'police' => $str(80), 'wechat_qr' => ['type' => 'string', 'format' => 'image'], 'hours' => $str(60), 'copyright' => $str(120),
                'lat' => ['type' => 'number', 'minimum' => -90, 'maximum' => 90], 'lng' => ['type' => 'number', 'minimum' => -180, 'maximum' => 180],
            ],
        ], $config['info'] ?? [], 'info', $errors) ?? [];
        if ($publish && trim((string) ($out['info']['icp'] ?? '')) === '') {
            $errors[] = SchemaValidator::err('info.icp', 'required', 'ICP 备案号必填（页脚要显示）');
        }

        // seo
        $out['seo'] = $schemaValidator->validate([
            'type' => 'object',
            'properties' => ['title' => $str(60), 'keywords' => $str(100), 'description' => $str(200)],
        ], $config['seo'] ?? [], 'seo', $errors) ?? [];

        // analytics（只认白名单服务商 + id；不收任何脚本文本）
        if (isset($config['analytics']) && $config['analytics'] !== null && $config['analytics'] !== []) {
            $a = $schemaValidator->validate([
                'type' => 'object',
                'properties' => [
                    'provider' => ['type' => 'string', 'enum' => ['baidu', '51la']],
                    'id' => ['type' => 'string', 'maxLength' => 64, 'pattern' => '^[A-Za-z0-9_-]{4,64}$'],
                ],
                'required' => ['provider', 'id'],
            ], $config['analytics'], 'analytics', $errors);
            if (is_array($a)) {
                $out['analytics'] = $a;
            }
        }

        // lead_form
        if (isset($config['lead_form']) && $config['lead_form'] !== null && $config['lead_form'] !== []) {
            $mapProps = [];
            foreach (self::LEAD_FIELDS as $f) {
                $mapProps[$f] = ['type' => 'string', 'maxLength' => 128, 'pattern' => '^[A-Za-z0-9_\-]{1,128}$'];
            }
            $lf = $schemaValidator->validate([
                'type' => 'object',
                'properties' => [
                    'system_id' => ['type' => 'integer', 'minimum' => 1],
                    'column_id' => ['type' => 'integer', 'minimum' => 1],
                    'map' => ['type' => 'object', 'properties' => $mapProps],
                    'daily_limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000],
                    'source_value' => ['type' => 'string', 'maxLength' => 20],
                ],
                'required' => ['system_id', 'column_id', 'map'],
            ], $config['lead_form'], 'lead_form', $errors);
            if (is_array($lf)) {
                $out['lead_form'] = $lf;
            }
        }

        // custom_css（只有平台 / 服务商能写，H10 / 27 §1 ②）
        $css = is_string($config['custom_css'] ?? null) ? $config['custom_css'] : '';
        if (! $operator && ! array_key_exists('custom_css', $config)) {
            // 企业端整存时没带这一段 = 不动它（平台 / 服务商写的样式保留）
            $css = (string) ($opt['keep_css'] ?? '');
        }
        if (! $operator && $css === '' && (string) ($opt['keep_css'] ?? '') !== '') {
            $errors[] = SchemaValidator::err('custom_css', 'operator_only', '站点专属样式只能由平台或代建服务商修改');
        }
        if ($css !== '') {
            $keep = (string) ($opt['keep_css'] ?? '');
            if (! $operator && $css !== $keep) {
                $errors[] = SchemaValidator::err('custom_css', 'operator_only', '站点专属样式只能由平台或代建服务商修改');
            } elseif (($problem = self::cssProblem($css)) !== null) {
                $errors[] = SchemaValidator::err('custom_css', 'bad_css', $problem);
            } else {
                $out['custom_css'] = $css;
            }
        }

        // pages
        $pages = $config['pages'] ?? null;
        if (is_array($pages) && $pages !== [] && ! array_is_list($pages)) {
            $list = [];
            foreach ($pages as $k => $p) {
                $list[] = is_array($p) ? ['key' => $p['key'] ?? $k] + $p : $p;
            }
            $pages = $list;
        }
        if (! is_array($pages) || $pages === []) {
            $errors[] = SchemaValidator::err('pages', 'required', '至少要有首页');
            $pages = [];
        }
        if (count($pages) > (int) config('site.max_pages', 50)) {
            $errors[] = SchemaValidator::err('pages', 'too_many', '页面太多');
            $pages = [];
        }
        $out['pages'] = [];
        $keys = [];
        $paths = [];
        $sectionIds = [];
        $hasLead = false;
        foreach ($pages as $i => $p) {
            $pp = "pages[$i]";
            if (! is_array($p)) {
                $errors[] = SchemaValidator::err($pp, 'not_object', '页面应为对象');

                continue;
            }
            foreach (array_keys($p) as $k) {
                if (! in_array($k, ['key', 'title', 'path', 'visible', 'seo', 'sections', 'template', 'banner'], true)) {
                    $errors[] = SchemaValidator::err("$pp.$k", 'unknown_key', '不认识的页面属性');
                }
            }
            $key = is_string($p['key'] ?? null) ? $p['key'] : '';
            if (preg_match(Formats::PAGE_KEY, $key) !== 1) {
                $errors[] = SchemaValidator::err("$pp.key", 'bad_key', '页面标识只能是小写字母开头的字母数字和 -（≤32 位）');

                continue;
            }
            if (isset($keys[$key])) {
                $errors[] = SchemaValidator::err("$pp.key", 'duplicate', '页面标识重复');

                continue;
            }
            $keys[$key] = true;
            $path = $key === 'home' ? '' : (is_string($p['path'] ?? null) && $p['path'] !== '' ? $p['path'] : $key);
            if ($key !== 'home' && (preg_match('/^[a-z0-9][a-z0-9-]{0,47}$/', $path) !== 1 || in_array($path, self::RESERVED_PATHS, true))) {
                $errors[] = SchemaValidator::err("$pp.path", 'bad_path', '页面地址只能是小写字母数字和 -，且不能用保留词');
            } elseif (isset($paths[$path])) {
                $errors[] = SchemaValidator::err("$pp.path", 'duplicate', '页面地址重复');
            }
            $paths[$path] = true;
            $title = Formats::stripControl(trim((string) ($p['title'] ?? '')));
            if ($title === '' || mb_strlen($title) > 30) {
                $errors[] = SchemaValidator::err("$pp.title", $title === '' ? 'required' : 'too_long', '页面标题必填，最多 30 个字');
            }
            $seo = $schemaValidator->validate([
                'type' => 'object',
                'properties' => ['title' => $str(60), 'keywords' => $str(100), 'description' => $str(200)],
            ], $p['seo'] ?? [], "$pp.seo", $errors) ?? [];
            // 子页面页头横幅（S2 site-pages::_banner）
            $banner = $schemaValidator->validate([
                'type' => 'object',
                'properties' => ['subtitle' => $str(80), 'image' => ['type' => 'string', 'format' => 'image']],
            ], $p['banner'] ?? [], "$pp.banner", $errors) ?? [];
            $template = (string) ($p['template'] ?? 'single');
            if (! in_array($template, ['single', 'list'], true)) {
                $errors[] = SchemaValidator::err("$pp.template", 'not_in_enum', '页面模板只能是 single / list');
            }
            $secs = $p['sections'] ?? [];
            if (! is_array($secs) || ($secs !== [] && ! array_is_list($secs))) {
                $errors[] = SchemaValidator::err("$pp.sections", 'not_array', '区块应为列表');
                $secs = [];
            }
            if (count($secs) > (int) config('site.max_sections_per_page', 40)) {
                $errors[] = SchemaValidator::err("$pp.sections", 'too_many', '一页最多 '.(int) config('site.max_sections_per_page', 40).' 个区块');
                $secs = [];
            }
            $cleanSecs = [];
            foreach ($secs as $j => $s) {
                $inst = $this->sectionInstance($s, "$pp.sections[$j]", $errors, $schemaValidator, false, null);
                if ($inst === null) {
                    continue;
                }
                if (isset($sectionIds[$inst['id']])) {
                    $errors[] = SchemaValidator::err("$pp.sections[$j].id", 'duplicate', '区块编号站内重复');

                    continue;
                }
                $sectionIds[$inst['id']] = true;
                if ($inst['type'] === 'lead_form' && $inst['visible']) {
                    $hasLead = true;
                }
                $cleanSecs[] = $inst;
            }
            $out['pages'][] = [
                'key' => $key,
                'title' => $title,
                'path' => $path,
                'template' => $template,
                'visible' => ! array_key_exists('visible', $p) || (bool) $p['visible'],
                'seo' => $seo,
                'banner' => $banner,
                'sections' => $cleanSecs,
            ];
        }
        if ($pages !== [] && ! isset($keys['home'])) {
            $errors[] = SchemaValidator::err('pages', 'home_required', '必须有首页（key = home）');
        }

        // 站内链接指向不存在的页面：默认只告警（deadLinks()，编辑器 / 发布前检查提示），不阻断整站保存；
        // strict_links = true 时才算错误（E09 P1-1：新加区块的示例链接不该让整站存不上）
        if ((bool) ($opt['strict_links'] ?? false)) {
            $this->checkLinks($out, $keys, $errors);
        }

        if ($publish && $hasLead && ! isset($out['lead_form'])) {
            $errors[] = SchemaValidator::err('lead_form', 'required', '页面里有留言区块，发布前要先绑定留言写入的表单');
        }

        return $out;
    }

    /**
     * 一个区块实例。站点级（header / footer）不带 id / source。
     *
     * @param  list<array{path: string, code: string, message: string}>  $errors
     */
    private function sectionInstance(mixed $s, string $path, array &$errors, SchemaValidator $sv, bool $siteLevel, ?string $fixedType): ?array
    {
        if (! is_array($s) || ($s !== [] && array_is_list($s))) {
            $errors[] = SchemaValidator::err($path, 'not_object', '区块应为对象');

            return null;
        }
        $allowed = $siteLevel ? ['type', 'variant', 'props', 'visible'] : ['id', 'type', 'variant', 'props', 'visible', 'source'];
        foreach (array_keys($s) as $k) {
            if (! in_array($k, $allowed, true)) {
                $errors[] = SchemaValidator::err("$path.$k", 'unknown_key', '不认识的区块属性');
            }
        }
        $type = is_string($s['type'] ?? null) ? $s['type'] : '';
        $def = $this->sections->get($type);
        if ($def === null || $def['meta']['status'] === 'offline') {
            $errors[] = SchemaValidator::err("$path.type", 'unknown_section', '不认识的区块类型：'.mb_substr($type, 0, 40));

            return null;
        }
        if ($fixedType !== null && ($def['slot'] ?? '') !== $fixedType) {
            $errors[] = SchemaValidator::err("$path.type", 'bad_type', $fixedType === 'header' ? '这里只能放导航栏区块' : '这里只能放页脚区块');

            return null;
        }
        if (! $siteLevel && $def['site_level']) {
            $errors[] = SchemaValidator::err("$path.type", 'site_level', '导航栏、页脚是站点级区块，不能放进页面');

            return null;
        }
        $variant = is_string($s['variant'] ?? null) && $s['variant'] !== '' ? $s['variant'] : $def['variants'][0];
        if (! in_array($variant, $def['variants'], true)) {
            $errors[] = SchemaValidator::err("$path.variant", 'bad_variant', '这个区块没有这种样式');

            return null;
        }
        $props = $sv->validate($def['schema'], $s['props'] ?? [], "$path.props", $errors);
        $out = [];
        if (! $siteLevel) {
            $id = is_string($s['id'] ?? null) ? $s['id'] : '';
            if (preg_match(Formats::SECTION_ID, $id) !== 1) {
                $errors[] = SchemaValidator::err("$path.id", 'bad_id', '区块编号只能是小写字母数字、_ 和 -（≤24 位）');

                return null;
            }
            $out['id'] = $id;
        }
        $out += ['type' => $type, 'variant' => $variant, 'visible' => ! array_key_exists('visible', $s) || (bool) $s['visible'], 'props' => $props ?? []];
        if (! $siteLevel && isset($s['source']) && $s['source'] !== null && $s['source'] !== []) {
            if (! $def['collection']) {
                $errors[] = SchemaValidator::err("$path.source", 'no_source', '这个区块不能从表单取数据');
            } else {
                $src = $this->source($s['source'], $def, "$path.source", $errors);
                if ($src !== null) {
                    $out['source'] = $src;
                }
            }
        }

        return $out;
    }

    /** @param  list<array{path: string, code: string, message: string}>  $errors */
    private function source(mixed $src, array $def, string $path, array &$errors): ?array
    {
        if (! is_array($src) || array_is_list($src)) {
            $errors[] = SchemaValidator::err($path, 'not_object', '数据来源应为对象');

            return null;
        }
        $n = count($errors);
        foreach (array_keys($src) as $k) {
            if (! in_array($k, ['system_id', 'column_id', 'filter', 'sort', 'limit', 'map'], true)) {
                $errors[] = SchemaValidator::err("$path.$k", 'unknown_key', '不认识的数据来源属性');
            }
        }
        $sys = $src['system_id'] ?? null;
        $col = $src['column_id'] ?? null;
        if (! is_int($sys) || $sys <= 0 || ! is_int($col) || $col <= 0) {
            $errors[] = SchemaValidator::err($path, 'bad_source', '要选一个表单（系统 + 栏目）');
        }
        $filters = [];
        $rawFilters = $src['filter'] ?? [];
        if (! is_array($rawFilters) || ($rawFilters !== [] && ! array_is_list($rawFilters)) || count($rawFilters) > 5) {
            $errors[] = SchemaValidator::err("$path.filter", 'bad_filter', '筛选条件最多 5 条');
            $rawFilters = [];
        }
        foreach ($rawFilters as $i => $f) {
            $field = is_array($f) ? ($f['field'] ?? null) : null;
            $op = is_array($f) ? ($f['op'] ?? null) : null;
            $value = is_array($f) ? ($f['value'] ?? null) : null;
            $okValue = $value === null || is_scalar($value) || (is_array($value) && array_is_list($value) && count($value) <= 20 && array_filter($value, fn ($x) => ! is_scalar($x)) === []);
            if (! is_string($field) || preg_match(Formats::FIELD_ID, $field) !== 1 || ! in_array($op, self::FILTER_OPS, true) || ! $okValue
                || (is_string($value) && mb_strlen($value) > 200) || array_diff(array_keys($f), ['field', 'op', 'value']) !== []) {
                $errors[] = SchemaValidator::err("$path.filter[$i]", 'bad_filter', '筛选条件不对');

                continue;
            }
            $filters[] = ['field' => $field, 'op' => $op] + ($value === null ? [] : ['value' => is_string($value) ? Formats::stripControl($value) : $value]);
        }
        $sort = null;
        if (isset($src['sort']) && $src['sort'] !== null) {
            $sf = is_array($src['sort']) ? ($src['sort']['field'] ?? null) : null;
            $so = is_array($src['sort']) ? ($src['sort']['order'] ?? 'desc') : null;
            if (! is_string($sf) || preg_match(Formats::FIELD_ID, $sf) !== 1 || ! in_array($so, ['asc', 'desc'], true)) {
                $errors[] = SchemaValidator::err("$path.sort", 'bad_sort', '排序不对');
            } else {
                $sort = ['field' => $sf, 'order' => $so];
            }
        }
        $limit = $src['limit'] ?? 6;
        if (! is_int($limit) || $limit < 1 || $limit > 50) {
            $errors[] = SchemaValidator::err("$path.limit", 'bad_limit', '条数 1–50');
            $limit = 6;
        }
        $map = [];
        $rawMap = $src['map'] ?? [];
        if (! is_array($rawMap) || ($rawMap !== [] && array_is_list($rawMap))) {
            $errors[] = SchemaValidator::err("$path.map", 'bad_map', '字段对应关系应为对象');
            $rawMap = [];
        }
        foreach ($rawMap as $slot => $field) {
            if (! isset($def['slots'][$slot])) {
                $errors[] = SchemaValidator::err("$path.map.$slot", 'unknown_slot', '这个区块没有这个显示项');

                continue;
            }
            if (! is_string($field) || preg_match(Formats::FIELD_ID, $field) !== 1) {
                $errors[] = SchemaValidator::err("$path.map.$slot", 'bad_field', '字段不对');

                continue;
            }
            $map[$slot] = $field;
        }
        if (count($errors) > $n) {
            return null;
        }

        return array_filter(['system_id' => $sys, 'column_id' => $col, 'filter' => $filters, 'sort' => $sort, 'limit' => $limit, 'map' => $map], static fn ($v) => $v !== null);
    }

    /**
     * 告警：链到不存在页面的站内链接（不阻断保存 / 发布；渲染时这类链接出 #）。
     * $only 给了就只看指向这些页面键的链接（删页面时用）。
     *
     * @param  array<string, mixed>  $config
     * @param  list<string>|null  $only
     * @return list<array{path: string, code: string, message: string}>
     */
    public function deadLinks(array $config, ?array $only = null): array
    {
        $keys = [];
        $pages = is_array($config['pages'] ?? null) ? $config['pages'] : [];
        foreach ($pages as $k => $p) {
            $key = is_array($p) && is_string($p['key'] ?? null) ? $p['key'] : (is_string($k) ? $k : null);
            if ($key !== null) {
                $keys[$key] = true;
            }
        }
        $norm = ['pages' => []];
        foreach (['nav', 'header', 'footer'] as $k) {
            if (isset($config[$k])) {
                $norm[$k] = $config[$k];
            }
        }
        foreach (array_values($pages) as $p) {
            $norm['pages'][] = ['sections' => is_array($p) && is_array($p['sections'] ?? null) ? $p['sections'] : []];
        }
        $found = [];
        $this->checkLinks($norm, $keys, $found);
        if ($only !== null) {
            $found = array_values(array_filter($found, static function (array $e) use ($only): bool {
                foreach ($only as $k) {
                    if (str_ends_with($e['message'], '：'.$k)) {
                        return true;
                    }
                }

                return false;
            }));
        }

        return $found;
    }

    /**
     * page:<key> 必须指向存在的页面（导航、站点级区块、页面区块、富文本里的都算）。
     *
     * @param  array<string, true>  $keys
     * @param  list<array{path: string, code: string, message: string}>  $errors
     */
    private function checkLinks(array $config, array $keys, array &$errors): void
    {
        if ($keys === []) {
            return;
        }
        $walk = function (mixed $v, string $path) use (&$walk, $keys, &$errors): void {
            if (is_array($v)) {
                foreach ($v as $k => $x) {
                    $walk($x, $path === '' ? (string) $k : (is_int($k) ? "{$path}[$k]" : "$path.$k"));
                }

                return;
            }
            if (! is_string($v) || ! str_contains($v, 'page:')) {
                return;
            }
            if (preg_match_all('/page:([a-z][a-z0-9-]{0,31})/', $v, $m) > 0) {
                foreach ($m[1] as $key) {
                    if (! isset($keys[$key])) {
                        $errors[] = SchemaValidator::err($path, 'dead_link', '链接指向的页面不存在：'.$key);
                    }
                }
            }
        };
        foreach (['nav', 'header', 'footer'] as $k) {
            if (isset($config[$k])) {
                $walk($config[$k], $k);
            }
        }
        foreach ($config['pages'] as $i => $p) {
            $walk($p['sections'], "pages[$i].sections");
        }
    }

    /** custom_css 的危险写法（H7：客户不能放脚本） */
    public static function cssProblem(string $css): ?string
    {
        if (strlen($css) > 20480) {
            return '站点专属样式最多 20KB';
        }
        $low = strtolower((string) preg_replace('/\/\*.*?\*\//s', '', $css));
        $low = (string) preg_replace('/\\\\[0-9a-f]{1,6}\s?/i', '?', $low);   // CSS 转义一律当可疑字符
        foreach (['@import', 'expression(', '</style', '<script', 'javascript:', 'behavior:', '-moz-binding', '@charset', 'vbscript:', '?'] as $bad) {
            if (str_contains($low, $bad)) {
                return '站点专属样式里不能有 '.($bad === '?' ? 'CSS 转义' : $bad);
            }
        }
        if (preg_match_all('/url\(\s*([^)]*)\)/', $low, $m) > 0) {
            foreach ($m[1] as $u) {
                $u = trim($u, " \t\n\r'\"");
                if (! str_starts_with($u, 'asset:') && ! str_starts_with($u, 'static:')) {
                    return '站点专属样式里的 url() 只能引用本站素材（asset:）或平台静态图（static:）';
                }
            }
        }

        return null;
    }
}
