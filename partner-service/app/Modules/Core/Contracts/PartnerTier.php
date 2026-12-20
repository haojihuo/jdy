<?php

namespace App\Modules\Core\Contracts;

use Carbon\CarbonInterface;

/**
 * 服务商体系 V2 跨包约定（product/20 §3）：N2（推广佣金）读伙伴在某一时刻的合作等级与默认分成比例。
 * 实现：App\Modules\Core\Services\TierEngine（CoreServiceProvider 绑定）。billing 侧走内部 HTTP：
 *   GET /api/v1/internal/partner/tiers/at?subject_id=<主体>&at=<ISO 时间，可省=现在>（internal.token）。
 */
interface PartnerTier
{
    /**
     * 主体在 $at 时刻生效的合作等级（以等级时间线 pt_tier_history 为准）和当时生效的等级配置版本里的比例（万分比，1500 = 15%）。
     * 当时还不是合作伙伴 / 已退出：code = 'NONE'，三个比例都是 0。
     *
     * @return array{code:string, first_rate_bp:int, renew_rate_bp:int, app_rate_bp:int, name:string, rank:int, config_version:int, since:?string}
     */
    public function tierAt(int $subjectId, CarbonInterface $at): array;
}
