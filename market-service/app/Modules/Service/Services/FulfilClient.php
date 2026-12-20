<?php

namespace App\Modules\Service\Services;

use App\Modules\Core\Support\HttpJson;

/**
 * market → partner-service MarketFulfil 模块（契约 §5.1 P8、P9，子前缀 /internal/partner/market/fulfil/）。
 * 头照契约 §2：X-Partner-Internal-Token、X-Service-Name: market-service。MA 的 PartnerClient 没有 DELETE，这里单独封一层。
 *   cooperation($body)        P8 服务行自动合作 {company_id, subject_id, membership_id?, order_no, line_no, ref} → {cooperation_id, created}
 *   delegationDraft($body)    P9 委托草稿；partner 侧先判委托总开关，关着 → FEATURE_DISABLED {feature:'delegation'}
 *   trialSandbox($body)       试装：建演示沙箱企业 {trial_no, origin_company_id} → {sandbox_company_id}
 *   destroyTrialSandbox($no)  试装：销毁
 */
final class FulfilClient
{
    public function cooperation(array $body): array
    {
        return $this->send('POST', '/cooperations', $body, (int) ($body['company_id'] ?? 0));
    }

    public function delegationDraft(array $body): array
    {
        return $this->send('POST', '/delegation-drafts', $body, (int) ($body['company_id'] ?? 0));
    }

    public function trialSandbox(array $body): array
    {
        return $this->send('POST', '/trial-sandboxes', $body, (int) ($body['origin_company_id'] ?? 0), 90);
    }

    public function destroyTrialSandbox(string $trialNo): array
    {
        return $this->send('DELETE', '/trial-sandboxes/'.rawurlencode($trialNo), [], 0, 60);
    }

    private function send(string $method, string $path, array $body, int $companyId, ?int $timeout = null): array
    {
        return HttpJson::send('partner', $method, config('market.partner.url').'/api/v1/internal/partner/market/fulfil'.$path, [
            'X-Partner-Internal-Token' => (string) config('market.partner.token'),
            'X-Service-Name' => 'market-service',
            'X-Company-Id' => (string) $companyId,
            'X-User-Id' => '0',
        ], $body, $timeout ?? (int) config('market.partner.timeout', 5));
    }
}
