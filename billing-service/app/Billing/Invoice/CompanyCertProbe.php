<?php

namespace App\Billing\Invoice;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * 企业认证状态（专票要求已认证）：问 company-service 的 GET /api/v1/company-cert/me（内部口令 + X-Company-Id / X-User-Id）。
 * 返回 certified / uncertified / unknown（问不到）。问不到时不替企业做决定：申请照收，审核台标「认证状态未核实」，由平台人工核对。
 */
class CompanyCertProbe
{
    public static ?\Closure $fake = null;

    public function status(int $companyId, int $userId): string
    {
        if (self::$fake !== null) {
            return (string) (self::$fake)($companyId);
        }
        if ($companyId <= 0 || $userId <= 0) {
            return 'unknown'; // 应用市场代申请时没有具体用户：交给平台审核时人工核对
        }
        $key = 'billing:invoice:cert:'.$companyId;
        $hit = Cache::get($key);
        if (is_string($hit)) {
            return $hit;
        }
        $status = 'unknown';
        try {
            $req = Http::timeout(max(1, min(5, (int) config('billing.upstream_timeout', 5))))->connectTimeout(1)->acceptJson()
                ->withHeaders(['X-Service-Name' => 'billing-service', 'X-Company-Id' => (string) $companyId, 'X-User-Id' => (string) $userId]);
            $token = (string) config('billing.internal_service_token', '');
            if ($token !== '') {
                $req = $req->withHeaders(['X-Internal-Service-Token' => $token]);
            }
            $res = $req->get(rtrim((string) config('billing.company_url', ''), '/').'/api/v1/company-cert/me');
            if ($res->successful()) {
                $s = (string) ($res->json('certification_status') ?? $res->json('data.certification_status') ?? '');
                $status = in_array($s, ['已认证', '变更待审核'], true) ? 'certified' : ($s !== '' ? 'uncertified' : 'unknown');
            }
        } catch (Throwable) {
            $status = 'unknown';
        }
        Cache::put($key, $status, now()->addMinutes($status === 'unknown' ? 1 : 5));

        return $status;
    }
}
