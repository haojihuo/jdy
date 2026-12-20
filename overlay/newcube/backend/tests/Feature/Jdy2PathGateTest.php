<?php

namespace Tests\Feature;

use App\Support\Jdy2\GatewayIdentity;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * S13-1：异常路径在网关全局第一道拒掉（overlay 新增文件）。
 * 用浏览器原样的 REQUEST_URI 走完整 HTTP Kernel；Http::fake 记录有没有请求被转发出去。
 */
class Jdy2PathGateTest extends TestCase
{
    /** @var list<string> */
    private array $sent = [];

    public function createApplication()
    {
        $app = require \Illuminate\Foundation\Application::inferBasePath().'/bootstrap/app.php';
        $app->make(HttpKernel::class);
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        GatewayIdentity::flushMemo();
        Cache::flush();
        config(['tenant.enabled' => false, 'atomic.mode' => 'remote', 'atomic.users_url' => 'http://users.stub', 'atomic.company_url' => 'http://company.stub',
            'jdy2_guard.me_cache_ttl' => 0, 'jdy2_guard.me_negative_ttl' => 0, 'jdy2_guard.path_hygiene' => 'enforce',
            'jdy2_ops.url' => 'http://ops.stub', 'jdy2_ops.gateway_token' => 't', 'jdy2_ops.enforce' => 'on', 'jdy2_ops.stepup_enforce' => 'off', 'jdy2_ops.cache_ttl' => 0,
            'atomic.billing_gateway_token' => 't', 'atomic.partner_gateway_token' => 't', 'jdy2_custops.url' => 'http://down.stub', 'jdy2_custops.gateway_token' => 't',
            'jdy2_market.url' => 'http://down.stub', 'jdy2_market.gateway_token' => 't', 'jdy2_website.url' => 'http://down.stub', 'jdy2_website.gateway_token' => 't']);
        foreach (['billing', 'partner', 'market', 'custops', 'ops', 'site', 'org', 'data_factory', 'print', 'oss', 'forms', 'workflow', 'rules'] as $s) {
            config(["atomic.{$s}_url" => 'http://down.stub']);
        }
        Http::fake(function (ClientRequest $r) {
            $u = $r->url();
            if (str_contains($u, '/auth/me')) {
                return Http::response(['user_id' => 5, 'company_id' => 1, 'username' => 'u', 'identity' => '企业超级管理员', 'company_status' => 'active']);
            }
            if (str_contains($u, '/companies/me/subscription')) {
                return Http::response(['is_platform' => true, 'readonly' => false, 'status' => 'active']);
            }
            if (str_contains($u, '/staff/resolve')) {
                return Http::response(['code' => 'OK', 'data' => ['is_staff' => false]]);
            }
            $this->sent[] = $r->method().' '.$u;

            return Http::response(['code' => 'OK', 'data' => []]);
        });
    }

    private function raw(string $uri, string $method = 'GET'): \Symfony\Component\HttpFoundation\Response
    {
        $this->sent = [];
        $r = Request::create('http://localhost/', $method, server: ['HTTP_AUTHORIZATION' => 'Bearer 1|t', 'HTTP_ACCEPT' => 'application/json']);
        $r->server->set('REQUEST_URI', $uri); // create() 会按自己解析的地址覆盖，要放在后面；路径是惰性算的

        return $this->app->make(HttpKernel::class)->handle($r);
    }

    /** @return array<string, array{string}> */
    public static function bad(): array
    {
        $out = [];
        foreach ([
            '/api/v1/billing/./admin/credits', '/api/v1/billing/%2e/admin/credits', '/api/v1/billing/%2E/admin/credits', '/api/v1/billing/admin/credits/.', '/api/v1/billing/x/../admin/credits',
            '/api/v1/billing/x/%2e%2e/admin/credits', '/api/v1/./billing/admin/credits', '/./api/v1/billing/admin/credits', '/api/v1/billing//admin/credits', '/api/v1//billing/admin/credits', '//api/v1/billing/admin/credits',
            '/api/v1/billing/admin/credits//', '/api/v1/billing%2fadmin/credits', '/api/v1/billing%2Fadmin/credits', '/api/v1/billing/x%5c..%5cadmin/credits', '/api/v1/billing/x\\admin/credits',
            '/api/v1/billing;a=1/admin/credits', '/api/v1/billing/admin;x/credits', '/api/v1/billing/admin%3bx/credits', '/api/v1/billing/admin%00/credits', '/api/v1/billing/admin/credits%00', '/api/v1/billing/admin%0d%0a/credits', '/api/v1/billing/admin%7f',
            '/api/v1/billing/%252e/admin/credits', '/api/v1/billing/%25%32%65/admin', '/api/v1/billing%252fadmin/credits', '/api/v1/billing/%c0%ae/admin', '/api/v1/billing/%e0%80%ae/admin', '/api/v1/billing/%ff/admin',
            '/api/v1/billing/%61dmin/credits', '/api/v1/%62illing/admin/credits', '/api/v1/billing/ad%6din/credits', '/api/v1/billing/ad%6Din/credits', '/api/v1/pla%6es/5', '/api/v1/data%2dfactory/x', '/api/v1/a%5fb', '/api/v1/billing/%ef%bc%8e/admin', '/api/v1/billing%ef%bc%8fadmin/credits', '/api/v1/billing/%ef%bd%81dmin/credits', '/api/v1/billing/．/admin/credits',
            '/api/v1/billing/%20admin/credits', '/api/v1/billing/admin%20/credits', '/api/v1/billing/%09admin/credits', '/api/v1/billing/%c2%a0admin/credits', '/api/v1/billing/%e3%80%80admin', '/api/v1/billing/.%20/admin', '/api/v1/billing/ad%e2%80%8bmin/credits',
            '/api/v1/billing/admin/credits%3Fx=1', '/api/v1/billing/admin%23/credits', '/index.php/api/v1/billing/admin/credits', '/api/v1/billing/%zz/admin', '/api/v1/billing/%c2%85admin',
        ] as $u) {
            $out[$u] = [$u];
        }

        return $out;
    }

