<?php

namespace Tests\Modules\Referral;

use App\Modules\Core\Events\PartnerEvents;
use App\Modules\Coop\Services\NewLeadService;
use App\Modules\Eligibility\Metrics\MetricCatalog;
use App\Modules\Referral\Contracts\ReferralLinks;
use App\Modules\Referral\Contracts\ReferralStats;
use App\Modules\Referral\Stats\EffectiveClients;
use Illuminate\Support\Facades\DB;

/**
 * 治理（改绑 / 解绑双审、企业申请更换、异常看板）、服务商退出联动、开关关闭、线索扫描跳过、换码、给 PV 的接口、有效客户与资格指标、评分事件类型。
 */
final class ReferralGovernanceTest extends ReferralTestCase
{
    /** 绑一家：返回 [subject_id, company_id] */
    private function bound(int $partnerCompany = 100, int $userId = 6001, int $companyId = 900, string $ip = '10.1.0.1'): array
    {
        $sid = (int) DB::table('pt_subjects')->where('company_id', $partnerCompany)->value('id');
        if (! $sid) {
            [$sid] = $this->partner($partnerCompany);
        }
        $code = (string) app(ReferralLinks::class)->activeCode($sid);
        $raw = $this->ticket($code, null, $ip);
        $this->travel(1)->minutes();
        $this->register($userId, $raw);
        $this->assertResult($this->createCompany($userId, $companyId), 'bound');

        return [$sid, $companyId];
    }

    // ------------------------------------------------------------------ 双审

    public function test_rebind_requires_two_different_admins_and_audits(): void
    {
        [$s1, $cid] = $this->bound(100);
        [$s2] = $this->partner(101);
        $req = $this->postJson('/api/v1/partner/admin/referral/changes', ['company_id' => $cid, 'action' => 'REBIND', 'to_subject_id' => $s2, 'reason' => '企业实际由另一家服务'], $this->admin(900))
            ->assertOk()->json('data');
        $this->assertSame('PENDING', $req['status']);
        $this->assertSame('second_review', $req['next_step']);
        // 原因必填
        $this->postJson('/api/v1/partner/admin/referral/changes', ['company_id' => $cid, 'action' => 'UNBIND', 'reason' => ''], $this->admin(902))->assertStatus(422);
        // 同一企业只能有一张待审
        $this->postJson('/api/v1/partner/admin/referral/changes', ['company_id' => $cid, 'action' => 'UNBIND', 'reason' => '重复提交的申请'], $this->admin(902))->assertStatus(409);
        // 发起人自己不能复核
        $this->postJson('/api/v1/partner/admin/referral/changes/'.$req['id'].'/approve', [], $this->admin(900))->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $this->assertSame($s1, (int) DB::table('pr_bindings')->where('company_id', $cid)->value('subject_id'));
        // 另一位管理员复核 → 执行
        $this->postJson('/api/v1/partner/admin/referral/changes/'.$req['id'].'/approve', ['note' => '核实无误'], $this->admin(901))->assertOk()->assertJsonPath('data.status', 'EXECUTED');
        $b = DB::table('pr_bindings')->where('company_id', $cid)->first();
        $this->assertSame($s2, (int) $b->subject_id);
        $this->assertSame(900, (int) $b->first_reviewer_id);
        $this->assertSame(901, (int) $b->second_reviewer_id);
        $this->assertSame('platform', $b->source);
        $this->assertTrue(DB::table('pd_cooperations')->where('company_id', $cid)->where('subject_id', $s2)->where('origin', 'referral')->exists());
        $this->assertTrue(DB::table('pt_audit_logs')->where('action', 'referral.change_requested')->exists());
        $this->assertTrue(DB::table('pt_audit_logs')->where('action', 'referral.change_executed')->where('actor_user_id', 901)->exists());
        $this->assertSame(2, DB::table('pt_events')->where('type', 'referral.bound')->count(), '改绑后对新服务商再发一次');
    }

