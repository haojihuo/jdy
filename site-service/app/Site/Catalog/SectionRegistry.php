<?php

namespace App\Site\Catalog;

/**
 * 区块目录（H6；S1-接口 §3.1）：扫 config('site.section_paths') 下的 <type>/schema.json + variants/*.blade.php。
 * 后面的根目录同名覆盖前面的（测试里追加 fixture 目录）。结果按请求缓存在对象里（单例）。
 */
final class SectionRegistry
{
    public const TYPE_PATTERN = '/^[a-z][a-z0-9_]{1,40}$/';

    public const SLOT_TYPES = ['text', 'date', 'image', 'richtext', 'file', 'number', 'link'];

    /** @var array<string, array<string, mixed>>|null */
    private ?array $types = null;

    /** @param  list<string>|null  $paths */
    public function __construct(private ?array $paths = null) {}

    /** @param  list<string>  $paths */
    public function usePaths(array $paths): void
    {
        $this->paths = $paths;
        $this->types = null;
    }

    /** @return array<string, array<string, mixed>> type => 定义 */
    public function all(): array
    {
        if ($this->types !== null) {
            return $this->types;
        }
        $out = [];
        foreach ($this->paths ?? (array) config('site.section_paths', []) as $root) {
            if (! is_string($root) || ! is_dir($root)) {
                continue;
            }
            foreach (glob(rtrim($root, '/').'/*/schema.json') ?: [] as $file) {
                $dir = dirname($file);
                $type = basename($dir);
                if (preg_match(self::TYPE_PATTERN, $type) !== 1) {
                    continue;
                }
                $schema = json_decode((string) file_get_contents($file), true);
                if (! is_array($schema)) {
                    continue;
                }
                $def = $this->build($type, $dir, $schema);
                if ($def !== null) {
                    $out[$type] = $def;
                }
            }
        }
        ksort($out);

        return $this->types = $out;
    }

    /** @return array<string, mixed>|null */
    public function get(string $type): ?array
    {
        return $this->all()[$type] ?? null;
    }

    /**
     * 新区块的初始参数 = fixture.props 叠加 fixture.variant_props[变体]（与 S3 编辑器一致）：
     * 对象逐键深合并，列表（items 之类）整体替换。
     */
    public static function initialProps(?array $def, string $variant): array
    {
        $fx = (array) ($def['fixture'] ?? []);
        $base = is_array($fx['props'] ?? null) ? $fx['props'] : [];
        $over = $fx['variant_props'][$variant] ?? null;

        return is_array($over) ? self::deepMerge($base, $over) : $base;
    }

    private static function deepMerge(array $a, array $b): array
    {
        foreach ($b as $k => $v) {
            $a[$k] = is_array($v) && ! array_is_list($v) && is_array($a[$k] ?? null) && ! array_is_list($a[$k])
                ? self::deepMerge($a[$k], $v) : $v;
        }

        return $a;
    }

    public function forget(): void
    {
        $this->types = null;
    }

    /** 给前端 / 平台后台的目录（不含磁盘路径） */
    public function catalog(): array
    {
        $list = [];
        foreach ($this->all() as $type => $d) {
            $list[] = [
                'type' => $type,
                'title' => $d['title'],
                'description' => $d['description'],
                'variants' => array_map(fn (string $v, int $i) => ['key' => $v, 'title' => $d['variant_names'][$i] ?? $v], $d['variants'], array_keys($d['variants'])),
                'collection' => $d['collection'],
                'slots' => $d['slots'],
                'detail' => $d['detail'],
                'site_level' => $d['site_level'],
                'slot' => $d['slot'],
                'meta' => $d['meta'],
                'schema' => $d['schema'],
                'fixture' => $d['fixture'],
            ];
        }

        return $list;
    }

    /**
     * x-section（S2 实际交付的格式）→ 本类内部用的 x-* 键。
     *
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $xs
     * @return array<string, mixed>
     */
    private function fromXSection(array $schema, array $xs): array
    {
        $vars = [];
        $names = [];
        $descs = [];
        $default = (string) ($xs['default_variant'] ?? '');
        foreach ((array) ($xs['variants'] ?? []) as $v) {
            if (! is_array($v) || ! is_string($v['key'] ?? null)) {
                continue;
            }
            $vars[] = $v['key'];
            $names[] = (string) ($v['title'] ?? $v['key']);
            $descs[] = (string) ($v['description'] ?? '');
        }
        // 默认变体排第一
        $i = array_search($default, $vars, true);
        if ($i !== false && $i > 0) {
            foreach ([&$vars, &$names, &$descs] as &$arr) {
                $x = $arr[$i];
                array_splice($arr, $i, 1);
                array_unshift($arr, $x);
            }
            unset($arr);
        }
        $schema['x-variants'] = $vars;
        $schema['x-variant-names'] = $names;
        $schema['x-variant-descriptions'] = $descs;
        $src = is_array($xs['source'] ?? null) ? $xs['source'] : [];
        $schema['x-collection'] = (bool) ($src['supported'] ?? false);
        $schema['x-collection-kind'] = (string) ($src['collection'] ?? '');
        $slots = [];
        foreach ((array) ($src['item_fields'] ?? []) as $k => $f) {
            $t = is_array($f) ? (string) ($f['type'] ?? 'string') : 'string';
            $slots[$k] = [
                'title' => is_array($f) ? (string) ($f['title'] ?? $k) : $k,
                'type' => match ($t) {
                    'date' => 'date', 'image' => 'image', 'richtext' => 'richtext', 'file' => 'file', 'number', 'integer' => 'number', 'link' => 'link',
                    default => 'text',
                },
                'required' => is_array($f) && (bool) ($f['required'] ?? false),
            ];
        }
        $schema['x-slots'] = $slots;
        $schema['x-detail'] = (bool) ($src['detail'] ?? false);
        $slot = (string) ($xs['slot'] ?? 'main');
        $schema['x-slot'] = in_array($slot, ['header', 'footer'], true) ? $slot : 'main';
        $schema['x-site-level'] = $schema['x-slot'] !== 'main';
        $schema['x-meta'] = [
            'category' => (string) ($xs['category'] ?? ''),
            'owner' => (string) ($xs['owner'] ?? 'platform'),
            'price_mode' => (string) ($xs['price_mode'] ?? 'free'),
            'status' => (string) ($xs['status'] ?? 'listed'),
            'version' => (string) ($xs['version'] ?? '1.0.0'),
        ];

        return $schema;
    }

