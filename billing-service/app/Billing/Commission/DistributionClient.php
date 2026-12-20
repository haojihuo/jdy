<?php

namespace App\Billing\Commission;

use App\Billing\Market\MarketOutbox;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * billing → partner-service：分销人（伙伴主体）当前是否正常、挂哪个企业（推广收益钱包挂在企业上）。官网 Q4（product/29 J6）。
 *
 * GET {partner}/api/v1/internal/partner/distribution/subject?subject_id=（X-Partner-Internal-Token = 公共内部口令，同 AttributionClient）
 * → data: {subject_id, partner_company_id, active:bool, reason?}
 * 连不上 / 非 2xx / 口令没配 → null（调用方退避重试，不当成「不正常」）。
 */
class DistributionClient
{
    /** @return array<string, mixed>|null */
    public function subject(int $subjectId): ?array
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
                ->get($base.'/api/v1/internal/partner/distribution/subject', ['subject_id' => $subjectId]);
        } catch (Throwable $e) {
            Log::warning('billing.distribution.subject_unreachable', ['error' => mb_substr($e->getMessage(), 0, 200)]);

            return null;
        }
        if (! $resp->successful()) {
            Log::warning('billing.distribution.subject_failed', ['status' => $resp->status()]);

            return null;
        }
        $data = $resp->json('data');

        return is_array($data) && array_key_exists('active', $data) ? $data : null;
    }
}
