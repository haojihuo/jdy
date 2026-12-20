<?php

namespace Tests\Feature;

use App\Llm\ChatMessage;
use App\Llm\ChatRequest;
use App\Llm\LlmException;
use App\Llm\LlmGateway;
use App\Models\HsModelCall;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LlmGatewayTest extends TestCase
{
    use RefreshDatabase;

    /** 测试里的路由夹具固定为 glm → kimi → qwen，不跟着 config/models.php 的调优走 */
    protected function setUp(): void
    {
        parent::setUp();
        config(['models.stages.plan' => ['primary' => 'glm-5.3', 'reviewer' => 'kimi-k3', 'arbiter' => 'qwen3.8-max', 'effort' => 'max', 'max_tokens' => 32768]]);
    }

    private function okBody(string $model, string $content = '2', array $extra = []): array
    {
        return [
            'id' => 'x', 'model' => $model,
            'choices' => [['index' => 0, 'finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => $content] + $extra]],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 3, 'completion_tokens_details' => ['reasoning_tokens' => 2], 'prompt_tokens_details' => ['cached_tokens' => 4]],
        ];
    }

    public function test_primary_success_is_logged_with_usage(): void
    {
        Http::fake(['open.bigmodel.cn/*' => Http::response($this->okBody('glm-5.3', '2', ['reasoning_content' => 'thinking...']))]);

        $resp = app(LlmGateway::class)->chat('plan', ChatRequest::prompt('1+1'), 'primary', ['system_id' => 7, 'purpose' => 'research']);

        $this->assertSame('2', $resp->content);
        $this->assertSame('thinking...', $resp->reasoning);
        $this->assertSame(['prompt_tokens' => 10, 'completion_tokens' => 3, 'reasoning_tokens' => 2, 'cached_tokens' => 4], $resp->usage);

        Http::assertSent(function (Request $r): bool {
            return $r->hasHeader('Authorization', 'Bearer test-zp-a')   // research 那把
                && $r['model'] === 'glm-5.3'
                && $r['reasoning_effort'] === 'max'                      // 阶段默认 effort
                && $r['max_tokens'] === 32768 + 16384;                    // 阶段默认 max_tokens + effort=max 的思考余量
        });

        $row = HsModelCall::query()->first();
        $this->assertSame('plan', $row->stage);
        $this->assertSame('ok', $row->status);
        $this->assertSame(7, (int) $row->system_id);
        $this->assertSame(10, $row->prompt_tokens);
        $this->assertSame('research', $row->purpose);
    }

    public function test_falls_back_to_next_provider_on_5xx_and_logs_both(): void
    {
        Http::fake([
            'open.bigmodel.cn/*' => Http::response(['error' => ['message' => 'boom']], 503),
            'api.moonshot.cn/*' => Http::response($this->okBody('kimi-k3', 'fallback-answer')),
        ]);

        $resp = app(LlmGateway::class)->chat('plan', ChatRequest::prompt('q'));

        $this->assertSame('fallback-answer', $resp->content);
        $this->assertSame('kimi', $resp->provider);
        // 智谱重试了 3 次（max_attempts），然后切 Kimi
        Http::assertSentCount(4);
        $this->assertSame(['error', 'ok'], HsModelCall::query()->orderBy('id')->pluck('status')->all());
        $this->assertSame([1, 2], HsModelCall::query()->orderBy('id')->pluck('candidate_index')->map(fn ($v) => (int) $v)->all());
    }

    public function test_404_model_not_open_switches_provider_without_retrying_same(): void
    {
        Http::fake([
            'ark.cn-beijing.volces.com/*' => Http::response(['error' => ['code' => 'ModelNotOpen', 'message' => 'not activated']], 404),
            'open.bigmodel.cn/*' => Http::response($this->okBody('glm-5.3-flash', 'ok')),
        ]);

        $resp = app(LlmGateway::class)->chat('read_material', ChatRequest::prompt('read'));
        $this->assertSame('zhipu', $resp->provider);
        Http::assertSentCount(2);
    }

    /** 2026-11-01 原型 #6 死在这里：火山账号欠费回 403 AccountOverdueError，网关当成「参数错」直接抛，没切 qwen 兜底 */
    public function test_403_account_overdue_switches_provider(): void
    {
        Http::fake([
            'ark.cn-beijing.volces.com/*' => Http::response(['error' => ['code' => 'AccountOverdueError', 'message' => 'overdue balance']], 403),
            'open.bigmodel.cn/*' => Http::response($this->okBody('glm-5.3-flash', 'ok')),
        ]);

        $resp = app(LlmGateway::class)->chat('read_material', ChatRequest::prompt('read'));
        $this->assertSame('zhipu', $resp->provider);
        Http::assertSentCount(2);
        $this->assertSame(403, HsModelCall::query()->where('status', 'error')->value('http_status'));
    }

    public function test_400_is_not_retried_and_not_switched(): void
    {
        Http::fake(['open.bigmodel.cn/*' => Http::response(['error' => ['code' => '1214', 'message' => 'bad param']], 400)]);

        try {
            app(LlmGateway::class)->chat('plan', ChatRequest::prompt('q'));
            $this->fail('应抛异常');
        } catch (LlmException $e) {
            $this->assertSame(400, $e->httpStatus);
            $this->assertFalse($e->retryable);
        }
        Http::assertSentCount(1);
    }

    public function test_400_with_tools_switches_provider(): void
    {
        Http::fake([
            'open.bigmodel.cn/*' => Http::response(['error' => ['code' => '1210', 'message' => 'API 调用参数有误']], 400),
            'dashscope.aliyuncs.com/*' => Http::response($this->okBody('qwen3.8-max', 'ok')),
        ]);
        $req = ChatRequest::prompt('q')->with(['tools' => [['type' => 'function', 'function' => ['name' => 'search', 'parameters' => ['type' => 'object']]]]]);
        $resp = app(LlmGateway::class)->chat('pm_brain', $req);
        $this->assertSame('ok', $resp->content);
        $this->assertSame('qwen', $resp->provider);
        $this->assertSame(['error', 'ok'], HsModelCall::query()->orderBy('id')->pluck('status')->all());
    }

    public function test_connection_failure_is_retried_then_switched(): void
    {
        Http::fake([
            'open.bigmodel.cn/*' => fn () => throw new ConnectionException('cURL error 6: Could not resolve host'),
            'api.moonshot.cn/*' => Http::response($this->okBody('kimi-k3', 'ok')),
        ]);

        $resp = app(LlmGateway::class)->chat('plan', ChatRequest::prompt('q'));
        $this->assertSame('kimi', $resp->provider);
        $this->assertStringContainsString('Could not resolve host', (string) HsModelCall::query()->where('status', 'error')->value('error'));
    }

    public function test_vision_request_skips_text_only_primary(): void
    {
        Http::fake(['api.moonshot.cn/*' => Http::response($this->okBody('kimi-k3', 'red'))]);

        $req = ChatRequest::of([ChatMessage::userWithImages('color?', ['data:image/png;base64,AA'])]);
        $resp = app(LlmGateway::class)->chat('plan', $req);
        $this->assertSame('kimi-k3', $resp->model);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'bigmodel'));
    }

    public function test_tool_calls_are_parsed(): void
    {
        Http::fake(['api.deepseek.com/*' => Http::response([
            'model' => 'deepseek-flash',
            'choices' => [['finish_reason' => 'tool_calls', 'message' => ['role' => 'assistant', 'content' => null, 'tool_calls' => [['id' => 'c1', 'type' => 'function', 'function' => ['name' => 'search', 'arguments' => '{"q":"x"}']]]]]],
            'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1],
        ])]);

        $resp = app(LlmGateway::class)->chatWith('deepseek-flash', ChatRequest::prompt('q')->with(['tools' => [['type' => 'function', 'function' => ['name' => 'search']]]]));
        $this->assertTrue($resp->hasToolCalls());
        $this->assertSame('search', $resp->toolCalls[0]['function']['name']);
        $this->assertSame('tool_calls', $resp->finishReason);
        $this->assertNull($resp->toAssistantMessage()->toArray(false)['content']);
    }

    public function test_json_helper_tolerates_fences(): void
    {
        Http::fake(['api.deepseek.com/*' => Http::response($this->okBody('deepseek-flash', "```json\n{\"a\":1}\n```"))]);
        $resp = app(LlmGateway::class)->chatWith('deepseek-flash', ChatRequest::prompt('q'));
        $this->assertSame(['a' => 1], $resp->json());
    }
}
