<?php

namespace App\Modules\Coop\Ports;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/** 读 billing 企业权益快照（契约 10 §… GET /internal/billing/entitlements/{companyId}），缓存 60 秒 */
final class HttpBillingPort implements BillingPort
{
    public function outreachWeeklyLimit(int $companyId): ?int
    {
        return Cache::remember('coop:bill-outreach:'.$companyId, 60, function () use ($companyId) {
            $url = rtrim((string) config('coop.billing.url'), '/');
            $token = (string) config('coop.billing.token');
            if ($url === '' || $token === '') {
                return null;
            }
            try {
                $res = Http::timeout(3)->withHeaders([
                    'X-Billing-Internal-Token' => $token,
                    'X-Company-Id' => (string) $companyId,
                    'X-User-Id' => '0',
                    'X-Service-Name' => 'partner-service',
                ])->get($url.'/api/v1/internal/billing/entitlements/'.$companyId);
                if (! $res->ok()) {
                    return null;
                }
                $data = $res->json('data') ?? [];
                if (! empty($data['exempt'])) {
                    return -1;
                }
                $m = $data['meters']['partner_outreach_weekly'] ?? null;

                return $m === null ? null : (int) ($m['limit'] ?? 0);
            } catch (\Throwable) {
                return null;
            }
        });
    }
}
