<?php

namespace Tests\Modules\Referral;

use App\Modules\Referral\Support\Ref;
use Illuminate\Support\Facades\DB;

/**
 * 扫码 → 票据 → 注册挂人 → 建企业绑定 的主流程，以及判定 1–6 条逐条、伪造 / 重放 / 过期、对账补绑。
 */
final class ReferralBindingTest extends ReferralTestCase
{
    public function test_scan_records_click_issues_hashed_ticket_and_sets_cookie(): void
    {
        [$sid, , $code] = $this->partner();
        $this->assertMatchesRegularExpression('/^[ABCDEFGHJKLMNPQRSTUVWXYZ23456789]{8}$/', $code);
        $res = $this->scan(strtolower($code), 'ab12cd');
        $res->assertStatus(302);
        $raw = substr((string) $res->headers->get('Location'), strlen(self::LANDING.'?t='));
        $this->assertTrue(Ref::tokenValid($raw));
        $cookie = collect($res->headers->getCookies())->first(fn ($c) => $c->getName() === 'jdy2_ref_ticket');
        $this->assertNotNull($cookie);
        $this->assertSame($raw, $cookie->getValue());
        $this->assertSame('lax', strtolower((string) $cookie->getSameSite()));

        $t = DB::table('pr_tickets')->first();
        $this->assertSame(hash('sha256', $raw), $t->token_hash, '库里只存哈希');
        $this->assertSame(0, DB::table('pr_tickets')->where('token_hash', $raw)->count());
        $this->assertSame('ab12cd', $t->s);
        $this->assertSame($sid, (int) $t->subject_id);
        $this->assertSame('NEW', $t->status);
        $this->assertSame(30, (int) round(now()->diffInDays(\Illuminate\Support\Carbon::parse($t->expires_at), true)));
        $click = DB::table('pr_clicks')->first();
        $this->assertSame('ab12cd', $click->s);
        $this->assertSame(64, strlen((string) $click->ip_hash));
        $this->assertNotSame('10.0.0.1', $click->ip_hash);
        $this->assertSame('wechat', $click->ua_kind);
    }

    public function test_bad_or_inactive_code_goes_to_invalid_landing_without_ticket(): void
    {
        [, $mid, $code] = $this->partner();
        $this->scan('ABCDEFGH')->assertStatus(302)->assertHeader('Location', self::LANDING.'?invalid=code');
        $this->scan('0OIL1234')->assertHeader('Location', self::LANDING.'?invalid=code');
        DB::table('pt_memberships')->where('id', $mid)->update(['hold_flags' => json_encode(['PLATFORM_FROZEN'])]);
        $this->scan($code)->assertHeader('Location', self::LANDING.'?invalid=inactive');
        $this->assertSame(0, DB::table('pr_tickets')->count());
        $this->assertSame('SUSPENDED', DB::table('pr_codes')->where('code', $code)->value('status'));
    }

    public function test_rate_limit_per_ip(): void
    {
        [, , $code] = $this->partner();
        config(['referral.rate.ip_per_min' => 3]);
        for ($i = 0; $i < 3; $i++) {
            $this->assertNotSame('', $this->ticket($code, null, '10.9.9.9'));
        }
        $this->scan($code, null, '10.9.9.9')->assertHeader('Location', self::LANDING.'?invalid=busy');
        $this->assertNotSame('', $this->ticket($code, null, '10.9.9.10'), '别的 IP 不受影响');
    }

    public function test_landing_shows_partner_and_notice(): void
    {
        [$sid, , $code] = $this->partner();
        DB::table('pd_listings')->updateOrInsert(['subject_id' => $sid], ['company_id' => 100, 'listed' => true, 'name' => '杭州某某服务商', 'created_at' => now(), 'updated_at' => now()]);
        $raw = $this->ticket($code);
        $res = $this->getJson('/api/v1/partner-public/referral/landing?t='.$raw)->assertOk();
        $this->assertSame('ok', $res->json('data.state'));
        $this->assertSame('杭州某某服务商', $res->json('data.partner.display_name'));
        $this->assertStringContainsString('将由「杭州某某服务商」服务商为您提供服务', (string) $res->json('data.notice'));
        $this->assertFalse($res->json('data.register_open'), '默认 closed：落地页显示即将开放');
        config(['referral.register_mode' => 'invite_only']);
        $this->assertTrue($this->getJson('/api/v1/partner-public/referral/landing?t='.$raw)->json('data.register_open'));
        $this->assertSame('invalid', $this->getJson('/api/v1/partner-public/referral/landing?t=forged')->json('data.state'));
    }

