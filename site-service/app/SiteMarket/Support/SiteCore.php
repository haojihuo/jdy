<?php

namespace App\SiteMarket\Support;

use App\Site\Models\Site;
use App\Site\Support\SiteActor;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Q5 调 S1 的唯一出口（S1-接口 §7）。S1 的服务方法名若与这里探测的不同，只改本类。
 *   - 站点：sites.company_id 唯一（H4），按企业号取；
 *   - 草稿配置：App\Site\SiteService::draftConfig/config，没有就按 S1-接口 §6 的存法（settings + theme + site_pages）拼；
 *   - 换主题：App\Site\SiteService::updateSettings($site, $actor, $patch, $revision)（校验、乐观锁都在 S1 里）；
 *     S1 没有这个方法时返回 null，由前端用企业端 PATCH /website/site/settings 落库。
 */
class SiteCore
{
    public function siteOf(int $companyId): ?Site
    {
        if ($companyId <= 0) {
            return null;
        }

        return Site::query()->where('company_id', $companyId)->first();
    }

    /** @return array<string, mixed> */
    public function draftConfig(Site $site): array
    {
        $svc = $this->service('App\\Site\\SiteService');
        foreach (['draftConfig', 'config', 'currentConfig'] as $m) {
            if ($svc !== null && method_exists($svc, $m)) {
                try {
                    $cfg = $svc->{$m}($site);
                    if (is_array($cfg)) {
                        return $cfg;
                    }
                } catch (Throwable) {
                    break;
                }
            }
        }
        $settings = is_array($site->settings) ? $site->settings : [];
        $pages = [];
        foreach (DB::table('site_pages')->where('site_id', $site->id)->orderBy('sort')->orderBy('id')->get() as $p) {
            $pages[] = [
                'key' => (string) $p->key,
                'title' => (string) $p->title,
                'path' => (string) $p->path,
                'visible' => (bool) $p->visible,
                'seo' => is_string($p->seo) ? (json_decode($p->seo, true) ?: []) : [],
                'sections' => is_string($p->sections) ? (json_decode($p->sections, true) ?: []) : [],
            ];
        }
        unset($settings['pages']);

        return ['schema' => 1, 'theme' => (string) $site->theme] + $settings + ['pages' => $pages];
    }

    /**
     * 以操作者身份换主题（S1 SiteService::updateSettings($site, $actor, $patch, $revision)：校验 + 乐观锁 + 审计都在 S1）；
     * $patch = ['theme' => …]，字体不在新主题可选范围时另带去掉 font 的 brand。S1 没有可调的方法时返回 null。
     *
     * @param  array<string, mixed>  $patch
     * @return array<string, mixed>|null {revision}
     */
    public function applySettings(Site $site, array $patch, SiteActor $actor, ?int $revision): ?array
    {
        $svc = $this->service('App\\Site\\SiteService');
        if ($svc === null || ! method_exists($svc, 'updateSettings')) {
            return null;
        }
        $out = $svc->updateSettings($site, $actor, $patch, $revision);
        $rev = $out instanceof Site ? (int) $out->revision : (is_array($out) ? (int) ($out['revision'] ?? 0) : (int) ($site->fresh()?->revision ?? 0));

        return ['revision' => $rev];
    }

    /** 配置里用到的区块类型（页面区块 + 站点头尾） @return list<string> */
    public static function usedSectionTypes(array $config): array
    {
        $types = [];
        foreach (['header', 'footer'] as $k) {
            if (is_array($config[$k] ?? null) && is_string($config[$k]['type'] ?? null)) {
                $types[] = $config[$k]['type'];
            }
        }
        $pages = is_array($config['pages'] ?? null) ? $config['pages'] : [];
        foreach ($pages as $pk => $page) {
            if (! is_array($page)) {
                continue;
            }
            foreach ((array) ($page['sections'] ?? []) as $sec) {
                if (is_array($sec) && is_string($sec['type'] ?? null)) {
                    $types[] = $sec['type'];
                }
            }
        }

        return array_values(array_unique($types));
    }

    /** 区块类型 → 用到它的页面标题（编辑器「授权已过期」提示用） @return array<string, list<string>> */
    public static function sectionPages(array $config): array
    {
        $out = [];
        foreach ((array) ($config['pages'] ?? []) as $pk => $page) {
            if (! is_array($page)) {
                continue;
            }
            $title = (string) ($page['title'] ?? (is_string($pk) ? $pk : ($page['key'] ?? '')));
            foreach ((array) ($page['sections'] ?? []) as $sec) {
                if (is_array($sec) && is_string($sec['type'] ?? null) && ! in_array($title, $out[$sec['type']] ?? [], true)) {
                    $out[$sec['type']][] = $title;
                }
            }
        }

        return $out;
    }

    private function service(string $class): ?object
    {
        if (! class_exists($class)) {
            return null;
        }
        try {
            return app($class);
        } catch (Throwable) {
            return null;
        }
    }
}
