<?php

namespace App\Modules\Core\Services;

use App\Support\PartnerException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * partner-service → billing 内部接口（契约 §2 第三条、§5 H1–H10）。头：X-Billing-Internal-Token、X-Company-Id、X-User-Id、X-Service-Name。
 *
 * 错误处理：billing 回 {code, message, data} 的业务错误原样转成 PartnerException（契约 §2：billing 的码原样透传）；
 * 连不上 / 5xx 抛 UPSTREAM_UNAVAILABLE {service:'billing'}。调用方决定是直接失败（付款类）还是进 pt_outbox 重试（生效类）。
 *
 * 标「契约外」的几个接口契约 §5 没写，已在交接单「需要别的包配合」里提给 H；H 没实现时它们回 404，调用方按「暂不支持」降级。
 */
class BillingClient
{
    // ---- H1 订单 ----

    /**
     * 建单。$body：type(PARTNER_FEE|PENALTY|WALLET_TOPUP)、sub_type、amount_cents、title、ref_type、ref_id、target_wallet_type、lines[]、idempotency_key（= 我方单号）
     *
     * @return array<string, mixed> 至少含 order_no、status
     */
    public function createOrder(int $companyId, array $body, int $userId = 0): array
    {
        return $this->send('POST', '/orders', $companyId, $body, $userId);
    }

    public function getOrder(int $companyId, string $orderNo): array
    {
        return $this->send('GET', '/orders/'.rawurlencode($orderNo), $companyId);
    }

    /**
     * 建单应答丢了、手里没有 billing 单号时：按我方单号（建单幂等键）反查，只查不建。
     * null = billing 明确回「没有这张单」；连不上、报错、旧版 billing 没这个接口、应答不完整一律抛错，调用方不能当成「没有」。
     */
    public function findByRequestNo(int $companyId, string $requestNo): ?array
    {
        $d = $this->send('GET', '/orders-by-key?'.http_build_query(['idempotency_key' => $requestNo]), $companyId);
        if (($d['found'] ?? null) === false) {
            return null;
        }
        $o = $d['order'] ?? null;
        if (($d['found'] ?? null) !== true || ! is_array($o) || (string) ($o['order_no'] ?? '') === '' || (string) ($o['idempotency_key'] ?? '') !== $requestNo) {
            throw PartnerException::upstream('billing', 'billing 反查订单的应答不完整');
        }

        return $o;
    }

    public function closeOrder(int $companyId, string $orderNo, string $reason = ''): array
    {
        return $this->send('POST', '/orders/'.rawurlencode($orderNo).'/close', $companyId, ['reason' => $reason]);
    }

    /**
     * H4 违约账单（E 调）。H.md：建单即冻结，必须带 operator_id 与不同的 approver_id（双人）；本地先校验。
     * $body：amount_cents、reason、idempotency_key、operator_id、approver_id、appeal_days?、deduct_order?、ref_type?、ref_id?
     */
    public function createPenalty(int $companyId, array $body): array
    {
        $op = (int) ($body['operator_id'] ?? 0);
        $ap = (int) ($body['approver_id'] ?? 0);
        if ($op <= 0) {
            throw PartnerException::dualReviewRequired();
        }
        DualReview::assertTwoPeople($op, $ap, $op === (int) config('partner.system_operator_id', 1));

        return $this->send('POST', '/penalties', $companyId, ['company_id' => $companyId] + $body, $op);
    }

    public function executePenalty(int $companyId, string $orderNo, int $operatorId): array
    {
        return $this->send('POST', '/penalties/'.rawurlencode($orderNo).'/execute', $companyId, ['operator_id' => $operatorId], $operatorId);
    }

    public function cancelPenalty(int $companyId, string $orderNo, int $operatorId, string $reason): array
    {
        return $this->send('POST', '/penalties/'.rawurlencode($orderNo).'/cancel', $companyId, ['operator_id' => $operatorId, 'reason' => $reason], $operatorId);
    }

    /**
     * X1（R2 P2-9）：已执行的违约账单原路退回（投诉处罚被撤销 / 申诉成立）。双人：operator = 发起人，approver = 复核人，
     * 两人都要用 DualReview::realUser 取真实操作人、DualReview::assertReviewers 校验后再调；幂等键建议 'pnrev:'.$orderNo。
     */
    public function reversePenalty(int $companyId, string $orderNo, int $operatorId, int $approverId, string $reason, string $idempotencyKey): array
    {
        return $this->send('POST', '/penalties/'.rawurlencode($orderNo).'/reverse', $companyId, [
            'operator_id' => $operatorId, 'approver_id' => $approverId, 'reason' => $reason, 'idempotency_key' => $idempotencyKey,
        ], $operatorId);
    }

