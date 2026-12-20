<?php

namespace App\Modules\Promo;

use App\Modules\Promo\Ports\DirectoryPartnerSource;
use App\Modules\Promo\Ports\PartnerSource;
use App\Modules\Promo\Ports\ReferralBridge;
use App\Modules\Promo\Ports\ReferralPort;
use App\Modules\Promo\Storage\LocalPromoStorage;
use App\Modules\Promo\Storage\OssPromoStorage;
use App\Modules\Promo\Storage\PromoStorage;
use App\Modules\Promo\Zhenyin\ZhenyinClient;
use Illuminate\Support\ServiceProvider;

/**
 * PV · 服务商推广视频（契约 product/19，方案 product/18 §2.1）。A 的 AppServiceProvider 自动注册本类。
 * 配置在 config/promo.php（契约 §3 白名单）。依赖都走端口，测试里换假实现：
 *   PartnerSource（服务商资料，只读）、ReferralPort（PR 包的邀请链接与漏斗）、PromoStorage（成片存储）、ZhenyinClient（帧印）。
 */
final class PromoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ZhenyinClient::class);
        $this->app->bindIf(PartnerSource::class, DirectoryPartnerSource::class, true);
        $this->app->bindIf(ReferralPort::class, ReferralBridge::class, true);
        $this->app->bindIf(PromoStorage::class, static function () {
            return config('promo.storage') === 'oss'
                ? new OssPromoStorage((array) config('promo.oss'))
                : new LocalPromoStorage((string) config('promo.local_root'));
        }, true);
    }
}
