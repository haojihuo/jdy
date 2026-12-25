<?php

namespace App\SiteAi\Validation;

use App\SiteAi\Catalog\SectionCatalog;
use BackedEnum;
use Throwable;
use UnitEnum;

/**
 * 站点配置校验（H7：AI 输出和客户保存走同一个校验器）。
 *
 * S1 的 App\Site\Config\ConfigValidator 在时一律转调它（config/site_ai.php validator 可改类名），保存草稿的口径
 * （ValidationMode 里名字带 draft / save 的那个）；不在时用本类自带的最小校验（S1-接口 §2 的结构 + 区块参数按 Schema 严格校验）。
 * 错误统一成 [{path, message}]，path 与 S1 同口径（pages[0].sections[2].props.title）。
 */
class SiteConfigValidator
{
    public const TOP = ['schema', 'theme', 'brand', 'nav', 'header', 'footer', 'info', 'seo', 'analytics', 'lead_form', 'pages', 'custom_css'];

    private const RESERVED_PATHS = ['_assets', '_media', 'site-api', 'item', 'p'];

    public function __construct(private readonly SectionCatalog $catalog) {}

    /** 现在能用的主题键 @return list<string> */
    public function themes(): array
    {
        $keys = [];
        $registry = 'App\\Site\\Catalog\\ThemeRegistry';
        if (class_exists($registry)) {
            try {
                foreach ((array) app($registry)->all() as $k => $t) {
                    if ((is_array($t) ? ($t['status'] ?? 'listed') : 'listed') !== 'offline') {
                        $keys[] = (string) $k;
                    }
                }
            } catch (Throwable) {
                // 目录读不到就用配置
            }
        }
        if ($keys === []) {
            $keys = array_keys((array) config('site_ai.themes', []));
        }

        return array_values(array_unique($keys));
    }

    /** AI 起稿时挑的主题：官网模板不在里面，那是起稿完再配的（TemplateDresser） @return list<string> */
    public function draftThemes(): array
    {
        $registry = 'App\\Site\\Catalog\\ThemeRegistry';
        $all = class_exists($registry) ? (array) app($registry)->all() : [];

        return array_values(array_filter($this->themes(), static fn (string $k): bool => ($all[$k]['template'] ?? false) !== true));
    }