    #[DataProvider('bad')]
    public function test_abnormal_path_is_rejected_before_any_guard_or_bridge(string $uri): void
    {
        foreach (['GET', 'POST'] as $m) {
            $res = $this->raw($uri, $m);
            $this->assertSame([], $this->sent, $m.' 不应有请求转发到下游');
            $this->assertSame(400, $res->getStatusCode(), $m.' '.$uri);
            $this->assertSame('BAD_PATH', json_decode((string) $res->getContent(), true)['code'] ?? null);
        }
    }

    /** @return array<string, array{string}> */
    public static function good(): array
    {
        $out = [];
        foreach ([
            '/api/v1/billing/wallet', '/api/v1/billing/wallet/', '/api/v1/billing/orders/OR20261216-0001', '/api/v1/forms/a..b', '/api/v1/files/v1.2.pdf', '/api/v1/files/.hidden', '/api/v1/files/a.b..c.tar.gz', '/api/v1/files/...',
            '/api/v1/files/%E5%90%88%E5%90%8C%EF%BC%882026%EF%BC%89.pdf', '/api/v1/files/合同（终稿）.pdf', '/api/v1/files/%E5%91%8A%E7%9F%A5%EF%BC%8C%E8%AF%B7%E7%9C%8B%EF%BC%9A%E4%B8%80.docx', '/api/v1/files/my%20file.pdf', '/api/v1/files/100%25.pdf',
            '/api/v1/files/a%2Bb.pdf', '/api/v1/files/a+b.pdf', '/api/v1/files/a%40b%2Cc%28d%29%21.pdf', '/api/v1/files/a%3Ab', '/api/v1/files/a~b%7Ec', '/api/v1/files/%F0%9F%98%80.png', '/api/v1/files/%C3%A9t%C3%A9.txt', '/api/v1/files/第一章……完.pdf',
            '/api/v1/x?next=%2Fa%2F..%2Fb%3Fc%3D1%3B&u=http%3A%2F%2Fa//b/./c&z=%00%ff%252e', '/storage/%EF%BC%A1%EF%BC%A2%EF%BC%8E.pdf', '/', '/up',
        ] as $u) {
            $out[$u] = [$u];
        }

        return $out;
    }

    #[DataProvider('good')]
    public function test_normal_address_is_not_blocked(string $uri): void
    {
        $this->assertStringNotContainsString('BAD_PATH', (string) $this->raw($uri)->getContent());
    }

    /** S13-1 的原始复现：普通地址要权限点（403），塞了 /./ 的同一地址不能到下游 */
    public function test_ops_permission_cannot_be_skipped_with_dot_segment(): void
    {
        $this->assertSame(403, $this->raw('/api/v1/billing/admin/credits')->getStatusCode());
        $this->assertSame([], $this->sent);
        $this->assertSame(400, $this->raw('/api/v1/billing/./admin/credits')->getStatusCode());
        $this->assertSame([], $this->sent);
    }

    public function test_switch_log_only_and_off(): void
    {
        foreach (['log', 'off'] as $mode) {
            config(['jdy2_guard.path_hygiene' => $mode]);
            $this->assertStringNotContainsString('BAD_PATH', (string) $this->raw('/api/v1/billing/%61bc')->getContent(), $mode);
        }
    }

    public function test_gate_is_the_first_global_middleware(): void
    {
        $k = $this->app->make(HttpKernel::class);
        $this->assertSame(\App\Http\Middleware\Jdy2PathGate::class, $k->getGlobalMiddleware()[0]);
    }
}
