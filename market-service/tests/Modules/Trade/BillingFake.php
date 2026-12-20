<?php

namespace Tests\Modules\Trade;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * billing 假服务（形状照 billing-service MarketInternalController）：建单返回 BO 号；反查按测试设定的状态 / 金额返回；
 * 退款：带 approver_id 直接 REFUNDED，否则按 $refundMode（默认 REFUNDED 模拟平台已在 billing 审批；PENDING = 停在 billing 待审）。
 */
trait BillingFake
{
    /** @var array<string, array> billing_no => 订单 */
    protected array $billingOrders = [];

    protected string $refundMode = 'REFUNDED';

    /** 自动续费代扣：OK = 扣成功；INSUFFICIENT = 402 余额不足；TIMEOUT = 扣了钱但应答丢了 */
    protected string $autoPayMode = 'OK';

    protected int $autoPayCalls = 0;

    /** 关单被 billing 拒绝、但订单仍可付款（billing 单号；'*' = 全部） */
    protected array $closeRefused = [];

    /** 建单应答丢失的次数：billing 已经建了单，market 没收到单号 */
    protected int $createLost = 0;

    /** 退款提交时 billing 在返回前先回调 market（真实 billing 同步出站时会这样）：fn (array $refund) */
    protected ?\Closure $onRefundPosted = null;

    /** @var array<string, list<array>> billing_no => 退款列表 */
    protected array $billingRefunds = [];

    /** partner seller-context 返回（伙伴端用例里改） */
    protected array $sellerCtx = ['subject_id' => 0];

    /** installer data-volume 返回（MI：{total_rows, capped, forms[]}） */
    protected array $dataVolume = ['total_rows' => 0, 'capped' => false, 'forms' => []];

    /** 先于下面的默认应答执行，返回非 null 就用它。不能另写一个 Http::fake 来拦：Laravel 会把每个 fake 都执行一遍，副作用照样发生 */
    protected ?\Closure $intercept = null;

    protected function fakeServices(): void
    {
        Http::fake(function (Request $r) {
            if ($this->intercept !== null && ($res = ($this->intercept)($r)) !== null) {
                return $res;
            }
            $url = $r->url();
            if (str_contains($url, 'billing.test/api/v1/internal/billing/market/orders') && $r->method() === 'POST' && ! str_contains($url, '/refunds') && ! str_contains($url, '/close') && ! str_contains($url, '/auto-pay')) {
                $no = 'BO'.substr($r['ref_id'], 2);
                // 照真实 billing 的校验（MarketOrderService::normalizeLines）：各行分摊合计必须等于订单金额
                if (array_sum(array_column((array) $r['lines'], 'alloc_cents')) !== (int) $r['amount_cents']) {
                    return Http::response(['code' => 'LINES_MISMATCH', 'message' => '各行分摊合计和订单金额对不上', 'data' => null], 422);
                }
                $this->billingOrders[$no] ??= ['order_no' => $no, 'ref_id' => $r['ref_id'], 'company_id' => $r['company_id'], 'amount_cents' => $r['amount_cents'], 'status' => 'PENDING'];

                if ($this->createLost > 0) {
                    $this->createLost--;

                    return Http::response('', 502);
                }

                return Http::response(['code' => 'OK', 'data' => ['order_no' => $no, 'status' => 'PENDING', 'cashier' => ['url' => '/pay/'.$no]]]);
            }
            if (preg_match('#billing/market/orders/(BO\w+)/refunds$#', $url, $m)) {
                if ($r->method() === 'GET') {
                    return Http::response(['code' => 'OK', 'data' => ['items' => $this->billingRefunds[$m[1]] ?? []]]);
                }
                foreach ($this->billingRefunds[$m[1]] ?? [] as $x) {
                    if ($x['idempotency_key'] === $r['idempotency_key']) {
                        return Http::response(['code' => 'OK', 'data' => $x + ['duplicate' => true]]);
                    }
                }
                $x = ['refund_no' => 'MR'.(count($this->billingRefunds[$m[1]] ?? []) + 1).$m[1], 'idempotency_key' => $r['idempotency_key'], 'order_no' => $m[1],
                    'amount_cents' => array_sum(array_column((array) $r['lines'], 'amount_cents')), 'status' => ! empty($r['approver_id']) ? 'REFUNDED' : $this->refundMode];
                $this->billingRefunds[$m[1]][] = $x;
                if ($this->onRefundPosted !== null) {
                    ($this->onRefundPosted)($x);
                }

                return Http::response(['code' => 'OK', 'data' => $x + ['duplicate' => false]]);
            }
            if (preg_match('#billing/market/orders/(BO\w+)/auto-pay$#', $url, $m)) {
                $this->autoPayCalls++;
                if ($this->autoPayMode === 'INSUFFICIENT') {
                    return Http::response(['code' => 'INSUFFICIENT_BALANCE', 'message' => '余额不足', 'data' => null], 402);
                }
                if ($this->autoPayMode === 'TIMEOUT') { // 钱扣了，但应答没回来
                    $this->billingOrders[$m[1]]['status'] = 'PAID';
                    $this->billingOrders[$m[1]]['paid_cents'] = $this->billingOrders[$m[1]]['amount_cents'];

                    return Http::response('', 502);
                }
                $this->billingOrders[$m[1]]['status'] = 'PAID';
                $this->billingOrders[$m[1]]['paid_cents'] = $this->billingOrders[$m[1]]['amount_cents'];
                return Http::response(['code' => 'OK', 'data' => ['order_no' => $m[1], 'status' => 'PAID']]);
            }
            if (preg_match('#billing/market/orders/(BO\w+)/close$#', $url, $m)) {
                if (($this->billingOrders[$m[1]]['status'] ?? '') === 'PAID') {
                    return Http::response(['code' => 'STATE_CONFLICT', 'message' => '只有待支付的订单能关闭', 'data' => ['state' => 'PAID']], 409);
                }
                if (in_array('*', $this->closeRefused, true) || in_array($m[1], $this->closeRefused, true)) {
                    return Http::response(['code' => 'CLOSE_REFUSED', 'message' => '现在不能关', 'data' => null], 409);
                }
                $this->billingOrders[$m[1]]['status'] = 'CLOSED';

                return Http::response(['code' => 'OK', 'data' => ['status' => 'CLOSED']]);
            }
            if (preg_match('#billing/market/orders/M[OP](\w+)$#', $url, $m)) { // 真实 billing 按市场订单号也能查；没有这张单回 404 NOT_FOUND
                $o = $this->billingOrders['BO'.$m[1]] ?? null;

                return $o !== null ? Http::response(['code' => 'OK', 'data' => $o]) : Http::response(['code' => 'NOT_FOUND', 'message' => '订单不存在', 'data' => null], 404);
            }
            if (preg_match('#billing/market/orders/(BO\w+)$#', $url, $m)) {
                return Http::response(['code' => 'OK', 'data' => $this->billingOrders[$m[1]] ?? []]);
            }
            if (str_contains($url, '/finance-check')) {
                return Http::response(['code' => 'OK', 'data' => ['finance' => false]]);
            }
            if (str_contains($url, 'partner.test')) {
                return Http::response(['code' => 'OK', 'data' => str_contains($url, 'seller-context') ? $this->sellerCtx : ['id' => 99]]);
            }
            if (str_contains($url, 'installer.test') && str_contains($url, '/data-volume')) {
                return Http::response(['code' => 'OK', 'data' => $this->dataVolume]);
            }
            if (str_contains($url, 'installer.test')) {
                return Http::response(['code' => 'OK', 'data' => ['task_id' => 'T'.random_int(1000, 9999), 'items' => []]]);
            }

            return Http::response(['code' => 'OK', 'data' => []]);
        });
    }

