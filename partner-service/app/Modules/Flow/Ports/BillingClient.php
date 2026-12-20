<?php

namespace App\Modules\Flow\Ports;

use App\Modules\Flow\Support\FlowException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * 调 billing 内部接口（契约 §2：X-Billing-Internal-Token、X-Company-Id、X-User-Id、X-Service-Name）。
 * 用到：H1 建单 / 查单 / 关单、H3 类型化钱包、H10 消费汇总、权益快照。
 */
class BillingClient
{
    /** @return array{status:int, body:array<string, mixed>} */
    public function call(string $method, string $path, array $payload = [], int $companyId = 0, int $userId = 0): array
    {
        $url = rtrim((string) config('partner.billing.url'), '/').$path;
        $req = Http::timeout((int) config('partner.billing.timeout', 8))->acceptJson()->withHeaders([
            'X-Billing-Internal-Token' => (string) config('partner.billing.internal_token'),
            'X-Company-Id' => (string) $companyId,
            'X-User-Id' => (string) $userId,
            'X-Service-Name' => 'partner-service',
        ]);
        try {
            /** @var Response $resp */
            $resp = match (strtoupper($method)) {
                'GET' => $req->get($url, $payload),
                'DELETE' => $req->delete($url, $payload),
                'PUT' => $req->put($url, $payload),
                default => $req->post($url, $payload),
            };
        } catch (\Throwable $e) {
            throw FlowException::upstream('billing', 'billing 不可用：'.$e->getMessage());
        }
        $body = $resp->json();

        return ['status' => $resp->status(), 'body' => is_array($body) ? $body : []];
    }

    /** 成功返回 data，失败抛 503（上层决定是否降级） @return array<string, mixed> */
    public function data(string $method, string $path, array $payload = [], int $companyId = 0): array
    {
        $r = $this->call($method, $path, $payload, $companyId);
        if ($r['status'] >= 300 || ($r['body']['code'] ?? 'OK') !== 'OK') {
            throw FlowException::upstream('billing', (string) ($r['body']['message'] ?? 'billing 返回 '.$r['status']));
        }

        return is_array($r['body']['data'] ?? null) ? $r['body']['data'] : [];
    }

    /** H10 企业消费汇总 */
    public function summary(int $companyId): array
    {
        return $this->data('GET', '/api/v1/internal/billing/companies/'.$companyId.'/summary', [], $companyId);
    }

    /** 权益快照（is_trial、meters[key].used） */
    public function entitlements(int $companyId): array
    {
        return $this->data('GET', '/api/v1/internal/billing/entitlements/'.$companyId, [], $companyId);
    }

    /** H3 类型化钱包余额 */
    public function typedWallets(int $companyId): array
    {
        return $this->data('GET', '/api/v1/internal/billing/typed-wallets/'.$companyId, [], $companyId);
    }

    /** H1 查单 */
    public function order(string $orderNo, int $companyId): array
    {
        return $this->data('GET', '/api/v1/internal/billing/orders/'.rawurlencode($orderNo), [], $companyId);
    }

    /**
     * 没有 billing 单号时按我方单号（建单幂等键）反查，只查不建。
     * null = billing 明确回「没有这张单」；连不上、报错、旧版没这个接口、应答不完整一律抛错，不能当成「没有」。
     */
    public function orderByPayNo(string $payNo, int $companyId): ?array
    {
        $d = $this->data('GET', '/api/v1/internal/billing/orders-by-key', ['idempotency_key' => $payNo], $companyId);
        if (($d['found'] ?? null) === false) {
            return null;
        }
        $o = $d['order'] ?? null;
        if (($d['found'] ?? null) !== true || ! is_array($o) || (string) ($o['order_no'] ?? '') === '' || (string) ($o['idempotency_key'] ?? '') !== $payNo) {
            throw FlowException::upstream('billing', 'billing 反查订单的应答不完整');
        }

        return $o;
    }

    /** H1 关单（已关的重复关也成功；已付的抛错） */
    public function closeOrder(string $orderNo, int $companyId, string $reason): array
    {
        return $this->data('POST', '/api/v1/internal/billing/orders/'.rawurlencode($orderNo).'/close', ['company_id' => $companyId, 'reason' => $reason], $companyId);
    }
}
