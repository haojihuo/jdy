<?php

namespace Tests\Feature;

use App\Billing\AiBilling;
use App\Billing\QuotaException;
use App\Billing\QuotaGuard;
use App\Billing\QuotaService;
use App\Billing\UsageContext;
use App\Models\AiUsageLedger;
use App\Support\Billing\BillingClient;
use App\Support\Billing\BillingDenied;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\BillingFake;
use Tests\TestCase;

/**
 * ai-service 接 billing-service（契约 §5）：算力点交账、判额走 billing、拒绝原样透传、
 * billing 不可用时小操作放行 / 大任务 503、不受限企业本地直接放行、功能开关、单次上限、并发槽位。
 */
class BillingIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private BillingFake $billing;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'deepseek.quota.enforce' => true,
            'deepseek.quota.min_points.pipeline' => 20,
            // 老逻辑（company-service 套餐）问不到 = 放行，好让「billing 不可用的小操作」走得通
            'atomic.company_url' => '',
        ]);
        Cache::flush();
        $this->billing = BillingFake::install();
    }

    private function headers(int $company = 7, int $user = 42): array
    {
        return ['X-Company-Id' => (string) $company, 'X-User-Id' => (string) $user];
    }

    private function ledger(int $company, float $points, string $scene = 'insight'): AiUsageLedger
    {
        return AiUsageLedger::query()->create([
            'company_id' => $company, 'user_id' => 42, 'period' => QuotaService::period(now()), 'scene' => $scene,
            'model' => 'deepseek-v4-flash', 'total_tokens' => (int) ($points * 1000), 'points' => $points, 'created_at' => now(),
        ]);
    }

    public function test_ledger_rows_are_committed_once_with_idempotency_key(): void
    {
        $row = $this->ledger(7, 1.425);

        $commits = $this->billing->calls('/commit');
        $this->assertCount(1, $commits);
        $this->assertSame('ai-service:ledger:'.$row->id, $commits[0]['body']['idempotency_key']);
        $this->assertSame('ai_points', $commits[0]['body']['meter']);
        $this->assertEqualsWithDelta(1.425, $commits[0]['body']['qty'], 0.0001);
        $this->assertSame(['ai-service'], $commits[0]['headers']['X-Service-Name']);
        $this->assertSame([BillingFake::TOKEN], $commits[0]['headers']['X-Billing-Internal-Token']);

        // 写死系统一期不计量（D3）
        $this->ledger(7, 5, 'hardsys_proto');
        $this->assertCount(1, $this->billing->calls('/commit'));
    }

    public function test_unreachable_commit_is_queued_and_flushed_with_the_same_key(): void
    {
        $this->billing->down = true;
        $row = $this->ledger(7, 3);
        $this->assertSame(1, DB::table('billing_pending_commits')->count());

        $this->billing->down = false;
        $this->artisan('billing:flush-pending')->assertSuccessful();
        $this->artisan('billing:flush-pending')->assertSuccessful();

        $this->assertSame(0, DB::table('billing_pending_commits')->count());
        $keys = array_column(array_column($this->billing->calls('/commit'), 'body'), 'idempotency_key');
        // 第一次（不通）+ 补交一次；同一个键，billing 只记一笔
        $this->assertSame(['ai-service:ledger:'.$row->id, 'ai-service:ledger:'.$row->id], $keys);
        $this->assertCount(1, $this->billing->commits);
    }

    public function test_billing_402_on_reserve_is_passed_through_unchanged(): void
    {
        // 快照（缓存着）看起来还有余额，billing 实际已经用完：以 billing /reserve 的 402 为准，原样透传
        $this->billing->company(7, ['ai_points' => ['type' => 'FLOW', 'limit' => 100, 'used' => 50]]);
        app(BillingClient::class)->entitlements(7);
        $this->billing->company(7, ['ai_points' => ['type' => 'FLOW', 'limit' => 100, 'used' => 100]]);

        $r = $this->postJson('/api/v1/ai/sessions', ['intent_text' => '做一个设备点检系统'], $this->headers());

        $r->assertStatus(402);
        $this->assertEquals($this->billing->quotaBody('ai_points', 100, 100, 1), $r->json());
        $this->assertCount(1, $this->billing->calls('/reserve'));
    }

    public function test_reserve_key_is_per_run_and_retries_of_the_same_run_reuse_it(): void
    {
        $quota = app(QuotaService::class);
        // 同一次运行的重试（同一个 runKey）：同一个键、同一笔预留
        $a = $quota->admit(7, 0.0, 5.0, 'same-action', 42, UsageContext::SCENE_INSIGHT, 'run-1');
        $b = $quota->admit(7, 0.0, 5.0, 'same-action', 42, UsageContext::SCENE_INSIGHT, 'run-1');

        $keys = array_column(array_column($this->billing->calls('/reserve'), 'body'), 'idempotency_key');
        $this->assertSame(['ai-service:ai-gate:7:run-1', 'ai-service:ai-gate:7:run-1'], $keys);
        $this->assertCount(1, $this->billing->reservations);
        $this->assertNotNull($a['reservation_id']);
        $this->assertNull($b['reservation_id']);
        $this->assertSame([], $this->billing->released);

        // 真实用量冲完这笔预占：billing 那边的预留同时释放
        app(\App\Billing\QuotaReservations::class)->settle(7, 5);
        $this->assertSame(['r1'], $this->billing->released);

        // 同一个人隔一会儿再跑同一个动作：新的一次运行、新的键，billing 重新判额（不再拿到已释放的旧预留）
        $c = $quota->admit(7, 0.0, 5.0, 'same-action', 42, UsageContext::SCENE_INSIGHT);
        $keys = array_column(array_column($this->billing->calls('/reserve'), 'body'), 'idempotency_key');
        $this->assertCount(3, $keys);
        $this->assertNotSame('ai-service:ai-gate:7:run-1', $keys[2]);
        $this->assertNotNull($c['reservation_id']);
        $this->assertCount(2, $this->billing->reservations);
    }

    public function test_reserve_key_reused_after_release_gets_409_and_a_fresh_key(): void
    {
        $quota = app(QuotaService::class);
        $quota->admit(7, 0.0, 5.0, 'act', 42, UsageContext::SCENE_INSIGHT, 'run-x');
        app(\App\Billing\QuotaReservations::class)->settle(7, 5);
        $this->assertSame(['r1'], $this->billing->released);

        // 旧键再来（比如客户端重放了同一个请求号）：billing 409，客户端换新键重试一次，不崩、照常判额
        $r = $quota->admit(7, 0.0, 5.0, 'act', 42, UsageContext::SCENE_INSIGHT, 'run-x');
        $keys = array_column(array_column($this->billing->calls('/reserve'), 'body'), 'idempotency_key');
        $this->assertCount(3, $keys);
        $this->assertSame($keys[0], $keys[1]);
        $this->assertStringStartsWith('ai-service:ai-gate:7:run-x:', $keys[2]);
        $this->assertNotNull($r['reservation_id']);
        $this->assertSame('r2', $this->billing->reservations[$keys[2]]['id']);
    }

    public function test_concurrent_run_of_the_same_action_releases_its_extra_billing_reservation(): void
    {
        $quota = app(QuotaService::class);
        $quota->admit(7, 0.0, 5.0, 'act', 42, UsageContext::SCENE_INSIGHT, 'run-a');
        // 同一动作还有一笔在途：本地沿用旧的那笔，这次 billing 新开的预留当场释放
        $quota->admit(7, 0.0, 5.0, 'act', 42, UsageContext::SCENE_INSIGHT, 'run-b');
        $this->assertSame(['r2'], $this->billing->released);
    }

    public function test_reserve_lock_timeout_releases_the_billing_reservation(): void
    {
        // 别的进程拿着企业锁不放：退化为不预占，billing 那边刚开的预留当场释放（复核 P2-16）
        $lock = Cache::lock('ai_quota:reserve_lock:7', 30);
        $this->assertTrue($lock->get());
        try {
            $r = app(QuotaService::class)->admit(7, 0.0, 5.0, 'act', 42, UsageContext::SCENE_INSIGHT, 'run-l');
        } finally {
            $lock->release();
        }
        $this->assertNull($r['reservation_id']);
        $this->assertSame(['r1'], $this->billing->released);
    }

    public function test_per_company_429_does_not_trip_global_billing_down(): void
    {
        $this->billing->company(7, ['ai_points' => ['type' => 'FLOW', 'limit' => 100, 'used' => 0]]);
        \Illuminate\Support\Facades\Http::swap(new \Illuminate\Http\Client\Factory);
        \Illuminate\Support\Facades\Http::fake([
            '*/entitlements/8' => \Illuminate\Support\Facades\Http::response(['code' => 'TOO_MANY', 'message' => 'slow'], 429),
            '*' => fn ($request) => $this->billing->handle($request),
        ]);
        $client = app(BillingClient::class);
        $this->assertNull($client->entitlements(8));
        $this->assertNull(Cache::get('billing:down'));
        $this->assertNotNull($client->entitlements(7));

        \Illuminate\Support\Facades\Http::swap(new \Illuminate\Http\Client\Factory);
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response(['code' => 'INTERNAL'], 503)]);
        $this->assertNull($client->entitlements(9));
        $this->assertSame(1, Cache::get('billing:down'));
    }

    public function test_billing_unavailable_small_operations_pass_big_tasks_get_503(): void
    {
        $this->billing->down = true;
        $quota = app(QuotaService::class);

        $quota->admit(7, 0.0, null, 'ask', 42, UsageContext::SCENE_INSIGHT);

        try {
            $quota->admit(7, 20.0, null, 'gen', 42, UsageContext::SCENE_GENERATE);
            $this->fail('大任务在 billing 不可用时应当被拒');
        } catch (QuotaException $e) {
            $this->assertSame(503, $e->status);
            $this->assertSame('BILLING_UNAVAILABLE', $e->toResponse()['code']);
        }

        // HTTP 层同样：生成系统 503，问数类小操作放行（这里 404 = 闸门放过了，会话不存在）
        $this->postJson('/api/v1/ai/sessions', ['intent_text' => 'x'], $this->headers())
            ->assertStatus(503)->assertJsonPath('code', 'BILLING_UNAVAILABLE');
        $this->postJson('/api/v1/ai/insight/sessions/123456/chat', ['question' => 'x'], $this->headers())->assertStatus(404);
    }

    public function test_exempt_company_short_circuits_without_calling_billing(): void
    {
        $this->billing->company(1, ['ai_points' => ['type' => 'FLOW', 'limit' => 0, 'used' => 999]], ['f_ai_tools' => 0], ['exempt' => true, 'edition' => 'INTERNAL']);

        $summary = app(QuotaService::class)->admit(1, 20.0, null, 'gen', 42, UsageContext::SCENE_GENERATE);
        $this->assertTrue($summary['unlimited']);
        app(BillingClient::class)->feature(1, 'f_ai_tools');
        app(BillingClient::class)->check(1, 'max_cube_systems', 1, 999);

        $paths = array_unique(array_column($this->billing->requests, 'path'));
        $this->assertSame(['/entitlements'], array_values($paths));
    }

    public function test_feature_off_blocks_writes_with_billing_body_but_not_reads(): void
    {
        $this->billing->company(7, [], ['f_ai_tools' => 0]);

        $r = $this->postJson('/api/v1/ai/tools/draft', ['description' => 'x'], $this->headers());
        $r->assertStatus(403);
        $this->assertSame(['code' => 'FEATURE_NOT_IN_PLAN', 'message' => '功能没开', 'data' => ['feature' => 'f_ai_tools', 'name' => 'f_ai_tools', 'upgrade_to' => 'PRO']], $r->json());

        $this->getJson('/api/v1/ai/quota', $this->headers())->assertOk()->assertJsonPath('data.source', 'billing');
    }

    public function test_quota_summary_shape_is_stable_and_reads_billing(): void
    {
        $this->billing->company(7, ['ai_points' => ['type' => 'FLOW', 'limit' => 2000, 'used' => 500]]);

        $data = $this->getJson('/api/v1/ai/quota', $this->headers())->assertOk()->json('data');
        foreach (['company_id', 'period', 'limit', 'used', 'remaining', 'percent', 'unlimited', 'in_plan', 'enforced', 'warn', 'exhausted', 'resets_at', 'tokens_per_point', 'plan_id', 'scenes', 'months'] as $key) {
            $this->assertArrayHasKey($key, $data);
        }
        $this->assertSame(2000, $data['limit']);
        $this->assertEquals(500, $data['used']);
        $this->assertEquals(1500, $data['remaining']);
    }

    public function test_run_cap_stops_further_model_calls_in_the_same_task(): void
    {
        $this->billing->company(7, ['ai_run_max_points' => ['type' => 'CAP', 'limit' => 50, 'used' => 0]]);
        $ctx = UsageContext::current()->set(7, 42, UsageContext::SCENE_GENERATE);
        $ctx->admit();
        $guard = app(QuotaGuard::class);

        $ctx->addSpent(30);
        $guard->beforeModelCall();

        $ctx->addSpent(25);
        try {
            $guard->beforeModelCall();
            $this->fail('超过单次上限应当被拒');
        } catch (QuotaException $e) {
            $this->assertSame(402, $e->status);
            $this->assertSame('ai_run_max_points', $e->toResponse()['data']['meter']);
        }
    }

    public function test_concurrent_generation_slots_are_limited_and_released(): void
    {
        $this->billing->company(7, ['ai_concurrent_runs' => ['type' => 'RATE', 'limit' => 1, 'used' => 0]]);
        $ai = app(AiBilling::class);

        $this->assertTrue($ai->acquireRun(7, 11, 42));
        $this->assertTrue($ai->acquireRun(7, 11, 42));
        try {
            $ai->acquireRun(7, 12, 42);
            $this->fail('第二个会话应当撞上并发上限');
        } catch (BillingDenied $e) {
            $this->assertSame(409, $e->status);
            $this->assertSame('CONCURRENCY_LIMIT', $e->errorCode());
        }
        $this->assertSame(['ai-service:gen-session:11'], $this->billing->slots['7:ai_concurrent_runs']);
    }

    public function test_metered_commits_with_reservation_and_releases_on_failure(): void
    {
        $client = app(BillingClient::class);
        $this->billing->company(7, ['ai_vision_images' => ['type' => 'FLOW', 'limit' => 20, 'used' => 0]]);

        $this->assertSame('ok', $client->metered(7, 'ai_vision_images', 2, 'vision:a', fn () => 'ok'));
        $commit = $this->billing->commits['ai-service:vision:a'];
        $this->assertSame('r1', $commit['reservation_id']);

        try {
            $client->metered(7, 'ai_vision_images', 2, 'vision:b', fn () => throw new RuntimeException('model down'));
        } catch (RuntimeException) {
        }
        $this->assertSame(['r2'], $this->billing->released);
        $this->assertArrayNotHasKey('ai-service:vision:b', $this->billing->commits);

        // 不够：402 原样
        $this->billing->company(7, ['ocr_calls' => ['type' => 'FLOW', 'limit' => 0, 'used' => 0]]);
        try {
            $client->metered(7, 'ocr_calls', 1, 'ocr:x', fn () => 'never');
            $this->fail('OCR 额度为 0 应当被拒');
        } catch (BillingDenied $e) {
            $this->assertSame(402, $e->status);
            $this->assertEquals($this->billing->quotaBody('ocr_calls', 0, 0, 1), $e->body);
        }
    }

    public function test_publish_precheck_uses_system_count(): void
    {
        config(['atomic.mode' => 'remote']);
        $this->billing->company(7, ['max_cube_systems' => ['type' => 'STOCK', 'limit' => 1, 'used' => 1]]);

        $this->postJson('/api/v1/ai/sessions/123456/publish', [], $this->headers())
            ->assertStatus(402)->assertJsonPath('code', 'QUOTA_EXCEEDED')->assertJsonPath('data.meter', 'max_cube_systems');
    }

    public function test_disabled_switch_means_no_billing_calls(): void
    {
        config(['billing.enabled' => false]);
        $this->ledger(7, 2);
        app(QuotaService::class)->admit(7, 0.0, null, 'k', 42, UsageContext::SCENE_GENERATE);

        $this->assertSame([], $this->billing->requests);
    }
}
