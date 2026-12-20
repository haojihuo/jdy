<?php

namespace Tests\Modules\Score;

use App\Modules\Core\Events\PartnerEvents;
use App\Modules\Score\Services\PenaltyBills;
use Illuminate\Support\Facades\DB;

/** 违约账单：双人复核 → billing 冻结 → 申诉冻结期不执行 → 驳回后执行 / 欠费标记 / 补缴清除；非法迁移 409 */
class PenaltyBillTest extends ScoreTestCase
{
    private function bill(int $sid, int $by = 901): array
    {
        return $this->ok($this->postJson('/api/v1/partner/admin/score/penalty-bills', [
            'subject_id' => $sid, 'amount_cents' => 50000, 'violation_type' => 'FAKE_INFO', 'description' => '虚假宣传', 'evidence' => ['123'],
        ], $this->admin($by)));
    }

    public function test_dual_review_and_billing_body(): void
    {
        $mid = $this->activeMembership(2201);
        $sid = $this->subjectId($mid);
        $b = $this->bill($sid);
        $this->assertSame('PENDING_REVIEW', $b['status']);
        $this->postJson('/api/v1/partner/admin/score/penalty-bills', ['subject_id' => $sid, 'amount_cents' => 100], $this->admin())->assertStatus(422);
        $this->postJson('/api/v1/partner/admin/score/penalty-bills/'.$b['bill_no'].'/approve', [], $this->admin(901))
            ->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $this->assertSame([], $this->callSeq('/penalties'));
        $after = $this->ok($this->postJson('/api/v1/partner/admin/score/penalty-bills/'.$b['bill_no'].'/approve', [], $this->admin(902)));
        $this->assertSame('FROZEN', $after['status']);
        $call = collect($this->billingCalls)->firstWhere('path', '/penalties');
        $this->assertSame(901, (int) $call['body']['operator_id']);
        $this->assertSame(902, (int) $call['body']['approver_id']);
        $this->assertSame('PARTNER_PENALTY', $call['body']['ref_type']);
        $this->assertSame('partner-penalty:'.$b['bill_no'], $call['body']['idempotency_key']);
        // 已复核再复核：非法迁移
        $this->postJson('/api/v1/partner/admin/score/penalty-bills/'.$b['bill_no'].'/approve', [], $this->admin(903))->assertStatus(409);
        // 证据登记进 pt_files，共享给被罚企业
        $this->assertTrue(DB::table('pt_files')->where('oss_file_id', 123)->where('ref_type', 'penalty_bill')->where('shared_company_id', 2201)->exists());
    }

    public function test_appeal_freezes_execution_then_rejected_appeal_executes_with_arrears(): void
    {
        $mid = $this->activeMembership(2202);
        $sid = $this->subjectId($mid);
        $b = $this->bill($sid);
        $this->ok($this->postJson('/api/v1/partner/admin/score/penalty-bills/'.$b['bill_no'].'/approve', [], $this->admin(902)));

        // 伙伴申诉：账单进 APPEALING，身份挂 PENALTY_APPEALING；伙伴非管理员成员不能申诉
        $this->postJson('/api/v1/partner/score/me/appeals', ['target_type' => 'PENALTY_BILL', 'target_id' => $b['bill_no'], 'reason' => '不认'], $this->gw(2202, 11, 'member'))->assertStatus(403);
        $ap = $this->ok($this->postJson('/api/v1/partner/score/me/appeals', ['target_type' => 'PENALTY_BILL', 'target_id' => $b['bill_no'], 'reason' => '不认'], $this->gw(2202)));
        $this->postJson('/api/v1/partner/score/me/appeals', ['target_type' => 'PENALTY_BILL', 'target_id' => $b['bill_no'], 'reason' => '再申'], $this->gw(2202))->assertStatus(409);
        $this->assertSame('APPEALING', DB::table('ps_penalty_bills')->where('bill_no', $b['bill_no'])->value('status'));
        $this->assertContains('PENALTY_APPEALING', $this->flags($mid));

        // 申诉期过了也不执行
        DB::table('ps_penalty_bills')->where('bill_no', $b['bill_no'])->update(['appeal_due_at' => now()->subDay()]);
        app(PenaltyBills::class)->executeDue();
        $this->assertSame([], $this->callSeq('/execute'));

        // 复核人不能是原经办 / 原复核
        $this->postJson('/api/v1/partner/admin/score/appeals/'.$ap['appeal_no'].'/decide', ['result' => 'REJECTED'], $this->admin(901))->assertStatus(409);
        $this->postJson('/api/v1/partner/admin/score/appeals/'.$ap['appeal_no'].'/decide', ['result' => 'REJECTED'], $this->admin(902))->assertStatus(409);
        $this->arrearsOnExecute = 20000;
        $this->ok($this->postJson('/api/v1/partner/admin/score/appeals/'.$ap['appeal_no'].'/decide', ['result' => 'REJECTED', 'note' => '证据充分'], $this->admin(903)));
        $row = DB::table('ps_penalty_bills')->where('bill_no', $b['bill_no'])->first();
        $this->assertSame('EXECUTED', $row->status);
        $this->assertSame(20000, (int) $row->arrears_cents);
        $this->assertContains('ARREARS', $this->flags($mid));
        $this->assertNotContains('PENALTY_APPEALING', $this->flags($mid));
        // 可配置评分事件 PENALTY_BILL（−5）
        $this->assertSame(1, DB::table('ps_score_events')->where('subject_id', $sid)->where('type_code', 'PENALTY_BILL')->count());

        // 补缴：A 把 billing 回调转成 billing.order_paid（ref_type=PARTNER_PENALTY）
        PartnerEvents::emit('billing.order_paid', ['ref_type' => 'PARTNER_PENALTY', 'ref_id' => $b['bill_no'], 'company_id' => 2202], 'billing:paid:'.$b['bill_no']);
        $this->assertNotContains('ARREARS', $this->flags($mid));
    }

