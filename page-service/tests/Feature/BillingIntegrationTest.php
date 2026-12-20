<?php

namespace Tests\Feature;

use App\Billing\PageBilling;
use App\Models\AssistRun;
use App\Page\Assistant\RunCloser;
use App\Page\Tenancy\CompanyContext;
use App\Support\Billing\BillingClient;
use App\Support\Billing\BillingDenied;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\BillingFake;
use Tests\TestCase;

/**
 * page-service 接 billing-service（契约 §3 / §5 / D11）：功能开关、页面助手运行（大任务 fail-closed）、
 * 并发槽位、拒绝原样透传、幂等键、不受限企业本地放行、存量上报、待补账。
 */
class BillingIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private BillingFake $billing;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->billing = BillingFake::install();
        // company-service 问不到：操作人按普通成员算（只为让网关中间件走得通）
        Http::fake(['company.test/*' => Http::response([], 500)]);
        app(CompanyContext::class)->set(7);
    }

    private function headers(int $company = 7, int $user = 42): array
    {
        return ['X-Page-Gateway-Token' => 'test-internal-token', 'X-Company-Id' => (string) $company, 'X-User-Id' => (string) $user];
    }

    private function assistRun(array $state = [], int $calls = 1): AssistRun
    {
        return AssistRun::query()->create([
            'page_id' => 5, 'system_id' => 1, 'column_id' => 2, 'user_id' => 42, 'status' => AssistRun::RUNNING,
            'active_page_id' => 5, 'calls' => $calls, 'state' => $state,
        ]);
    }

    public function test_page_assist_ai_precheck_uses_contract_quota_code(): void
    {
        config([
            'assistant.ai_service_url' => 'http://ai.test', 'assistant.ai_internal_token' => 'ai-token',
            'assistant.billing.enabled' => true, 'assistant.billing.enforce' => true, 'assistant.billing.min_points' => 2,
        ]);
        Http::fake(['ai.test/*' => Http::sequence()
            ->push(['data' => ['enforced' => true, 'limit' => 0, 'remaining' => 0, 'used' => 0]])
            ->push(['data' => ['enforced' => true, 'limit' => 100, 'remaining' => 1, 'used' => 99, 'meter' => ['name' => '算力点', 'unit' => '点', 'upgrade_to' => 'PRO']]])
            ->push(['data' => ['enforced' => true, 'limit' => 100, 'remaining' => 50, 'used' => 50]])]);
        $ai = app(\App\Billing\AiService::class);

        foreach ([[0.0, 0.0, null], [100.0, 99.0, 'PRO']] as [$limit, $used, $upgrade]) {
            try {
                $ai->assertAvailable(7);
                $this->fail('expected QuotaDenied');
            } catch (\App\Billing\QuotaDenied $e) {
                $this->assertSame('QUOTA_EXCEEDED', $e->errorCode);
                $this->assertSame(402, $e->status);
                $this->assertSame(['meter' => 'ai_points', 'name' => '算力点', 'limit' => $limit, 'used' => $used, 'need' => 2.0, 'unit' => '点', 'can_overage' => false, 'upgrade_to' => $upgrade], $e->data);
            }
        }
        $ai->assertAvailable(7);
        $this->assertTrue(true);
    }

    public function test_stock_report_sends_decimal_mb_rounded_up_to_two_places(): void
    {
        $this->assertTrue(app(BillingClient::class)->stockReport(7, 'storage_mb', 1.2301));
        $this->assertTrue(app(BillingClient::class)->stockReport(7, 'storage_mb', 3.0));
        $values = array_column(array_column($this->billing->calls('/stock-report'), 'body'), 'value');
        $this->assertEquals([1.24, 3.0], $values);
        $this->assertSame(['page-service'], $this->billing->calls('/stock-report')[0]['headers']['X-Service-Name']);
    }

    public function test_feature_off_returns_billing_403_unchanged_on_writes(): void
    {
        $this->billing->company(7, [], ['f_custom_page' => 0]);

        $r = $this->postJson('/api/v1/pages', ['system_id' => 1, 'column_id' => 2], $this->headers());

        $r->assertStatus(403);
        $this->assertSame(['code' => 'FEATURE_NOT_IN_PLAN', 'message' => '功能没开', 'data' => ['feature' => 'f_custom_page', 'name' => 'f_custom_page', 'upgrade_to' => 'PRO']], $r->json());
    }

    public function test_assist_run_reserves_and_commits_once_with_same_key(): void
    {
        $this->billing->company(7, ['page_assist_runs' => ['type' => 'FLOW', 'limit' => 50, 'used' => 0], 'ai_concurrent_runs' => ['type' => 'RATE', 'limit' => 2, 'used' => 0]]);
        $pb = app(PageBilling::class);

        $b = $pb->startAssist(7, 5, 42);
        $this->assertSame('r1', $b['rid']);
        $this->assertSame('page-assist:5', $b['slot']);
        $this->assertStringStartsWith('page-service:assist:5:', $this->billing->calls('/reserve')[0]['body']['idempotency_key']);

        $run = $this->assistRun(['billing' => $b]);
        app(RunCloser::class)->close($run, AssistRun::DONE);
        // 再收一次尾（重入）也不会再交
        $pb->finishAssist($run->refresh());

        $this->assertCount(1, $this->billing->calls('/commit'));
        $commit = $this->billing->commits['page-service:'.$b['key']];
        $this->assertSame('r1', $commit['reservation_id']);
        $this->assertSame([], $this->billing->slots['7:ai_concurrent_runs']);
        $this->assertTrue($run->refresh()->state['billing']['settled']);
    }

    /** AIK：按需求书生成（ai-service 内部接口）带来的委托归属，预留、提交、补交都带给 billing（W3 透传方式） */
    public function test_delegate_attribution_reaches_billing_on_reserve_commit_and_pending(): void
    {
        $this->billing->company(7, ['page_assist_runs' => ['type' => 'FLOW', 'limit' => 50, 'used' => 0], 'ai_concurrent_runs' => ['type' => 'RATE', 'limit' => 2, 'used' => 0]]);
        $pb = app(PageBilling::class);

        $b = $pb->startAssist(7, 5, 42, ['delegate_id' => 9, 'payer_company_id' => 3]);
        $reserve = $this->billing->calls('/reserve')[0];
        $this->assertSame(['9'], $reserve['headers']['X-Delegate-Id']);
        $this->assertSame(3, $reserve['body']['payer_company_id']);
        $this->assertSame(['delegate_id' => 9, 'payer_company_id' => 3], $b['delegate']);

        app(RunCloser::class)->close($this->assistRun(['billing' => $b, 'delegate' => ['delegate_id' => 9, 'payer_company_id' => 3]]), AssistRun::DONE);
        $commit = $this->billing->calls('/commit')[0];
        $this->assertSame(['9'], $commit['headers']['X-Delegate-Id']);
        $this->assertSame(3, $commit['body']['payer_company_id']);
        // acquire / release 不带
        $this->assertArrayNotHasKey('X-Delegate-Id', $this->billing->calls('/concurrency/acquire')[0]['headers']);

        // 没有归属：一字不差
        $plain = $pb->startAssist(7, 6, 42);
        $this->assertArrayNotHasKey('delegate', $plain);
        $this->assertArrayNotHasKey('X-Delegate-Id', $this->billing->calls('/reserve')[1]['headers']);
        $this->assertArrayNotHasKey('payer_company_id', $this->billing->calls('/reserve')[1]['body']);

        // billing 不可用时进待补账，补交照样带归属
        $this->billing->down = true;
        app(BillingClient::class)->commit(7, 'screenshots', 1, 'shot:9:1', [], null, 42, ['delegate_id' => 9, 'payer_company_id' => 3]);
        $this->assertSame(1, DB::table('billing_pending_commits')->count());
        $this->billing->down = false;
        $this->artisan('billing:flush-pending')->assertSuccessful();
        $last = $this->billing->calls('/commit');
        $last = $last[count($last) - 1];
        $this->assertSame(['9'], $last['headers']['X-Delegate-Id']);
        $this->assertSame(3, $last['body']['payer_company_id']);
        $this->assertArrayNotHasKey('_delegate', $last['body']);
    }

    public function test_run_without_model_calls_releases_instead_of_committing(): void
    {
        $this->billing->company(7, ['page_assist_runs' => ['type' => 'FLOW', 'limit' => 50, 'used' => 0], 'ai_concurrent_runs' => ['type' => 'RATE', 'limit' => 2, 'used' => 0]]);
        $b = app(PageBilling::class)->startAssist(7, 5, 42);
        app(RunCloser::class)->close($this->assistRun(['billing' => $b], 0), AssistRun::STOPPED);

        $this->assertSame([], $this->billing->calls('/commit'));
        $this->assertSame(['r1'], $this->billing->released);
    }

    public function test_quota_402_and_concurrency_409_pass_through(): void
    {
        $this->billing->company(7, ['page_assist_runs' => ['type' => 'FLOW', 'limit' => 0, 'used' => 0], 'ai_concurrent_runs' => ['type' => 'RATE', 'limit' => 1, 'used' => 0]]);
        try {
            app(PageBilling::class)->startAssist(7, 5, 42);
            $this->fail('免费版没有页面助手，应当 402');
        } catch (BillingDenied $e) {
            $this->assertSame(402, $e->status);
            $this->assertEquals($this->billing->quotaBody('page_assist_runs', 0, 0, 1), $e->body);
        }
        // 预留被拒时刚占的槽位要还
        $this->assertSame([], $this->billing->slots['7:ai_concurrent_runs']);

        $this->billing->company(7, ['page_assist_runs' => ['type' => 'FLOW', 'limit' => 50, 'used' => 0]]);
        Cache::flush();
        app(PageBilling::class)->startAssist(7, 5, 42);
        try {
            app(PageBilling::class)->startAssist(7, 6, 42);
            $this->fail('第二个页面应当撞上并发上限');
        } catch (BillingDenied $e) {
            $this->assertSame(409, $e->status);
            $this->assertSame('CONCURRENCY_LIMIT', $e->errorCode());
        }
    }

    public function test_billing_unavailable_rejects_assist_runs_but_lets_small_ops_through(): void
    {
        $this->billing->down = true;
        try {
            app(PageBilling::class)->startAssist(7, 5, 42);
            $this->fail('页面助手是大任务，billing 不可用时应当 503');
        } catch (BillingDenied $e) {
            $this->assertSame(503, $e->status);
            $this->assertSame('BILLING_UNAVAILABLE', $e->errorCode());
            $this->assertSame('BILLING_UNAVAILABLE', $e->toResponse()->getData(true)['code']);
        }

        // 截图、编译这类小操作：放行，用量进待补账；恢复后补交，同一个键
        $client = app(BillingClient::class);
        $this->assertSame('shot', $client->metered(7, 'screenshots', 1, 'shot:1:1', fn () => 'shot'));
        $client->check(7, 'max_custom_pages', 1, 99);
        $this->assertSame(1, DB::table('billing_pending_commits')->count());

        $this->billing->down = false;
        $this->artisan('billing:flush-pending')->assertSuccessful();
        $this->assertSame(0, DB::table('billing_pending_commits')->count());
        $this->assertArrayHasKey('page-service:shot:1:1', $this->billing->commits);
    }

    public function test_exempt_company_short_circuits(): void
    {
        $this->billing->company(1, ['page_assist_runs' => ['type' => 'FLOW', 'limit' => 0, 'used' => 0]], ['f_page_assist' => 0], ['exempt' => true]);
        $client = app(BillingClient::class);

        $b = app(PageBilling::class)->startAssist(1, 5, 42);
        $client->feature(1, 'f_page_assist');
        $client->check(1, 'max_custom_pages', 1, 1000);

        $this->assertNull($b['rid']);
        $this->assertNull($b['slot']);
        $this->assertSame(['/entitlements'], array_values(array_unique(array_column($this->billing->requests, 'path'))));
    }

    public function test_page_count_check_uses_local_count(): void
    {
        $this->billing->company(7, ['max_custom_pages' => ['type' => 'STOCK', 'limit' => 3, 'used' => 0]]);
        $client = app(BillingClient::class);
        $client->check(7, 'max_custom_pages', 1, 2);
        $this->assertSame([], $this->billing->calls('/check'));

        $this->expectException(BillingDenied::class);
        $client->check(7, 'max_custom_pages', 1, 3);
    }

    public function test_run_cap_reads_entitlements(): void
    {
        $this->billing->company(7, ['ai_run_max_points' => ['type' => 'CAP', 'limit' => 300, 'used' => 0]]);
        $this->assertSame(300.0, app(PageBilling::class)->runCap(7));
        $this->billing->company(8, ['ai_run_max_points' => ['type' => 'CAP', 'limit' => -1, 'used' => 0]]);
        $this->assertNull(app(PageBilling::class)->runCap(8));
    }

    public function test_stock_report_command(): void
    {
        DB::table('pg_pages')->insert([
            ['company_id' => 7, 'system_id' => 1, 'column_id' => 1, 'name' => 'a', 'created_by' => 1, 'updated_by' => 1],
            ['company_id' => 7, 'system_id' => 1, 'column_id' => 2, 'name' => 'b', 'created_by' => 1, 'updated_by' => 1],
        ]);
        DB::table('pg_versions')->insert([
            'company_id' => 7, 'page_id' => 1, 'version_no' => 1, 'manifest' => '{}', 'resolved' => '{}', 'source' => str_repeat('x', 1048576),
            'source_digest' => str_repeat('0', 64), 'bundle_bytes' => 1048576, 'created_by' => 1,
        ]);

        $this->artisan('billing:stock-report')->assertSuccessful();

        $byMeter = array_column($this->billing->stock, 'value', 'meter');
        $this->assertEquals(2, $byMeter['max_custom_pages']);
        $this->assertEquals(2, $byMeter['storage_mb']);
    }
}
