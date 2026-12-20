<?php

namespace Tests\Modules\Delegation;

use Illuminate\Support\Facades\DB;

/** 数据维护委托主流程：发出 → 接受 → 进入 → 提交 → 审核 → 验收；授权随状态推送 / 收回；付款方 */
class DataDelegationFlowTest extends DelegationTestCase
{
    public function test_full_data_flow_and_access_follows_status(): void
    {
        $d = $this->draft();
        // 「导出」永远不在范围里，view 自动补上
        $this->assertSame(['view', 'create', 'update'], $d['scope']['systems'][0]['columns'][0]['ops']);
        $this->assertSame('PARTNER', $d['ai_payer']);
        $id = (int) $d['id'];

        $this->postJson("/api/v1/partner/delegations/customer/$id/send", [], $this->gw(500, 50))->assertOk()->assertJsonPath('data.status', 'PENDING_ACCEPT');
        $this->assertSame(1, DB::table('pt_events')->where('type', 'delegation.created')->count());

        // 伙伴侧：不是团队成员的人不能指派
        $this->postJson("/api/v1/partner/delegations/workbench/$id/accept", ['staff' => [['user_id' => 99, 'role' => 'lead']], 'ai_payer_confirmed' => true], $this->gw(600, 60))
            ->assertStatus(422);
        // 没确认付款方不行
        $this->postJson("/api/v1/partner/delegations/workbench/$id/accept", ['staff' => [['user_id' => 61, 'role' => 'lead']]], $this->gw(600, 60))->assertStatus(422);
        $this->postJson("/api/v1/partner/delegations/workbench/$id/accept", ['staff' => [['user_id' => 61, 'role' => 'lead'], ['user_id' => 62, 'role' => 'data_operator']], 'ai_payer_confirmed' => true], $this->gw(600, 60))
            ->assertOk()->assertJsonPath('data.status', 'READY');

        // 授权推到 users（生产 = 客户企业 500），影子成员先于授权
        $g = $this->lastGrants('production');
        $this->assertSame(500, $g['company_id']);
        $this->assertEqualsCanonicalizing([61, 62], array_column($g['items'], 'user_id'));
        $firstMembers = array_search('company', array_column($this->up, 'service'), true);
        $firstGrants = array_search('users', array_column($this->up, 'service'), true);
        $this->assertLessThan($firstGrants, $firstMembers);
        $this->assertSame('test-service-token', $this->up[0]['headers']['svc']);

        // 权益占用：同时委托 1、席位 2
        $this->assertSame(1, DB::table('pt_entitlement_slots')->where('subject_id', $this->partnerSid)->where('key', 'p_concurrent_delegations')->whereNull('released_at')->count());

        // 进入码：只把哈希给 users，码本身返回前端
        $enter = $this->postJson("/api/v1/partner/delegations/workbench/$id/enter", ['target' => 'production'], $this->gw(600, 61))->assertOk()->json('data');
        $reg = $this->calls('users', 'POST', '/api/v1/internal/jdy2/delegate/issue-token');
        $this->assertSame(hash('sha256', $enter['code']), $reg[0]['body']['code_hash']);
        $this->assertStringNotContainsString($enter['code'], json_encode($this->up));
        // 沙箱一侧没有（纯数据委托）
        $this->postJson("/api/v1/partner/delegations/workbench/$id/enter", ['target' => 'sandbox'], $this->gw(600, 61))->assertStatus(409);

        // users 报会话 → 首次进入 → IN_PROGRESS
        $this->postJson('/api/v1/internal/partner/delegation-sessions', ['event' => 'issued', 'delegation_id' => $id, 'user_id' => 61, 'token_id' => 7, 'target_kind' => 'production', 'ip' => '1.2.3.4'], $this->internal())->assertOk();
        $this->assertSame('IN_PROGRESS', $this->st($id));

        // 上下文：在册 + 客户企业 → 有效；付款方默认伙伴企业 600
        $c = $this->ctx($id, 61, 500);
        $this->assertTrue($c['valid']);
        $this->assertSame('production', $c['mode']);
        $this->assertSame(600, $c['payer_company_id']);
        $this->assertSame('PARTNER', $c['ai_payer']);
        $this->assertSame(0, $c['used_points']);
        $this->assertSame([['column_id' => 101, 'ops' => ['view', 'create', 'update']], ['column_id' => 102, 'ops' => ['view']]], $c['scopes']['data']['systems'][0]['columns']);
        $this->assertSame(20, $c['scopes']['data']['bulk_delete_confirm']);
        $this->assertSame('mobile', $c['scopes']['sensitive_fields'][0]['mask_rule']);

        // Z6：改成客户付款 + 上限
        $this->putJson("/api/v1/partner/delegations/customer/$id/ai-payer", ['ai_payer' => 'CUSTOMER', 'ai_cap_points' => 300], $this->gw(500, 50))->assertOk();
        $c = $this->ctx($id, 61, 500);
        $this->assertSame(500, $c['payer_company_id']);
        $this->assertSame(300, $c['ai_cap_points']);
        $this->assertSame(2, $c['scope_version']);

        // 提交 → 伙伴授权清空、上下文失效
        $this->putJson("/api/v1/partner/delegations/workbench/$id/progress", ['milestones' => [['title' => '导入', 'done' => true]]], $this->gw(600, 61))->assertOk();
        $this->postJson("/api/v1/partner/delegations/workbench/$id/submit", ['note' => '完成'], $this->gw(600, 61))->assertOk()->assertJsonPath('data.status', 'SUBMITTED');
        $this->assertSame([], $this->lastGrants('production')['items']);
        $this->assertFalse($this->ctx($id, 61, 500)['valid']);

        // 非审核人 / 非超管的普通成员看不到
        $sid = (int) DB::table('dlg_submissions')->where('delegation_id', $id)->value('id');
        $this->postJson("/api/v1/partner/delegations/customer/$id/submissions/$sid/approve", [], $this->gw(500, 51, 'member'))->assertStatus(404);
        // 审核人 52（member）可审
        $this->postJson("/api/v1/partner/delegations/customer/$id/submissions/$sid/approve", [], $this->gw(500, 52, 'member'))->assertOk()->assertJsonPath('data.status', 'ACCEPTANCE');
        $this->assertSame(1, DB::table('pt_events')->where('type', 'delegation.accepted')->count());

        // 验收 → 完成，返回评价页；授权删除；权益归还
        $this->postJson("/api/v1/partner/delegations/customer/$id/accept", [], $this->gw(500, 52, 'member'))->assertOk()
            ->assertJsonPath('data.status', 'COMPLETED')->assertJsonPath('data.feedback_url', 'service-provider_feedback?target=delegation:'.$id);
        $this->assertNotEmpty($this->calls('users', 'DELETE', '/api/v1/internal/jdy2/delegate/grants/'.$id));
        $this->assertNotEmpty($this->calls('company', 'DELETE', '/api/v1/internal/jdy2/delegate-members?company_id=500'));
        $this->assertSame(0, DB::table('pt_entitlement_slots')->where('subject_id', $this->partnerSid)->whereNull('released_at')->count());
        $this->assertNotNull(DB::table('dlg_delegations')->where('id', $id)->value('access_revoked_at'));

        // 时间线完整、序号连续
        $seq = DB::table('dlg_events')->where('delegation_id', $id)->orderBy('seq')->pluck('seq')->all();
        $this->assertSame(range(1, count($seq)), array_map('intval', $seq));
    }

