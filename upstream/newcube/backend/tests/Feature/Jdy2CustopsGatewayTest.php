<?php

namespace Tests\Feature;

use App\Http\Middleware\InjectCustomerCenterMenu;
use App\Http\Middleware\Jdy2PlatformMenuGrouper;
use App\Providers\CustopsBridgeServiceProvider;
use App\Providers\Jdy2AdminMenuServiceProvider;
use App\Support\Jdy2\GatewayIdentity;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 平台后台 W2：客户中心网关桥（overlay 新增文件）—— /api/v1/platform/customer-center/* 转发 custops、「客户中心」菜单注入。
 *
 * 跑法（网关目录下）：php artisan test --filter=Jdy2CustopsGatewayTest
 * Http::fake 假装 users / company / custops，不连任何真服务。
 */
class Jdy2CustopsGatewayTest extends TestCase
{
    private const AUTH = ['Authorization' => 'Bearer 1|custops-test', 'Accept' => 'application/json'];

    private const GW_TOKEN = 'custops-gw-test-token-0001';

    /** @var list<ClientRequest> */
    private array $custopsCalls = [];

    /** custops 的假响应：null = 连不上 */
    private ?array $custopsReply = ['status' => 200, 'body' => ['code' => 'OK', 'message' => 'ok', 'data' => ['items' => []]]];