    /** 用的是不是 S1 的校验器 */
    public function external(): ?string
    {
        $cls = (string) config('site_ai.validator', '') ?: 'App\\Site\\Config\\ConfigValidator';

        return class_exists($cls) ? $cls : null;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return list<array{path: string, message: string}> 空 = 合法
     */
    public function validate(array $config): array
    {
        $cls = $this->external();
        if ($cls === null) {
            return $this->mini($config);
        }
        try {
            $v = app($cls);
            if (method_exists($v, 'errors')) {
                // S1 现行口径：errors($config, $opt) 只回错误不抛（保存草稿 = 不带 publish）
                return self::normalize($v->errors($config, []));
            }
            $mode = self::draftMode();
            $res = $mode !== null ? $v->validate($config, $mode) : $v->validate($config);

            return self::normalize($res);
        } catch (Throwable $e) {
            $found = self::normalize($e);

            return $found !== [] ? $found : [['path' => '', 'message' => mb_substr($e->getMessage(), 0, 300) ?: '配置不合法']];
        }
    }

    private static function draftMode(): ?UnitEnum
    {
        $enum = 'App\\Site\\Config\\ValidationMode';
        if (! enum_exists($enum)) {
            return null;
        }
        $cases = $enum::cases();
        foreach ($cases as $c) {
            if (preg_match('/draft|save/i', $c->name) || ($c instanceof BackedEnum && preg_match('/draft|save/i', (string) $c->value))) {
                return $c;
            }
        }

        return $cases[0] ?? null;
    }

    /**
     * 把 S1 校验器的各种回法统一成 [{path, message}]：错误数组、{errors: [...]}、带 errors 的结果对象、带 data.errors 的异常。
     *
     * @return list<array{path: string, message: string}>
     */
    private static function normalize(mixed $res): array
    {
        $list = null;
        if (is_array($res)) {
            $list = array_is_list($res) ? $res : ($res['errors'] ?? (isset($res['ok']) || isset($res['config']) ? [] : null));
        } elseif (is_object($res)) {
            foreach (['errors', 'getErrors'] as $m) {
                if (method_exists($res, $m)) {
                    $list = $res->{$m}();
                    break;
                }
            }
            if ($list === null && property_exists($res, 'errors')) {
                $list = $res->errors;
            }
            if ($list === null && property_exists($res, 'data') && is_array($res->data ?? null)) {
                $list = $res->data['errors'] ?? null;
            }
            if ($list === null && method_exists($res, 'data')) {
                $d = $res->data();
                $list = is_array($d) ? ($d['errors'] ?? null) : null;
            }
        }
        if (! is_array($list)) {
            return [];
        }
        $out = [];
        foreach ($list as $e) {
            if (is_string($e)) {
                $out[] = ['path' => '', 'message' => $e];
            } elseif (is_array($e)) {
                $out[] = ['path' => (string) ($e['path'] ?? ''), 'message' => (string) ($e['message'] ?? ($e['code'] ?? '不合法'))];
            }
        }

        return $out;
    }

    /**
     * pages 的对象写法（27 §4）转成数组写法（S1 存库口径）。
     *
     * @param  array<string, mixed>  $c
     * @return array<string, mixed>
     */
    public static function pagesAsList(array $c): array
    {
        if (isset($c['pages']) && is_array($c['pages']) && $c['pages'] !== [] && ! array_is_list($c['pages'])) {
            $list = [];
            foreach ($c['pages'] as $k => $p) {
                $list[] = (is_array($p) ? $p : []) + ['key' => (string) $k];
            }
            $c['pages'] = $list;
        }

        return $c;
    }

    /**
     * @param  array<string, mixed>  $c
     * @return list<array{path: string, message: string}>
     */
    public function mini(array $c): array
    {
        $c = self::pagesAsList($c);
        $errors = [];
        $links = [];
        foreach (array_keys($c) as $k) {
            if (! in_array($k, self::TOP, true)) {
                $errors[] = ['path' => (string) $k, 'message' => '未知配置项'];
            }
        }
        if (strlen((string) json_encode($c)) > 512 * 1024) {
            $errors[] = ['path' => '', 'message' => '配置太大（超过 512KB）'];
        }
        if (isset($c['schema']) && $c['schema'] !== 1) {
            $errors[] = ['path' => 'schema', 'message' => '只能是 1'];
        }
        if (! in_array($c['theme'] ?? null, $this->themes(), true)) {
            $errors[] = ['path' => 'theme', 'message' => '主题只能是 '.implode('、', $this->themes())];
        }
        SchemaCheck::check($c['brand'] ?? null, $this->brandSchema(), 'brand', $errors, $links);
        SchemaCheck::check($c['seo'] ?? [], $this->seoSchema(), 'seo', $errors, $links);
        SchemaCheck::check($c['info'] ?? [], $this->infoSchema(), 'info', $errors, $links);
        if (isset($c['nav'])) {
            SchemaCheck::check($c['nav'], $this->navSchema(), 'nav', $errors, $links);
        }
        foreach (['header', 'footer'] as $k) {
            if (isset($c[$k])) {
                SchemaCheck::check($c[$k], ['type' => 'object', 'additionalProperties' => false, 'required' => ['type'], 'properties' => [
                    'type' => ['type' => 'string', 'enum' => $k === 'header' ? ['navbar', 'nav'] : ['footer']],
                    'variant' => ['type' => 'string', 'maxLength' => 32],
                    'props' => ['type' => 'object', 'additionalProperties' => true],
                ]], $k, $errors, $links);
            }
        }
        if (isset($c['analytics'])) {
            SchemaCheck::check($c['analytics'], ['type' => 'object', 'additionalProperties' => false, 'properties' => [
                'provider' => ['type' => 'string', 'enum' => ['baidu', '51la']], 'id' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_-]{4,64}$'],
            ]], 'analytics', $errors, $links);
        }
        if (isset($c['lead_form'])) {
            SchemaCheck::check($c['lead_form'], ['type' => 'object', 'additionalProperties' => false, 'properties' => [
                'system_id' => ['type' => 'integer', 'minimum' => 1], 'column_id' => ['type' => 'integer', 'minimum' => 1],
                'map' => ['type' => 'object', 'additionalProperties' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_\-]{1,128}$']],
                'daily_limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000],
            ]], 'lead_form', $errors, $links);
        }
        if (($c['custom_css'] ?? '') !== '') {
            $errors[] = ['path' => 'custom_css', 'message' => '站点专属样式只能由平台或代建方填写'];
        }

        $pages = $c['pages'] ?? null;
        $keys = [];
        $paths = [];
        $ids = [];
        if (! is_array($pages) || $pages === [] || ! array_is_list($pages)) {
            $errors[] = ['path' => 'pages', 'message' => '至少要有一个页面'];
            $pages = [];
        } elseif (count($pages) > 50) {
            $errors[] = ['path' => 'pages', 'message' => '页面最多 50 个'];
        }
        foreach ($pages as $i => $page) {
            $p = 'pages['.$i.']';
            if (! is_array($page) || array_is_list($page)) {
                $errors[] = ['path' => $p, 'message' => '页面格式不对'];

                continue;
            }
            foreach (array_keys($page) as $k) {
                if (! in_array($k, ['key', 'title', 'path', 'visible', 'seo', 'sections'], true)) {
                    $errors[] = ['path' => $p.'.'.$k, 'message' => '未知参数'];
                }
            }
            $key = $page['key'] ?? null;
            if (! is_string($key) || ! preg_match('/^[a-z][a-z0-9-]{0,31}$/', $key)) {
                $errors[] = ['path' => $p.'.key', 'message' => '页面键只能是小写字母、数字和 -'];
            } elseif (isset($keys[$key])) {
                $errors[] = ['path' => $p.'.key', 'message' => '页面键重复'];
            } else {
                $keys[$key] = true;
            }
            $path = $page['path'] ?? ($key === 'home' ? '' : $key);
            if ($key === 'home' && $path !== '') {
                $errors[] = ['path' => $p.'.path', 'message' => '首页路径固定为空'];
            } elseif ($key !== 'home' && (! is_string($path) || ! preg_match('/^[a-z0-9][a-z0-9-]{0,47}$/', $path) || in_array($path, self::RESERVED_PATHS, true))) {
                $errors[] = ['path' => $p.'.path', 'message' => '页面路径格式不对或用了保留词'];
            } elseif (isset($paths[(string) $path])) {
                $errors[] = ['path' => $p.'.path', 'message' => '页面路径重复'];
            } else {
                $paths[(string) $path] = true;
            }
            SchemaCheck::check($page['title'] ?? null, ['type' => 'string', 'minLength' => 1, 'maxLength' => 30], $p.'.title', $errors, $links);
            if (isset($page['visible']) && ! is_bool($page['visible'])) {
                $errors[] = ['path' => $p.'.visible', 'message' => '类型应为 boolean'];
            }
            if (isset($page['seo'])) {
                SchemaCheck::check($page['seo'], $this->seoSchema(), $p.'.seo', $errors, $links);
            }
            $sections = $page['sections'] ?? [];
            if (! is_array($sections) || ($sections !== [] && ! array_is_list($sections))) {
                $errors[] = ['path' => $p.'.sections', 'message' => '区块列表格式不对'];

                continue;
            }
            if (count($sections) > 40) {
                $errors[] = ['path' => $p.'.sections', 'message' => '一页最多 40 个区块'];
            }
            foreach ($sections as $j => $s) {
                $this->section($s, $p.'.sections['.$j.']', $errors, $links, $ids);
            }
        }
        if ($pages !== [] && ! isset($keys['home'])) {
            $errors[] = ['path' => 'pages', 'message' => '必须有首页（home）'];
        }
        foreach (array_unique($links) as $target) {
            if ($pages !== [] && ! isset($keys[$target])) {
                $errors[] = ['path' => 'link', 'message' => '链接到了不存在的页面 page:'.$target];
            }
        }

        return $errors;
    }

