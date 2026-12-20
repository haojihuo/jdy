<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\MarketBridgeController;
use App\Http\Middleware\AuthenticateWithUsersServiceToken;
use App\Http\Middleware\EnforceBillingFeatures;
use App\Http\Middleware\EnforceMarketLicense;
use App\Http\Middleware\InjectMarketMenus;
use App\Http\Middleware\InjectPartnerMenus;
use App\Http\Middleware\MarketSystemAppsDecorator;
use App\Providers\MarketBridgeServiceProvider;
use App\Support\Jdy2\GatewayIdentity;
use App\Support\Jdy2\MarketClient;
use App\Support\Jdy2\SystemTargetResolver;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * 应用市场 MG 包：网关转发、菜单注入、运行时授权闸门、系统列表装饰、platform-info、cache-bust（overlay 新增文件）。
 *
 * 跑法（网关目录下）：php vendor/bin/phpunit tests/Feature/MarketGatewayTest.php
 * 下游（users / company / market / docgen）全部 Http::fake，不连库。
 */
class MarketGatewayTest extends TestCase
{
    private const AUTH = ['Authorization' => 'Bearer 1|market-test', 'Accept' => 'application/json'];

    /** @var list<ClientRequest> */
    private array $marketCalls = [];

    /** @var array<string, mixed>|null 假 market 的 runtime-snapshot 应答（data 部分）；null = 500 */
    private ?array $snapshot = ['version' => 1, 'systems' => [], 'tools' => []];

