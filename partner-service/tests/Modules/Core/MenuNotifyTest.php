<?php

namespace Tests\Modules\Core;

use App\Modules\Core\Services\Notifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** menu-context 裁剪、通知外发箱（合并、渠道未配置只记状态、配置后真发）、待办 */
class MenuNotifyTest extends CoreTestCase
{
    private function menu(int $cid, int $uid, string $role = 'super_admin', ?bool $pa = null): array
    {
        $q = http_build_query(array_filter(['company_id' => $cid, 'user_id' => $uid, 'company_role' => $role, 'platform_admin' => $pa === null ? null : ($pa ? '1' : '0')], fn ($v) => $v !== null));

        return $this->getJson('/api/v1/internal/partner/menu-context?'.$q, $this->internal())->assertOk()->json('data');
    }

    public function test_menu_for_non_partner_partner_and_platform(): void
    {
        $m = $this->menu(500, 50);
        $this->assertTrue($m['service_provider']);
        $this->assertFalse($m['partner_center']['visible']);
        $this->assertTrue($m['can_join']);
        $this->assertSame([], $m['platform']);

        $this->activeMembership(100, 'SW_SP', 'SW_CERT');
        $m = $this->menu(100, 10);
        $this->assertTrue($m['partner_center']['visible']);
        $this->assertContains('partner-center_pool', $m['partner_center']['items']);
        // V2：伙伴身份免费，预存款与保证金入口已下线
        $this->assertNotContains('partner-center_wallets', $m['partner_center']['items']);
        // 委托开关关着（phpunit 默认），委托页不出现
        $this->assertNotContains('partner-center_delegations', $m['partner_center']['items']);
        $this->assertNotContains('service-provider_delegations', $m['service_provider_items']);

        // 普通成员：没有团队角色 → 伙伴中心不可见
        $this->assertFalse($this->menu(100, 77, 'member')['partner_center']['visible']);
        // 财务：伙伴中心可见（概览），看不到公海；V2 没有钱包页
        DB::table('pt_company_staff')->insert(['company_id' => 100, 'user_id' => 78, 'role' => 'FINANCE', 'created_at' => now(), 'updated_at' => now()]);
        $fin = $this->menu(100, 78, 'member')['partner_center']['items'];
        $this->assertContains('partner-center_overview', $fin);
        $this->assertNotContains('partner-center_wallets', $fin);
        $this->assertNotContains('partner-center_pool', $fin);

        $p = $this->menu(1, 900, 'super_admin', true);
        $this->assertContains('platform-manage_partner-list', $p['platform']);
        $this->assertContains('platform-manage_partner-tiers', $p['platform']);
        $this->assertContains('platform-manage_partner-tier-assign', $p['platform']);
        $this->assertNotContains('platform-manage_partner-plans', $p['platform']);
        $this->assertNotContains('platform-manage_partner-wallet-types', $p['platform']);
        $this->assertNotContains('platform-manage_partner-delegations', $p['platform']);
        $this->assertFalse($p['can_join']);
    }

    public function test_menu_with_delegation_enabled(): void
    {
        config(['partner.delegation_enabled' => true]);
        $this->activeMembership(100, 'SW_SP', 'SW_CERT');
        $m = $this->menu(100, 10);
        $this->assertContains('partner-center_delegations', $m['partner_center']['items']);
        $this->assertContains('service-provider_delegations', $m['service_provider_items']);
    }

    public function test_suspended_partner_menu_is_trimmed(): void
    {
        $mid = $this->activeMembership(100, 'SW_SP', 'SW_CERT');
        $this->forceStatus($mid, 'SUSPENDED');
        $items = $this->menu(100, 10)['partner_center']['items'];
        $this->assertContains('partner-center_overview', $items);
        $this->assertNotContains('partner-center_pool', $items);
    }

