<?php

namespace Tests\Feature;

use App\Billing\Reconciler;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 合作伙伴体系（product/13 H1–H4、H10）：内部建单、企业付款、分行入账、回调与重试、类型化钱包操作（幂等、双人）、
 * 违约账单（冻结 → 执行 / 撤销、不足挂待缴、补缴）、对账新科目、汇总接口。
 */
class PartnerOrdersTest extends TestCase
{
    private function ih(): array
    {
        return $this->internal(0, 'partner-service') + ['X-User-Id' => '501'];
    }

    private function feeOrder(int $cid, string $key, int $amount = 300000, array $lines = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/v1/internal/billing/orders', [
            'company_id' => $cid, 'type' => 'PARTNER_FEE', 'sub_type' => 'NEW', 'title' => '伙伴年费 · 软件服务商 · 认证档',
            'amount_cents' => $amount, 'idempotency_key' => $key, 'ref_type' => 'membership', 'ref_id' => '88',
            'lines' => $lines,
        ], $this->ih());
    }

    private function deposit(int $cid, int $amount): void
    {
        // 通过钱包充值单把钱打进保证金（真实路径：建单 → 企业余额支付）
        $this->fund($cid, $amount);
        $no = $this->postJson('/api/v1/internal/billing/orders', [
            'company_id' => $cid, 'type' => 'WALLET_TOPUP', 'target_wallet_type' => 'DEPOSIT', 'amount_cents' => $amount, 'idempotency_key' => 'dep-'.$cid.'-'.uniqid(),
        ], $this->ih())->assertOk()->json('data.order_no');
        $this->postJson("/api/v1/billing/orders/{$no}/pay", [], $this->gw($cid))->assertOk()->assertJsonPath('data.status', 'PAID');
    }

    /** 早先的订单行把内部代码当名字存了，显示时换成中文 */
    public function test_raw_line_codes_are_shown_in_chinese(): void
    {
        $no = $this->feeOrder(31, 'raw-codes', 300000, [
            ['item' => 'PARTNER_FEE', 'label' => 'PARTNER_FEE', 'amount_cents' => 200000, 'credit_to' => 'REVENUE'],
            ['item' => 'DEPOSIT', 'label' => 'DEPOSIT', 'amount_cents' => 100000, 'credit_to' => 'DEPOSIT'],
        ])->assertOk()->json('data.order_no');
        $this->assertSame(['伙伴年费', '保证金'], array_slice(array_column($this->getJson("/api/v1/billing/orders/{$no}", $this->gw(31))->assertOk()->json('data.lines'), 'label'), 0, 2));
    }

    private function assertBooksBalanced(int $cid): void
    {
        $this->assertSame([], app(Reconciler::class)->checkCompany($cid));
    }

    public function test_internal_routes_require_token_and_enterprise_routes_require_finance(): void
    {
        $this->postJson('/api/v1/internal/billing/orders', ['company_id' => 5, 'type' => 'PARTNER_FEE', 'amount_cents' => 1, 'idempotency_key' => 'x'])
            ->assertStatus(403)->assertJsonPath('code', 'BILLING_FORBIDDEN');
        $this->getJson('/api/v1/internal/billing/typed-wallets/5', ['X-Billing-Internal-Token' => 'wrong'])->assertStatus(403);
        $this->postJson('/api/v1/internal/billing/typed-wallets/deduct', [], ['X-Billing-Internal-Token' => 'wrong'])->assertStatus(403);
        $this->putJson('/api/v1/internal/billing/grants', [], [])->assertStatus(403);
        $this->getJson('/api/v1/billing/typed-wallets', $this->gw(5, 11, 'member'))->assertStatus(403)->assertJsonPath('code', 'FINANCE_FORBIDDEN');
        $this->getJson('/api/v1/billing/admin/wallet-types', $this->gw(5, 10, 'super_admin', false))->assertStatus(403);
        $this->getJson('/api/v1/billing/admin/wallet-types', $this->admin())->assertOk()->assertJsonPath('data.items.0.code', 'PREPAID')
            ->assertJsonPath('data.items.1.penalizable', true)->assertJsonPath('data.items.1.rules.penaltyable', true);
    }

    /** 按幂等键反查：只查不建；没有时是 200 + found=false，不是 404 */
    public function test_find_order_by_idempotency_key_never_creates(): void
    {
        $url = '/api/v1/internal/billing/orders-by-key?idempotency_key=';
        $this->getJson($url.'PTN-9', $this->ih())->assertOk()->assertJsonPath('data.found', false)->assertJsonPath('data.order', null);
        $this->assertSame(0, DB::table('orders')->where('ext_idem_key', 'PTN-9')->count());
        $no = $this->feeOrder(5, 'PTN-9')->assertOk()->json('data.order_no');
        $this->getJson($url.'PTN-9', $this->ih())->assertOk()->assertJsonPath('data.found', true)
            ->assertJsonPath('data.order.order_no', $no)->assertJsonPath('data.order.idempotency_key', 'PTN-9')
            ->assertJsonPath('data.order.company_id', 5)->assertJsonPath('data.order.amount_cents', 300000)->assertJsonPath('data.order.type', 'PARTNER_FEE');
        $this->getJson('/api/v1/internal/billing/orders-by-key', $this->ih())->assertStatus(422);
        $this->getJson($url.'PTN-9', ['X-Billing-Internal-Token' => 'wrong'])->assertStatus(403);
        // 市场订单不从这里出
        DB::table('orders')->where('order_no', $no)->update(['type' => 'MARKET']);
        $this->getJson($url.'PTN-9', $this->ih())->assertOk()->assertJsonPath('data.found', false);
    }

    public function test_partner_fee_idempotent_lines_and_enterprise_pay_with_typed_line(): void
    {
        $lines = [
            ['item' => 'ANNUAL_FEE', 'label' => '年费', 'amount_cents' => 200000, 'credit_to' => 'REVENUE'],
            ['item' => 'DEPOSIT', 'label' => '保证金', 'amount_cents' => 100000, 'credit_to' => 'DEPOSIT'],
        ];
        $r = $this->feeOrder(5, 'apply-001', 300000, $lines)->assertOk()->assertJsonPath('data.type', 'PARTNER_FEE')
            ->assertJsonPath('data.status', 'PENDING')->assertJsonPath('data.amount_cents', 300000)->assertJsonPath('data.category', 'PARTNER')
            ->assertJsonPath('data.duplicate', false);
        $no = $r->json('data.order_no');
        // 幂等：同键同内容 → 同一张；同键不同金额 → 409
        $this->feeOrder(5, 'apply-001', 300000, $lines)->assertOk()->assertJsonPath('data.order_no', $no)->assertJsonPath('data.duplicate', true);
        $this->feeOrder(5, 'apply-001', 1)->assertStatus(409)->assertJsonPath('code', 'IDEMPOTENCY_CONFLICT');
        // 行合计对不上 / 未知钱包
        $this->feeOrder(5, 'apply-002', 300000, [['label' => 'x', 'amount_cents' => 1, 'credit_to' => 'REVENUE']])->assertStatus(422)->assertJsonPath('code', 'LINES_MISMATCH');
        $this->feeOrder(5, 'apply-003', 10, [['label' => 'x', 'amount_cents' => 10, 'credit_to' => 'NOPE']])->assertStatus(422)->assertJsonPath('code', 'UNKNOWN_WALLET_TYPE');

        // 企业端可列表、可看详情
        $this->getJson('/api/v1/billing/orders', $this->gw(5))->assertOk()->assertJsonPath('data.items.0.order_no', $no)
            ->assertJsonPath('data.items.0.title', '伙伴年费 · 软件服务商 · 认证档');
        $this->getJson('/api/v1/billing/orders?category=PARTNER', $this->gw(5))->assertOk()->assertJsonCount(1, 'data.items');
        $this->getJson('/api/v1/billing/orders?category=PLAN', $this->gw(5))->assertOk()->assertJsonCount(0, 'data.items');
        $show = $this->getJson("/api/v1/billing/orders/{$no}", $this->gw(5))->assertOk()->assertJsonPath('data.due_cents', 300000);
        $this->assertSame('入账到「保证金」', $show->json('data.lines.1.note'));

        // 余额不足 402；赠送金只能抵平台收入那一行
        $this->postJson("/api/v1/billing/orders/{$no}/pay", [], $this->gw(5))->assertStatus(402)->assertJsonPath('code', 'INSUFFICIENT_BALANCE');
        // 现金 90000 + 赠送 500000：赠送金只能抵 200000 年费，保证金 100000 必须现金 → 402
        $this->fund(5, 90000, 500000);
        $this->postJson("/api/v1/billing/orders/{$no}/pay", ['use_gift' => true], $this->gw(5))->assertStatus(402);
        $this->fund(5, 10000);
        config(['billing.partner.callback_url' => 'http://partner.test/api/v1/internal/partner/billing-callback', 'billing.partner.callback_token' => 'ptok']);
        Http::fake(['partner.test/*' => Http::response(['code' => 'OK'])]);
        $this->postJson("/api/v1/billing/orders/{$no}/pay", ['use_gift' => true], $this->gw(5))->assertOk()
            ->assertJsonPath('data.status', 'PAID')->assertJsonPath('data.paid_gift_cents', 200000)->assertJsonPath('data.paid_cash_cents', 100000);
        // 重复付不重复扣
        $this->postJson("/api/v1/billing/orders/{$no}/pay", [], $this->gw(5))->assertOk()->assertJsonPath('data.status', 'PAID');
        $w = DB::table('wallets')->where('company_id', 5)->first();
        $this->assertSame(0, (int) $w->cash_cents);
        $this->assertSame(300000, (int) $w->gift_cents);
        $this->assertSame(100000, (int) DB::table('typed_wallets')->where('company_id', 5)->where('wallet_code', 'DEPOSIT')->value('available_cents'));

        // 付款成功回调 partner-service（带口令、单号、分行）
        Http::assertSent(fn ($req) => $req->url() === 'http://partner.test/api/v1/internal/partner/billing-callback'
            && $req->hasHeader('X-Partner-Internal-Token', 'ptok') && $req['order_no'] === $no && $req['status'] === 'PAID'
            && $req['type'] === 'PARTNER_FEE' && $req['ref_id'] === '88' && count($req['lines']) === 2 && $req['lines'][1]['credit_to'] === 'DEPOSIT');
        $this->assertSame('DONE', DB::table('partner_callbacks')->where('event_key', $no.':PAID')->value('status'));

        // 内部查单
        $this->getJson("/api/v1/internal/billing/orders/{$no}", $this->ih())->assertOk()->assertJsonPath('data.status', 'PAID')->assertJsonPath('data.company_id', 5);
        // 企业端钱包页：类型化钱包和流水
        $this->getJson('/api/v1/billing/typed-wallets', $this->gw(5))->assertOk()
            ->assertJsonPath('data.items.1.wallet_code', 'DEPOSIT')->assertJsonPath('data.items.1.available_cents', 100000);
        $this->getJson('/api/v1/billing/typed-wallets/DEPOSIT/transactions', $this->gw(5))->assertOk()
            ->assertJsonPath('data.items.0.change_cents', 100000)->assertJsonPath('data.items.0.title', '伙伴订单支付');
        $this->assertBooksBalanced(5);
        $this->artisan('billing:reconcile')->assertExitCode(0);
    }

    public function test_wallet_topup_rules_and_pay_from_prepaid(): void
    {
        $this->postJson('/api/v1/internal/billing/orders', ['company_id' => 6, 'type' => 'WALLET_TOPUP', 'amount_cents' => 200000, 'idempotency_key' => 't1'], $this->ih())
            ->assertStatus(422)->assertJsonPath('code', 'TARGET_WALLET_REQUIRED');
        // 预存款单笔最低 1000 元
        $this->postJson('/api/v1/internal/billing/orders', ['company_id' => 6, 'type' => 'WALLET_TOPUP', 'target_wallet_type' => 'PREPAID', 'amount_cents' => 100, 'idempotency_key' => 't2'], $this->ih())
            ->assertStatus(422)->assertJsonPath('code', 'RECHARGE_AMOUNT_OUT_OF_RANGE');
        $no = $this->postJson('/api/v1/internal/billing/orders', ['company_id' => 6, 'type' => 'WALLET_TOPUP', 'target_wallet_type' => 'PREPAID', 'amount_cents' => 500000, 'idempotency_key' => 't3'], $this->ih())
            ->assertOk()->assertJsonPath('data.title', '钱包充值 · 预存款')->json('data.order_no');
        $this->fund(6, 500000, 100000);
        // 充值不能用赠送金
        $this->postJson("/api/v1/billing/orders/{$no}/pay", ['use_gift' => true], $this->gw(6))->assertOk()->assertJsonPath('data.paid_gift_cents', 0)->assertJsonPath('data.paid_cash_cents', 500000);
        $this->assertSame(500000, (int) DB::table('typed_wallets')->where('company_id', 6)->where('wallet_code', 'PREPAID')->value('available_cents'));

        // 预存款付伙伴年费（只有平台收入行的单）
        $fee = $this->feeOrder(6, 'renew-6', 200000)->json('data.order_no');
        $this->postJson("/api/v1/billing/orders/{$fee}/pay", ['source' => 'TYPED:PREPAID'], $this->gw(6))->assertOk()
            ->assertJsonPath('data.paid_typed_cents', 200000)->assertJsonPath('data.paid_wallet_code', 'PREPAID')->assertJsonPath('data.paid_cents', 200000);
        // 有入账到钱包的行：只能用企业余额付（防止钱包互转）
        $mixed = $this->feeOrder(6, 'mixed-6', 2000, [['label' => 'a', 'amount_cents' => 1000], ['label' => 'b', 'amount_cents' => 1000, 'credit_to' => 'DEPOSIT']])->json('data.order_no');
        $this->postJson("/api/v1/billing/orders/{$mixed}/pay", ['source' => 'TYPED:PREPAID'], $this->gw(6))->assertStatus(409)->assertJsonPath('code', 'WALLET_RULE_VIOLATION');
        // 保证金不能消费
        $this->postJson("/api/v1/billing/orders/{$mixed}/pay", ['source' => 'TYPED:DEPOSIT'], $this->gw(6))->assertStatus(409)->assertJsonPath('code', 'WALLET_RULE_VIOLATION');

        // 预存款买企业套餐（原有订单类型也能用 source）
        $q = $this->postJson('/api/v1/billing/quote', ['type' => 'NEW', 'sku_code' => 'BASIC_MONTH'], $this->gw(6))->json('data.quote_id');
        $ono = $this->postJson('/api/v1/billing/orders', ['quote_id' => $q], $this->gw(6))->json('data.order_no');
        $this->postJson("/api/v1/billing/orders/{$ono}/pay", ['source' => 'TYPED:PREPAID'], $this->gw(6))->assertOk()
            ->assertJsonPath('data.status', 'PAID')->assertJsonPath('data.paid_typed_cents', 39900);
        $this->assertSame('BASIC', DB::table('subscriptions')->where('company_id', 6)->value('edition_code'));
        $this->assertSame(500000 - 200000 - 39900, (int) DB::table('typed_wallets')->where('company_id', 6)->where('wallet_code', 'PREPAID')->value('available_cents'));
        $this->postJson("/api/v1/billing/orders/{$ono}/pay", ['source' => 'BOGUS'], $this->gw(6))->assertStatus(422);
        $this->assertBooksBalanced(6);
    }

    public function test_close_cancel_timeout_and_callback_retry(): void
    {
        config(['billing.partner.callback_url' => 'http://partner.test/cb', 'billing.partner.callback_backoff_minutes' => [1, 1]]);
        $up = false; // 对方先挂着，后面恢复
        Http::fake(['partner.test/*' => function () use (&$up) {
            return $up ? Http::response(['code' => 'OK']) : Http::response('down', 503);
        }]);
        $a = $this->feeOrder(5, 'k-a')->json('data.order_no');
        $b = $this->feeOrder(5, 'k-b')->json('data.order_no');
        $c = $this->feeOrder(5, 'k-c', 300000)->json('data.order_no');
        $this->postJson("/api/v1/internal/billing/orders/{$a}/close", ['reason' => '申请撤回'], $this->ih())->assertOk()->assertJsonPath('data.status', 'CLOSED');
        $this->postJson("/api/v1/internal/billing/orders/{$a}/close", [], $this->ih())->assertOk()->assertJsonPath('data.status', 'CLOSED');
        $this->postJson("/api/v1/billing/orders/{$a}/pay", [], $this->gw(5))->assertStatus(409)->assertJsonPath('code', 'ORDER_NOT_PAYABLE');
        $this->postJson("/api/v1/billing/orders/{$b}/cancel", [], $this->gw(5))->assertOk()->assertJsonPath('data.status', 'CANCELLED');
        // 超时关闭也回调
        DB::table('orders')->where('order_no', $c)->update(['expires_at' => now()->subMinute()]);
        $this->artisan('billing:pay-timeout')->assertExitCode(0);
        $this->assertSame('CLOSED', DB::table('orders')->where('order_no', $c)->value('status'));
        $this->assertDatabaseHas('partner_callbacks', ['event_key' => $c.':CLOSED', 'status' => 'PENDING']);

        // 回调失败：记次数、退避，用完标 DEAD + 告警
        $row = DB::table('partner_callbacks')->where('event_key', $a.':CLOSED')->first();
        $this->assertSame(1, (int) $row->attempts);
        $this->assertSame('PENDING', $row->status);
        $this->travel(2)->minutes();
        $this->artisan('billing:partner-callbacks')->assertExitCode(0);
        $this->assertSame('DEAD', DB::table('partner_callbacks')->where('event_key', $a.':CLOSED')->value('status'));
        $this->assertDatabaseHas('alerts', ['type' => 'PARTNER_CALLBACK_DEAD']);
        // 对方恢复后，新的回调能发出去
        $up = true;
        $d = $this->feeOrder(5, 'k-d')->json('data.order_no');
        $this->postJson("/api/v1/internal/billing/orders/{$d}/close", [], $this->ih())->assertOk();
        $this->assertSame('DONE', DB::table('partner_callbacks')->where('event_key', $d.':CLOSED')->value('status'));
        // 原有订单类型不回调
        $this->assertSame(0, DB::table('partner_callbacks')->whereNotIn('order_no', [$a, $b, $c, $d])->count());
    }

    public function test_typed_wallet_ops_idempotency_and_dual_review(): void
    {
        $this->deposit(7, 300000);
        $base = ['company_id' => 7, 'wallet_code' => 'DEPOSIT', 'operator_id' => 41, 'reason' => '调查'];
        $op = fn (string $o, array $b) => $this->postJson('/api/v1/internal/billing/typed-wallets/'.$o, $base + $b, $this->ih());

        $op('freeze', ['amount_cents' => 50000, 'idempotency_key' => 'f1'])->assertOk()->assertJsonPath('data.wallet.frozen_cents', 50000)->assertJsonPath('data.duplicate', false);
        $op('freeze', ['amount_cents' => 50000, 'idempotency_key' => 'f1'])->assertOk()->assertJsonPath('data.duplicate', true)->assertJsonPath('data.wallet.frozen_cents', 50000);
        $op('freeze', ['amount_cents' => 1, 'idempotency_key' => 'f1'])->assertStatus(409)->assertJsonPath('code', 'IDEMPOTENCY_CONFLICT');
        $op('freeze', ['amount_cents' => 999999, 'idempotency_key' => 'f2'])->assertStatus(402)->assertJsonPath('code', 'INSUFFICIENT_BALANCE')->assertJsonPath('data.wallet_code', 'DEPOSIT');

        // deduct：双人
        $op('deduct', ['amount_cents' => 10000, 'idempotency_key' => 'd1'])->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $op('deduct', ['amount_cents' => 10000, 'idempotency_key' => 'd1', 'approver_id' => 41])->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $op('deduct', ['amount_cents' => 10000, 'idempotency_key' => 'd1', 'approver_id' => 42])->assertOk()->assertJsonPath('data.wallet.frozen_cents', 40000);
        $op('deduct', ['amount_cents' => 10000, 'idempotency_key' => 'd1', 'approver_id' => 42])->assertOk()->assertJsonPath('data.duplicate', true);
        $op('unfreeze', ['amount_cents' => 20000, 'idempotency_key' => 'u1'])->assertOk()->assertJsonPath('data.wallet.frozen_cents', 20000);

        // 保证金：只退超出应缴的部分（双人），不能「转入现金」（那是预存款的退出方式）
        $this->putJson('/api/v1/internal/billing/typed-wallets/7/DEPOSIT/requirement', ['required_cents' => 200000, 'revision' => 3], $this->ih())->assertOk()->assertJsonPath('data.required_cents', 200000);
        $this->putJson('/api/v1/internal/billing/typed-wallets/7/DEPOSIT/requirement', ['required_cents' => 1, 'revision' => 2], $this->ih())->assertOk()->assertJsonPath('data.required_cents', 200000);
        // 可用 = 300000 − 50000 冻结 + 20000 解冻 = 270000；超出应缴 = 70000
        $op('refund-to-cash', ['amount_cents' => 80000, 'idempotency_key' => 'r1', 'approver_id' => 42])->assertStatus(409)->assertJsonPath('code', 'WALLET_RULE_VIOLATION')->assertJsonPath('data.refundable_cents', 70000);
        $op('refund-to-cash', ['amount_cents' => 70000, 'idempotency_key' => 'r1'])->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $op('refund-to-cash', ['amount_cents' => 70000, 'idempotency_key' => 'r1', 'approver_id' => 42])->assertOk();
        $op('transfer-to-cash', ['amount_cents' => 1, 'idempotency_key' => 'x1'])->assertStatus(409)->assertJsonPath('code', 'WALLET_RULE_VIOLATION');
        // 退出冻结期满：冻结 → 企业现金
        $op('release', ['amount_cents' => 20000, 'idempotency_key' => 'rel1'])->assertOk()->assertJsonPath('data.wallet.frozen_cents', 0);
        $this->assertSame(70000 + 20000, (int) DB::table('wallets')->where('company_id', 7)->value('cash_cents'));

        // 预存款：退出时转入企业现金；不能扣罚
        $this->fund(7, 100000);
        $no = $this->postJson('/api/v1/internal/billing/orders', ['company_id' => 7, 'type' => 'WALLET_TOPUP', 'target_wallet_type' => 'PREPAID', 'amount_cents' => 100000, 'idempotency_key' => 'pp7'], $this->ih())->json('data.order_no');
        $this->postJson("/api/v1/billing/orders/{$no}/pay", [], $this->gw(7))->assertOk();
        $this->postJson('/api/v1/internal/billing/typed-wallets/transfer-to-cash', ['company_id' => 7, 'wallet_code' => 'PREPAID', 'operator_id' => 41, 'reason' => '退出', 'amount_cents' => 100000, 'idempotency_key' => 'exit-pp7'], $this->ih())->assertOk();
        $this->postJson('/api/v1/internal/billing/typed-wallets/deduct', ['company_id' => 7, 'wallet_code' => 'PREPAID', 'operator_id' => 41, 'approver_id' => 42, 'reason' => 'x', 'amount_cents' => 1, 'idempotency_key' => 'pp-d'], $this->ih())
            ->assertStatus(409)->assertJsonPath('code', 'WALLET_RULE_VIOLATION');
        $this->postJson('/api/v1/internal/billing/typed-wallets/bogus', [], $this->ih())->assertStatus(404);
        $this->getJson('/api/v1/internal/billing/typed-wallets/7', $this->ih())->assertOk()->assertJsonPath('data.items.0.available_cents', 0);

        $this->assertBooksBalanced(7);
        $this->artisan('billing:reconcile')->assertExitCode(0);
    }

    public function test_penalty_freeze_execute_arrears_and_cancel(): void
    {
        $this->deposit(8, 100000);
        $this->fund(8, 30000);
        $p = fn (array $b) => $this->postJson('/api/v1/internal/billing/penalties', $b + [
            'company_id' => 8, 'reason' => '违规外联客户', 'operator_id' => 41, 'approver_id' => 42, 'ref_type' => 'violation', 'ref_id' => 'V1',
        ], $this->ih());

        $p(['amount_cents' => 200000, 'idempotency_key' => 'pen-1', 'approver_id' => 41])->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        // 先冻现金 30000，再冻保证金 100000，还差 70000 挂待缴
        $r = $p(['amount_cents' => 200000, 'idempotency_key' => 'pen-1'])->assertOk()->assertJsonPath('data.type', 'PENALTY')
            ->assertJsonPath('data.penalty.status', 'FROZEN')->assertJsonPath('data.penalty.frozen_cash_cents', 30000)
            ->assertJsonPath('data.penalty.frozen_typed_cents', 100000)->assertJsonPath('data.penalty.arrears_cents', 70000)
            ->assertJsonPath('data.payable_now', false);
        $no = $r->json('data.order_no');
        $p(['amount_cents' => 200000, 'idempotency_key' => 'pen-1'])->assertOk()->assertJsonPath('data.order_no', $no)->assertJsonPath('data.duplicate', true);
        $w = DB::table('wallets')->where('company_id', 8)->first();
        $this->assertSame(0, (int) $w->cash_cents);
        $this->assertSame(30000, (int) $w->frozen_cents);
        $this->assertSame(100000, (int) DB::table('typed_wallets')->where('company_id', 8)->where('wallet_code', 'DEPOSIT')->value('frozen_cents'));
        $this->assertBooksBalanced(8);

        // 企业端看得到，但申诉期内不能缴、不能取消
        $this->getJson('/api/v1/billing/orders?type=PENALTY', $this->gw(8))->assertOk()->assertJsonPath('data.items.0.order_no', $no);
        $this->postJson("/api/v1/billing/orders/{$no}/pay", [], $this->gw(8))->assertStatus(409)->assertJsonPath('code', 'PENALTY_IN_APPEAL');
        $this->postJson("/api/v1/billing/orders/{$no}/cancel", [], $this->gw(8))->assertStatus(409)->assertJsonPath('code', 'ORDER_NOT_CANCELLABLE');
        $this->postJson("/api/v1/internal/billing/orders/{$no}/close", [], $this->ih())->assertStatus(409);

        // 执行：冻结 → 违约金收入；剩 70000 待缴
        $this->postJson("/api/v1/internal/billing/penalties/{$no}/execute", ['operator_id' => 43], $this->ih())->assertOk()
            ->assertJsonPath('data.penalty.status', 'EXECUTED')->assertJsonPath('data.status', 'PENDING')->assertJsonPath('data.due_cents', 70000)
            ->assertJsonPath('data.payable_now', true);
        $this->postJson("/api/v1/internal/billing/penalties/{$no}/execute", [], $this->ih())->assertOk()->assertJsonPath('data.penalty.status', 'EXECUTED');
        $this->postJson("/api/v1/internal/billing/penalties/{$no}/cancel", ['reason' => 'x'], $this->ih())->assertStatus(409)->assertJsonPath('code', 'STATE_CONFLICT');
        $this->assertSame(0, (int) DB::table('wallets')->where('company_id', 8)->value('frozen_cents'));
        $this->getJson('/api/v1/internal/billing/companies/8/summary', $this->ih())->assertOk()->assertJsonPath('data.arrears_cents', 70000);
        $this->getJson('/api/v1/internal/billing/companies/8/receivables', $this->ih())->assertOk()->assertJsonPath('data.arrears_cents', 70000)
            ->assertJsonPath('data.penalties.0.order_no', $no);
        $this->assertBooksBalanced(8);

        // 补缴：现金不够 402；充值后缴清（不用赠送金）
        $this->fund(8, 0, 999999);
        $this->postJson("/api/v1/billing/orders/{$no}/pay", ['use_gift' => true], $this->gw(8))->assertStatus(402);
        $this->fund(8, 70000);
        $this->postJson("/api/v1/billing/orders/{$no}/pay", [], $this->gw(8))->assertOk()->assertJsonPath('data.status', 'PAID')
            ->assertJsonPath('data.penalty.status', 'SETTLED')->assertJsonPath('data.paid_cents', 200000)->assertJsonPath('data.due_cents', 0);
        $this->assertSame(200000, (int) DB::table('wallet_entries')->where('company_id', 8)->where('account', 'PLATFORM_PENALTY_INCOME')->sum('amount_cents'));
        $this->assertBooksBalanced(8);

        // 撤销路径：全部解冻
        $no2 = $p(['amount_cents' => 50000, 'idempotency_key' => 'pen-2', 'deduct_order' => ['DEPOSIT', 'CASH']])->assertOk()->json('data.order_no');
        $this->postJson("/api/v1/internal/billing/penalties/{$no2}/cancel", [], $this->ih())->assertStatus(422);
        $this->postJson("/api/v1/internal/billing/penalties/{$no2}/cancel", ['reason' => '申诉成立'], $this->ih())->assertOk()
            ->assertJsonPath('data.status', 'CANCELLED')->assertJsonPath('data.penalty.status', 'CANCELLED');
        $this->postJson("/api/v1/internal/billing/penalties/{$no2}/execute", [], $this->ih())->assertStatus(409);
        $this->assertSame(0, (int) DB::table('wallets')->where('company_id', 8)->value('frozen_cents'));
        $this->assertBooksBalanced(8);
        $this->artisan('billing:reconcile')->assertExitCode(0);

        // 篡改违约金收入 → 对账报 penalty_income
        DB::table('wallet_entries')->where('company_id', 8)->where('account', 'PLATFORM_PENALTY_INCOME')->limit(1)->update(['amount_cents' => 1]);
        $checks = array_column(app(Reconciler::class)->checkCompany(8), 'check');
        $this->assertContains('penalty_income', $checks);
    }

    public function test_penalty_fully_frozen_executes_to_paid(): void
    {
        $this->fund(9, 50000);
        $no = $this->postJson('/api/v1/internal/billing/orders', [
            'company_id' => 9, 'type' => 'PENALTY', 'amount_cents' => 20000, 'idempotency_key' => 'p9', 'reason' => 'x', 'operator_id' => 1, 'approver_id' => 2,
        ], $this->ih())->assertOk()->assertJsonPath('data.penalty.arrears_cents', 0)->json('data.order_no');
        $this->postJson("/api/v1/internal/billing/penalties/{$no}/execute", [], $this->ih())->assertOk()->assertJsonPath('data.status', 'PAID')->assertJsonPath('data.penalty.status', 'SETTLED');
        $this->assertSame(30000, (int) DB::table('wallets')->where('company_id', 9)->value('cash_cents'));
        $this->assertBooksBalanced(9);
    }

    public function test_summary_and_receivables(): void
    {
        $this->fund(5, 100000);
        $q = $this->postJson('/api/v1/billing/quote', ['type' => 'NEW', 'sku_code' => 'BASIC_MONTH'], $this->gw(5))->json('data.quote_id');
        $no = $this->postJson('/api/v1/billing/orders', ['quote_id' => $q], $this->gw(5))->json('data.order_no');
        $this->postJson("/api/v1/billing/orders/{$no}/pay", [], $this->gw(5))->assertOk();
        $this->feeOrder(5, 'pending-fee', 1000);
        $this->getJson('/api/v1/internal/billing/companies/5/summary', $this->ih())->assertOk()
            ->assertJsonPath('data.edition', 'BASIC')->assertJsonPath('data.edition_rank', 1)->assertJsonPath('data.paid_months', 1)
            ->assertJsonPath('data.total_paid_cents', 39900)->assertJsonPath('data.cash_cents', 100000 - 39900)->assertJsonPath('data.arrears_cents', 0);
        $this->getJson('/api/v1/internal/billing/companies/5/receivables', $this->ih())->assertOk()
            ->assertJsonPath('data.pending_orders.0.due_cents', 1000)->assertJsonPath('data.total_due_cents', 0);
    }

    public function test_internal_pay_with_source_fallback_and_refund(): void
    {
        config(['billing.partner.callback_url' => 'http://partner.test/cb']);
        Http::fake(['partner.test/*' => Http::response(['code' => 'OK'])]);
        // 预存款不够 → 退到企业余额付
        $this->fund(10, 300000);
        $no = $this->feeOrder(10, 'renew-10', 200000)->json('data.order_no');
        $this->postJson("/api/v1/internal/billing/orders/{$no}/pay", ['sources' => ['TYPED:PREPAID', 'MAIN_CASH'], 'use_gift' => false], $this->ih())->assertOk()
            ->assertJsonPath('data.status', 'PAID')->assertJsonPath('data.paid_source', 'MAIN_CASH')->assertJsonPath('data.paid_cash_cents', 200000);
        // 都不够 → 402
        $no2 = $this->feeOrder(10, 'renew-10b', 900000)->json('data.order_no');
        $this->postJson("/api/v1/internal/billing/orders/{$no2}/pay", ['sources' => ['TYPED:PREPAID', 'MAIN_CASH']], $this->ih())->assertStatus(402)->assertJsonPath('code', 'INSUFFICIENT_BALANCE');
        $this->postJson("/api/v1/internal/billing/orders/{$no2}/pay", ['sources' => ['BOGUS']], $this->ih())->assertStatus(422);

        // 退款：退到企业现金，可部分多次退，幂等，不超过可退额
        $r = fn (int $amt, string $key) => $this->postJson("/api/v1/internal/billing/orders/{$no}/refund", ['amount_cents' => $amt, 'to' => 'CASH', 'idempotency_key' => $key, 'reason' => '平台原因退出按天退'], $this->ih());
        $r(50000, 'rf-1')->assertOk()->assertJsonPath('data.to', 'CASH')->assertJsonPath('data.refunded_cents', 50000)->assertJsonPath('data.refundable_cents', 150000);
        $r(50000, 'rf-1')->assertOk()->assertJsonPath('data.duplicate', true);
        $r(1, 'rf-1')->assertStatus(409)->assertJsonPath('code', 'IDEMPOTENCY_CONFLICT');
        $r(150001, 'rf-2')->assertStatus(409)->assertJsonPath('code', 'REFUND_EXCEEDS_PAID');
        $r(150000, 'rf-2')->assertOk()->assertJsonPath('data.refundable_cents', 0);
        $this->assertSame(100000 + 200000, (int) DB::table('wallets')->where('company_id', 10)->value('cash_cents'));
        $this->assertDatabaseHas('partner_callbacks', ['status' => 'DONE', 'order_no' => $no, 'event_key' => $no.':REFUNDED:'.DB::table('partner_refunds')->where('idempotency_key', 'rf-1')->value('refund_no')]);
        $this->getJson("/api/v1/internal/billing/orders/{$no}", $this->ih())->assertJsonPath('data.refunded_cents', 200000)->assertJsonPath('data.status', 'PAID');
        // 未付的单不能退
        $r2 = $this->postJson("/api/v1/internal/billing/orders/{$no2}/refund", ['amount_cents' => 1, 'idempotency_key' => 'rf-x', 'reason' => 'x'], $this->ih())->assertStatus(409);

        // 有保证金行的单：保证金那部分不退；赠送金部分不退
        $this->fund(11, 250000, 50000);
        $mixed = $this->feeOrder(11, 'mix-11', 300000, [['label' => '年费', 'amount_cents' => 200000], ['label' => '保证金', 'amount_cents' => 100000, 'credit_to' => 'DEPOSIT']])->json('data.order_no');
        $this->postJson("/api/v1/billing/orders/{$mixed}/pay", ['use_gift' => true], $this->gw(11))->assertOk()->assertJsonPath('data.paid_gift_cents', 50000);
        $this->postJson("/api/v1/internal/billing/orders/{$mixed}/refund", ['amount_cents' => 150001, 'idempotency_key' => 'rf-m', 'reason' => 'x'], $this->ih())
            ->assertStatus(409)->assertJsonPath('data.refundable_cents', 150000);

        // 预存款付的退回预存款
        $this->fund(12, 500000);
        $top = $this->postJson('/api/v1/internal/billing/orders', ['company_id' => 12, 'type' => 'WALLET_TOPUP', 'target_wallet_type' => 'PREPAID', 'amount_cents' => 500000, 'idempotency_key' => 'pp12'], $this->ih())->json('data.order_no');
        $this->postJson("/api/v1/internal/billing/orders/{$top}/pay", ['sources' => ['MAIN_CASH']], $this->ih())->assertOk();
        $this->postJson("/api/v1/internal/billing/orders/{$top}/refund", ['amount_cents' => 1, 'idempotency_key' => 'rf-top', 'reason' => 'x'], $this->ih())->assertStatus(409);
        $fee = $this->feeOrder(12, 'fee-12', 200000)->json('data.order_no');
        $this->postJson("/api/v1/internal/billing/orders/{$fee}/pay", ['sources' => ['TYPED:PREPAID', 'MAIN_CASH']], $this->ih())->assertOk()->assertJsonPath('data.paid_source', 'TYPED:PREPAID');
        $this->postJson("/api/v1/internal/billing/orders/{$fee}/refund", ['amount_cents' => 200000, 'idempotency_key' => 'rf-12', 'reason' => '升级取消'], $this->ih())
            ->assertOk()->assertJsonPath('data.to', 'TYPED:PREPAID');
        $this->assertSame(500000, (int) DB::table('typed_wallets')->where('company_id', 12)->where('wallet_code', 'PREPAID')->value('available_cents'));

        foreach ([10, 11, 12] as $cid) {
            $this->assertBooksBalanced($cid);
        }
        $this->artisan('billing:reconcile')->assertExitCode(0);
        DB::table('partner_refunds')->where('idempotency_key', 'rf-2')->update(['amount_cents' => 1]);
        $this->assertContains('partner_refunds', array_column(app(Reconciler::class)->checkCompany(10), 'check'));
    }

    public function test_receivables_items_and_typed_wallet_fields(): void
    {
        $this->fund(13, 10000);
        $this->feeOrder(13, 'fee-13', 5000);
        $this->postJson('/api/v1/internal/billing/penalties', ['company_id' => 13, 'amount_cents' => 20000, 'idempotency_key' => 'p13', 'reason' => 'x', 'operator_id' => 1, 'approver_id' => 2], $this->ih())->assertOk();
        $items = $this->getJson('/api/v1/internal/billing/companies/13/receivables', $this->ih())->assertOk()->json('data.items');
        $this->assertSame(['PARTNER_FEE', 'PENALTY'], array_column($items, 'type'));
        $this->assertSame(20000, $items[1]['due_cents']);
        $this->getJson('/api/v1/internal/billing/typed-wallets/13', $this->ih())->assertOk()
            ->assertJsonPath('data.items.0.name', '预存款')->assertJsonPath('data.items.0.nature', 'PREPAID')
            ->assertJsonPath('data.items.0.min_recharge_cents', 100000)->assertJsonPath('data.items.0.max_recharge_cents', 0)->assertJsonPath('data.items.0.hold_until', null);
    }
}
