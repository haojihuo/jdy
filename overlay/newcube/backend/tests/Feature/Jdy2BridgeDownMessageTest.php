<?php

namespace Tests\Feature;

use App\Support\Jdy2\GatewayIdentity;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 自定义页面、单据生成、微信三个转发：上游连不上、超时、自己报 500 时给大白话；正常返回一个字都不动。
 * 以前方法只声明返回 Response，里面返回 JsonResponse，类型对不上，用户看到「Server Error」。
 *
 * 跑法（网关目录下）：php artisan test --filter=Jdy2BridgeDownMessageTest
 */
class Jdy2BridgeDownMessageTest extends TestCase
{
    private const AUTH = ['Authorization' => 'Bearer 1|bridge-down-test', 'Accept' => 'application/json'];

    private const WX_DOWN = '微信服务暂时连不上，请稍后再试。';

    /** 先建 HTTP Kernel 再启动 Provider，overlay 往 api 组加的中间件才留得住 */
    public function createApplication()
    {
        $app = require \Illuminate\Foundation\Application::inferBasePath().'/bootstrap/app.php';
        $app->make(\Illuminate\Contracts\Http\Kernel::class);
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.debug' => false,
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
            'atomic.rules_url' => 'http://rules.stub',
            'atomic.page_url' => 'http://page.stub',
            'atomic.page_internal_token' => 'page-gw-token',
            'atomic.docgen_url' => 'http://docgen.stub',
            'jdy2_guard.docgen_gateway_token' => 'docgen-gw-token',
            'atomic.company_timeout' => 1,
            'jdy2_guard.me_cache_ttl' => 0,
            'jdy2_guard.me_negative_ttl' => 0,
        ]);
    }

    /** $up 收到发往三个上游的请求：返回假的应答，或返回 null 让它真的连出去 */
    private function upstream(callable $up): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory(app('events')));
        GatewayIdentity::flushMemo();
        Cache::flush();
        Http::fake(function (ClientRequest $request) use ($up) {
            $url = $request->url();
            if (str_contains($url, '/auth/me')) {
                return Http::response(['user_id' => 5, 'company_id' => 12, 'username' => 'u', 'identity' => '企业超级管理员', 'company_status' => 'active'], 200);
            }
            if (str_contains($url, '/companies/me/subscription')) {
                return Http::response(['is_platform' => false, 'readonly' => false, 'status' => 'active', 'exempt' => true], 200);
            }
            if (str_contains($url, '/admin-perm/effective')) {
                return Http::response(['permission_level' => 'super_admin', 'perm_keys' => []], 200);
            }

            return preg_match('#/api/v1/(?:pages|docgen|weixin)(?:/|\?|$)#', $url) === 1 ? $up($request) : Http::response([], 200);
        });
    }

    /** @return array<string, array{string, string, string, string, string}> 方法、地址、配置名、连不上的话、上游出错的话 */
    public static function calls(): array
    {
        $page = ['atomic.page_url', '自定义页面服务暂时连不上，请稍后再试。', '自定义页面服务出了点问题，请稍后再试。'];
        $doc = ['atomic.docgen_url', '单据生成服务暂时连不上，请稍后再试。', '单据生成服务出了点问题，请稍后再试。'];
        $wx = ['atomic.company_url', self::WX_DOWN, '微信服务出了点问题，请稍后再试。'];

        return [
            '页面 读' => ['GET', '/api/v1/pages/7?x=1', ...$page],
            '页面 取数' => ['POST', '/api/v1/pages/7/query', ...$page],
            '页面 改' => ['PUT', '/api/v1/pages/7', ...$page],
            '单据 读' => ['GET', '/api/v1/docgen/rules', ...$doc],
            '单据 建' => ['POST', '/api/v1/docgen/rules', ...$doc],
            '微信 读' => ['GET', '/api/v1/weixin/config', ...$wx],
            '微信 改' => ['PUT', '/api/v1/weixin/config', ...$wx],
            '微信 绑定确认' => ['POST', '/api/v1/weixin/member-bind/confirm', ...$wx],
        ];
    }

    private function check(\Illuminate\Testing\TestResponse $r, int $status, string $message): void
    {
        $r->assertStatus($status)->assertJsonPath('message', $message);
        $this->assertMatchesRegularExpression('/^[A-Z_]+$/', (string) $r->json('code'));
        $this->assertDoesNotMatchRegularExpression('#https?:|\.stub|127\.0\.0\.1|localhost|cURL|Server Error|/api/#i', (string) json_encode($r->json(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('calls')]
    public function test_upstream_refuses_connection(string $method, string $uri, string $key, string $down): void
    {
        config([$key => 'http://127.0.0.1:1']); // 真的去连一个没人听的端口
        $this->upstream(fn () => null);
        $this->check($this->withHeaders(self::AUTH)->json($method, $uri, ['a' => 1]), 502, $down);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('calls')]
    public function test_upstream_times_out(string $method, string $uri, string $key, string $down): void
    {
        if ($key === 'atomic.company_url') { // 等待时间能配成 1 秒：真的连上一个不应答的端口
            $srv = stream_socket_server('tcp://127.0.0.1:0');
            config([$key => 'http://'.stream_socket_get_name($srv, false)]);
            $this->upstream(fn () => null);
        } else { // 等待时间写死 60 秒，用同一种异常代替
            $this->upstream(fn (ClientRequest $q) => throw new ConnectionException('cURL error 28: Operation timed out after 60001 milliseconds for '.$q->url()));
        }
        $this->check($this->withHeaders(self::AUTH)->json($method, $uri, ['a' => 1]), 502, $down);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('calls')]
    public function test_upstream_500_without_a_readable_message(string $method, string $uri, string $key, string $down, string $broken): void
    {
        foreach (['{"message":"Server Error"}', '<html><h1>500</h1></html>', '', '{"message":"连不上 http://10.0.0.8:9207/x"}', '{"message":"保存失败 SQLSTATE[HY000]"}'] as $body) {
            $this->upstream(fn () => Http::response($body, 500));
            $this->check($this->withHeaders(self::AUTH)->json($method, $uri, ['a' => 1]), 500, $broken);
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('calls')]
    public function test_everything_else_is_passed_through_untouched(string $method, string $uri): void
    {
        $cases = [
            [200, "{\"items\": [1, 2.50],\n \"n\":\"中文\\/\\u4e2d\",\"e\":{}}"], [201, '{"id":9}'], [204, ''], [200, ''], [404, '{"message":"No query results"}'],
            [422, '{"code":"VALIDATION_FAILED","message":"请求参数不完整或格式不对：name"}'], [403, '{"message":"没有权限"}'], [429, '{"message":"操作太频繁，请稍后再试"}'],
            [502, '{"message":"Bad Gateway"}'], [503, '{"code":"BUSY","message":"busy"}'], [500, '{"code":"PAGE_BUILD_FAILED","message":"页面编译没有成功，请检查第 3 行"}'],
        ];
        foreach ($cases as [$status, $body]) {
            $this->upstream(fn () => Http::response($body, $status, ['Content-Type' => 'application/json', 'Retry-After' => '7']));
            $r = $this->withHeaders(self::AUTH)->json($method, $uri, ['a' => 1]);
            $this->assertSame([$status, $body], [$r->status(), $r->getContent()]);
            $status === 204 || $this->assertStringStartsWith('application/json', (string) $r->headers->get('Content-Type'));
            str_contains($uri, 'weixin') || $this->assertSame('7', $r->headers->get('Retry-After'));
        }
    }

    public function test_refused_addresses(): void
    {
        $this->upstream(fn () => Http::response(['ok' => true], 200));
        foreach (['callback/x', 'domain-verify/file/a/b'] as $p) {
            $r = $this->withHeaders(self::AUTH)->getJson('/api/v1/weixin/'.$p)->assertStatus(404);
            $this->assertSame('这个地址不存在', $r->json('message'));
        }
        config(['atomic.page_internal_token' => '', 'jdy2_guard.docgen_gateway_token' => '', 'atomic.docgen_internal_token' => '']);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/pages/7')->assertStatus(503)->assertJsonPath('message', '自定义页面服务还没有配置好。');
        $this->withHeaders(self::AUTH)->getJson('/api/v1/docgen/rules')->assertStatus(503)->assertJsonPath('message', '单据生成服务还没有配置好。');
    }

    /** 微信服务器来调的两个：正常返回不变 */
    public function test_public_weixin_entries_unchanged(): void
    {
        $this->upstream(fn () => Http::response('<xml>ok</xml>', 200, ['Content-Type' => 'text/xml']));
        $r = $this->call('POST', '/api/v1/weixin/callback?signature=1', [], [], [], ['CONTENT_TYPE' => 'text/xml'], '<xml/>');
        $this->assertSame([200, '<xml>ok</xml>'], [$r->status(), $r->getContent()]);
        $this->upstream(fn () => Http::response('abc123', 200));
        $this->assertSame('abc123', $this->get('/api/v1/weixin/domain-verify/file/MP_verify_x.txt')->getContent());
    }
}