    public function test_unbind_and_reject(): void
    {
        [, $cid] = $this->bound(100);
        $id = $this->postJson('/api/v1/partner/admin/referral/changes', ['company_id' => $cid, 'action' => 'UNBIND', 'reason' => '虚假注册查实'], $this->admin(900))->json('data.id');
        $this->postJson('/api/v1/partner/admin/referral/changes/'.$id.'/reject', ['note' => '证据不足'], $this->admin(901))->assertOk()->assertJsonPath('data.status', 'REJECTED');
        $this->assertSame('ACTIVE', DB::table('pr_bindings')->where('company_id', $cid)->value('status'));
        $id2 = $this->postJson('/api/v1/partner/admin/referral/changes', ['company_id' => $cid, 'action' => 'UNBIND', 'reason' => '虚假注册查实'], $this->admin(900))->json('data.id');
        $this->postJson('/api/v1/partner/admin/referral/changes/'.$id2.'/approve', [], $this->admin(901))->assertOk();
        $this->assertSame('UNBOUND', DB::table('pr_bindings')->where('company_id', $cid)->value('status'));
        // 非平台管理员不能进
        $this->getJson('/api/v1/partner/admin/referral/bindings', $this->gw(300))->assertStatus(403);
    }

    public function test_company_request_goes_through_first_and_second_review(): void
    {
        [$s1, $cid] = $this->bound(100);
        $show = $this->getJson('/api/v1/partner/referral/company', $this->gw($cid, 6001))->assertOk()->json('data');
        $this->assertSame($s1, $show['binding']['subject_id']);
        $this->assertTrue($show['can_request']);
        // 普通成员不能申请
        $this->postJson('/api/v1/partner/referral/company/change-request', ['reason' => '想换一家服务商'], $this->gw($cid, 6002, 'member'))->assertStatus(403);
        $id = $this->postJson('/api/v1/partner/referral/company/change-request', ['reason' => '服务响应太慢想换'], $this->gw($cid, 6001))->assertOk()->json('data.id');
        $items = collect($this->getJson('/api/v1/partner/admin/referral/changes?status=PENDING', $this->admin(900))->assertOk()->json('data.items'));
        $this->assertSame('first_review', $items->firstWhere('id', $id)['next_step'] ?? null);
        // 初审：定为解绑
        $this->postJson('/api/v1/partner/admin/referral/changes/'.$id.'/approve', ['action' => 'UNBIND', 'note' => '同意解除'], $this->admin(900))->assertOk()->assertJsonPath('data.stage', 'first_reviewed');
        $this->assertSame('ACTIVE', DB::table('pr_bindings')->where('company_id', $cid)->value('status'));
        // 初审人不能自己复核
        $this->postJson('/api/v1/partner/admin/referral/changes/'.$id.'/approve', [], $this->admin(900))->assertStatus(409);
        $this->postJson('/api/v1/partner/admin/referral/changes/'.$id.'/approve', [], $this->admin(901))->assertOk()->assertJsonPath('data.stage', 'executed');
        $this->assertSame('UNBOUND', DB::table('pr_bindings')->where('company_id', $cid)->value('status'));
        // 企业端看到的是结果，不能自己解除
        $this->assertNull($this->getJson('/api/v1/partner/referral/company', $this->gw($cid, 6001))->json('data.binding'));
    }

    // ------------------------------------------------------------------ 退出联动

