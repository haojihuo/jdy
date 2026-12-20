<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 写回上游：套餐同步（建 / 改、INTERNAL 认 UNLIMITED）、企业改套餐 / 改到期、上游不可用、存量迁移 */
class UpstreamSyncTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['billing.upstream_sync' => true, 'billing.company_url' => 'http://company.test', 'billing.rules_url' => 'http://rules.test', 'billing.internal_service_token' => 'svc-token']);
    }

    public function test_sync_plans_creates_and_updates_and_maps_internal(): void
    {
        $created = [];
        Http::fake([
            'rules.test/api/v1/plans?*' => Http::response([['id' => 100, 'code' => 'UNLIMITED'], ['id' => 7, 'code' => 'BASIC']]),
            'rules.test/api/v1/plans/7' => Http::response(['id' => 7]),
            'rules.test/api/v1/plans' => function ($req) use (&$created) {
                $created[] = $req['code'];

                return Http::response(['id' => 200 + count($created)]);
            },
        ]);
        $this->artisan('billing:sync-upstream-plans')->assertExitCode(0);
        $this->assertSame(100, (int) DB::table('editions')->where('code', 'INTERNAL')->value('upstream_plan_id'));
        $this->assertSame(7, (int) DB::table('editions')->where('code', 'BASIC')->value('upstream_plan_id'));
        $this->assertEqualsCanonicalizing(['FREE', 'PRO', 'FLAGSHIP'], $created);
        Http::assertSent(fn ($r) => $r->hasHeader('X-Internal-Service-Token', 'svc-token'));
        Http::assertNotSent(fn ($r) => $r->url() === 'http://rules.test/api/v1/plans/100');
        // 跑第二次：都是更新
        $this->artisan('billing:sync-upstream-plans')->assertExitCode(0);
    }

    public function test_upstream_down_is_tolerated(): void
    {
        Http::fake(['*' => Http::response('down', 502)]);
        $this->artisan('billing:sync-upstream-plans')->assertExitCode(0);
        $this->artisan('billing:sync-upstream-plans', ['--strict' => true])->assertExitCode(1);

        DB::table('editions')->where('code', 'BASIC')->update(['upstream_plan_id' => 7]);
        $this->putOn(5, 'BASIC');
        $this->assertSame('FAILED', app(\App\Billing\Upstream\UpstreamSync::class)->syncCompany(5));
        $this->assertSame('FAILED', DB::table('subscriptions')->where('company_id', 5)->value('upstream_sync_status'));
    }

    public function test_company_change_plan_then_extend(): void
    {
        DB::table('editions')->where('code', 'BASIC')->update(['upstream_plan_id' => 7]);
        Http::fake(['company.test/*' => Http::response(['ok' => true])]);
        $sync = app(\App\Billing\Upstream\UpstreamSync::class);
        $this->putOn(5, 'BASIC');
        $this->assertSame('OK', $sync->syncCompany(5));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/customers/5/change-plan') && $r['plan_id'] === 7 && $r['charge_mode'] === 'paid_billing');
        $this->putOn(5, 'BASIC', '+60 days');
        $this->assertSame('OK', $sync->syncCompany(5));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/customers/5/extend-period'));
        // 平台企业不写回
        $this->assertSame('SKIPPED', $sync->syncCompany(1) === 'NONE' ? 'SKIPPED' : $sync->syncCompany(1));
    }

    public function test_migrate_existing(): void
    {
        Http::fake([
            'company.test/api/v1/platform/customers?*' => Http::response(['items' => [['company_id' => 31, 'plan_id' => 100], ['company_id' => 32, 'plan_id' => 100]], 'total' => 2]),
        ]);
        $this->putOn(32, 'PRO');
        $this->artisan('billing:migrate-existing', ['--dry-run' => true])->assertExitCode(0);
        $this->assertNull(DB::table('subscriptions')->where('company_id', 31)->first());

        $this->artisan('billing:migrate-existing')->assertExitCode(0);
        $sub = DB::table('subscriptions')->where('company_id', 31)->first();
        $this->assertSame('INTERNAL', $sub->edition_code);
        $this->assertNull($sub->expires_at);
        $this->assertSame('PRO', DB::table('subscriptions')->where('company_id', 32)->value('edition_code'));
        $this->assertTrue((bool) DB::table('company_settings')->where('company_id', 1)->value('is_platform'));
        // 再跑一次：幂等
        $this->artisan('billing:migrate-existing')->assertExitCode(0);
        $this->assertSame(1, DB::table('subscriptions')->where('company_id', 31)->count());
    }
}
