<?php

namespace App\SiteAi\Catalog;

/**
 * AI 能用的区块：类型、变体、参数 Schema。
 *
 * 来源按优先级：① S1 的 App\Site\Catalog\SectionRegistry（与校验器、渲染器同一份）；② 自己扫 resources/sections/<type>/schema.json
 * （registry 认不出的，例如还没写变体模板的：变体取 x-variants 或 x-section.variants）；③ BuiltinSections 兜底。
 * 站点级区块（nav / navbar / footer，x-site-level）不给 AI 当页面区块用。
 */
final class SectionCatalog
{
    /** 站点级、不进页面区块列表的类型 */
    private const SITE_LEVEL = ['nav', 'navbar', 'header', 'footer'];

    /** 旧叫法 → 现在的类型键（行业模板、模型输出都可能用旧叫法） */
    public const ALIASES = ['intro' => 'text_image', 'about' => 'text_image', 'image_text' => 'text_image', 'services' => 'service_grid', 'news' => 'news_list', 'cases' => 'case_wall', 'form' => 'lead_form', 'banner' => 'hero'];

    /** @var array<string, array{title: string, variants: list<string>, collection: bool, schema: array<string, mixed>}>|null */
    private ?array $types = null;

    public function __construct(private readonly ?string $dir = null) {}

    /** @return array<string, array{title: string, variants: list<string>, collection: bool, schema: array<string, mixed>}> */
    public function all(): array
    {
        if ($this->types !== null) {
            return $this->types;
        }
        $types = [];
        $registry = 'App\\Site\\Catalog\\SectionRegistry';
        if ($this->dir === null && class_exists($registry)) {
            foreach (app($registry)->all() as $type => $d) {
                if (! empty($d['site_level']) || ($d['meta']['status'] ?? 'listed') === 'offline') {
                    continue;
                }
                $types[(string) $type] = ['title' => (string) $d['title'], 'variants' => array_values($d['variants']), 'collection' => (bool) $d['collection'], 'schema' => (array) $d['schema']];
            }
        }
        $dir = $this->dir ?? (function_exists('resource_path') ? resource_path('sections') : '');
        if ($dir !== '' && is_dir($dir)) {
            foreach (glob(rtrim($dir, '/').'/*/schema.json') ?: [] as $file) {
                $type = basename(dirname($file));
                if (isset($types[$type]) || ! preg_match('/^[a-z][a-z0-9_]{1,40}$/', $type)) {
                    continue;
                }
                $schema = json_decode((string) file_get_contents($file), true);
                if (! is_array($schema) || ! empty($schema['x-site-level'])) {
                    continue;
                }
                $variants = [];
                foreach ((array) ($schema['x-variants'] ?? ($schema['x-section']['variants'] ?? [])) as $v) {
                    $k = is_array($v) ? (string) ($v['key'] ?? '') : (string) $v;
                    if ($k !== '') {
                        $variants[] = $k;
                    }
                }
                if ($variants === []) {
                    $variants = array_map(fn ($f) => basename($f, '.blade.php'), glob(dirname($file).'/variants/*.blade.php') ?: []);
                    sort($variants);
                }
                $props = $schema;
                foreach (array_keys($props) as $k) {
                    if (is_string($k) && str_starts_with($k, 'x-')) {
                        unset($props[$k]);
                    }
                }
                $props['type'] = 'object';
                $types[$type] = [
                    'title' => (string) ($schema['title'] ?? $type),
                    'variants' => $variants !== [] ? $variants : ['default'],
                    'collection' => (bool) ($schema['x-collection'] ?? ($schema['x-section']['source']['supported'] ?? false)) && ($schema['x-section']['category'] ?? 'collection') === 'collection',
                    'schema' => $props,
                ];
            }
        }
        foreach (BuiltinSections::all() as $type => $def) {
            $types[$type] ??= $def;
        }
        foreach (self::SITE_LEVEL as $t) {
            unset($types[$t]);
        }

        return $this->types = $types;
    }

    /** 旧叫法换成现在的类型键；认不出原样回 */
    public function resolve(string $type): string
    {
        if (isset($this->all()[$type])) {
            return $type;
        }
        $alias = self::ALIASES[$type] ?? null;

        return $alias !== null && isset($this->all()[$alias]) ? $alias : $type;
    }

    public function has(string $type): bool
    {
        return isset($this->all()[$type]);
    }

    /** @return array{title: string, variants: list<string>, collection: bool, schema: array<string, mixed>}|null */
    public function get(string $type): ?array
    {
        return $this->all()[$type] ?? null;
    }

    public function defaultVariant(string $type): string
    {
        return $this->get($type)['variants'][0] ?? 'default';
    }

    /** 给模型看的区块说明（紧凑：类型、中文名、变体、参数轮廓） */
    public function describe(): string
    {
        $lines = [];
        foreach ($this->all() as $type => $def) {
            $lines[] = sprintf('- %s（%s）变体：%s；props：%s%s', $type, $def['title'], implode('/', $def['variants']),
                $this->outline($def['schema']), $def['collection'] ? '；列表内容来自客户表单，只写标题和条数，不写具体条目' : '');
        }

        return implode("\n", $lines);
    }

    /** @param array<string, mixed> $schema */
    private function outline(array $schema, int $depth = 0): string
    {
        $type = $schema['type'] ?? 'any';
        if ($type === 'object' && isset($schema['properties']) && is_array($schema['properties'])) {
            $req = (array) ($schema['required'] ?? []);
            $parts = [];
            foreach ($schema['properties'] as $k => $p) {
                if (is_array($p) && ($p['x-ai'] ?? true) === false) {
                    continue;   // 不让模型填的参数（如首屏文字颜色：跟着图片走）
                }
                $parts[] = $k.(in_array($k, $req, true) ? '*' : '').':'.(is_array($p) ? $this->outline($p, $depth + 1) : 'any');
            }

            return '{'.implode(', ', $parts).'}';
        }
        if ($type === 'array') {
            $range = '['.($schema['minItems'] ?? 0).'-'.($schema['maxItems'] ?? 'n').']';

            return (is_array($schema['items'] ?? null) ? $this->outline($schema['items'], $depth + 1) : 'any').$range;
        }
        if (isset($schema['enum']) && is_array($schema['enum'])) {
            return implode('|', array_map('strval', $schema['enum']));
        }
        $fmt = $schema['format'] ?? null;
        if ($type === 'string') {
            return match ($fmt) {
                'image' => 'image',
                'link' => 'link',
                'richtext' => 'richtext≤'.($schema['maxLength'] ?? ''),
                default => 'str≤'.($schema['maxLength'] ?? ''),
            };
        }
        if ($type === 'integer' || $type === 'number') {
            return 'int'.(isset($schema['minimum']) ? '('.$schema['minimum'].'-'.($schema['maximum'] ?? '').')' : '');
        }

        return is_string($type) ? $type : 'any';
    }
}
