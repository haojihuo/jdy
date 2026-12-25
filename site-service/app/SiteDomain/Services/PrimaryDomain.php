<?php

namespace App\SiteDomain\Services;

use App\SiteDomain\Models\SiteDomain;
use Throwable;

/** 站点真正生效的主域名（模拟的不算）。给 SiteUrls 用：表还没建、查库失败都当没有，不能影响官网渲染。 */
final class PrimaryDomain
{
    public static function of(int $siteId): ?string
    {
        if (! config('site_domain.enabled', false)) {
            return null;
        }
        try {
            $d = SiteDomain::query()->where(['site_id' => $siteId, 'is_primary' => true, 'status' => 'active'])->where('driver', '<>', 'fake')->value('domain');

            return is_string($d) && $d !== '' ? $d : null;
        } catch (Throwable) {
            return null;
        }
    }
}
