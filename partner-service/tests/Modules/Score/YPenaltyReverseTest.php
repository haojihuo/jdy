<?php

namespace Tests\Modules\Score;

use App\Modules\Core\Events\PartnerEvents;
use App\Modules\Score\Services\PenaltyBills;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Y：违约账单执行后撤销接 billing POST /penalties/{no}/reverse（X1 §4）；违约账单双人审核走 DualReview::assertReviewers；
 * 资金审核岗不足 2 人时给出明确错误（REVIEW_POST_UNDERSTAFFED）和平台端提示（/admin/reviews 的 review_post）。
 */
class YPenaltyReverseTest extends ScoreTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $base = $this->billingHook;
        $this->billingHook = function (string $method, string $path, array $body) use ($base) {
            if ($method === 'POST' && preg_match('#^/penalties/([^/]+)/reverse$#', $path, $m)) {
                return Http::response(['code' => 'OK', 'data' => ['order_no' => $m[1], 'status' => 'PAID',
                    'penalty' => ['status' => 'REVERSED', 'reversed_cash_cents' => 30000, 'reversed_typed_cents' => 0, 'written_off_cents' => 20000]]]);
            }

            return $base($method, $path, $body);
        };
    }

    private function executedBill(int $company, int $arrears = 20000): array
    {
        $mid = $this->activeMembership($company);
        $sid = $this->subjectId($mid);
        $b = $this->ok($this->postJson('/api/v1/partner/admin/score/penalty-bills', [
            'subject_id' => $sid, 'amount_cents' => 50000, 'violation_type' => 'FAKE_INFO', 'description' => '虚假宣传', 'flag' => 'OUTREACH_BLOCKED',
        ], $this->admin(901)));
        $this->ok($this->postJson('/api/v1/partner/admin/score/penalty-bills/'.$b['bill_no'].'/approve', [], $this->admin(902)));
        $this->arrearsOnExecute = $arrears;
        app(PenaltyBills::class)->execute($b['bill_no']);

        return [$mid, $sid, DB::table('ps_penalty_bills')->where('bill_no', $b['bill_no'])->first()];
    }

    public function test_manual_reverse_goes_through_dual_review_then_billing_reverse(): void
    {
        $this->reviewPostMembers([901, 902, 903, 904]);
        [$mid, $sid, $bill] = $this->executedBill(2301);
        $this->assertContains('ARREARS', $this->flags($mid));

        // 冻结中的撤销入口对已执行的单 409；执行后撤销入口不在资金岗的人不能发起
        $this->postJson('/api/v1/partner/admin/score/penalty-bills/'.$bill->bill_no.'/cancel', ['reason' => 'x'], $this->admin(903))->assertStatus(409);
        $this->postJson('/api/v1/partner/admin/score/penalty-bills/'.$bill->bill_no.'/reverse', ['reason' => '证据有误'], $this->admin(905))
            ->assertStatus(403)->assertJsonPath('code', 'REVIEWER_NOT_IN_POST');
        $r = $this->ok($this->postJson('/api/v1/partner/admin/score/penalty-bills/'.$bill->bill_no.'/reverse', ['reason' => '证据有误'], $this->admin(903)));
        $rid = (int) $r['review']['id'];
        $this->assertSame('PENALTY_REVERSE', $r['review']['action']);
        $this->assertSame('EXECUTED', $r['status']);
        // 同一账单同时只有一张待审单
        $again = $this->ok($this->postJson('/api/v1/partner/admin/score/penalty-bills/'.$bill->bill_no.'/reverse', ['reason' => '再来'], $this->admin(904)));
        $this->assertSame($rid, (int) $again['review']['id']);

        // 发起人自己复核 → 409；不在岗的人 → 403；另一位在岗的 → 执行
        $this->postJson('/api/v1/partner/admin/reviews/'.$rid.'/approve', [], $this->admin(903))->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $this->postJson('/api/v1/partner/admin/reviews/'.$rid.'/approve', [], $this->admin(905))->assertStatus(403);
        $this->assertSame([], $this->callSeq('/reverse'));
        $ok = $this->ok($this->postJson('/api/v1/partner/admin/reviews/'.$rid.'/approve', [], $this->admin(904)));
        $this->assertSame('EXECUTED', $ok['status']);

        $call = collect($this->billingCalls)->first(fn ($c) => str_ends_with($c['path'], '/reverse'));
        $this->assertSame('/penalties/'.rawurlencode((string) $bill->billing_no).'/reverse', $call['path']);
        $this->assertSame(903, (int) $call['body']['operator_id']);
        $this->assertSame(904, (int) $call['body']['approver_id']);
        $this->assertSame('pnrev:'.$bill->billing_no, $call['body']['idempotency_key']);

        $row = DB::table('ps_penalty_bills')->where('id', $bill->id)->first();
        $this->assertSame('REVERSED', $row->status);
        $this->assertSame(0, (int) $row->arrears_cents);
        $this->assertNotContains('ARREARS', $this->flags($mid));
        $this->assertNotContains('OUTREACH_BLOCKED', $this->flags($mid));

        // billing 回调 REVERSED 再到：幂等
        PartnerEvents::emit('billing.penalty_reversed', ['order_no' => $bill->billing_no, 'penalty' => ['status' => 'REVERSED']], 'billing:'.$bill->billing_no.':REVERSED');
        $this->assertSame('REVERSED', DB::table('ps_penalty_bills')->where('id', $bill->id)->value('status'));
        $this->assertCount(1, $this->callSeq('/reverse'));
    }

    public function test_revoked_penalty_with_executed_bill_opens_system_reverse_request(): void
    {
        $this->reviewPostMembers([901, 902, 904]);
        [$mid, $sid, $bill] = $this->executedBill(2302, 0);
        // 处罚单关联这张账单（模拟历史数据：处罚单终局前账单已执行）
        $pid = DB::table('ps_penalties')->insertGetId([
            'penalty_no' => 'PX'.$bill->id, 'subject_id' => $sid, 'source' => 'COMPLAINT', 'source_ref' => null, 'bill_no' => $bill->bill_no,
            'status' => 'PENDING_FINAL', 'created_at' => now(), 'updated_at' => now(),
        ]);
        app(\App\Modules\Score\Services\Complaints::class)->revokePenalty(DB::table('ps_penalties')->where('id', $pid)->first(), 903, '申诉成立');

        $req = DB::table('pt_admin_requests')->where('action', 'PENALTY_REVERSE')->where('target_id', $bill->bill_no)->first();
        $this->assertNotNull($req, '已执行的账单应自动发起执行后撤销复核');
        $this->assertSame(0, (int) $req->requested_by, '裁定人 903 不在资金岗 → 系统发起');
        $this->assertSame('EXECUTED', DB::table('ps_penalty_bills')->where('id', $bill->id)->value('status'));

        // 系统发起：复核人不能是系统操作账号；要两位不同的岗内审核人（XB2），billing operator = 系统操作账号
        // XB2（RB2 P1-4）：系统发起 → 先由另一位资金岗成员（904）批第一道，902 复核才执行
        $this->assertSame('PENDING', $this->ok($this->postJson('/api/v1/partner/admin/reviews/'.$req->id.'/approve', [], $this->admin(904)))['status']);
        $this->ok($this->postJson('/api/v1/partner/admin/reviews/'.$req->id.'/approve', [], $this->admin(902)));
        $call = collect($this->billingCalls)->first(fn ($c) => str_ends_with($c['path'], '/reverse'));
        $this->assertSame((int) config('partner.system_operator_id', 1), (int) $call['body']['operator_id']);
        $this->assertSame(902, (int) $call['body']['approver_id']);
        $this->assertSame('REVERSED', DB::table('ps_penalty_bills')->where('id', $bill->id)->value('status'));
    }

    public function test_bill_review_uses_assert_reviewers_and_understaffed_post_is_explained(): void
    {
        $this->reviewPostMembers([902]); // 只有 1 人在岗
        $mid = $this->activeMembership(2303);
        $sid = $this->subjectId($mid);
        $b = $this->ok($this->postJson('/api/v1/partner/admin/score/penalty-bills', [
            'subject_id' => $sid, 'amount_cents' => 50000, 'violation_type' => 'FAKE_INFO', 'description' => '虚假宣传',
        ], $this->admin(901)));
        $res = $this->postJson('/api/v1/partner/admin/score/penalty-bills/'.$b['bill_no'].'/approve', [], $this->admin(902));
        $res->assertStatus(409)->assertJsonPath('code', 'REVIEW_POST_UNDERSTAFFED');
        $this->assertStringContainsString('至少配 2 位', (string) $res->json('message'));
        $this->assertSame([], $this->callSeq('/penalties'));

        // 平台端审核单列表带在岗情况
        $q = $this->ok($this->getJson('/api/v1/partner/admin/reviews', $this->admin(902)));
        $this->assertTrue($q['review_post']['enforced']);
        $this->assertSame(1, $q['review_post']['members']);
        $this->assertFalse($q['review_post']['enough']);
        $this->assertNotEmpty($q['review_post']['message']);

        // 补够两人：发起人 901 不在岗 → 403；901 入岗后 902 复核通过
        $this->reviewPostMembers([903]);
        $this->postJson('/api/v1/partner/admin/score/penalty-bills/'.$b['bill_no'].'/approve', [], $this->admin(902))->assertStatus(403)->assertJsonPath('code', 'REVIEWER_NOT_IN_POST');
        $this->reviewPostMembers([901]);
        $this->assertSame('FROZEN', $this->ok($this->postJson('/api/v1/partner/admin/score/penalty-bills/'.$b['bill_no'].'/approve', [], $this->admin(902)))['status']);
        $this->assertTrue($this->ok($this->getJson('/api/v1/partner/admin/reviews', $this->admin(902)))['review_post']['enough']);
    }
}