    protected function billingPaid(string $marketNo, ?int $amount = null): void
    {
        $no = 'BO'.substr($marketNo, 2);
        $this->billingOrders[$no]['status'] = 'PAID';
        $this->billingOrders[$no]['paid_cents'] = $amount ?? $this->billingOrders[$no]['amount_cents'];
        if ($amount !== null) {
            $this->billingOrders[$no]['amount_cents'] = $amount;
        }
    }

    /** billing 把某笔退款改成终态（模拟平台在 billing 审批），返回回调体 */
    protected function billingRefundDecided(string $marketNo, string $status = 'REFUNDED'): array
    {
        $no = 'BO'.substr($marketNo, 2);
        $i = count($this->billingRefunds[$no]) - 1;
        $this->billingRefunds[$no][$i]['status'] = $status === 'REFUND_REJECTED' ? 'REJECTED' : $status;

        return ['event_key' => $no.':'.$status.':'.$this->billingRefunds[$no][$i]['refund_no'], 'order_no' => $no, 'market_order_no' => $marketNo, 'type' => 'MARKET',
            'status' => $status, 'refund_no' => $this->billingRefunds[$no][$i]['refund_no'], 'refund_cents' => $this->billingRefunds[$no][$i]['amount_cents']];
    }

    protected function billingCallback(array $body)
    {
        return $this->postJson('/api/v1/internal/market/billing-callback', $body, ['X-Market-Internal-Token' => 'test-billing-callback-token']);
    }

    /** 财务（超管）走完一次「确认订单 → 下单」，返回订单号 */
    protected function buy(int $companyId, array $items, int $userId = 10): string
    {
        $q = $this->postJson('/api/v1/market/checkout', ['items' => $items], $this->gw($companyId, $userId))->assertOk()->json('data');
        $this->assertNotNull($q['submit_token'], json_encode($q['precheck'] ?? null, JSON_UNESCAPED_UNICODE));

        return $this->postJson('/api/v1/market/orders', ['submit_token' => $q['submit_token']], $this->gw($companyId, $userId))->assertOk()->json('data.order_no');
    }
}
