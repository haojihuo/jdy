<?php

namespace Tests\Modules\Delegation;

use App\Modules\Delegation\Services\DesignLocks;
use Illuminate\Support\Facades\DB;

/**
 * X2 复核修复：
 *  - P0-1 数据维护委托提交后可通过 / 驳回（不走沙箱差异），走到验收与评价；提交带本轮数据变更统计；
 *  - P1-10 comment / comments 两种审核意见都收，落库统一；P1-12 伙伴能看到驳回意见；
 *  - P1-13 平台暂停的委托平台能恢复（allowed_actions 带 admin-resume），企业不能；
 *  - 伙伴「待审核」页签；开关状态接口；沙箱上下文下发只读引用系统（R1 P2-1）；
 *  - forms 回滚只发一次性票据，企业号取自委托单（R1 P1-5）。
 */
class X2ReviewFixesTest extends DelegationTestCase
{
    private function inProgress(array $over = []): int
    {
        $id = $this->accepted($over);
        $this->postJson('/api/v1/internal/partner/delegation-sessions', ['event' => 'issued', 'delegation_id' => $id, 'user_id' => 61, 'token_id' => 7, 'target_kind' => 'production'], $this->internal())->assertOk();
        $this->assertSame('IN_PROGRESS', $this->st($id));

        return $id;
    }

    private function change(int $id, string $op, string $inst, ?array $before, ?array $after, string $rid): int
    {
        $cid = (int) $this->postJson('/api/v1/internal/partner/data-changes', [
            'request_id' => $rid, 'delegation_id' => $id, 'user_id' => 61, 'company_id' => 500, 'system_id' => 11, 'column_id' => 101,
            'definition_id' => 5, 'instance_id' => $op === 'create' ? null : $inst, 'op' => $op, 'before' => $before,
        ], $this->internal())->assertOk()->json('data.id');
        $this->putJson("/api/v1/internal/partner/data-changes/$cid", ['status' => 'applied', 'after' => $after, 'instance_id' => $inst, 'http_status' => 200], $this->internal())->assertOk();

        return $cid;
    }

