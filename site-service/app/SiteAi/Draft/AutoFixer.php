<?php

namespace App\SiteAi\Draft;

use App\SiteAi\Catalog\SectionCatalog;
use App\SiteAi\Validation\SchemaCheck;
use App\SiteAi\Validation\SiteConfigValidator;

/**
 * 模型输出的「本地修正」：能确定怎么改的小毛病直接改掉（删未知参数、截断超长、未知变体换默认、
 * 图片只留客户上传的素材、坏链接删掉、富文本剥成白名单），改不了的（缺必填、项数不够、类型错）留给校验器报出来，
 * 再交给模型修一次。不改语义、不补内容。
 */
final class AutoFixer
{
    /** @var list<string> */
    private array $assets = [];

    public function __construct(private readonly SectionCatalog $catalog, private readonly SiteConfigValidator $validator) {}

    /** @param list<string> $assets 本次允许出现的图片地址（客户上传的） */
    public function withAssets(array $assets): self
    {
        $c = clone $this;
        $c->assets = array_values(array_filter($assets, 'is_string'));

        return $c;
    }

    /** 模型常用的旧变体名 → 现在的 */
    private const VARIANT_ALIASES = ['row' => 'inline', 'media' => 'side', 'left_image' => 'left', 'right_image' => 'right', 'icon_4' => 'icon4', 'cards' => 'card'];

    /**
     * 修整一整份站点配置（S1-接口 §2 的形状；pages 对象写法也收，输出一律数组写法）。
     * 模型不该碰的段（header / footer / analytics / lead_form / custom_css / source）直接丢掉。
     *
     * @param  array<string, mixed>  $c
     * @return array<string, mixed>
     */
    public function fixConfig(array $c): array
    {
        $out = ['schema' => 1];
        $themes = $this->validator->draftThemes();
        $out['theme'] = in_array($c['theme'] ?? null, $themes, true) ? $c['theme'] : ($themes[0] ?? 'steady-blue');
        $out['brand'] = $this->prune(is_array($c['brand'] ?? null) ? $c['brand'] : [], $this->validator->brandSchema()) ?? [];

        $raw = is_array($c['pages'] ?? null) ? SiteConfigValidator::pagesAsList(['pages' => $c['pages']])['pages'] : [];
        $pages = [];
        $ids = [];
        $n = 0;
        foreach ($raw as $page) {
            if (! is_array($page) || count($pages) >= 50) {
                continue;
            }
            $key = $this->pageKey((string) ($page['key'] ?? ''));
            if ($key === '' || isset($pages[$key])) {
                continue;
            }
            $pages[$key] = $this->fixPage($key, $page, $ids, $n);
        }
        $out['nav'] = $this->fixNav(is_array($c['nav'] ?? null) ? $c['nav'] : [], $pages);
        $out['info'] = $this->prune(is_array($c['info'] ?? null) ? $c['info'] : [], $this->validator->infoSchema()) ?? [];
        $out['seo'] = $this->prune(is_array($c['seo'] ?? null) ? $c['seo'] : [], $this->validator->seoSchema()) ?? [];
        // 链接到不存在的页面：退回首页
        array_walk_recursive($pages, function (&$v) use ($pages): void {
            if (is_string($v) && preg_match('/^page:([a-z][a-z0-9-]{0,31})(#.*)?$/', $v, $m) && ! isset($pages[$m[1]])) {
                $v = 'page:home';
            }
        });
        $out['pages'] = array_values($pages);

        return $out;
    }