    public function test_reject_round_and_rework(): void
    {
        $id = $this->accepted();
        $this->postJson('/api/v1/internal/partner/delegation-sessions', ['event' => 'issued', 'delegation_id' => $id, 'user_id' => 61, 'token_id' => 1, 'target_kind' => 'production'], $this->internal());
        $this->postJson("/api/v1/partner/delegations/workbench/$id/submit", [], $this->gw(600, 61))->assertOk();
        $sid = (int) DB::table('dlg_submissions')->where('delegation_id', $id)->value('id');
        $this->postJson("/api/v1/partner/delegations/customer/$id/submissions/$sid/reject", [], $this->gw(500, 50))->assertStatus(422);
        $this->postJson("/api/v1/partner/delegations/customer/$id/submissions/$sid/reject", ['comments' => '字段不对'], $this->gw(500, 50))->assertOk()->assertJsonPath('data.status', 'REJECTED');
        // 驳回后伙伴恢复授权
        $this->assertEqualsCanonicalizing([61, 62], array_column($this->lastGrants('production')['items'], 'user_id'));
        $this->assertTrue($this->ctx($id, 62, 500)['valid']);
        // 再审同一提交 → 409
        $this->postJson("/api/v1/partner/delegations/customer/$id/submissions/$sid/approve", [], $this->gw(500, 50))->assertStatus(409);
    }

    public function test_send_requires_active_cooperation_and_capability(): void
    {
        // 与伙伴 700 没有合作
        $sid700 = $this->subjectId($this->otherMid);
        $res = $this->postJson('/api/v1/partner/delegations/customer', ['types' => ['data'], 'partner_subject_id' => $sid700, 'scope' => $this->dataScope(),
            'deliver_by' => now()->addDays(3)->format('Y-m-d H:i:s')], $this->gw(500, 50));
        $res->assertStatus(412)->assertJsonPath('code', 'ELIGIBILITY_NOT_MET');
        // 合作结束后不能再发
        $id = (int) $this->draft()['id'];
        DB::table('pd_cooperations')->update(['status' => 'ended', 'active_key' => null]);
        $this->postJson("/api/v1/partner/delegations/customer/$id/send", [], $this->gw(500, 50))->assertStatus(412);
    }