    public function test_data_delegation_review_reject_then_approve_accept_and_rate(): void
    {
        $id = $this->inProgress();
        $this->change($id, 'update', str_repeat('a', 24), ['root_values' => ['f' => 1], 'updated_at' => 't0'], ['root_values' => ['f' => 2], 'updated_at' => 't1'], 'r1');
        $this->change($id, 'create', str_repeat('b', 24), null, ['root_values' => ['f' => 9], 'updated_at' => 'tb'], 'r2');
        $this->postJson("/api/v1/partner/delegations/workbench/$id/submit", ['note' => '台账整理完了'], $this->gw(600, 61))->assertOk()->assertJsonPath('data.status', 'SUBMITTED');

        // 企业侧：详情有当前提交、数据变更统计，可通过 / 驳回（数据类没有沙箱差异）
        $d = $this->getJson("/api/v1/partner/delegations/customer/$id", $this->gw(500, 52, 'member'))->assertOk()->json('data');
        $this->assertContains('approve', $d['allowed_actions'] ?? []);
        $sid = (int) $d['current_submission']['id'];
        $this->assertSame(['create' => 1, 'update' => 1, 'delete' => 0, 'total' => 2, 'rolled_back' => 0], $d['current_submission']['data_summary']);
        $this->assertSame([], $this->sandbox->calls, '数据维护委托不碰沙箱');

        // 驳回：什么都不写 422；只写总体意见 comment 就够（P1-10）
        $this->postJson("/api/v1/partner/delegations/customer/$id/submissions/$sid/reject", ['comment' => '  '], $this->gw(500, 52, 'member'))->assertStatus(422);
        $this->postJson("/api/v1/partner/delegations/customer/$id/submissions/$sid/reject", ['comment' => '第 3 行手机号不对', 'comments' => ['row:3' => '手机号']], $this->gw(500, 52, 'member'))
            ->assertOk()->assertJsonPath('data.status', 'REJECTED');
        $this->assertSame(['comment' => '第 3 行手机号不对', 'items' => ['row:3' => '手机号']], json_decode((string) DB::table('dlg_submissions')->where('id', $sid)->value('comments_json'), true));
        $ev = DB::table('pt_events')->where('type', 'delegation.reviewed')->orderByDesc('id')->value('payload');
        $this->assertStringContainsString('第 3 行手机号不对', json_encode(json_decode((string) $ev, true), JSON_UNESCAPED_UNICODE));

        // 伙伴侧能看到驳回意见（P1-12），看不到审核人是谁
        $w = $this->getJson("/api/v1/partner/delegations/workbench/$id", $this->gw(600, 61, 'member'))->assertOk()->json('data');
        $this->assertSame('第 3 行手机号不对', $w['submissions'][0]['comment']);
        $this->assertSame(['row:3' => '手机号'], $w['submissions'][0]['comment_items']);
        $this->assertSame('rejected', $w['submissions'][0]['status']);
        $this->assertNull($w['submissions'][0]['reviewer_user_id']);

        // 返工 → 再提交：本轮统计只算驳回之后的变更
        $this->postJson('/api/v1/internal/partner/delegation-sessions', ['event' => 'issued', 'delegation_id' => $id, 'user_id' => 61, 'token_id' => 8, 'target_kind' => 'production'], $this->internal())->assertOk();
        $this->assertSame('IN_PROGRESS', $this->st($id));
        $this->travel(2)->seconds();
        $this->change($id, 'delete', str_repeat('c', 24), ['root_values' => ['f' => 5], 'status' => 'submitted', 'updated_at' => 'tc'], null, 'r3');
        $this->postJson("/api/v1/partner/delegations/workbench/$id/submit", ['note' => '改好了'], $this->gw(600, 61))->assertOk();
        $subs = $this->getJson("/api/v1/partner/delegations/customer/$id/submissions", $this->gw(500, 52, 'member'))->assertOk()->json('data');
        $this->assertSame(['create' => 0, 'update' => 0, 'delete' => 1, 'total' => 1, 'rolled_back' => 0], $subs[0]['data_summary']);
        $this->assertSame('第 3 行手机号不对', $subs[1]['comment']);

        // 通过（只给总体意见，旧的 comments 字符串形状也认）→ 验收期 → 验收 → 评价待办
        $sid2 = (int) $subs[0]['id'];
        $this->postJson("/api/v1/partner/delegations/customer/$id/submissions/$sid2/approve", ['comment' => '没问题'], $this->gw(500, 52, 'member'))
            ->assertOk()->assertJsonPath('data.status', 'ACCEPTANCE');
        $this->assertSame('没问题', $this->getJson("/api/v1/partner/delegations/workbench/$id", $this->gw(600, 60))->json('data.submissions.0.comment'));
        $this->postJson("/api/v1/partner/delegations/customer/$id/accept", [], $this->gw(500, 52, 'member'))
            ->assertOk()->assertJsonPath('data.status', 'COMPLETED')->assertJsonPath('data.feedback_url', 'service-provider_feedback?target=delegation:'.$id);
    }

    public function test_legacy_string_comments_still_accepted(): void
    {
        $id = $this->inProgress();
        $this->postJson("/api/v1/partner/delegations/workbench/$id/submit", ['note' => 'x'], $this->gw(600, 61))->assertOk();
        $sid = (int) DB::table('dlg_submissions')->where('delegation_id', $id)->value('id');
        $this->postJson("/api/v1/partner/delegations/customer/$id/submissions/$sid/reject", ['comments' => '字段不对'], $this->gw(500, 50))->assertOk();
        $s = $this->getJson("/api/v1/partner/delegations/customer/$id/submissions/$sid", $this->gw(500, 50))->assertOk()->json('data');
        $this->assertSame('字段不对', $s['comment']);
        // 读旧形状（纯字符串 / 纯对象）的历史数据
        DB::table('dlg_submissions')->where('id', $sid)->update(['comments_json' => json_encode('旧意见')]);
        $this->assertSame('旧意见', $this->getJson("/api/v1/partner/delegations/customer/$id/submissions/$sid", $this->gw(500, 50))->json('data.comment'));
        DB::table('dlg_submissions')->where('id', $sid)->update(['comments_json' => json_encode(['form:1' => '标题'])]);
        $this->assertSame(['form:1' => '标题'], $this->getJson("/api/v1/partner/delegations/customer/$id/submissions/$sid", $this->gw(500, 50))->json('data.comment_items'));
    }