    /** H.md：应缴额（保证金）推给 billing，带 revision 防乱序 */
    public function putRequirement(int $companyId, string $walletCode, int $requiredCents, int $revision): array
    {
        return $this->send('PUT', '/typed-wallets/'.$companyId.'/'.rawurlencode($walletCode).'/requirement', $companyId, ['required_cents' => $requiredCents, 'revision' => $revision]);
    }

    /** 自动续费按来源顺序整单支付（H.md 已实现；全部来源不够 402 INSUFFICIENT_BALANCE） {sources:['TYPED:PREPAID','MAIN_CASH'], use_gift:false} */
    public function payOrder(int $companyId, string $orderNo, array $sources, bool $useGift = false): array
    {
        return $this->send('POST', '/orders/'.rawurlencode($orderNo).'/pay', $companyId, ['sources' => $sources, 'use_gift' => $useGift]);
    }

    /** 契约外：伙伴订单退款到企业现金余额（Z4 / D10），付款后被驳回、平台原因退出按天退 */
    public function refundOrder(int $companyId, string $orderNo, int $amountCents, string $idempotencyKey, string $reason): array
    {
        try {
            return $this->send('POST', '/orders/'.rawurlencode($orderNo).'/refund', $companyId, ['amount_cents' => $amountCents, 'to' => 'CASH', 'idempotency_key' => $idempotencyKey, 'reason' => $reason]);
        } catch (PartnerException $e) {
            // H.md：只退平台收入部分（保证金行、赠送金不退；预存款付的退回预存款）；超额 409 REFUND_EXCEEDS_PAID 带 refundable_cents → 按可退额退，没得退就算完成
            if ($e->errorCode !== 'REFUND_EXCEEDS_PAID') {
                throw $e;
            }
            $can = (int) ($e->data['refundable_cents'] ?? 0);
            if ($can <= 0) {
                return ['skipped' => true, 'reason' => 'NOTHING_REFUNDABLE', 'requested_cents' => $amountCents];
            }

            return $this->send('POST', '/orders/'.rawurlencode($orderNo).'/refund', $companyId, ['amount_cents' => $can, 'to' => 'CASH', 'idempotency_key' => $idempotencyKey.':cap', 'reason' => $reason]) + ['capped_from_cents' => $amountCents];
        }
    }

    // ---- H3 类型化钱包 ----

    /** @return array<string, array{wallet_code:string, available_cents:int, gift_cents:int, frozen_cents:int}> 按钱包编码 */
    public function typedWallets(int $companyId): array
    {
        $data = $this->send('GET', '/typed-wallets/'.$companyId, $companyId);
        $list = $data['wallets'] ?? $data['items'] ?? (array_is_list($data) ? $data : []);
        $out = [];
        foreach ($list as $w) {
            if (! is_array($w)) {
                continue;
            }
            $code = (string) ($w['wallet_code'] ?? $w['code'] ?? '');
            if ($code === '') {
                continue;
            }
            $out[$code] = $w + ['wallet_code' => $code, 'available_cents' => 0, 'gift_cents' => 0, 'frozen_cents' => 0];
        }
        if ($out === [] && ! array_is_list($data)) {
            // 也接受 {PREPAID:{...}, DEPOSIT:{...}} 这种按编码的形状
            foreach ($data as $code => $w) {
                if (is_array($w) && isset($w['available_cents'])) {
                    $out[(string) $code] = $w + ['wallet_code' => (string) $code, 'gift_cents' => 0, 'frozen_cents' => 0];
                }
            }
        }

        return $out;
    }

    /**
     * $op = freeze | unfreeze | deduct | release | transfer-to-cash | refund-to-cash；$body 带 wallet_code、amount_cents、idempotency_key、operator_id、reason、approver_id?。
     * H.md：operator_id 必须 ≥ 1，系统发起的（退出结算）用 partner.system_operator_id；deduct 与钱包配置了双人的操作要另带不同的 approver_id。
     */
    public function typedWalletOp(string $op, int $companyId, array $body): array
    {
        if ((int) ($body['operator_id'] ?? 0) <= 0) {
            $body['operator_id'] = (int) config('partner.system_operator_id', 1);
        }

        return $this->send('POST', '/typed-wallets/'.$op, $companyId, ['company_id' => $companyId] + $body, (int) $body['operator_id']);
    }