    public function test_full_flow_binds_creates_referral_coop_and_emits_event_idempotently(): void
    {
        [$sid, $mid, $code] = $this->partner();
        $raw = $this->ticket($code, 'zz9999');
        $this->travel(5)->minutes();
        $this->assertResult($this->register(5001, $raw), 'attached');
        $this->travel(10)->minutes();
        $this->assertResult($this->createCompany(5001, 700), 'bound');

        $b = DB::table('pr_bindings')->where('company_id', 700)->first();
        $this->assertSame($sid, (int) $b->subject_id);
        $this->assertSame($mid, (int) $b->membership_id);
        $this->assertSame('zz9999', $b->s);
        $this->assertSame('ACTIVE', $b->status);
        $coop = DB::table('pd_cooperations')->where('company_id', 700)->first();
        $this->assertSame('referral', $coop->origin);
        $this->assertSame('accepted', $coop->status);
        $this->assertSame((int) $coop->id, (int) $b->cooperation_id);
        $this->assertTrue(DB::table('pt_events')->where('type', 'referral.bound')->exists());
        $this->assertSame('BOUND', DB::table('pr_tickets')->value('status'));

        // 幂等：同一 company 再调（带不带票据）结果相同，不重复建
        $this->assertResult($this->bindCall(5001, 700, $raw), 'bound');
        $this->assertResult($this->bindCall(5001, 700), 'bound');
        $this->assertSame(1, DB::table('pr_bindings')->count());
        $this->assertSame(1, DB::table('pd_cooperations')->where('company_id', 700)->count());
        $this->assertSame(1, DB::table('pt_events')->where('type', 'referral.bound')->count());
    }

    public function test_bind_without_ticket_uses_users_attached_ticket_last_click_wins(): void
    {
        [$s1, , $c1] = $this->partner(100);
        [$s2, , $c2] = $this->partner(101);
        $t1 = $this->ticket($c1);
        $t2 = $this->ticket($c2, null, '10.0.0.2');
        $this->travel(1)->minutes();
        $this->assertResult($this->register(5002, $t1), 'attached');
        $this->postJson('/api/v1/internal/partner/referral/attach-user', ['ticket' => $t2, 'user_id' => 5002], $this->internal());
        $this->travel(1)->minutes();
        $this->assertResult($this->createCompany(5002, 701), 'bound');
        $this->assertSame($s2, (int) DB::table('pr_bindings')->where('company_id', 701)->value('subject_id'));
        $this->assertNotSame($s1, $s2);
    }

    // ------------------------------------------------------------------ 判定 1–6 条

    public function test_rule1_user_registered_before_ticket(): void
    {
        [, , $code] = $this->partner();
        $this->central->addUser(5010, now()->subDay()->toDateTimeString());
        $raw = $this->ticket($code);
        $this->postJson('/api/v1/internal/partner/referral/attach-user', ['ticket' => $raw, 'user_id' => 5010], $this->internal());
        $this->assertResult($this->createCompany(5010, 710, $raw), 'rejected', 'user_not_new');
        $this->assertSame('REJECTED', DB::table('pr_tickets')->value('status'));
        $this->assertSame('user_not_new', DB::table('pr_tickets')->value('reject_reason'));
        // 同一 company 再调：同一个原因
        $this->assertResult($this->bindCall(5010, 710), 'rejected', 'user_not_new');
        $this->assertSame(0, DB::table('pr_bindings')->count());
    }

    public function test_rule2_not_first_company_created_or_member_elsewhere(): void
    {
        [, , $code] = $this->partner();
        // (a) 用户先建了一家，第二家拿来绑
        $raw = $this->ticket($code);
        $this->travel(1)->minutes();
        $this->register(5020, $raw);
        $this->central->addCompany(719, 5020, now()->toDateTimeString());
        $this->travel(1)->minutes();
        $this->assertResult($this->createCompany(5020, 720, $raw), 'rejected', 'not_first_company');

        // (b) 被别人拉进过别的公司（老客户）
        $raw2 = $this->ticket($code, null, '10.0.0.3');
        $this->travel(1)->minutes();
        $this->register(5021, $raw2);
        $this->central->addMember(5021, 999);
        $this->assertResult($this->createCompany(5021, 721, $raw2), 'rejected', 'not_first_company');
    }