    public function test_partner_exit_orphans_bindings_suspends_code_and_returns_company_to_lead_pool(): void
    {
        [$sid, $cid] = $this->bound(100);
        $code = DB::table('pr_codes')->where('subject_id', $sid)->value('code');
        // 清退：主体拉黑 + 身份打 EXPELLED（A 的 forceExit 就是这么做的）后发事件
        $mid = (int) DB::table('pt_memberships')->where('subject_id', $sid)->value('id');
        DB::table('pt_subjects')->where('id', $sid)->update(['status' => 'BLACKLISTED', 'blacklisted_at' => now()]);
        DB::table('pt_memberships')->where('id', $mid)->update(['hold_flags' => json_encode(['EXPELLED'])]);
        PartnerEvents::emit('membership.hold_changed', ['membership_id' => $mid, 'subject_id' => $sid, 'flag' => 'EXPELLED', 'on' => true], 'test.expel:'.$mid);

        $this->assertSame('ORPHAN', DB::table('pr_bindings')->where('company_id', $cid)->value('status'));
        $this->assertSame('SUSPENDED', DB::table('pr_codes')->where('code', $code)->value('status'));
        $this->assertTrue(DB::table('pr_binding_changes')->where('company_id', $cid)->where('action', 'ORPHAN')->where('status', 'EXECUTED')->exists());
        $lead = DB::table('pd_nc_leads')->where('company_id', $cid)->first();
        $this->assertNotNull($lead, '企业回到新客线索池');
        $this->assertNotContains($lead->status, ['closed', 'converted']);
        $this->assertNull(app(ReferralLinks::class)->activeCode($sid), '拉黑后不再有码');
        $this->scan((string) $code, null, '10.1.9.9')->assertHeader('Location', self::LANDING.'?invalid=inactive');
    }

    public function test_freeze_only_suspends_code_and_unfreeze_restores(): void
    {
        [$sid, $cid] = $this->bound(100);
        $mid = (int) DB::table('pt_memberships')->where('subject_id', $sid)->value('id');
        $this->lifecycle()->setFlag($mid, 'PLATFORM_FROZEN', true, '测试冻结', 900);
        $this->assertSame('SUSPENDED', DB::table('pr_codes')->where('subject_id', $sid)->where('current_key', 1)->value('status'));
        $this->assertSame('ACTIVE', DB::table('pr_bindings')->where('company_id', $cid)->value('status'), '冻结不转孤儿');
        $this->lifecycle()->setFlag($mid, 'PLATFORM_FROZEN', false, '解冻', 900);
        $this->assertNotNull(app(ReferralLinks::class)->activeCode($sid));
        $this->assertSame('ACTIVE', DB::table('pr_codes')->where('subject_id', $sid)->where('current_key', 1)->value('status'));
    }

    // ------------------------------------------------------------------ 开关

    public function test_switch_off_disables_public_entry_and_binding(): void
    {
        [, , $code] = $this->partner();
        $raw = $this->ticket($code);
        config(['referral.enabled' => false]);
        $this->scan($code, null, '10.2.0.1')->assertHeader('Location', self::LANDING.'?invalid=disabled');
        $this->assertSame(1, DB::table('pr_tickets')->count(), '关闭后不再签发');
        $this->central->addUser(6100, now()->toDateTimeString());
        $this->assertResult($this->postJson('/api/v1/internal/partner/referral/attach-user', ['ticket' => $raw, 'user_id' => 6100], $this->internal()), 'skipped', 'disabled');
        $this->assertResult($this->createCompany(6100, 910, $raw), 'skipped', 'disabled');
        $chk = $this->getJson('/api/v1/internal/partner/referral/ticket-check?ticket='.$raw, $this->internal())->json('data');
        $this->assertFalse($chk['valid']);
        $this->assertSame('skipped', $chk['result']);
        $this->assertSame('disabled', $chk['reason']);
        $this->assertSame('disabled', $this->getJson('/api/v1/partner-public/referral/landing?t='.$raw)->json('data.state'));
        $this->artisan('partner:referral', ['job' => 'reconcile'])->assertExitCode(0);
        $this->assertSame(0, DB::table('pr_bindings')->count());
        $this->assertSame('NEW', DB::table('pr_tickets')->value('status'));
    }

    // ------------------------------------------------------------------ 线索扫描