    // ---- H5 权益加成 ----

    /** @param array<string, array{value:int, mode:string}> $items */
    public function putGrants(int $companyId, string $source, string $sourceRef, array $items, ?string $validUntil): array
    {
        return $this->send('PUT', '/grants', $companyId, ['company_id' => $companyId, 'source' => $source, 'source_ref' => $sourceRef, 'items' => (object) $items, 'valid_until' => $validUntil]);
    }

    public function deleteGrants(int $companyId, string $source, string $sourceRef): array
    {
        return $this->send('DELETE', '/grants?'.http_build_query(['company_id' => $companyId, 'source' => $source, 'source_ref' => $sourceRef]), $companyId);
    }

    // ---- H6 礼包与套餐券 ----

    /** @param list<array<string, mixed>> $items */
    public function gifts(int $companyId, string $idempotencyKey, array $items): array
    {
        return $this->send('POST', '/gifts', $companyId, ['company_id' => $companyId, 'idempotency_key' => $idempotencyKey, 'items' => $items]);
    }

    public function coupons(int $companyId, array $body): array
    {
        return $this->send('POST', '/coupons', $companyId, ['company_id' => $companyId] + $body);
    }

    public function deleteCoupon(int $companyId, string $couponId): array
    {
        return $this->send('DELETE', '/coupons/'.rawurlencode($couponId), $companyId);
    }

    /** H.md：POST /gifts/{ref}/revoke，ref = 礼包幂等键@序号（只收该项）或幂等键（整包）；重复调用 duplicate=true */
    public function revokeGift(int $companyId, string $ref, string $idempotencyKey = ''): array
    {
        return $this->send('POST', '/gifts/'.rawurlencode($ref).'/revoke', $companyId, array_filter(['idempotency_key' => $idempotencyKey]));
    }

    // ---- H10 汇总 ----

    public function receivables(int $companyId): array
    {
        return $this->send('GET', '/companies/'.$companyId.'/receivables', $companyId);
    }

    // ---------------------------------------------------------------- 传输

    /** @return array<string, mixed> billing 返回的 data */
    public function send(string $method, string $path, int $companyId, array $body = [], int $userId = 0): array
    {
        $url = config('partner.billing.url').'/api/v1/internal/billing'.$path;
        $req = Http::timeout((int) config('partner.billing.timeout'))->acceptJson()->withHeaders([
            'X-Billing-Internal-Token' => (string) config('partner.billing.internal_token'),
            'X-Company-Id' => (string) $companyId,
            'X-User-Id' => (string) $userId,
            'X-Service-Name' => 'partner-service',
        ]);
        try {
            /** @var Response $res */
            $res = match ($method) {
                'GET' => $req->get($url),
                'DELETE' => $req->delete($url),
                'PUT' => $req->put($url, $body),
                default => $req->post($url, $body),
            };
        } catch (ConnectionException $e) {
            Log::warning('partner.billing_unreachable', ['path' => $path, 'error' => $e->getMessage()]);
            throw PartnerException::upstream('billing');
        }
        $json = $res->json();
        if ($res->successful() && is_array($json) && ($json['code'] ?? 'OK') === 'OK') {
            $data = $json['data'] ?? [];

            return is_array($data) ? $data : ['value' => $data];
        }
        if ($res->status() === 404) {
            // 路由不存在（H 还没实现契约外接口）或对象不存在：调用方据此降级，不当成 billing 故障
            throw new PartnerException('UPSTREAM_NOT_SUPPORTED', 'billing 没有这个接口或对象', 501, ['service' => 'billing', 'path' => strtok($path, '?'), 'upstream_code' => is_array($json) ? ($json['code'] ?? null) : null]);
        }
        if ($res->serverError() || ! is_array($json) || ! isset($json['code'])) {
            Log::warning('partner.billing_error', ['path' => $path, 'status' => $res->status()]);
            throw PartnerException::upstream('billing');
        }
        // 业务错误原样透传（QUOTA_EXCEEDED、INSUFFICIENT_BALANCE 等）
        throw new PartnerException((string) $json['code'], (string) ($json['message'] ?? 'billing 拒绝'), $res->status(), is_array($json['data'] ?? null) ? $json['data'] : null);
    }
}
