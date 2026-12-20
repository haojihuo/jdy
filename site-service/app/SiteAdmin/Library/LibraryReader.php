<?php

namespace App\SiteAdmin\Library;

use App\Site\Catalog\SectionRegistry;
use App\Site\Catalog\ThemeRegistry;
use App\Site\Support\SiteException;

/**
 * 主题库 / 区块库 / 行业起稿模板（只读；契约 28 S5）。
 *   - 主题、区块：S1 的 ThemeRegistry / SectionRegistry（S2 目录 resources/themes、resources/sections 的元数据，含 H10 owner / price_mode / status）；
 *   - 行业起稿模板：S4 的 resources/industry/*.json（AI 起稿失败退回的行业默认组合与示例文案），这里原样只读 + 摘要。
 * 不回磁盘路径。上架 / 下架 / 服务商主题审核是下一波（H10 只留口子）。
 */
final class LibraryReader
{
    /** @return list<array<string, mixed>> */
    public function themes(): array
    {
        $out = [];
        foreach ($this->themeRegistry()->all() as $t) {
            $sw = $t['preview']['swatches'] ?? null;
            $out[] = [
                'key' => (string) $t['key'],
                'name' => (string) $t['name'],
                'description' => $t['description'] !== '' ? (string) $t['description'] : null,
                'version' => (string) $t['version'],
                'industry' => array_values($t['industry']),
                'is_default' => (bool) $t['is_default'],
                'dark' => (bool) $t['dark'],
                'owner' => (string) $t['owner'],
                'price_mode' => (string) $t['price_mode'],
                'status' => (string) $t['status'],
                'swatches' => is_array($sw) ? array_values(array_filter($sw, fn ($c) => is_string($c) && preg_match('/^#[0-9a-fA-F]{3,8}$/', $c) === 1)) : [],
                'customizable' => array_values(array_map(fn ($c) => is_array($c) ? (string) ($c['title'] ?? '') : '', (array) $t['customizable'])),
            ];
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    public function sections(): array
    {
        $out = [];
        foreach ($this->sectionRegistry()->all() as $d) {
            $out[] = $this->sectionMeta($d);
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function section(string $type): array
    {
        if (preg_match(SectionRegistry::TYPE_PATTERN, $type) !== 1) {
            throw new SiteException(404, 'SECTION_NOT_FOUND', '没有这个区块');
        }
        $d = $this->sectionRegistry()->get($type);
        if ($d === null) {
            throw new SiteException(404, 'SECTION_NOT_FOUND', '没有这个区块');
        }

        return $this->sectionMeta($d) + ['schema' => $d['schema'], 'fixture' => $d['fixture']];
    }

    /** 预览参数：fixture 去掉 items（条目由渲染器在 gallery 模式下按 fixture 取） */
    public function fixtureProps(string $type): array
    {
        $d = $this->sectionRegistry()->get($type);
        if ($d === null || ! is_array($d['fixture'])) {
            throw new SiteException(404, 'SECTION_NO_FIXTURE', '这个区块没有示例参数（fixture.json），不能预览');
        }
        $fx = $d['fixture'];
        $props = is_array($fx['props'] ?? null) ? $fx['props'] : $fx;
        unset($props['items']);

        return $props;
    }

    public function hasVariant(string $type, string $variant): bool
    {
        $d = $this->sectionRegistry()->get($type);

        return $d !== null && in_array($variant, $d['variants'], true);
    }

    public function hasTheme(string $key): bool
    {
        return $this->themeRegistry()->get($key) !== null;
    }

    /** @return list<array<string, mixed>> */
    public function industries(): array
    {
        $out = [];
        foreach ($this->industryFiles() as $code => $j) {
            $out[] = $this->industryMeta($code, $j, false);
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function industry(string $code): array
    {
        $files = $this->industryFiles();
        if (! isset($files[$code])) {
            throw new SiteException(404, 'INDUSTRY_NOT_FOUND', '没有这个行业模板');
        }

        return $this->industryMeta($code, $files[$code], true);
    }

    /** @return array<string, array<string, mixed>> */
    private function industryFiles(): array
    {
        $dir = resource_path('industry');
        $out = [];
        foreach (glob($dir.'/*.json') ?: [] as $f) {
            $code = basename($f, '.json');
            if (preg_match('/^[a-z][a-z0-9_-]{0,40}$/', $code) !== 1) {
                continue;
            }
            $j = json_decode((string) file_get_contents($f), true);
            if (is_array($j)) {
                $out[$code] = $j;
            }
        }
        ksort($out);

        return $out;
    }

    /** @param  array<string, mixed>  $j */
    private function industryMeta(string $code, array $j, bool $raw): array
    {
        $pages = [];
        $themes = [];
        foreach ((array) ($j['plans'] ?? []) as $i => $plan) {
            if (! is_array($plan)) {
                continue;
            }
            if (is_string($plan['theme'] ?? null)) {
                $themes[] = $plan['theme'];
            }
            $secs = [];
            foreach ((array) ($plan['home'] ?? $plan['sections'] ?? []) as $s) {
                $secs[] = is_array($s) ? implode(' / ', array_map('strval', array_slice($s, 0, 2))) : (string) $s;
            }
            $pages[] = ['key' => 'plan-'.($i + 1), 'title' => (string) ($plan['name'] ?? '方案 '.($i + 1)).(isset($plan['summary']) ? '：'.$plan['summary'] : ''), 'sections' => $secs];
        }
        foreach ((array) ($j['pages'] ?? []) as $k => $p) {
            if (is_array($p)) {
                $pages[] = ['key' => (string) ($p['key'] ?? $k), 'title' => (string) ($p['title'] ?? $k), 'sections' => array_map(
                    fn ($s) => is_array($s) ? (string) ($s['type'] ?? '') : (string) $s, (array) ($p['sections'] ?? []))];
            }
        }
        $aliases = array_values(array_filter((array) ($j['aliases'] ?? []), 'is_string'));
        $cols = array_values(array_filter((array) ($j['default_columns'] ?? []), 'is_string'));
        $desc = trim(($aliases !== [] ? '适用：'.implode('、', $aliases).'。' : '').($cols !== [] ? '默认栏目：'.implode('、', $cols).'。' : ''));

        $out = [
            'code' => $code,
            'name' => (string) ($j['name'] ?? $code),
            'description' => $desc !== '' ? $desc : (isset($j['description']) ? (string) $j['description'] : null),
            'themes' => array_values(array_unique($themes)),
            'pages' => $pages,
        ];
        if ($raw) {
            $out['raw'] = $j;
        }

        return $out;
    }

    /** @param  array<string, mixed>  $d */
    private function sectionMeta(array $d): array
    {
        return [
            'type' => (string) $d['type'],
            'title' => (string) $d['title'],
            'description' => $d['description'] !== '' ? (string) $d['description'] : null,
            'variants' => array_values($d['variants']),
            'collection' => (bool) $d['collection'],
            'site_level' => (bool) ($d['site_level'] ?? false),
            'owner' => (string) ($d['meta']['owner'] ?? 'platform'),
            'price_mode' => (string) ($d['meta']['price_mode'] ?? 'free'),
            'status' => (string) ($d['meta']['status'] ?? 'listed'),
            'has_fixture' => is_array($d['fixture'] ?? null),
            'props' => array_keys((array) ($d['schema']['properties'] ?? [])),
        ];
    }

    private function themeRegistry(): ThemeRegistry
    {
        return app(ThemeRegistry::class);
    }

    private function sectionRegistry(): SectionRegistry
    {
        return app(SectionRegistry::class);
    }
}
