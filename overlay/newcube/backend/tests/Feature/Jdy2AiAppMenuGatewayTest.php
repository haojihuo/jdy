<?php

namespace Tests\Feature;

use App\Http\Middleware\Jdy2AiAppMenuFilter;
use App\Http\Middleware\Jdy2GatewayResponseFilter;
use App\Support\Jdy2\GatewayIdentity;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * R1（2026-12-17）AI 应用权限的菜单整理（overlay 新增文件）：没勾的 AI / 问卷 / 自定义页面菜单不下发，前端路由准入随之 403。
 * 跑法（网关目录下）：php artisan test --filter=Jdy2AiAppMenuGatewayTest。全部 Http::fake，不连库。
 */
class Jdy2AiAppMenuGatewayTest extends TestCase
{
    private array $apps = [];

    private string $level = 'admin';

    private array $keys = [];

    private bool $platform = false;

    protected function setUp(): void
    {
        parent::setUp();
        GatewayIdentity::flushMemo();
        Cache::flush();
        config([
            'atomic.company_url' => 'http://company.stub',
            'atomic.ai_url' => 'http://ai.stub',
            'jdy2_guard.ai_app_menu' => true,
            'jdy2_guard.menu_platform_ai' => ['platform-manage_ai-models', 'platform-manage_guide-chat', 'platform-manage_sys-guide'],
            'jdy2_guard.menu_hidden_route_keys' => [],
        ]);
        Http::fake(function (ClientRequest $request) {
            $url = $request->url();
            if (str_contains($url, '/api/v1/ai/acl/me')) {
                return Http::response(['data' => ['apps' => $this->apps]], 200);
            }
            if (str_contains($url, '/admin-perm/effective')) {
                return Http::response(['permission_level' => $this->level, 'perm_keys' => $this->keys], 200);
            }
            if (str_contains($url, '/companies/me/subscription')) {
                return Http::response(['is_platform' => $this->platform, 'status' => 'active'], 200);
            }

            return Http::response([], 404);
        });
    }

    private function menus(): array
    {
        return [
            ['routeKey' => 'home'],
            ['routeKey' => 'basic-settings', 'children' => [['routeKey' => 'basic-settings_cube-system'], ['routeKey' => 'ai-tools']]],
            ['routeKey' => 'survey', 'children' => [['routeKey' => 'survey_list'], ['routeKey' => 'survey_template']]],
            ['routeKey' => 'ai-system'], ['routeKey' => 'ai-studio'], ['routeKey' => 'ai-settings'], ['routeKey' => 'ai-settings_rules'],
            ['routeKey' => 'ai-insight'], ['routeKey' => 'weboffice'],
        ];
    }

    private function run_(array $menus): array
    {
        $request = Request::create('/api/v1/users/menu', 'GET');
        $request->attributes->set('company_id', 3);
        $request->attributes->set('user_id', 9);

        return (new Jdy2AiAppMenuFilter)->handle($request, fn () => new JsonResponse(['menus' => $menus]))->getData(true)['menus'];
    }

    private function flat(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $n) {
            $out[] = $n['routeKey'] ?? null;
            $out = array_merge($out, $this->flat((array) ($n['children'] ?? [])));
        }

        return $out;
    }

    public function test_admin_without_any_ai_app_loses_all_ai_survey_and_page_entries(): void
    {
        $this->apps = ['studio' => 'none', 'insight' => 'none', 'tools' => false, 'guide' => false, 'cube_build' => false];
        $keys = $this->flat($this->run_($this->menus()));
        foreach (['ai-system', 'ai-studio', 'ai-settings', 'ai-settings_rules', 'ai-insight', 'ai-tools', 'survey', 'survey_list', 'survey_template', 'custom-page-studio'] as $k) {
            $this->assertNotContains($k, $keys, $k);
        }
        $this->assertContains('basic-settings_cube-system', $keys);
        $this->assertContains('weboffice', $keys);
    }

    public function test_each_key_brings_back_only_its_own_entries(): void
    {
        $this->apps = ['studio' => 'view', 'insight' => 'none', 'tools' => true, 'guide' => false];
        $this->keys = ['customPage'];
        $keys = $this->flat($this->run_($this->menus()));
        $this->assertContains('ai-system', $keys);
        $this->assertContains('ai-studio', $keys);
        $this->assertContains('ai-tools', $keys);
        $this->assertContains('custom-page-studio', $keys);
        $this->assertNotContains('ai-insight', $keys);
        $this->assertNotContains('survey_list', $keys);

        Cache::flush();
        $this->apps = ['studio' => 'none', 'insight' => 'view'];
        $this->keys = ['survey'];
        $keys = $this->flat($this->run_($this->menus()));
        $got = array_values(array_intersect($keys, ['ai-system', 'ai-insight', 'survey', 'survey_list', 'survey_template', 'custom-page-studio']));
        sort($got);
        $this->assertSame(['ai-insight', 'survey', 'survey_list', 'survey_template'], $got);
    }

    public function test_super_admin_keeps_everything(): void
    {
        $this->level = 'super_admin';
        $this->apps = ['studio' => 'edit', 'insight' => 'edit', 'tools' => true, 'guide' => true, 'cube_build' => true];
        $keys = $this->flat($this->run_($this->menus()));
        foreach (['ai-system', 'ai-insight', 'ai-tools', 'survey_list', 'custom-page-studio'] as $k) {
            $this->assertContains($k, $keys, $k);
        }
    }

    public function test_ai_service_unreachable_hides_ai_entries(): void
    {
        Http::fake(fn () => Http::response([], 500));
        $keys = $this->flat($this->run_($this->menus()));
        $this->assertNotContains('ai-studio', $keys);
        $this->assertNotContains('survey_list', $keys);
        $this->assertContains('home', $keys);
    }

    public function test_platform_admin_with_guide_gets_only_guide_pages(): void
    {
        $this->platform = true;
        $this->level = 'admin';
        $this->apps = ['guide' => true];
        $request = Request::create('/api/v1/users/menu', 'GET');
        $request->attributes->set('company_id', 1);
        $request->attributes->set('user_id', 9);
        $menus = (new Jdy2GatewayResponseFilter)->handle($request, fn () => new JsonResponse(['menus' => [['routeKey' => 'home']]]))->getData(true)['menus'];
        $keys = $this->flat($menus);
        $this->assertContains('platform-manage_guide-chat', $keys);
        $this->assertContains('platform-manage_sys-guide', $keys);
        $this->assertNotContains('platform-manage_ai-models', $keys);
    }

    public function test_filter_sits_inside_the_delegation_trim(): void
    {
        $api = app('router')->getMiddlewareGroups()['api'];
        $i = array_search(Jdy2AiAppMenuFilter::class, $api, true);
        $this->assertNotFalse($i);
        $d = array_search(\App\Http\Middleware\Jdy2DelegationMenu::class, $api, true);
        if ($d !== false) {
            $this->assertGreaterThan($d, $i);
        }
    }
}
