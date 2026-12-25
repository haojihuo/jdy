<?php

namespace Tests\Feature;

use App\Http\Middleware\InjectWebsiteAdminMenu;
use App\Http\Middleware\Jdy2OpsPerm;
use App\Http\Middleware\Jdy2PlatformMenuGrouper;
use App\Providers\Jdy2AdminMenuServiceProvider;
use App\Providers\Jdy2WebsiteAdminServiceProvider;
use App\Support\Jdy2\GatewayIdentity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 企业官网 S5（overlay 新增文件）：平台「企业官网」菜单注入、分组登记、website-admin/* 的权限点映射（Y1 写法）。
 * 接口本身在 site-service（S1 WebsiteBridge 转发），这里不测转发。
 *
 * 跑法（网关目录下）：php artisan test --filter=Jdy2WebsiteAdminGatewayTest
 */
class Jdy2WebsiteAdminGatewayTest extends TestCase
{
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
            'jdy2_guard.me_cache_ttl' => 0,
            'jdy2_guard.me_negative_ttl' => 0,
            'jdy2_website_admin.menu' => true,
        ]);
    }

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
        $menus = [['routeKey' => 'home'], ['routeKey' => 'platform-manage', 'children' => [['routeKey' => 'platform-manage_sys-templates']]], ['routeKey' => 'user-center']];
        $mw = new InjectWebsiteAdminMenu;

        foreach (['企业超级管理员', '管理员'] as $who) {
            GatewayIdentity::flushMemo();
            $out = $mw->handle($this->menuRequest(1, $who), fn () => new JsonResponse(['menus' => $menus]))->getData(true)['menus'];
            $this->assertSame(['platform-manage_sys-templates', 'platform-manage_sys-website'], array_column($out[1]['children'], 'routeKey'));
            $again = $mw->handle($this->menuRequest(1, $who), fn () => new JsonResponse(['menus' => $out]))->getData(true)['menus'];
            $this->assertCount(2, $again[1]['children'], '再过一遍不重复');
        }
        GatewayIdentity::flushMemo();
        $this->assertSame($menus, $mw->handle($this->menuRequest(1, '企业成员'), fn () => new JsonResponse(['menus' => $menus]))->getData(true)['menus'], '平台企业普通成员不下发');
        GatewayIdentity::flushMemo();
        $this->assertSame($menus, $mw->handle($this->menuRequest(12, '企业超级管理员'), fn () => new JsonResponse(['menus' => $menus]))->getData(true)['menus'], '别的企业超管不下发');
        config(['jdy2_website_admin.menu' => false]);
        GatewayIdentity::flushMemo();
        $this->assertSame($menus, $mw->handle($this->menuRequest(1, '企业超级管理员'), fn () => new JsonResponse(['menus' => $menus]))->getData(true)['menus'], '开关关不下发');
    }

    public function test_inject_creates_parent_before_user_center(): void
    {
        $out = InjectWebsiteAdminMenu::inject([['routeKey' => 'home'], ['routeKey' => 'user-center']]);
        $this->assertSame(['home', 'platform-manage', 'user-center'], array_column($out, 'routeKey'));
        $this->assertSame('platform-manage_sys-website', $out[1]['children'][0]['routeKey']);
        // 已分组（g-content 里已有）不重复加
        $grouped = [['routeKey' => 'platform-manage', 'children' => [['routeKey' => 'platform-manage_g-content', 'children' => [['routeKey' => 'platform-manage_sys-website']]]]]];
        $this->assertSame($grouped, InjectWebsiteAdminMenu::inject($grouped));
    }

    public function test_menu_key_registered_in_g_content(): void
    {
        $groups = [];
        foreach ((array) config('jdy2_platform_menu.groups') as $g) {
            $groups[$g['key']] = $g['items'];
        }
        $this->assertContains('platform-manage_sys-website', $groups['platform-manage_g-content']);

        $menus = InjectWebsiteAdminMenu::inject([['routeKey' => 'platform-manage', 'children' => [['routeKey' => 'platform-manage_push-message-manage']]]]);
        $conf = config('jdy2_platform_menu');
        $conf['enabled'] = true;
        $pm = Jdy2PlatformMenuGrouper::group($menus, $conf)[0]['children'];
        $keys = array_column($pm, 'routeKey');
        $this->assertContains('platform-manage_g-content', $keys);
        $this->assertNotContains('platform-manage_g-other', $keys, '企业官网不该落进「其他」');
    }

    public function test_menu_injector_order_on_real_app(): void
    {
        /** @var Router $router */
        $router = $this->app->make(Router::class);
        $check = function () use ($router): void {
            $api = array_values($router->getMiddlewareGroups()['api'] ?? []);
            $i = array_search(InjectWebsiteAdminMenu::class, $api, true);
            $g = array_search(Jdy2PlatformMenuGrouper::class, $api, true);
            $this->assertNotFalse($i, 'InjectWebsiteAdminMenu 应已挂进 api 组');
            $this->assertCount(1, array_keys($api, InjectWebsiteAdminMenu::class, true));
            $this->assertNotFalse($g);
            $this->assertGreaterThan($g, $i, '必须在 Grouper 内层（先注入、后分组）');
        };
        $check();
        Jdy2AdminMenuServiceProvider::place($router);
        $check();
        Jdy2WebsiteAdminServiceProvider::place($router);
        $check();
    }

    public function test_ops_perm_table_maps_website_admin_routes(): void
    {
        $cases = [
            ['website-admin/overview', true, 'ops:content:website:view', false],
            ['website-admin/sites', true, 'ops:content:website:view', false],
            ['website-admin/sites/12/preview', true, 'ops:content:website:view', false],
            ['website-admin/safety/reviews', true, 'ops:content:website:view', false],
            ['website-admin/sites/12/status-changes', false, 'ops:content:website-status:edit', true],
            ['website-admin/status-changes/changes/3/approve', false, 'ops:content:website-status:approve', true],
            ['website-admin/status-changes/changes/3/reject', false, 'ops:content:website-status:approve', true],
            ['website-admin/status-changes/changes/3/withdraw', false, 'ops:content:website-status:edit', false],
            ['website-admin/sites/12/assist/config', false, 'ops:content:website-assist:sensitive', true],
            ['website-admin/safety/words', false, 'ops:content:website-safety:edit', false],
            ['website-admin/safety/reviews/9/approve', false, 'ops:content:website-safety:edit', false],
            ['website-admin/cdn/settings', true, 'ops:content:website-domain:view', false],
            ['website-admin/cdn/usage', true, 'ops:content:website-domain:view', false],
            ['website-admin/cdn/test', false, 'ops:content:website-domain:view', false],
            ['website-admin/cdn/test/x', false, 'ops:content:website-domain:edit', true],
            ['website-admin/cdn/tests', false, 'ops:content:website-domain:edit', true],
            ['website-admin/cdn/settings', false, 'ops:content:website-domain:edit', true],
            ['website-admin/cdn/domains/3', false, 'ops:content:website-domain:edit', true],
            ['website-admin/cdn/domains/3/approve', false, 'ops:content:website-domain:edit', true],
            ['website-admin/cdn/rotate-origin-key', false, 'ops:content:website-domain:edit', true],
            ['website-admin/cdnx', false, 'ops:content:website-safety:edit', false],
            ['website-admin/cdnx', true, 'ops:content:website:view', false],
            ['website-admin/anything-else', false, 'ops:content:website-safety:edit', false],
        ];
        foreach ($cases as [$path, $read, $perm, $stepup]) {
            [$got, $always] = Jdy2OpsPerm::lookup($path, $read);
            $this->assertSame($perm, $got, $path);
            $this->assertSame($stepup, $always, $path.' stepup');
        }
        $this->assertContains('website-admin', (array) config('jdy2_ops_perm.platform_prefixes'));
        foreach (['ops:content:website-status:edit', 'ops:content:website-status:approve', 'ops:content:website-assist:sensitive', 'ops:content:website-domain:edit'] as $l3) {
            $this->assertContains($l3, (array) config('jdy2_ops_perm.stepup_perms'));
        }
        // 企业端 website/* 不是平台接口
        $this->assertNull(Jdy2OpsPerm::lookup('website/content/forms', true)[0]);
    }
}
