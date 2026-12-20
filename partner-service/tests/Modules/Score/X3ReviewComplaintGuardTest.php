<?php

namespace Tests\Modules\Score;

use App\Modules\Score\Services\Complaints;
use App\Modules\Score\Services\PenaltyBills;
use App\Modules\Score\Services\Reviews;
use App\Modules\Score\Services\ServiceLinks;
use Illuminate\Support\Facades\DB;

/**
 * 复核修复 X3：
 *   R1 P1-2 企业侧撤诉 / 接受调解 / 补充证据 / 追评 / 改评只许发起人本人或企业超管、管理员；
 *   R1 P1-3 匿名评价对伙伴端与公开页不返回能反查企业的字段，平台端与评价企业自己照常可见；
 *   投诉处罚单未终局时，违约账单申诉期满也不执行（否则处罚申诉成立后钱退不回）。
 */
class X3ReviewComplaintGuardTest extends ScoreTestCase
{
    private const CP = '/api/v1/partner/score/complaints/';

    /** 对接人是 55 的委托服务记录 */
    private function linkWithContact(int $mid, int $client, string $ref, int $contact = 55): object
    {
        $m = DB::table('pt_memberships')->where('id', $mid)->first();
        $id = ServiceLinks::upsert((int) $m->subject_id, $mid, (string) $m->role_type_code, $client, 'DELEGATION', $ref, 'ACTIVE', now()->subDays(10), null, $contact);
        DB::table('ps_service_links')->where('id', $id)->update(['submissions' => 1]);

        return DB::table('ps_service_links')->where('id', $id)->first();
    }

    public function test_complaint_actions_need_complainant_or_admin(): void
    {
        $mid = $this->activeMembership(2401);
        $this->linkWithContact($mid, 3401, 'D-X3-1');
        $type = array_key_first(Complaints::TYPES);
        // 对接人（member 角色）发起
        $c = $this->ok($this->postJson('/api/v1/partner/score/complaints', ['target' => 'delegation:D-X3-1', 'type' => $type, 'content' => '交付拖延了两周'], $this->gw(3401, 55, 'member')));
        $no = $c['complaint_no'];
        $this->assertTrue($c['can_act']);

        // 同企业的其他普通成员：看得到但不能撤 / 补充；can_act=false
        $other = $this->gw(3401, 66, 'member');
        $this->assertFalse($this->ok($this->getJson(self::CP.$no, $other))['can_act']);
        $this->postJson(self::CP.$no.'/withdraw', ['reason' => '串通撤诉'], $other)->assertStatus(403)->assertJsonPath('code', 'STAFF_FORBIDDEN');
        $this->postJson(self::CP.$no.'/supplement', ['content' => '补充'], $other)->assertStatus(403);
        // 发起人本人可补充
        $this->ok($this->postJson(self::CP.$no.'/supplement', ['content' => '补充聊天记录'], $this->gw(3401, 55, 'member')));

        // 进入调解：普通成员不能接受调解，状态不变
        $this->ok($this->postJson('/api/v1/partner/admin/score/complaints/'.$no.'/accept', [], $this->admin()));
        $this->ok($this->postJson('/api/v1/partner/admin/score/complaints/'.$no.'/mediate', ['note' => '建议和解'], $this->admin()));
        $this->postJson(self::CP.$no.'/mediation-accept', [], $other)->assertStatus(403);
        $this->assertSame('MEDIATING', DB::table('ps_complaints')->where('complaint_no', $no)->value('status'));
        // 列表里也带 can_act
        $list = $this->ok($this->getJson('/api/v1/partner/score/complaints', $other));
        $this->assertFalse($list['items'][0]['can_act']);
        // 企业管理员（非发起人）可以接受调解
        $done = $this->ok($this->postJson(self::CP.$no.'/mediation-accept', [], $this->gw(3401, 77, 'admin')));
        $this->assertSame('CLOSED', $done['status']);
        $this->assertSame('SETTLED', $done['ruling']);
    }

    public function test_complainant_member_can_withdraw_and_platform_created_needs_admin(): void
    {
        $mid = $this->activeMembership(2402);
        $this->linkWithContact($mid, 3402, 'D-X3-2');
        $type = array_key_first(Complaints::TYPES);
        $no = $this->ok($this->postJson('/api/v1/partner/score/complaints', ['target' => 'delegation:D-X3-2', 'type' => $type, 'content' => '响应很慢'], $this->gw(3402, 55, 'member')))['complaint_no'];
        $this->assertSame('WITHDRAWN', $this->ok($this->postJson(self::CP.$no.'/withdraw', [], $this->gw(3402, 55, 'member')))['status']);

        // 平台代建（没有发起人）：只有企业管理员能撤
        $pno = $this->ok($this->postJson('/api/v1/partner/admin/score/complaints', ['subject_id' => $this->subjectId($mid), 'type' => $type, 'content' => '代建', 'client_company_id' => 3402], $this->admin()))['complaint_no'];
        $this->postJson(self::CP.$pno.'/withdraw', [], $this->gw(3402, 55, 'member'))->assertStatus(403);
        $this->ok($this->postJson(self::CP.$pno.'/withdraw', [], $this->gw(3402, 10, 'super_admin')));
    }

