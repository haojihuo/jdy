<?php

namespace Tests\Feature;

use App\Http\Middleware\EnforceBillingFeatures;
use App\Http\Middleware\InjectWebsiteMenu;
use App\Providers\Jdy2WebsiteMenuServiceProvider;
use App\Support\Jdy2\GatewayIdentity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 企业官网 S3（overlay 新增文件）：企业端「官网」菜单注入 —— f_website 闸门、角色、开关、幂等、挂载位置。
 * billing 权益快照直接写进 EnforceBillingFeatures 的缓存键，不连任何真服务。
 *
 * 跑法（网关目录下）：php artisan test --filter=Jdy2WebsiteMenuGatewayTest
 */
class Jdy2WebsiteMenuGatewayTest extends TestCase
{
    /** 同 Jdy2PageAdminGatewayTest：先建 HTTP Kernel 再启动 Provider，overlay 往 api 组加的中间件才留得住 */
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
        Http::fake(fn () => Http::response(['message' => 'no network in this test'], 500));
        config([
            'atomic.company_url' => 'http://company.stub',
            'atomic.billing_url' => 'http://billing.stub',
            'atomic.billing_internal_token' => 'billing-internal-x',
            'atomic.billing_enforce' => true,
            'jdy2_website_menu.menu' => true,
            'jdy2_website_menu.roles' => ['super_admin', 'admin'],
        ]);
        Cache::put('company_subscription_snapshot:1', ['is_platform' => true], 60);
        Cache::put('company_subscription_snapshot:12', ['is_platform' => false], 60);
    }

    private function menuRequest(int $companyId, string $identity, string $path = '/api/v1/users/menu', string $method = 'GET'): Request
    {
        $request = Request::create($path, $method);
        $request->attributes->set('company_id', $companyId);
        $request->attributes->set('user_id', 5);
        $request->attributes->set('jdy2_me', ['user_id' => 5, 'company_id' => $companyId, 'identity' => $identity]);

        return $request;
    }

    /** @param array<string, mixed>|null $snap */
    private function snapshot(int $companyId, ?array $snap): void
    {
        Cache::put(EnforceBillingFeatures::cacheKey($companyId), $snap ?? ['__fail' => 1], 60);
    }

    /** @return list<array<string, mixed>> */
    private function menusFor(int $companyId, string $identity, array $menus): array
    {
        GatewayIdentity::flushMemo();

        return (new InjectWebsiteMenu)->handle($this->menuRequest($companyId, $identity), fn () => new JsonResponse(['menus' => $menus]))->getData(true)['menus'];
    }

    private const BASE = [['routeKey' => 'home'], ['routeKey' => 'cube'], ['routeKey' => 'user-center']];

    public function test_injected_for_admins_when_plan_has_feature(): void
    {
        $this->snapshot(12, ['enforce' => true, 'features' => ['f_website' => 1]]);
        foreach (['企业超级管理员', '管理员'] as $who) {
            $out = $this->menusFor(12, $who, self::BASE);
            $this->assertSame(['home', 'cube', 'website', 'user-center'], array_column($out, 'routeKey'), $who);
            $this->assertSame(
                ['website_overview', 'website_editor', 'website_style', 'website_content', 'website_settings', 'website_publish'],
                array_column($out[2]['children'], 'routeKey'),
            );
            $again = $this->menusFor(12, $who, $out);
            $this->assertCount(1, array_keys(array_column($again, 'routeKey'), 'website'), '再过一遍不重复');
        }
    }

    public function test_hidden_when_plan_lacks_feature(): void
    {
        foreach ([0, '0', false, null] as $off) {
            $this->snapshot(12, ['enforce' => true, 'features' => ['f_website' => $off, 'f_survey' => 1]]);
            $this->assertSame(self::BASE, $this->menusFor(12, '企业超级管理员', self::BASE), var_export($off, true));
        }
    }

    public function test_hidden_for_plain_members_and_switch_off(): void
    {
        $this->snapshot(12, ['enforce' => true, 'features' => ['f_website' => 1]]);
        $this->assertSame(self::BASE, $this->menusFor(12, '企业成员', self::BASE));
        $this->assertSame(self::BASE, $this->menusFor(12, '', self::BASE));

        config(['jdy2_website_menu.roles' => ['super_admin']]);
        $this->assertSame(self::BASE, $this->menusFor(12, '管理员', self::BASE), '角色名单可收紧到只给超管');
        $this->assertContains('website', array_column($this->menusFor(12, '企业超级管理员', self::BASE), 'routeKey'));

        config(['jdy2_website_menu.menu' => false]);
        $this->assertSame(self::BASE, $this->menusFor(12, '企业超级管理员', self::BASE));
    }

    public function test_fail_open_cases_follow_billing_rules(): void
    {
        // 平台企业：快照说没有也放行
        $this->snapshot(1, ['enforce' => true, 'features' => ['f_website' => 0]]);
        $this->assertContains('website', array_column($this->menusFor(1, '企业超级管理员', self::BASE), 'routeKey'), '平台企业');

        // exempt / enforce=false / 快照没有这个键 / billing 不通 / 计费总开关关
        foreach ([
            'exempt' => ['exempt' => true, 'features' => ['f_website' => 0]],
            'enforce_off' => ['enforce' => false, 'features' => ['f_website' => 0]],
            'no_key' => ['enforce' => true, 'features' => ['f_survey' => 1]],
            'billing_down' => null,
        ] as $case => $snap) {
            $this->snapshot(12, $snap);
            $this->assertContains('website', array_column($this->menusFor(12, '管理员', self::BASE), 'routeKey'), $case);
        }
        $this->snapshot(12, ['enforce' => true, 'features' => ['f_website' => 0]]);
        config(['atomic.billing_enforce' => false]);
        $this->assertContains('website', array_column($this->menusFor(12, '管理员', self::BASE), 'routeKey'), 'BILLING_ENFORCE=false');
    }

    public function test_other_requests_untouched(): void
    {
        $this->snapshot(12, ['enforce' => true, 'features' => ['f_website' => 1]]);
        $mw = new InjectWebsiteMenu;
        foreach ([['/api/v1/users/menu', 'POST'], ['/api/v1/users/menus', 'GET'], ['/api/v1/auth/me', 'GET']] as [$path, $method]) {
            GatewayIdentity::flushMemo();
            $out = $mw->handle($this->menuRequest(12, '企业超级管理员', $path, $method), fn () => new JsonResponse(['menus' => self::BASE]))->getData(true);
            $this->assertSame(['menus' => self::BASE], $out, "{$method} {$path}");
        }
        // 没有企业上下文 / 非 200 / 返回体不是菜单
        GatewayIdentity::flushMemo();
        $this->assertSame(self::BASE, $mw->handle($this->menuRequest(0, '企业超级管理员'), fn () => new JsonResponse(['menus' => self::BASE]))->getData(true)['menus']);
        $r = $mw->handle($this->menuRequest(12, '企业超级管理员'), fn () => new JsonResponse(['menus' => self::BASE], 500));
        $this->assertSame(500, $r->getStatusCode());
        $this->assertSame(['menus' => self::BASE], $r->getData(true));
        $r = $mw->handle($this->menuRequest(12, '企业超级管理员'), fn () => new JsonResponse(['oops' => 1]));
        $this->assertSame(['oops' => 1], $r->getData(true));
    }

    public function test_menu_injector_registered_on_real_app(): void
    {
        /** @var Router $router */
        $router = $this->app->make(Router::class);
        $check = function () use ($router): void {
            $api = array_values($router->getMiddlewareGroups()['api'] ?? []);
            $this->assertCount(1, array_keys($api, InjectWebsiteMenu::class, true), 'InjectWebsiteMenu 应在 api 组里且只有一份');
        };
        $check();
        Jdy2WebsiteMenuServiceProvider::place($router);
        $check();
        $this->assertTrue((bool) config('jdy2_website_menu.menu'));
    }
}