    public function test_platform_pause_resume_and_customer_cannot_resume(): void
    {
        $id = $this->inProgress();
        $this->postJson("/api/v1/partner/admin/delegations/$id/pause", ['reason' => '风控核查'], $this->admin())->assertOk()->assertJsonPath('data.status', 'PAUSED');
        $a = $this->getJson("/api/v1/partner/admin/delegations/$id", $this->admin())->assertOk()->json('data');
        $this->assertContains('admin-resume', $a['allowed_actions']);
        $this->assertSame('PLATFORM', $a['paused_by']);
        $c = $this->getJson("/api/v1/partner/delegations/customer/$id", $this->gw(500, 50))->assertOk()->json('data');
        $this->assertNotContains('resume', $c['allowed_actions']);
        $this->assertSame('PLATFORM', $c['paused_by']);
        $this->postJson("/api/v1/partner/delegations/customer/$id/resume", [], $this->gw(500, 50))->assertStatus(409);
        // 非平台管理员调平台恢复 403
        $this->postJson("/api/v1/partner/admin/delegations/$id/resume", [], $this->gw(500, 50))->assertStatus(403);
        $this->postJson("/api/v1/partner/admin/delegations/$id/resume", [], $this->admin())->assertOk()->assertJsonPath('data.status', 'IN_PROGRESS');
        $this->assertNotContains('admin-resume', $this->getJson("/api/v1/partner/admin/delegations/$id", $this->admin())->json('data.allowed_actions'));
    }

    public function test_workbench_review_tab_lists_submitted(): void
    {
        $a = $this->inProgress();
        $tab = fn (string $t) => array_column($this->getJson('/api/v1/partner/delegations/workbench?tab='.$t, $this->gw(600, 60))->assertOk()->json('data.items'), 'id');
        $this->assertSame([], $tab('review'));
        $this->postJson("/api/v1/partner/delegations/workbench/$a/submit", ['note' => 'x'], $this->gw(600, 61))->assertOk();
        $this->assertSame([$a], $tab('review'));
        $this->assertSame([], $tab('pending'));
    }

    public function test_feature_flags_endpoint_works_when_disabled(): void
    {
        config(['partner.delegation_enabled' => false, 'partner.sandbox_enabled' => true]);
        $this->getJson('/api/v1/partner/delegations/features', $this->gw(500, 51, 'member'))->assertOk()
            ->assertJsonPath('data.delegation_enabled', false)->assertJsonPath('data.sandbox_enabled', false);
        // 业务接口照旧 FEATURE_DISABLED
        $this->getJson('/api/v1/partner/delegations/customer', $this->gw(500, 50))->assertJsonPath('code', 'FEATURE_DISABLED');
        config(['partner.delegation_enabled' => true, 'partner.sandbox_enabled' => false]);
        $this->getJson('/api/v1/partner/delegations/features', $this->gw(600, 60))->assertOk()
            ->assertJsonPath('data.delegation_enabled', true)->assertJsonPath('data.sandbox_enabled', false);
    }

    public function test_sandbox_context_carries_reference_only_systems(): void
    {
        $id = $this->accepted(['types' => ['modify'], 'scope' => ['systems' => [['system_id' => 21, 'system_name' => '采购', 'mode' => 'modify']]]],
            [['user_id' => 61, 'role' => 'lead'], ['user_id' => 62, 'role' => 'builder']]);
        app(DesignLocks::class)->lock($id, 500, [21]);
        $this->sandbox->state = 'READY';
        $this->artisan('delegation:tick')->assertSuccessful();
        $this->assertSame([['system_id' => 21, 'mode' => 'modify']], $this->ctx($id, 62, 9001)['scopes']['build']['systems']);
        // installer 克隆时自动发现的只读引用（G 写进 sbx_sandboxes）；21 同时出现时以可改为准
        DB::table('sbx_sandboxes')->updateOrInsert(['delegation_id' => $id], ['customer_company_id' => 500, 'sandbox_company_id' => 9001, 'system_ids' => json_encode([21]),
            'reference_only_system_ids' => json_encode([22, 21]), 'state' => 'READY', 'created_at' => now(), 'updated_at' => now()]);
        $c = $this->ctx($id, 62, 9001);
        $this->assertTrue($c['valid']);
        $this->assertSame([['system_id' => 21, 'mode' => 'modify'], ['system_id' => 22, 'mode' => 'reference_only']], $c['scopes']['build']['systems']);
    }

