<?php

namespace Tests\Feature;

use App\Http\Middleware\Jdy2GatewayResponseFilter;
use App\Support\Jdy2\GatewayIdentity;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * AI 生成增强（契约 17 · A1 / A7）的菜单下发（overlay 新增文件，AIK 集成）：
 *  - 企业端：有 AI 工作台权限的人多下发 ai-settings、ai-settings_rules（不进侧栏，只给前端做准入）；
 *  - 平台端：平台企业的超级管理员在「平台管理」下多「AI 模型主备」「AI 生成规则」。
 *
 * 跑法（网关目录下）：php artisan test --filter=Jdy2AiMenuGatewayTest。全部 Http::fake，不连库。
 */
class Jdy2AiMenuGatewayTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        GatewayIdentity::flushMemo();
        Cache::flush();
        config([
            'atomic.company_url' => 'http://company.stub',
            'atomic.ai_url' => '',
            'jdy2_guard.menu_grant' => true,
            'jdy2_guard.menu_grant_all' => [],
            'jdy2_guard.menu_grant_ai' => ['ai-system', 'ai-studio', 'ai-settings', 'ai-settings_rules'],
            'jdy2_guard.menu_platform_ai' => ['platform-manage_ai-models', 'platform-manage_ai-rules'],
            'jdy2_guard.menu_hidden_route_keys' => [],
        ]);
    }

    private function fakeCompany(bool $platform, string $level): void
    {
        Http::fake(function (ClientRequest $request) use ($platform, $level) {
            $url = $request->url();
            if (str_contains($url, '/companies/me/subscription')) {
                return Http::response(['is_platform' => $platform, 'status' => 'active'], 200);
            }
            if (str_contains($url, '/admin-perm/effective')) {
                return Http::response(['permission_level' => $level, 'perm_keys' => []], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });
    }

    /** @param list<array<string, mixed>> $menus */
    private function run_(array $menus, int $companyId = 1): array
    {
        $request = Request::create('/api/v1/users/menu', 'GET');
        $request->attributes->set('company_id', $companyId);
        $request->attributes->set('user_id', 5);

        return (new Jdy2GatewayResponseFilter)->handle($request, fn () => new JsonResponse(['menus' => $menus]))->getData(true)['menus'];
    }

    /** @param list<array<string, mixed>> $nodes */
    private function keys(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $n) {
            $out[] = $n['routeKey'] ?? null;
            foreach ((array) ($n['children'] ?? []) as $c) {
                $out[] = $c['routeKey'] ?? null;
            }
        }

        return $out;
    }

    public function test_enterprise_rules_page_granted_with_ai_access(): void
    {
        $this->fakeCompany(false, 'employee');
        $keys = $this->keys($this->run_([['routeKey' => 'home'], ['routeKey' => 'basic-settings_cube-system']], 12));
        $this->assertContains('ai-settings', $keys);
        $this->assertContains('ai-settings_rules', $keys);
        // 普通企业：没有平台 AI 页面
        $this->assertNotContains('platform-manage_ai-models', $keys);
        $this->assertNotContains('platform-manage', $keys);
    }

    public function test_enterprise_rules_page_not_granted_without_ai_access(): void
    {
        $this->fakeCompany(false, 'employee');
        $keys = $this->keys($this->run_([['routeKey' => 'home']], 12));
        $this->assertNotContains('ai-settings_rules', $keys);
    }

    public function test_platform_super_admin_gets_ai_pages_under_platform_manage(): void
    {
        $this->fakeCompany(true, 'super_admin');
        $menus = [
            ['routeKey' => 'home'],
            ['routeKey' => 'platform-manage', 'children' => [['routeKey' => 'platform-manage_package-config']]],
            ['routeKey' => 'user-center'],
        ];
        $out = $this->run_($menus);
        $this->assertSame(
            ['platform-manage_package-config', 'platform-manage_ai-models', 'platform-manage_ai-rules'],
            array_column($out[1]['children'], 'routeKey')
        );

        // 再过一遍不重复
        GatewayIdentity::flushMemo();
        $again = $this->run_($out);
        $this->assertCount(3, $again[1]['children']);
    }

    public function test_platform_parent_created_when_missing(): void
    {
        $this->fakeCompany(true, 'super_admin');
        $out = $this->run_([['routeKey' => 'home'], ['routeKey' => 'user-center']]);
        $this->assertSame(['home', 'platform-manage', 'user-center'], array_column($out, 'routeKey'));
        $this->assertSame(['platform-manage_ai-models', 'platform-manage_ai-rules'], array_column($out[1]['children'], 'routeKey'));
    }

    public function test_platform_pages_not_granted_to_admin_or_other_companies(): void
    {
        // 平台企业的普通管理员（ai-service 只认 super_admin）
        $this->fakeCompany(true, 'admin');
        $this->assertNotContains('platform-manage_ai-models', $this->keys($this->run_([['routeKey' => 'home']])));

        // 普通企业的超管
        Http::swap(new \Illuminate\Http\Client\Factory(app('events')));
        GatewayIdentity::flushMemo();
        Cache::flush();
        $this->fakeCompany(false, 'super_admin');
        $this->assertNotContains('platform-manage_ai-rules', $this->keys($this->run_([['routeKey' => 'home']], 12)));
    }

    public function test_platform_pages_switch_off(): void
    {
        config(['jdy2_guard.menu_platform_ai' => []]);
        $this->fakeCompany(true, 'super_admin');
        $this->assertNotContains('platform-manage_ai-models', $this->keys($this->run_([['routeKey' => 'home']])));
    }

    /** 平台教程问答（product/guide）：两个页面默认在下发清单里、有中文名、归在「AI 配置」组；企业用户拿不到 */
    public function test_guide_pages_only_for_platform_admin(): void
    {
        $guard = require base_path('config/jdy2_guard.php');
        $keys = ['platform-manage_guide-chat', 'platform-manage_sys-guide'];
        if (getenv('JDY2_GW_MENU_PLATFORM_AI') === false) {
            $this->assertSame([], array_diff($keys, $guard['menu_platform_ai']));
        }
        config(['jdy2_guard.menu_platform_ai' => $keys]);
        $this->fakeCompany(true, 'super_admin');
        $out = $this->run_([['routeKey' => 'home'], ['routeKey' => 'platform-manage', 'children' => []]]);
        $this->assertSame(['教程问答', '教程资料库'], array_column($out[1]['children'], 'title'), '配置功能关着时还叫教程问答');
        config(['jdy2_guard.guide_config_enabled' => true]);
        $out = $this->run_([['routeKey' => 'home'], ['routeKey' => 'platform-manage', 'children' => []]]);
        $this->assertSame(['AI 配置助手', '教程资料库'], array_column($out[1]['children'], 'title'));

        $groups = array_column((require base_path('config/jdy2_platform_menu.php'))['groups'], 'items', 'key');
        $this->assertSame([], array_diff($keys, $groups['platform-manage_g-ai']));
    }

    public function test_guide_pages_not_granted_to_tenant_super_admin(): void
    {
        $keys = ['platform-manage_guide-chat', 'platform-manage_sys-guide'];
        config(['jdy2_guard.menu_platform_ai' => $keys]);
        $this->fakeCompany(false, 'super_admin');
        $this->assertSame([], array_intersect($keys, $this->keys($this->run_([['routeKey' => 'home']], 12))));
    }

    public function test_guide_routes_map_to_their_own_permission_points(): void
    {
        $routes = (require base_path('config/jdy2_ops_perm.php'))['routes'];
        $perm = function (string $m, string $path) use ($routes): string {
            foreach ($routes as $r) {
                if (($r['m'] === '*' || $r['m'] === $m) && preg_match('#^(?:'.$r['p'].')#i', $path) === 1) {
                    return $r['perm'];
                }
            }

            return '';
        };
        $g = 'ai-generator/platform-content/guide';
        $this->assertSame('ops:ai:guide:view', $perm('W', $g.'/sessions/3/ask/stream'));
        $this->assertSame('ops:ai:guide:view', $perm('R', $g.'/turns/3'));
        $this->assertSame('ops:ai:guide-kb:view', $perm('R', $g.'/entries'));
        // AI 配置助手（product/34）
        $this->assertSame('ops:ai:guide:view', $perm('R', $g.'/cards/3'));
        $this->assertSame('ops:ai:guide:view', $perm('R', $g.'/config/changes'));
        $this->assertSame('ops:ai:guide-config:edit', $perm('W', $g.'/cards/3/approve'));
        $this->assertSame('ops:ai:guide-config:edit', $perm('W', $g.'/config/changes/3/withdraw'));
        $this->assertSame('ops:ai:guide-config:approve', $perm('W', $g.'/config/changes/3/approve'));
        foreach (['/entries/3', '/rebuild', '/images', '/gaps/1'] as $p) {
            $this->assertSame('ops:ai:guide-kb:edit', $perm('W', $g.$p));
        }
        // SSE 路由要排在通配转发前面
        $hit = app('router')->getRoutes()->match(Request::create('/api/v1/'.$g.'/sessions/3/ask/stream', 'POST'));
        $this->assertStringEndsWith('streamGuideAsk', $hit->getActionName());
    }
}
