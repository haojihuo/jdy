<?php

namespace Tests\Feature;

use App\Billing\FinanceService;
use App\Billing\Support\BillingException;
use Illuminate\Support\Facades\DB;
use Jdy2\OpsClient\SameStaff;
use Tests\TestCase;

/** RT1：任何一方查不到员工身份、对照表没有 / 坏了 / 过期，动钱的双审一律拒绝，不退回按账号比。900 发起、901 审核。 */
class RT1StaffReviewTest extends TestCase
{
    use MarketHelpers;

    private const A = '/api/v1/billing/admin/';

    private const I = '/api/v1/internal/billing/';

    private function pt(): array
    {
        return $this->internal(0, 'partner-service');
    }

    /** 查不到身份时发起不了（不留下单子）；发起后查不到身份时批不了（单子还在待审）；都登记了照常通过 */
    private function walk(string $table, string $state, callable $request, callable $approve, array $where = [], bool $outside = false): void
    {
        if (! $outside) {
            $n = DB::table($table)->count();
            $this->eachBadStaffMap(0, 900, function (string $why) use ($request, $table, $n): void {
                $this->assertStaffRefused($request(), '发起：'.$why);
                $this->assertSame($n, DB::table($table)->count(), $why);
            });
        }
        $id = $request()->assertOk()->json('data');
        $this->eachBadStaffMap($outside ? 0 : 900, 901, function (string $why) use ($approve, $id, $table, $state): void {
            $this->assertStaffRefused($approve($id, 901), '审批：'.$why);
            $this->assertSame($state, DB::table($table)->orderByDesc('id')->value('status'), $why);
        });
        $approve($id, 901)->assertOk();
    }

    public function test_wallet_adjustment(): void
    {
        $this->fund(5, 1);
        $this->walk('wallet_adjustments', 'PENDING',
            fn () => $this->postJson(self::A.'wallet-adjustments', ['company_id' => 5, 'account' => 'CASH', 'amount_cents' => 100, 'reason' => 'x'], $this->admin(900)),
            fn ($d, $u) => $this->postJson(self::A.'wallet-adjustments/'.$d['id'].'/approve', [], $this->admin($u)));
        $this->assertSame(101, (int) DB::table('wallets')->where('company_id', 5)->value('cash_cents'));
    }

    public function test_refund(): void
    {
        $this->fund(5, 1000);
        $this->walk('refunds', 'PENDING',
            fn () => $this->postJson(self::A.'refunds', ['company_id' => 5, 'amount_cents' => 300, 'reason' => '退余额'], $this->admin(900)),
            fn ($d, $u) => $this->postJson(self::A.'refunds/'.$d['id'].'/approve', [], $this->admin($u)));
    }

    /** 充值单是客户建的：只要求审核人登记过 */
    public function test_bank_transfer(): void
    {
        $no = $this->postJson('/api/v1/billing/recharges', ['amount_cents' => 10000, 'channel' => 'BANK_TRANSFER'], $this->gw(5))->assertOk()->json('data.recharge_no');
        DB::table('recharges')->where('recharge_no', $no)->update(['created_by' => 88888, 'status' => 'SUBMITTED', 'receipt_file_id' => 'f1']);
        $this->eachBadStaffMap(0, 901, function (string $why) use ($no): void {
            try {
                app(FinanceService::class)->approveTransfer($no, 901, null);
                $this->fail($why.'：不应该入账');
            } catch (BillingException $e) {
                $this->assertContains($e->errorCode, self::STAFF_REFUSED, $why);
            }
            $this->assertSame(0, (int) DB::table('wallets')->where('company_id', 5)->value('cash_cents'));
        });
        app(FinanceService::class)->approveTransfer($no, 901, null);
        $this->assertSame(10000, (int) DB::table('wallets')->where('company_id', 5)->value('cash_cents'));
    }

    public function test_settlement_op(): void
    {
        $this->walk('settlement_ops', 'PENDING',
            fn () => $this->postJson(self::A.'settlements/adjustments', ['partner_subject_id' => 501, 'amount_cents' => -200, 'reason' => '扣回'], $this->admin(900)),
            fn ($d, $u) => $this->postJson(self::A.'settlements/ops/'.$d['op_no'].'/approve', [], $this->admin($u)));
    }

    public function test_commission_rules(): void
    {
        $rules = $this->getJson(self::A.'commission/rules', $this->admin())->assertOk()->json('data.rules');
        $rules[0]['rate_bp'] = (int) $rules[0]['rate_bp'] + 1;
        $this->walk('commission_rule_changes', 'PENDING',
            fn () => $this->putJson(self::A.'commission/rules', ['rules' => $rules, 'note' => 'x', 'base_version' => 1], $this->admin(900)),
            fn ($d, $u) => $this->postJson(self::A.'commission/rules/changes/'.($d['change']['id'] ?? $d['id'] ?? DB::table('commission_rule_changes')->max('id')).'/approve', [], $this->admin($u)));
    }

    public function test_commission_statement_both_reviewers(): void
    {
        $id = DB::table('commission_statements')->insertGetId(['statement_no' => 'CS-RT1', 'subject_id' => 501, 'partner_company_id' => 7, 'period' => '2026-11', 'live_key' => 1, 'cutoff_at' => now(),
            'item_count' => 1, 'accrual_cents' => 500, 'net_cents' => 500, 'payable_cents' => 500, 'status' => 'GENERATED', 'created_at' => now(), 'updated_at' => now()]);
        $go = fn (int $u) => $this->postJson(self::A."commission/statements/{$id}/approve", [], $this->admin($u));
        $this->eachBadStaffMap(0, 900, fn (string $why) => $this->assertStaffRefused($go(900), '初审：'.$why));
        $go(900)->assertOk()->assertJsonPath('data.status', 'FIRST_APPROVED');
        $this->eachBadStaffMap(900, 901, fn (string $why) => $this->assertStaffRefused($go(901), '复核：'.$why));
        $this->assertSame(0, DB::table('typed_wallets')->where('company_id', 7)->where('available_cents', '>', 0)->count());
        $go(901)->assertOk()->assertJsonPath('data.status', 'CREDITED');
    }

