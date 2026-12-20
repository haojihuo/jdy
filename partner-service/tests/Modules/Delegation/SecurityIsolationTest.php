<?php

namespace Tests\Modules\Delegation;

use Illuminate\Support\Facades\DB;

/** 越权与隔离：跨企业、跨伙伴、委托会话、开关、内部接口的企业校验、上下文的范围 */
class SecurityIsolationTest extends DelegationTestCase
{
    public function test_feature_switch_off_blocks_everything(): void
    {
        $id = $this->accepted();
        config(['partner.delegation_enabled' => false]);
        $this->getJson('/api/v1/partner/delegations/customer', $this->gw(500, 50))->assertStatus(403)->assertJsonPath('data.feature', 'delegation');
        $this->getJson('/api/v1/partner/delegations/workbench', $this->gw(600, 60))->assertStatus(403);
        $this->assertSame(['valid' => false, 'reason' => 'feature_disabled'], $this->ctx($id, 61, 500));
        $this->getJson('/api/v1/internal/partner/design-locks?company_id=500', $this->internal())->assertOk()->assertJsonPath('data.locks', []);
    }

    public function test_sandbox_switch_off_rejects_build_types(): void
    {
        config(['partner.sandbox_enabled' => false]);
        $this->postJson('/api/v1/partner/delegations/customer', ['types' => ['build_new'], 'partner_subject_id' => $this->partnerSid,
            'deliver_by' => now()->addDays(3)->format('Y-m-d H:i:s')], $this->gw(500, 50))->assertStatus(403)->assertJsonPath('data.feature', 'sandbox');
    }

    public function test_cross_company_and_cross_partner_isolation(): void
    {
        $id = $this->accepted();
        // 别的企业（800）看不到 500 的单子：404，不暴露存在性
        $this->getJson("/api/v1/partner/delegations/customer/$id", $this->gw(800, 80))->assertStatus(404);
        $this->postJson("/api/v1/partner/delegations/customer/$id/terminate", ['reason' => 'x'], $this->gw(800, 80))->assertStatus(404);
        $this->getJson('/api/v1/partner/delegations/customer', $this->gw(800, 80))->assertOk()->assertJsonPath('data.total', 0);
        // 别的伙伴（700）看不到
        $this->getJson("/api/v1/partner/delegations/workbench/$id", $this->gw(700, 70))->assertStatus(404);
        $this->postJson("/api/v1/partner/delegations/workbench/$id/enter", ['target' => 'production'], $this->gw(700, 70))->assertStatus(404);
        // 客户企业的普通成员（非创建人、非审核人）看不到，也不能建
        $this->getJson("/api/v1/partner/delegations/customer/$id", $this->gw(500, 51, 'member'))->assertStatus(404);
        $this->getJson("/api/v1/partner/delegations/customer/$id", $this->gw(500, 51, 'admin'))->assertStatus(404);
        $this->postJson('/api/v1/partner/delegations/customer', ['types' => ['data']], $this->gw(500, 51, 'admin'))->assertStatus(403);
        // 审核人能看但不能管理
        $this->getJson("/api/v1/partner/delegations/customer/$id", $this->gw(500, 52, 'member'))->assertOk();
        $this->postJson("/api/v1/partner/delegations/customer/$id/terminate", ['reason' => 'x'], $this->gw(500, 52, 'member'))->assertStatus(403);
        // 伙伴里没被指派的普通员工（无团队角色）看不到
        $this->getJson("/api/v1/partner/delegations/workbench/$id", $this->gw(600, 63, 'member'))->assertStatus(404);
    }

    public function test_delegate_session_cannot_manage_delegations(): void
    {
        $id = $this->accepted();
        // 伙伴员工 61 拿着进入客户企业 500 的委托 token（网关盖 X-Delegate-Id）来调客户端接口
        $h = $this->gw(500, 61, 'member') + ['X-Delegate-Id' => (string) $id, 'X-Real-User-Id' => '61'];
        $this->getJson("/api/v1/partner/delegations/customer/$id", $h)->assertStatus(403)->assertJsonPath('code', 'DELEGATE_SESSION_FORBIDDEN');
        $this->postJson("/api/v1/partner/delegations/customer/$id/data-changes/rollback", ['all' => true], $h)->assertStatus(403);
        $this->putJson("/api/v1/partner/delegations/customer/$id/ai-payer", ['ai_payer' => 'CUSTOMER'], $h)->assertStatus(403);
        $this->getJson('/api/v1/partner/delegations/workbench', $this->gw(600, 60) + ['X-Delegate-Id' => (string) $id])->assertStatus(403);
    }

    public function test_context_is_pinned_to_company_and_staff(): void
    {
        $id = $this->accepted([], [['user_id' => 61, 'role' => 'lead'], ['user_id' => 62, 'role' => 'builder']]);
        $this->assertTrue($this->ctx($id, 61, 500)['valid']);
        // 别的企业
        $this->assertSame('company_mismatch', $this->ctx($id, 61, 800)['reason']);
        // 伙伴自己的企业（伙伴自己的 token 不会被当成委托）
        $this->assertSame('company_mismatch', $this->ctx($id, 61, 600)['reason']);
        // 不在册
        $this->assertSame('not_staff', $this->ctx($id, 99, 500)['reason']);
        // builder 只能进沙箱，不能进生产
        $this->assertFalse($this->ctx($id, 62, 500)['valid']);
        $this->postJson("/api/v1/partner/delegations/workbench/$id/enter", ['target' => 'production'], $this->gw(600, 62, 'member'))->assertStatus(403);
        // 缺参数一律无效
        $this->getJson('/api/v1/internal/partner/delegate-context?delegation_id='.$id, $this->internal())->assertOk()->assertJsonPath('data.valid', false);
        // 内部接口没有口令
        $this->getJson("/api/v1/internal/partner/delegate-context?delegation_id=$id&user_id=61&company_id=500")->assertStatus(403);
        $this->getJson("/api/v1/internal/partner/delegate-context?delegation_id=$id&user_id=61&company_id=500", $this->gw(500, 50))->assertStatus(403);
    }

