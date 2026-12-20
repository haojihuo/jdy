<?php

namespace Tests\Feature\Pm;

use App\Billing\QuotaClient;
use App\Billing\Scenes;
use App\Models\HsModelCall;
use App\Models\HsPmSession;
use App\Models\HsSystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * 企业 AI 额度：模型调用记进 ai-service 账本（同一本账）、动作开始前判额（403 / 409 与 ai-service 同形）、用量页有点数。
 */
class BillingTest extends TestCase
{
    use RefreshDatabase;

    private FakeWorld $world;

    protected function setUp(): void
    {
        parent::setUp();
        config(['queue.default' => 'sync']);
        $this->world = FakeWorld::install();
    }

    /** @return array<string, string> */
    private function ctx(int $userId = 1): array
    {
        return ['X-Company-Id' => '7', 'X-User-Id' => (string) $userId, 'X-User-Name' => rawurlencode('超管')];
    }

    private function system(): HsSystem
    {
        return HsSystem::query()->create(['company_id' => 7, 'slug' => 'safety', 'name' => '安全管理系统', 'status' => 'draft', 'visibility' => ['all' => true], 'manifest' => []]);
    }

    public function test_every_model_call_is_reported_to_the_shared_ledger(): void
    {
        $sys = $this->system();
        $this->postJson("/api/v1/hardsys/systems/{$sys->id}/pm/start", ['brief' => '我要一个安全管理系统，按 GB/T 33000 做'], $this->ctx(1))->assertCreated();

        $calls = HsModelCall::query()->where('status', 'ok')->get();
        $this->assertGreaterThan(3, $calls->count());
        $this->assertSame($calls->count(), count($this->world->usagePosts), '每次成功调用回报一次');
        $post = $this->world->usagePosts[0];
        $this->assertSame('test-ai-internal', $post['_token']);
        $this->assertSame(7, $post['company_id']);
        $this->assertSame(1, $post['user_id'], '算到发起会话的人头上');
        $this->assertSame('hs_system', $post['ref_type']);
        $this->assertSame($sys->id, $post['ref_id']);
        $this->assertContains($post['scene'], array_keys(Scenes::LABELS));
        $this->assertArrayNotHasKey('reasoning_tokens', $post, 'completion 已含思考 token，不另报');
        $scenes = collect($this->world->usagePosts)->pluck('scene')->unique()->values()->all();
        $this->assertContains(Scenes::RESEARCH, $scenes);
        $this->assertContains(Scenes::PM, $scenes);
        // 回写：company_id / points / billed_at
        foreach ($calls as $c) {
            $this->assertSame(7, $c->company_id);
            $this->assertNotNull($c->billed_at);
            $this->assertEqualsWithDelta(($c->prompt_tokens + $c->completion_tokens) / 1000, $c->points, 0.001);
        }
        // 评测 / 无企业上下文的调用不回报
        $this->assertSame(0, HsModelCall::query()->whereNull('company_id')->count());
    }

    public function test_usage_page_shows_points_and_company_quota(): void
    {
        $sys = $this->system();
        $base = "/api/v1/hardsys/systems/{$sys->id}";
        $this->postJson("{$base}/pm/start", ['brief' => '我要一个安全管理系统，按 GB/T 33000 做'], $this->ctx())->assertCreated();
        $this->world->quota = ['limit' => 500, 'used' => 120.5, 'remaining' => 379.5, 'unlimited' => false, 'enforced' => true, 'exhausted' => false, 'in_plan' => true, 'percent' => 24, 'resets_at_label' => '12 月 1 日'];
        Cache::flush();

        $u = $this->getJson("{$base}/pm/usage", $this->ctx())->assertOk()->json();
        $this->assertGreaterThan(0, $u['total']['points']);
        $this->assertEqualsWithDelta(array_sum(array_column($u['by_stage'], 'points')), $u['total']['points'], 0.01);
        $this->assertArrayHasKey(Scenes::RESEARCH, $u['by_scene']);
        $this->assertSame('联网研究', $u['scene_labels'][Scenes::RESEARCH]);
        $this->assertEqualsWithDelta($u['total']['points'], $u['system']['points'], 0.01, '只有这一个会话时系统累计 = 会话');
        $this->assertSame(0, $u['system']['unbilled']);
        $this->assertSame(500, $u['quota']['limit']);
        $this->assertEqualsWithDelta(379.5, $u['quota']['remaining'], 0.001);
    }