    /** 买家、服务商、系统发起的市场退款不能被误伤：只查审批人；平台两个人在市场端审过的，两个人都要登记 */
    public function test_market_refund(): void
    {
        $no = $this->paidMarketOrder(5, 'RT1-1');
        $body = fn (array $x) => ['lines' => [['line_no' => 1, 'amount_cents' => 100]], 'reason' => 'r'] + $x;
        foreach ([88888, 0] as $i => $outsider) {
            $this->walk('market_refunds', 'PENDING',
                fn () => $this->postJson(self::I."market/orders/{$no}/refunds", $body(['operator_id' => $outsider, 'idempotency_key' => 'rt1-o'.$i]), $this->mh()),
                fn ($d, $u) => $this->postJson(self::A.'market-refunds/'.$d['refund_no'].'/approve', [], $this->admin($u)), [], true);
        }
        $two = fn (string $k) => $this->postJson(self::I."market/orders/{$no}/refunds", $body(['operator_id' => 900, 'approver_id' => 901, 'idempotency_key' => $k]), $this->mh());
        $this->eachBadStaffMap(900, 901, fn (string $why) => $this->assertStaffRefused($two('rt1-'.md5($why)), $why));
        $two('rt1-ok')->assertOk();
        $this->assertSame(300, (int) DB::table('wallets')->where('company_id', 5)->value('cash_cents'));
    }

    public function test_penalty_and_typed_wallet(): void
    {
        $this->fund(31, 100000);
        $no = $this->postJson(self::I.'orders', ['company_id' => 31, 'type' => 'WALLET_TOPUP', 'target_wallet_type' => 'DEPOSIT', 'amount_cents' => 100000, 'idempotency_key' => 'rt1dep'], $this->pt())->assertOk()->json('data.order_no');
        $this->postJson("/api/v1/billing/orders/{$no}/pay", [], $this->gw(31))->assertOk();
        $pen = fn (int $op, string $k) => $this->postJson(self::I.'penalties', ['company_id' => 31, 'amount_cents' => 100, 'reason' => 'x', 'operator_id' => $op, 'approver_id' => 901, 'idempotency_key' => $k], $this->pt());
        $ded = fn (int $op, string $k) => $this->postJson(self::I.'typed-wallets/deduct', ['company_id' => 31, 'wallet_code' => 'DEPOSIT', 'amount_cents' => 1, 'from' => 'AVAILABLE', 'operator_id' => $op, 'approver_id' => 901, 'reason' => 'x', 'idempotency_key' => $k], $this->pt());
        $p = $pen(900, 'rt1-p')->assertOk()->json('data.order_no');
        $this->postJson(self::I."penalties/{$p}/execute", [], $this->pt())->assertOk();
        $rev = fn (string $k) => $this->postJson(self::I."penalties/{$p}/reverse", ['operator_id' => 900, 'approver_id' => 901, 'reason' => 'x', 'idempotency_key' => $k], $this->pt());
        $this->eachBadStaffMap(900, 901, function (string $why) use ($pen, $ded, $rev): void {
            foreach ([$pen(900, 'p'.md5($why)), $ded(900, 'd'.md5($why)), $rev('r'.md5($why))] as $r) {
                $this->assertStaffRefused($r, $why);
            }
        });
        $rev('rt1-r')->assertOk();
        // 系统操作账号（默认 1）代表系统，不是某位员工：没登记也能发起，审批人照查
        SameStaff::useMap([901 => 901]);
        $ded(1, 'rt1-sys')->assertOk();
        SameStaff::useMap([900 => 900]);
        $this->assertStaffRefused($ded(1, 'rt1-sys2'), '系统发起、审批人没登记');
    }

    /** 查不到发起人的旧单子：登记后能批，或者直接驳回，不会卡死 */
    public function test_old_tickets_can_be_finished(): void
    {
        $this->fund(5, 1);
        $mk = fn () => (int) $this->postJson(self::A.'wallet-adjustments', ['company_id' => 5, 'account' => 'CASH', 'amount_cents' => 100, 'reason' => 'x'], $this->admin(900))->assertOk()->json('data.id');
        [$a, $b] = [$mk(), $mk()];
        SameStaff::useMap([901 => 2]);
        $this->postJson(self::A."wallet-adjustments/{$a}/approve", [], $this->admin(901))->assertStatus(409)->assertJsonPath('code', 'REQUESTER_NOT_REGISTERED');
        $this->postJson(self::A."wallet-adjustments/{$a}/reject", ['reason' => 'x'], $this->admin(901))->assertOk();
        SameStaff::useMap([901 => 2, 900 => 3]);
        $this->postJson(self::A."wallet-adjustments/{$b}/approve", [], $this->admin(901))->assertOk();
        // 审核人看到的话
        SameStaff::useMap([900 => 3]);
        $this->postJson(self::A.'wallet-adjustments/'.$mk().'/approve', [], $this->admin(902))->assertStatus(409)->assertJsonPath('message', '该账号没有登记为平台员工，不能审核，请联系平台超管在员工管理里登记');
    }
}
