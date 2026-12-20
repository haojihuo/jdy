<?php

namespace Tests\Unit;

use App\Infrastructure\DeepSeek\DeepSeekClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Tests\TestCase;

/**
 * 问数 Agent 用的流式调用：思考模式 + 工具调用增量拼装。
 *
 * 继承应用级 TestCase：模型名回退那条路径会写一条 Log，需要容器里有日志门面。
 */
class AgentStreamTest extends TestCase
{
    /** @var array<int, array{request: \Psr\Http\Message\RequestInterface}> */
    private array $history = [];

    private function makeClient(array $responses, array $overrides = []): DeepSeekClient
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        return new DeepSeekClient($overrides + [
            'provider' => 'deepseek',
            'label' => 'DeepSeek',
            'api_key' => 'test-key',
            'base_url' => 'https://api.deepseek.com',
            'api_prefix' => 'v1',
            'model' => 'deepseek-chat',
            'reasoner_model' => 'deepseek-reasoner',
            'agent_model' => 'deepseek-v4-flash',
            'agent_fallback_model' => 'deepseek-reasoner',
            'agent_thinking' => true,
            'agent_reasoning_effort' => 'high',
            'agent_max_tokens' => 2048,
            'timeout' => 5,
            'connect_timeout' => 2,
            'first_token_timeout' => 30,
            'request_time_limit' => 60,
            'max_tokens' => 1024,
            'temperature' => 0.2,
            'max_attempts' => 1,
            'max_repair_rounds' => 0,
            'fields_concurrency' => 2,
            'session_token_budget' => 0,
        ], $stack);
    }

    /** @param  list<array<string, mixed>>  $deltas */
    private static function sse(array $deltas, ?string $finish = 'stop'): Response
    {
        $frames = '';

        foreach ($deltas as $delta) {
            $frames .= 'data: '.json_encode(['choices' => [['delta' => $delta, 'finish_reason' => null]]], JSON_UNESCAPED_UNICODE)."\n\n";
        }

        $frames .= 'data: '.json_encode([
            'choices' => [['delta' => [], 'finish_reason' => $finish]],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 20, 'total_tokens' => 30],
        ])."\n\n";
        $frames .= "data: [DONE]\n\n";

        return new Response(200, ['Content-Type' => 'text/event-stream'], $frames);
    }

    private function lastPayload(): array
    {
        $request = end($this->history)['request'];

        return json_decode((string) $request->getBody(), true);
    }

    public function test_tool_call_arguments_are_assembled_from_index_deltas_and_reasoning_is_streamed(): void
    {
        $client = $this->makeClient([self::sse([
            ['reasoning_content' => '先看看'],
            ['reasoning_content' => '生产日报'],
            ['tool_calls' => [['index' => 0, 'id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'aggregate', 'arguments' => '{"form_key":']]]],
            ['tool_calls' => [['index' => 0, 'function' => ['arguments' => '"frm_daily"}']]]],
            ['tool_calls' => [['index' => 1, 'id' => 'call_2', 'type' => 'function', 'function' => ['name' => 'resolve_time', 'arguments' => '{"expression":"今天"}']]]],
        ], 'tool_calls')]);

        $reasoning = '';
        $content = '';
        $result = $client->streamWithTools(
            [['role' => 'user', 'content' => '今天生产了多少']],
            [['type' => 'function', 'function' => ['name' => 'aggregate', 'parameters' => ['type' => 'object']]]],
            [
                'on_reasoning' => function (string $t) use (&$reasoning): void {
                    $reasoning .= $t;
                },
                'on_content' => function (string $t) use (&$content): void {
                    $content .= $t;
                },
            ],
        );

        $this->assertSame('先看看生产日报', $reasoning);
        $this->assertSame('', $content);
        $this->assertTrue($result->hasToolCalls());
        $this->assertCount(2, $result->toolCalls);
        $this->assertSame('aggregate', $result->toolCalls[0]['function']['name']);
        $this->assertSame('{"form_key":"frm_daily"}', $result->toolCalls[0]['function']['arguments']);
        $this->assertSame('call_2', $result->toolCalls[1]['id']);
        $this->assertSame('先看看生产日报', $result->reasoningContent);
        $this->assertSame(30, $result->usage->totalTokens);

        $assistant = $result->toAssistantMessage();
        $this->assertSame('先看看生产日报', $assistant['reasoning_content']);
        $this->assertCount(2, $assistant['tool_calls']);

        $payload = $this->lastPayload();
        $this->assertSame('deepseek-v4-flash', $payload['model']);
        $this->assertSame(['type' => 'enabled'], $payload['thinking']);
        $this->assertSame('high', $payload['reasoning_effort']);
        $this->assertSame('auto', $payload['tool_choice']);
        $this->assertArrayNotHasKey('temperature', $payload, '思考模式下不传 temperature');
        $this->assertArrayNotHasKey('response_format', $payload);
    }

    public function test_fast_mode_explicitly_disables_thinking_on_v4(): void
    {
        $client = $this->makeClient([self::sse([['content' => '共 8 台。']])]);
        $client->streamWithTools([['role' => 'user', 'content' => 'q']], [], [], ['thinking' => false]);

        $payload = $this->lastPayload();
        $this->assertSame(['type' => 'disabled'], $payload['thinking'], 'V4 默认开思考，快速通道要显式关');
        $this->assertArrayNotHasKey('reasoning_effort', $payload);
        $this->assertArrayHasKey('temperature', $payload);
    }

    public function test_final_answer_without_tool_calls_streams_content(): void
    {
        $client = $this->makeClient([self::sse([
            ['reasoning_content' => '算一下'],
            ['content' => '今天共生产 '],
            ['content' => '1,280 件。'],
        ])]);

        $content = '';
        $result = $client->streamWithTools(
            [['role' => 'user', 'content' => 'q']],
            [],
            ['on_content' => function (string $t) use (&$content): void {
                $content .= $t;
            }],
        );

        $this->assertFalse($result->hasToolCalls());
        $this->assertSame('今天共生产 1,280 件。', $content);
        $this->assertSame($content, $result->content);
        $this->assertArrayNotHasKey('tools', $this->lastPayload());
    }

    public function test_unknown_model_falls_back_to_reasoner_once(): void
    {
        $client = $this->makeClient([
            new Response(400, ['Content-Type' => 'application/json'], json_encode(['error' => ['message' => 'Model Not Exist', 'type' => 'invalid_request_error']])),
            self::sse([['content' => 'ok']]),
        ]);

        $result = $client->streamWithTools([['role' => 'user', 'content' => 'q']], []);

        $this->assertSame('ok', $result->content);
        $this->assertCount(2, $this->history);
        $this->assertSame('deepseek-v4-flash', json_decode((string) $this->history[0]['request']->getBody(), true)['model']);
        $this->assertSame('deepseek-reasoner', $this->lastPayload()['model']);
    }

    public function test_connection_refused_before_any_output_is_retried_once(): void
    {
        $request = new Request('POST', 'https://api.deepseek.com/v1/chat/completions');
        $client = $this->makeClient([
            new ConnectException('cURL error 7: Connection refused for URI https://api.deepseek.com/v1/chat/completions', $request),
            self::sse([['reasoning_content' => '想'], ['content' => '好了']]),
        ]);

        $result = $client->streamWithTools([['role' => 'user', 'content' => 'q']], []);

        $this->assertSame('好了', $result->content);
        $this->assertCount(2, $this->history);
    }

    public function test_only_reasoning_without_content_is_not_an_error_in_agent_stream(): void
    {
        $client = $this->makeClient([self::sse([['reasoning_content' => '想了很久……']], 'length')]);

        $result = $client->streamWithTools([['role' => 'user', 'content' => 'q']], []);

        $this->assertSame('', $result->content);
        $this->assertFalse($result->hasToolCalls());
        $this->assertSame('想了很久……', $result->reasoningContent);
        $this->assertSame('length', $result->finishReason);
    }
}