    public function test_rule3_company_too_late_and_ticket_expired(): void
    {
        [, , $code] = $this->partner();
        $raw = $this->ticket($code);
        $this->travel(1)->minutes();
        $this->register(5030, $raw);
        $this->travel(8)->days();
        $this->assertResult($this->createCompany(5030, 730), 'rejected', 'company_too_late');

        // 票据签发 29 天后才注册，注册 2 天后建企业：票据已过期
        $raw2 = $this->ticket($code, null, '10.0.0.4');
        $this->travel(29)->days();
        $this->register(5031, $raw2);
        $this->travel(2)->days();
        $this->assertResult($this->createCompany(5031, 731, $raw2), 'rejected', 'ticket_expired');
    }

    public function test_rule4_company_already_has_partner(): void
    {
        [, , $code] = $this->partner(100);
        $mid2 = $this->activeMembership(101);
        $raw = $this->ticket($code);
        $this->travel(1)->minutes();
        $this->register(5040, $raw);
        $this->central->addCompany(740, 5040, now()->toDateTimeString());
        DB::table('pd_cooperations')->insert(['company_id' => 740, 'subject_id' => $this->subjectId($mid2), 'origin' => 'company', 'initiator_side' => 'company',
            'status' => 'pending', 'active_key' => '740:'.$this->subjectId($mid2), 'created_at' => now(), 'updated_at' => now()]);
        $this->assertResult($this->bindCall(5040, 740, $raw), 'rejected', 'company_has_partner');
    }

    public function test_rule5_partner_no_longer_valid(): void
    {
        [, $mid, $code] = $this->partner();
        $raw = $this->ticket($code);
        $this->travel(1)->minutes();
        $this->register(5050, $raw);
        DB::table('pt_memberships')->where('id', $mid)->update(['status' => 'SUSPENDED']);
        $this->assertResult($this->createCompany(5050, 750), 'rejected', 'partner_inactive');
    }

