<?php

namespace Tests\Feature;

use App\Http\Middleware\InjectPageAdminMenu;
use App\Http\Middleware\Jdy2PlatformMenuGrouper;
use App\Providers\Jdy2AdminMenuServiceProvider;
use App\Providers\Jdy2PageAdminServiceProvider;
use App\Support\Jdy2\GatewayIdentity;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 平台后台 X5（overlay 新增文件）：pages/admin*、survey/admin* 的守卫规则（need platform_admin）、
 * 「自定义页面」「平台模板」菜单注入与分组登记。接口本身在 page-service / survey-service，经已有的转发过去。
 *
 * 跑法（网关目录下）：php artisan test --filter=Jdy2PageAdminGatewayTest
 */
class Jdy2PageAdminGatewayTest extends TestCase
{
    private const AUTH = ['Authorization' => 'Bearer 1|page-admin-test', 'Accept' => 'application/json'];

    /** 同 Jdy2OpsConfigGatewayTest：先建 HTTP Kernel 再启动 Provider，overlay 往 api 组加的中间件才留得住 */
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
            'atomic.page_url' => 'http://page.stub',
            'atomic.page_internal_token' => 'page-gw-token',
            'atomic.survey_url' => 'http://survey.stub',
            'jdy2_guard.me_cache_ttl' => 0,
            'jdy2_guard.me_negative_ttl' => 0,
            'jdy2_page_admin.menu' => true,
        ]);
    }

    /** @var list<string> */
    private array $downstream = [];

    private function fakeDownstream(int $companyId = 1, string $identity = '企业超级管理员', bool $platform = true): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory(app('events')));
        GatewayIdentity::flushMemo();
        Cache::flush();
        $this->downstream = [];
        Http::fake(function (ClientRequest $request) use ($companyId, $identity, $platform) {
            $url = $request->url();
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response(['user_id' => 5, 'company_id' => $companyId, 'username' => 'u', 'identity' => $identity, 'company_status' => 'active'], 200);
            }
            if (str_contains($url, 'company.stub') && str_contains($url, '/companies/me/subscription')) {
                return Http::response(['is_platform' => $platform, 'readonly' => false, 'status' => 'active', 'exempt' => true], 200);
            }
            if (str_contains($url, 'company.stub') && str_contains($url, '/admin-perm/effective')) {
                $level = $identity === '企业超级管理员' ? 'super_admin' : ($identity === '管理员' ? 'admin' : 'employee');

                return Http::response(['permission_level' => $level, 'perm_keys' => []], 200);
            }
            if (str_contains($url, 'page.stub') || str_contains($url, 'survey.stub')) {
                $this->downstream[] = $request->method().' '.$url;

                return Http::response(['ok' => true], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });
    }

    // ------------------------------------------------------------------ 守卫

    public function test_guard_lets_platform_admins_through_to_page_service(): void
    {
        foreach (['企业超级管理员', '管理员'] as $who) {
            $this->fakeDownstream(1, $who, true);
            $this->withHeaders(self::AUTH)->getJson('/api/v1/pages/admin/assist-access')->assertOk();
            $this->assertNotEmpty(array_filter($this->downstream, fn ($u) => str_contains($u, 'page.stub/api/v1/pages/admin/assist-access')), $who);
        }
    }

    public function test_guard_blocks_platform_member_and_other_companies(): void
    {
        $cases = [[1, '企业成员', true], [12, '企业超级管理员', false], [12, '管理员', false]];
        foreach ($cases as [$cid, $who, $platform]) {
            $this->fakeDownstream($cid, $who, $platform);
            foreach ([
                ['GET', '/api/v1/pages/admin/overview'],
                ['PUT', '/api/v1/pages/admin/assist-access'],
                ['POST', '/api/v1/pages/admin/templates/3/publish'],
                ['GET', '/api/v1/survey/admin/templates'],
                ['POST', '/api/v1/survey/admin/templates/3/publish'],
                ['GET', '/api/v1/PAGES/Admin/overview'],
                ['GET', '/api/v1/pages/admin'],
            ] as [$method, $uri]) {
                $status = $this->withHeaders(self::AUTH + ['X-Platform-Admin' => '1', 'X-Company-Id' => '1'])->json($method, $uri, ['confirm' => true, 'reason' => 'x'])->status();
                $this->assertContains($status, [403, 404], "{$who}@{$cid} {$method} {$uri}");
            }
            $this->assertSame([], $this->downstream, '一个都不该转发到服务');
        }
    }

    public function test_tenant_template_routes_are_not_platform_only(): void
    {
        // 企业端「从平台模板创建」不在守卫表里：普通企业管理员照常转发（服务自己按设计权限判）
        $this->fakeDownstream(12, '管理员', false);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/pages/templates')->assertOk();
        $this->assertNotEmpty(array_filter($this->downstream, fn ($u) => str_contains($u, 'page.stub/api/v1/pages/templates')));
    }

    public function test_requires_login(): void
    {
        Http::fake(fn () => Http::response(['message' => 'Unauthenticated.'], 401));
        $this->getJson('/api/v1/pages/admin/overview')->assertStatus(401);
        $this->getJson('/api/v1/survey/admin/templates')->assertStatus(401);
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
        $menus = [['routeKey' => 'home'], ['routeKey' => 'platform-manage', 'children' => [['routeKey' => 'platform-manage_ai-models']]], ['routeKey' => 'user-center']];
        $mw = new InjectPageAdminMenu;

        foreach (['企业超级管理员', '管理员'] as $who) {
            GatewayIdentity::flushMemo();
            $out = $mw->handle($this->menuRequest(1, $who), fn () => new JsonResponse(['menus' => $menus]))->getData(true)['menus'];
            $this->assertSame(['platform-manage_ai-models', 'platform-manage_sys-custom-page', 'platform-manage_sys-templates'], array_column($out[1]['children'], 'routeKey'));
            $again = $mw->handle($this->menuRequest(1, $who), fn () => new JsonResponse(['menus' => $out]))->getData(true)['menus'];
            $this->assertCount(3, $again[1]['children'], '再过一遍不重复');
        }
        GatewayIdentity::flushMemo();
        $this->assertSame($menus, $mw->handle($this->menuRequest(1, '企业成员'), fn () => new JsonResponse(['menus' => $menus]))->getData(true)['menus']);
        GatewayIdentity::flushMemo();
        $this->assertSame($menus, $mw->handle($this->menuRequest(12, '企业超级管理员'), fn () => new JsonResponse(['menus' => $menus]))->getData(true)['menus']);
        config(['jdy2_page_admin.menu' => false]);
        GatewayIdentity::flushMemo();
        $this->assertSame($menus, $mw->handle($this->menuRequest(1, '企业超级管理员'), fn () => new JsonResponse(['menus' => $menus]))->getData(true)['menus']);
    }

    public function test_menu_keys_registered_in_groups(): void
    {
        $groups = [];
        foreach ((array) config('jdy2_platform_menu.groups') as $g) {
            $groups[$g['key']] = $g['items'];
        }
        $this->assertContains('platform-manage_sys-custom-page', $groups['platform-manage_g-system']);
        $this->assertContains('platform-manage_sys-templates', $groups['platform-manage_g-content']);

        Http::fake();
        Cache::put('company_subscription_snapshot:1', ['is_platform' => true], 60);
        $menus = [['routeKey' => 'platform-manage', 'children' => [['routeKey' => 'platform-manage_push-message-manage']]]];
        $out = (new InjectPageAdminMenu)->handle($this->menuRequest(1, '企业超级管理员'), fn () => new JsonResponse(['menus' => $menus]))->getData(true)['menus'];
        $conf = config('jdy2_platform_menu');
        $conf['enabled'] = true;
        $pm = Jdy2PlatformMenuGrouper::group($out, $conf)[0]['children'];
        $keys = array_column($pm, 'routeKey');
        $this->assertContains('platform-manage_g-system', $keys);
        $this->assertContains('platform-manage_g-content', $keys);
        $this->assertNotContains('platform-manage_g-other', $keys, 'X5 的两页不该落进「其他」');
    }

    public function test_menu_injector_order_on_real_app(): void
    {
        /** @var Router $router */
        $router = $this->app->make(Router::class);
        $check = function () use ($router): void {
            $api = array_values($router->getMiddlewareGroups()['api'] ?? []);
            $i = array_search(InjectPageAdminMenu::class, $api, true);
            $g = array_search(Jdy2PlatformMenuGrouper::class, $api, true);
            $this->assertNotFalse($i, 'InjectPageAdminMenu 应已挂进 api 组');
            $this->assertCount(1, array_keys($api, InjectPageAdminMenu::class, true));
            $this->assertNotFalse($g);
            $this->assertGreaterThan($g, $i, 'InjectPageAdminMenu 必须在 Grouper 内层（先注入、后分组）');
        };
        $check();
        Jdy2AdminMenuServiceProvider::place($router);
        $check();
        Jdy2PageAdminServiceProvider::place($router);
        $check();
    }
}
