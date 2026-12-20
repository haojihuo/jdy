<?php

namespace App\SiteDelegate\Services;

use App\Site\Support\SiteException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 客户买过的「官网建设」服务单：market-service GET /api/v1/internal/market/site-build/work-orders?company_id=
 * （Q3 在 market app/Modules/Service/SiteBuild 加的内部口；头 X-Market-Internal-Token、X-Service-Name: site-service）。
 * 回 {data: {items: [{wo_no, title, status, owner_partner_id, owner_company_id, final}]}}。
 * 授权只能发给「有这家企业官网建设服务单」的服务商（J5：先有服务单再授权）。
 */
class MarketSiteBuild
{
    /** @return list<array{wo_no: string, title: string, status: string, owner_partner_id: int, owner_company_id: int, final: bool}> */
    public function workOrders(int $companyId): array
    {
        $url = (string) config('site_delegate.market_url', '');
        $token = (string) config('site_delegate.market_internal_token', '');
        if ($url === '' || $token === '' || $companyId <= 0) {
            throw new SiteException(503, 'SITE_DELEGATE_MARKET_UNAVAILABLE', '应用市场服务单查询未配置，暂时不能发起代建授权');
        }
        try {
            $res = Http::timeout((int) config('site_delegate.http_timeout', 4))->connectTimeout(1)->acceptJson()
                ->withHeaders(['X-Market-Internal-Token' => $token, 'X-Service-Name' => 'site-service'])
                ->get($url.'/api/v1/internal/market/site-build/work-orders', ['company_id' => $companyId]);
        } catch (Throwable $e) {
            Log::warning('site_delegate.market_unavailable', ['error' => class_basename($e)]);
            throw new SiteException(503, 'SITE_DELEGATE_MARKET_UNAVAILABLE', '应用市场暂时不可用，请稍后再试');
        }
        $items = $res->json('data.items');
        if (! $res->successful() || ! is_array($items)) {
            throw new SiteException(503, 'SITE_DELEGATE_MARKET_UNAVAILABLE', '应用市场暂时不可用，请稍后再试');
        }
        $out = [];
        foreach ($items as $w) {
            if (! is_array($w) || (string) ($w['wo_no'] ?? '') === '' || (int) ($w['owner_partner_id'] ?? 0) <= 0) {
                continue;
            }
            $out[] = [
                'wo_no' => mb_substr((string) $w['wo_no'], 0, 32),
                'title' => mb_substr((string) ($w['title'] ?? ''), 0, 128),
                'status' => (string) ($w['status'] ?? ''),
                'owner_partner_id' => (int) $w['owner_partner_id'],
                'owner_company_id' => (int) ($w['owner_company_id'] ?? 0),
                'final' => (bool) ($w['final'] ?? false),
            ];
        }

        return $out;
    }
}
