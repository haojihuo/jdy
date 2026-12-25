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

    // ---------------- XQ：改不了的不再反复重试；企业不存在就不建订阅 ----------------

    /** @param array<string, mixed> $write 写接口的回应 @param mixed $summary summary 接口的回应 */
    private function syncWith(int $cid, mixed $write, mixed $summary): string
    {
        DB::table('editions')->where('code', 'BASIC')->update(['upstream_plan_id' => 7]);
        $this->putOn($cid, 'BASIC');
        Http::fake([
            'company.test/api/v1/companies/me/subscription' => Http::response(['plan_id' => 1, 'plan_code' => 'TRIAL', 'is_platform' => false]),
            'company.test/api/v1/internal/companies/*' => $summary,
            'company.test/*' => $write,
        ]);

        return app(\App\Billing\Upstream\UpstreamSync::class)->syncCompany($cid);
    }

    public function test_permanent_errors_are_skipped_and_not_retried(): void
    {
        $gone = Http::response(['code' => 'COMPANY_NOT_FOUND', 'message' => 'x'], 404);
        $this->assertSame('SKIPPED', $this->syncWith(51, Http::response(['message' => '企业不存在'], 422), $gone));
        $row = DB::table('subscriptions')->where('company_id', 51)->first();
        $this->assertSame('BASIC', $row->edition_code);
        $this->assertSame('ACTIVE', $row->status);
        $this->assertStringContainsString('企业不存在', $row->upstream_sync_error);
        // 过了 10 分钟也不再捞出来
        DB::table('subscriptions')->where('company_id', 51)->update(['updated_at' => now()->subHour()]);
        $this->assertSame(0, app(\App\Billing\Upstream\UpstreamSync::class)->syncPending());
        // 订阅有变化：重新同步
        $this->putOn(51, 'BASIC', '+60 days');
        $this->assertSame('PENDING', DB::table('subscriptions')->where('company_id', 51)->value('upstream_sync_status'));
    }

    public function test_sandbox_rejection_is_skipped(): void
    {
        $this->assertSame('SKIPPED', $this->syncWith(52, Http::response(['code' => 'SANDBOX_ORG_READONLY', 'message' => '沙箱'], 403), Http::response(['id' => 52])));
    }

    /** @return array<string, array{0:int,1:array<string,mixed>,2:int,3:array<string,mixed>}> */
    public static function retryable(): array
    {
        $gone = ['code' => 'COMPANY_NOT_FOUND'];

        return [
            '写接口 500' => [500, [], 404, $gone],
            '写接口 503' => [503, [], 404, $gone],
            '限流' => [429, [], 404, $gone],
            '口令不对的 403' => [403, ['message' => 'forbidden'], 404, $gone],
            '403 带别的码' => [403, ['code' => 'OTHER'], 404, $gone],
            '422 但企业还在' => [422, ['message' => 'plan_id is required'], 200, ['id' => 5]],
            '422 而企业服务 502' => [422, ['message' => '企业不存在'], 502, []],
            '422 而 404 没带业务码' => [422, ['message' => '企业不存在'], 404, ['message' => 'Not Found']],
            '422 而查询被拒 401' => [422, ['message' => '企业不存在'], 401, []],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('retryable')]
    public function test_other_errors_keep_retrying(int $st, array $body, int $sumSt, array $sumBody): void
    {
        $this->assertSame('FAILED', $this->syncWith(53, Http::response($body, $st), Http::response($sumBody, $sumSt)));
        DB::table('subscriptions')->where('company_id', 53)->update(['updated_at' => now()->subMinutes(11)]);
        $this->assertSame(1, app(\App\Billing\Upstream\UpstreamSync::class)->syncPending());
    }

    public function test_timeout_keeps_retrying(): void
    {
        $this->assertSame('FAILED', $this->syncWith(54, fn () => throw new \Illuminate\Http\Client\ConnectionException('timed out'), Http::response(['code' => 'COMPANY_NOT_FOUND'], 404)));
        $this->assertSame('FAILED', DB::table('subscriptions')->where('company_id', 54)->value('upstream_sync_status'));
    }

    public function test_no_subscription_for_missing_company_but_real_company_is_safe(): void
    {
        config(['billing.auto_provision_check_upstream' => true]);
        $mode = 'gone';
        Http::fake([
            'company.test/api/v1/companies/me/subscription' => Http::response(['plan_id' => null, 'plan_code' => null, 'status' => null, 'is_platform' => false]),
            'company.test/api/v1/internal/companies/*' => function () use (&$mode) {
                return match ($mode) {
                    'gone' => Http::response(['code' => 'COMPANY_NOT_FOUND'], 404),
                    'down' => Http::response('down', 502),
                    'timeout' => throw new \Illuminate\Http\Client\ConnectionException('timed out'),
                    '401' => Http::response(['message' => 'x'], 401),
                    default => Http::response(['id' => 60]),
                };
            },
        ]);
        $ask = fn (int $c) => $this->getJson('/api/v1/internal/billing/entitlements/'.$c, $this->internal($c))->assertOk();

        // 不存在：不建
        $ask(60)->assertJsonPath('data.exempt_reason', 'PROVISION_PENDING');
        $this->assertSame(0, DB::table('subscriptions')->where('company_id', 60)->count());
        // 企业服务暂时不通：真企业这次放行、不建错；恢复后正常开免费版
        foreach (['down', 'timeout'] as $m) {
            $mode = $m;
            \Illuminate\Support\Facades\Cache::flush();
            $ask(61)->assertJsonPath('data.exempt_reason', 'PROVISION_PENDING');
            $this->assertSame(0, DB::table('subscriptions')->where('company_id', 61)->count());
        }
        $mode = 'ok';
        \Illuminate\Support\Facades\Cache::flush();
        $ask(61)->assertJsonPath('data.edition', 'FREE');
        // 查询接口被拒（口令没配好）：照旧开免费版，不把真企业一直挡在外面
        $mode = '401';
        $ask(62)->assertJsonPath('data.edition', 'FREE');
        // 已有订阅的企业：企业服务不通也不受影响
        $mode = 'down';
        \Illuminate\Support\Facades\Cache::flush();
        $ask(61)->assertJsonPath('data.edition', 'FREE');
    }
}
