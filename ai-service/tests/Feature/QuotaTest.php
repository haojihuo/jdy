<?php

namespace Tests\Feature;

use App\Billing\PlanLimitClient;
use App\Billing\QuotaException;
use App\Billing\QuotaService;
use App\Billing\UsageContext;
use App\Infrastructure\DeepSeek\ChatResult;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Infrastructure\DeepSeek\TokenUsage;
use App\Models\AiReport;
use App\Models\AiUsageLedger;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 套餐 AI 额度：记账（账本）→ 汇总（本月已用）→ 判额（PlanGate 403 / 409）→ 视图接口。
 * company-service 的 plan-quota-limits 用 Http::fake 扮演。
 */
class QuotaTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, array{limit:int, unlimited:bool}|null> company_id → 套餐额度；null = 接口 5xx */
    private array $plans = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'deepseek.quota.enforce' => true,
            'deepseek.quota.min_points.pipeline' => 20,
            'deepseek.quota.min_points.demo' => 5,
            'atomic.company_url' => 'http://company.stub',
            'atomic.internal_token' => 'test-internal-token',
        ]);

        Http::fake(function (ClientRequest $request) {
            $url = $request->url();
            if (str_contains($url, '/internal/plan-quota-limits')) {
                $companyId = (int) $request->header('X-Company-Id')[0];
                if (! array_key_exists($companyId, $this->plans) || $this->plans[$companyId] === null) {
                    return Http::response(['message' => 'rules unavailable'], 503);
                }
                $plan = $this->plans[$companyId];

                return Http::response([
                    'company_id' => $companyId,
                    'plan_id' => $plan['unlimited'] ? null : 10,
                    'limits' => ['ai_traffic_quota' => $plan['unlimited'] ? PHP_INT_MAX : $plan['limit']],
                    'unlimited' => $plan['unlimited'],
                ], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });
    }

    private function headers(int $company = 7, int $user = 42): array
    {
        return ['X-Company-Id' => (string) $company, 'X-User-Id' => (string) $user];
    }

    private function plan(int $company, int $limit, bool $unlimited = false): void
    {
        $this->plans[$company] = ['limit' => $limit, 'unlimited' => $unlimited];
        PlanLimitClient::forget($company);
    }

    private function spend(int $company, float $points, string $scene = 'insight'): void
    {
        AiUsageLedger::query()->create([
            'company_id' => $company,
            'user_id' => 42,
            'period' => QuotaService::period(now()),
            'scene' => $scene,
            'model' => 'deepseek-v4-flash',
            'total_tokens' => (int) ($points * 1000),
            'points' => $points,
            'created_at' => now(),
        ]);
        Cache::forget(QuotaService::usedCacheKey($company, QuotaService::period(now())));
    }

    // ---------- 记账 ----------

    public function test_client_results_are_recorded_against_the_usage_context(): void
    {
        UsageContext::current()->set(7, 42, UsageContext::SCENE_INSIGHT, 'insight_turn', 99);

        $client = $this->fakeClient([new Response(200, [], json_encode([
            'model' => 'deepseek-v4-flash',
            'choices' => [['message' => ['content' => '{"ok":true}'], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 900, 'completion_tokens' => 600, 'total_tokens' => 1500, 'prompt_cache_hit_tokens' => 100],
        ]))]);

        $client->chatJson([['role' => 'user', 'content' => 'hi']]);

        $row = AiUsageLedger::query()->sole();
        $this->assertSame(7, $row->company_id);
        $this->assertSame(42, $row->user_id);
        $this->assertSame('insight', $row->scene);
        $this->assertSame('insight_turn', $row->ref_type);
        $this->assertSame(99, $row->ref_id);
        $this->assertSame(1500, $row->total_tokens);
        $this->assertSame(100, $row->cache_hit_tokens);
        $this->assertSame(QuotaService::period(now()), $row->period);
        // 1,500 token 里 100 命中缓存按 0.25 计：1,400 + 25 = 1,425 token → 1.425 点
        $this->assertEqualsWithDelta(1.425, $row->points, 0.0001);

        $this->assertEqualsWithDelta(1.425, app(QuotaService::class)->used(7), 0.0001);
    }

    public function test_calls_without_company_context_are_not_recorded(): void
    {
        UsageContext::current()->clear();

        $client = $this->fakeClient([new Response(200, [], json_encode([
            'choices' => [['message' => ['content' => 'x'], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
        ]))]);
        $client->chat([['role' => 'user', 'content' => 'hi']]);

        $this->assertSame(0, AiUsageLedger::query()->count());
    }

    public function test_reasoner_calls_are_weighted(): void
    {
        config(['deepseek.quota.multipliers' => ['/reasoner/i' => 4.0]]);
        $this->app->forgetInstance(\App\Billing\Points::class);
        UsageContext::current()->set(7, 42, UsageContext::SCENE_GENERATE);

        app(\App\Billing\UsageRecorder::class)->record(new ChatResult(
            content: 'x',
            usage: new TokenUsage(500, 500, 1000),
            model: 'deepseek-reasoner',
        ));

        $row = AiUsageLedger::query()->sole();
        $this->assertEqualsWithDelta(4.0, $row->multiplier, 0.0001);
        $this->assertEqualsWithDelta(4.0, $row->points, 0.0001);
    }

    // ---------- 汇总与判额 ----------

    public function test_summary_reflects_plan_limit_and_month_usage(): void
    {
        $this->plan(7, 100);
        $this->spend(7, 30, 'generate');
        $this->spend(7, 55.5, 'insight');

        $summary = app(QuotaService::class)->summary(7, true);

        $this->assertSame(100, $summary['limit']);
        $this->assertEqualsWithDelta(85.5, $summary['used'], 0.001);
        $this->assertEqualsWithDelta(14.5, $summary['remaining'], 0.001);
        $this->assertSame(85, $summary['percent']);
        $this->assertTrue($summary['warn']);
        $this->assertFalse($summary['exhausted']);
        $this->assertTrue($summary['enforced']);
        $this->assertTrue($summary['in_plan']);
        $this->assertSame(now()->startOfMonth()->addMonth()->toDateString(), $summary['resets_at']);
        $this->assertSame(['insight' => 55.5, 'generate' => 30.0], $summary['scenes']);
    }

    public function test_unlimited_plan_and_platform_company_are_never_enforced(): void
    {
        $this->plan(1, 0, unlimited: true);
        $this->spend(1, 99999);

        $summary = app(QuotaService::class)->assertAvailable(1, 500);
        $this->assertTrue($summary['unlimited']);
        $this->assertFalse($summary['enforced']);
    }

    public function test_zero_quota_means_ai_not_in_plan(): void
    {
        $this->plan(8, 0);

        try {
            app(QuotaService::class)->assertAvailable(8);
            $this->fail('expected QuotaException');
        } catch (QuotaException $e) {
            $this->assertSame('AI_NOT_IN_PLAN', $e->errorCode);
            $this->assertSame(403, $e->status);
        }
    }

    public function test_exhausted_or_insufficient_balance_is_rejected(): void
    {
        $this->plan(7, 100);
        $this->spend(7, 95);

        // 还有 5 点：普通动作放行，起步要 20 点的流水线拒绝
        app(QuotaService::class)->assertAvailable(7);
        try {
            app(QuotaService::class)->assertAvailable(7, 20);
            $this->fail('expected QuotaException');
        } catch (QuotaException $e) {
            $this->assertSame('AI_QUOTA_EXCEEDED', $e->errorCode);
            $this->assertSame(409, $e->status);
            $this->assertStringContainsString('至少需要 20 点', $e->getMessage());
        }

        $this->spend(7, 5);
        try {
            app(QuotaService::class)->assertAvailable(7);
            $this->fail('expected QuotaException');
        } catch (QuotaException $e) {
            $this->assertSame('AI_QUOTA_EXCEEDED', $e->errorCode);
            $this->assertTrue($e->summary['exhausted']);
        }
    }

    public function test_plan_lookup_failure_fails_open(): void
    {
        $this->plans[9] = null;
        PlanLimitClient::forget(9);
        $this->spend(9, 1000);

        $summary = app(QuotaService::class)->assertAvailable(9, 50);
        $this->assertFalse($summary['enforced']);
        $this->assertFalse($summary['plan_available']);
    }

    public function test_usage_is_per_calendar_month(): void
    {
        $this->plan(7, 100);
        $lastMonth = now()->startOfMonth()->subMonth();
        AiUsageLedger::query()->create([
            'company_id' => 7, 'period' => $lastMonth->format('Y-m'), 'scene' => 'insight',
            'model' => 'x', 'total_tokens' => 90000, 'points' => 90, 'created_at' => $lastMonth,
        ]);
        $this->spend(7, 10);

        $summary = app(QuotaService::class)->summary(7);
        $this->assertEqualsWithDelta(10.0, $summary['used'], 0.001);
        $months = app(QuotaService::class)->months(7, 2);
        $this->assertCount(2, $months);
        $this->assertEqualsWithDelta(90.0, $months[0]['points'], 0.001);
    }

    // ---------- PlanGate ----------

    public function test_gate_blocks_costly_writes_but_never_reads_or_free_writes(): void
    {
        $this->plan(7, 100);
        $this->spend(7, 100);

        $this->getJson('/api/v1/ai/sessions', $this->headers())->assertOk();
        $this->getJson('/api/v1/ai/quota', $this->headers())->assertOk()->assertJsonPath('data.exhausted', true);

        $this->postJson('/api/v1/ai/sessions', ['intent_text' => '做一个设备点检系统'], $this->headers())
            ->assertStatus(409)
            ->assertJsonPath('code', 'AI_QUOTA_EXCEEDED')
            ->assertJsonPath('quota.limit', 100)
            ->assertJsonPath('quota.used', 100);

        // 不调模型的写操作不受额度影响（这里 404 是因为会话不存在，说明闸门放行了）
        $this->postJson('/api/v1/ai/sessions/123456/confirm', [], $this->headers())->assertStatus(404);
        $this->postJson('/api/v1/ai/insight/sessions/123456/turns/1/cancel', [], $this->headers())->assertStatus(404);
    }

    public function test_gate_returns_403_when_plan_has_no_ai(): void
    {
        $this->plan(8, 0);

        $this->postJson('/api/v1/ai/sessions', ['intent_text' => 'x'], $this->headers(8))
            ->assertStatus(403)
            ->assertJsonPath('code', 'AI_NOT_IN_PLAN');
        $this->postJson('/api/v1/ai/insight/sessions/1/chat/stream', ['question' => 'x'], $this->headers(8))
            ->assertStatus(403)
            ->assertJsonPath('code', 'AI_NOT_IN_PLAN');
        $this->getJson('/api/v1/ai/insight/sessions', $this->headers(8))->assertOk();
    }

    public function test_gate_requires_starting_balance_for_pipeline(): void
    {
        $this->plan(7, 100);
        $this->spend(7, 90);

        // 剩 10 点：开会话可以，拉流水线（要 20 点）不行
        $this->postJson('/api/v1/ai/sessions/123456/pipeline/start', [], $this->headers())
            ->assertStatus(409)
            ->assertJsonPath('code', 'AI_QUOTA_EXCEEDED');
        $this->postJson('/api/v1/ai/sessions/123456/modify', ['instruction' => 'x'], $this->headers())
            ->assertStatus(404);
    }

    public function test_gate_is_a_noop_when_enforcement_is_off(): void
    {
        config(['deepseek.quota.enforce' => false]);
        $this->plan(8, 0);

        $this->postJson('/api/v1/ai/sessions/123456/confirm', [], $this->headers(8))->assertStatus(404);
        $this->getJson('/api/v1/ai/quota', $this->headers(8))->assertOk()->assertJsonPath('data.enforced', false);
    }

    // ---------- 视图接口 ----------

    public function test_quota_endpoints(): void
    {
        $this->plan(7, 200);
        $this->spend(7, 12.5, 'insight');
        $this->spend(7, 7.5, 'report');

        $this->getJson('/api/v1/ai/quota', $this->headers())
            ->assertOk()
            ->assertJsonPath('data.limit', 200)
            ->assertJsonPath('data.used', 20)
            ->assertJsonPath('data.remaining', 180)
            ->assertJsonPath('data.percent', 10)
            ->assertJsonPath('data.scenes.insight', 12.5)
            ->assertJsonPath('data.scene_labels.insight', 'AI 问数')
            ->assertJsonCount(1, 'data.months');

        $this->getJson('/api/v1/ai/quota')->assertStatus(401);

        // phpunit 默认关 ACL；这里打开，确认内部接口只认内部令牌
        config(['atomic.acl_enabled' => true]);
        $this->getJson('/api/v1/ai/internal/usage', ['X-Company-Id' => '7'])->assertStatus(403);
        $this->getJson('/api/v1/ai/internal/usage', ['X-Company-Id' => '7', 'X-Ai-Internal-Token' => 'test-internal-token'])
            ->assertOk()
            ->assertJsonPath('data.used', 20)
            ->assertJsonPath('data.limit', 200);
    }

    /** 用量明细：只看自己企业、倒序分页、按月 / 场景过滤、带关联对象标题 */
    public function test_quota_ledger_lists_company_usage_with_titles(): void
    {
        $this->plan(7, 200);
        $report = AiReport::query()->create([
            'company_id' => 7, 'user_id' => 42, 'system_app_id' => 1, 'title' => '十月点检月报', 'prompt' => '出一份十月点检月报', 'status' => 'done',
        ]);
        $this->spend(7, 12.5, 'insight');
        AiUsageLedger::query()->create([
            'company_id' => 7, 'user_id' => 42, 'period' => QuotaService::period(now()), 'scene' => 'report',
            'ref_type' => 'report', 'ref_id' => $report->id, 'model' => 'deepseek-v4-pro', 'total_tokens' => 15000, 'multiplier' => 2, 'points' => 30, 'created_at' => now(),
        ]);
        AiUsageLedger::query()->create([
            'company_id' => 7, 'user_id' => 42, 'period' => '2026-01', 'scene' => 'chat',
            'model' => 'deepseek-v4-flash', 'total_tokens' => 1000, 'points' => 1, 'created_at' => now()->subYear(),
        ]);
        $this->spend(8, 99, 'insight');

        $r = $this->getJson('/api/v1/ai/quota/ledger', $this->headers())->assertOk();
        $this->assertSame(3, $r->json('meta.total'));
        $this->assertSame('report', $r->json('data.0.scene'));
        $this->assertSame('问数报告', $r->json('data.0.scene_label'));
        $this->assertSame('十月点检月报', $r->json('data.0.title'));
        $this->assertSame(30.0, (float) $r->json('data.0.points'));
        $this->assertNull($r->json('data.1.title'));
        $this->assertSame(1000, $r->json('meta.tokens_per_point'));

        $this->getJson('/api/v1/ai/quota/ledger?period='.QuotaService::period(now()), $this->headers())->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson('/api/v1/ai/quota/ledger?scene=chat', $this->headers())->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/ai/quota/ledger?per_page=1&page=2', $this->headers())->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('meta.last_page', 3)->assertJsonPath('data.0.scene', 'insight');
        $this->getJson('/api/v1/ai/quota/ledger?period=2026/11', $this->headers())->assertStatus(422);
        $this->getJson('/api/v1/ai/quota/ledger')->assertStatus(401);
    }

    /** 写死系统（hardsys）经内部接口把模型调用记进同一本账：按同一套点数规则算，立即影响企业余额与分场景 */
    public function test_internal_usage_record_from_hardsys(): void
    {
        $this->plan(7, 100);
        config(['atomic.acl_enabled' => true]);
        $body = ['company_id' => 7, 'user_id' => 3, 'scene' => 'hardsys_proto', 'ref_type' => 'hs_system', 'ref_id' => 2,
            'model' => 'glm-5.3', 'prompt_tokens' => 30000, 'completion_tokens' => 10000];

        $this->postJson('/api/v1/ai/internal/usage', $body, ['X-Company-Id' => '7'])->assertStatus(403);
        $r = $this->postJson('/api/v1/ai/internal/usage', $body, ['X-Ai-Internal-Token' => 'test-internal-token'])->assertCreated();
        // 40,000 token × 思考模型系数 2 / 1,000 = 80 点
        $this->assertEqualsWithDelta(80.0, $r->json('data.points'), 0.001);
        $this->assertEqualsWithDelta(2.0, $r->json('data.multiplier'), 0.001);
        $row = AiUsageLedger::query()->firstOrFail();
        $this->assertSame(7, $row->company_id);
        $this->assertSame('hardsys_proto', $row->scene);
        $this->assertSame('hs_system', $row->ref_type);
        $this->assertSame(2, $row->ref_id);
        // flash 系按 1 计；坏场景名 422；零 token 不记
        $this->postJson('/api/v1/ai/internal/usage', ['model' => 'glm-5.3-flash', 'prompt_tokens' => 1000, 'completion_tokens' => 1000] + $body, ['X-Ai-Internal-Token' => 'test-internal-token'])
            ->assertCreated()->assertJsonPath('data.points', 2)->assertJsonPath('data.multiplier', 1);
        $this->postJson('/api/v1/ai/internal/usage', ['scene' => 'nope'] + $body, ['X-Ai-Internal-Token' => 'test-internal-token'])->assertStatus(422);
        $this->postJson('/api/v1/ai/internal/usage', ['prompt_tokens' => 0, 'completion_tokens' => 0] + $body, ['X-Ai-Internal-Token' => 'test-internal-token'])
            ->assertOk()->assertJsonPath('data.recorded', false);
        $this->assertSame(2, AiUsageLedger::query()->count());

        // 余额立刻反映：100 - 82 = 18，分场景里出现写死系统
        $this->getJson('/api/v1/ai/internal/usage', ['X-Company-Id' => '7', 'X-Ai-Internal-Token' => 'test-internal-token'])
            ->assertOk()->assertJsonPath('data.used', 82)->assertJsonPath('data.remaining', 18)
            ->assertJsonPath('data.scene_labels.hardsys_proto', '写死系统·原型');
        config(['atomic.acl_enabled' => false]);
        $this->getJson('/api/v1/ai/quota', $this->headers())->assertOk()->assertJsonPath('data.scenes.hardsys_proto', 82);
    }

    // ---------- helpers ----------

    /** @param  list<Response>  $responses */
    private function fakeClient(array $responses): DeepSeekClient
    {
        $client = new DeepSeekClient([
            'provider' => 'deepseek', 'label' => 'DeepSeek', 'api_key' => 'k', 'base_url' => 'https://api.deepseek.com', 'api_prefix' => 'v1',
            'model' => 'deepseek-v4-flash', 'reasoner_model' => 'deepseek-reasoner', 'agent_model' => 'deepseek-v4-flash',
            'agent_fallback_model' => 'deepseek-reasoner', 'agent_thinking' => true, 'agent_reasoning_effort' => 'high', 'agent_max_tokens' => 2048,
            'timeout' => 5, 'connect_timeout' => 2, 'first_token_timeout' => 30, 'request_time_limit' => 60, 'max_tokens' => 1024,
            'temperature' => 0.2, 'max_attempts' => 1, 'max_repair_rounds' => 0, 'fields_concurrency' => 2, 'session_token_budget' => 0,
        ], HandlerStack::create(new MockHandler($responses)));
        $client->onUsage(fn (ChatResult $r) => app(\App\Billing\UsageRecorder::class)->record($r));

        return $client;
    }
}