    public function test_gate_rejects_when_plan_has_no_ai_or_balance_too_low(): void
    {
        $sys = $this->system();
        $base = "/api/v1/hardsys/systems/{$sys->id}";
        $enforced = ['limit' => 300, 'used' => 0, 'remaining' => 300, 'unlimited' => false, 'enforced' => true, 'exhausted' => false, 'in_plan' => true, 'percent' => 0, 'resets_at_label' => '12 月 1 日'];

        // 额度 0 → 403
        $this->world->quota = ['limit' => 0, 'remaining' => 0, 'enforced' => true, 'in_plan' => false, 'unlimited' => false] + $enforced;
        $this->postJson("{$base}/pm/start", ['brief' => '我要一个安全管理系统'], $this->ctx())->assertStatus(403)->assertJsonPath('code', 'AI_NOT_IN_PLAN')->assertJsonPath('quota.limit', 0);
        $this->assertSame(0, HsPmSession::query()->count());

        // 剩 30 点 < pm 起步 50 → 409，错误体带 quota；GET 不受影响
        Cache::flush();
        $this->world->quota = ['remaining' => 30, 'used' => 270, 'percent' => 90] + $enforced;
        $r = $this->postJson("{$base}/pm/start", ['brief' => '我要一个安全管理系统'], $this->ctx())->assertStatus(409)->assertJsonPath('code', 'AI_QUOTA_EXCEEDED');
        $this->assertStringContainsString('剩余 30 点', $r->json('message'));
        $this->assertStringContainsString('产品经理', $r->json('message'));
        $this->assertStringContainsString('50 点', $r->json('message'));
        $this->assertEqualsWithDelta(30.0, $r->json('quota.remaining'), 0.001);
        $this->getJson("{$base}/pm", $this->ctx())->assertOk();

        // 剩 60 点 ≥ 50 → 放行并真跑
        Cache::flush();
        $this->world->quota = ['remaining' => 60, 'used' => 240, 'percent' => 80] + $enforced;
        $this->postJson("{$base}/pm/start", ['brief' => '我要一个安全管理系统，按 GB/T 33000 做'], $this->ctx())->assertCreated();
        $this->assertSame(1, HsPmSession::query()->count());

        // 用完 → 继续对话也 409（起步要求 0，但余额为 0）
        Cache::flush();
        $this->world->quota = ['remaining' => 0, 'used' => 300, 'percent' => 100, 'exhausted' => true] + $enforced;
        $this->postJson("{$base}/pm/message", ['text' => '再加个统计页'], $this->ctx())->assertStatus(409)->assertJsonPath('code', 'AI_QUOTA_EXCEEDED');
        $this->postJson("{$base}/pm/prototype", [], $this->ctx())->assertStatus(409)->assertJsonPath('code', 'AI_QUOTA_EXCEEDED');
    }

    public function test_gate_fails_open_when_unlimited_unenforced_or_ai_service_down(): void
    {
        $sys = $this->system();
        $base = "/api/v1/hardsys/systems/{$sys->id}";
        // 平台企业 / 不限套餐：ai-service 回 enforced=false
        $this->postJson("{$base}/pm/start", ['brief' => '我要一个安全管理系统，按 GB/T 33000 做'], $this->ctx())->assertCreated();
        $this->assertGreaterThan(0, $this->world->quotaLookups);

        // ai-service 不可达：放行（不能因为查不到就把 AI 全停）
        Cache::flush();
        $this->world->quota = null;
        $this->postJson("{$base}/pm/message", ['text' => '再加个统计页'], $this->ctx())->assertOk();

        // 开关关掉：根本不查
        Cache::flush();
        config(['hardsys.billing.enforce' => false]);
        $this->app->forgetInstance(QuotaClient::class);
        $before = $this->world->quotaLookups;
        $this->world->quota = ['limit' => 0, 'remaining' => 0, 'enforced' => true, 'in_plan' => false, 'unlimited' => false];
        $this->postJson("{$base}/pm/message", ['text' => '再改一下'], $this->ctx())->assertOk();
        $this->assertSame($before, $this->world->quotaLookups);
    }

    public function test_backfill_reports_unbilled_calls_and_derives_company_from_system(): void
    {
        $sys = $this->system();
        HsModelCall::query()->create(['stage' => 'prototype', 'provider' => 'zhipu', 'model' => 'glm-5.3-flash', 'system_id' => $sys->id, 'status' => 'ok', 'prompt_tokens' => 3000, 'completion_tokens' => 1000, 'created_at' => '2026-10-19 02:00:00']);
        HsModelCall::query()->create(['stage' => 'plan', 'provider' => 'zhipu', 'model' => 'glm-5.3', 'system_id' => $sys->id, 'company_id' => 7, 'status' => 'ok', 'prompt_tokens' => 1000, 'completion_tokens' => 1000]);
        HsModelCall::query()->create(['stage' => 'eval:plan', 'provider' => 'kimi', 'model' => 'kimi-k3', 'status' => 'ok', 'prompt_tokens' => 1000, 'completion_tokens' => 1000]);
        HsModelCall::query()->create(['stage' => 'plan', 'provider' => 'zhipu', 'model' => 'glm-5.3', 'system_id' => $sys->id, 'company_id' => 7, 'status' => 'error', 'prompt_tokens' => 0, 'completion_tokens' => 0]);

        $this->artisan('hs:usage-backfill', ['--dry-run' => true])->expectsOutputToContain('待补报 1 条')->assertSuccessful();
        $this->assertSame([], $this->world->usagePosts);

        $this->artisan('hs:usage-backfill')->expectsOutputToContain('已补报 1 条，合计 2.0 点')->assertSuccessful();
        $this->assertCount(1, $this->world->usagePosts);

        $this->artisan('hs:usage-backfill', ['--derive-company' => true])->expectsOutputToContain('已补报 1 条，合计 4.0 点，跳过 0')->assertSuccessful();
        $this->assertCount(2, $this->world->usagePosts);
        $this->assertSame('2026-10-19T02:00:00+00:00', $this->world->usagePosts[1]['at'], '历史调用记到发生当月');
        $this->assertSame('hardsys_proto', $this->world->usagePosts[1]['scene']);
        $this->assertSame(7, HsModelCall::query()->where('stage', 'prototype')->value('company_id'));
        $this->assertSame(1, HsModelCall::query()->whereNull('billed_at')->where('status', 'ok')->count(), '评测调用没有企业，永远不记');
    }
}
