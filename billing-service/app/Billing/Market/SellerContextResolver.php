<?php

namespace App\Billing\Market;

use App\Billing\Support\BillingException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * 伙伴端结算接口的身份解析（product/15 §3：伙伴身份由 billing 调 MB 的 seller-context 解析；§4.3：不收前端传的伙伴 id）。
 *
 * GET {partner-service}/api/v1/internal/partner/market/seller-context?company_id&user_id（X-Partner-Internal-Token），
 * 认 data.subject_id / data.partner_subject_id / data.subject.id 三种写法（MB 第 2 波才交付，形状以 MB 交接单为准）。
 * 成功结果缓存 seller_context_ttl 秒（默认 60）；不是伙伴 → 403 NOT_A_PARTNER；partner-service 不可用 → 503 UPSTREAM_UNAVAILABLE（钱相关，fail-closed）。
 */
class SellerContextResolver
{
    /** @return array{subject_id:int, company_id:int, raw:array<string,mixed>} */
    public function resolve(int $companyId, int $userId): array
    {
        $key = 'billing:seller-ctx:'.$companyId.':'.$userId;
        $hit = Cache::get($key);
        if (is_array($hit)) {
            return $hit;
        }
        $base = MarketOutbox::partnerBase();
        $token = (string) config('billing.partner.internal_token');
        $fail = new BillingException('UPSTREAM_UNAVAILABLE', '合作伙伴服务暂时不可用，请稍后再试', 503, ['service' => 'partner-service']);
        if ($base === '' || $token === '') {
            throw $fail;
        }
        try {
            $resp = Http::timeout((int) config('billing.partner.timeout', 5))
                ->withHeaders(['X-Partner-Internal-Token' => $token, 'X-Service-Name' => 'billing-service'])
                ->acceptJson()
                ->get($base.'/api/v1/internal/partner/market/seller-context', ['company_id' => $companyId, 'user_id' => $userId]);
        } catch (Throwable) {
            throw $fail;
        }
        if ($resp->status() === 404 || $resp->status() === 403) {
            throw new BillingException('NOT_A_PARTNER', '当前企业不是合作伙伴（或没有市场卖家身份）', 403);
        }
        if (! $resp->successful()) {
            throw $fail;
        }
        $data = $resp->json('data');
        $data = is_array($data) ? $data : [];
        $sid = (int) ($data['subject_id'] ?? $data['partner_subject_id'] ?? ($data['subject']['id'] ?? 0));
        if ($sid <= 0) {
            throw new BillingException('NOT_A_PARTNER', '当前企业不是合作伙伴（或没有市场卖家身份）', 403);
        }
        $out = ['subject_id' => $sid, 'company_id' => $companyId, 'raw' => $data];
        Cache::put($key, $out, (int) config('billing.settlement.seller_context_ttl', 60));

        return $out;
    }
}
