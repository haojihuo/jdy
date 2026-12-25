<?php

namespace Tests\Feature;

use App\Http\Middleware\InjectPartnerMenus;
use App\Http\Middleware\Jdy2ActivityPing;
use App\Support\Jdy2\GatewayIdentity;
use App\Support\Jdy2\PartnerClient;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 合作伙伴 I 包：网关转发 partner-service、菜单注入、每日活跃打点（overlay 新增文件）。
 *
 * 跑法（网关目录下）：php vendor/bin/phpunit --filter Jdy2PartnerGatewayTest
 * 全部用 Http::fake 假装 users / company / partner 三个下游，不连库。
 */
class Jdy2PartnerGatewayTest extends TestCase
{
    private const AUTH = ['Authorization' => 'Bearer 1|partner-test', 'Accept' => 'application/json'];

    /** @var list<ClientRequest> 打到 partner.stub 的请求 */
    private array $partnerCalls = [];

    /** 线上的启动顺序（同 Jdy2BillingGatewayTest）：先建 HTTP Kernel 再启动 Provider，overlay 追加到 api 组的中间件才留得住 */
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
            'atomic.partner_url' => 'http://partner.stub',
            'atomic.partner_gateway_token' => 'pgw-token',
            'atomic.partner_internal_token' => 'pint-token',
            'atomic.partner_delegation_enabled' => true,
            'atomic.partner_activity_ping' => true,
            'jdy2_guard.me_cache_ttl' => 0,
            'jdy2_guard.me_negative_ttl' => 0,
        ]);
    }

    /**
     * @param  callable(ClientRequest): mixed|null  $partner  partner.stub 的应答；null = 回 200 {code: OK}
     */
    private function fakeDownstream(int $companyId = 12, int $userId = 5, string $identity = '企业超级管理员', bool $platform = false, ?callable $partner = null): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory(app('events')));
        GatewayIdentity::flushMemo();
        Cache::flush();
        Http::fake(function (ClientRequest $request) use ($companyId, $userId, $identity, $platform, $partner) {
            $url = $request->url();
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response([
                    'user_id' => $userId, 'company_id' => $companyId, 'username' => 'u', 'identity' => $identity,
                    'company_status' => 'active',
                ], 200);
            }
            if (str_contains($url, 'company.stub') && str_contains($url, '/companies/me/subscription')) {
                return Http::response(['is_platform' => $platform, 'readonly' => false, 'status' => 'active'], 200);
            }
            if (str_contains($url, 'company.stub') && str_contains($url, '/admin-perm/effective')) {
                $level = $identity === '企业超级管理员' ? 'super_admin' : ($identity === '管理员' ? 'admin' : 'employee');

                return Http::response(['permission_level' => $level, 'perm_keys' => []], 200);
            }
            if (str_contains($url, 'partner.stub')) {
                $this->partnerCalls[] = $request;

                return $partner ? $partner($request) : Http::response(['code' => 'OK', 'message' => 'ok', 'data' => []], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });
    }

    /** 只要转发调用（去掉活跃打点） */
    private function forwardCalls(): array
    {
        return array_values(array_filter($this->partnerCalls, fn (ClientRequest $r) => ! str_contains($r->url(), '/internal/partner/')));
    }

    private function lastForward(): ClientRequest
    {
        $calls = $this->forwardCalls();
        $this->assertNotEmpty($calls, '没有请求转发到 partner');

        return $calls[count($calls) - 1];
    }

    // ------------------------------------------------------------------ 企业端转发：请求头

    public function test_forward_overwrites_spoofed_identity_headers(): void
    {
        $this->fakeDownstream(12, 5, '管理员');

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->withHeaders(self::AUTH + [
            'X-Company-Id' => '999',
            'X-User-Id' => '888',
            'X-Company-Role' => 'super_admin',
            'X-Platform-Admin' => '1',
            'X-Partner-Gateway-Token' => 'forged',
            'X-Partner-Internal-Token' => 'forged',
            'X-Delegate-Id' => '77',
            'X-Real-User-Id' => '66',
            'X-Forwarded-For' => '6.6.6.6',
        ])->getJson('/api/v1/partner/coop/directory?page=2')->assertOk()->assertJson(['code' => 'OK']);

        $r = $this->lastForward();
        $this->assertSame('http://partner.stub/api/v1/partner/coop/directory?page=2', $r->url());
        $this->assertSame(['12'], $r->header('X-Company-Id'));
        $this->assertSame(['5'], $r->header('X-User-Id'));
        $this->assertSame(['admin'], $r->header('X-Company-Role'));
        $this->assertSame(['0'], $r->header('X-Platform-Admin'));
        $this->assertSame(['pgw-token'], $r->header('X-Partner-Gateway-Token'));
        $this->assertSame(['203.0.113.9'], $r->header('X-Forwarded-For'));
        // 浏览器伪造的委托头、内部口令头一律不带过去
        $this->assertFalse($r->hasHeader('X-Delegate-Id'));
        $this->assertFalse($r->hasHeader('X-Real-User-Id'));
        $this->assertFalse($r->hasHeader('X-Partner-Internal-Token'));
        $this->assertFalse($r->hasHeader('Authorization'));
    }

    public function test_roles_map_from_identity(): void
    {
        foreach (['企业超级管理员' => 'super_admin', '管理员' => 'admin', '企业成员' => 'member'] as $identity => $role) {
            $this->partnerCalls = [];
            $this->fakeDownstream(12, 5, $identity);
            $this->withHeaders(self::AUTH)->getJson('/api/v1/partner/me')->assertOk();
            $this->assertSame([$role], $this->lastForward()->header('X-Company-Role'), $identity);
        }
    }

    public function test_delegate_headers_from_request_attribute(): void
    {
        // F 包的鉴权中间件写 jdy2_delegate；这里直接调控制器的头计算（不依赖 F 包的代码）
        $req = Request::create('/api/v1/partner/delegations/workbench', 'GET');
        $this->assertSame([], \App\Http\Controllers\Api\V1\PartnerBridgeController::delegateHeaders($req));
        $req->attributes->set('jdy2_delegate', ['delegate_id' => 31, 'real_user_id' => 9]);
        $this->assertSame(['X-Delegate-Id' => '31', 'X-Real-User-Id' => '9'], \App\Http\Controllers\Api\V1\PartnerBridgeController::delegateHeaders($req));
        $req->attributes->set('jdy2_delegate', ['delegation_id' => '0']);
        $this->assertSame([], \App\Http\Controllers\Api\V1\PartnerBridgeController::delegateHeaders($req));
    }

    public function test_delegate_headers_forwarded_when_attribute_present(): void
    {
        $this->fakeDownstream(12, 5, '管理员');
        // 模拟 F 包：在鉴权之后写委托上下文（路由中间件之外，用一个全局 before 回调）
        $this->app['router']->matched(function ($event) {
            $event->request->attributes->set('jdy2_delegate', ['delegate_id' => 31, 'real_user_id' => 9]);
        });
        $this->withHeaders(self::AUTH)->postJson('/api/v1/partner/delegations/workbench/31/submit', ['a' => 1])->assertOk();
        $r = $this->lastForward();
        $this->assertSame(['31'], $r->header('X-Delegate-Id'));
        $this->assertSame(['9'], $r->header('X-Real-User-Id'));
    }

    public function test_post_body_forwarded_verbatim(): void
    {
        $this->fakeDownstream();
        $raw = '{"role_type_code":"SOFTWARE","note":"中文 / é"}';
        $this->call('POST', '/api/v1/partner/flow/applications', [], [], [], $this->serverHeaders(self::AUTH + ['Content-Type' => 'application/json']), $raw)
            ->assertOk();
        $r = $this->lastForward();
        $this->assertSame('POST', $r->method());
        $this->assertSame($raw, $r->body());
    }

    public function test_multipart_is_rebuilt(): void
    {
        $this->fakeDownstream();
        $file = UploadedFile::fake()->createWithContent('资质.pdf', 'PDFDATA');
        $this->withHeaders(self::AUTH)->post('/api/v1/partner/files', ['kind' => 'qualification', 'file' => $file])->assertOk();
        $parts = collect($this->lastForward()->data())->keyBy('name');
        $this->assertSame('PDFDATA', $parts['file']['contents']);
        $this->assertSame('qualification', $parts['kind']['contents']);
    }

    public function test_requires_login(): void
    {
        $this->fakeDownstream();
        $this->getJson('/api/v1/partner/me')->assertStatus(401);
        $this->assertSame([], $this->forwardCalls());
    }

    public function test_path_traversal_and_internal_variants_rejected(): void
    {
        $this->fakeDownstream();
        $this->withHeaders(self::AUTH)->getJson('/api/v1/partner/coop/..%2F..%2Finternal')->assertStatus(400);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/partner/internal/partner/menu-context')->assertStatus(404);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/partner//Internal/menu-context')->assertStatus(404);
        $this->assertSame([], $this->forwardCalls());
    }

    public function test_internal_prefix_is_not_forwarded(): void
    {
        $this->fakeDownstream();
        foreach (['/api/v1/internal/partner/menu-context?company_id=1&user_id=1', '/api/v1/internal/partner/activity'] as $u) {
            $resp = $this->withHeaders(self::AUTH + ['X-Partner-Internal-Token' => 'pint-token'])->getJson($u);
            $this->assertContains($resp->getStatusCode(), [404, 405], $u);
        }
        $this->assertSame([], $this->forwardCalls());
        $routes = collect(app('router')->getRoutes()->getRoutes())->map(fn ($r) => $r->uri());
        $this->assertFalse($routes->contains(fn ($u) => str_starts_with($u, 'api/v1/internal/partner')));
    }

    // ------------------------------------------------------------------ 错误透传 / 不可用

    public function test_partner_errors_pass_through(): void
    {
        $body = ['code' => 'ELIGIBILITY_NOT_MET', 'message' => '门槛未满足', 'data' => ['items' => [['key' => 'k', 'passed' => false]]]];
        $this->fakeDownstream(partner: fn () => Http::response($body, 412));
        $this->withHeaders(self::AUTH)->postJson('/api/v1/partner/flow/applications', [])->assertStatus(412)->assertExactJson($body);

        $q = ['code' => 'QUOTA_EXCEEDED', 'message' => '额度不足', 'data' => ['key' => 'sms']];
        $this->fakeDownstream(partner: fn () => Http::response($q, 402));
        $this->withHeaders(self::AUTH)->postJson('/api/v1/partner/coop/outreach', [])->assertStatus(402)->assertExactJson($q);
    }

    public function test_partner_down_returns_503_upstream_unavailable(): void
    {
        $this->fakeDownstream(partner: function () {
            throw new \Illuminate\Http\Client\ConnectionException('Connection refused');
        });
        $this->withHeaders(self::AUTH)->getJson('/api/v1/partner/me')
            ->assertStatus(503)->assertJson(['code' => 'UPSTREAM_UNAVAILABLE', 'data' => ['service' => 'partner-service']]);

        $this->fakeDownstream(partner: fn () => Http::response('<html>504 Gateway Time-out</html>', 504, ['Content-Type' => 'text/html']));
        $this->withHeaders(self::AUTH)->getJson('/api/v1/partner/me')->assertStatus(503)->assertJson(['code' => 'UPSTREAM_UNAVAILABLE']);
    }

    public function test_not_configured_returns_503(): void
    {
        config(['atomic.partner_gateway_token' => '']);
        $this->fakeDownstream();
        $this->withHeaders(self::AUTH)->getJson('/api/v1/partner/me')->assertStatus(503)->assertJson(['code' => 'UPSTREAM_UNAVAILABLE']);
        $this->assertSame([], $this->forwardCalls());
    }

    // ------------------------------------------------------------------ 平台端

    public function test_admin_forbidden_for_non_platform_admins(): void
    {
        // 普通企业的超管（自己伪造 X-Platform-Admin 也没用）
        $this->fakeDownstream(12, 5, '企业超级管理员', platform: false);
        $this->withHeaders(self::AUTH + ['X-Platform-Admin' => '1'])->getJson('/api/v1/partner/admin/memberships')
            ->assertStatus(403)->assertJson(['code' => 'PLATFORM_ONLY']);
        // 平台企业的普通成员
        $this->fakeDownstream(1, 5, '企业成员', platform: true);
        $this->withHeaders(self::AUTH)->postJson('/api/v1/partner/admin/flow/flows', [])->assertStatus(403)->assertJson(['code' => 'PLATFORM_ONLY']);
        // 大小写 / 重复斜杠变体
        $this->fakeDownstream(12, 5, '企业超级管理员', platform: false);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/partner//Admin/score/rules')->assertStatus(403);
        $this->assertSame([], $this->forwardCalls());
    }

    public function test_admin_allowed_for_platform_admin(): void
    {
        $this->fakeDownstream(1, 7, '管理员', platform: true);
        $this->withHeaders(self::AUTH + ['X-Platform-Admin' => '0'])->getJson('/api/v1/partner/admin/coop/leads?status=OPEN')->assertOk();
        $r = $this->lastForward();
        $this->assertSame('http://partner.stub/api/v1/partner/admin/coop/leads?status=OPEN', $r->url());
        $this->assertSame(['1'], $r->header('X-Platform-Admin'));
        $this->assertSame(['1'], $r->header('X-Company-Id'));
    }

    public function test_routes_registered_without_subscription_guard(): void
    {
        $routes = collect(app('router')->getRoutes()->getRoutes());
        foreach (['api/v1/partner/{path?}', 'api/v1/partner/admin/{path?}'] as $uri) {
            $r = $routes->first(fn ($x) => $x->uri() === $uri);
            $this->assertNotNull($r, $uri);
            $mws = $r->gatherMiddleware();
            $this->assertContains('users.service.token.auth', $mws);
            $this->assertContains('ensure.company.active', $mws);
            $this->assertNotContains('subscription.write.guard', $mws);
        }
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

    private function runMenu(array $menus, int $companyId = 12, string $identity = '企业超级管理员'): array
    {
        $resp = (new InjectPartnerMenus)->handle($this->menuRequest($companyId, $identity), fn () => new JsonResponse(['menus' => $menus]));

        return $resp->getData(true)['menus'];
    }

    private function fakeMenuContext(array|\Closure|null $ctx, bool $platform = false): void
    {
        $this->partnerCalls = [];
        $this->fakeDownstream(12, 5, '企业超级管理员', $platform, function (ClientRequest $r) use ($ctx) {
            if (str_contains($r->url(), '/internal/partner/menu-context')) {
                if ($ctx instanceof \Closure) {
                    return $ctx($r);
                }

                return Http::response(['code' => 'OK', 'message' => 'ok', 'data' => $ctx], 200);
            }

            return Http::response(['code' => 'OK'], 200);
        });
        Cache::put('company_subscription_snapshot:1', ['is_platform' => true], 60);
        Cache::put('company_subscription_snapshot:12', ['is_platform' => false], 60);
    }

    private const BASE = [
        ['routeKey' => 'home'],
        ['routeKey' => 'ai-studio'],
        ['routeKey' => 'ai-system'],
        ['routeKey' => 'cube'],
        ['routeKey' => 'plan-center'],
        ['routeKey' => 'user-center'],
    ];

    public function test_menu_full_context_order_and_whitelist(): void
    {
        $this->fakeMenuContext([
            'service_provider' => true,
            'partner_center' => ['visible' => true, 'items' => ['partner-center_team', 'partner-center_overview', 'partner-center_works', 'evil-route']],
            'platform' => [],
        ]);
        $out = $this->runMenu(self::BASE);
        $this->assertSame(['home', 'ai-studio', 'ai-system', 'service-provider', 'partner-center', 'cube', 'plan-center', 'user-center'], array_column($out, 'routeKey'));
        $this->assertSame('服务商', $out[3]['title']);
        $this->assertSame([
            'service-provider_directory', 'service-provider_cooperations', 'service-provider_delegations', 'service-provider_feedback',
        ], array_column($out[3]['children'], 'routeKey'));
        // 不认识的 / 市场预留的 key 被过滤，顺序按白名单
        $this->assertSame(['partner-center_overview', 'partner-center_team'], array_column($out[4]['children'], 'routeKey'));
        // 内部接口带了口令和身份
        $r = $this->partnerCalls[0];
        $this->assertSame(['pint-token'], $r->header('X-Partner-Internal-Token'));
        $this->assertStringContainsString('company_id=12', $r->url());
        $this->assertStringContainsString('user_id=5', $r->url());
        // A 包要求：一并传 company_role / platform_admin（网关自己算好的，不让 partner 走只读库）
        $this->assertStringContainsString('company_role=super_admin', $r->url());
        $this->assertStringContainsString('platform_admin=0', $r->url());

        // 不注入 partner-join / delegate-enter / 隐藏详情页
        $flat = json_encode($out);
        $this->assertStringNotContainsString('partner-join', $flat);
        $this->assertStringNotContainsString('delegate-enter', $flat);
        $this->assertStringNotContainsString('delegation-review', $flat);
    }

    public function test_menu_accepts_partner_service_shape_and_swallows_hidden_keys(): void
    {
        // partner-service MenuContext::compute() 的真实返回形状（A 包）
        $this->fakeMenuContext([
            'service_provider' => true,
            'service_provider_items' => ['service-provider_directory', 'service-provider_profile', 'service-provider_feedback', 'service-provider_cooperations',
                'service-provider_delegations', 'service-provider_delegation-review'],
            'partner_center' => ['visible' => true, 'items' => ['partner-center_overview', 'partner-center_profile', 'partner-center_memberships',
                'partner-center_wallets', // V2 已下线：旧版 partner-service 仍可能带上，网关白名单吞掉
                'partner-center_score', 'partner-center_customers', 'partner-center_pool', 'partner-center_delegations', 'partner-center_team', 'partner-center_promo',
                'partner-center_earnings']], // N2 推广收益
            'platform' => [],
            'is_partner' => true, 'status' => 'ACTIVE', 'team_roles' => ['SUPER_ADMIN'], 'todo_count' => 3, 'can_join' => false,
        ]);
        config(['atomic.partner_delegation_enabled' => true]);
        $out = $this->runMenu(self::BASE);
        $sp = $out[array_search('service-provider', array_column($out, 'routeKey'), true)];
        $this->assertSame(['service-provider_directory', 'service-provider_cooperations', 'service-provider_delegations', 'service-provider_feedback'],
            array_column($sp['children'], 'routeKey'));
        $pc = $out[array_search('partner-center', array_column($out, 'routeKey'), true)];
        $this->assertSame(array_keys(InjectPartnerMenus::PC_ITEMS), array_column($pc['children'], 'routeKey'));
        $flat = json_encode($out);
        $this->assertStringNotContainsString('partner-center_wallets', $flat);
        $this->assertStringNotContainsString('service-provider_profile', $flat);
        $this->assertStringNotContainsString('delegation-review', $flat);
    }

    public function test_whitelist_covers_every_contract_route_key(): void
    {
        // 契约 §8 全部 routeKey（含 J 的 9 个）：要么在菜单白名单里，要么在「认得但不下发」里
        $all = ['partner-join', 'service-provider_directory', 'service-provider_profile', 'service-provider_cooperations', 'service-provider_delegations',
            'service-provider_delegation-review', 'service-provider_feedback', 'partner-center_overview', 'partner-center_profile', 'partner-center_memberships',
            'partner-center_customers', 'partner-center_pool', 'partner-center_delegations', 'partner-center_score', 'partner-center_team',
            'delegate-enter', 'platform-manage_partner-roles', 'platform-manage_partner-list',
            'platform-manage_partner-conditions', 'platform-manage_partner-flows', 'platform-manage_partner-reviews', 'platform-manage_partner-directory',
            'platform-manage_partner-leads', 'platform-manage_partner-coop', 'platform-manage_partner-delegations', 'platform-manage_partner-score',
            'platform-manage_partner-complaints', 'platform-manage_partner-reports',
            'platform-manage_partner-sandbox-residuals', // 委托第二批 W1 残留清理页（WK 集成）
            'partner-center_promo', 'platform-manage_partner-promo-templates', 'platform-manage_partner-referral', // 服务商推广 PV / PR
            'partner-center_earnings', 'platform-manage_partner-commission', // 服务商体系 V2 · N2 推广佣金
            'platform-manage_partner-tiers', 'platform-manage_partner-tier-assign']; // 服务商体系 V2 · N1 合作等级（替代伙伴套餐 / 钱包类型）
        $known = array_merge(array_keys(InjectPartnerMenus::SP_ITEMS), array_keys(InjectPartnerMenus::PC_ITEMS),
            array_keys(InjectPartnerMenus::PLATFORM_ITEMS), array_keys(InjectPartnerMenus::HIDDEN_KEYS));
        $this->assertSame([], array_values(array_diff($all, $known)));
        $this->assertSame([], array_values(array_diff($known, $all)), '白名单里不该有契约外的 key');
        // V2 下线的旧入口（年费 / 保证金 / 预存款 / 旧档位）不再下发
        $this->assertSame([], array_values(array_intersect(['partner-center_wallets', 'platform-manage_partner-plans', 'platform-manage_partner-wallet-types'], $known)));
    }

    public function test_menu_cached_60s(): void
    {
        $this->fakeMenuContext(['service_provider' => true, 'partner_center' => ['visible' => false], 'platform' => []]);
        $this->runMenu(self::BASE);
        $this->runMenu(self::BASE);
        $this->assertCount(1, array_filter($this->partnerCalls, fn ($r) => str_contains($r->url(), 'menu-context')));
    }

    public function test_menu_degrades_to_directory_when_partner_down(): void
    {
        $this->fakeMenuContext(function () {
            throw new \Illuminate\Http\Client\ConnectionException('refused');
        }, platform: true);
        $out = $this->runMenu(self::BASE + [6 => ['routeKey' => 'platform-manage', 'children' => []]], 1, '企业超级管理员');
        $keys = array_column($out, 'routeKey');
        $this->assertContains('service-provider', $keys);
        $this->assertNotContains('partner-center', $keys);
        $sp = $out[array_search('service-provider', $keys, true)];
        $this->assertSame(['service-provider_directory'], array_column($sp['children'], 'routeKey'));
        // 平台伙伴菜单不下发（fail-closed）
        $pm = $out[array_search('platform-manage', $keys, true)];
        $this->assertSame([], $pm['children']);

        // 502 HTML 同样降级
        $this->fakeMenuContext(fn () => Http::response('<html>502</html>', 502));
        $out = $this->runMenu(self::BASE);
        $this->assertNotContains('partner-center', array_column($out, 'routeKey'));
    }

    public function test_menu_uses_stale_cache_when_partner_down(): void
    {
        $this->fakeMenuContext(['service_provider' => true, 'partner_center' => ['visible' => true, 'items' => ['partner-center_overview']], 'platform' => []]);
        $this->runMenu(self::BASE);
        // 新鲜缓存过期（手动删），partner 挂了：用 24 小时旧结果
        Cache::forget(PartnerClient::menuKey(12, 5, 'super_admin', false));
        Http::swap(new \Illuminate\Http\Client\Factory(app('events')));
        Http::fake(function () {
            throw new \Illuminate\Http\Client\ConnectionException('refused');
        });
        $out = $this->runMenu(self::BASE);
        $this->assertContains('partner-center', array_column($out, 'routeKey'));
    }

    /** partner 通知「12 号企业变了」：12 号立刻重拉（旧结果也作废），别的企业照用缓存；口令不对当接口不存在 */
    public function test_menu_changed_notice_clears_only_that_company(): void
    {
        $calls = fn (int $cid) => count(array_filter($this->partnerCalls, fn ($r) => str_contains($r->url(), 'menu-context') && str_contains($r->url(), 'company_id='.$cid)));
        $this->fakeMenuContext(['service_provider' => true, 'partner_center' => ['visible' => false], 'platform' => []]);
        $this->runMenu(self::BASE, 12);
        $this->runMenu(self::BASE, 13);
        $this->assertSame([1, 1], [$calls(12), $calls(13)]);

        $url = '/api/v1/internal/jdy2/partner/menu-changed';
        $this->postJson($url, ['company_id' => 12])->assertStatus(404);
        $this->postJson($url, ['company_id' => 12], ['X-Partner-Internal-Token' => 'wrong'])->assertStatus(404);
        $this->runMenu(self::BASE, 12);
        $this->assertSame(1, $calls(12), '口令不对不能清缓存');
        foreach ([[], ['company_id' => 0], ['company_id' => '*'], ['company_id' => [12, 13]]] as $bad) {
            $this->postJson($url, $bad, ['X-Partner-Internal-Token' => 'pint-token'])->assertStatus(422);
        }

        $this->postJson($url, ['company_id' => 12], ['X-Partner-Internal-Token' => 'pint-token'])->assertOk();
        $this->runMenu(self::BASE, 12);
        $this->runMenu(self::BASE, 13);
        $this->assertSame([2, 1], [$calls(12), $calls(13)]);
        $this->assertGreaterThan(PartnerClient::MENU_STALE_TTL, PartnerClient::MENU_VERSION_TTL);
    }

    public function test_menu_not_configured_gives_directory_only(): void
    {
        config(['atomic.partner_internal_token' => '']);
        $this->fakeMenuContext(['service_provider' => true, 'partner_center' => ['visible' => true, 'items' => ['partner-center_overview']]]);
        $out = $this->runMenu(self::BASE);
        $this->assertNotContains('partner-center', array_column($out, 'routeKey'));
        $this->assertSame([], $this->partnerCalls);
    }

    public function test_menu_delegation_disabled_hides_delegation_pages(): void
    {
        config(['atomic.partner_delegation_enabled' => false]);
        $this->fakeMenuContext([
            'service_provider' => true,
            'service_provider_items' => ['service-provider_directory', 'service-provider_delegations'],
            'partner_center' => ['visible' => true, 'items' => ['partner-center_overview', 'partner-center_delegations']],
            'platform' => ['platform-manage_partner-list', 'platform-manage_partner-delegations'],
        ], platform: true);
        $out = $this->runMenu([['routeKey' => 'home'], ['routeKey' => 'user-center']], 1, '管理员');
        $this->assertStringNotContainsString('delegations', json_encode($out));
        // 没有「平台管理」时连父级一起补，排在个人中心之前
        $this->assertSame(['home', 'service-provider', 'partner-center', 'platform-manage', 'user-center'], array_column($out, 'routeKey'));
        $this->assertSame(['platform-manage_partner-list'], array_column($out[3]['children'], 'routeKey'));
    }

    public function test_menu_platform_items_only_for_platform_admin(): void
    {
        $ctx = ['service_provider' => false, 'partner_center' => ['visible' => false], 'platform' => ['platform-manage_partner-list', 'platform-manage_partner-flows']];
        // 普通企业超管：不注入平台菜单
        $this->fakeMenuContext($ctx);
        $out = $this->runMenu([['routeKey' => 'home']], 12, '企业超级管理员');
        $this->assertSame(['home'], array_column($out, 'routeKey'));
        // 平台企业管理员：注入到已有「平台管理」末尾，不重复
        $this->fakeMenuContext($ctx, platform: true);
        $base = [['routeKey' => 'home'], ['routeKey' => 'platform-manage', 'children' => [['routeKey' => 'platform-manage_billing-plans']]]];
        $out = $this->runMenu($base, 1, '企业超级管理员');
        $this->assertSame(['platform-manage_billing-plans', 'platform-manage_partner-list', 'platform-manage_partner-flows'], array_column($out[1]['children'], 'routeKey'));
        $again = (new InjectPartnerMenus)->handle($this->menuRequest(1, '企业超级管理员'), fn () => new JsonResponse(['menus' => $out]))->getData(true)['menus'];
        $this->assertCount(3, $again[1]['children']);
    }

    public function test_menu_default_enterprise_items_by_role(): void
    {
        $this->fakeMenuContext(['service_provider' => true, 'partner_center' => ['visible' => false], 'platform' => []]);
        $out = $this->runMenu([['routeKey' => 'home']], 12, '企业成员');
        $this->assertSame(['service-provider_directory', 'service-provider_feedback'], array_column($out[1]['children'], 'routeKey'));
    }

    public function test_menu_existing_template_entry_merged(): void
    {
        $this->fakeMenuContext(['service_provider' => true, 'partner_center' => ['visible' => false], 'platform' => []]);
        $out = $this->runMenu([['routeKey' => 'service-provider', 'i18nKey' => 'x', 'title' => '旧', 'children' => [['routeKey' => 'service-provider_directory']]]]);
        $this->assertCount(1, $out);
        $this->assertSame('服务商', $out[0]['title']);
        $this->assertArrayNotHasKey('i18nKey', $out[0]);
        $this->assertCount(4, $out[0]['children']);
    }

    public function test_menu_middleware_on_real_route_survives_partner_down(): void
    {
        // 真实路由 /api/v1/users/menu：partner-service 宕机时菜单接口照常 200，只多一个「服务商 → 名录」
        $this->fakeDownstream(12, 5, '企业超级管理员', false, function () {
            throw new \Illuminate\Http\Client\ConnectionException('refused');
        });
        $resp = $this->withHeaders(self::AUTH)->getJson('/api/v1/users/menu');
        if ($resp->getStatusCode() !== 200) {
            $this->markTestSkipped('上游 users/menu 在测试环境里依赖库，跳过真实路由这一条（中间件已由上面的直接调用覆盖）');
        }
        $this->assertContains('service-provider', array_column($resp->json('menus') ?? [], 'routeKey'));
    }

    // ------------------------------------------------------------------ 活跃打点

    private function pingRequest(int $companyId = 12, int $userId = 5): Request
    {
        $r = Request::create('/api/v1/forms/x', 'GET');
        $r->attributes->set('company_id', $companyId);
        $r->attributes->set('user_id', $userId);

        return $r;
    }

    private function runPing(Request $r): void
    {
        $mw = new Jdy2ActivityPing;
        $resp = $mw->handle($r, fn () => new JsonResponse(['ok' => true]));
        // 中间件实例在 terminate 时是新建的（同线上：非单例），数据靠 request attributes 传
        (new Jdy2ActivityPing)->terminate($r, $resp);
    }

    public function test_activity_ping_once_per_day(): void
    {
        $this->fakeDownstream();
        $this->runPing($this->pingRequest());
        $this->runPing($this->pingRequest());
        $calls = array_values(array_filter($this->partnerCalls, fn ($r) => str_contains($r->url(), '/internal/partner/activity')));
        $this->assertCount(1, $calls);
        $this->assertSame('POST', $calls[0]->method());
        $this->assertSame(['pint-token'], $calls[0]->header('X-Partner-Internal-Token'));
        $this->assertSame(12, $calls[0]['company_id']);
        $this->assertSame(5, $calls[0]['user_id']);
        $this->assertSame(now('Asia/Shanghai')->format('Y-m-d'), $calls[0]['date']);
        $this->assertSame(now('Asia/Shanghai')->format('Y-m-d'), $calls[0]['day']);   // A 认 day
    }

    public function test_activity_ping_carries_salted_ip_and_ua_hashes_only(): void
    {
        // K 包：关联识别信号只传加盐哈希，不传明文；没配盐时不带
        $this->fakeDownstream();
        $this->runPing($this->pingRequest());
        $calls = array_values(array_filter($this->partnerCalls, fn ($r) => str_contains($r->url(), '/internal/partner/activity')));
        $this->assertArrayNotHasKey('ip_hash', $calls[0]->data());
        $this->assertArrayNotHasKey('ua_hash', $calls[0]->data());

        config(['atomic.partner_signal_salt' => 'k-salt']);
        $this->partnerCalls = [];
        $r = Request::create('/api/v1/forms/x', 'GET', [], [], [], ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_USER_AGENT' => 'Mozilla/5.0 Test']);
        $r->attributes->set('company_id', 13);
        $r->attributes->set('user_id', 6);
        $this->runPing($r);
        $calls = array_values(array_filter($this->partnerCalls, fn ($r) => str_contains($r->url(), '/internal/partner/activity')));
        $this->assertCount(1, $calls);
        $body = $calls[0]->data();
        $this->assertSame(hash('sha256', 'k-salt|IP|203.0.113.9'), $body['ip_hash']);
        $this->assertSame(hash('sha256', 'k-salt|DEVICE|Mozilla/5.0 Test'), $body['ua_hash']);
        $raw = $calls[0]->body();
        $this->assertStringNotContainsString('203.0.113.9', $raw);
        $this->assertStringNotContainsString('Mozilla', $raw);
    }

    public function test_activity_ping_failure_does_not_break_and_retries(): void
    {
        $this->fakeDownstream(partner: function () {
            throw new \Illuminate\Http\Client\ConnectionException('refused');
        });
        $this->runPing($this->pingRequest());   // 不抛
        $this->assertFalse(Cache::has('jdy2:partner:act:12:5:'.now('Asia/Shanghai')->format('Ymd')), '失败后去重键要删掉，下次再试');
    }

    public function test_activity_ping_skips_anonymous_and_delegate(): void
    {
        $this->fakeDownstream();
        $this->runPing(Request::create('/api/v1/auth/login', 'POST'));
        $d = $this->pingRequest();
        $d->attributes->set('jdy2_delegate', ['delegate_id' => 3, 'real_user_id' => 8]);
        $this->runPing($d);
        $this->assertSame([], $this->partnerCalls);
    }

    /** @param array<string, string> $headers */
    private function serverHeaders(array $headers): array
    {
        $server = [];
        foreach ($headers as $k => $v) {
            $key = strtoupper(str_replace('-', '_', $k));
            $server[in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true) ? $key : 'HTTP_'.$key] = $v;
        }

        return $server;
    }
}