    public function test_partner_freeze_invalidates_context_immediately_and_pauses(): void
    {
        $id = $this->accepted();
        $this->lifecycle()->setFlag($this->partnerMid, 'PLATFORM_FROZEN', true, '风控', 900);
        $this->assertSame('PAUSED', $this->st($id));
        $this->assertSame('FREEZE', DB::table('dlg_delegations')->where('id', $id)->value('paused_by'));
        $this->assertFalse($this->ctx($id, 61, 500)['valid']);
        // 客户不能自行恢复平台冻结引起的暂停
        $this->postJson("/api/v1/partner/delegations/customer/$id/resume", [], $this->gw(500, 50))->assertStatus(409);
        $this->lifecycle()->setFlag($this->partnerMid, 'PLATFORM_FROZEN', false, '解冻', 901);
        $this->assertSame('READY', $this->st($id));
        $this->assertTrue($this->ctx($id, 61, 500)['valid']);
    }

    public function test_internal_ledger_and_audit_reject_foreign_company(): void
    {
        $id = $this->accepted();
        $base = ['delegation_id' => $id, 'user_id' => 61, 'system_id' => 11, 'column_id' => 101, 'definition_id' => 5, 'op' => 'update', 'instance_id' => str_repeat('a', 24), 'before' => ['root_values' => []]];
        $this->postJson('/api/v1/internal/partner/data-changes', $base + ['company_id' => 800, 'request_id' => 'r1'], $this->internal())->assertStatus(403);
        $this->postJson('/api/v1/internal/partner/data-changes', ['user_id' => 99] + $base + ['company_id' => 500, 'request_id' => 'r2'], $this->internal())->assertStatus(403);
        $ok = $this->postJson('/api/v1/internal/partner/data-changes', $base + ['company_id' => 500, 'request_id' => 'r3'], $this->internal())->assertOk()->json('data.id');
        // 幂等
        $this->assertSame($ok, $this->postJson('/api/v1/internal/partner/data-changes', $base + ['company_id' => 500, 'request_id' => 'r3'], $this->internal())->json('data.id'));

        $items = [
            ['request_id' => 'a1', 'delegation_id' => $id, 'real_user_id' => 61, 'company_id' => 500, 'mode' => 'production', 'method' => 'GET', 'path' => '/x', 'status' => 200, 'at' => now()->toIso8601String()],
            ['request_id' => 'a2', 'delegation_id' => $id, 'real_user_id' => 61, 'company_id' => 800, 'mode' => 'production', 'method' => 'GET', 'path' => '/y', 'status' => 200],
            ['request_id' => 'a1', 'delegation_id' => $id, 'real_user_id' => 61, 'company_id' => 500, 'mode' => 'production', 'method' => 'GET', 'path' => '/x', 'status' => 200],
        ];
        $this->postJson('/api/v1/internal/partner/audit/ingest', ['items' => $items], $this->internal())->assertOk()
            ->assertJsonPath('data.accepted', 1)->assertJsonPath('data.duplicates', 1)->assertJsonPath('data.rejected', 1);
        // 审计兜底推进首次进入
        $this->assertSame('IN_PROGRESS', $this->st($id));
        // 企业可看可导出自己的日志；CSV 防公式注入
        DB::table('dlg_audit_logs')->where('request_id', 'a1')->update(['path' => '=cmd()']);
        $csv = $this->get("/api/v1/partner/delegations/customer/$id/audit-logs/export", $this->gw(500, 50))->assertOk()->getContent();
        $this->assertStringContainsString("'=cmd()", $csv);
        $this->getJson("/api/v1/partner/delegations/customer/$id/audit-logs", $this->gw(800, 80))->assertStatus(404);
    }

    public function test_illegal_transitions_are_rejected(): void
    {
        $id = (int) $this->draft()['id'];
        $this->postJson("/api/v1/partner/delegations/customer/$id/terminate", ['reason' => 'x'], $this->gw(500, 50))->assertStatus(409);
        $this->postJson("/api/v1/partner/delegations/customer/$id/go-live", [], $this->gw(500, 50))->assertStatus(409);
        $this->postJson("/api/v1/partner/delegations/customer/$id/accept", [], $this->gw(500, 50))->assertStatus(409);
        // 草稿对伙伴不可见
        $this->getJson("/api/v1/partner/delegations/workbench/$id", $this->gw(600, 60))->assertStatus(404);
        $this->postJson("/api/v1/partner/delegations/customer/$id/send", [], $this->gw(500, 50))->assertOk();
        $this->postJson("/api/v1/partner/delegations/customer/$id/send", [], $this->gw(500, 50))->assertStatus(409);
        $this->putJson("/api/v1/partner/delegations/customer/$id", ['types' => ['data'], 'scope' => $this->dataScope()], $this->gw(500, 50))->assertStatus(409);
        $this->postJson("/api/v1/partner/delegations/workbench/$id/submit", [], $this->gw(600, 60))->assertStatus(409);
        // 状态机直接调用也拦
        $d = DB::table('dlg_delegations')->find($id);
        $this->expectException(\App\Support\PartnerException::class);
        $this->svc()->transition($d, 'COMPLETED', 'system', null, [], 'x');
    }
}