    /**
     * @param  array<string, mixed>  $page
     * @param  array<string, bool>  $ids
     * @return array<string, mixed>
     */
    private function fixPage(string $key, array $page, array &$ids, int &$n): array
    {
        $out = ['key' => $key, 'title' => mb_substr(trim((string) ($page['title'] ?? '')), 0, 30) ?: $key, 'path' => $key === 'home' ? '' : $key, 'visible' => true, 'sections' => []];
        foreach ((is_array($page['sections'] ?? null) ? array_values($page['sections']) : []) as $s) {
            if (! is_array($s) || count($out['sections']) >= 40) {
                continue;
            }
            $fixed = $this->fixSection($s, $ids, $n);
            if ($fixed !== null) {
                $out['sections'][] = $fixed;
            }
        }
        if (isset($page['seo']) && is_array($page['seo'])) {
            $out['seo'] = $this->prune($page['seo'], $this->validator->seoSchema()) ?? [];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $s
     * @param  array<string, bool>  $ids
     * @return array<string, mixed>|null
     */
    public function fixSection(array $s, array &$ids, int &$n): ?array
    {
        $type = $this->catalog->resolve((string) ($s['type'] ?? ''));
        $def = $this->catalog->get($type);
        if ($def === null) {
            return null;
        }
        $id = strtolower((string) ($s['id'] ?? ''));
        if (! preg_match('/^[a-z0-9][a-z0-9_-]{0,23}$/', $id) || isset($ids[$id])) {
            do {
                $id = 's'.(++$n);
            } while (isset($ids[$id]));
        }
        $ids[$id] = true;
        $variant = (string) ($s['variant'] ?? '');
        $variant = self::VARIANT_ALIASES[$variant] ?? $variant;
        $variant = in_array($variant, $def['variants'], true) ? $variant : $def['variants'][0];

        return [
            'id' => $id,
            'type' => $type,
            'variant' => $variant,
            'visible' => ! (isset($s['visible']) && $s['visible'] === false),
            'props' => $this->prune(is_array($s['props'] ?? null) ? $s['props'] : [], $def['schema']) ?? [],
        ];
    }

    /**
     * 最后一道保险：校验器还报错的区块整个拿掉、站点级段退回最简（用在行业默认组合上，保证它一定合法）。
     *
     * @param  array<string, mixed>  $c
     * @param  list<array{path: string, message: string}>  $errors
     * @return array<string, mixed>
     */
    public function dropInvalid(array $c, array $errors): array
    {
        $drop = [];
        foreach ($errors as $e) {
            $path = (string) ($e['path'] ?? '');
            if (preg_match('/^pages\[(\d+)\]\.sections\[(\d+)\]/', $path, $m)) {
                $drop[(int) $m[1]][(int) $m[2]] = true;
            } elseif (preg_match('/^(nav|seo|info)\b/', $path, $m)) {
                $c[$m[1]] = [];
            } elseif (str_starts_with($path, 'brand')) {
                $c['brand'] = ['name' => mb_substr((string) ($c['brand']['name'] ?? '我的网站'), 0, 40)];
            } elseif (in_array($path, ['header', 'footer', 'analytics', 'lead_form', 'custom_css'], true)) {
                unset($c[$path]);
            }
        }
        foreach ($drop as $pi => $secs) {
            if (! isset($c['pages'][$pi]['sections'])) {
                continue;
            }
            $c['pages'][$pi]['sections'] = array_values(array_filter($c['pages'][$pi]['sections'], fn ($s, $j) => ! isset($secs[$j]), ARRAY_FILTER_USE_BOTH));
        }

        return $c;
    }

    /** 区块参数按 Schema 修剪（给改写也用） */
    public function fixProps(string $type, mixed $props): array
    {
        $def = $this->catalog->get($type);

        return $def === null ? [] : ($this->prune(is_array($props) ? $props : [], $def['schema']) ?? []);
    }

    /**
     * @param  list<mixed>  $nav
     * @param  array<string, mixed>  $pages
     * @return list<array<string, mixed>>
     */
    private function fixNav(array $nav, array $pages): array
    {
        $leaf = function (mixed $n) use ($pages): ?array {
            if (! is_array($n)) {
                return null;
            }
            $title = mb_substr(trim((string) ($n['title'] ?? '')), 0, 12);
            if ($title === '') {
                return null;
            }
            $link = is_string($n['link'] ?? null) ? trim($n['link']) : '';
            if ($link === '' && is_string($n['page'] ?? null)) {
                $link = 'page:'.$this->pageKey($n['page']);
            }
            if ($link === '' && is_string($n['url'] ?? null)) {
                $link = trim($n['url']);
            }
            if (preg_match('/^page:([a-z][a-z0-9-]{0,31})/', $link, $m) && ! isset($pages[$m[1]])) {
                return null;
            }

            return self::innerLink($link) ? ['title' => $title, 'link' => $link] : null;
        };
        $out = [];
        foreach (array_values(array_filter($nav, 'is_array')) as $item) {
            if (count($out) >= 12) {
                break;
            }
            $top = $leaf($item);
            $children = array_slice(array_values(array_filter(array_map($leaf, (array) ($item['children'] ?? [])))), 0, 12);
            if ($top === null && $children !== [] && trim((string) ($item['title'] ?? '')) !== '') {
                $top = ['title' => mb_substr(trim((string) $item['title']), 0, 12), 'link' => $children[0]['link']];
            }
            if ($top === null) {
                continue;
            }
            if ($children !== []) {
                $top['children'] = $children;
            }
            $out[] = $top;
        }

        return $out;
    }

    private function pageKey(string $key): string
    {
        $key = strtolower(trim($key));
        $key = preg_replace('/[^a-z0-9-]+/', '-', $key) ?? '';
        $key = trim($key, '-');
        if ($key === '' || ! preg_match('/^[a-z]/', $key)) {
            return '';
        }

        return substr($key, 0, 32);
    }

    /**
     * 按 Schema 修剪一个值。回 null = 这个值整个不要。
     *
     * @param  array<string, mixed>  $schema
     */
    public function prune(mixed $v, array $schema): mixed
    {
        $type = $schema['type'] ?? null;
        $types = (array) $type;
        if ($v === null) {
            return null;
        }
        if (in_array('object', $types, true) && is_array($v) && ($v === [] || ! array_is_list($v))) {
            $props = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
            $extra = $schema['additionalProperties'] ?? false;
            $out = [];
            foreach ($v as $k => $item) {
                if (isset($props[$k]) && is_array($props[$k])) {
                    $p = $this->prune($item, $props[$k]);
                    if ($p !== null) {
                        $out[$k] = $p;
                    }
                } elseif ($extra === true) {
                    $out[$k] = $item;
                }
            }

            return $out;
        }
        if (in_array('array', $types, true) && is_array($v) && array_is_list($v)) {
            $items = is_array($schema['items'] ?? null) ? $schema['items'] : [];
            $out = [];
            foreach ($v as $item) {
                $p = $items === [] ? $item : $this->prune($item, $items);
                if ($p !== null) {
                    $out[] = $p;
                }
            }
            if (isset($schema['maxItems'])) {
                $out = array_slice($out, 0, (int) $schema['maxItems']);
            }

            return $out;
        }
        if (in_array('integer', $types, true) && (is_int($v) || is_float($v) || (is_string($v) && is_numeric($v)))) {
            $n = (int) round((float) $v);

            return $this->clamp($n, $schema);
        }
        if (in_array('number', $types, true) && (is_int($v) || is_float($v) || (is_string($v) && is_numeric($v)))) {
            return $this->clamp(+$v, $schema);
        }
        if (in_array('boolean', $types, true)) {
            return is_bool($v) ? $v : (in_array($v, ['true', 1, '1'], true) ? true : (in_array($v, ['false', 0, '0'], true) ? false : null));
        }
        if (in_array('string', $types, true) && (is_string($v) || is_int($v) || is_float($v))) {
            return $this->fixString((string) $v, $schema);
        }
        if ($type === null) {
            return $v;
        }

        return null;
    }

    private function clamp(int|float $n, array $schema): int|float
    {
        if (isset($schema['minimum']) && $n < $schema['minimum']) {
            $n = $schema['minimum'];
        }
        if (isset($schema['maximum']) && $n > $schema['maximum']) {
            $n = $schema['maximum'];
        }

        return $n;
    }

    /** @param array<string, mixed> $schema */
    private function fixString(string $v, array $schema): ?string
    {
        $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $v) ?? '';
        $format = $schema['format'] ?? null;
        if (isset($schema['enum']) && is_array($schema['enum'])) {
            return in_array($v, $schema['enum'], true) ? $v : null;
        }
        switch ($format) {
            case 'image':
                // AI 不许编图片地址：只认这次给它的素材
                return in_array($v, $this->assets, true) && (SchemaCheck::imageOk($v) || \App\Site\Config\Formats::library($v)) ? $v : null;
            case 'site-link':
            case 'link':
                $v = trim($v);

                return self::innerLink($v) ? $v : null;
            case 'uri':
                // AI 不许编外部网址（同图片）：空着由客户自己填
                return null;
            case 'color':
                return preg_match('/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', trim($v)) ? strtoupper(trim($v)) : null;
            case 'email':
                return filter_var(trim($v), FILTER_VALIDATE_EMAIL) ? trim($v) : null;
            case 'date':
                return preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($v)) ? trim($v) : null;
            case 'icon':
                return preg_match('/^[a-z0-9-]{1,40}$/', trim($v)) ? trim($v) : null;
            case 'richtext':
                $v = self::cleanRich($v);
                break;
            default:
                $v = trim($v);
        }
        if (isset($schema['maxLength']) && mb_strlen($v) > $schema['maxLength']) {
            $v = mb_substr($v, 0, (int) $schema['maxLength']);
            if ($format === 'richtext') {
                // 截断可能把标签截坏：再剥一遍成纯文本段落
                $v = '<p>'.htmlspecialchars(mb_substr(trim(strip_tags($v)), 0, (int) $schema['maxLength'] - 8), ENT_QUOTES).'</p>';
            }
        }

        return $v;
    }