    public function test_concurrent_delegation_quota(): void
    {
        $this->accepted();
        // SW_STD 同时委托 1 个：第二张发不出去
        $id2 = (int) $this->draft()['id'];
        $this->postJson("/api/v1/partner/delegations/customer/$id2/send", [], $this->gw(500, 50))->assertStatus(402)->assertJsonPath('code', 'PARTNER_QUOTA_EXCEEDED');
    }

    public function test_decline_and_accept_expiry(): void
    {
        $id = $this->sent();
        $this->postJson("/api/v1/partner/delegations/workbench/$id/decline", ['reason' => '排期满'], $this->gw(600, 60))->assertOk()->assertJsonPath('data.status', 'DECLINED');
        $this->postJson("/api/v1/partner/delegations/workbench/$id/accept", ['staff' => [['user_id' => 61, 'role' => 'lead']], 'ai_payer_confirmed' => true], $this->gw(600, 60))->assertStatus(409);

        $id2 = $this->sent();
        DB::table('dlg_delegations')->where('id', $id2)->update(['accept_by' => now()->subMinute()]);
        $this->artisan('delegation:tick')->assertSuccessful();
        $this->assertSame('EXPIRED', $this->st($id2));
        $this->assertSame(1, DB::table('pt_events')->where('type', 'delegation.accept_expired')->count());
    }

    public function test_pause_resume_and_terminate_revoke_access(): void
    {
        $id = $this->accepted();
        $this->postJson("/api/v1/partner/delegations/customer/$id/pause", [], $this->gw(500, 50))->assertOk()->assertJsonPath('data.status', 'PAUSED');
        $this->assertSame([], $this->lastGrants('production')['items']);
        $this->assertFalse($this->ctx($id, 61, 500)['valid']);
        $this->postJson("/api/v1/partner/delegations/workbench/$id/enter", ['target' => 'production'], $this->gw(600, 61))->assertStatus(409);
        $this->postJson("/api/v1/partner/delegations/customer/$id/resume", [], $this->gw(500, 50))->assertOk()->assertJsonPath('data.status', 'READY');
        $this->assertTrue($this->ctx($id, 61, 500)['valid']);

        $this->postJson("/api/v1/partner/delegations/customer/$id/terminate", [], $this->gw(500, 50))->assertStatus(422);
        $this->postJson("/api/v1/partner/delegations/customer/$id/terminate", ['reason' => '不做了'], $this->gw(500, 50))->assertOk()->assertJsonPath('data.status', 'TERMINATED');
        $this->assertFalse($this->ctx($id, 61, 500)['valid']);
        $this->assertNotEmpty($this->calls('users', 'DELETE', '/api/v1/internal/jdy2/delegate/grants/'.$id));
        // 终态后任何动作都 409
        $this->postJson("/api/v1/partner/delegations/customer/$id/resume", [], $this->gw(500, 50))->assertStatus(409);
        $this->postJson("/api/v1/partner/delegations/customer/$id/pause", [], $this->gw(500, 50))->assertStatus(409);
    }

    public function test_staff_change_revokes_removed_person(): void
    {
        $id = $this->accepted();
        $this->assertTrue($this->ctx($id, 62, 500)['valid']);
        $this->putJson("/api/v1/partner/delegations/workbench/$id/staff", ['staff' => [['user_id' => 61, 'role' => 'lead']]], $this->gw(600, 60))->assertOk();
        $this->assertFalse($this->ctx($id, 62, 500)['valid']);
        $this->assertSame([61], array_column($this->lastGrants('production')['items'], 'user_id'));
        // DELEGATE_STAFF 不能换人
        $this->putJson("/api/v1/partner/delegations/workbench/$id/staff", ['staff' => [['user_id' => 62, 'role' => 'lead']]], $this->gw(600, 61, 'member'))->assertStatus(403);
    }

    public function test_access_expiry_revokes_even_if_status_working(): void
    {
        $id = $this->accepted();
        DB::table('dlg_delegations')->where('id', $id)->update(['access_expires_at' => now()->subMinute()]);
        $this->assertSame('access_expired', $this->ctx($id, 61, 500)['reason']);
        $this->artisan('delegation:tick')->assertSuccessful();
        $this->assertNotEmpty($this->calls('users', 'DELETE', '/api/v1/internal/jdy2/delegate/grants/'.$id));
        // 延期恢复
        $this->postJson("/api/v1/partner/delegations/customer/$id/extend", ['deliver_by' => now()->addDays(5)->format('Y-m-d H:i:s'), 'reason_side' => 'PARTNER'], $this->gw(500, 50))->assertOk();
        $this->assertTrue($this->ctx($id, 61, 500)['valid']);
        $this->assertSame(1, DB::table('pt_events')->where('type', 'delegation.extended')->count());
    }
}
