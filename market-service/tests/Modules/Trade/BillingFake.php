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

    /** 退款提交时 billing 在返回前先回调 market（真实 billing 同步出站时会这样）：fn (array $refund) */
    protected ?\Closure $onRefundPosted = null;

    /** @var array<string, list<array>> billing_no => 退款列表 */
    protected array $billingRefunds = [];

    /** partner seller-context 返回（伙伴端用例里改） */
    protected array $sellerCtx = ['subject_id' => 0];

    /** installer data-volume 返回（MI：{total_rows, capped, forms[]}） */
    protected array $dataVolume = ['total_rows' => 0, 'capped' => false, 'forms' => []];

    /** 安装服务的查询口（任务 / 实例）按用例回答：fn (Request) => 响应 或 null（用下面的默认） */
    protected ?\Closure $installerGet = null;

    protected function fakeServices(): void
    {
        Http::fake(function (Request $r) {
            $url = $r->url();
            if (str_contains($url, 'billing.test/api/v1/internal/billing/market/orders') && $r->method() === 'POST' && ! str_contains($url, '/refunds') && ! str_contains($url, '/close') && ! str_contains($url, '/auto-pay')) {
                $no = 'BO'.substr($r['ref_id'], 2);
                $this->billingOrders[$no] ??= ['order_no' => $no, 'ref_id' => $r['ref_id'], 'company_id' => $r['company_id'], 'amount_cents' => $r['amount_cents'], 'status' => 'PENDING'];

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
                return Http::response(['code' => 'OK', 'data' => ['order_no' => $m[1], 'status' => 'PAID']]);
            }
            if (preg_match('#billing/market/orders/(BO\w+)/close$#', $url, $m)) {
                $this->billingOrders[$m[1]]['status'] = 'CLOSED';

                return Http::response(['code' => 'OK', 'data' => ['status' => 'CLOSED']]);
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
            if (str_contains($url, 'installer.test') && $r->method() === 'GET' && $this->installerGet !== null && ($x = ($this->installerGet)($r)) !== null) {
                return $x;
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

    /** 当作订单都是新退款规则生效以前付的款 */
    protected function oldRules(): void
    {
        \Illuminate\Support\Facades\DB::table('mkt_settings')->where('key', 'refund_rules.effective_at')->update(['value' => '2099-01-01 00:00:00']);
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
