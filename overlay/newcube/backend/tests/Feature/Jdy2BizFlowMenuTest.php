<?php

namespace Tests\Feature;

use App\Http\Middleware\Jdy2GatewayResponseFilter;
use App\Http\Middleware\Jdy2PlatformMenuGrouper;
use App\Support\Jdy2\GatewayIdentity;
use App\Support\Jdy2\Jdy2OpsMenuFilter;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 「业务流程」页（product/biz-flow）的菜单下发（overlay 新增文件）：
 *  - 只有平台企业的超级管理员拿得到，走真实的 注入 → 分组 两层，排在「平台管理」最后；
 *  - 开启按员工权限裁菜单（JDY2_OPS_RBAC_ENFORCE=on）时，没登记权限点的页面对超管照常显示。
 *
 * 跑法（网关目录下）：php vendor/bin/phpunit tests/Feature/Jdy2BizFlowMenuTest.php。全部 Http::fake，不连库。
 */
class Jdy2BizFlowMenuTest extends TestCase
{
    private const KEY = 'platform-manage_biz-flow';

    protected function setUp(): void
    {
        parent::setUp();
        GatewayIdentity::flushMemo();
        Cache::flush();
        config([
            'atomic.company_url' => 'http://company.stub',
            'atomic.ai_url' => '',
            'jdy2_guard.menu_grant' => false,
            'jdy2_guard.menu_platform_ai' => ['platform-manage_ai-models', self::KEY, 'platform-manage_guide-chat'],
            'jdy2_guard.menu_hidden_route_keys' => [],
            'jdy2_platform_menu.enabled' => true,
            'jdy2_ops.enforce' => 'shadow',
            'jdy2_ops.url' => 'http://ops.stub',
            'jdy2_ops.gateway_token' => 'test',
            'jdy2_ops.cache_ttl' => 0,
        ]);
    }

    /** @param array<string, mixed>|null $staff ops-service 返回的员工画像；null = 问不到 */
    private function fake(bool $platform, string $level, ?array $staff = null): void
    {
        Http::fake(function (ClientRequest $request) use ($platform, $level, $staff) {
            $url = $request->url();
            if (str_contains($url, '/companies/me/subscription')) {
                return Http::response(['is_platform' => $platform, 'status' => 'active'], 200);
            }
            if (str_contains($url, '/admin-perm/effective')) {
                return Http::response(['permission_level' => $level, 'perm_keys' => []], 200);
            }
            if (str_contains($url, '/internal/ops/staff/resolve') && $staff !== null) {
                return Http::response(['data' => $staff], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });
    }

    /** 走 Grouper（外层）→ ResponseFilter（内层），返回「平台管理」的 children */
    private function platformChildren(int $companyId = 1): array
    {
        $request = Request::create('/api/v1/users/menu', 'GET');
        $request->attributes->set('company_id', $companyId);
        $request->attributes->set('user_id', 5);
        $inner = fn ($r) => (new Jdy2GatewayResponseFilter)->handle($r, fn () => new JsonResponse(['menus' => [['routeKey' => 'home']]]));
        $menus = (new Jdy2PlatformMenuGrouper)->handle($request, $inner)->getData(true)['menus'];
        foreach ($menus as $m) {
            if ($m['routeKey'] === 'platform-manage') {
                return $m['children'];
            }
        }

        return [];
    }

    public function test_in_default_list(): void
    {
        if (getenv('JDY2_GW_MENU_PLATFORM_AI') !== false) {
            $this->markTestSkipped('环境变量覆盖了默认清单');
        }
        $this->assertContains(self::KEY, (require base_path('config/jdy2_guard.php'))['menu_platform_ai']);
    }

    public function test_platform_super_admin_gets_it_as_last_item(): void
    {
        $this->fake(true, 'super_admin');
        $children = $this->platformChildren();
        $this->assertSame(['platform-manage_g-ai', self::KEY], array_column($children, 'routeKey'));
        $this->assertSame(['routeKey' => self::KEY, 'title' => '业务流程', 'localIcon' => 'menu-approval-flow'], $children[1]);
        // 其他页面的图标不变
        $this->assertSame(['menu-system-manage', 'menu-system-manage'], array_column($children[0]['children'], 'localIcon'));
    }

    public function test_platform_admin_does_not_get_it(): void
    {
        $this->fake(true, 'admin');
        $this->assertSame([], $this->platformChildren());
    }

    public function test_tenant_super_admin_does_not_get_it(): void
    {
        $this->fake(false, 'super_admin');
        $this->assertSame([], $this->platformChildren(12));
    }

    public function test_ops_rbac_on_keeps_it_for_super_staff(): void
    {
        config(['jdy2_ops.enforce' => 'on']);
        $governed = ['platform-manage_ai-models', 'platform-manage_guide-chat'];
        $this->fake(true, 'super_admin', ['is_staff' => true, 'active' => true, 'is_super' => true, 'menu_all' => true, 'menu_keys' => [], 'governed_menus' => $governed, 'perms' => []]);
        $this->assertSame(['platform-manage_g-ai', self::KEY], array_column($this->platformChildren(), 'routeKey'));
    }

    public function test_ops_rbac_on_keeps_it_for_company_super_admin_who_is_not_super_staff(): void
    {
        // 企业超管但在员工表里不是超管：登记过权限点的页面按权限裁，「业务流程」没登记，不裁
        config(['jdy2_ops.enforce' => 'on']);
        $governed = ['platform-manage_ai-models', 'platform-manage_guide-chat'];
        $this->fake(true, 'super_admin', ['is_staff' => true, 'active' => true, 'is_super' => false, 'menu_all' => false, 'menu_keys' => [], 'governed_menus' => $governed, 'perms' => []]);
        $this->assertSame([self::KEY], array_column($this->platformChildren(), 'routeKey'));
    }

    public function test_ops_filter_drops_every_platform_page_when_directory_unreachable(): void
    {
        // 现状记录：ops-service 问不到时平台页面一律收起（含「业务流程」），不是本页特有
        $menus = [['routeKey' => 'platform-manage', 'children' => [['routeKey' => 'platform-manage_ai-models'], ['routeKey' => self::KEY]]]];
        $this->assertSame([], Jdy2OpsMenuFilter::filter($menus, null, [])[0]['children']);
        $this->assertSame([self::KEY], array_column(Jdy2OpsMenuFilter::filter($menus, ['platform-manage_ai-models' => 0], [])[0]['children'], 'routeKey'));
    }
}
