<?php

namespace App\Modules\Core\Services;

use App\Modules\Core\Support\HttpJson;

/**
 * market → partner（契约 §2：X-Partner-Internal-Token、X-Service-Name: market-service）。路径在 /api/v1/internal/partner 下。
 *   events(array $events): array                      MZ7 评分事件 [{event_uid, type, payload}]（经 Outbox 'PARTNER_EVENT' 投）
 *   registerObligation(array $body): array            P7 卖家售后义务 {membership_id, kind, ref, title, deadline_at} → {id}
 *   resolveObligation(int $id, string $note): array
 *   sellerContext(int $companyId, int $userId): array P1（MB 实现）
 *   get(string $path) / post(string $path, array $body)  其他内部口（作品同意等，MB 实现）
 */
final class PartnerClient
{
    public function events(array $events): array
    {
        return $this->post('/events', ['events' => array_values($events)]);
    }

    public function registerObligation(array $body): array
    {
        return $this->post('/obligations', $body);
    }

    public function resolveObligation(int $id, string $note): array
    {
        return $this->post('/obligations/'.$id.'/resolve', ['note' => $note]);
    }

    public function sellerContext(int $companyId, int $userId): array
    {
        return $this->get('/market/seller-context?company_id='.$companyId.'&user_id='.$userId);
    }

    public function get(string $path, int $companyId = 0): array
    {
        return $this->send('GET', $path, [], $companyId);
    }

    public function post(string $path, array $body, int $companyId = 0): array
    {
        return $this->send('POST', $path, $body, $companyId);
    }

    private function send(string $method, string $path, array $body, int $companyId): array
    {
        return HttpJson::send('partner', $method, config('market.partner.url').'/api/v1/internal/partner'.$path, [
            'X-Partner-Internal-Token' => (string) config('market.partner.token'),
            'X-Service-Name' => 'market-service',
            'X-Company-Id' => (string) $companyId,
            'X-User-Id' => '0',
        ], $body, (int) config('market.partner.timeout', 5));
    }
}
