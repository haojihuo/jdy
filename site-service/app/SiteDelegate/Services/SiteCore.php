<?php

namespace App\SiteDelegate\Services;

use App\Site\Models\Site;
use App\Site\Support\SiteActor;
use App\Site\Support\SiteException;
use Throwable;

/**
 * Q3 调 S1 核心的唯一出口（S1-接口 §7 扩展点；S1 的方法名 / 参数名若有调整，只改这里）。
 *   - 站点：App\Site\Models\Site（sites.company_id 唯一）；
 *   - 批准发布：App\Site\Publish\Publisher::publish（按参数名 / 类型注入 site、actor、note，容器补其余依赖）。
 */
class SiteCore
{
    public function siteOf(int $companyId): ?Site
    {
        return $companyId > 0 ? Site::query()->where('company_id', $companyId)->first() : null;
    }

    /** 站点名（伙伴中心列表用）：品牌名 > 企业信息里的公司名 > 空 */
    public function displayName(?Site $site): ?string
    {
        if ($site === null) {
            return null;
        }
        $s = is_array($site->settings) ? $site->settings : [];
        $name = trim((string) ($s['brand']['name'] ?? '')) ?: trim((string) ($s['info']['company'] ?? ''));

        return $name !== '' ? mb_substr($name, 0, 100) : null;
    }

    /**
     * 以 $actor 身份发布站点当前草稿。返回 S1 的结果（版本号尽量取出来）。
     *
     * @return array{version: ?int, raw: mixed}
     */
    public function publish(Site $site, SiteActor $actor, string $note): array
    {
        $cls = 'App\\Site\\Publish\\Publisher';
        if (! class_exists($cls)) {
            throw new SiteException(503, 'SITE_CORE_UNAVAILABLE', '站点发布服务未就绪（S1 Publisher），请稍后再试');
        }
        try {
            $publisher = app($cls);
        } catch (Throwable) {
            throw new SiteException(503, 'SITE_CORE_UNAVAILABLE', '站点发布服务未就绪（S1 Publisher），请稍后再试');
        }
        if (! method_exists($publisher, 'publish')) {
            throw new SiteException(503, 'SITE_CORE_UNAVAILABLE', '站点发布服务未就绪（S1 Publisher），请稍后再试');
        }
        $out = app()->call([$publisher, 'publish'], [
            'site' => $site, Site::class => $site,
            'actor' => $actor, SiteActor::class => $actor,
            'note' => $note,
        ]);

        return ['version' => self::versionOf($out), 'raw' => $out];
    }

    private static function versionOf(mixed $out): ?int
    {
        if (is_object($out)) {
            foreach (['version', 'number'] as $k) {
                if (isset($out->{$k}) && is_numeric($out->{$k})) {
                    return (int) $out->{$k};
                }
            }
        }
        if (is_array($out)) {
            $v = $out['version'] ?? null;
            if (is_numeric($v)) {
                return (int) $v;
            }
            if (is_array($v) && is_numeric($v['version'] ?? null)) {
                return (int) $v['version'];
            }
            if (is_object($v) && isset($v->version) && is_numeric($v->version)) {
                return (int) $v->version;
            }
        }

        return null;
    }
}