    /** @var array<string, mixed>|null 假 market 的 menu-context 应答 */
    private ?array $menuCtx = null;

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
            'atomic.forms_url' => 'http://forms.stub',
            'atomic.docgen_url' => 'http://docgen.stub',
            'jdy2_guard.docgen_gateway_token' => 'dg-token',
            'atomic.billing_url' => 'http://billing.stub',
            'atomic.billing_internal_token' => '',
            'atomic.partner_internal_token' => '',
            'jdy2_market.url' => 'http://market.stub',
            'jdy2_market.gateway_token' => 'mgw-token',
            'jdy2_market.internal_token' => 'mint-token',
            'jdy2_market.license_enforce' => 'on',
            'jdy2_guard.me_cache_ttl' => 0,
            'jdy2_guard.me_negative_ttl' => 0,
        ]);
    }

    private function fakeDownstream(int $companyId = 12, int $userId = 5, string $identity = '企业超级管理员', bool $platform = false): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory(app('events')));
        GatewayIdentity::flushMemo();
        Http::fake(function (ClientRequest $request) use ($companyId, $userId, $identity, $platform) {
            $url = $request->url();
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response(['user_id' => $userId, 'company_id' => $companyId, 'username' => 'u', 'identity' => $identity, 'company_status' => 'active'], 200);
            }
            if (str_contains($url, 'company.stub') && str_contains($url, '/companies/me/subscription')) {
                return Http::response(['is_platform' => $platform, 'readonly' => false, 'status' => 'active'], 200);
            }
            if (str_contains($url, 'company.stub') && str_contains($url, '/admin-perm/effective')) {
                return Http::response(['permission_level' => 'employee', 'perm_keys' => []], 200);
            }
            if (str_contains($url, 'market.stub')) {
                $this->marketCalls[] = $request;
                if (str_contains($url, '/internal/market/runtime-snapshot')) {
                    return $this->snapshot === null
                        ? Http::response('down', 500)
                        : Http::response(['code' => 'OK', 'data' => $this->snapshot], 200);
                }
                if (str_contains($url, '/internal/market/menu-context')) {
                    return $this->menuCtx === null ? Http::response('down', 500) : Http::response(['code' => 'OK', 'data' => $this->menuCtx], 200);
                }

                return Http::response(['code' => 'OK', 'message' => 'ok', 'data' => ['echo' => true]], 200);
            }
            if (str_contains($url, 'docgen.stub') && str_contains($url, '/internal/market/docgen/resolve')) {
                return Http::response(['code' => 'OK', 'data' => ['source_system_id' => 7, 'target_system_id' => 8]], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });
    }

    private function forwards(): array
    {
        return array_values(array_filter($this->marketCalls, fn (ClientRequest $r) => ! str_contains($r->url(), '/internal/market/')));
    }

    // ================================================================== 转发

    public function test_forward_overwrites_spoofed_headers(): void
    {
        $this->fakeDownstream(12, 5, '管理员');
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->withHeaders(self::AUTH + [
            'X-Company-Id' => '999', 'X-User-Id' => '888', 'X-Company-Role' => 'super_admin', 'X-Platform-Admin' => '1',
            'X-Market-Gateway-Token' => 'forged', 'X-Market-Internal-Token' => 'forged',
        ])->getJson('/api/v1/market/products/abc?x=1')->assertOk()->assertJson(['code' => 'OK']);

        $calls = $this->forwards();
        $this->assertCount(1, $calls);
        $r = $calls[0];
        $this->assertSame('http://market.stub/api/v1/market/products/abc?x=1', $r->url());
        $this->assertSame(['12'], $r->header('X-Company-Id'));
        $this->assertSame(['5'], $r->header('X-User-Id'));
        $this->assertSame(['admin'], $r->header('X-Company-Role'));
        $this->assertSame(['0'], $r->header('X-Platform-Admin'));
        $this->assertSame(['mgw-token'], $r->header('X-Market-Gateway-Token'));
        $this->assertFalse($r->hasHeader('X-Market-Internal-Token'));
    }

    public function test_admin_requires_platform_admin(): void
    {
        $this->fakeDownstream(12, 5, '企业超级管理员', false);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/market/admin/products')->assertStatus(403)->assertJson(['code' => 'PLATFORM_ONLY']);
        $this->assertSame([], $this->forwards());

        $this->fakeDownstream(1, 5, '企业超级管理员', true);
        $this->withHeaders(self::AUTH)->postJson('/api/v1/market/admin/products/9/force-delist', ['reason' => 'x'])->assertOk();
        $r = $this->forwards()[0];
        $this->assertSame('http://market.stub/api/v1/market/admin/products/9/force-delist', $r->url());
        $this->assertSame(['1'], $r->header('X-Platform-Admin'));
    }

    public function test_internal_and_traversal_paths_are_404_and_unconfigured_is_503(): void
    {
        $this->fakeDownstream();
        $this->withHeaders(self::AUTH)->getJson('/api/v1/market/internal/menu-context')->assertStatus(404);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/market/a/%2e%2e/b')->assertStatus(400)->assertJsonPath('code', 'BAD_PATH'); // S13-1：最前面就拒绝
        config(['jdy2_guard.path_hygiene' => 'off']); // 关掉最前面那道，原来的守卫自己也要拒绝
        $this->withHeaders(self::AUTH)->getJson('/api/v1/market/a/%2e%2e/b')->assertStatus(404);
        config(['jdy2_guard.path_hygiene' => 'enforce']);
        $this->assertSame([], $this->forwards());

        config(['jdy2_market.gateway_token' => '']);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/market/home')->assertStatus(503)
            ->assertJson(['code' => 'UPSTREAM_UNAVAILABLE', 'data' => ['service' => 'market-service']]);
    }

    public function test_unauthenticated_is_rejected(): void
    {
        $this->fakeDownstream();
        $this->getJson('/api/v1/market/home')->assertStatus(401);
        $this->getJson('/api/v1/market/platform-info')->assertStatus(401);
        $this->assertSame([], $this->forwards());
    }

    /** F3：官网素材公开截图免登录转发，只放行图片；其他 market 路径照旧要登录 */
    public function test_public_site_item_shot_is_served_without_login_and_only_images(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory(app('events')));
        $calls = [];
        Http::fake(function (ClientRequest $request) use (&$calls) {
            $calls[] = $request;
            if (str_contains($request->url(), '/shots/1')) {
                return Http::response("\x89PNG\r\n\x1a\nxx", 200, ['Content-Type' => 'image/png', 'Set-Cookie' => 'x=1']);
            }
            if (str_contains($request->url(), '/shots/2')) {
                return Http::response('<svg onload=alert(1)>', 200, ['Content-Type' => 'image/svg+xml']);
            }

            return Http::response(['code' => 'NOT_FOUND'], 404);
        });
        $res = $this->get('/api/v1/market/public/site-items/com.p4.39fec7ed48/shots/1');
        $res->assertOk();
        $this->assertSame('image/png', $res->headers->get('Content-Type'));
        $this->assertSame('nosniff', $res->headers->get('X-Content-Type-Options'));
        $this->assertNull($res->headers->get('Set-Cookie'));
        $this->assertSame('http://market.stub/api/v1/market/public/site-items/com.p4.39fec7ed48/shots/1', $calls[0]->url());
        $this->assertSame(['mgw-token'], $calls[0]->header('X-Market-Gateway-Token'));
        $this->assertFalse($calls[0]->hasHeader('X-Company-Id'));
        // 非图片类型不放行
        $this->get('/api/v1/market/public/site-items/com.p4.39fec7ed48/shots/2')->assertStatus(404);
        // 上游 404 → 404
        $this->get('/api/v1/market/public/site-items/nope/shots/3')->assertStatus(404);
        // 只开这一条形状：别的 public 路径仍走登录通配
        $this->getJson('/api/v1/market/public/site-items/com.p4.39fec7ed48')->assertStatus(401);
        $this->getJson('/api/v1/market/public/site-items/a..b/shots/1')->assertStatus(404);
    }

    public function test_delegate_session_is_forbidden(): void
    {
        $this->fakeDownstream();
        $c = app(MarketBridgeController::class);
        foreach (['home', 'orders', 'admin/products', 'platform-info'] as $p) {
            $req = Request::create('/api/v1/market/'.$p, 'GET');
            $req->attributes->add(['company_id' => 12, 'user_id' => 5, 'jdy2_delegate' => ['delegation_id' => 3, 'real_user_id' => 99]]);
            $res = $c->enterprise($req, $p);
            $this->assertSame(403, $res->getStatusCode(), $p);
            $this->assertSame('DELEGATE_FORBIDDEN', json_decode($res->getContent(), true)['code'], $p);
        }
        $this->assertSame([], $this->forwards());
    }

    // ================================================================== platform-info / cache-bust

    public function test_platform_info_for_user_and_installer(): void
    {
        $this->fakeDownstream();
        $this->withHeaders(self::AUTH)->getJson('/api/v1/market/platform-info')->assertOk()
            ->assertJsonPath('data.platform_version', '1.0.0')->assertJsonPath('data.schema_version', '1');

        $this->flushHeaders();
        $this->getJson('/api/v1/internal/market/platform-info')->assertStatus(404);
        $this->withHeaders(['X-Market-Internal-Token' => 'nope'])->getJson('/api/v1/internal/market/platform-info')->assertStatus(404);
        $this->withHeaders(['X-Market-Internal-Token' => 'mint-token'])->getJson('/api/v1/internal/market/platform-info')->assertOk()
            ->assertJsonPath('code', 'OK');
        $this->flushHeaders();
        $this->withHeaders(['X-Market-Internal-Token' => 'mint-token', 'X-Forwarded-For' => '1.2.3.4'])->getJson('/api/v1/internal/market/platform-info')->assertStatus(404);
    }

    public function test_cache_bust_requires_token_and_invalidates_snapshot(): void
    {
        $this->fakeDownstream();
        $this->snapshot = ['version' => 1, 'systems' => ['7' => ['state' => 'ACTIVE', 'mode' => 'COPY']], 'tools' => []];
        $this->assertSame('ACTIVE', MarketClient::runtimeSnapshot(12)['systems'][7]['state']);
        $this->snapshot = ['version' => 2, 'systems' => ['7' => ['state' => 'SUSPENDED', 'mode' => 'COPY']], 'tools' => []];
        $this->assertSame('ACTIVE', MarketClient::runtimeSnapshot(12)['systems'][7]['state'], '60 秒内用缓存');

        $this->postJson('/api/v1/internal/market/cache-bust', ['company_id' => 12])->assertStatus(404);
        $this->withHeaders(['X-Market-Internal-Token' => 'mint-token', 'X-Real-IP' => '1.1.1.1'])->postJson('/api/v1/internal/market/cache-bust', ['company_id' => 12])->assertStatus(404);
        $this->flushHeaders();
        $this->withHeaders(['X-Market-Internal-Token' => 'mint-token'])->postJson('/api/v1/internal/market/cache-bust', [])->assertStatus(422);
        $this->withHeaders(['X-Market-Internal-Token' => 'mint-token'])->postJson('/api/v1/internal/market/cache-bust', ['company_id' => 12])->assertOk();

        $this->assertSame('SUSPENDED', MarketClient::runtimeSnapshot(12)['systems'][7]['state']);
    }

    public function test_cache_bust_404_when_token_not_configured(): void
    {
        config(['jdy2_market.internal_token' => '']);
        $this->withHeaders(['X-Market-Internal-Token' => ''])->postJson('/api/v1/internal/market/cache-bust', ['company_id' => 12])->assertStatus(404);
    }

    // ================================================================== 挂载顺序

    public function test_middleware_placement(): void
    {
        /** @var Router $router */
        $router = app(Router::class);
        $api = $router->getMiddlewareGroups()['api'];
        $this->assertContains(EnforceMarketLicense::class, $api);
        $this->assertContains(MarketSystemAppsDecorator::class, $api);
        $m = array_search(InjectMarketMenus::class, $api, true);
        $p = array_search(InjectPartnerMenus::class, $api, true);
        $this->assertNotFalse($m);
        if ($p !== false) {
            $this->assertLessThan($p, $m, '市场菜单要在伙伴菜单外层（响应阶段在它之后）');
        }
        $prio = $router->middlewarePriority;
        $e = array_search(EnforceMarketLicense::class, $prio, true);
        $this->assertNotFalse($e);
        foreach ([EnforceBillingFeatures::class, 'App\\Http\\Middleware\\Jdy2DelegationGuard', 'App\\Http\\Middleware\\Jdy2DelegationDesignLock', 'App\\Http\\Middleware\\Jdy2AuthenticateWithUsersServiceToken'] as $cls) {
            $at = array_search($cls, $prio, true);
            if ($at !== false) {
                $this->assertGreaterThan($at, $e, $cls.' 要排在闸门之前');
            }
        }
    }

    /** ME（MD 复核 P2）：subscription.write.guard 进 priority —— 鉴权之后、EnforceBillingFeatures / 委托闸门 / 设计锁 / 市场闸门之前（契约 §6.1-3） */
    public function test_subscription_write_guard_priority(): void
    {
        $guard = 'App\\Http\\Middleware\\EnforceCompanySubscriptionWriteGuard';
        /** @var Router $router */
        $router = app(Router::class);
        $prio = $router->middlewarePriority;
        $g = array_search($guard, $prio, true);
        $this->assertNotFalse($g, 'subscription.write.guard 在 middlewarePriority 里');
        $this->assertSame(1, count(array_keys($prio, $guard, true)));
        foreach ([EnforceBillingFeatures::class, 'App\\Http\\Middleware\\Jdy2DelegationGuard', 'App\\Http\\Middleware\\Jdy2DelegationDesignLock', EnforceMarketLicense::class] as $cls) {
            $at = array_search($cls, $prio, true);
            if ($at !== false) {
                $this->assertLessThan($at, $g, $cls.' 要排在 subscription.write.guard 之后');
            }
        }
        foreach ([AuthenticateWithUsersServiceToken::class, 'App\\Http\\Middleware\\Jdy2AuthenticateWithUsersServiceToken'] as $cls) {
            $at = array_search($cls, $prio, true);
            if ($at !== false) {
                $this->assertGreaterThan($at, $g, $cls.' 要排在 subscription.write.guard 之前');
            }
        }

        // 实际排序：路由级的 subscription.write.guard 跑在 api 组的计费 / 委托 / 市场闸门之前
        $route = Route::post('/api/v1/__me_probe_sub_guard', static fn () => 'ok')->middleware(['api', 'users.service.token.auth', 'subscription.write.guard']);
        $mw = array_values(array_map(static fn ($m) => is_string($m) ? explode(':', $m, 2)[0] : $m, $router->gatherRouteMiddleware($route)));
        $gi = array_search($guard, $mw, true);
        $this->assertNotFalse($gi);
        foreach ([EnforceBillingFeatures::class, EnforceMarketLicense::class, 'App\\Http\\Middleware\\Jdy2DelegationGuard'] as $cls) {
            $at = array_search($cls, $mw, true);
            if ($at !== false) {
                $this->assertGreaterThan($gi, $at, $cls.' 实际执行要在 subscription.write.guard 之后');
            }
        }
        $auth = array_search(AuthenticateWithUsersServiceToken::class, $mw, true);
        if ($auth === false) {
            $auth = array_search('App\\Http\\Middleware\\Jdy2AuthenticateWithUsersServiceToken', $mw, true);
        }
        $this->assertNotFalse($auth);
        $this->assertLessThan($gi, $auth, '鉴权先于 subscription.write.guard');

        // 幂等：再排一次不变
        MarketBridgeServiceProvider::placeSubscriptionGuard($router);
        MarketBridgeServiceProvider::placeEnforcer($router);
        $this->assertSame($prio, $router->middlewarePriority);
    }

    // ================================================================== 菜单

    private function baseMenus(bool $withPartner = true): array
    {
        $menus = [
            ['routeKey' => 'home', 'title' => '首页'],
            ['routeKey' => 'ai-studio', 'title' => 'AI 生成'],
            ['routeKey' => 'ai-tools', 'title' => 'AI 小工具'],
        ];
        if ($withPartner) {
            $menus[] = ['routeKey' => 'service-provider', 'title' => '服务商', 'children' => []];
            $menus[] = ['routeKey' => 'partner-center', 'title' => '合作伙伴中心', 'children' => [['routeKey' => 'partner-center_overview']]];
        }
        $menus[] = ['routeKey' => 'plan-center', 'title' => '费用中心'];
        $menus[] = ['routeKey' => 'user-center', 'title' => '个人中心'];

        return $menus;
    }

    private function keys(array $menus): array
    {
        return array_map(static fn ($m) => $m['routeKey'], $menus);
    }

    public function test_menu_injection_positions_and_whitelist(): void
    {
        $ctx = [
            'enabled' => true,
            'app_market' => ['visible' => true, 'items' => ['app-market_my-apps', 'app-market_home', 'app-market_detail', 'evil-key']],
            'partner_center' => ['partner-center_market-works', 'partner-center_market-work-editor', 'partner-center_overview'],
            'platform' => ['platform-manage_market-reviews', 'platform-manage_partner-list'],
        ];
        $mw = new InjectMarketMenus();
        $out = $mw->inject($this->baseMenus(), $ctx, true);
        $this->assertSame(['home', 'ai-studio', 'ai-tools', 'app-market', 'service-provider', 'partner-center', 'plan-center', 'platform-manage', 'user-center'], $this->keys($out));
        $app = $out[3];
        $this->assertSame(['app-market_home', 'app-market_my-apps'], $this->keys($app['children']), '只下发白名单里的非隐藏页，按白名单顺序');
        $this->assertSame(['partner-center_overview', 'partner-center_market-works'], $this->keys($out[5]['children']), '追加到已有伙伴中心');
        $this->assertSame(['platform-manage_market-reviews'], $this->keys($out[7]['children']));

        // 不是平台管理员：没有平台项；不是伙伴（没有伙伴中心节点）：不建
        $out = $mw->inject($this->baseMenus(false), $ctx, false);
        $this->assertSame(['home', 'ai-studio', 'ai-tools', 'app-market', 'plan-center', 'user-center'], $this->keys($out));
    }

    public function test_menu_not_injected_when_disabled_or_unavailable(): void
    {
        $mw = new InjectMarketMenus();
        $base = $this->baseMenus();
        $this->assertSame($base, $mw->inject($base, null, true));
        $this->assertSame($base, $mw->inject($base, ['enabled' => false, 'app_market' => ['visible' => true, 'items' => ['app-market_home']]], true));
    }

    /** 总控 2026-12-08：MARKET_ENABLED 关时平台管理员仍拿到平台端菜单（先备货），企业端 / 伙伴端隐藏（MD 包） */
    public function test_menu_disabled_still_gives_platform_pages_to_platform_admin_only(): void
    {
        $mw = new InjectMarketMenus();
        $ctx = [
            'enabled' => false,
            'app_market' => ['visible' => true, 'items' => ['app-market_home']],
            'partner_center' => ['partner-center_market-works'],
            'platform' => ['platform-manage_market-products', 'platform-manage_market-reviews', 'evil-key'],
        ];
        $out = $mw->inject($this->baseMenus(), $ctx, true);
        $this->assertNotContains('app-market', $this->keys($out), '市场关时企业端不下发');
        $pc = $out[array_search('partner-center', $this->keys($out), true)];
        $this->assertSame(['partner-center_overview'], $this->keys($pc['children']), '市场关时伙伴端不追加');
        $pf = $out[array_search('platform-manage', $this->keys($out), true)];
        $this->assertSame(['platform-manage_market-products', 'platform-manage_market-reviews'], $this->keys($pf['children']), '平台管理员照拿平台页（过白名单）');

        // 非平台管理员：市场关时什么都不加
        $base = $this->baseMenus(false);
        $this->assertSame($base, $mw->inject($base, $ctx, false));
        // 平台管理员但 market 没回平台页：不建「平台管理」节点
        $base = $this->baseMenus(false);
        $this->assertSame($base, $mw->inject($base, ['enabled' => false, 'platform' => []], true));
    }

    public function test_menu_context_uses_stale_copy_when_market_down(): void
    {
        $this->fakeDownstream();
        $this->menuCtx = ['enabled' => true, 'app_market' => ['visible' => true, 'items' => ['app-market_home']]];
        $this->assertTrue(MarketClient::menuContext(12, 5, 'member', false)['enabled']);
        MarketClient::bust(12);   // 新鲜缓存作废，24 小时副本还在
        $this->menuCtx = null;
        $this->assertTrue(MarketClient::menuContext(12, 5, 'member', false)['enabled']);
        $this->assertNull(MarketClient::menuContext(13, 5, 'member', false), '没有旧副本 → 不下发');
    }

    // ================================================================== 闸门

    /** 直接调中间件：构造已鉴权的请求 */
    private function gate(string $method, string $path, array $params = [], array $headers = []): \Symfony\Component\HttpFoundation\Response
    {
        $req = Request::create('/api/v1/'.$path, $method, $params);
        foreach ($headers as $k => $v) {
            $req->headers->set($k, $v);
        }
        $req->attributes->add(['company_id' => 12, 'user_id' => 5]);

        return (new EnforceMarketLicense())->handle($req, static fn () => new JsonResponse(['passed' => true], 200));
    }

    private function snap(array $systems, array $tools = []): void
    {
        $this->snapshot = ['version' => 1, 'systems' => $systems, 'tools' => $tools];
        MarketClient::bust(12);
    }

    private function assertBlocked(\Symfony\Component\HttpFoundation\Response $r, int $status, string $code): void
    {
        $this->assertSame($status, $r->getStatusCode(), (string) $r->getContent());
        $this->assertSame($code, json_decode($r->getContent(), true)['code']);
    }

    private function assertPassed(\Symfony\Component\HttpFoundation\Response $r): void
    {
        $this->assertSame(200, $r->getStatusCode(), (string) $r->getContent());
        $this->assertTrue(json_decode($r->getContent(), true)['passed'] ?? false);
    }

    public function test_off_mode_does_nothing(): void
    {
        $this->fakeDownstream();
        config(['jdy2_market.license_enforce' => 'off']);
        $this->snap(['7' => ['state' => 'SUSPENDED', 'mode' => 'MANAGED']]);
        $this->assertPassed($this->gate('POST', 'forms/instances', ['system_id' => 7]));
        $this->assertSame([], $this->marketCalls, 'off 不查快照');
        config(['jdy2_market.license_enforce' => 'garbage']);
        $this->assertPassed($this->gate('POST', 'forms/instances', ['system_id' => 7]));
    }

    public function test_readonly_matrix(): void
    {
        $this->fakeDownstream();
        $this->snap(['7' => ['state' => 'READONLY', 'mode' => 'COPY', 'license_id' => 31, 'product_id' => 4]]);
        $r = $this->gate('POST', 'forms/instances', ['system_id' => 7]);
        $this->assertBlocked($r, 403, 'APP_LICENSE_READONLY');
        $this->assertSame(['system_id' => 7, 'product_id' => 4, 'license_id' => 31, 'state' => 'READONLY', 'renew_url' => '/app-market/my-apps?license=31'], json_decode($r->getContent(), true)['data']);
        $this->assertBlocked($this->gate('PATCH', 'forms/instances', ['system_id' => 7]), 403, 'APP_LICENSE_READONLY');
        $this->assertPassed($this->gate('POST', 'forms/instances/query', ['system_id' => 7]));
        $this->assertPassed($this->gate('GET', 'forms/instances', ['system_id' => 7]));
        $this->assertBlocked($this->gate('POST', 'approval-runtime/start', ['system_id' => 7]), 403, 'APP_LICENSE_READONLY');
        $this->assertPassed($this->gate('POST', 'approval-runtime/tasks/3/actions', ['system_id' => 7]));
        $this->assertBlocked($this->gate('POST', 'forms/designer/definitions', ['system_id' => 7]), 403, 'APP_LICENSE_READONLY');
        $this->assertPassed($this->gate('POST', 'print-templates/5/export', [], ['X-System-Id' => '7']));
        $this->assertBlocked($this->gate('POST', 'data-factory/flows/save', ['app_id' => 7]), 403, 'APP_LICENSE_READONLY');
        $this->assertPassed($this->gate('GET', 'data-factory/flows', ['app_id' => 7]));
        $this->assertPassed($this->gate('POST', 'system-apps/7/columns/3/dashboard/runtime-query', []));
        // 别的系统不受影响
        $this->assertPassed($this->gate('POST', 'forms/instances', ['system_id' => 8]));
    }

    public function test_trial_frozen_is_readonly_and_approval_act_window(): void
    {
        $this->fakeDownstream();
        $this->snap(['7' => ['state' => 'TRIAL_FROZEN', 'mode' => 'MANAGED', 'readonly_since' => date('c', time() - 40 * 86400)]]);
        $this->assertBlocked($this->gate('POST', 'forms/instances', ['system_id' => 7]), 403, 'APP_LICENSE_READONLY');
        $this->assertBlocked($this->gate('POST', 'approval-runtime/tasks/3/actions', ['system_id' => 7]), 403, 'APP_LICENSE_READONLY');
        $this->snap(['7' => ['state' => 'READONLY', 'mode' => 'COPY', 'readonly_since' => date('c', time() - 3 * 86400)]]);
        $this->assertPassed($this->gate('POST', 'approval-runtime/tasks/3/actions', ['system_id' => 7]));
    }

    public function test_suspended_matrix(): void
    {
        $this->fakeDownstream();
        foreach (['SUSPENDED', 'REVOKED', 'EXPIRED', 'REFUNDED'] as $state) {
            $this->snap(['7' => ['state' => $state, 'mode' => 'COPY']]);
            $this->assertBlocked($this->gate('POST', 'forms/instances/query', ['system_id' => 7]), 403, 'APP_LICENSE_SUSPENDED');
            $this->assertBlocked($this->gate('GET', 'approval-runtime/instances/9', ['system_id' => 7]), 403, 'APP_LICENSE_SUSPENDED');
            $this->assertBlocked($this->gate('POST', 'approval-runtime/tasks/3/actions', ['system_id' => 7]), 403, 'APP_LICENSE_SUSPENDED');
            $this->assertBlocked($this->gate('POST', 'print-templates/5/export', [], ['X-System-Id' => '7']), 403, 'APP_LICENSE_SUSPENDED');
            $this->assertBlocked($this->gate('GET', 'system-apps/7/columns/tree'), 403, 'APP_LICENSE_SUSPENDED');
            // 导出放行；跨系统列表不拦
            $this->assertPassed($this->gate('POST', 'forms/instances/export', ['system_id' => 7]));
            $this->assertPassed($this->gate('GET', 'approval-runtime/tasks/mine'));
        }
    }

    public function test_managed_design_lock_and_copy_allowed(): void
    {
        $this->fakeDownstream();
        $this->snap(['7' => ['state' => 'ACTIVE', 'mode' => 'MANAGED', 'product_id' => 4], '8' => ['state' => 'GRACE', 'mode' => 'COPY']]);
        $r = $this->gate('POST', 'forms/designer/definitions', ['system_id' => 7]);
        $this->assertBlocked($r, 423, 'MARKET_MANAGED_LOCKED');
        $this->assertSame(['system_id' => 7, 'product_id' => 4], json_decode($r->getContent(), true)['data']);
        $this->assertBlocked($this->gate('PUT', 'system-apps/7/columns/3/name'), 423, 'MARKET_MANAGED_LOCKED');
        $this->assertBlocked($this->gate('POST', 'approval-flows', ['system_id' => 7]), 423, 'MARKET_MANAGED_LOCKED');
        $this->assertBlocked($this->gate('POST', 'print-templates', [], ['X-System-Id' => '7']), 423, 'MARKET_MANAGED_LOCKED');
        // 托管系统里录数据、改发布范围 / 访问成员不锁
        $this->assertPassed($this->gate('POST', 'forms/instances', ['system_id' => 7]));
        $this->assertPassed($this->gate('PUT', 'system-apps/7/columns/3/publish'));
        // 副本随便改
        $this->assertPassed($this->gate('POST', 'forms/designer/definitions', ['system_id' => 8]));
    }

    public function test_seat_limit(): void
    {
        $this->fakeDownstream();
        $this->snap(['7' => ['state' => 'ACTIVE', 'mode' => 'COPY', 'seats' => 2], '8' => ['state' => 'ACTIVE', 'mode' => 'COPY', 'seats' => null]]);
        $r = $this->gate('PUT', 'system-apps/7/access-members', ['iam_user_ids' => [1, 2, 3]]);
        $this->assertBlocked($r, 409, 'SEAT_LIMIT');
        $this->assertSame(['seats' => 2, 'assigned' => 3], json_decode($r->getContent(), true)['data']);
        $this->assertPassed($this->gate('PUT', 'system-apps/7/access-members', ['iam_user_ids' => [1, 2, 2]]));
        $this->assertPassed($this->gate('PUT', 'system-apps/8/access-members', ['iam_user_ids' => range(1, 50)]));
    }

    public function test_ai_tool_copy_and_run(): void
    {
        $this->fakeDownstream();
        $this->snap([], ['55' => ['state' => 'ACTIVE', 'product_id' => 4], '56' => ['state' => 'SUSPENDED']]);
        $this->assertBlocked($this->gate('POST', 'ai-generator/tools/55/copy'), 403, 'MARKET_TOOL_COPY_FORBIDDEN');
        $this->assertBlocked($this->gate('GET', 'ai-generator/tools/55/export'), 403, 'MARKET_TOOL_COPY_FORBIDDEN');
        $this->assertBlocked($this->gate('POST', 'ai-generator/tools/55/duplicate'), 403, 'MARKET_TOOL_COPY_FORBIDDEN');
        $this->assertPassed($this->gate('POST', 'ai-generator/tools/55/run'));
        $this->assertBlocked($this->gate('POST', 'ai-generator/tools/56/run'), 403, 'APP_LICENSE_SUSPENDED');
        // 客户自建工具不在快照里：不管
        $this->assertPassed($this->gate('POST', 'ai-generator/tools/99/copy'));
        $this->assertPassed($this->gate('GET', 'ai-generator/tools/56/runs'));
    }

    public function test_docgen_resolved_through_docgen(): void
    {
        $this->fakeDownstream();
        $this->snap(['8' => ['state' => 'READONLY', 'mode' => 'COPY']]);
        // 规则 → 来源 7、目标 8，目标只读 → 运行拦
        $this->assertBlocked($this->gate('POST', 'docgen/rules/3/enable'), 403, 'APP_LICENSE_READONLY');
        $this->assertBlocked($this->gate('POST', 'docgen/run', ['run_token' => 'abc']), 403, 'APP_LICENSE_READONLY');
        $this->assertBlocked($this->gate('POST', 'docgen/rules', ['source_system_id' => 1, 'target_system_id' => 8]), 403, 'APP_LICENSE_READONLY');
        $this->assertPassed($this->gate('POST', 'docgen/rules', ['source_system_id' => 1, 'target_system_id' => 2]));
        $this->assertPassed($this->gate('POST', 'docgen/something-else'));
    }

    public function test_shadow_logs_and_passes(): void
    {
        $this->fakeDownstream();
        config(['jdy2_market.license_enforce' => 'shadow']);
        $this->snap(['7' => ['state' => 'SUSPENDED', 'mode' => 'COPY']]);
        Log::spy();
        $this->assertPassed($this->gate('POST', 'forms/instances', ['system_id' => 7]));
        $this->assertPassed($this->gate('POST', 'forms/instances', []));   // 认不出系统
        Log::shouldHaveReceived('info')->with('jdy2_market.license_shadow', \Mockery::on(fn ($ctx) => $ctx['system_id'] === 7 && str_contains($ctx['would'], 'APP_LICENSE_SUSPENDED')))->once();
        Log::shouldHaveReceived('info')->with('jdy2_market.license_unresolved', \Mockery::type('array'))->once();
    }

    public function test_empty_snapshot_skips_resolution_and_down_market_fails_open_or_uses_stale(): void
    {
        $this->fakeDownstream();
        // 空快照：带 definition_id 也不去问 forms 归属
        $this->assertPassed($this->gate('POST', 'forms/instances', ['definition_id' => 44]));
        Http::assertNotSent(fn (ClientRequest $r) => str_contains($r->url(), 'forms.stub'));

        // 有成功快照后 market 挂了：照最后成功的快照拦
        $this->snap(['7' => ['state' => 'SUSPENDED', 'mode' => 'COPY']]);
        $this->assertBlocked($this->gate('POST', 'forms/instances', ['system_id' => 7]), 403, 'APP_LICENSE_SUSPENDED');
        $this->snapshot = null;
        MarketClient::bust(12);
        Cache::forget('jdy2:mkt:down');
        $this->assertBlocked($this->gate('POST', 'forms/instances', ['system_id' => 7]), 403, 'APP_LICENSE_SUSPENDED');
        // 24 小时副本也没了：放行
        Cache::forget('jdy2:mkt:snap:stale:12');
        MarketClient::bust(12);
        $this->assertPassed($this->gate('POST', 'forms/instances', ['system_id' => 7]));
    }

    public function test_forms_instance_uses_real_definition_scope(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory(app('events')));
        Http::fake([
            'market.stub/*' => Http::response(['code' => 'OK', 'data' => ['systems' => ['7' => ['state' => 'READONLY', 'mode' => 'COPY']], 'tools' => []]], 200),
            'forms.stub/*' => Http::response(['system_id' => 7, 'column_id' => 3], 200),
        ]);
        // 请求里写了别的系统，真实归属是 7
        $this->assertBlocked($this->gate('POST', 'forms/instances', ['definition_id' => 44, 'system_id' => 9]), 403, 'APP_LICENSE_READONLY');
    }

    public function test_resolver_design_targets_match_design_lock_shapes(): void
    {
        $req = Request::create('/api/v1/columns/3/name', 'PUT');
        $req->headers->set('X-System-Id', '7');
        $this->assertSame(7, SystemTargetResolver::designTarget($req, 'PUT', 'columns/3/name'));
        $this->assertNull(SystemTargetResolver::designTarget($req, 'POST', 'print-templates/3/export'));
        $this->assertSame(0, SystemTargetResolver::designTarget(Request::create('/x', 'POST'), 'POST', 'approval-flows'));
        $this->assertNull(SystemTargetResolver::designTarget(Request::create('/x', 'POST'), 'POST', 'forms/instances'));
    }

    // ================================================================== 系统列表装饰

    public function test_system_list_decoration(): void
    {
        $this->fakeDownstream();
        $this->snap(['7' => ['state' => 'SUSPENDED', 'mode' => 'COPY', 'product_id' => 4], '8' => ['state' => 'ACTIVE', 'mode' => 'MANAGED']]);
        $list = [['id' => 7, 'name' => 'a'], ['id' => 8, 'name' => 'b'], ['id' => 9, 'name' => 'c']];
        $run = function (string $path) use ($list) {
            $req = Request::create('/api/v1/'.$path, 'GET');
            $req->attributes->add(['company_id' => 12, 'user_id' => 5]);

            return (new MarketSystemAppsDecorator())->handle($req, static fn () => new JsonResponse(['items' => $list], 200))->getData(true)['items'];
        };
        $acc = $run('system-apps/accessible');
        $this->assertSame([8, 9, 7], array_column($acc, 'id'), '已到期的排到最后');
        $this->assertSame('expired', $acc[2]['license_group']);
        $this->assertTrue($acc[0]['protect_design']);
        $this->assertArrayNotHasKey('license_state', $acc[1]);
        $this->assertSame([9], array_column($run('system-apps/designable'), 'id'), '托管与已停用的不出现在可搭建列表');

        config(['jdy2_market.license_enforce' => 'shadow']);
        $acc = $run('system-apps/accessible');
        $this->assertSame([7, 8, 9], array_column($acc, 'id'), 'shadow 只加字段不改顺序');
        $this->assertSame('SUSPENDED', $acc[0]['license_state']);
    }
}