    public function test_forms_rollback_uses_one_time_ticket_bound_to_delegation_company(): void
    {
        $id = $this->inProgress();
        $a = str_repeat('a', 24);
        $this->change($id, 'update', $a, ['root_values' => ['f' => 1], 'updated_at' => 't0'], ['root_values' => ['f' => 2], 'updated_at' => 't1'], 'r1');

        // 拦截 forms 请求里的票据，模拟 forms 回来兑换
        $this->up = [];
        $this->postJson("/api/v1/partner/delegations/customer/$id/data-changes/rollback", ['all' => true], $this->gw(500, 50))->assertOk()->assertJsonPath('data.ok', 1);
        $call = $this->calls('forms', 'POST', '/api/v1/internal/jdy2/instances/revert')[0];
        $ticket = (string) $call['body']['ticket'];
        $this->assertNotSame('', $ticket);
        $this->assertSame(0, DB::table('dlg_rollback_tickets')->where('ticket_hash', $ticket)->count(), '库里只存哈希');

        $redeem = fn (string $t, string $action) => $this->postJson('/api/v1/internal/partner/data-changes/rollback-tickets/redeem', ['ticket' => $t, 'action' => $action], $this->internal());
        // 动作不符 / 伪造 / 没口令：拒绝
        $redeem($ticket, 'soft-delete')->assertStatus(403)->assertJsonPath('code', 'ROLLBACK_TICKET_INVALID');
        $redeem('forged-'.$ticket, 'revert')->assertStatus(403);
        $this->assertContains($this->postJson('/api/v1/internal/partner/data-changes/rollback-tickets/redeem', ['ticket' => $ticket, 'action' => 'revert'])->status(), [401, 403]);
        // 正确兑换一次：企业号 = 委托单的客户企业，回退值来自账本
        $p = $redeem($ticket, 'revert')->assertOk()->json('data');
        $this->assertSame(500, $p['company_id']);
        $this->assertSame($id, $p['delegation_id']);
        $this->assertSame($a, $p['instance_id']);
        $this->assertSame(['f' => 1], $p['values']);
        $this->assertSame('t1', $p['expect_updated_at']);
        // 一次性
        $redeem($ticket, 'revert')->assertStatus(403);

        // 过期票据不能用
        $t2 = \App\Modules\Delegation\Services\DataChanges::issueTicket(DB::table('dlg_delegations')->where('id', $id)->first(), 'revert', ['company_id' => 999, 'instance_id' => $a]);
        $this->travel(5)->minutes();
        $redeem($t2, 'revert')->assertStatus(403);
    }

    /** C5：审核、撤回、提交跟「客户同时终止」抢输时，提交记录不能留下没生效的结果（用旧的委托单对象复现） */
    public function test_losing_race_leaves_no_half_applied_submission(): void
    {
        $id = $this->accepted();
        DB::table('dlg_delegations')->where('id', $id)->update(['status' => 'IN_PROGRESS']);
        $working = $this->svc()->find($id);
        $this->postJson("/api/v1/partner/delegations/workbench/$id/submit", [], $this->gw(600, 61))->assertOk();
        $sid = (int) DB::table('dlg_submissions')->where('delegation_id', $id)->value('id');

        // 连点两次提交：慢的那次 409，不多出一条待审
        $this->assertConflict(fn () => $this->svc()->submit($working, 61, ''));
        $this->assertSame(1, DB::table('dlg_submissions')->where('delegation_id', $id)->count());

        $submitted = $this->svc()->find($id);
        DB::table('dlg_delegations')->where('id', $id)->update(['status' => 'TERMINATED']);
        $this->assertConflict(fn () => $this->svc()->review($submitted, $sid, 50, true, ['comment' => '', 'items' => []]));
        $this->assertConflict(fn () => $this->svc()->review($submitted, $sid, 50, false, ['comment' => '不行', 'items' => []]));
        $this->assertConflict(fn () => $this->svc()->withdraw($submitted, 61));
        $sub = DB::table('dlg_submissions')->find($sid);
        $this->assertSame(['pending', null], [$sub->status, $sub->reviewer_user_id]);
    }

    private function assertConflict(callable $fn): void
    {
        try {
            $fn();
        } catch (\App\Support\PartnerException) {
            return;
        }
        $this->fail('应当因状态冲突被拒');
    }
}
