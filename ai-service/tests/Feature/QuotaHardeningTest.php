<?php

namespace Tests\Feature;

use App\Billing\PlanLimitClient;
use App\Billing\QuotaException;
use App\Billing\QuotaGuard;
use App\Billing\QuotaReservations;
use App\Billing\QuotaService;
use App\Billing\UsageContext;
use App\Billing\UsageRecorder;
use App\Infrastructure\DeepSeek\ChatResult;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Models\AiUsageLedger;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 审计 Z-045 / Z-118：额度门禁补漏（草稿 / 改写 / 批量 / 带演示数据的发布）、执行层兜底、
 * 预占（并发不再一起穿过「还有余额」）、频率限流。
 */
class QuotaHardeningTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, int> company → 额度 */
    private array $plans = [];

    /** 套餐接口是否在报错 */
    private bool $planDown = false;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'deepseek.quota.enforce' => true,
            'deepseek.quota.min_points.pipeline' => 20,
            'deepseek.quota.min_points.tool' => 1,
            'deepseek.quota.min_points.demo' => 5,
            'atomic.company_url' => 'http://company.stub',
        ]);

        Http::fake(function (ClientRequest $request) {
            if (str_contains($request->url(), '/internal/plan-quota-limits')) {
                if ($this->planDown) {
                    return Http::response(['code' => 'INTERNAL_TOKEN_REQUIRED'], 401);
                }
                $companyId = (int) $request->header('X-Company-Id')[0];

                return Http::response(['plan_id' => 10, 'limits' => ['ai_traffic_quota' => $this->plans[$companyId] ?? 0], 'unlimited' => false], 200);
            }

            return Http::response(['message' => 'unexpected '.$request->url()], 500);
        });
    }

    /** @return array<string, string> */
    private function headers(int $company = 7, int $user = 42): array
    {
        return ['X-Company-Id' => (string) $company, 'X-User-Id' => (string) $user];
    }

    private function plan(int $company, int $limit): void
    {
        $this->plans[$company] = $limit;
        PlanLimitClient::forget($company);
    }

    private function spend(int $company, float $points): void
    {
        AiUsageLedger::query()->create([
            'company_id' => $company, 'user_id' => 42, 'period' => QuotaService::period(now()), 'scene' => 'tool',
            'model' => 'deepseek-v4-flash', 'prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => (int) ($points * 1000),
            'cache_hit_tokens' => 0, 'multiplier' => 1, 'points' => $points, 'created_at' => now(),
        ]);
        \Illuminate\Support\Facades\Cache::forget(QuotaService::usedCacheKey($company, QuotaService::period(now())));
    }

    private function fakeClient(int $responses = 1): DeepSeekClient
    {
        $body = json_encode([
            'model' => 'deepseek-v4-flash',
            'choices' => [['message' => ['content' => '{"ok":true}'], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 1000, 'total_tokens' => 2000],
        ]);
        $client = new DeepSeekClient([
            'provider' => 'deepseek', 'label' => 'DeepSeek', 'api_key' => 'k', 'base_url' => 'https://api.deepseek.com', 'api_prefix' => 'v1',
            'model' => 'deepseek-v4-flash', 'reasoner_model' => 'deepseek-reasoner', 'agent_model' => 'deepseek-v4-flash',
            'agent_fallback_model' => 'deepseek-reasoner', 'agent_thinking' => true, 'agent_reasoning_effort' => 'high', 'agent_max_tokens' => 2048,
            'timeout' => 5, 'connect_timeout' => 2, 'first_token_timeout' => 30, 'request_time_limit' => 60, 'max_tokens' => 1024,
            'temperature' => 0.2, 'max_attempts' => 1, 'max_repair_rounds' => 0, 'fields_concurrency' => 2, 'session_token_budget' => 0,
        ], HandlerStack::create(new MockHandler(array_fill(0, $responses, new Response(200, [], $body)))));
        $client->onUsage(fn (ChatResult $r) => app(UsageRecorder::class)->record($r));
        $client->beforeCall(fn () => app(QuotaGuard::class)->beforeModelCall());

        return $client;
    }

    // ---------- 门禁清单补漏 ----------

    public function test_draft_refine_batch_and_demo_publish_are_gated(): void
    {
        $this->plan(7, 100);
        $this->spend(7, 100);

        foreach ([
            ['/api/v1/ai/tools/draft', ['goal' => '识别发票']],
            ['/api/v1/ai/tools/5/refine', ['instruction' => 'x']],
            ['/api/v1/ai/tools/5/batch', ['rows' => []]],
            ['/api/v1/ai/tools/5/run', ['inputs' => []]],
            ['/api/v1/ai/tools/5/test', ['inputs' => []]],
            ['/api/v1/ai/sessions/123456/publish', ['demo_data' => true]],
        ] as [$path, $body]) {
            $this->postJson($path, $body, $this->headers())
                ->assertStatus(409)
                ->assertJsonPath('code', 'AI_QUOTA_EXCEEDED');
        }

        // 发布本身不花钱：额度用完也必须能发布已经生成好的系统（这里 4xx 来自控制器，不是额度）
        $plain = $this->postJson('/api/v1/ai/sessions/123456/publish', [], $this->headers());
        $this->assertNotSame('AI_QUOTA_EXCEEDED', $plain->json('code'));
        // 估算、取消、反馈不调模型
        $this->assertNotSame('AI_QUOTA_EXCEEDED', $this->postJson('/api/v1/ai/tools/5/batch/estimate', [], $this->headers())->json('code'));
        $this->assertNotSame('AI_QUOTA_EXCEEDED', $this->postJson('/api/v1/ai/tools/batches/5/cancel', [], $this->headers())->json('code'));
    }

    // ---------- 执行层兜底 ----------

    public function test_model_client_refuses_to_call_when_quota_is_exhausted(): void
    {
        $this->plan(7, 100);
        $this->spend(7, 100);
        UsageContext::current()->set(7, 42, UsageContext::SCENE_TOOL);

        try {
            $this->fakeClient()->chatJson([['role' => 'user', 'content' => 'hi']]);
            $this->fail('额度用完后不该再调模型');
        } catch (QuotaException $e) {
            $this->assertSame('AI_QUOTA_EXCEEDED', $e->errorCode);
        }
        // 没有新账：模型根本没被调到
        $this->assertSame(1, AiUsageLedger::query()->count());
    }

    public function test_model_client_checks_once_per_action_and_does_not_interrupt_midway(): void
    {
        $this->plan(7, 3);
        UsageContext::current()->set(7, 42, UsageContext::SCENE_GENERATE);
        $client = $this->fakeClient(3);

        // 每次 2 点、额度 3 点：第一次调用时还有余额 → 放行；之后同一动作内不再判（进行中不中断）
        $client->chatJson([['role' => 'user', 'content' => '1']]);
        $client->chatJson([['role' => 'user', 'content' => '2']]);
        $this->assertSame(2, AiUsageLedger::query()->count());

        // 换一个动作（队列任务开跑前会 clear + set）就重新判
        UsageContext::current()->clear();
        UsageContext::current()->set(7, 42, UsageContext::SCENE_GENERATE);
        $this->expectException(QuotaException::class);
        $client->chatJson([['role' => 'user', 'content' => '3']]);
    }

    public function test_calls_without_company_or_with_enforcement_off_are_not_checked(): void
    {
        $this->plan(7, 0);

        UsageContext::current()->clear();
        $this->fakeClient()->chatJson([['role' => 'user', 'content' => 'cli']]);

        config(['deepseek.quota.enforce' => false]);
        UsageContext::current()->set(7, 42, UsageContext::SCENE_TOOL);
        $this->fakeClient()->chatJson([['role' => 'user', 'content' => 'off']]);

        $this->assertSame(1, AiUsageLedger::query()->count());
    }

    // ---------- 预占 ----------

    public function test_concurrent_actions_see_each_others_reservations(): void
    {
        $this->plan(7, 100);
        $this->spend(7, 55);
        $quota = app(QuotaService::class);

        // 剩 45 点，流水线起步 20 点：前两个放行（各预占 20），第三个只剩 5 点可用 → 拒绝
        $quota->admit(7, 20, null, 'pipeline:1');
        $quota->admit(7, 20, null, 'pipeline:2');
        $this->assertEqualsWithDelta(40.0, app(QuotaReservations::class)->total(7), 0.001);

        try {
            $quota->admit(7, 20, null, 'pipeline:3');
            $this->fail('第三条流水线应该被预占挡住');
        } catch (QuotaException $e) {
            $this->assertSame('AI_QUOTA_EXCEEDED', $e->errorCode);
        }

        // 同一个动作重复提交不叠加
        $quota->admit(7, 20, null, 'pipeline:1');
        $this->assertEqualsWithDelta(40.0, app(QuotaReservations::class)->total(7), 0.001);

        // 别的企业互不影响
        $this->plan(8, 100);
        $quota->admit(8, 20, null, 'pipeline:1');
    }

    public function test_real_usage_settles_reservations_and_expiry_heals(): void
    {
        $this->plan(7, 100);
        $quota = app(QuotaService::class);
        $reservations = app(QuotaReservations::class);

        $quota->admit(7, 20, null, 'a');
        UsageContext::current()->set(7, 42, UsageContext::SCENE_GENERATE);
        $this->fakeClient()->chatJson([['role' => 'user', 'content' => 'x']]);   // 记 2 点
        $this->assertEqualsWithDelta(18.0, $reservations->total(7), 0.001);

        // 已用 + 预占 始终不重复计：2 + 18 = 20
        $this->assertEqualsWithDelta(2.0, $quota->used(7), 0.001);

        // 没花掉的预占到期自动回收
        $this->travel((int) config('deepseek.quota.reserve.ttl_seconds') + 5)->seconds();
        $this->assertEqualsWithDelta(0.0, $reservations->total(7), 0.001);
    }

    public function test_small_remaining_balance_still_admits_zero_need_actions(): void
    {
        $this->plan(7, 100);
        $this->spend(7, 99.5);

        // need=0 的语义是「只要还有余额」：剩 0.5 点也放行，预占不超过剩余
        app(QuotaService::class)->admit(7, 0.0, null, 'chat');
        $this->assertEqualsWithDelta(0.5, app(QuotaReservations::class)->total(7), 0.001);

        // 第二个并发动作就没有空余了
        $this->expectException(QuotaException::class);
        app(QuotaService::class)->admit(7, 0.0, null, 'chat-2');
    }

    public function test_gate_reserves_through_http_only_for_real_targets_and_releases_on_failure(): void
    {
        $this->plan(7, 100);
        $this->spend(7, 70);
        $reservations = app(QuotaReservations::class);

        // 会话不存在：照常判额（404 来自控制器），但不留预占
        $this->postJson('/api/v1/ai/sessions/111/pipeline/start', [], $this->headers())->assertStatus(404);
        $this->assertEqualsWithDelta(0.0, $reservations->total(7), 0.001);

        // 会话存在但请求没成（老向导会话不能走流水线 → 4xx）：预占立刻还回去
        $wizard = app(\App\Domain\Generation\SessionService::class)->create(7, 42, '做一套设备点检系统', \App\Domain\Generation\SessionMode::Wizard);
        $failed = $this->postJson('/api/v1/ai/sessions/'.$wizard->id.'/pipeline/start', [], $this->headers());
        $this->assertGreaterThanOrEqual(400, $failed->status());
        $this->assertEqualsWithDelta(0.0, $reservations->total(7), 0.001);

        // 额度本身不够时仍然 409（不存在的对象也一样，不能靠乱填 id 绕过判额）
        $this->spend(7, 20);
        $this->postJson('/api/v1/ai/sessions/111/pipeline/start', [], $this->headers())
            ->assertStatus(409)->assertJsonPath('code', 'AI_QUOTA_EXCEEDED');
    }

    // ---------- 复核 R2-09：不花钱的请求不能把企业额度占满 ----------

    public function test_running_nonexistent_tools_cannot_starve_the_company(): void
    {
        // 复核员的复现：额度 10 点，用户 77 对 10 个不存在的小工具逐个点运行
        $this->plan(1, 10);
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/v1/ai/tools/'.(900000 + $i).'/run', [], $this->headers(1, 77))->assertStatus(404);
        }

        $this->assertEqualsWithDelta(0.0, app(QuotaReservations::class)->total(1), 0.001);
        // 受害者不再被 409（这里 404 是因为小工具 1 也不存在，重点是额度闸门放行了）
        $victim = $this->postJson('/api/v1/ai/tools/1/run', [], $this->headers(1, 5));
        $this->assertNotSame(409, $victim->status());
        $this->assertNotSame('AI_QUOTA_EXCEEDED', $victim->json('code'));
        $this->assertSame(0, AiUsageLedger::query()->count());
    }

    public function test_one_user_can_hold_only_a_few_reservations(): void
    {
        config(['deepseek.quota.reserve.max_per_user' => 3]);
        $this->plan(7, 1000);
        $quota = app(QuotaService::class);

        // 同一个人换着对象占：最多留 3 笔，再多就挤掉他自己最早的
        for ($i = 0; $i < 10; $i++) {
            $quota->admit(7, 20, null, 'pipeline:'.$i, 42);
        }
        $this->assertEqualsWithDelta(60.0, app(QuotaReservations::class)->total(7), 0.001);

        // 别人的预占不受他影响，也不会被他挤掉
        $quota->admit(7, 20, null, 'pipeline:x', 43);
        $quota->admit(7, 20, null, 'pipeline:y', 42);
        $this->assertEqualsWithDelta(80.0, app(QuotaReservations::class)->total(7), 0.001);
    }

    public function test_release_removes_only_that_reservation(): void
    {
        $this->plan(7, 100);
        $quota = app(QuotaService::class);
        $reservations = app(QuotaReservations::class);

        $a = $quota->admit(7, 20, null, 'a', 42)['reservation_id'];
        $quota->admit(7, 5, null, 'b', 43);
        $this->assertNotNull($a);
        $reservations->release(7, $a);
        $this->assertEqualsWithDelta(5.0, $reservations->total(7), 0.001);
        $reservations->release(7, 'missing');
        $reservations->release(7, null);
        $this->assertEqualsWithDelta(5.0, $reservations->total(7), 0.001);
    }

    public function test_failed_repeat_does_not_drop_the_in_flight_reservation(): void
    {
        // 复核 R5-04：请求 A 已受理、预占留着；同一人对同一对象再点一次（B），B 失败时不能把 A 的那笔一起撤掉
        $this->plan(7, 100);
        $quota = app(QuotaService::class);
        $reservations = app(QuotaReservations::class);

        $a = $quota->admit(7, 20, null, 'same-action', 42)['reservation_id'];
        $b = $quota->admit(7, 20, null, 'same-action', 42)['reservation_id'];
        $this->assertNotNull($a);
        $this->assertNull($b, '同一动作已有在途预占时不再放新的');
        $this->assertEqualsWithDelta(20.0, $reservations->total(7), 0.001);

        // B 失败 → 出口按 B 的 id 撤（null，什么都不撤）；A 的预占还在
        $reservations->release(7, $b);
        $this->assertEqualsWithDelta(20.0, $reservations->total(7), 0.001);

        // A 自己失败才撤 A 的
        $reservations->release(7, $a);
        $this->assertEqualsWithDelta(0.0, $reservations->total(7), 0.001);
    }

    public function test_failed_repeat_through_http_keeps_the_first_reservation(): void
    {
        $this->plan(7, 100);
        $reservations = app(QuotaReservations::class);
        $wizard = app(\App\Domain\Generation\SessionService::class)->create(7, 42, '做一套设备点检系统', \App\Domain\Generation\SessionMode::Wizard);
        $url = '/api/v1/ai/sessions/'.$wizard->id.'/pipeline/start';

        // 模拟「上一次请求已受理」：同一个人、同一方法、同一路径的在途预占
        $key = sha1('42|POST|'.ltrim($url, '/'));
        $this->assertNotNull(app(QuotaService::class)->admit(7, 20, null, $key, 42)['reservation_id']);

        // 再点一次，这次失败（老向导会话不能走流水线）
        $this->assertGreaterThanOrEqual(400, $this->postJson($url, [], $this->headers())->status());
        $this->assertEqualsWithDelta(20.0, $reservations->total(7), 0.001, '在途的那笔不该被这次失败的请求撤掉');
    }

    // ---------- 复核 R2-16：套餐接口查不到时不再静默变成不限量 ----------

    public function test_plan_lookup_failure_falls_back_to_the_last_known_limit(): void
    {
        $this->plan(7, 100);
        $this->spend(7, 100);
        $quota = app(QuotaService::class);
        $this->assertTrue($quota->summary(7)['exhausted']);

        // 套餐接口开始报错（比如对端打开了口令强制而口令对不上），短缓存也过期了
        $this->planDown = true;
        PlanLimitClient::forget(7);
        $this->assertTrue($quota->summary(7)['enforced'], '应当沿用上次查到的额度，而不是按不限量放行');
        $this->expectException(QuotaException::class);
        $quota->assertAvailable(7);
    }

    public function test_company_never_seen_before_still_fails_open(): void
    {
        $this->planDown = true;
        $summary = app(QuotaService::class)->summary(99);
        $this->assertFalse($summary['enforced']);
        app(QuotaService::class)->assertAvailable(99);
    }

    // ---------- 频率限流 ----------

    public function test_costly_writes_are_rate_limited_per_user_and_reads_are_not(): void
    {
        config(['deepseek.quota.enforce' => false, 'deepseek.quota.rate.per_user_per_minute' => 3, 'deepseek.quota.rate.per_company_per_minute' => 0]);

        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/v1/ai/sessions/123456/modify', ['instruction' => 'x'], $this->headers())->assertStatus(404);
        }
        $this->postJson('/api/v1/ai/sessions/123456/modify', ['instruction' => 'x'], $this->headers())
            ->assertStatus(429)
            ->assertJsonPath('code', 'AI_RATE_LIMITED')
            ->assertHeader('Retry-After');

        // 别的用户、只读接口、不花钱的写操作不受影响
        $this->postJson('/api/v1/ai/sessions/123456/modify', ['instruction' => 'x'], $this->headers(7, 43))->assertStatus(404);
        $this->getJson('/api/v1/ai/sessions', $this->headers())->assertOk();
        $this->postJson('/api/v1/ai/sessions/123456/confirm', [], $this->headers())->assertStatus(404);
    }

    public function test_costly_writes_are_rate_limited_per_company(): void
    {
        config(['deepseek.quota.enforce' => false, 'deepseek.quota.rate.per_user_per_minute' => 0, 'deepseek.quota.rate.per_company_per_minute' => 2]);

        $this->postJson('/api/v1/ai/sessions/1/modify', [], $this->headers(7, 1))->assertStatus(404);
        $this->postJson('/api/v1/ai/sessions/1/modify', [], $this->headers(7, 2))->assertStatus(404);
        $this->postJson('/api/v1/ai/sessions/1/modify', [], $this->headers(7, 3))->assertStatus(429);
        $this->postJson('/api/v1/ai/sessions/1/modify', [], $this->headers(8, 3))->assertStatus(404);
    }
}
