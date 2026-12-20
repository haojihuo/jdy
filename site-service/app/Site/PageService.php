<?php

namespace App\Site;

use App\Site\Catalog\SectionRegistry;
use App\Site\Config\Formats;
use App\Site\Models\Site;
use App\Site\Support\SiteActor;
use App\Site\Support\SiteException;
use Illuminate\Support\Str;

/**
 * 页面与区块实例 CRUD（S1-接口 §8）。每个操作都是「读整份配置 → 改一处 → SiteService::saveConfig」：
 * 所以每次都过同一个校验器（H7），也天然带乐观锁。返回 [Site, 改动的对象]。
 */
class PageService
{
    public function __construct(
        private readonly SiteService $sites,
        private readonly SectionRegistry $sections,
        private readonly \App\Site\Config\ConfigValidator $validator,
    ) {}

    /** @return array{0: Site, 1: array<string, mixed>} */
    public function addPage(Site $site, SiteActor $actor, array $input, ?int $revision): array
    {
        $config = $this->sites->config($site);
        $key = (string) ($input['key'] ?? '');
        foreach ($config['pages'] as $p) {
            if ($p['key'] === $key) {
                throw new SiteException(409, 'SITE_PAGE_EXISTS', '页面标识已存在');
            }
        }
        $page = [
            'key' => $key,
            'title' => (string) ($input['title'] ?? ''),
            'path' => (string) ($input['path'] ?? $key),
            'template' => (string) ($input['template'] ?? 'single'),
            'visible' => (bool) ($input['visible'] ?? true),
            'seo' => is_array($input['seo'] ?? null) ? $input['seo'] : [],
            'sections' => is_array($input['sections'] ?? null) ? $input['sections'] : [],
        ];
        $config['pages'][] = $page;
        $site = $this->sites->saveConfig($site, $actor, $config, $revision);

        return [$site, $this->page($site, $key)];
    }

    /** @return array{0: Site, 1: array<string, mixed>} */
    public function updatePage(Site $site, SiteActor $actor, string $key, array $patch, ?int $revision): array
    {
        $config = $this->sites->config($site);
        $i = $this->pageIndex($config, $key);
        foreach (['title', 'path', 'visible', 'seo', 'template', 'banner'] as $k) {
            if (array_key_exists($k, $patch)) {
                $config['pages'][$i][$k] = $patch[$k];
            }
        }
        if ($key === 'home' && array_key_exists('visible', $patch) && ! $patch['visible']) {
            throw new SiteException(422, 'SITE_HOME_REQUIRED', '首页不能隐藏');
        }
        $site = $this->sites->saveConfig($site, $actor, $config, $revision);

        return [$site, $this->page($site, $key)];
    }

    public function deletePage(Site $site, SiteActor $actor, string $key, ?int $revision): Site
    {
        if ($key === 'home') {
            throw new SiteException(422, 'SITE_HOME_REQUIRED', '首页不能删除');
        }
        $config = $this->sites->config($site);
        $i = $this->pageIndex($config, $key);
        array_splice($config['pages'], $i, 1);
        // 导航里指向它的项一并去掉（否则校验会报死链）
        $hits = fn (array $n): bool => preg_match('/^page:'.preg_quote($key, '/').'(#|$)/', (string) ($n['link'] ?? '')) === 1;
        $nav = [];
        foreach ((array) ($config['nav'] ?? []) as $n) {
            if ($hits($n)) {
                continue;
            }
            if (isset($n['children'])) {
                $n['children'] = array_values(array_filter((array) $n['children'], fn ($c) => ! $hits((array) $c)));
                if ($n['children'] === []) {
                    unset($n['children']);
                }
            }
            $nav[] = $n;
        }
        $config['nav'] = $nav;
        // 还有区块 / 页头页脚链到它：不让删（主动制造死链），先改掉再删。整站保存对死链只告警，这里单独拦。
        $dead = $this->validator->deadLinks($config, [$key]);
        if ($dead !== []) {
            throw SiteException::invalid($dead, '还有内容链接到这个页面，先改掉这些链接再删除：'.$dead[0]['path']);
        }

        return $this->sites->saveConfig($site, $actor, $config, $revision);
    }

    /** @param  list<string>  $keys */
    public function reorderPages(Site $site, SiteActor $actor, array $keys, ?int $revision): Site
    {
        $config = $this->sites->config($site);
        $byKey = [];
        foreach ($config['pages'] as $p) {
            $byKey[$p['key']] = $p;
        }
        if (count($keys) !== count($byKey) || array_diff($keys, array_keys($byKey)) !== []) {
            throw new SiteException(422, 'SITE_INVALID', '排序要包含全部页面', ['errors' => [['path' => 'keys', 'code' => 'bad_order', 'message' => '排序要包含全部页面']]]);
        }
        $config['pages'] = array_map(fn ($k) => $byKey[$k], array_values($keys));

        return $this->sites->saveConfig($site, $actor, $config, $revision);
    }

