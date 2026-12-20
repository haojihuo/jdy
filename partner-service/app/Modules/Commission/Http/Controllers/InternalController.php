<?php

namespace App\Modules\Commission\Http\Controllers;

use App\Modules\Commission\Services\Attribution;
use App\Support\Api;
use App\Support\PartnerException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * billing 计提时调（internal.token，复用公共内部口令）：
 *   GET /api/v1/internal/partner/commission/attribution?company_id=&at=<ISO8601 付款时刻>
 *   → data {attributed:true, subject_id, partner_company_id, binding_id, membership_id, bound_at, tier:{code, first_rate_bp, renew_rate_bp, app_rate_bp, source}}
 *   → data {attributed:false, reason}
 *   等级接口异常 → 503 UPSTREAM_UNAVAILABLE（billing 退避重试，不会按「无归属」处理）。
 * 不看 PARTNER_COMMISSION_ENABLED：计提开关在 billing（BILLING_REFERRAL_COMMISSION_ENABLED）。
 */
final class InternalController
{
    public function __construct(private readonly Attribution $attribution) {}

    public function attribution(Request $r): JsonResponse
    {
        $cid = (int) $r->query('company_id', 0);
        if ($cid <= 0) {
            throw PartnerException::validation(['company_id' => ['required']], '缺少 company_id');
        }
        try {
            $at = $r->query('at') ? Carbon::parse((string) $r->query('at'))->setTimezone((string) config('app.timezone')) : now();
        } catch (Throwable) {
            throw PartnerException::validation(['at' => ['invalid']], 'at 不是合法时间');
        }
        $res = $this->attribution->at($cid, $at);
        if ($res === null) {
            throw PartnerException::upstream('partner-tier', '合作等级暂时取不到，请稍后重试');
        }

        return Api::ok($res);
    }
}