    /**
     * @param  list<array{path: string, message: string}>  $errors
     * @param  list<string>  $links
     * @param  array<string, bool>  $ids
     */
    private function section(mixed $s, string $p, array &$errors, array &$links, array &$ids): void
    {
        if (! is_array($s) || array_is_list($s)) {
            $errors[] = ['path' => $p, 'message' => '区块格式不对'];

            return;
        }
        foreach (array_keys($s) as $k) {
            if (! in_array($k, ['id', 'type', 'variant', 'visible', 'props', 'source'], true)) {
                $errors[] = ['path' => $p.'.'.$k, 'message' => '未知参数'];
            }
        }
        $id = $s['id'] ?? null;
        if (! is_string($id) || ! preg_match('/^[a-z0-9][a-z0-9_-]{0,23}$/', $id)) {
            $errors[] = ['path' => $p.'.id', 'message' => '区块 id 只能是小写字母、数字、_ 和 -'];
        } elseif (isset($ids[$id])) {
            $errors[] = ['path' => $p.'.id', 'message' => '区块 id 重复（全站唯一）'];
        } else {
            $ids[$id] = true;
        }
        $type = $s['type'] ?? null;
        $def = is_string($type) ? $this->catalog->get($type) : null;
        if ($def === null) {
            $errors[] = ['path' => $p.'.type', 'message' => '未知区块 '.(is_scalar($type) ? (string) $type : '')];

            return;
        }
        if (! in_array($s['variant'] ?? null, $def['variants'], true)) {
            $errors[] = ['path' => $p.'.variant', 'message' => $type.' 的变体只能是 '.implode('、', $def['variants'])];
        }
        if (isset($s['visible']) && ! is_bool($s['visible'])) {
            $errors[] = ['path' => $p.'.visible', 'message' => '类型应为 boolean'];
        }
        SchemaCheck::check($s['props'] ?? [], $def['schema'], $p.'.props', $errors, $links);
        if (isset($s['source']) && ! $def['collection']) {
            $errors[] = ['path' => $p.'.source', 'message' => '这个区块不能绑定数据来源'];
        }
    }

