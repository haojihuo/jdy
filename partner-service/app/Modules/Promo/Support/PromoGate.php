<?php

namespace App\Modules\Promo\Support;

use App\Support\PartnerException;

/** 总开关 PARTNER_PROMO_VIDEO_ENABLED（契约 §4，默认 false）：关着时接口一律返回 FEATURE_DISABLED，定时任务空转，菜单不下发 */
final class PromoGate
{
    public static function enabled(): bool
    {
        return (bool) config('promo.enabled');
    }

    public static function assertEnabled(int $status = 403): void
    {
        if (! self::enabled()) {
            throw new PartnerException('FEATURE_DISABLED', '推广视频功能暂未开放', $status, ['feature' => 'promo_video']);
        }
    }
}
