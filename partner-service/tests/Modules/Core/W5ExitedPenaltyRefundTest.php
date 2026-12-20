<?php

namespace Tests\Modules\Core;

use App\Modules\Core\Services\ExitedPenaltyRefunds;
use App\Modules\Score\Services\PenaltyBills;
use Illuminate\Support\Facades\DB;
use Tests\Modules\Score\ScoreTestCase;

/**
 * W5（Y §4 遗留第 3 条）：已退出主体的违约金撤销退回保证金后，自动发起 WALLET_REFUND 双人审核单——
 * 只发起、不执行（不调 billing 的 refund-to-cash），幂等（重复回调 / 事件重派 / 审核单结束后都不再发起），审核通过才执行。
 */
class W5ExitedPenaltyRefundTest extends ScoreTestCase
{
    private function executedBill(int $company): array
    {
        $this->reviewPostMembers([901, 902, 903]);
        $mid = $this->activeMembership($company);
        $sid = $this->subjectId($mid);
        $b = $this->ok($this->postJson('/api/v1/partner/admin/score/penalty-bills', [
            'subject_id' => $sid, 'amount_cents' => 30000, 'violation_type' => 'FAKE_INFO', 'description' => '虚假宣传',
        ], $this->admin(901)));
        $this->ok($this->postJson('/api/v1/partner/admin/score/penalty-bills/'.$b['bill_no'].'/approve', [], $this->admin(902)));
        app(PenaltyBills::class)->execute($b['bill_no']);

        return [$mid, $sid, DB::table('ps_penalty_bills')->where('bill_no', $b['bill_no'])->first()];
    }

    private function reversedCallback(object $bill, string $wallet = 'DEPOSIT', int $typed = 30000, ?string $eventKey = null): void
    {
        $this->billingCallback(array_filter([
            'order_no' => $bill->billing_no, 'status' => 'REVERSED', 'company_id' => (int) $bill->company_id, 'amount_cents' => 30000, 'type' => 'PENALTY',
            'event_key' => $eventKey,
            'penalty' => ['reversed_typed_cents' => $typed, 'reversed_cash_cents' => 30000 - $typed, 'reversed_wallet_code' => $typed > 0 ? $wallet : null],
        ], static fn ($v) => $v !== null))->assertOk();
    }

    private function requests(): \Illuminate\Support\Collection
    {
        return DB::table('pt_admin_requests')->where('action', 'WALLET_REFUND')->get();
    }

