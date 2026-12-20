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

    /** 收件箱接口的校验规则（server/crontab-patches/partner-notify-files）：标题、正文非空，链接为空或以 / 开头 */
    private function assertInboxAccepts(object $row): void
    {
        $this->assertNotSame('', trim((string) $row->title), $row->event);
        $this->assertNotSame('', trim((string) $row->content), $row->event);
        $this->assertNotSame($row->event, $row->title);
        $this->assertStringNotContainsString('{', $row->title.$row->content, $row->event);
        $this->assertDoesNotMatchRegularExpression('#^[^/]|^//|[\s\\\\]#', (string) $row->link, $row->event);
    }

    /** 代码里用到的每个事件（不带 title / content、也没有模板时）都要有能发出去的专属文案 */
    public function test_every_event_has_deliverable_default_text(): void
    {
        $events = ['flow.approved', 'flow.rejected', 'flow.withdrawn', 'flow.terminated', 'flow.expired', 'flow.discarded', 'coop.accepted', 'coop.rejected', 'coop.need_info', 'coop.declined', 'coop.confirmed'];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path('Modules/Coop'), \FilesystemIterator::SKIP_DOTS)) as $f) {
            preg_match_all("/(?:toPartner|toCompany|->notify)\\([^;]*?'((?:coop|chat)\\.[a-z_]+)'/s", (string) file_get_contents($f->getPathname()), $m);
            $events = array_merge($events, $m[1]);
        }
        $events = array_diff(array_unique($events), ['coop.homepage_draft_ready']);
        $this->assertGreaterThan(30, count($events));
        foreach ($events as $e) {
            app(Notifier::class)->notify($e, [['company_id' => 100, 'user_id' => 10]], ['link' => 'partner-join?no=1', 'reason' => '', 'ref' => $e]);
        }
        $rows = DB::table('pt_notify_outbox')->get();
        $this->assertCount(count($events), $rows);
        foreach ($rows as $r) {
            $this->assertInboxAccepts($r);
            $this->assertNotSame('合作伙伴通知', $r->title, $r->event.' 缺默认文案');
            $this->assertSame('/partner-join?no=1', $r->link);
        }
    }

    public function test_default_text_uses_vars_and_links_are_normalised(): void
    {
        $D = \App\Modules\Core\Services\NotifyDefaults::class;
        $this->assertStringContainsString('示例公司', $D::text('coop.new_lead_assigned', ['company_name' => '示例公司', 'due_at' => '2026-12-13 15:29:00'])[1]);
        $this->assertSame('伙伴主页审核未通过', $D::text('coop.profile_review_result', ['result' => 'rejected', 'reasons' => ['logo' => '不清晰']])[0]);
        $this->assertStringContainsString('不清晰', $D::text('coop.profile_review_result', ['result' => 'rejected', 'reasons' => ['logo' => '不清晰']])[1]);
        $this->assertSame('/partner-center/memberships?id=3', $D::link('partner-center_memberships?id=3'));
        $this->assertSame('/partner-center/pool?tab=new_x', $D::link('/partner-center/pool?tab=new_x'));
        $this->assertSame('/platform-manage/partner-reviews?instance=A_B', $D::link('platform-manage_partner-reviews?instance=A_B'));
        foreach (['https://evil.example/x', '//evil.example', 'javascript:alert(1)', "/a b", '/a\\b', ''] as $bad) {
            $this->assertSame('', $D::link($bad), $bad);
        }
    }

    public function test_user_with_several_roles_gets_one_copy(): void
    {
        config(['partner.notify.inbox_url' => 'http://crontab.test/inbox']);
        Http::fake(['crontab.test/*' => Http::response(['ok' => true])]);
        foreach (['COOP_MANAGER', 'PARTNER_ADMIN'] as $role) {
            DB::table('pt_company_staff')->insert(['company_id' => 100, 'user_id' => 88, 'role' => $role, 'created_at' => now(), 'updated_at' => now()]);
        }
        $to = [['company_id' => 100, 'role' => 'COOP_MANAGER'], ['company_id' => 100, 'role' => 'PARTNER_ADMIN']];
        app(Notifier::class)->notify('coop.new_lead_recalled', $to, ['lead_id' => 1, 'ref' => 'l1']);
        app(Notifier::class)->notify('coop.new_lead_recalled', $to, ['lead_id' => 2, 'ref' => 'l2']);
        $this->artisan('partner:notify-dispatch')->assertSuccessful();
        $users = DB::table('pt_notify_outbox')->whereNotNull('parent_id')->get()->groupBy('user_id');
        $this->assertNotEmpty($users);
        foreach ($users as $rows) {
            $this->assertCount(2, $rows); // 两条不同的线索各一条，不因身兼两个角色翻倍
        }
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
