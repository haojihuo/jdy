<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * R1（2026-12-17）：自定义页面（含页面助手 AI）要「组织权限 → 管理员权限配置 → 基础设置 → AI 应用权限 → 自定义页面」。
 * 超管天然有；管理员没勾这一项时，建页面、列页面、模板、写清单前的检查都 403（直接调接口也一样）。
 */
class R1CustomPagePermTest extends TestCase
{
    use RefreshDatabase;

    /** @var array{0:string,1:list<string>} */
    private array $who = ['admin', []];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Http::fake([
            'company.test/api/v1/internal/admin-perm/effective*' => fn () => Http::response(['permission_level' => $this->who[0], 'perm_keys' => $this->who[1]]),
            'company.test/api/v1/system-apps/1/columns/*/publish' => Http::response(['id' => 1]),
            'company.test/api/v1/form-designer/maintain-access' => Http::response(['access' => 'edit']),
            'company.test/*' => Http::response([], 404),
            'ai.test/*' => Http::response(['data' => ['enforced' => false]]),
            '*' => Http::response(['data' => ['enabled' => true, 'allowed' => true]]),
        ]);
    }

    private function h(): array
    {
        return ['X-Page-Gateway-Token' => 'test-internal-token', 'X-Company-Id' => '7', 'X-User-Id' => '42'];
    }

    public function test_admin_without_custom_page_key_is_refused_everywhere(): void
    {
        $this->who = ['admin', ['formDesignerMaintain']];
        $this->postJson('/api/v1/pages', ['system_id' => 1, 'column_id' => 2, 'name' => '看板'], $this->h())->assertStatus(403);
        $this->getJson('/api/v1/pages?system_id=1', $this->h())->assertStatus(403);
        $this->getJson('/api/v1/pages/templates', $this->h())->assertStatus(403);
        $this->getJson('/api/v1/pages/catalog?system_id=1&column_id=2', $this->h())->assertStatus(403);
    }

    public function test_admin_with_custom_page_key_and_super_admin_can_design(): void
    {
        $this->who = ['admin', ['formDesignerMaintain', 'customPage']];
        $this->assertNotSame(403, $this->postJson('/api/v1/pages', ['system_id' => 1, 'column_id' => 2, 'name' => '看板'], $this->h())->status());
        $this->getJson('/api/v1/pages/templates', $this->h())->assertOk();

        Cache::flush();
        $this->who = ['super_admin', []];
        $this->getJson('/api/v1/pages/templates', $this->h())->assertOk();
        $this->getJson('/api/v1/pages?system_id=1', $this->h())->assertOk();
    }

    public function test_employee_is_refused_even_with_the_key(): void
    {
        $this->who = ['employee', ['customPage']];
        $this->getJson('/api/v1/pages/templates', $this->h())->assertStatus(403);
        $this->postJson('/api/v1/pages', ['system_id' => 1, 'column_id' => 2], $this->h())->assertStatus(403);
    }
}
