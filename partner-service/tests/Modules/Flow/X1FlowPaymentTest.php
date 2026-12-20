<?php

namespace Tests\Modules\Flow;

use App\Modules\Flow\Runtime\PaymentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** X1 复核修复：流程缴费节点的订单行格式 / 钱包行退款（R2 P1-7）、对公转账审核中不按超时关单（R2 P1-10） */
class X1FlowPaymentTest extends FlowTestCase
{
    /** 恢复流程：表单 → 缴费（保证金 10000 + 其他 5000）→ 审核（超时自动驳回）→ 通过 */
    private function depositPayFlow(): string
    {
        $this->adm('POST', 'flows', ['flow_code' => 'T_DEP', 'name' => '测试保证金', 'purpose' => 'reactivate'])->assertStatus(201);
        $graph = ['nodes' => [
            ['id' => 'start', 'type' => 'start', 'name' => '开始'],
            ['id' => 'f', 'type' => 'form', 'name' => '原因', 'config' => ['fields' => [['id' => 'r', 'code' => 'r', 'label' => '原因', 'type' => 'input_text', 'required' => true]]]],
            ['id' => 'pay', 'type' => 'payment', 'name' => '缴费', 'config' => ['fee_source' => 'custom', 'items' => [
                ['fee_kind' => 'deposit', 'name' => '保证金', 'wallet_type' => 'DEPOSIT', 'amount' => ['source' => 'fixed', 'cents' => 10000]],
                ['fee_kind' => 'other', 'name' => '恢复费', 'amount' => ['source' => 'fixed', 'cents' => 5000]],
            ]]],
            ['id' => 'rv', 'type' => 'review', 'name' => '审核', 'config' => ['post_code' => 'PARTNER_REVIEW', 'mode' => 'any', 'timeout_action' => 'auto_reject', 'sla_hours' => 1]],
            ['id' => 'end', 'type' => 'end_pass', 'name' => '通过'],
        ], 'edges' => [
            ['source' => 'start', 'target' => 'f'], ['source' => 'f', 'target' => 'pay'], ['source' => 'pay', 'target' => 'rv', 'port' => 'paid'],
            ['source' => 'rv', 'target' => 'end', 'port' => 'pass'],
        ]];
        $this->adm('PUT', 'flows/T_DEP/draft', ['graph' => $graph])->assertOk();
        $this->adm('POST', 'flows/T_DEP/publish')->assertOk();
        $this->adm('PUT', 'bindings', ['items' => [['role_type_code' => 'SW_SP', 'purpose' => 'reactivate', 'flow_code' => 'T_DEP']]])->assertOk();
        $mid = $this->activeMembership(self::CO);
        DB::table('pt_memberships')->where('id', $mid)->update(['status' => 'SUSPENDED']);
        $no = (string) $this->co('POST', 'flow/applications', ['purpose' => 'reactivate', 'role_type_code' => 'SW_SP', 'membership_id' => $mid])->assertStatus(201)->json('data.instance_no');
        $this->submitCurrent($no, ['values' => ['r' => '恢复']])->assertOk();

        return $no;
    }

    /** R2 P1-7：订单行按 billing 的 {item, label, amount_cents, credit_to}；保证金行没配钱包也入 DEPOSIT；驳回后保证金行经 WalletRefunds 退回现金 */
    public function test_p1_7_order_lines_shape_and_wallet_line_refund(): void
    {
        $no = $this->depositPayFlow();
        app(\App\Modules\Flow\Runtime\Outbox::class)->dispatch();
        $order = collect($this->billingCalls)->where('method', 'POST')->where('path', '/orders')->last();
        $this->assertNotNull($order);
        $lines = collect($order['body']['lines'])->keyBy('item');
        $this->assertSame(['item' => 'DEPOSIT', 'label' => '保证金', 'amount_cents' => 10000, 'credit_to' => 'DEPOSIT'], $lines['DEPOSIT']);
        $this->assertSame('REVENUE', $lines['OTHER']['credit_to']);
        // 节点配置漏了钱包时 due() 兜底到系统默认钱包（不再按平台收入入账）
        $node = ['id' => 'x', 'config' => ['items' => [['fee_kind' => 'prepay', 'name' => '预存', 'amount' => ['source' => 'fixed', 'cents' => 1]]]]];
        $this->assertSame('PREPAID', app(PaymentService::class)->due($this->inst($no), $node)[0]['target_wallet_type']);
        $this->assertSame(15000, (int) $order['body']['amount_cents']);

        $pay = DB::table('pf_payments')->where('instance_id', $this->inst($no)->id)->first();
        app(PaymentService::class)->onPaid(['ref_id' => $pay->id, 'status' => 'PAID']);
        $this->billingCalls = [];
        $this->travel(2)->hours();
        $this->tick();
        $this->assertSame('rejected', $this->inst($no)->status);
        $w = collect($this->billingCalls)->where('path', '/typed-wallets/refund-to-cash')->last();
        $this->assertNotNull($w, json_encode($this->callSeq()));
        $this->assertSame('DEPOSIT', $w['body']['wallet_code']);
        $this->assertSame(10000, (int) $w['body']['amount_cents']);
        $this->assertGreaterThan(0, (int) $w['body']['operator_id']);
        // 「其他」类费用仍转人工
        $this->assertSame('MANUAL_REQUIRED', DB::table('pf_payments')->where('id', $pay->id)->value('refund_status'));
    }

    /** R2 P1-10：企业对公转账回单在财务审核中，缴费超时顺延 24 小时，不关单；审核结束后再超时才关 */
    public function test_p1_10_transfer_in_review_extends_payment_deadline(): void
    {
        [$mid, $no] = $this->toPayment();
        $inReview = 1;
        $this->billingHook = function (string $m, string $p) use (&$inReview) {
            return $m === 'GET' && $p === '/companies/'.self::CO.'/summary'
                ? Http::response(['code' => 'OK', 'data' => ['recharges_in_review' => $inReview, 'recharges_in_review_cents' => 980000 * $inReview]]) : null;
        };
        $this->travel(73)->hours();
        $this->tick();
        $this->assertSame('payment', $this->currentRun($no)->node_type);
        $this->assertNotSame('CLOSED', DB::table('pf_payments')->where('instance_id', $this->inst($no)->id)->value('status'));
        $this->assertTrue(DB::table('pf_events')->where('instance_id', $this->inst($no)->id)->where('event_type', 'payment_extended')->exists());

        $inReview = 0;
        $this->travel(25)->hours();
        $this->tick();
        $this->assertSame('expired', $this->inst($no)->status);
    }
}