    public function test_review_append_and_edit_need_reviewer_or_admin(): void
    {
        $mid = $this->activeMembership(2403);
        $link = $this->linkWithContact($mid, 3403, 'D-X3-3');
        app(Reviews::class)->openTask($link, 'DELEGATION', 'D-X3-3');
        $r = $this->ok($this->postJson('/api/v1/partner/score/reviews', ['target' => 'delegation:D-X3-3', 'stars' => 4, 'content' => '还行'], $this->gw(3403, 55, 'member')));
        $other = $this->gw(3403, 66, 'member');
        $this->postJson('/api/v1/partner/score/reviews/'.$r['id'].'/append', ['content' => '冒名追评'], $other)->assertStatus(403);
        $this->putJson('/api/v1/partner/score/reviews/'.$r['id'], ['stars' => 1], $other)->assertStatus(403);
        $this->assertNull(DB::table('ps_reviews')->where('id', $r['id'])->value('append_content'));
        // 列表对无权成员不显示追评 / 修改按钮
        $mine = $this->ok($this->getJson('/api/v1/partner/score/my-reviews', $other));
        $this->assertFalse($mine['items'][0]['can_append']);
        $this->assertFalse($mine['items'][0]['can_edit']);
        // 评价人本人可以；企业管理员也可以（这里用本人）
        $this->assertTrue($this->ok($this->getJson('/api/v1/partner/score/my-reviews', $this->gw(3403, 55, 'member')))['items'][0]['can_append']);
        $this->assertSame('后续维护也不错', $this->ok($this->postJson('/api/v1/partner/score/reviews/'.$r['id'].'/append', ['content' => '后续维护也不错'], $this->gw(3403, 55, 'member')))['append_content']);
        $this->ok($this->putJson('/api/v1/partner/score/reviews/'.$r['id'], ['stars' => 5], $this->gw(3403, 77, 'admin')));
    }

    public function test_anonymous_review_hides_traceable_fields_from_partner_and_public(): void
    {
        $mid = $this->activeMembership(2404);
        $sid = $this->subjectId($mid);
        $l1 = $this->delegationLink($mid, 3404, 'D-X3-ANON');
        $l2 = $this->delegationLink($mid, 3405, 'D-X3-OPEN');
        app(Reviews::class)->openTask($l1, 'DELEGATION', 'D-X3-ANON');
        app(Reviews::class)->openTask($l2, 'DELEGATION', 'D-X3-OPEN');
        $anon = $this->ok($this->postJson('/api/v1/partner/score/reviews', ['target' => 'delegation:D-X3-ANON', 'stars' => 3, 'anonymous' => true], $this->gw(3404)));
        $this->ok($this->postJson('/api/v1/partner/score/reviews/'.$anon['id'].'/append', ['content' => '追评'], $this->gw(3404)));
        $open = $this->ok($this->postJson('/api/v1/partner/score/reviews', ['target' => 'delegation:D-X3-OPEN', 'stars' => 5], $this->gw(3405)));

        $byId = fn (array $items) => collect($items)->keyBy('id');
        // 伙伴端
        $p = $byId($this->ok($this->getJson('/api/v1/partner/score/me/reviews', $this->gw(2404)))['items']);
        $a = $p[$anon['id']];
        foreach (['trigger_type', 'trigger_ref', 'membership_id', 'weight'] as $k) {
            $this->assertNull($a[$k], $k);
        }
        $this->assertSame(0, $a['client_company_id']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $a['created_at']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $a['append_at']);
        $this->assertStringNotContainsString('D-X3-ANON', json_encode($a, JSON_UNESCAPED_UNICODE));
        // 非匿名的照常给
        $this->assertSame('D-X3-OPEN', $p[$open['id']]['trigger_ref']);
        $this->assertSame(3405, $p[$open['id']]['client_company_id']);

        // 公开页（其他企业看伙伴评价）
        $pub = $byId($this->ok($this->getJson('/api/v1/partner/score/partners/'.$sid.'/reviews', $this->gw(3999)))['items']);
        $this->assertNull($pub[$anon['id']]['trigger_ref']);
        $this->assertNull($pub[$anon['id']]['membership_id']);
        $this->assertStringNotContainsString('D-X3-ANON', json_encode($pub[$anon['id']], JSON_UNESCAPED_UNICODE));

        // 平台端仍可见
        $adm = $byId($this->ok($this->getJson('/api/v1/partner/admin/score/reviews?subject_id='.$sid, $this->admin()))['items']);
        $this->assertSame('D-X3-ANON', $adm[$anon['id']]['trigger_ref']);
        $this->assertSame(3404, $adm[$anon['id']]['client_company_id']);
        // 评价企业自己可见
        $own = $this->ok($this->getJson('/api/v1/partner/score/my-reviews', $this->gw(3404)))['items'][0];
        $this->assertSame('D-X3-ANON', $own['trigger_ref']);
    }

