<?php

namespace Tests\Modules\Referral;

use App\Modules\Coop\Services\ReferralCooperations;
use App\Modules\Referral\Binding\BindingEngine;
use App\Modules\Referral\Binding\Ports\RoCentralPort;
use Illuminate\Support\Facades\DB;

/**
 * RP 复核修复的回归用例（product/promo-handoff/RP-review.md）。
 */
final class ReferralReviewFixesTest extends ReferralTestCase
{
    /** R-01：中心库时间按 UTC 写，本服务按北京时间比较 */
    public function test_central_times_are_converted_to_local_timezone(): void
    {
        config(['referral.central_tz' => 'UTC', 'app.timezone' => 'Asia/Shanghai']);
        $this->assertSame('2026-12-14 10:00:00', RoCentralPort::localTime('2026-12-14 02:00:00'));
        $this->assertNull(RoCentralPort::localTime(null));
        config(['referral.central_tz' => 'Asia/Shanghai']);
        $this->assertSame('2026-12-14 02:00:00', RoCentralPort::localTime('2026-12-14 02:00:00'));
    }

    /** R-02：注册时挂上了 A 的票据，之后又扫了 B 的码（或浏览器残留别的票据），建企业带的是 B 的票据：仍归 A，不把企业永久判成 rejected */
    public function test_ticket_attached_at_registration_wins_over_later_unattached_ticket(): void
    {
        [$s1, , $c1] = $this->partner(100);
        [$s2, , $c2] = $this->partner(101);
        $t1 = $this->ticket($c1);
        $this->travel(1)->minutes();
        $this->assertResult($this->register(5020, $t1), 'attached');
        $this->travel(1)->minutes();
        $t2 = $this->ticket($c2, null, '10.0.0.2');
        $this->travel(1)->minutes();
        $this->assertResult($this->createCompany(5020, 720, $t2), 'bound');
        $this->assertSame($s1, (int) DB::table('pr_bindings')->where('company_id', 720)->value('subject_id'));
        $this->assertNotSame($s1, $s2);
        $this->assertSame('NEW', DB::table('pr_tickets')->where('subject_id', $s2)->value('status'), '后扫的票据不被消费');
    }

    /** R-02 反面：用户注册时没挂票据，带来的票据照常判定 */
    public function test_unattached_ticket_still_judged_when_user_has_none(): void
    {
        [, , $code] = $this->partner();
        $this->central->addUser(5021, now()->subDay()->toDateTimeString());
        $raw = $this->ticket($code);
        $this->assertResult($this->createCompany(5021, 721, $raw), 'rejected', 'user_not_new');
    }

    /** R-05：乱试的码也计入按 IP 限流 */
    public function test_invalid_codes_count_towards_ip_rate_limit(): void
    {
        [, , $code] = $this->partner();
        config(['referral.rate.ip_per_min' => 3]);
        foreach (['ABCDEFGH', 'ABCDEFGJ', 'ABCDEFGK'] as $bad) {
            $this->scan($bad, null, '10.8.8.8')->assertHeader('Location', self::LANDING.'?invalid=code');
        }
        $this->scan($code, null, '10.8.8.8')->assertHeader('Location', self::LANDING.'?invalid=busy');
        $this->assertSame(0, DB::table('pr_tickets')->count());
    }

    /** C5：归属已生效但当时建合作失败：对账补建，客户才会出现在服务商的客户列表里；再跑一轮不重复 */
    public function test_reconcile_repairs_binding_whose_cooperation_failed(): void
    {
        [$sid, , $code] = $this->partner();
        $raw = $this->ticket($code);
        $this->travel(1)->minutes();
        $this->register(5030, $raw);
        $this->app->bind(ReferralCooperations::class, fn () => throw new \RuntimeException('coop down'));
        $this->assertResult($this->createCompany(5030, 730, $raw), 'bound');
        $this->assertNull(DB::table('pr_bindings')->where('company_id', 730)->value('cooperation_id'));
        $this->assertSame(0, DB::table('pd_cooperations')->where('company_id', 730)->count());

        $this->app->offsetUnset(ReferralCooperations::class);
        $this->assertSame(1, app(BindingEngine::class)->reconcile()['coop_repaired'] ?? 0);
        $coop = DB::table('pd_cooperations')->where('company_id', 730)->first();
        $this->assertNotNull($coop);
        $this->assertSame([$sid, 'accepted', 'referral'], [(int) $coop->subject_id, $coop->status, $coop->origin]);
        $this->assertSame((int) $coop->id, (int) DB::table('pr_bindings')->where('company_id', 730)->value('cooperation_id'));
        $this->assertSame(0, app(BindingEngine::class)->reconcile()['coop_repaired']);
        $this->assertSame(1, DB::table('pd_cooperations')->where('company_id', 730)->count());
    }

    /** C5：服务商已被清退 / 失效的，对账不替它补建合作 */
    public function test_reconcile_does_not_repair_cooperation_for_inactive_partner(): void
    {
        [, $mid, $code] = $this->partner();
        $raw = $this->ticket($code);
        $this->travel(1)->minutes();
        $this->register(5031, $raw);
        $this->app->bind(ReferralCooperations::class, fn () => throw new \RuntimeException('coop down'));
        $this->assertResult($this->createCompany(5031, 731, $raw), 'bound');
        $this->app->offsetUnset(ReferralCooperations::class);
        DB::table('pt_memberships')->where('id', $mid)->update(['status' => 'EXITED']);
        app(BindingEngine::class)->reconcile();
        $this->assertSame(0, DB::table('pd_cooperations')->where('company_id', 731)->count());
    }

    /** C5：前面一页全是「注册了但没建企业」的用户时，后面的人照样要补绑 */
    public function test_reconcile_is_not_starved_by_users_without_company(): void
    {
        [, , $code] = $this->partner();
        foreach ([5040, 5041, 5042] as $i => $uid) {
            $raw = $this->ticket($code, null, '10.1.0.'.($i + 1));
            $this->travel(1)->minutes();
            $this->assertResult($this->register($uid, $raw), 'attached');
        }
        $this->central->addCompany(742, 5042, now()->toDateTimeString());
        $r = app(BindingEngine::class)->reconcile(2);
        $this->assertSame([3, 2, 1], [$r['checked'], $r['waiting'], $r['bound']]);
        $this->assertSame(1, DB::table('pr_bindings')->where('company_id', 742)->count());
    }
}
