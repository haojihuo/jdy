<?php

namespace Tests\Feature;

use App\Billing\Reconciler;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 总控追加（第二轮）：欠款「转违约账单」时，FROZEN 回调要在外层事务提交后才发；
 * 违约账单撤销（cancel）或执行后退回（reverse）时，如果它是欠款转来的，欠款恢复为待追（OVERDUE），之后还能再转。
 */
class MarketPenaltyLinkTest extends TestCase
{
    use MarketHelpers;

    /** @var list<int> 每次发 partner 回调时的事务层数 */
    private array $levels = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['billing.partner.callback_url' => 'http://partner.test/cb', 'billing.partner.callback_token' => 'ptok',
            'billing.partner.service_url' => 'http://partner.test', 'billing.partner.internal_token' => 'pt']);
        Http::fake(function ($req) {
            if (str_ends_with($req->url(), '/cb')) {
                $this->levels[] = DB::transactionLevel();
            }

            return Http::response(['code' => 'OK']);
        });
    }

    /** 一笔已逾期的欠款（伙伴主体 501，企业 7，反向结算单已出） */
    private function overdueDebt(): object
    {
        $this->paidMarketOrder(5, 'MO-PL');
        $id = $this->postJson('/api/v1/internal/billing/settlement-items/compensation-recover',
            ['order_no' => 'MO-PL', 'line_no' => 2, 'amount_cents' => 3000, 'idempotency_key' => 'pl-1'], $this->mh())->assertOk()->json('data.debt.id');
        DB::table('partner_debts')->where('id', $id)->update(['stage' => 'DEPOSIT_DUE']);
        $this->postJson("/api/v1/billing/admin/settlements/debts/{$id}/receivable", [], $this->admin())->assertOk();
        DB::table('partner_debts')->where('id', $id)->update(['due_at' => now()->subDay()]);
        $this->artisan('billing:settlement')->assertExitCode(0);
        $this->assertSame('OVERDUE', DB::table('partner_debts')->where('id', $id)->value('stage'));

        return DB::table('partner_debts')->where('id', $id)->first();
    }

    private function toPenalty(int $debtId): string
    {
        $op = $this->postJson("/api/v1/billing/admin/settlements/debts/{$debtId}/to-penalty", [], $this->admin(900))->assertOk()->json('data.op_no');
        $this->postJson("/api/v1/billing/admin/settlements/ops/{$op}/approve", [], $this->admin(901))->assertOk();

        return (string) DB::table('partner_debts')->where('id', $debtId)->value('penalty_no');
    }

    public function test_frozen_callback_is_sent_after_outer_commit(): void
    {
        $d = $this->overdueDebt();
        $base = DB::transactionLevel(); // 测试本身的事务（RefreshDatabase）
        $this->levels = [];
        $pno = $this->toPenalty($d->id);
        $this->assertNotSame('', $pno);
        // 回调确实发了，而且发的时候已经不在审批的事务里
        $this->assertNotEmpty($this->levels);
        $this->assertSame([$base], array_values(array_unique($this->levels)));
        $this->assertSame('DONE', DB::table('partner_callbacks')->where('order_no', $pno)->where('event_key', $pno.':FROZEN')->value('status'));
    }

    public function test_cancel_and_reverse_restore_debt_for_rechase(): void
    {
        $d = $this->overdueDebt();
        $sid = (int) $d->receivable_statement_id;

        // ① 申诉期内撤销 → 欠款恢复 OVERDUE，反向结算单回到 OVERDUE
        $p1 = $this->toPenalty($d->id);
        $this->assertSame('CONVERTED', DB::table('partner_statements')->where('id', $sid)->value('status'));
        $this->postJson("/api/v1/internal/billing/penalties/{$p1}/cancel", ['reason' => '申诉成立', 'operator_id' => 41], $this->internal(0, 'partner-service'))->assertOk();
        $x = DB::table('partner_debts')->where('id', $d->id)->first();
        $this->assertSame(['OVERDUE', 0, null], [$x->stage, (int) $x->recovered_cents, $x->penalty_no]);
        $this->assertSame('OVERDUE', DB::table('partner_statements')->where('id', $sid)->value('status'));
        $this->assertDatabaseHas('market_outbox', ['event_key' => 'billing.partner_debt.penalty_voided:'.$d->debt_no.':'.$p1]);
        $this->getJson('/api/v1/internal/billing/partners/501/receivable-summary', $this->mh())->assertOk()->assertJsonPath('data.overdue_debt_cents', 3000);

        // ② 可以再转一次（新的违约账单），执行后退回 → 又恢复待追
        $p2 = $this->toPenalty($d->id);
        $this->assertNotSame($p1, $p2);
        $this->postJson("/api/v1/internal/billing/penalties/{$p2}/execute", ['operator_id' => 41], $this->internal(0, 'partner-service'))->assertOk();
        $this->postJson("/api/v1/internal/billing/penalties/{$p2}/reverse", ['reason' => '复核撤销', 'idempotency_key' => 'rv-p2', 'operator_id' => 41, 'approver_id' => 42],
            $this->internal(0, 'partner-service'))->assertOk();
        $x = DB::table('partner_debts')->where('id', $d->id)->first();
        $this->assertSame(['OVERDUE', 0], [$x->stage, (int) $x->recovered_cents]);
        $this->assertSame([3000, -3000, 3000, -3000], DB::table('partner_debt_applications')->where('debt_id', $d->id)->orderBy('id')->pluck('amount_cents')->map(fn ($v) => (int) $v)->all());

        // ③ 恢复后照常收款结清
        $op = $this->postJson("/api/v1/billing/admin/settlements/{$sid}/receivable-received", ['amount_cents' => 3000, 'bank_serial_no' => 'B1'], $this->admin(900))->assertOk()->json('data.op_no');
        $this->postJson("/api/v1/billing/admin/settlements/ops/{$op}/approve", [], $this->admin(901))->assertOk();
        $this->assertSame('CLEARED', DB::table('partner_debts')->where('id', $d->id)->value('stage'));

        // 和欠款无关的违约账单撤销不受影响
        $n = $this->postJson('/api/v1/internal/billing/penalties', ['company_id' => 8, 'amount_cents' => 100, 'idempotency_key' => 'plain-p', 'operator_id' => 41, 'approver_id' => 42, 'reason' => 'x'],
            $this->internal(0, 'partner-service'))->assertOk()->json('data.order_no');
        $this->postJson("/api/v1/internal/billing/penalties/{$n}/cancel", ['reason' => 'x', 'operator_id' => 41], $this->internal(0, 'partner-service'))->assertOk();
        $this->assertSame([], app(Reconciler::class)->checkSettlement());
        $this->assertSame([], app(Reconciler::class)->checkCompany(7));
    }
}