    /** @return array{0: Site, 1: array<string, mixed>} */
    public function addSection(Site $site, SiteActor $actor, string $pageKey, array $input, ?int $revision): array
    {
        $config = $this->sites->config($site);
        $i = $this->pageIndex($config, $pageKey);
        $type = (string) ($input['type'] ?? '');
        $def = $this->sections->get($type);
        if ($def === null) {
            throw SiteException::invalid([['path' => 'type', 'code' => 'unknown_section', 'message' => '不认识的区块类型']]);
        }
        $id = $this->newSectionId($config);
        $variant = (string) ($input['variant'] ?? $def['variants'][0]);
        $sec = [
            'id' => $id,
            'type' => $type,
            'variant' => $variant,
            'visible' => (bool) ($input['visible'] ?? true),
            'props' => is_array($input['props'] ?? null) ? $input['props'] : \App\Site\Catalog\SectionRegistry::initialProps($def, $variant),
        ];
        if (isset($input['source']) && is_array($input['source'])) {
            $sec['source'] = $input['source'];
        }
        $pos = count($config['pages'][$i]['sections']);
        if (isset($input['after']) && is_string($input['after'])) {
            foreach ($config['pages'][$i]['sections'] as $j => $s) {
                if ($s['id'] === $input['after']) {
                    $pos = $j + 1;
                }
            }
        } elseif (array_key_exists('after', $input) && $input['after'] === null) {
            $pos = 0;
        }
        array_splice($config['pages'][$i]['sections'], $pos, 0, [$sec]);
        $site = $this->sites->saveConfig($site, $actor, $config, $revision);

        return [$site, $this->section($site, $pageKey, $id)];
    }

    /** @return array{0: Site, 1: array<string, mixed>} */
    public function updateSection(Site $site, SiteActor $actor, string $pageKey, string $id, array $patch, ?int $revision): array
    {
        $config = $this->sites->config($site);
        [$i, $j] = $this->sectionIndex($config, $pageKey, $id);
        foreach (['variant', 'props', 'visible', 'source'] as $k) {
            if (array_key_exists($k, $patch)) {
                if ($k === 'source' && $patch[$k] === null) {
                    unset($config['pages'][$i]['sections'][$j]['source']);
                } else {
                    $config['pages'][$i]['sections'][$j][$k] = $patch[$k];
                }
            }
        }
        $site = $this->sites->saveConfig($site, $actor, $config, $revision);

        return [$site, $this->section($site, $pageKey, $id)];
    }

    public function deleteSection(Site $site, SiteActor $actor, string $pageKey, string $id, ?int $revision): Site
    {
        $config = $this->sites->config($site);
        [$i, $j] = $this->sectionIndex($config, $pageKey, $id);
        array_splice($config['pages'][$i]['sections'], $j, 1);

        return $this->sites->saveConfig($site, $actor, $config, $revision);
    }

    /** @param  list<string>  $ids */
    public function reorderSections(Site $site, SiteActor $actor, string $pageKey, array $ids, ?int $revision): Site
    {
        $config = $this->sites->config($site);
        $i = $this->pageIndex($config, $pageKey);
        $byId = [];
        foreach ($config['pages'][$i]['sections'] as $s) {
            $byId[$s['id']] = $s;
        }
        if (count($ids) !== count($byId) || array_diff($ids, array_keys($byId)) !== []) {
            throw new SiteException(422, 'SITE_INVALID', '排序要包含本页全部区块', ['errors' => [['path' => 'ids', 'code' => 'bad_order', 'message' => '排序要包含本页全部区块']]]);
        }
        $config['pages'][$i]['sections'] = array_map(fn ($k) => $byId[$k], array_values($ids));

        return $this->sites->saveConfig($site, $actor, $config, $revision);
    }

    public function page(Site $site, string $key): array
    {
        $config = $this->sites->config($site);

        return $config['pages'][$this->pageIndex($config, $key)];
    }

    public function section(Site $site, string $pageKey, string $id): array
    {
        $config = $this->sites->config($site);
        [$i, $j] = $this->sectionIndex($config, $pageKey, $id);

        return $config['pages'][$i]['sections'][$j];
    }

    private function pageIndex(array $config, string $key): int
    {
        foreach ($config['pages'] as $i => $p) {
            if ($p['key'] === $key) {
                return $i;
            }
        }

        throw new SiteException(404, 'SITE_PAGE_NOT_FOUND', '页面不存在');
    }

    /** @return array{0: int, 1: int} */
    private function sectionIndex(array $config, string $pageKey, string $id): array
    {
        $i = $this->pageIndex($config, $pageKey);
        foreach ($config['pages'][$i]['sections'] as $j => $s) {
            if ($s['id'] === $id) {
                return [$i, $j];
            }
        }

        throw new SiteException(404, 'SITE_SECTION_NOT_FOUND', '区块不存在');
    }

    private function newSectionId(array $config): string
    {
        $used = [];
        foreach ($config['pages'] as $p) {
            foreach ($p['sections'] as $s) {
                $used[$s['id']] = true;
            }
        }
        do {
            $id = 's'.strtolower(Str::random(6));
        } while (isset($used[$id]) || preg_match(Formats::SECTION_ID, $id) !== 1);

        return $id;
    }
}