    public function test_rule6_self_referral_staff_person_or_same_phone(): void
    {
        [$sid, , $code] = $this->partner(100);
        // (a) 服务商的员工
        $raw = $this->ticket($code);
        $this->travel(1)->minutes();
        $this->register(5060, $raw);
        DB::table('pt_company_staff')->insert(['company_id' => 100, 'user_id' => 5060, 'role' => 'COOP_MANAGER', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertResult($this->createCompany(5060, 760), 'rejected', 'self_referral');

        // (b) 服务商企业的成员（user_companies）
        $raw2 = $this->ticket($code, null, '10.0.0.5');
        $this->travel(1)->minutes();
        $this->register(5061, $raw2);
        $this->central->addMember(5061, 100);
        $this->central->members[5061] = [100];
        $this->central->addCompany(761, 5061, now()->toDateTimeString());
        $this->central->members[5061] = [100, 761];
        $res = $this->bindCall(5061, 761, $raw2);
        $this->assertSame('rejected', $res->json('data.result'));
        $this->assertContains($res->json('data.reason'), ['self_referral', 'not_first_company'], '既是老成员也是服务商成员，任一拒绝都对');

        // (c) 创建人手机号 = 服务商主页联系电话
        DB::table('pd_profiles')->updateOrInsert(['subject_id' => $sid], ['company_id' => 100, 'contact_mobile' => '138-0000-1234', 'created_at' => now(), 'updated_at' => now()]);
        $raw3 = $this->ticket($code, null, '10.0.0.6');
        $this->travel(1)->minutes();
        $this->register(5062, $raw3, '13800001234');
        $this->assertResult($this->createCompany(5062, 762), 'rejected', 'self_referral');

        // (d) 公司就是服务商自己（创建人恰好是新用户的极端情况）
        $raw4 = $this->ticket($code, null, '10.0.0.7');
        $this->travel(1)->minutes();
        $this->register(5063, $raw4);
        $this->central->addCompany(100, 5063, now()->toDateTimeString());
        $this->assertResult($this->bindCall(5063, 100, $raw4), 'rejected', 'self_referral');
    }

    public function test_not_creator_is_rejected(): void
    {
        [, , $code] = $this->partner();
        $raw = $this->ticket($code);
        $this->travel(1)->minutes();
        $this->register(5070, $raw);
        $this->central->addCompany(770, 9999, now()->toDateTimeString());
        $this->assertResult($this->bindCall(5070, 770, $raw), 'rejected', 'not_creator');
    }

    // ------------------------------------------------------------------ 伪造 / 重放 / 过期

    public function test_forged_ticket(): void
    {
        $this->partner();
        $fake = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->central->addUser(5080, now()->toDateTimeString());
        $this->assertResult($this->postJson('/api/v1/internal/partner/referral/attach-user', ['ticket' => $fake, 'user_id' => 5080], $this->internal()), 'rejected', 'ticket_invalid');
        $this->assertResult($this->postJson('/api/v1/internal/partner/referral/attach-user', ['ticket' => 'short', 'user_id' => 5080], $this->internal()), 'rejected', 'ticket_invalid');
        $this->assertResult($this->createCompany(5080, 780, $fake), 'rejected', 'ticket_invalid');
        $this->assertSame(0, DB::table('pr_bindings')->count());
        $this->assertFalse($this->getJson('/api/v1/internal/partner/referral/ticket-check?ticket='.$fake, $this->internal())->json('data.valid'));
    }

    public function test_replay_same_ticket(): void
    {
        [, , $code] = $this->partner();
        $raw = $this->ticket($code);
        $this->travel(1)->minutes();
        $this->assertResult($this->register(5090, $raw), 'attached');
        $this->assertResult($this->register(5090, $raw), 'attached', null);   // 同一用户重试：幂等
        $this->assertResult($this->register(5091, $raw), 'rejected', 'ticket_used'); // 别的用户拿同一张票据注册
        $this->assertResult($this->createCompany(5090, 790, $raw), 'bound');
        // 另一个新用户拿用过的票据建企业
        $this->central->addUser(5092, now()->toDateTimeString());
        $this->assertResult($this->createCompany(5092, 792, $raw), 'rejected', 'ticket_user_mismatch');
        // 已挂人 / 已消费的票据不再放行注册
        $chk = $this->getJson('/api/v1/internal/partner/referral/ticket-check?ticket='.$raw, $this->internal())->json('data');
        $this->assertFalse($chk['valid']);
        $this->assertSame(1, DB::table('pr_bindings')->count());
    }

    public function test_expired_ticket(): void
    {
        [, , $code] = $this->partner();
        $raw = $this->ticket($code);
        $this->assertTrue($this->getJson('/api/v1/internal/partner/referral/ticket-check?ticket='.$raw, $this->internal())->json('data.valid'));
        $this->travel(31)->days();
        $this->assertFalse($this->getJson('/api/v1/internal/partner/referral/ticket-check?ticket='.$raw, $this->internal())->json('data.valid'));
        $this->assertSame('expired', $this->getJson('/api/v1/partner-public/referral/landing?t='.$raw)->json('data.state'));
        $this->assertResult($this->register(5100, $raw), 'rejected', 'ticket_expired');
        $this->artisan('partner:referral', ['job' => 'maintain'])->assertExitCode(0);
        $this->assertSame('EXPIRED', DB::table('pr_tickets')->value('status'));
    }

    public function test_ticket_check_gives_partner_name(): void
    {
        [$sid, , $code] = $this->partner();
        $raw = $this->ticket($code);
        $d = $this->getJson('/api/v1/internal/partner/referral/ticket-check?ticket='.$raw, $this->internal())->assertOk()->json('data');
        $this->assertTrue($d['valid']);
        $this->assertNotEmpty($d['partner_display_name']);
        $this->getJson('/api/v1/internal/partner/referral/ticket-check?ticket='.$raw)->assertStatus(403);
    }

    // ------------------------------------------------------------------ 对账

    public function test_reconcile_binds_attached_ticket_when_notify_was_lost(): void
    {
        [$sid, , $code] = $this->partner();
        $raw = $this->ticket($code);
        $this->travel(1)->minutes();
        $this->register(5110, $raw);
        $this->travel(1)->minutes();
        $this->central->addCompany(810, 5110, now()->toDateTimeString());   // 建企业了，但网关通知丢了

        $this->central->down = true;
        $this->artisan('partner:referral', ['job' => 'reconcile'])->assertExitCode(0);
        $this->assertSame(0, DB::table('pr_bindings')->count(), '只读库不可用：不处理、不消费票据');
        $this->assertSame('ATTACHED', DB::table('pr_tickets')->value('status'));

        $this->central->down = false;
        $this->artisan('partner:referral', ['job' => 'reconcile'])->assertExitCode(0);
        $b = DB::table('pr_bindings')->where('company_id', 810)->first();
        $this->assertNotNull($b);
        $this->assertSame('reconcile', $b->source);
        $this->assertSame($sid, (int) $b->subject_id);
        // 再跑一次不重复
        $this->artisan('partner:referral', ['job' => 'reconcile'])->assertExitCode(0);
        $this->assertSame(1, DB::table('pr_bindings')->count());
    }

    public function test_reconcile_waits_for_user_without_company(): void
    {
        [, , $code] = $this->partner();
        $raw = $this->ticket($code);
        $this->travel(1)->minutes();
        $this->register(5120, $raw);
        $this->artisan('partner:referral', ['job' => 'reconcile'])->assertExitCode(0);
        $this->assertSame('ATTACHED', DB::table('pr_tickets')->value('status'));
    }
}