    /** 同 Jdy2BillingGatewayTest：按线上顺序先建 HTTP Kernel 再启动 Provider，overlay 往 api 组加的中间件才留得住 */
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
            'jdy2_guard.me_cache_ttl' => 0,
            'jdy2_guard.me_negative_ttl' => 0,
            'jdy2_custops.enabled' => true,
            'jdy2_custops.url' => 'http://custops.stub',
            'jdy2_custops.gateway_token' => self::GW_TOKEN,
        ]);
    }

    private function fakeDownstream(int $companyId = 1, string $identity = '企业超级管理员', bool $platform = true): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory(app('events')));
        GatewayIdentity::flushMemo();
        Cache::flush();
        $this->custopsCalls = [];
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
            if (str_contains($url, 'custops.stub')) {
                $this->custopsCalls[] = $request;
                if ($this->custopsReply === null) {
                    return Http::failedConnection('cURL error 7: Failed to connect');
                }

                return Http::response($this->custopsReply['body'], $this->custopsReply['status'], ['Set-Cookie' => 'leak=1']);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });
    }

    // ------------------------------------------------------------------ 转发

    public function test_forwards_with_rewritten_headers_for_platform_super_admin(): void
    {
        $this->fakeDownstream(1, '企业超级管理员', true);
        $resp = $this->withHeaders(self::AUTH + [
            'X-Company-Id' => '99', 'X-User-Id' => '99', 'X-Platform-Admin' => '0', 'X-Company-Role' => 'member',
            'X-Custops-Gateway-Token' => 'forged', 'X-Request-Id' => 'req-abc_1',
        ])->getJson('/api/v1/platform/customer-center/customers?page=2&risk=high')
            ->assertOk()->assertJsonPath('code', 'OK')->assertHeaderMissing('Set-Cookie');

        $this->assertCount(1, $this->custopsCalls);
        $req = $this->custopsCalls[0];
        $this->assertSame('http://custops.stub/api/v1/platform/customer-center/customers?page=2&risk=high', $req->url());
        $this->assertSame('GET', $req->method());
        $this->assertSame([self::GW_TOKEN], $req->header('X-Custops-Gateway-Token'));
        $this->assertSame(['1'], $req->header('X-Company-Id'));
        $this->assertSame(['5'], $req->header('X-User-Id'));
        $this->assertSame(['1'], $req->header('X-Platform-Admin'));
        // X-Request-Id 由网关签发（W1 Jdy2AuditTap 不信客户端带来的），转给 custops 的是网关这一个
        $this->assertNotSame(['req-abc_1'], $req->header('X-Request-Id'));
        $rid = (string) $resp->headers->get('X-Request-Id', '');
        if ($rid !== '') {
            $this->assertSame([$rid], $req->header('X-Request-Id'));
        }
        $this->assertSame([], $req->header('Authorization'), '用户的登录令牌不带给 custops');
    }

    public function test_admin_can_write_and_body_passes_through(): void
    {
        $this->fakeDownstream(1, '管理员', true);
        $this->withHeaders(self::AUTH)->putJson('/api/v1/platform/customer-center/customers/12/tags', ['tag_ids' => [1, 2]])->assertOk();
        $this->withHeaders(self::AUTH)->deleteJson('/api/v1/platform/customer-center/tags/3')->assertOk();
        $this->assertSame('PUT', $this->custopsCalls[0]->method());
        $this->assertSame(['tag_ids' => [1, 2]], json_decode($this->custopsCalls[0]->body(), true));
        $this->assertSame('DELETE', $this->custopsCalls[1]->method());
    }

    public function test_status_and_body_relayed(): void
    {
        $this->fakeDownstream();
        $this->custopsReply = ['status' => 404, 'body' => ['code' => 'CUSTOMER_NOT_FOUND', 'message' => 'x', 'data' => null]];
        $this->withHeaders(self::AUTH)->getJson('/api/v1/platform/customer-center/customers/999/overview')
            ->assertStatus(404)->assertJsonPath('code', 'CUSTOMER_NOT_FOUND');
    }

    public function test_forbidden_for_platform_member_and_other_company(): void
    {
        $this->fakeDownstream(1, '企业成员', true);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/platform/customer-center/customers')->assertStatus(403)->assertJsonPath('code', 'PLATFORM_ONLY');
        $this->fakeDownstream(12, '企业超级管理员', false);
        $this->withHeaders(self::AUTH + ['X-Platform-Admin' => '1', 'X-Company-Id' => '1'])
            ->getJson('/api/v1/platform/customer-center/customers')->assertStatus(403);
        $this->assertContains($this->withHeaders(self::AUTH)->getJson('/api/v1/platform/Customer-Center/customers')->status(), [403, 404]);
        $this->assertSame([], $this->custopsCalls, '无权的请求一个都不该到 custops');
    }

    public function test_requires_login(): void
    {
        Http::fake(fn () => Http::response(['message' => 'Unauthenticated.'], 401));
        $this->getJson('/api/v1/platform/customer-center/customers')->assertStatus(401);
    }

    public function test_disabled_is_404(): void
    {
        $this->fakeDownstream();
        config(['jdy2_custops.enabled' => false]);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/platform/customer-center/customers')->assertStatus(404);
        $this->assertSame([], $this->custopsCalls);
    }

    public function test_unavailable_is_503(): void
    {
        $this->fakeDownstream();
        $this->custopsReply = null;
        $this->withHeaders(self::AUTH)->getJson('/api/v1/platform/customer-center/stats')->assertStatus(503)->assertJsonPath('code', 'CUSTOPS_UNAVAILABLE');
        $this->fakeDownstream();
        config(['jdy2_custops.gateway_token' => '']);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/platform/customer-center/stats')->assertStatus(503);
        $this->assertSame([], $this->custopsCalls, '没配口令不去调');
    }

    public function test_bad_paths_are_404(): void
    {
        $this->fakeDownstream();
        foreach (['/api/v1/platform/customer-center/..%2F..%2Finternal', '/api/v1/platform/customer-center/a%252e%252e/b'] as $p) {
            $this->assertContains($this->withHeaders(self::AUTH)->getJson($p)->status(), [400, 404], $p);
        }
        $this->assertSame([], $this->custopsCalls);
    }

    // ------------------------------------------------------------------ 菜单

    private function menuRequest(int $companyId, string $identity): Request
    {
        $request = Request::create('/api/v1/users/menu', 'GET');
        $request->attributes->set('company_id', $companyId);
        $request->attributes->set('user_id', 5);
        $request->attributes->set('jdy2_me', ['user_id' => 5, 'company_id' => $companyId, 'identity' => $identity]);

        return $request;
    }

    public function test_menu_injected_for_platform_admin_only(): void
    {
        Http::fake();
        Cache::put('company_subscription_snapshot:1', ['is_platform' => true], 60);
        Cache::put('company_subscription_snapshot:12', ['is_platform' => false], 60);
        $menus = [['routeKey' => 'home'], ['routeKey' => 'platform-manage', 'children' => [['routeKey' => 'platform-manage_customer-manage']]], ['routeKey' => 'user-center']];
        $mw = new InjectCustomerCenterMenu;

        foreach (['企业超级管理员', '管理员'] as $who) {
            GatewayIdentity::flushMemo();
            $out = $mw->handle($this->menuRequest(1, $who), fn () => new JsonResponse(['menus' => $menus]))->getData(true)['menus'];
            $this->assertSame(['platform-manage_customer-manage', 'platform-manage_customer-center', 'platform-manage_data-release', 'platform-manage_system-trash'], array_column($out[1]['children'], 'routeKey'));
            $again = $mw->handle($this->menuRequest(1, $who), fn () => new JsonResponse(['menus' => $out]))->getData(true)['menus'];
            $this->assertCount(4, $again[1]['children'], '再过一遍不重复');
        }
        GatewayIdentity::flushMemo();
        $this->assertSame($menus, $mw->handle($this->menuRequest(1, '企业成员'), fn () => new JsonResponse(['menus' => $menus]))->getData(true)['menus']);
        GatewayIdentity::flushMemo();
        $this->assertSame($menus, $mw->handle($this->menuRequest(12, '企业超级管理员'), fn () => new JsonResponse(['menus' => $menus]))->getData(true)['menus']);
        config(['jdy2_custops.enabled' => false]);
        GatewayIdentity::flushMemo();
        $this->assertSame($menus, $mw->handle($this->menuRequest(1, '企业超级管理员'), fn () => new JsonResponse(['menus' => $menus]))->getData(true)['menus']);
    }

    public function test_menu_grouped_first_in_g_customer(): void
    {
        Http::fake();
        Cache::put('company_subscription_snapshot:1', ['is_platform' => true], 60);
        $menus = [['routeKey' => 'platform-manage', 'children' => [['routeKey' => 'platform-manage_customer-manage'], ['routeKey' => 'platform-manage_contract-list']]]];
        $out = (new InjectCustomerCenterMenu)->handle($this->menuRequest(1, '企业超级管理员'), fn () => new JsonResponse(['menus' => $menus]))->getData(true)['menus'];
        $conf = config('jdy2_platform_menu');
        $conf['enabled'] = true;
        $pm = Jdy2PlatformMenuGrouper::group($out, $conf)[0]['children'];
        $g = array_values(array_filter($pm, fn ($n) => ($n['routeKey'] ?? '') === 'platform-manage_g-customer'));
        $this->assertCount(1, $g);
        $this->assertSame(['platform-manage_customer-center', 'platform-manage_data-release', 'platform-manage_customer-manage', 'platform-manage_system-trash', 'platform-manage_contract-list'], array_column($g[0]['children'], 'routeKey'));
        $this->assertEmpty(array_filter($pm, fn ($n) => ($n['routeKey'] ?? '') === 'platform-manage_g-other'));
    }

    public function test_menu_key_registered_first_in_g_customer(): void
    {
        $items = null;
        foreach ((array) config('jdy2_platform_menu.groups') as $g) {
            if (($g['key'] ?? '') === 'platform-manage_g-customer') {
                $items = $g['items'];
            }
        }
        $this->assertIsArray($items);
        $this->assertSame('platform-manage_customer-center', $items[0]);
    }

    public function test_menu_injector_order_on_real_app(): void
    {
        /** @var Router $router */
        $router = $this->app->make(Router::class);
        $check = function () use ($router): void {
            $api = array_values($router->getMiddlewareGroups()['api'] ?? []);
            $i = array_search(InjectCustomerCenterMenu::class, $api, true);
            $g = array_search(Jdy2PlatformMenuGrouper::class, $api, true);
            $this->assertNotFalse($i, 'InjectCustomerCenterMenu 应已挂进 api 组');
            $this->assertCount(1, array_keys($api, InjectCustomerCenterMenu::class, true));
            $this->assertNotFalse($g);
            $this->assertGreaterThan($g, $i, 'InjectCustomerCenterMenu 必须在 Grouper 内层（先注入、后分组）');
        };
        $check();
        Jdy2AdminMenuServiceProvider::place($router);
        $check();
        CustopsBridgeServiceProvider::place($router);
        $check();
    }

    public function test_route_registered_and_guarded(): void
    {
        $found = false;
        foreach ($this->app->make(Router::class)->getRoutes() as $route) {
            if ($route->uri() === 'api/v1/platform/customer-center/{path?}') {
                $found = true;
                $this->assertContains('users.service.token.auth', $route->gatherMiddleware());
            }
        }
        $this->assertTrue($found);
    }

    // ------------------------------------------------------------------ 上游直改接口停用

    public function test_direct_customer_edits_are_blocked(): void
    {
        $this->fakeDownstream(1, '企业超级管理员', true);
        foreach ([['POST', 'change-plan'], ['POST', 'extend-period'], ['PUT', 'suspend'], ['PUT', 'restore']] as [$method, $action]) {
            $this->withHeaders(self::AUTH)->json($method, '/api/v1/platform/customers/14/'.$action, ['plan_id' => 3])
                ->assertStatus(403)->assertJsonPath('code', 'CUSTOMER_REVIEW_REQUIRED');
        }
        Http::assertNotSent(fn (ClientRequest $r): bool => str_contains($r->url(), '/customers/14/'));
    }

    public function test_direct_edit_lock_leaves_other_customer_calls_alone(): void
    {
        $this->fakeDownstream(1, '企业超级管理员', true);
        foreach ([['GET', '14/change-logs'], ['GET', '14/status-logs'], ['PUT', '14/follow-up'], ['GET', 'summary']] as [$method, $path]) {
            $resp = $this->withHeaders(self::AUTH)->json($method, '/api/v1/platform/customers/'.$path);
            $this->assertNotSame('CUSTOMER_REVIEW_REQUIRED', $resp->json('code'), $path);
        }
    }

    public function test_direct_edit_lock_can_be_switched_off(): void
    {
        config(['jdy2_custops.direct_edit_lock' => false]);
        $this->fakeDownstream(1, '企业超级管理员', true);
        $resp = $this->withHeaders(self::AUTH)->postJson('/api/v1/platform/customers/14/change-plan', ['plan_id' => 3]);
        $this->assertNotSame('CUSTOMER_REVIEW_REQUIRED', $resp->json('code'));
    }
}
