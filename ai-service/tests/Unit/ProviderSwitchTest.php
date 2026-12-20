<?php

namespace Tests\Unit;

use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Infrastructure\DeepSeek\DeepSeekException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

/**
 * AI_PROVIDER 切换：同一个客户端，按供应商拼不同的地址和请求参数。
 */
class ProviderSwitchTest extends TestCase
{
    /** @var array<int, array{request: \Psr\Http\Message\RequestInterface}> */
    private array $history = [];

    private function makeClient(string $provider, array $responses, array $overrides = []): DeepSeekClient
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        $base = [
            'provider' => $provider,
            'label' => $provider === 'zhipu' ? '智谱' : 'DeepSeek',
            'api_key' => 'test-key',
            'base_url' => $provider === 'zhipu' ? 'https://open.bigmodel.cn/api/paas/v4' : 'https://api.deepseek.com',
            'api_prefix' => $provider === 'zhipu' ? '' : 'v1',
            'model' => $provider === 'zhipu' ? 'glm-4.6' : 'deepseek-chat',
            'reasoner_model' => $provider === 'zhipu' ? 'glm-4.6' : 'deepseek-reasoner',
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
        ];

        return new DeepSeekClient($overrides + $base, $stack);
    }

    private static function chatResponse(string $content): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'm',
            'choices' => [['message' => ['role' => 'assistant', 'content' => $content], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 4, 'total_tokens' => 7],
        ]));
    }

    private static function sseResponse(string $content): Response
    {
        $chunk = json_encode(['choices' => [['delta' => ['content' => $content], 'finish_reason' => null]]]);
        $done = json_encode(['choices' => [['delta' => [], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 2, 'total_tokens' => 3]]);

        return new Response(200, ['Content-Type' => 'text/event-stream'], "data: {$chunk}\n\ndata: {$done}\n\ndata: [DONE]\n\n");
    }

    private function lastPayload(): array
    {
        $request = end($this->history)['request'];

        return json_decode((string) $request->getBody(), true);
    }

    public function test_zhipu_hits_v4_endpoint_without_v1_prefix_and_disables_thinking_by_default(): void
    {
        $client = $this->makeClient('zhipu', [self::chatResponse('{"ok":true}')]);
        $result = $client->chatJson([['role' => 'user', 'content' => 'hi']]);

        $this->assertSame('{"ok":true}', $result->content);

        $request = $this->history[0]['request'];
        $this->assertSame('https://open.bigmodel.cn/api/paas/v4/chat/completions', (string) $request->getUri());
        $this->assertSame('Bearer test-key', $request->getHeaderLine('Authorization'));

        $payload = $this->lastPayload();
        $this->assertSame('glm-4.6', $payload['model']);
        $this->assertSame(['type' => 'disabled'], $payload['thinking']);
        $this->assertSame(['type' => 'json_object'], $payload['response_format']);
        $this->assertArrayHasKey('temperature', $payload);
    }

    public function test_zhipu_reasoner_enables_thinking_and_keeps_json_mode(): void
    {
        $client = $this->makeClient('zhipu', [self::chatResponse('{"ok":true}')]);
        $client->chatJson([['role' => 'user', 'content' => 'hi']], ['reasoner' => true]);

        $payload = $this->lastPayload();
        $this->assertSame(['type' => 'enabled'], $payload['thinking']);
        $this->assertSame(['type' => 'json_object'], $payload['response_format']);
    }

    public function test_zhipu_old_glm4_models_do_not_get_thinking_param(): void
    {
        $client = $this->makeClient('zhipu', [self::chatResponse('{"ok":true}')], ['model' => 'glm-4-flash']);
        $client->chatJson([['role' => 'user', 'content' => 'hi']]);

        $this->assertArrayNotHasKey('thinking', $this->lastPayload());
    }

    public function test_zhipu_stream_omits_stream_options(): void
    {
        $client = $this->makeClient('zhipu', [self::sseResponse('{"a":1}')]);
        $deltas = '';
        $result = $client->stream([['role' => 'user', 'content' => 'hi']], function (string $d) use (&$deltas): void {
            $deltas .= $d;
        }, ['json' => true]);

        $this->assertSame('{"a":1}', $result->content);
        $this->assertSame('{"a":1}', $deltas);

        $payload = $this->lastPayload();
        $this->assertTrue($payload['stream']);
        $this->assertArrayNotHasKey('stream_options', $payload);
    }

    public function test_deepseek_keeps_v1_prefix_stream_options_and_reasoner_quirks(): void
    {
        $client = $this->makeClient('deepseek', [self::sseResponse('{"a":1}'), self::chatResponse('x')]);
        $client->stream([['role' => 'user', 'content' => 'hi']], static fn () => null, ['json' => true]);

        $this->assertSame('https://api.deepseek.com/v1/chat/completions', (string) $this->history[0]['request']->getUri());
        $payload = $this->lastPayload();
        $this->assertSame(['include_usage' => true], $payload['stream_options']);
        $this->assertArrayNotHasKey('thinking', $payload);

        $client->chat([['role' => 'user', 'content' => 'hi']], ['reasoner' => true, 'json' => true]);
        $payload = $this->lastPayload();
        $this->assertSame('deepseek-reasoner', $payload['model']);
        $this->assertArrayNotHasKey('temperature', $payload);
        $this->assertArrayNotHasKey('response_format', $payload);
    }

    public function test_error_messages_name_the_active_provider(): void
    {
        $client = $this->makeClient('zhipu', [new Response(500, [], 'boom')]);

        try {
            $client->chat([['role' => 'user', 'content' => 'hi']]);
            $this->fail('expected exception');
        } catch (DeepSeekException $e) {
            $this->assertStringContainsString('智谱', $e->getMessage());
            $this->assertSame(500, $e->httpStatus);
        }

        $client = $this->makeClient('zhipu', [], ['api_key' => '']);
        $this->assertStringContainsString('ZHIPU_API_KEY', DeepSeekException::missingApiKey()->getMessage());
        $this->assertFalse($client->isConfigured());
    }
}
