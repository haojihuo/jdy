<?php

namespace Tests\Feature;

use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Infrastructure\DeepSeek\DeepSeekException;
use App\Infrastructure\Llm\Endpoint;
use App\Infrastructure\Llm\ModelGateway;
use App\Infrastructure\Llm\ModelHealth;
use App\Infrastructure\Llm\ModelRegistry;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 模型层主备（契约 17 · A1/A2，AG1）。真实 Kimi 一律 mock，不发外网请求。
 */
class AiModelsGatewayTest extends TestCase
{
    use RefreshDatabase;

    private FakeDeepSeekClient $legacy;

    protected function setUp(): void
    {
        parent::setUp();
        ModelHealth::forgetMemo();
        config(['ai_models.providers.kimi.api_key' => '', 'ai_models.providers.zhipu.api_key' => '']);
        $this->legacy = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->legacy);
    }

    protected function tearDown(): void
    {
        ModelHealth::forgetMemo();
        parent::tearDown();
    }

    private function gateway(): ModelGateway
    {
        return $this->app->make(ModelGateway::class);
    }

    /** 打开 Kimi，并给 Kimi 端点塞一个假客户端 */
    private function withKimi(): FakeDeepSeekClient
    {
        config(['ai_models.providers.kimi.api_key' => 'test-kimi-key']);
        $kimi = new FakeDeepSeekClient(['provider' => 'kimi', 'label' => 'Kimi', 'model' => 'kimi-k3.1-pro', 'reasoner_model' => 'kimi-k3.1-pro', 'register_label' => false]);
        $this->app->make(ModelRegistry::class)->useClient('kimi:kimi-k3.1-pro', $kimi);

        return $kimi;
    }

    public function test_without_kimi_key_every_text_purpose_is_just_the_legacy_client(): void
    {
        $registry = $this->app->make(ModelRegistry::class);
        foreach (['chat', 'fast', 'agent'] as $p) {
            $this->assertSame(['legacy'], array_map(static fn (Endpoint $e): string => $e->id, $registry->chain($p)), $p);
        }
        // 没有 Kimi、没有智谱：看图、文档、搜索都没有端点
        $this->assertSame([], $registry->chain('vision'));
        $this->assertSame([], $registry->chain('search'));

        $this->legacy->pushJson(['ok' => 1]);
        $r = $this->gateway()->chatJson([['role' => 'user', 'content' => 'hi']], ['model' => 'deepseek-chat', 'temperature' => 0.3]);
        $this->assertSame('{"ok":1}', $r->content);
        // 直通：参数原样（只多了 chatJson 自己加的 json）
        $this->assertSame(['model' => 'deepseek-chat', 'temperature' => 0.3, 'json' => true], $this->legacy->calls[0]['options']);
        $this->assertSame('deepseek-chat', $this->gateway()->defaultModel());
        $this->assertTrue($this->gateway()->isConfigured());
    }

    public function test_kimi_is_primary_when_configured(): void
    {
        $kimi = $this->withKimi();
        $kimi->pushJson(['from' => 'kimi']);

        $gw = $this->gateway();
        $this->assertSame('kimi-k3.1-pro', $gw->defaultModel());
        $r = $gw->chatJson([['role' => 'user', 'content' => 'hi']], ['model' => $gw->defaultModel()]);
        $this->assertSame('{"from":"kimi"}', $r->content);
        $this->assertCount(0, $this->legacy->calls);
        $this->assertSame('kimi:kimi-k3.1-pro', $gw->health()->lastRoute('chat')['endpoint']);
    }

    public function test_falls_back_to_deepseek_on_5xx_and_rewrites_the_model_name(): void
    {
        $kimi = $this->withKimi();
        $kimi->pushError(DeepSeekException::http(503, '{"error":{"type":"engine_overloaded_error"}}'));
        $this->legacy->pushJson(['from' => 'deepseek']);

        $gw = $this->gateway();
        $r = $gw->chatJson([['role' => 'user', 'content' => 'hi']], ['model' => $gw->defaultModel(), 'temperature' => 0.3]);

        $this->assertSame('{"from":"deepseek"}', $r->content);
        // 调用方写死的 kimi 型号换成了 DeepSeek 自己的
        $this->assertSame('deepseek-chat', $this->legacy->calls[0]['options']['model']);
        $this->assertSame('legacy', $gw->health()->lastRoute('chat')['endpoint']);
    }

    public function test_insufficient_balance_switches_but_a_bad_request_to_the_legacy_primary_does_not(): void
    {
        $kimi = $this->withKimi();
        $kimi->pushError(DeepSeekException::http(429, '{"error":{"type":"exceeded_current_quota_error","message":"insufficient balance"}}'));
        $this->legacy->pushJson(['ok' => 1]);
        $this->gateway()->chatJson([['role' => 'user', 'content' => 'a']]);
        $this->assertCount(1, $this->legacy->calls);

        // 原客户端（DeepSeek）当主时，它的 400 是请求本身写错了，换 Kimi 也过不了：不换
        config(['ai_models.purposes.chat' => ['legacy', 'kimi:kimi-k3.1-pro']]);
        $this->legacy->pushError(DeepSeekException::http(400, '{"error":{"type":"invalid_request_error","message":"messages is invalid"}}'));
        try {
            $this->gateway()->chatJson([['role' => 'user', 'content' => 'b']]);
            $this->fail('DeepSeek 的 400 不该切备用');
        } catch (DeepSeekException $e) {
            $this->assertSame(400, $e->httpStatus);
        }
        $this->assertCount(1, $kimi->calls);
    }

    public function test_kimi_parameter_400_switches_to_backup_and_logs_the_reason(): void
    {
        // XA · RA P1-2：Kimi 的参数类 400（型号 / json_mode / 参数不被接受）一律换备用，计入熔断，日志写清原因
        config(['ai_models.breaker' => ['failures' => 2, 'window' => 300, 'rest' => 60]]);
        $kimi = $this->withKimi();
        \Illuminate\Support\Facades\Log::spy();
        foreach ([
            '{"error":{"type":"invalid_request_error","message":"response_format json_object is not supported for this model"}}',
            '{"error":{"type":"invalid_request_error","message":"Invalid request: unknown parameter reasoning_effort"}}',
        ] as $i => $body) {
            $kimi->pushError(DeepSeekException::http(400, $body));
            $this->legacy->pushJson(['n' => $i]);
            $r = $this->gateway()->chatJson([['role' => 'user', 'content' => 'x']]);
            $this->assertSame('{"n":'.$i.'}', $r->content);
        }
        $this->assertCount(2, $this->legacy->calls);
        $primary = $this->app->make(ModelRegistry::class)->chain('chat')[0];
        $fail = $this->gateway()->health()->lastFailure('chat', $primary);
        $this->assertSame('param_rejected', $fail['reason']);
        $this->assertNotNull($this->gateway()->health()->restUntil('chat', $primary), '两次参数类 400 后主模型歇掉');
        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->withArgs(fn ($msg, $ctx = []) => $msg === 'ai.llm.failover' && ($ctx['reason'] ?? null) === 'param_rejected');
        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->withArgs(fn ($msg, $ctx = []) => $msg === 'ai.llm.primary_resting' && ($ctx['reason'] ?? null) === 'param_rejected' && str_contains((string) ($ctx['reason_text'] ?? ''), 'json_mode'));
        // 内容审核仍不换
        $this->assertFalse(\App\Infrastructure\Llm\FailoverPolicy::shouldSwitch(DeepSeekException::http(400, '{"error":{"type":"content_filter","message":"high risk"}}'), 'kimi'));
    }

    public function test_default_primary_is_deepseek_with_kimi_as_backup(): void
    {
        // 首次部署安全阀：AI_MODELS_PRIMARY 没写 / 写 deepseek → 原模型主、Kimi 备；看图智谱主、Kimi 备。写 kimi → Kimi 主
        $load = function (?string $primary): array {
            $old = getenv('AI_MODELS_PRIMARY');
            if ($primary === null) {
                putenv('AI_MODELS_PRIMARY');
                unset($_ENV['AI_MODELS_PRIMARY'], $_SERVER['AI_MODELS_PRIMARY']);
            } else {
                putenv('AI_MODELS_PRIMARY='.$primary);
                $_ENV['AI_MODELS_PRIMARY'] = $_SERVER['AI_MODELS_PRIMARY'] = $primary;
            }
            try {
                return require config_path('ai_models.php');
            } finally {
                $old === false ? putenv('AI_MODELS_PRIMARY') : putenv('AI_MODELS_PRIMARY='.$old);
                if ($old === false) {
                    unset($_ENV['AI_MODELS_PRIMARY'], $_SERVER['AI_MODELS_PRIMARY']);
                } else {
                    $_ENV['AI_MODELS_PRIMARY'] = $_SERVER['AI_MODELS_PRIMARY'] = $old;
                }
            }
        };
        foreach ([null, 'deepseek'] as $p) {
            $cfg = $load($p);
            $this->assertSame('deepseek', $cfg['primary']);
            $this->assertSame('legacy', $cfg['purposes']['chat'][0]);
            $this->assertStringStartsWith('kimi:', $cfg['purposes']['chat'][1]);
            $this->assertSame('legacy', $cfg['purposes']['fast'][0]);
            $this->assertStringStartsWith('zhipu:', $cfg['purposes']['vision'][0]);
        }
        $cfg = $load('kimi');
        $this->assertSame('kimi', $cfg['primary']);
        $this->assertStringStartsWith('kimi:', $cfg['purposes']['chat'][0]);
        $this->assertSame('legacy', $cfg['purposes']['chat'][1]);
    }

    public function test_probe_providers_bills_the_platform_company_and_reports_reasons(): void
    {
        $kimi = $this->withKimi();
        $seen = [];
        $kimi->pushError(DeepSeekException::http(400, '{"error":{"type":"invalid_request_error","message":"Not found the model kimi-k3.1-pro or Permission denied"}}'));
        $this->legacy->respondWith(function () use (&$seen) {
            $u = app(\App\Billing\UsageContext::class);
            $seen[] = [$u->companyId(), $u->refType(), $u->admitted()];

            return ['ok' => true];
        });

        $this->postJson('/api/v1/ai/models/probe-providers', [], $this->platformHeaders(false))->assertStatus(403);
        $res = $this->postJson('/api/v1/ai/models/probe-providers', [], $this->platformHeaders(true))->assertOk();
        $this->assertStringNotContainsString('test-kimi-key', $res->getContent());
        $rows = collect($res->json('data.results'))->keyBy('endpoint');
        $this->assertFalse($rows['kimi:kimi-k3.1-pro']['ok']);
        $this->assertSame('model_not_found', $rows['kimi:kimi-k3.1-pro']['reason']);
        $this->assertContains('chat', $rows['kimi:kimi-k3.1-pro']['purposes']);
        $this->assertTrue($rows['legacy']['ok']);
        $this->assertTrue($rows['legacy']['json_ok']);
        $this->assertFalse($res->json('data.kimi_ready'));
        $this->assertSame('kimi', $res->json('data.primary'));
        // 调用时记账上下文是平台企业（9）、关联 ai_model_probe、不判额；调完清掉
        $this->assertSame([9, 'ai_model_probe', true], $seen[0]);
        $this->assertFalse(app(\App\Billing\UsageContext::class)->hasCompany());
        // 探测失败记到状态里，但按备用记，不触发熔断
        $this->assertNull($this->gateway()->health()->restUntil('chat', $this->app->make(ModelRegistry::class)->chain('chat')[0]));
    }

    public function test_breaker_rests_the_primary_and_probes_it_again_later(): void
    {
        config(['ai_models.breaker' => ['failures' => 2, 'window' => 300, 'rest' => 60]]);
        $kimi = $this->withKimi();
        for ($i = 0; $i < 2; $i++) {
            $kimi->pushError(DeepSeekException::transport('timeout'));
            $this->legacy->pushJson(['n' => $i]);
            $this->gateway()->chatJson([['role' => 'user', 'content' => 'x']]);
        }
        $this->assertCount(2, $kimi->calls);

        // 主模型在歇：直接从 DeepSeek 开始，不再先撞 Kimi
        $this->legacy->pushJson(['n' => 3]);
        $this->gateway()->chatJson([['role' => 'user', 'content' => 'x']]);
        $this->assertCount(2, $kimi->calls);
        $this->assertSame('legacy', $this->gateway()->activeEndpoint()->id);

        // 歇够了：先探测主模型，成了就切回
        $primary = $this->app->make(ModelRegistry::class)->chain('chat')[0];
        Cache::put('ai:llm:chat:'.$primary->id.':rest_until', time() - 1, 60);
        $kimi->pushJson(['back' => true]);
        $r = $this->gateway()->chatJson([['role' => 'user', 'content' => 'x']]);
        $this->assertSame('{"back":true}', $r->content);
        $this->assertSame('kimi:kimi-k3.1-pro', $this->gateway()->activeEndpoint()->id);
    }

    public function test_manual_pin_puts_the_chosen_endpoint_first(): void
    {
        $kimi = $this->withKimi();
        $this->app->make(ModelHealth::class)->pin('chat', 'legacy', 1);
        $this->legacy->pushJson(['pinned' => 1]);
        $this->gateway()->chatJson([['role' => 'user', 'content' => 'x']]);
        $this->assertCount(0, $kimi->calls);

        $this->app->make(ModelHealth::class)->pin('chat', null, 1);
        $kimi->pushJson(['auto' => 1]);
        $this->gateway()->chatJson([['role' => 'user', 'content' => 'x']]);
        $this->assertCount(1, $kimi->calls);
    }

    public function test_concurrent_batch_reruns_only_the_failed_keys_on_the_backup(): void
    {
        $kimi = $this->withKimi();
        $kimi->pushJson(['k' => 'a']);
        $kimi->pushError(DeepSeekException::http(502, 'bad gateway'));
        $this->legacy->pushJson(['k' => 'b']);

        $seen = [];
        $out = $this->gateway()->chatJsonConcurrent([
            'a' => ['messages' => [['role' => 'user', 'content' => 'a']]],
            'b' => ['messages' => [['role' => 'user', 'content' => 'b']]],
        ], null, function (string $key, $outcome) use (&$seen): void {
            $seen[] = $key.':'.($outcome instanceof DeepSeekException ? 'err' : 'ok');
        });

        $this->assertSame('{"k":"a"}', $out['a']->content);
        $this->assertSame('{"k":"b"}', $out['b']->content);
        // 失败的那条先不交付，换备用成功后才交付
        $this->assertSame(['a:ok', 'b:ok'], $seen);
        $this->assertSame(['a', 'b'], array_keys($out));
    }

    public function test_stream_does_not_switch_after_text_was_emitted(): void
    {
        $kimi = $this->withKimi();
        $failing = new class(['provider' => 'kimi', 'model' => 'kimi-k3.1-pro', 'register_label' => false]) extends FakeDeepSeekClient
        {
            public function stream(array $messages, callable $onDelta, array $options = []): \App\Infrastructure\DeepSeek\ChatResult
            {
                $onDelta('半句');
                throw DeepSeekException::transport('stream broken');
            }
        };
        $this->app->make(ModelRegistry::class)->useClient('kimi:kimi-k3.1-pro', $failing);

        $got = '';
        try {
            $this->gateway()->stream([['role' => 'user', 'content' => 'x']], function (string $d) use (&$got): void {
                $got .= $d;
            });
            $this->fail('已经吐字了不该换');
        } catch (DeepSeekException) {
        }
        $this->assertSame('半句', $got);
        $this->assertCount(0, $this->legacy->calls);
        unset($kimi);
    }

    public function test_kimi_payload_shape(): void
    {
        config(['ai_models.providers.kimi.api_key' => 'test-kimi-key']);
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], json_encode(['model' => 'kimi-k3.1-pro', 'choices' => [['message' => ['content' => '{"a":1}'], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15, 'cached_tokens' => 4]])),
        ]));
        $stack->push(Middleware::history($history));
        $client = new DeepSeekClient([
            'provider' => 'kimi', 'label' => 'Kimi', 'api_key' => 'test-kimi-key', 'base_url' => 'https://api.moonshot.test/v1', 'api_prefix' => '',
            'model' => 'kimi-k3.1-pro', 'reasoner_model' => 'kimi-k3.1-pro', 'register_label' => false, 'effort' => 'low', 'reasoner_effort' => 'high',
            'json_mode' => true, 'allow_temperature' => false, 'timeout' => 5, 'connect_timeout' => 2, 'request_time_limit' => 60, 'max_tokens' => 8192,
            'temperature' => 0.2, 'max_attempts' => 1, 'fields_concurrency' => 2,
        ], $stack);
        $r = $client->chatJson([['role' => 'user', 'content' => 'x']], ['temperature' => 0.7, 'max_tokens' => 1000]);

        $this->assertSame(4, $r->usage->cacheHitTokens);
        $req = $history[0]['request'];
        $this->assertSame('https://api.moonshot.test/v1/chat/completions', (string) $req->getUri());
        $body = json_decode((string) $req->getBody(), true);
        $this->assertSame(1000, $body['max_completion_tokens']);
        $this->assertArrayNotHasKey('max_tokens', $body);
        $this->assertArrayNotHasKey('temperature', $body);
        $this->assertSame('low', $body['reasoning_effort']);
        $this->assertSame(['type' => 'json_object'], $body['response_format']);
        // 报错文案里的供应商名没被 Kimi 客户端改掉
        $this->assertStringNotContainsString('Kimi', DeepSeekException::missingApiKey()->getMessage());
    }

    public function test_vision_falls_back_to_zhipu_and_sends_image_parts(): void
    {
        $kimi = $this->withKimi();
        config(['ai_models.providers.zhipu.api_key' => 'test-zhipu']);
        $zhipu = new FakeDeepSeekClient(['provider' => 'zhipu', 'model' => 'glm-4.6v', 'register_label' => false]);
        $this->app->make(ModelRegistry::class)->useClient('zhipu:glm-4.6v', $zhipu);
        $kimi->pushError(DeepSeekException::http(401, 'invalid key'));
        $zhipu->pushJson(['summary' => 'ok']);

        $this->gateway()->vision(['data:image/png;base64,AAAA'], '看图');
        $msg = $zhipu->calls[0]['messages'][0];
        $this->assertSame('image_url', $msg['content'][0]['type']);
        $this->assertSame('data:image/png;base64,AAAA', $msg['content'][0]['image_url']['url']);
    }

    private function platformHeaders(bool $platform): array
    {
        config(['atomic.acl_enabled' => true]);
        Cache::put('ai_acl:level:9:5', 'super_admin', 600);
        Cache::put('ai_acl:platform:9', $platform ? 1 : 0, 600);

        return ['X-Company-Id' => '9', 'X-User-Id' => '5'];
    }

    public function test_status_page_is_platform_admin_only_and_never_leaks_keys(): void
    {
        $this->withKimi();
        $this->getJson('/api/v1/ai/models/status', $this->platformHeaders(false))->assertStatus(403);

        $res = $this->getJson('/api/v1/ai/models/status', $this->platformHeaders(true))->assertOk();
        $this->assertStringNotContainsString('test-kimi-key', $res->getContent());
        $chat = collect($res->json('data.purposes'))->firstWhere('purpose', 'chat');
        $this->assertSame('kimi:kimi-k3.1-pro', $chat['active']);
        $this->assertSame(['kimi:kimi-k3.1-pro', 'legacy'], array_column($chat['endpoints'], 'id'));

        $this->putJson('/api/v1/ai/models/chat/pin', ['endpoint' => 'legacy'], $this->platformHeaders(true))->assertOk()->assertJsonPath('data.active', 'legacy');
        $this->putJson('/api/v1/ai/models/chat/pin', ['endpoint' => 'zhipu:nope'], $this->platformHeaders(true))->assertStatus(422);
        $this->putJson('/api/v1/ai/models/chat/pin', ['endpoint' => null], $this->platformHeaders(true))->assertOk()->assertJsonPath('data.pinned', null);
    }
}