    public function test_cancel_needs_second_person_and_only_when_frozen(): void
    {
        $mid = $this->activeMembership(2203);
        $b = $this->bill($this->subjectId($mid));
        $this->postJson('/api/v1/partner/admin/score/penalty-bills/'.$b['bill_no'].'/cancel', ['reason' => 'x'], $this->admin(903))->assertStatus(409);
        $this->ok($this->postJson('/api/v1/partner/admin/score/penalty-bills/'.$b['bill_no'].'/approve', [], $this->admin(902)));
        $this->ok($this->postJson('/api/v1/partner/admin/score/penalty-bills/'.$b['bill_no'].'/cancel', ['reason' => '误开'], $this->admin(903)));
        $this->postJson('/api/v1/partner/admin/score/penalty-bills/'.$b['bill_no'].'/cancel-approve', [], $this->admin(903))->assertStatus(409);
        $this->ok($this->postJson('/api/v1/partner/admin/score/penalty-bills/'.$b['bill_no'].'/cancel-approve', [], $this->admin(904)));
        $this->assertSame('CANCELLED', DB::table('ps_penalty_bills')->where('bill_no', $b['bill_no'])->value('status'));
        $this->assertSame(['POST /penalties', 'POST /penalties/'.DB::table('ps_penalty_bills')->where('bill_no', $b['bill_no'])->value('billing_no').'/cancel'], $this->callSeq('/penalties'));
    }

    public function test_exit_registers_and_resolves_obligations(): void
    {
        $mid = $this->activeMembership(2204);
        $b = $this->bill($this->subjectId($mid));
        $this->forceStatus($mid, 'EXITING');
        // 直接投给 E 的监听器：走总线时 A 自己的监听器会因「没有义务」把身份立即结束退出，测不到登记
        app(\App\Modules\Score\Listeners\EventIngest::class)->handle(new \App\Modules\Core\Events\PartnerEvent('membership.exit_requested', ['membership_id' => $mid, 'subject_id' => $this->subjectId($mid)], 'exit:'.$mid));
        $this->assertSame(1, DB::table('pt_exit_obligations')->where('membership_id', $mid)->where('owner', 'SCORE')->where('status', 'OPEN')->count());
        $this->ok($this->postJson('/api/v1/partner/admin/score/penalty-bills/'.$b['bill_no'].'/reject', ['note' => '不成立'], $this->admin(902)));
        app(\App\Modules\Score\Services\ExitObligations::class)->sweep();
        $this->assertSame(0, DB::table('pt_exit_obligations')->where('membership_id', $mid)->where('owner', 'SCORE')->where('status', 'OPEN')->count());
    }
}