    /** @return array<string, mixed> */
    public function brandSchema(): array
    {
        return ['type' => 'object', 'additionalProperties' => false, 'required' => ['name'], 'properties' => [
            'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 40],
            'logo' => ['type' => 'string', 'format' => 'image', 'maxLength' => 500],
            'primary' => ['type' => 'string', 'format' => 'color'],
            'accent' => ['type' => 'string', 'format' => 'color'],
            'font' => ['type' => 'string', 'maxLength' => 20],
        ]];
    }

    /** @return array<string, mixed> */
    public function seoSchema(): array
    {
        return ['type' => 'object', 'additionalProperties' => false, 'properties' => [
            'title' => ['type' => 'string', 'maxLength' => 60],
            'keywords' => ['type' => 'string', 'maxLength' => 100],
            'description' => ['type' => 'string', 'maxLength' => 200],
        ]];
    }

    /** @return array<string, mixed> */
    public function infoSchema(): array
    {
        $s = ['type' => 'string', 'maxLength' => 200];

        return ['type' => 'object', 'additionalProperties' => false, 'properties' => [
            'company' => $s, 'address' => $s, 'phone' => $s, 'email' => $s, 'icp' => $s, 'police' => $s, 'hours' => $s, 'copyright' => $s,
            'wechat_qr' => ['type' => 'string', 'format' => 'image', 'maxLength' => 500],
            'lat' => ['type' => 'number', 'minimum' => -90, 'maximum' => 90], 'lng' => ['type' => 'number', 'minimum' => -180, 'maximum' => 180],
        ]];
    }

    /** @return array<string, mixed> */
    public function navSchema(): array
    {
        $leaf = ['type' => 'object', 'additionalProperties' => false, 'required' => ['title', 'link'], 'properties' => [
            'title' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 12],
            'link' => ['type' => 'string', 'format' => 'link', 'maxLength' => 500],
        ]];
        $top = $leaf;
        $top['properties']['children'] = ['type' => 'array', 'maxItems' => 12, 'items' => $leaf];

        return ['type' => 'array', 'maxItems' => 12, 'items' => $top];
    }
}
