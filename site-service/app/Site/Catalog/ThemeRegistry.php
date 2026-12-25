<?php

namespace App\Site\Catalog;

/**
 * 主题目录（H6 / H3；S1-接口 §3.2）：扫 config('site.theme_paths') 下的 <theme>/theme.json（以 _ 开头的目录跳过）。
 * theme.json 沿用 S2 的写法：key name description version owner price_mode status is_default css[] layout tokens customizable defaults。
 */
final class ThemeRegistry
{
    public const KEY_PATTERN = '/^[a-z][a-z0-9-]{1,40}$/';

    /** @var array<string, array<string, mixed>>|null */
    private ?array $themes = null;

    /** @param  list<string>|null  $paths */
    public function __construct(private ?array $paths = null) {}

    /** @param  list<string>  $paths */
    public function usePaths(array $paths): void
    {
        $this->paths = $paths;
        $this->themes = null;
    }

    /** @return array<string, array<string, mixed>> */
    public function all(): array
    {
        if ($this->themes !== null) {
            return $this->themes;
        }
        $out = [];
        foreach ($this->paths ?? (array) config('site.theme_paths', []) as $root) {
            if (! is_string($root) || ! is_dir($root)) {
                continue;
            }
            foreach (glob(rtrim($root, '/').'/*/theme.json') ?: [] as $file) {
                $dir = dirname($file);
                $key = basename($dir);
                if (str_starts_with($key, '_') || preg_match(self::KEY_PATTERN, $key) !== 1) {
                    continue;
                }
                $j = json_decode((string) file_get_contents($file), true);
                if (! is_array($j)) {
                    continue;
                }
                $css = [];
                foreach ((array) ($j['css'] ?? ['tokens.css']) as $rel) {
                    $path = self::inside($dir, (string) $rel, dirname($dir));
                    if ($path !== null) {
                        $css[] = $path;
                    }
                }
                $layout = self::inside($dir, (string) ($j['layout'] ?? 'layout.blade.php'), $dir);
                $out[$key] = [
                    'key' => $key,
                    'dir' => $dir,
                    'name' => (string) ($j['name'] ?? $key),
                    'description' => (string) ($j['description'] ?? ''),
                    'version' => (string) ($j['version'] ?? '1.0.0'),
                    'owner' => (string) ($j['owner'] ?? 'platform'),
                    'price_mode' => (string) ($j['price_mode'] ?? 'free'),
                    'status' => (string) ($j['status'] ?? 'listed'),
                    'is_default' => (bool) ($j['is_default'] ?? false),
                    'dark' => (bool) ($j['dark'] ?? false),
                    'industry' => array_values(array_filter((array) ($j['industry'] ?? []), 'is_string')),
                    'tokens' => is_array($j['tokens'] ?? null) ? $j['tokens'] : [],
                    'customizable' => is_array($j['customizable'] ?? null) ? $j['customizable'] : [],
                    'defaults' => is_array($j['defaults'] ?? null) ? $j['defaults'] : [],
                    'preview' => is_array($j['preview'] ?? null) ? $j['preview'] : [],
                    'css' => $css,
                    'layout' => $layout !== null && is_file($layout) ? $layout : null,
                ] + self::template($j, $dir);
            }
        }
        ksort($out);

        return $this->themes = $out;
    }

    public function get(string $key): ?array
    {
        return $this->all()[$key] ?? null;
    }

    /** 可选用的（没下架的）主题 */
    public function usable(string $key): bool
    {
        $t = $this->get($key);

        return $t !== null && $t['status'] !== 'offline';
    }

    public function defaultKey(): string
    {
        foreach ($this->all() as $k => $t) {
            if ($t['is_default'] && $t['status'] !== 'offline') {
                return $k;
            }
        }
        foreach ($this->all() as $k => $t) {
            if ($t['status'] !== 'offline') {
                return $k;
            }
        }

        return 'steady-blue';
    }

    public function catalog(): array
    {
        return array_values(array_map(static function (array $t): array {
            unset($t['dir'], $t['css'], $t['layout'], $t['sections'], $t['motion'], $t['demo']);

            return $t;
        }, $this->all()));
    }

    /**
     * 官网模板（契约 74）：只认平台自己的主题写的这几个字段，合作伙伴的主题写了也不认。
     * sections 的版式文件只能在本主题目录或共用的 _kit 里，必须是 .blade.php。
     *
     * @return array<string, mixed>
     */
    private static function template(array $j, string $dir): array
    {
        if (($j['owner'] ?? 'platform') !== 'platform' || ($j['template'] ?? false) !== true) {
            return [];
        }
        $views = [];
        foreach ((array) ($j['sections'] ?? []) as $type => $rel) {
            $path = is_string($rel) && str_ends_with($rel, '.blade.php')
                ? (self::inside($dir, $rel, $dir) ?? (is_dir($dir.'/../_kit') ? self::inside($dir, $rel, $dir.'/../_kit') : null)) : null;
            if ($path !== null) {
                $views[(string) $type] = $path;
            }
        }
        $words = static fn (string $k): array => array_values(array_filter((array) ($j[$k] ?? []), 'is_string'));

        return [
            'template' => true,
            'scene' => (string) ($j['scene'] ?? ''),
            'group' => (string) ($j['group'] ?? ''),
            'styles' => $words('styles'),
            'effects' => $words('effects'),
            'sections' => $views,
            'motion' => ($j['motion'] ?? false) === true,
            'demo' => self::inside($dir, (string) ($j['demo'] ?? ''), $dir),
        ];
    }

    /** 相对路径解析，且必须落在 $root 之内（theme.json 里写 ../../etc 不认） */
    private static function inside(string $dir, string $rel, string $root): ?string
    {
        if ($rel === '' || str_contains($rel, "\0")) {
            return null;
        }
        $path = realpath($dir.'/'.$rel);
        $rootReal = realpath($root);
        if ($path === false || $rootReal === false || ! str_starts_with($path, $rootReal.DIRECTORY_SEPARATOR)) {
            return null;
        }

        return $path;
    }
}