    /** 投诉裁定开出的违约账单：伙伴只对处罚单申诉时，账单申诉期满也不执行；处罚申诉成立 → 账单撤销 */
    public function test_bill_waits_for_complaint_penalty_final(): void
    {
        [$mid, $no, $bill] = $this->ruledWithBill(2405, 3406, 'D-X3-5');
        $pn = DB::table('ps_penalties')->where('source_ref', $no)->value('penalty_no');
        $ap = $this->ok($this->postJson('/api/v1/partner/score/me/appeals', ['target_type' => 'PENALTY', 'target_id' => $pn, 'reason' => '不认这个裁定'], $this->gw(2405)));
        DB::table('ps_penalty_bills')->where('bill_no', $bill)->update(['appeal_due_at' => now()->subDay()]);
        $this->assertSame(0, app(PenaltyBills::class)->executeDue());
        $this->assertSame([], $this->callSeq('/execute'));
        $this->assertTrue(app(PenaltyBills::class)->view(app(PenaltyBills::class)->get($bill))['held_by_penalty']);

        $this->ok($this->postJson('/api/v1/partner/admin/score/appeals/'.$ap['appeal_no'].'/decide', ['result' => 'UPHELD', 'note' => '证据不足'], $this->admin(905)));
        $this->assertSame('CANCELLED', DB::table('ps_penalty_bills')->where('bill_no', $bill)->value('status'));
        $this->assertSame([], $this->callSeq('/execute'));
    }

    public function test_bill_executes_after_complaint_penalty_finalized(): void
    {
        [$mid, $no, $bill] = $this->ruledWithBill(2406, 3407, 'D-X3-6');
        DB::table('ps_penalty_bills')->where('bill_no', $bill)->update(['appeal_due_at' => now()->subDay()]);
        $this->assertSame(0, app(PenaltyBills::class)->executeDue());
        // 处罚单申诉期满、无申诉 → 终局 → 下一轮执行账单
        DB::table('ps_penalties')->where('source_ref', $no)->update(['appeal_due_at' => now()->subMinute()]);
        app(Complaints::class)->tick();
        $this->assertSame('FINAL', DB::table('ps_penalties')->where('source_ref', $no)->value('status'));
        $this->assertSame(1, app(PenaltyBills::class)->executeDue());
        $this->assertSame('EXECUTED', DB::table('ps_penalty_bills')->where('bill_no', $bill)->value('status'));
    }

    /** 账单申诉被驳回时处罚单仍在申诉：退回冻结中等处罚单终局，不立即执行 */
    public function test_rejected_bill_appeal_defers_while_penalty_appeal_pending(): void
    {
        [$mid, $no, $bill] = $this->ruledWithBill(2407, 3408, 'D-X3-7');
        $pn = DB::table('ps_penalties')->where('source_ref', $no)->value('penalty_no');
        $this->ok($this->postJson('/api/v1/partner/score/me/appeals', ['target_type' => 'PENALTY', 'target_id' => $pn, 'reason' => '不认'], $this->gw(2407)));
        $bap = $this->ok($this->postJson('/api/v1/partner/score/me/appeals', ['target_type' => 'PENALTY_BILL', 'target_id' => $bill, 'reason' => '金额不对'], $this->gw(2407)));
        $this->ok($this->postJson('/api/v1/partner/admin/score/appeals/'.$bap['appeal_no'].'/decide', ['result' => 'REJECTED', 'note' => '金额无误'], $this->admin(905)));
        $this->assertSame('FROZEN', DB::table('ps_penalty_bills')->where('bill_no', $bill)->value('status'));
        $this->assertSame([], $this->callSeq('/execute'));
    }

    /** @return array{0:int,1:string,2:string} 身份、投诉单号、已复核（冻结中）的违约账单号 */
    private function ruledWithBill(int $partnerCompany, int $client, string $ref): array
    {
        $mid = $this->activeMembership($partnerCompany);
        $this->delegationLink($mid, $client, $ref);
        $type = array_key_first(Complaints::TYPES);
        $no = $this->ok($this->postJson('/api/v1/partner/score/complaints', ['target' => 'delegation:'.$ref, 'type' => $type, 'content' => '交付严重逾期'], $this->gw($client)))['complaint_no'];
        $this->ok($this->postJson('/api/v1/partner/admin/score/complaints/'.$no.'/accept', [], $this->admin(901)));
        $this->ok($this->postJson('/api/v1/partner/admin/score/complaints/'.$no.'/rule', ['ruling' => 'UPHELD', 'note' => '成立', 'penalty_cents' => 30000], $this->admin(901)));
        $bill = (string) DB::table('ps_penalty_bills')->where('complaint_no', $no)->value('bill_no');
        $this->ok($this->postJson('/api/v1/partner/admin/score/penalty-bills/'.$bill.'/approve', [], $this->admin(902)));

        return [$mid, $no, $bill];
    }
}