    public function test_new_lead_scan_skips_company_with_referral_owner(): void
    {
        [, $cid] = $this->bound(100);
        DB::table('pd_nc_leads')->where('company_id', $cid)->delete();
        $this->coopCompanies->add($cid, '扫码来的企业', '13900000000', now()->toDateTimeString());
        $this->coopCompanies->add(950, '自然注册的企业', '13900000001', now()->toDateTimeString());
        app(NewLeadService::class)->scan();
        $this->assertFalse(DB::table('pd_nc_leads')->where('company_id', $cid)->exists());
        $this->assertTrue(DB::table('pd_nc_leads')->where('company_id', 950)->exists());
    }

    // ------------------------------------------------------------------ 码与给 PV 的接口

    public function test_rotate_retires_old_code_but_issued_tickets_stay_valid(): void
    {
        [$sid, , $old] = $this->partner();
        $raw = $this->ticket($old);
        $res = $this->postJson('/api/v1/partner/referral/partner/code/rotate', [], $this->gw(100, 1001))->assertOk();
        $new = (string) $res->json('data.code');
        $this->assertNotSame($old, $new);
        $this->assertSame('RETIRED', DB::table('pr_codes')->where('code', $old)->value('status'));
        $this->scan($old, null, '10.3.0.1')->assertHeader('Location', self::LANDING.'?invalid=inactive');
        $this->assertNotSame('', $this->ticket($new, null, '10.3.0.2'));
        $this->travel(1)->minutes();
        $this->assertResult($this->register(6200, $raw), 'attached');
        $this->assertResult($this->createCompany(6200, 920), 'bound');
        $this->assertSame($sid, (int) DB::table('pr_bindings')->where('company_id', 920)->value('subject_id'));
        // 普通成员不能换码
        $this->postJson('/api/v1/partner/referral/partner/code/rotate', [], $this->gw(100, 1002, 'member'))->assertStatus(403);
    }

    public function test_referral_links_and_funnel_for_pv(): void
    {
        [$sid, , $code] = $this->partner();
        $links = app(ReferralLinks::class);
        $this->assertSame($code, $links->activeCode($sid), '惰性生成后稳定');
        $this->assertSame('https://jdy.example.com/r/'.$code.'?s=ab12cd', $links->url($sid, 'ab12cd'));
        $this->assertSame('https://jdy.example.com/r/'.$code, $links->url($sid, 'BAD S!'));
        config(['referral.public_base' => '']);
        $this->assertNull($links->url($sid));
        $this->assertNull($links->activeCode(999999));

        $t1 = $this->ticket($code, 'ab12cd', '10.4.0.1');
        $this->ticket($code, 'ab12cd', '10.4.0.2');
        $this->ticket($code, 'zz0000', '10.4.0.3');
        $this->travel(1)->minutes();
        $this->register(6300, $t1);
        $this->createCompany(6300, 930);
        $f = app(ReferralStats::class)->funnel($sid, now()->toDateString(), now()->toDateString());
        $this->assertSame(['clicks' => 3, 'tickets' => 3, 'registered' => 1, 'companies' => 1, 'bound' => 1, 'effective' => 0], $f);
        $fs = app(ReferralStats::class)->funnel($sid, now()->toDateString(), now()->toDateString(), 'ab12cd');
        $this->assertSame(2, $fs['clicks']);
        $this->assertSame(1, $fs['bound']);

        // 汇总后清理明细：统计不变
        $this->travel(91)->days();
        $this->artisan('partner:referral', ['job' => 'maintain'])->assertExitCode(0);
        $this->assertSame(0, DB::table('pr_clicks')->count());
        $day = now()->subDays(91)->toDateString();
        $this->assertSame(3, app(ReferralStats::class)->funnel($sid, $day, $day)['clicks']);
    }

