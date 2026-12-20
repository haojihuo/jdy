<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** 微信 / 支付宝扫码付：下单、回调验签、重复回调、金额不符、超时关单、退款（product/32 C1） */
class OnlinePayTest extends TestCase
{
    use FakePayGateway;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGateway();
    }

    private function recharge(string $ch, int $amount = 12345, int $user = 10): array
    {
        return $this->postJson('/api/v1/billing/recharges', ['amount_cents' => $amount, 'channel' => $ch], $this->gw(5, $user))->assertOk()->json('data');
    }

    private function notify(string $ch, string $body, array $headers = [], string $type = 'application/json'): TestResponse
    {
        $server = ['CONTENT_TYPE' => $type, 'HTTP_X_BILLING_GATEWAY_TOKEN' => 'test-gateway-token'];
        foreach ($headers as $k => $v) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
        }

        return $this->call('POST', '/api/v1/pay/notify/'.$ch, [], [], [], $server, $body);
    }

    private function cash(): int
    {
        return (int) DB::table('wallets')->where('company_id', 5)->value('cash_cents');
    }

    public function test_wechat_order_notify_and_duplicate(): void
    {
        $this->turnOn('WECHAT_PAY', $this->wxValues());
        $r = $this->recharge('WECHAT_PAY');
        $this->assertStringStartsWith('weixin://', $r['pay']['qr_text']);
        $this->assertSame($r['recharge_no'], $this->recharge('WECHAT_PAY')['recharge_no'], '连点两次给同一张单');
        [$body, $h] = $this->wxNotify($r['pay_no']);
        $this->notify('wechat_pay', $body, $h)->assertOk()->assertSee('SUCCESS');
        $this->notify('wechat_pay', $body, $h)->assertOk();
        $this->assertSame(12345, $this->cash());
        $this->getJson('/api/v1/billing/recharges/'.$r['recharge_no'], $this->gw(5))->assertOk()->assertJsonPath('data.status', 'SUCCESS')->assertJsonPath('data.pay', null);
        $this->getJson('/api/v1/billing/recharges/'.$r['recharge_no'], $this->gw(6))->assertStatus(404);
    }

    public function test_wechat_bad_signature_old_timestamp_and_wrong_merchant(): void
    {
        $this->turnOn('WECHAT_PAY', $this->wxValues());
        $no = $this->recharge('WECHAT_PAY')['pay_no'];
        [$b, $h] = $this->wxNotify($no, [], 'other');
        $this->notify('wechat_pay', $b, $h)->assertStatus(400)->assertJsonPath('code', 'SIGNATURE_INVALID');
        [$b, $h] = $this->wxNotify($no, [], 'platform', time() - 600);
        $this->notify('wechat_pay', $b, $h)->assertStatus(400);
        [$b, $h] = $this->wxNotify($no);
        $this->notify('wechat_pay', $b.' ', $h)->assertStatus(400);
        [$b, $h] = $this->wxNotify($no, ['mchid' => '1900000999']);
        $this->notify('wechat_pay', $b, $h);
        $this->assertSame(0, $this->cash());
    }

    public function test_wechat_amount_mismatch_is_not_credited_and_alerts(): void
    {
        $this->turnOn('WECHAT_PAY', $this->wxValues());
        $no = $this->recharge('WECHAT_PAY')['pay_no'];
        [$b, $h] = $this->wxNotify($no, ['amount' => ['total' => 1, 'currency' => 'CNY']]);
        $this->notify('wechat_pay', $b, $h)->assertStatus(409)->assertJsonPath('code', 'AMOUNT_MISMATCH');
        $this->assertSame(0, $this->cash());
        $this->assertDatabaseHas('alerts', ['type' => 'ONLINE_PAY_MISMATCH', 'company_id' => null]);
        $this->assertDatabaseHas('payments', ['pay_no' => $no, 'status' => 'PENDING']);
    }

    public function test_wrong_v3_key_flags_card_and_polling_still_credits(): void
    {
        $this->turnOn('WECHAT_PAY', $this->wxValues());
        $r = $this->recharge('WECHAT_PAY');
        [$b, $h] = $this->wxNotify($r['pay_no'], [], 'platform', null, str_repeat('x', 32));
        $this->notify('wechat_pay', $b, $h)->assertOk();
        $this->assertDatabaseHas('callback_logs', ['result' => 'UNDECODABLE']);
        $this->assertDatabaseHas('launch_configs', ['item' => 'WECHAT_PAY', 'last_test_code' => 'API_V3_KEY', 'enabled' => 1]);
        $this->getJson('/api/v1/billing/recharges/'.$r['recharge_no'], $this->gw(5))->assertOk()->assertJsonPath('data.status', 'SUCCESS');
        $this->assertSame(12345, $this->cash());
    }

    public function test_timeout_queries_before_closing(): void
    {
        $this->turnOn('WECHAT_PAY', $this->wxValues());
        $paid = $this->recharge('WECHAT_PAY', 100)['pay_no'];
        $unpaid = $this->recharge('WECHAT_PAY', 200)['pay_no'];
        $this->wx[$paid]['trade_state'] = 'SUCCESS'; // 付了，但通知丢了
        $this->travel(40)->minutes();
        $this->artisan('billing:pay-timeout')->assertSuccessful();
        $this->assertDatabaseHas('payments', ['pay_no' => $paid, 'status' => 'PAID']);
        $this->assertDatabaseHas('payments', ['pay_no' => $unpaid, 'status' => 'CLOSED']);
        $this->assertSame('CLOSED', $this->wx[$unpaid]['trade_state']);
        $this->assertSame(100, $this->cash());
    }

    public function test_payment_closed_while_gateway_down_is_credited_later(): void
    {
        $this->turnOn('WECHAT_PAY', $this->wxValues());
        $no = $this->recharge('WECHAT_PAY')['pay_no'];
        $this->wx[$no]['trade_state'] = 'SUCCESS';
        $this->travel(40)->minutes();
        $this->gatewayDown = true;
        $this->artisan('billing:pay-timeout')->assertSuccessful();
        $this->assertDatabaseHas('payments', ['pay_no' => $no, 'status' => 'CLOSED']);
        $this->gatewayDown = false;
        $this->travel(2)->hours();
        $this->artisan('billing:pay-sync')->assertSuccessful();
        $this->artisan('billing:pay-sync')->assertSuccessful();
        $this->assertDatabaseHas('payments', ['pay_no' => $no, 'status' => 'PAID']);
        $this->assertSame(12345, $this->cash());
        $this->assertDatabaseHas('alerts', ['type' => 'ONLINE_PAY_LATE', 'company_id' => 5]);
    }

    private function refund(string $rc, int $amount): TestResponse
    {
        $id = $this->postJson('/api/v1/billing/admin/refunds', ['company_id' => 5, 'amount_cents' => $amount, 'reason' => '退', 'recharge_no' => $rc], $this->admin(900))->assertOk()->json('data.id');
        $this->postJson("/api/v1/billing/admin/refunds/{$id}/approve", [], $this->admin(900))->assertStatus(403); // 双人审核照旧

        return $this->postJson("/api/v1/billing/admin/refunds/{$id}/approve", [], $this->admin(901))->assertOk();
    }

    private function paid(): string
    {
        $r = $this->recharge('WECHAT_PAY', 10000);
        [$b, $h] = $this->wxNotify($r['pay_no']);
        $this->notify('wechat_pay', $b, $h)->assertOk();

        return $r['recharge_no'];
    }

    public function test_wechat_refund_success_processing_and_closed(): void
    {
        $this->turnOn('WECHAT_PAY', $this->wxValues());
        $rc = $this->paid();
        $this->refund($rc, 3000)->assertJsonPath('data.status', 'APPROVED');
        $this->assertSame(10000, array_values($this->refunds)[0]['total']);

        $this->refundStatus = 'PROCESSING';
        $no = $this->refund($rc, 2000)->assertJsonPath('data.status', 'PROCESSING')->json('data.refund_no');
        $w = DB::table('wallets')->where('company_id', 5)->first();
        $this->assertSame([5000, 2000], [(int) $w->cash_cents, (int) $w->frozen_cents]);
        // 在途的也占可退额度
        $this->postJson('/api/v1/billing/admin/refunds', ['company_id' => 5, 'amount_cents' => 5001, 'reason' => 'x', 'recharge_no' => $rc], $this->admin())->assertStatus(409);
        $this->refunds[$no]['status'] = 'SUCCESS';
        $this->artisan('billing:pay-sync');
        $this->artisan('billing:pay-sync');
        $this->assertDatabaseHas('refunds', ['refund_no' => $no, 'status' => 'APPROVED']);
        $this->assertSame(0, (int) DB::table('wallets')->where('company_id', 5)->value('frozen_cents'));

        $this->refundStatus = 'CLOSED';
        $this->refund($rc, 1000)->assertJsonPath('data.status', 'REJECTED');
        $this->assertSame(5000, $this->cash(), '没退成的钱回到余额');
        $this->artisan('billing:reconcile')->assertSuccessful();
    }

    public function test_refund_gateway_down_then_retry_does_not_double_refund(): void
    {
        $this->turnOn('WECHAT_PAY', $this->wxValues());
        $rc = $this->paid();
        $this->gatewayDown = true;
        $no = $this->refund($rc, 4000)->assertJsonPath('data.status', 'PROCESSING')->json('data.refund_no');
        $this->assertDatabaseHas('alerts', ['type' => 'ONLINE_REFUND_STUCK']);
        $this->gatewayDown = false;
        // 对方其实已经收到过：重试先查，查到就不再提交
        $this->refunds[$no] = ['status' => 'SUCCESS', 'refund' => 4000, 'total' => 10000];
        $this->calls = [];
        $this->artisan('billing:pay-sync');
        $this->assertNotContains('POST /v3/refund/domestic/refunds', $this->calls);
        $this->assertDatabaseHas('refunds', ['refund_no' => $no, 'status' => 'APPROVED']);
        $this->assertSame(6000, $this->cash());
    }

    public function test_alipay_order_notify_duplicate_mismatch_timeout_refund(): void
    {
        $this->turnOn('ALIPAY', $this->aliValues());
        $r = $this->recharge('ALIPAY', 8805);
        $this->assertSame('88.05', $this->ali[$r['pay_no']]['total']);
        $form = 'application/x-www-form-urlencoded';
        $this->notify('alipay', $this->aliNotify($r['pay_no'], [], 'other'), [], $form)->assertStatus(400);
        $this->notify('alipay', $this->aliNotify($r['pay_no'], ['app_id' => '2021000000000009']), [], $form)->assertStatus(400);
        $this->notify('alipay', $this->aliNotify($r['pay_no'], ['total_amount' => '0.01']), [], $form)->assertStatus(409);
        $this->assertSame(0, $this->cash());
        $ok = $this->aliNotify($r['pay_no']);
        $this->assertSame('success', $this->notify('alipay', $ok, [], $form)->assertOk()->getContent());
        $this->assertSame('success', $this->notify('alipay', $ok, [], $form)->assertOk()->getContent());
        $this->assertSame(8805, $this->cash());
        $this->refund($r['recharge_no'], 805)->assertJsonPath('data.status', 'APPROVED');
        $this->assertSame('8.05', array_values($this->refunds)[0]['amount']);

        $late = $this->recharge('ALIPAY', 100)['pay_no'];
        $this->travel(40)->minutes();
        $this->artisan('billing:pay-timeout');
        $this->assertDatabaseHas('payments', ['pay_no' => $late, 'status' => 'CLOSED']);
    }

    /** 换商户资料以后，老单子的回调和退款还按原来那版 */
    public function test_old_payment_uses_the_revision_it_was_created_with(): void
    {
        $this->turnOn('WECHAT_PAY', $this->wxValues());
        $r = $this->recharge('WECHAT_PAY');
        $old = $this->keys;
        $ver = (int) DB::table('launch_configs')->where('item', 'WECHAT_PAY')->value('version');
        $k = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_pkey_export($k, $pem);
        $this->keys['platform'] = ['private' => $pem, 'public' => openssl_pkey_get_details($k)['key']];
        $ver = $this->putJson('/api/v1/launch/WECHAT_PAY', ['version' => $ver, 'values' => ['public_key' => $this->keys['platform']['public']] + array_fill_keys([], '') + ['mch_id' => '1900000109', 'app_id' => 'wxd678efh567hg6787']], $this->admin())->assertOk()->json('data.version');
        $this->postJson('/api/v1/launch/WECHAT_PAY/test', ['version' => $ver], $this->admin())->assertJsonPath('data.passed', true);
        $this->keys = $old;
        [$b, $h] = $this->wxNotify($r['pay_no']);
        $this->notify('wechat_pay', $b, $h)->assertOk();
        $this->assertSame(12345, $this->cash());
    }
}