    /** 富文本剥成白名单：只留 SchemaCheck::RICH_TAGS，属性全去（a 只留合法 href） */
    public static function cleanRich(string $html): string
    {
        $html = preg_replace('/<!--.*?-->/s', '', $html) ?? '';
        $html = preg_replace('#<(script|style|iframe|object|embed|template)\b[^>]*>.*?</\1\s*>#is', '', $html) ?? '';
        $allowed = '<'.implode('><', SchemaCheck::RICH_TAGS).'>';
        $html = strip_tags($html, $allowed);

        return preg_replace_callback('/<\s*(\/?)\s*([a-zA-Z0-9]+)([^>]*)>/', function (array $m): string {
            $name = strtolower($m[2]);
            if ($m[1] === '/') {
                return '</'.$name.'>';
            }
            if ($name === 'a' && preg_match('/href\s*=\s*["\']([^"\']*)["\']/i', $m[3], $h)) {
                $href = html_entity_decode($h[1]);

                return self::innerLink($href) && ! preg_match('/javascript:|data:/i', $href) ? '<a href="'.htmlspecialchars($href, ENT_QUOTES).'">' : '<a>';
            }

            return '<'.$name.($name === 'br' ? ' /' : '').'>';
        }, $html) ?? '';
    }

    /**
     * AI 产出里只留站内链接（page: / # / tel: / mailto:）：外部网址可能是模型编的，也避开 S1 Formats::httpUrl 的正则问题（见交接单）。
     */
    public static function innerLink(string $v): bool
    {
        return SchemaCheck::linkOk($v) && preg_match('#^https?:#i', $v) !== 1;
    }
}
