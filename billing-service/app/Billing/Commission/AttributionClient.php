<?php

namespace App\Billing\Commission;

use App\Billing\Market\MarketOutbox;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * billing → partner-service：付款企业在付款时刻的推荐归属 + 伙伴等级（契约 product/20 §3 跨包约定）。
 *
 * GET {partner}/api/v1/internal/partner/commission/attribution?company_id=&at=（X-Partner-Internal-Token = 公共内部口令 internal.token）
 * → data: {attributed:true, subject_id, partner_company_id, binding_id, tier:{code, first_rate_bp, renew_rate_bp, app_rate_bp, source}}
 * → data: {attributed:false, reason:'no_binding'|'orphan'|'unbound'|'bound_after_payment'|'subject_inactive'|...}
 * 连不上 / 5xx / 口令没配 → null（调用方稍后重试，不当成「无归属」）。
 */
class AttributionClient
{
    /** @return array<string, mixed>|null */
    public function lookup(int $companyId, Carbon $at): ?array
    {
        $base = MarketOutbox::partnerBase();
        $token = (string) config('billing.partner.internal_token');
        if ($base === '' || $token === '') {
            return null;
        }
        try {
            $resp = Http::timeout((int) config('billing.partner.timeout', 5))
                ->withHeaders(['X-Partner-Internal-Token' => $token, 'X-Service-Name' => 'billing-service'])
                ->acceptJson()
                ->get($base.'/api/v1/internal/partner/commission/attribution', ['company_id' => $companyId, 'at' => $at->toIso8601String()]);
        } catch (Throwable $e) {
            Log::warning('billing.commission.attribution_unreachable', ['error' => mb_substr($e->getMessage(), 0, 200)]);

            return null;
        }
        if (! $resp->successful()) {
            Log::warning('billing.commission.attribution_failed', ['status' => $resp->status()]);

            return null;
        }
        $data = $resp->json('data');

        return is_array($data) && array_key_exists('attributed', $data) ? $data : null;
    }
}