    /** 刚申请 / 撤回 / 分工变化后立即重拉菜单，不能拿到 60 秒内的旧结果；别的企业的缓存不受影响 */
    public function test_menu_cache_follows_membership_and_staff_changes(): void
    {
        $this->assertFalse($this->menu(100, 10)['partner_center']['visible']);   // 先进缓存
        $this->assertFalse($this->menu(200, 20)['partner_center']['visible']);
        $lc = app(\App\Modules\Core\Services\PartnerLifecycle::class);
        $sid = $lc->ensureSubject(100, null, 'ENTERPRISE', '测试企业');
        $mid = $lc->createApplication($sid, 'PARTNER', 'PT_BASIC', ['operator_id' => 10]);

        $items = $this->menu(100, 10)['partner_center']['items'];
        $this->assertContains('partner-center_overview', $items);
        $this->assertNotContains('partner-center_score', $items, '入驻中不能给已入驻才有的页面');
        // 普通员工仍然看不到；被指派后立刻看到；撤掉后立刻看不到
        $this->assertFalse($this->menu(100, 77, 'member')['partner_center']['visible']);
        DB::table('pt_company_staff')->insert(['company_id' => 100, 'user_id' => 77, 'role' => 'PARTNER_ADMIN', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertTrue($this->menu(100, 77, 'member')['partner_center']['visible']);
        DB::table('pt_company_staff')->where('company_id', 100)->delete();
        $this->assertFalse($this->menu(100, 77, 'member')['partner_center']['visible']);

        // 别的企业还在用自己的缓存（没有重算）
        $before = DB::table('pt_subjects')->count();
        DB::enableQueryLog();
        $this->assertFalse($this->menu(200, 20)['partner_center']['visible']);
        $this->assertLessThanOrEqual(3, count(DB::getQueryLog()), '命中缓存时只查指纹');
        DB::disableQueryLog();
        $this->assertSame($before, DB::table('pt_subjects')->count());

        $lc->withdraw($mid, '测试撤回', 10);
        $this->assertFalse($this->menu(100, 10)['partner_center']['visible'], '撤回后伙伴中心立即收回');
    }

    public function test_gateway_is_told_only_about_the_changed_company(): void
    {
        config(['delegation.gateway_url' => 'http://gw.test']);
        Http::fake(['gw.test/*' => Http::response(['code' => 'OK'])]);
        $lc = app(\App\Modules\Core\Services\PartnerLifecycle::class);
        $mid = $lc->createApplication($lc->ensureSubject(100, null, 'ENTERPRISE', '测试企业'), 'PARTNER', 'PT_BASIC', ['operator_id' => 10]);
        $lc->withdraw($mid, '测试撤回', 10);
        $sent = Http::recorded(fn ($r) => str_contains($r->url(), 'gw.test/api/v1/internal/jdy2/partner/menu-changed'));
        $this->assertGreaterThanOrEqual(2, $sent->count(), '申请、撤回各至少一次');
        foreach ($sent as [$r]) {
            $this->assertSame(['company_id' => 100], $r->data());
            $this->assertTrue($r->hasHeader('X-Partner-Internal-Token', 'test-internal-token'));
        }
    }

    public function test_gateway_down_does_not_break_application(): void
    {
        config(['delegation.gateway_url' => 'http://gw.test']);
        Http::fake(['gw.test/*' => fn () => throw new \Illuminate\Http\Client\ConnectionException('down')]);
        $lc = app(\App\Modules\Core\Services\PartnerLifecycle::class);
        $mid = $lc->createApplication($lc->ensureSubject(100, null, 'ENTERPRISE', '测试企业'), 'PARTNER', 'PT_BASIC', ['operator_id' => 10]);
        $this->assertGreaterThan(0, $mid);
        $this->assertSame(0, DB::table('pt_events')->where('type', 'like', 'membership.%')->where('status', 'FAILED')->count());
        $this->assertTrue($this->menu(100, 10)['partner_center']['visible']);
    }

    public function test_notify_merge_and_unconfigured_channels(): void
    {
        $n = app(Notifier::class);
        $to = [['company_id' => 100, 'user_id' => 10]];
        $n->notify('membership.activated', $to, ['role_name' => '软件服务商', 'plan_name' => '认证', 'expires_at' => '2027-12-01', 'membership_id' => 1, 'ref' => 'r1']);
        $n->notify('membership.activated', $to, ['role_name' => '软件服务商', 'plan_name' => '认证', 'expires_at' => '2027-12-01', 'membership_id' => 1, 'ref' => 'r1']);
        $this->assertSame(1, DB::table('pt_notify_outbox')->where('channel', 'inbox')->count());
        $this->assertSame(2, (int) DB::table('pt_notify_outbox')->value('merged_count'));
        $this->assertStringContainsString('软件服务商', (string) DB::table('pt_notify_outbox')->value('title'));
        // 渠道 URL 没配：只记 NOT_SENT，不报错
        $this->artisan('partner:notify-dispatch')->assertSuccessful();
        $this->assertSame('NOT_SENT', DB::table('pt_notify_outbox')->value('status'));
    }

    public function test_notify_dispatch_sends_when_configured(): void
    {
        config(['partner.notify.inbox_url' => 'http://crontab.test/inbox']);
        Http::fake(['crontab.test/*' => Http::response(['code' => 0, 'msg' => 'ok']), 'billing.test/*' => Http::response(['code' => 'OK', 'data' => []])]);
        app(Notifier::class)->notify('membership.exited', [['company_id' => 100, 'user_id' => 10]], ['role_name' => 'x', 'membership_id' => 1, 'ref' => 'e1']);
        $this->artisan('partner:notify-dispatch')->assertSuccessful();
        $this->assertSame('SENT', DB::table('pt_notify_outbox')->value('status'));
        Http::assertSent(fn ($r) => str_contains($r->url(), 'crontab.test/inbox') && $r->hasHeader('X-Internal-Service-Token'));
    }

    public function test_todo_lifecycle_via_api(): void
    {
        $this->activeMembership(100);
        app(Notifier::class)->todo('PAY', 100, null, '去缴费', 'partner-center_memberships', null, 'pay:test');
        app(Notifier::class)->todo('PAY', 100, null, '去缴费', 'partner-center_memberships', null, 'pay:test'); // 同 ref 不重复
        $items = $this->getJson('/api/v1/partner/todos', $this->gw(100))->assertOk()->json('data.items');
        $this->assertCount(1, $items);
        $this->getJson('/api/v1/partner/todos', $this->gw(200))->assertOk()->assertJsonCount(0, 'data.items');
        app(Notifier::class)->resolveTodo('pay:test');
        $this->assertSame('DONE', DB::table('pt_todos')->where('ref_key', 'pay:test')->value('status'));
    }

    public function test_seeds_are_complete(): void
    {
        // CoreTestCase 额外种了旧体系夹具（tests/Fixtures/LegacyCatalogSeeder），这里只看 V2 正式种子
        $this->assertSame(24, DB::table('pt_capabilities')->count());
        $this->assertFalse((bool) DB::table('pt_capabilities')->where('code', 'CAP_INVOICE_ISSUE')->value('enabled'));
        $this->assertTrue(DB::table('pt_entitlement_keys')->where('key', 'p_pool_monthly_claims')->exists());
        $this->assertFalse(DB::table('pt_entitlement_keys')->where('key', 'p_pool_daily_claims')->exists());
        $role = DB::table('pt_role_types')->where('code', 'PARTNER')->first();
        $this->assertNotNull($role);
        $this->assertTrue((bool) $role->self_apply);
        $this->assertSame('EXIT_DEFAULT', $role->default_exit_flow_code);
        $this->assertSame(['PT_BASIC', 'PT_CORE', 'PT_GROWTH', 'PT_STRATEGIC'], DB::table('pt_plans')->where('role_type_id', $role->id)->orderBy('code')->pluck('code')->all());
        $basic = DB::table('pt_plans')->where('code', 'PT_BASIC')->first();
        $this->assertSame(0, (int) $basic->deposit_required_cents);
        $this->assertSame(0, (int) $basic->period_months);
        $this->assertSame('PARTNER_JOIN', $basic->onboarding_flow_code);
        $this->assertSame(0, DB::table('pt_plan_prices')->whereIn('plan_id', DB::table('pt_plans')->where('role_type_id', $role->id)->pluck('id'))->where('price_cents', '>', 0)->count());
        $tiers = DB::table('pt_tiers')->orderBy('rank')->get();
        $this->assertSame(['BASIC', 'GROWTH', 'CORE', 'STRATEGIC'], $tiers->pluck('code')->all());
        $this->assertSame([0, 50, 150, 300], $tiers->pluck('min_effective_clients')->map(fn ($v) => (int) $v)->all());
        $this->assertSame([1500, 2500, 3500, 4000], $tiers->pluck('first_rate_bp')->map(fn ($v) => (int) $v)->all());
        $this->assertSame([1000, 1500, 2000, 2500], $tiers->pluck('renew_rate_bp')->map(fn ($v) => (int) $v)->all());
        $this->assertSame([1000, 1500, 2000, 2500], $tiers->pluck('app_rate_bp')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(4, DB::table('pt_tier_versions')->count());
        // 种子幂等
        $plans = DB::table('pt_plans')->count();
        $ents = DB::table('pt_plan_entitlements')->count();
        $this->seed(\Database\Seeders\CoreSeeder::class);
        $this->assertSame($plans, DB::table('pt_plans')->count());
        $this->assertSame($ents, DB::table('pt_plan_entitlements')->count());
        $this->assertSame(4, DB::table('pt_tiers')->count());
        $this->assertSame(4, DB::table('pt_tier_versions')->count());
        // 重跑生产种子：夹具里的旧角色一律下线、不可自助申请
        foreach (['SW_SP', 'CHANNEL', 'HW_SP'] as $old) {
            $this->assertSame(['OFFLINE', 0], [(string) DB::table('pt_role_types')->where('code', $old)->value('status'), (int) DB::table('pt_role_types')->where('code', $old)->value('self_apply')], $old);
        }
    }
}
