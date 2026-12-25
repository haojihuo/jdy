<?php

namespace App\SiteDomain\Cdn;

use Illuminate\Support\Facades\Cache;

/** 同一个 CDN 网站（共用一个网站时 = 所有企业）同一时刻只有一个写操作：certificate_ids 是整体替换，并发会互相覆盖。 */
final class CdnLock
{
    public static function run(string $driver, string $scope, \Closure $fn, ?int $wait = null): mixed
    {
        // 单次最多十来个请求 × 20 秒
        $lock = Cache::lock('sitedom:cdn:'.$driver.':'.$scope, 600);
        $end = microtime(true) + min($wait ?? PHP_INT_MAX, (int) config('site_domain.cdn_lock_wait', 15));
        while (! $lock->get()) {
            if (microtime(true) >= $end) {
                throw new CdnError('CDN_BUSY', '同一个 CDN 网站正在被修改，稍后再来', true);
            }
            usleep(200000);
        }
        try {
            return $fn();
        } finally {
            $lock->release();
        }
    }
}
