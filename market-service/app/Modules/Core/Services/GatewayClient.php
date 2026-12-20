<?php

namespace App\Modules\Core\Services;

use App\Modules\Core\Support\HttpJson;

/**
 * market → 网关内部口（MG）：授权状态变化后作废网关的运行时快照缓存（契约 §4.3 ①）。
 * 地址 MARKET_GATEWAY_INTERNAL_URL（如 http://127.0.0.1:8081），头 X-Market-Gateway-Token。没配地址 = 只等网关 60 秒 TTL。
 * 只经 Outbox 'GATEWAY_CACHE_BUST' 调，失败重试，不阻塞业务。
 */
final class GatewayClient
{
    public function cacheBust(int $companyId): void
    {
        $base = (string) config('market.gateway.url');
        if ($base === '') {
            return;
        }
        HttpJson::send('gateway', 'POST', $base.'/api/v1/internal/market/cache-bust', [
            // MG.md §4：直连网关 8081，认 MARKET_INTERNAL_TOKEN；不带任何反代头（带了网关返回 404）
            'X-Market-Internal-Token' => (string) config('market.internal_token'),
            'X-Service-Name' => 'market-service',
        ], ['company_id' => $companyId], (int) config('market.gateway.timeout', 3));
    }
}
