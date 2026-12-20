<?php

namespace Tests\Feature;

use App\Billing\PointsGate;
use App\Billing\UsageContext;
use App\Http\Middleware\PlanGate;
use App\Models\AiGenSession;
use App\Domain\Generation\Pipeline\PipelineProgress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\BillingFake;
use Tests\TestCase;

/**
 * 统一点数（config/points.php，AI_POINTS_MODE）：PlanGate 按动作冻结点数，失败全退、做成了结算、重试只冻结一次；
 * 点数不够 402 原样透给前端；搭系统按表单数报价冻结，后台任务跑完结算 / 失败全退。
 * 用一个假的 billing 点数接口（http://billing.test/api/v1/internal/billing/points/*）。
 */
class PointsGateTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array{path: string, body: array<string, mixed>, headers: array<string, mixed>}> */
    private array $calls = [];

    /** @var array<string, int> 幂等键 → 冻结号 */
    private array $holds = [];

    private int $available = 100;

    private float $spend = 0.0;

    private int $status = 200;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['points.enabled' => true, 'deepseek.quota.enforce' => true, 'atomic.company_url' => '']);
        Http::fake(['billing.test/api/v1/internal/billing/points/*' => function (HttpRequest $r) {
            $path = str_replace('/api/v1/internal/billing/points', '', (string) parse_url($r->url(), PHP_URL_PATH));
            $body = (array) $r->data();
            $this->calls[] = ['path' => $path, 'body' => $body, 'headers' => $r->headers()];
            if ($path === '/hold') {
                $prices = ['ai_ask' => 1, 'ai_modify' => 2, 'ai_report' => 5];
                $pts = $body['action'] === 'ai_build' ? max(20, 2 * (int) $body['units']) : max((int) ($body['hold_points'] ?? 0), $prices[$body['action']] ?? 1);
                if ($pts > $this->available) {
                    return Http::response(['code' => 'QUOTA_EXCEEDED', 'message' => '点数不够了', 'data' => ['meter' => 'points', 'need' => $pts, 'available' => $this->available]], 402);
                }
                $dup = isset($this->holds[$body['idempotency_key']]);
                $this->holds[$body['idempotency_key']] ??= count($this->holds) + 1;

                return Http::response(['code' => 'OK', 'data' => ['hold_id' => $this->holds[$body['idempotency_key']], 'points' => $pts, 'free' => false, 'duplicate' => $dup]]);
            }
            if ($path === '/prices') {
                return Http::response(['code' => 'OK', 'data' => ['prices' => [['action' => 'ai_build', 'points' => 3, 'min_points' => 30]]]]);
            }

            return Http::response(['code' => 'OK', 'data' => ['ok' => true]]);
        }]);
        BillingFake::install();

        // 假的批量 / 异步小工具路由：受理后回 202（批量回 data.id，单次回 data.run_id），后台任务收尾时结算
        Route::post('api/v1/ai/tools/{tool}/batch', function () {
            $b = \App\Models\AiToolBatch::query()->create(['company_id' => 7, 'user_id' => 42, 'tool_id' => (int) request()->route('tool'), 'tool_version' => 1,
                'status' => 'queued', 'total' => 3, 'done' => 0, 'succeeded_count' => 0, 'failed_count' => 0, 'points' => 0]);

            return response()->json(['data' => ['id' => $b->id]], 202);
        })->middleware(PlanGate::class);
        Route::post('api/v1/ai/tools/{tool}/run', function () {
            $r = \App\Models\AiToolRun::query()->create(['company_id' => 7, 'user_id' => 42, 'tool_id' => (int) request()->route('tool'), 'tool_version' => 1, 'kind' => 'run',
                'status' => 'queued', 'mode' => 'workflow', 'steps_total' => 2]);

            return response()->json(['data' => ['run_id' => $r->id, 'async' => true]], 202);
        })->middleware(PlanGate::class);

        // 一条假的「问数」路由：只挂 PlanGate，回答时按 $spend 记一笔模型用量
        foreach (['insight/sessions/{session}/chat' => 'insight', 'insight/reports' => 'report', 'sessions/{session}/pipeline/start' => 'build', 'sessions/{session}/outline' => 'outline'] as $uri => $kind) {
            Route::post('api/v1/ai/'.$uri, function () use ($kind) {
                app(UsageContext::class)->addSpent($this->spend);
                if ($kind === 'build') {
                    $sid = (int) request()->route('session');
                    // 假装后台任务立刻跑完
                    $s = AiGenSession::query()->find($sid);
                    $s->progress_json = ['status' => PipelineProgress::DONE];
                    $s->save();
                    PointsGate::finishBuild($sid);
                }

                return response()->json(['ok' => true], $this->status);
            })->middleware(PlanGate::class);
        }
    }

    private function insightSession(): int
    {
        return (int) \App\Models\AiInsightSession::query()->create(['company_id' => 7, 'user_id' => 42, 'system_app_id' => 1, 'title' => '问数', 'turn_count' => 0])->id;
    }

    private function h(int $company = 7, int $user = 42, array $extra = []): array
    {
        return ['X-Company-Id' => (string) $company, 'X-User-Id' => (string) $user] + $extra;
    }

    /** @return list<string> */
    private function paths(): array
    {
        return array_column($this->calls, 'path');
    }

    public function test_question_holds_then_settles_by_real_usage(): void
    {
        $this->spend = 12.5; // ≈ 1.25 万 token
        $this->postJson('/api/v1/ai/insight/sessions/'.$this->insightSession().'/chat', ['question' => 'x'], $this->h(7, 42, ['X-Request-Id' => 'req-1']))->assertOk();
        $this->assertSame(['/hold', '/settle'], $this->paths());
        $hold = $this->calls[0]['body'];
        $this->assertEquals(['ai_ask', 1, 2, 'req-1'], [$hold['action'], $hold['units'], $hold['hold_points'], $hold['request_id']]);
        $this->assertSame(['7'], $this->calls[0]['headers']['X-Company-Id']);
        $this->assertSame(['42'], $this->calls[0]['headers']['X-User-Id']);
        $this->assertSame([BillingFake::TOKEN], $this->calls[0]['headers']['X-Billing-Internal-Token']);
        $this->assertSame(1, $this->calls[1]['body']['hold_id']);
        $this->assertSame(12500, $this->calls[1]['body']['chars']);
    }

    public function test_failure_or_no_model_call_refunds_in_full(): void
    {
        $this->status = 500;
        $this->postJson('/api/v1/ai/insight/sessions/'.$this->insightSession().'/chat', ['question' => 'x'], $this->h())->assertStatus(500);
        $this->assertSame(['/hold', '/cancel'], $this->paths());

        $this->calls = [];
        $this->status = 200;
        $this->spend = 0.0; // AI 没答出来
        $this->postJson('/api/v1/ai/insight/sessions/'.$this->insightSession().'/chat', ['question' => 'x'], $this->h())->assertOk();
        $this->assertSame(['/hold', '/cancel'], $this->paths());
    }

    public function test_retry_with_same_request_id_reuses_the_hold(): void
    {
        $this->spend = 1;
        $this->postJson('/api/v1/ai/insight/reports', [], $this->h(7, 42, ['Idempotency-Key' => 'k']))->assertOk();
        $this->postJson('/api/v1/ai/insight/reports', [], $this->h(7, 42, ['Idempotency-Key' => 'k']))->assertOk();
        $keys = array_column(array_column(array_filter($this->calls, fn ($c) => $c['path'] === '/hold'), 'body'), 'idempotency_key');
        $this->assertCount(2, $keys);
        $this->assertSame($keys[0], $keys[1]);
        $this->assertSame('ai_report', $this->calls[0]['body']['action']);
        // 不带键：每次新的
        $this->postJson('/api/v1/ai/insight/reports', [], $this->h())->assertOk();
        $this->postJson('/api/v1/ai/insight/reports', [], $this->h())->assertOk();
        $keys = array_column(array_column(array_filter($this->calls, fn ($c) => $c['path'] === '/hold'), 'body'), 'idempotency_key');
        $this->assertNotSame($keys[2], $keys[3]);
    }

    public function test_not_enough_points_is_402_and_nothing_runs(): void
    {
        $this->available = 3;
        $this->spend = 1;
        $r = $this->postJson('/api/v1/ai/insight/reports', [], $this->h())->assertStatus(402);
        $r->assertJsonPath('code', 'QUOTA_EXCEEDED')->assertJsonPath('data.meter', 'points');
        $this->assertSame(['/hold'], $this->paths());
    }

    public function test_build_is_quoted_by_forms_and_settled_when_the_job_finishes(): void
    {
        $s = AiGenSession::query()->create(['company_id' => 7, 'user_id' => 42, 'mode' => 'studio', 'stage' => 'outline', 'status' => 'active', 'title' => '进销存', 'intent_text' => '进销存']);
        $this->postJson("/api/v1/ai/sessions/{$s->id}/pipeline/start", [], $this->h())->assertOk();
        $this->assertSame('/hold', $this->calls[0]['path']);
        $this->assertSame('ai_build', $this->calls[0]['body']['action']);
        $this->assertSame('gen_session', $this->calls[0]['body']['ref_type']);
        $this->assertContains('/settle', $this->paths());
        $this->assertNull(Cache::get(PointsGate::buildCacheKey($s->id)));
        // 规划目录这类准备步骤不单独扣点（算在搭系统的报价里）
        $this->calls = [];
        $this->postJson("/api/v1/ai/sessions/{$s->id}/outline", [], $this->h())->assertOk();
        $this->assertSame([], array_values(array_filter($this->paths(), fn ($p) => $p === '/hold')));
    }

    public function test_mode_off_does_not_call_points(): void
    {
        config(['points.enabled' => false]);
        $this->spend = 1;
        $this->postJson('/api/v1/ai/insight/sessions/'.$this->insightSession().'/chat', ['question' => 'x'], $this->h());
        $this->assertSame([], $this->paths());
    }

    private function tool(): int
    {
        return (int) \App\Models\AiTool::query()->create(['company_id' => 7, 'key' => 'pt-tool', 'draft' => [], 'created_by' => 42, 'name' => '测试工具', 'description' => '',
            'category' => 'other', 'status' => 'published', 'visibility' => 'company', 'version' => 1])->id;
    }

    /** @return list<array{path: string, body: array<string, mixed>}> */
    private function callsTo(string $path): array
    {
        return array_values(array_filter($this->calls, fn ($c) => $c['path'] === $path));
    }

    public function test_batch_is_held_per_item_and_settled_by_succeeded_count_when_the_job_ends(): void
    {
        $tool = $this->tool();
        $id = $this->postJson("/api/v1/ai/tools/{$tool}/batch", ['items' => [['inputs' => []], ['inputs' => []], ['inputs' => []]]], $this->h())->assertStatus(202)->json('data.id');
        $this->assertSame(3, (int) $this->callsTo('/hold')[0]['body']['units']);
        $this->assertSame([], $this->callsTo('/settle'), '受理时不结算');
        // 任务还没跑完：不动
        PointsGate::finishToolBatch($id);
        $this->assertSame([], $this->callsTo('/settle'));
        // 跑完：成 2 条、失败 1 条 → 按 2 条结算（失败那条退）
        \App\Models\AiToolBatch::query()->whereKey($id)->update(['status' => 'succeeded', 'done' => 3, 'succeeded_count' => 2, 'failed_count' => 1]);
        PointsGate::finishToolBatch($id);
        PointsGate::finishToolBatch($id);
        $this->assertCount(1, $this->callsTo('/settle'));
        $this->assertSame(2, (int) $this->callsTo('/settle')[0]['body']['units']);
    }

    public function test_batch_with_no_success_is_refunded_in_full(): void
    {
        $tool = $this->tool();
        $id = $this->postJson("/api/v1/ai/tools/{$tool}/batch", ['items' => [['inputs' => []], ['inputs' => []]]], $this->h())->assertStatus(202)->json('data.id');
        \App\Models\AiToolBatch::query()->whereKey($id)->update(['status' => 'failed', 'failed_count' => 2]);
        PointsGate::finishToolBatch($id);
        $this->assertCount(1, $this->callsTo('/cancel'));
        $this->assertSame([], $this->callsTo('/settle'));
    }

    public function test_async_run_settles_on_success_and_refunds_on_failure(): void
    {
        $tool = $this->tool();
        $ok = $this->postJson("/api/v1/ai/tools/{$tool}/run", ['inputs' => []], $this->h())->assertStatus(202)->json('data.run_id');
        $bad = $this->postJson("/api/v1/ai/tools/{$tool}/run", ['inputs' => []], $this->h())->assertStatus(202)->json('data.run_id');
        $this->assertSame([], $this->callsTo('/settle'));
        \App\Models\AiToolRun::query()->whereKey($ok)->update(['status' => 'succeeded']);
        \App\Models\AiToolRun::query()->whereKey($bad)->update(['status' => 'failed']);
        PointsGate::finishToolRun($ok);
        PointsGate::finishToolRun($bad);
        $this->assertCount(1, $this->callsTo('/settle'));
        $this->assertCount(1, $this->callsTo('/cancel'));
    }

    public function test_hazard_holds_first_and_zero_balance_refuses(): void
    {
        $hold = PointsGate::holdFixed(7, 42, 'hazard', 'ai:hazard:run:9', '隐患识别 1 张照片');
        $this->assertNotNull($hold);
        $this->assertSame('hazard', $this->callsTo('/hold')[0]['body']['action']);
        PointsGate::finishFixed(7, 42, $hold, true);
        $this->assertCount(1, $this->callsTo('/settle'));
        $this->available = 0;
        $this->expectException(\App\Support\Billing\BillingDenied::class);
        PointsGate::holdFixed(7, 42, 'hazard', 'ai:hazard:run:10', 'x');
    }

    public function test_retest_m3_same_key_in_flight_is_refused_instead_of_sharing_the_hold(): void
    {
        $this->spend = 1;
        $actionKey = sha1('42|POST|api/v1/ai/insight/reports');
        $lock = 'points:inflight:'.sha1('ai:'.sha1($actionKey.'|k-m3'));
        // 第一个请求还在跑（占位锁在）：第二个同键请求 409，不冻结、不开工
        Cache::add($lock, 1, 60);
        $this->postJson('/api/v1/ai/insight/reports', [], $this->h(7, 42, ['Idempotency-Key' => 'k-m3']))->assertStatus(409)->assertJsonPath('code', 'REQUEST_IN_PROGRESS');
        $this->assertSame([], $this->paths());
        // 第一个结束（锁放掉）后同键重试照常
        Cache::forget($lock);
        $this->postJson('/api/v1/ai/insight/reports', [], $this->h(7, 42, ['Idempotency-Key' => 'k-m3']))->assertOk();
        $this->assertSame(['/hold', '/settle'], $this->paths());
        $this->assertFalse(Cache::has($lock), '结算后放锁');
    }

    public function test_retest_m7_planning_is_free_up_to_a_monthly_cap_then_charged_as_a_question(): void
    {
        config(['points.generate_free_monthly' => 2]);
        $this->spend = 1;
        $s = AiGenSession::query()->create(['company_id' => 7, 'user_id' => 42, 'mode' => 'studio', 'stage' => 'outline', 'status' => 'active', 'title' => '进销存', 'intent_text' => '进销存']);
        $this->postJson("/api/v1/ai/sessions/{$s->id}/outline", [], $this->h())->assertOk();
        $this->postJson("/api/v1/ai/sessions/{$s->id}/outline", [], $this->h())->assertOk();
        $this->assertSame([], $this->paths(), '本月前 2 次不扣点');
        $this->postJson("/api/v1/ai/sessions/{$s->id}/outline", [], $this->h())->assertOk();
        $this->assertSame(['/hold', '/settle'], $this->paths());
        $this->assertSame('ai_ask', $this->calls[0]['body']['action']);
        $this->assertStringContainsString('免费次数已用完', $this->calls[0]['body']['description']);
    }

    public function test_build_points_quote_reads_the_price_list(): void
    {
        $g = app(PointsGate::class);
        $this->assertSame(30, $g->buildPoints(5));
        $this->assertSame(60, $g->buildPoints(20));
    }
}