    /** @param  array<string, mixed>  $schema */
    private function build(string $type, string $dir, array $schema): ?array
    {
        $files = [];
        foreach (glob($dir.'/variants/*.blade.php') ?: [] as $f) {
            $v = basename($f, '.blade.php');
            if (preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $v) === 1) {
                $files[$v] = $f;
            }
        }
        if ($files === []) {
            return null;
        }
        // S2 的写法：x-section {type, category, slot, default_variant, variants:[{key,title,description}], source:{supported, item_fields, detail?}, owner, …}
        $xs = is_array($schema['x-section'] ?? null) ? $schema['x-section'] : null;
        if ($xs !== null) {
            $schema = $this->fromXSection($schema, $xs);
        }
        $variants = [];
        if (is_array($schema['x-variants'] ?? null)) {
            foreach ($schema['x-variants'] as $v) {
                $key = is_array($v) ? (string) ($v['key'] ?? '') : (string) $v;
                if ($key !== '' && isset($files[$key])) {
                    $variants[] = $key;
                }
            }
        }
        if ($variants === []) {
            $variants = array_keys($files);
            sort($variants);
        }
        $names = [];
        foreach ($variants as $i => $v) {
            $names[$i] = (string) ($schema['x-variant-names'][$i] ?? $v);
            if (is_array($schema['x-variants'] ?? null)) {
                foreach ($schema['x-variants'] as $raw) {
                    if (is_array($raw) && ($raw['key'] ?? null) === $v && isset($raw['title'])) {
                        $names[$i] = (string) $raw['title'];
                    }
                }
            }
        }
        $slots = [];
        foreach ((array) ($schema['x-slots'] ?? []) as $slot => $spec) {
            if (! is_string($slot) || preg_match('/^[a-z][a-z0-9_]{0,31}$/', $slot) !== 1) {
                continue;
            }
            $spec = is_array($spec) ? $spec : [];
            $slotType = (string) ($spec['type'] ?? 'text');
            $slots[$slot] = [
                'title' => (string) ($spec['title'] ?? $slot),
                'type' => in_array($slotType, self::SLOT_TYPES, true) ? $slotType : 'text',
                'required' => (bool) ($spec['required'] ?? false),
            ];
        }
        $meta = is_array($schema['x-meta'] ?? null) ? $schema['x-meta'] : [];
        $fixture = null;
        if (is_file($dir.'/fixture.json')) {
            $fx = json_decode((string) file_get_contents($dir.'/fixture.json'), true);
            $fixture = is_array($fx) ? $fx : null;
        }
        $props = $schema;
        foreach (array_keys($props) as $k) {
            if (is_string($k) && (str_starts_with($k, 'x-') || $k === '$schema')) {
                unset($props[$k]);
            }
        }
        $props['type'] = 'object';

        return [
            'type' => $type,
            'dir' => $dir,
            'title' => (string) ($schema['title'] ?? $type),
            'description' => (string) ($schema['description'] ?? ''),
            'variants' => $variants,
            'variant_names' => $names,
            'variant_files' => $files,
            'collection' => (bool) ($schema['x-collection'] ?? false),
            'slots' => $slots,
            'detail' => (bool) ($schema['x-detail'] ?? false),
            'site_level' => (bool) ($schema['x-site-level'] ?? in_array($type, ['navbar', 'nav', 'footer'], true)),
            'slot' => (string) ($schema['x-slot'] ?? (($schema['x-site-level'] ?? in_array($type, ['navbar', 'nav', 'footer'], true)) ? ($type === 'footer' ? 'footer' : 'header') : 'main')),
            'collection_kind' => (string) ($schema['x-collection-kind'] ?? ''),
            'variant_descriptions' => (array) ($schema['x-variant-descriptions'] ?? []),
            'meta' => [
                'category' => (string) ($meta['category'] ?? ''),
                'owner' => (string) ($meta['owner'] ?? 'platform'),
                'price_mode' => (string) ($meta['price_mode'] ?? 'free'),
                'status' => (string) ($meta['status'] ?? 'listed'),
                'version' => (string) ($meta['version'] ?? '1.0.0'),
            ],
            'schema' => $props,
            'fixture' => $fixture,
            'style' => is_file($dir.'/style.css') ? $dir.'/style.css' : null,
            'script' => is_file($dir.'/script.js') ? $dir.'/script.js' : null,
        ];
    }
}