    public function test_partner_api_code_and_masked_customers(): void
    {
        $this->bound(100, 6400, 940);
        $d = $this->getJson('/api/v1/partner/referral/partner/code', $this->gw(100, 1001))->assertOk()->json('data');
        $this->assertTrue($d['eligible']);
        $this->assertStringStartsWith('https://jdy.example.com/r/', (string) $d['url']);
        $items = $this->getJson('/api/v1/partner/referral/partner/customers', $this->gw(100, 1001))->assertOk()->json('data.items');
        $this->assertCount(1, $items);
        $this->assertSame(940, $items[0]['company_id']);
        $this->assertMatchesRegularExpression('/^\d{3}\*{4}\d{4}$/', (string) $items[0]['contact_mobile'], '服务商只能看到打码手机号');
        // 不是伙伴的企业
        $this->getJson('/api/v1/partner/referral/partner/code', $this->gw(555, 1))->assertStatus(404);
    }

    // ------------------------------------------------------------------ 有效客户、资格指标、评分

    public function test_effective_client_by_activity_and_metric(): void
    {
        [$sid, $cid] = $this->bound(100);
        foreach ([0, 2, 5] as $i) {
            DB::table('pt_activity_days')->insert(['company_id' => $cid, 'user_id' => 6001, 'day' => now()->addDays($i)->toDateString(), 'created_at' => now()]);
        }
        $this->artisan('partner:referral', ['job' => 'maintain'])->assertExitCode(0);
        $this->assertSame('active', DB::table('pr_bindings')->where('company_id', $cid)->value('effective_basis'));
        $this->assertSame(1, EffectiveClients::count($sid));
        $this->assertNotNull(MetricCatalog::get('referral_effective_clients'));
        $this->assertSame('G', MetricCatalog::get('referral_effective_clients')['category']);
        $f = app(ReferralStats::class)->funnel($sid, now()->toDateString(), now()->toDateString());
        $this->assertSame(1, $f['effective']);
    }

    public function test_not_effective_with_too_few_active_days(): void
    {
        [, $cid] = $this->bound(100);
        DB::table('pt_activity_days')->insert(['company_id' => $cid, 'user_id' => 6001, 'day' => now()->toDateString(), 'created_at' => now()]);
        $this->artisan('partner:referral', ['job' => 'maintain'])->assertExitCode(0);
        $this->assertNull(DB::table('pr_bindings')->where('company_id', $cid)->value('effective_at'));
    }

    public function test_score_event_type_seeded_and_backfill_command(): void
    {
        $types = array_column(\App\Modules\Score\Support\Defaults::eventTypes(), null, 'code');
        $this->assertSame('referral.bound', $types['REFERRAL_BOUND']['trigger_event']);
        $mid = DB::table('ps_models')->insertGetId(['role_type_code' => '*', 'version' => 1, 'status' => 'ACTIVE', 'config' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        $this->artisan('partner:referral-score-event-types')->assertExitCode(0);
        $this->assertTrue(DB::table('ps_event_types')->where('model_id', $mid)->where('code', 'REFERRAL_BOUND')->exists());
        $this->artisan('partner:referral-score-event-types')->assertExitCode(0);
        $this->assertSame(1, DB::table('ps_event_types')->where('model_id', $mid)->where('code', 'REFERRAL_BOUND')->count());
    }

    // ------------------------------------------------------------------ 异常看板

    public function test_anomaly_board_flags_same_ip_registrations(): void
    {
        [, , $code] = $this->partner();
        for ($i = 0; $i < 3; $i++) {
            $raw = $this->ticket($code, null, '10.5.0.1');
            $this->register(6500 + $i, $raw);
        }
        $items = $this->getJson('/api/v1/partner/admin/referral/anomalies?days=7', $this->admin(900))->assertOk()->json('data.items');
        $kinds = array_column($items, 'kind');
        $this->assertContains('same_ip', $kinds);
        $this->assertSame(0, DB::table('pr_bindings')->where('status', '!=', 'ACTIVE')->count(), '只标记，不自动处理');
    }
}
