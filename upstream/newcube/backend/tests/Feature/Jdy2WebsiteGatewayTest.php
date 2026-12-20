<?php

namespace Tests\Feature;

use App\Support\Jdy2\GatewayIdentity;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 企业官网 S1：网关 WebsiteBridge（overlay 新增文件）—— /api/v1/website/* 与 /api/v1/website-admin/* 转发 site-service。
 *
 * 跑法（网关目录下）：php vendor/bin/phpunit --filter Jdy2WebsiteGatewayTest
 * Http::fake 假装 users / company / site，不连任何真服务。平台企业 1；普通企业 12；用户 5。
 */
class Jdy2WebsiteGatewayTest extends TestCase
{
    private const AUTH = ['Authorization' => 'Bearer 1|website-test', 'Accept' => 'application/json'];

    private const GW_TOKEN = 'site-gw-test-token-0001';

    /** @var list<ClientRequest> */
    private array $siteCalls = [];

    /** site 的假响应：null = 连不上 */
    private ?array $siteReply = null;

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
        GatewayIdentity::flushMemo();
        Cache::flush();
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
            'atomic.rules_url' => 'http://rules.stub',
            'atomic.billing_url' => 'http://billing.stub',
            'atomic.billing_gateway_token' => '',
            'atomic.billing_internal_token' => '',
            'jdy2_guard.me_cache_ttl' => 0,
            'jdy2_guard.me_negative_ttl' => 0,
            'jdy2_website.enabled' => true,
            'jdy2_website.url' => 'http://site.stub',
            'jdy2_website.gateway_token' => self::GW_TOKEN,
        ]);
        $this->siteReply = ['status' => 200, 'body' => ['code' => 'OK', 'message' => 'ok', 'data' => ['id' => 1]], 'headers' => []];
    }

    private function fake(int $companyId = 12, string $identity = '管理员', bool $platform = false): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory(app('events')));
        GatewayIdentity::flushMemo();
        Cache::flush();
        $this->siteCalls = [];
        Http::fake(function (ClientRequest $request) use ($companyId, $identity, $platform) {
            $url = $request->url();
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response(['user_id' => 5, 'company_id' => $companyId, 'username' => 'u', 'identity' => $identity, 'company_status' => 'active'], 200);
            }
            if (str_contains($url, 'company.stub') && str_contains($url, '/companies/me/subscription')) {
                return Http::response(['is_platform' => $platform, 'readonly' => false, 'status' => 'active'], 200);
            }
            if (str_contains($url, 'company.stub') && str_contains($url, '/admin-perm/effective')) {
                $level = $identity === '企业超级管理员' ? 'super_admin' : ($identity === '管理员' ? 'admin' : 'employee');

                return Http::response(['permission_level' => $level, 'perm_keys' => []], 200);
            }
            if (str_contains($url, 'site.stub')) {
                $this->siteCalls[] = $request;
                if ($this->siteReply === null) {
                    return Http::failedConnection('cURL error 7: Failed to connect');
                }
                $body = $this->siteReply['body'];

                return Http::response(is_array($body) ? $body : (string) $body, $this->siteReply['status'],
                    ($this->siteReply['headers'] ?? []) + ['Set-Cookie' => 'leak=1', 'X-Internal' => 'x']);
            }
            if (str_contains($url, 'billing.stub')) {
                return Http::response(['code' => 'OK', 'data' => []], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });
    }

    public function test_tenant_forward_rewrites_identity_headers(): void
    {
        $this->fake(12, '管理员');
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->withHeaders(self::AUTH + [
            'X-Company-Id' => '99', 'X-User-Id' => '99', 'X-Platform-Admin' => '1', 'X-Company-Role' => 'super_admin',
            'X-Site-Gateway-Token' => 'forged',
        ])->getJson('/api/v1/website/site?x=1')->assertOk()->assertJsonPath('data.id', 1)
            ->assertHeaderMissing('Set-Cookie')->assertHeaderMissing('X-Internal');

        $this->assertCount(1, $this->siteCalls);
        $r = $this->siteCalls[0];
        $this->assertSame('http://site.stub/api/v1/website/site?x=1', $r->url());
        $this->assertSame([self::GW_TOKEN], $r->header('X-Site-Gateway-Token'));
        $this->assertSame(['12'], $r->header('X-Company-Id'));
        $this->assertSame(['5'], $r->header('X-User-Id'));
        $this->assertSame([], $r->header('X-Platform-Admin'), '企业端不带平台头（浏览器伪造的也不带）');
        $this->assertSame([], $r->header('Authorization'), '用户的登录令牌不带给 site');
    }

    public function test_tenant_json_write_and_status_relayed(): void
    {
        $this->fake(12, '企业超级管理员');
        $this->siteReply = ['status' => 409, 'body' => ['code' => 'REVISION_CONFLICT', 'message' => 'x', 'data' => null]];
        $this->withHeaders(self::AUTH)->putJson('/api/v1/website/site/config', ['revision' => 3, 'config' => ['a' => 1]])
            ->assertStatus(409)->assertJsonPath('code', 'REVISION_CONFLICT');
        $this->assertSame('PUT', $this->siteCalls[0]->method());
        $this->assertSame(['revision' => 3, 'config' => ['a' => 1]], json_decode($this->siteCalls[0]->body(), true));
    }

    public function test_multipart_upload_is_rebuilt(): void
    {
        $this->fake(12, '管理员');
        $file = UploadedFile::fake()->image('logo.png', 20, 20);
        $this->withHeaders(self::AUTH)->post('/api/v1/website/assets', ['file' => $file, 'kind' => 'image', 'bad key' => 'x'])->assertOk();
        $r = $this->siteCalls[0];
        $this->assertTrue($r->isMultipart());
        $names = array_column($r->data(), 'name');
        $this->assertContains('file', $names);
        $this->assertContains('kind', $names);
        $this->assertNotContains('bad key', $names);
    }

    public function test_preview_html_keeps_sandbox_csp(): void
    {
        $this->fake(12, '管理员');
        $this->siteReply = ['status' => 200, 'body' => '<!doctype html><p>hi</p>',
            'headers' => ['Content-Type' => 'text/html; charset=UTF-8', 'Content-Security-Policy' => 'sandbox allow-scripts; default-src \'self\'']];
        $resp = $this->withHeaders(self::AUTH)->get('/api/v1/website/preview/html?page=home')->assertOk();
        $this->assertStringContainsString('sandbox', (string) $resp->headers->get('Content-Security-Policy'));
        $this->assertSame('nosniff', $resp->headers->get('X-Content-Type-Options'));
        $this->assertStringStartsWith('text/html', (string) $resp->headers->get('Content-Type'));
    }

    public function test_bad_paths_disabled_unconfigured_and_down(): void
    {
        $this->fake();
        foreach (['/api/v1/website/a/../b', '/api/v1/website/a%252e%252e/b', '/api/v1/website/a%5Cb'] as $u) {
            $code = $this->withHeaders(self::AUTH)->getJson($u)->status();
            $this->assertContains($code, [400, 404], $u);
        }
        $this->assertCount(0, $this->siteCalls);

        $this->siteReply = null;
        $this->withHeaders(self::AUTH)->getJson('/api/v1/website/site')->assertStatus(503)->assertJsonPath('code', 'SITE_UNAVAILABLE');

        config(['jdy2_website.gateway_token' => '']);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/website/site')->assertStatus(503);
        config(['jdy2_website.gateway_token' => self::GW_TOKEN, 'jdy2_website.enabled' => false]);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/website/site')->assertStatus(404);
    }

    public function test_upstream_redirect_is_not_followed(): void
    {
        $this->fake();
        $this->siteReply = ['status' => 302, 'body' => '', 'headers' => ['Location' => 'http://evil.example/']];
        $this->withHeaders(self::AUTH)->getJson('/api/v1/website/site')->assertStatus(502)->assertHeaderMissing('Location');
    }

    public function test_not_logged_in_is_401(): void
    {
        $this->fake();
        $this->getJson('/api/v1/website/site')->assertStatus(401);
        $this->getJson('/api/v1/website-admin/sites')->assertStatus(401);
        $this->assertCount(0, $this->siteCalls);
    }

    public function test_platform_admin_forwarded_with_platform_header(): void
    {
        foreach (['企业超级管理员', '管理员'] as $who) {
            $this->fake(1, $who, true);
            $this->withHeaders(self::AUTH + ['X-Platform-Admin' => '0'])->getJson('/api/v1/website-admin/sites?page=2')->assertOk();
            $this->assertCount(1, $this->siteCalls, $who);
            $r = $this->siteCalls[0];
            $this->assertSame('http://site.stub/api/v1/website-admin/sites?page=2', $r->url());
            $this->assertSame(['1'], $r->header('X-Platform-Admin'));
            $this->assertSame(['1'], $r->header('X-Company-Id'));
            $this->assertSame(['u'], $r->header('X-User-Name'));
        }
    }

    public function test_website_admin_denied_for_other_companies_and_members(): void
    {
        $this->fake(12, '企业超级管理员', false);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/website-admin/sites')->assertStatus(403);
        $this->withHeaders(self::AUTH)->postJson('/api/v1/website-admin/sites/3/status-changes', ['to' => 'offline'])->assertStatus(403);
        $this->fake(1, '企业成员', true);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/website-admin/sites')->assertStatus(403);
        $this->assertCount(0, $this->siteCalls, '一个都没转过去');
    }

    public function test_website_route_does_not_swallow_delegate_paths(): void
    {
        $this->fake();
        try {
            $route = app('router')->getRoutes()->match(\Illuminate\Http\Request::create('/api/v1/website-delegate/SD261209ABCDEFGHIJ/site', 'GET'));
            $this->assertStringNotContainsString('WebsiteBridgeController', (string) $route->getActionName());
        } catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException) {
            // 代建授权（Q3）没装时这条路由不存在，也说明没被官网桥吞掉
        }
        $route = app('router')->getRoutes()->match(\Illuminate\Http\Request::create('/api/v1/website/site', 'GET'));
        $this->assertStringContainsString('WebsiteBridgeController@tenant', (string) $route->getActionName());
    }
}