    public function test_exited_subject_gets_wallet_refund_review_only_once_and_not_executed(): void
    {
        [$mid, $sid, $bill] = $this->executedBill(2401);
        $this->forceStatus($mid, 'EXITED');
        $this->billingCalls = [];

        $this->reversedCallback($bill);
        $this->assertSame('REVERSED', DB::table('ps_penalty_bills')->where('id', $bill->id)->value('status'));
        $reqs = $this->requests();
        $this->assertCount(1, $reqs);
        $req = $reqs->first();
        $this->assertSame('PENDING', $req->status);
        $this->assertSame(0, (int) $req->requested_by, '系统发起');
        $p = json_decode((string) $req->payload, true);
        $this->assertSame(['refund-to-cash', 2401, 'DEPOSIT', 30000, 'EXIT', $sid], [$p['op'], $p['company_id'], $p['wallet_code'], $p['amount_cents'], $p['reason_code'], $p['subject_id']]);
        $this->assertSame(ExitedPenaltyRefunds::key((string) $bill->billing_no), $p['idempotency_key']);
        // 只发起：没有调 billing 退钱
        $this->assertSame([], $this->callSeq('/typed-wallets/refund-to-cash'));
        $this->assertSame([], $this->callSeq('/typed-wallets/transfer-to-cash'));
        $this->assertTrue(DB::table('pt_todos')->where('ref_key', 'wallet-refund:'.$p['idempotency_key'])->exists());

        // 幂等：billing 重复回调（同 event_key 被事件表去重；换 event_key 的重发也不再建单）、监听器重派
        $this->reversedCallback($bill);
        $this->reversedCallback($bill, 'DEPOSIT', 30000, $bill->billing_no.':REVERSED:retry');
        app(ExitedPenaltyRefunds::class)->onReversed((string) $bill->billing_no, ['status' => 'REVERSED', 'reversed_typed_cents' => 30000, 'reversed_wallet_code' => 'DEPOSIT']);
        $this->assertCount(1, $this->requests());

        // 仍是双人：系统发起的单由资金岗的一位平台管理员复核后才执行；billing 侧 operator = 系统操作人、approver = 复核人
        $this->postJson('/api/v1/partner/admin/reviews/'.$req->id.'/approve', [], $this->admin(904))->assertStatus(403);
        $this->assertSame([], $this->callSeq('/typed-wallets/refund-to-cash'));
        // XB2（RB2 P1-4）：系统发起 → 两位不同的资金岗审核人；第一位只记下来
        $this->assertSame('PENDING', $this->ok($this->postJson('/api/v1/partner/admin/reviews/'.$req->id.'/approve', [], $this->admin(901)))['status']);
        $this->assertSame([], $this->callSeq('/typed-wallets/refund-to-cash'));
        $this->postJson('/api/v1/partner/admin/reviews/'.$req->id.'/approve', [], $this->admin(901))->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $this->assertSame([], $this->callSeq('/typed-wallets/refund-to-cash'));
        $this->ok($this->postJson('/api/v1/partner/admin/reviews/'.$req->id.'/approve', [], $this->admin(902)));
        $call = collect($this->billingCalls)->first(fn ($c) => $c['path'] === '/typed-wallets/refund-to-cash');
        $this->assertNotNull($call);
        $this->assertSame(902, (int) $call['body']['approver_id']);
        $this->assertSame((int) config('partner.system_operator_id', 1), (int) $call['body']['operator_id']);
        $this->assertSame('EXIT', $call['body']['reason_code']);
        $this->assertSame(30000, (int) $call['body']['amount_cents']);

        // 审核单结束后再来回调 / 重派：不再发起第二张
        app(ExitedPenaltyRefunds::class)->onReversed((string) $bill->billing_no, ['status' => 'REVERSED', 'reversed_typed_cents' => 30000, 'reversed_wallet_code' => 'DEPOSIT']);
        $this->assertCount(1, $this->requests());
    }

    public function test_reapplied_subject_approval_drops_exit_reason_code(): void
    {
        [$mid, $sid, $bill] = $this->executedBill(2402);
        $this->forceStatus($mid, 'EXITED');
        $this->reversedCallback($bill);
        $req = $this->requests()->first();
        // 发起后、审核前主体又入驻了：执行时不带 EXIT（billing 按 EXCESS_ONLY 只退超出应缴的部分）
        $this->activeMembership(2402, 'SW_SP', 'SW_CERT');
        $this->ok($this->postJson('/api/v1/partner/admin/reviews/'.$req->id.'/approve', [], $this->admin(901)));
        $this->ok($this->postJson('/api/v1/partner/admin/reviews/'.$req->id.'/approve', [], $this->admin(902)));
        $call = collect($this->billingCalls)->first(fn ($c) => $c['path'] === '/typed-wallets/refund-to-cash');
        $this->assertArrayNotHasKey('reason_code', $call['body']);
    }

    public function test_no_review_when_subject_still_active_or_money_back_to_cash(): void
    {
        // 主体仍在册：退回的保证金继续当保证金
        [, , $bill] = $this->executedBill(2403);
        $this->reversedCallback($bill);
        $this->assertCount(0, $this->requests());

        // 已退出但退回的是现金（没扣过保证金）：钱已经在企业余额里
        [$mid2, , $bill2] = $this->executedBill(2404);
        $this->forceStatus($mid2, 'EXITED');
        $this->reversedCallback($bill2, 'DEPOSIT', 0);
        $this->assertCount(0, $this->requests());

        // 已退出但退回到预存款：不归这里管（预存款退出后由结算 / 清扫转现金）
        [$mid3, , $bill3] = $this->executedBill(2405);
        $this->forceStatus($mid3, 'EXITED');
        $this->reversedCallback($bill3, 'PREPAID', 30000);
        $this->assertCount(0, $this->requests());
        $this->assertSame([], $this->callSeq('/typed-wallets/refund-to-cash'));
    }
}
