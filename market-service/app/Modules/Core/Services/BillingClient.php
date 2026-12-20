<?php

namespace App\Modules\Core\Services;

use App\Modules\Core\Support\HttpJson;
use App\Support\MarketException;

/**
 * market → billing（契约 §2、§5.2 MH1–MH9）。头：X-Billing-Internal-Token（= BILLING_MARKET_CALLER_TOKEN，billing.caller:market-service）、
 * X-Company-Id、X-User-Id、X-Service-Name: market-service。路径全部在 /api/v1/internal/billing 下。
 *
 * 方法签名（第 2 波各包直接用）：
 *   createOrder(int $companyId, int $userId, array $body): array      MH1 建单，body 见 Trade\Services\Orders::billingBody；返回 {order_no, status, cashier?}
 *   getOrder(int $companyId, string $billingNo): array                 MH1 反查 {order_no, status, paid_cents, paid_at, ref_id, pay_parts?}
 *   closeOrder(int $companyId, string $billingNo, string $reason, bool $onlyExpired): array   $onlyExpired：超时关单，没到期 / 回单在审 billing 回 409 ORDER_NOT_EXPIRED
 *   refund(int $companyId, string $billingNo, array $body): array      MH3 {idempotency_key, lines:[{line_no, amount_cents}], reason, reason_kind?, after_sale_no?, operator_id, approver_id?} → {refund_no, status: PENDING|REFUNDED|REJECTED}
 *   refunds(int $companyId, string $billingNo): array                  MH3 退款列表（回调反查）
 *   autoPay(int $companyId, string $billingNo): array                  MH5 自动续费代扣
 *   checkBatch(int $companyId, array $items): array                     MH4 {items:[{key, amount}]} → {ok, items:[{key, ok, limit, used, need, data?}]}
 *   settlementItems(array $items): array                                MH6 批量写结算明细（idempotency_key = order_no:line_no:partner_id:milestone_no:type；最后一条带 line_final）
 *   settlementHold / settlementRelease(array $body{order_no, line_no?, hold_ref}) / settlementReverse(array $body{order_no, line_no, basis_cents|ratio_bp, idempotency_key, refund_no?, reason?})
 *   isFinance(int $companyId, int $userId, string $role): bool          财务管理员判断（D8，role = X-Company-Role），失败按 false
 *   compensationRecover(array $body): array                             K5 先行赔付向伙伴追偿（settlement-items/compensation-recover）
 */
final class BillingClient
{
    public function createOrder(int $companyId, int $userId, array $body): array
    {
        return $this->send('POST', '/market/orders', $companyId, $body, $userId);
    }

    public function getOrder(int $companyId, string $billingNo): array
    {
        return $this->send('GET', '/market/orders/'.rawurlencode($billingNo), $companyId);
    }

    /**
     * 建单应答丢了、手里没有 billing 单号时：按市场单号（MO… / MP…，建单幂等键）反查，只查不建。
     * null = billing 明确没有这张单；连不上、报错、空结果、不是 billing 自己回的 404 一律抛错，调用方不能当成「没有」。
     */
    public function findByMarketNo(int $companyId, string $marketNo): ?array
    {
        try {
            $v = $this->getOrder($companyId, $marketNo);
        } catch (MarketException $e) {
            if ($e->errorCode === 'UPSTREAM_NOT_SUPPORTED' && ($e->data['upstream_code'] ?? null) === 'NOT_FOUND') {
                return null;
            }
            throw $e;
        }
        if ((string) ($v['order_no'] ?? '') === '') {
            throw MarketException::upstream('billing');
        }

        return $v;
    }

    public function closeOrder(int $companyId, string $billingNo, string $reason, bool $onlyExpired = false): array
    {
        return $this->send('POST', '/market/orders/'.rawurlencode($billingNo).'/close', $companyId, ['reason' => $reason, 'only_expired' => $onlyExpired]);
    }

    public function refund(int $companyId, string $billingNo, array $body): array
    {
        return $this->send('POST', '/market/orders/'.rawurlencode($billingNo).'/refunds', $companyId, $body, (int) ($body['operator_id'] ?? 0));
    }

    public function checkBatch(int $companyId, array $items): array
    {
        return $this->send('POST', '/check-batch', $companyId, ['company_id' => $companyId, 'items' => array_values($items)]);
    }

    public function settlementItems(array $items): array
    {
        return $this->send('POST', '/settlement-items', 0, ['items' => array_values($items)]);
    }

    /** @param  array{order_no:string, line_no?:int, hold_ref:string}  $body */
    public function settlementHold(array $body): array
    {
        return $this->send('POST', '/settlement-items/hold', 0, $body);
    }

    /** @param  array{order_no:string, line_no?:int, hold_ref:string}  $body */
    public function settlementRelease(array $body): array
    {
        return $this->send('POST', '/settlement-items/release', 0, $body);
    }

    /** MH5 自动续费代扣：只认建单时 auto_renew = true 的 MARKET_RENEW 单，只扣现金，余额不足 402 */
    public function autoPay(int $companyId, string $billingNo): array
    {
        return $this->send('POST', '/market/orders/'.rawurlencode($billingNo).'/auto-pay', $companyId);
    }

    /** 某单的全部退款（回调到达后反查用）→ {items:[{refund_no, idempotency_key, status, amount_cents, ...}]} */
    public function refunds(int $companyId, string $billingNo): array
    {
        return $this->send('GET', '/market/orders/'.rawurlencode($billingNo).'/refunds', $companyId);
    }

    public function settlementReverse(array $body): array
    {
        return $this->send('POST', '/settlement-items/reverse', 0, $body);
    }

    /** K5：{idempotency_key, amount_cents, compensation_no, reason, order_no, line_no}；billing 登记 COMPENSATION 欠款并按 抵下期 → 保证金 → 应付 → 违约账单 追 */
    public function compensationRecover(array $body): array
    {
        return $this->send('POST', '/settlement-items/compensation-recover', 0, $body);
    }

    public function isFinance(int $companyId, int $userId, string $role = ''): bool
    {
        try {
            $d = $this->send('GET', '/market/finance-check?'.http_build_query(['company_id' => $companyId, 'user_id' => $userId, 'role' => $role]), $companyId, [], $userId);

            return (bool) ($d['finance'] ?? false);
        } catch (MarketException) {
            return false;
        }
    }

    public function send(string $method, string $path, int $companyId, array $body = [], int $userId = 0): array
    {
        return HttpJson::send('billing', $method, config('market.billing.url').'/api/v1/internal/billing'.$path, [
            'X-Billing-Internal-Token' => (string) config('market.billing.token'),
            'X-Company-Id' => (string) $companyId,
            'X-User-Id' => (string) $userId,
            'X-Service-Name' => 'market-service',
        ], $body, (int) config('market.billing.timeout', 8));
    }
}
