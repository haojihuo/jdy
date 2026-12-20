<?php

namespace Tests\Feature;

use App\Models\AiAclGrant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * R1（2026-12-17）：AI 应用权限统一到「组织权限 → 管理员权限配置 → 基础设置 → AI 应用权限」。
 * 每一项没勾时，对应接口直接调也要 403；超管全有；旧名单里的普通员工照旧有权限。
 */
class R1AiAppPermTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, array{0:string,1:list<string>}> user_id => [等级, 勾了的权限项] */
    private array $who = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'atomic.acl_enabled' => true,
            'atomic.company_url' => 'http://company.stub',
            'atomic.internal_token' => 'test-internal-token',
            'deepseek.quota.enforce' => false,
        ]);
        $this->who = [
            1 => ['super_admin', []],
            2 => ['admin', []],
            3 => ['admin', ['aiStudio']],
            4 => ['admin', ['aiStudioEdit', 'aiInsight', 'aiTools', 'aiCubeBuild']],
            5 => ['admin', ['aiInsightReport', 'customPage', 'survey', 'aiExperts']],
            6 => ['employee', ['aiStudioEdit']], // 员工就算有键也不算（权限组只认管理员）
            7 => ['employee', []],
        ];
        Http::fake(function (ClientRequest $request) {
            $url = $request->url();
            if (str_contains($url, '/internal/admin-perm/effective')) {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
                [$level, $keys] = $this->who[(int) ($q['user_id'] ?? 0)] ?? ['employee', []];

                return Http::response(['permission_level' => $level, 'perm_keys' => $level === 'admin' ? $keys : []], 200);
            }
            if (str_contains($url, '/companies/me/subscription')) {
                return Http::response(['status' => 'active', 'is_platform' => false], 200);
            }

            return Http::response(['items' => []], 200);
        });
    }

    /** @return array<string, string> */
    private function as(int $userId): array
    {
        return ['X-Company-Id' => '1', 'X-User-Id' => (string) $userId];
    }

    public function test_acl_me_reports_each_app_from_admin_perm_keys(): void
    {
        $this->getJson('/api/v1/ai/acl/me', $this->as(1))->assertOk()
            ->assertJsonPath('data.role', 'admin')
            ->assertJsonPath('data.apps.studio', 'edit')->assertJsonPath('data.apps.survey', true)->assertJsonPath('data.apps.custom_page', true);

        $this->getJson('/api/v1/ai/acl/me', $this->as(2))->assertOk()
            ->assertJsonPath('data.role', 'none')->assertJsonPath('data.can.read', false)
            ->assertJsonPath('data.apps.studio', 'none')->assertJsonPath('data.apps.insight', 'none')->assertJsonPath('data.apps.tools', false);

        $this->getJson('/api/v1/ai/acl/me', $this->as(3))->assertOk()
            ->assertJsonPath('data.role', 'viewer')->assertJsonPath('data.can.read', true)->assertJsonPath('data.can.write', false);

        $this->getJson('/api/v1/ai/acl/me', $this->as(4))->assertOk()
            ->assertJsonPath('data.role', 'editor')->assertJsonPath('data.apps.insight', 'view')
            ->assertJsonPath('data.apps.tools', true)->assertJsonPath('data.apps.cube_build', true)->assertJsonPath('data.apps.survey', false);

        // 专家库要同时有 AI 生成系统编辑才算；生成报告含提问
        $this->getJson('/api/v1/ai/acl/me', $this->as(5))->assertOk()
            ->assertJsonPath('data.role', 'none')->assertJsonPath('data.apps.experts', false)
            ->assertJsonPath('data.apps.insight', 'edit')->assertJsonPath('data.apps.custom_page', true)->assertJsonPath('data.apps.survey', true);

        $this->getJson('/api/v1/ai/acl/me', $this->as(6))->assertOk()->assertJsonPath('data.role', 'none');
    }

    public function test_studio_needs_ai_studio_and_view_is_read_only(): void
    {
        foreach ([2, 5, 6, 7] as $uid) {
            $this->getJson('/api/v1/ai/sessions', $this->as($uid))->assertStatus(403)->assertJsonPath('code', 'AI_FORBIDDEN');
            $this->getJson('/api/v1/ai/systems', $this->as($uid))->assertStatus(403);
            $this->getJson('/api/v1/ai/rules', $this->as($uid))->assertStatus(403);
        }
        $this->getJson('/api/v1/ai/sessions', $this->as(3))->assertOk();
        $this->postJson('/api/v1/ai/sessions', ['intent_text' => '做一个巡检系统'], $this->as(3))->assertStatus(403);
        $this->getJson('/api/v1/ai/sessions', $this->as(4))->assertOk();
        // 有编辑权限但没勾专家库：不能改专家库
        $this->postJson('/api/v1/ai/experts', ['name' => 'x'], $this->as(4))->assertStatus(403);
    }

    public function test_insight_needs_ai_insight_and_reports_need_report_key(): void
    {
        $this->getJson('/api/v1/ai/insight/systems', $this->as(3))->assertStatus(403); // 只有 AI 生成系统·查看
        $this->getJson('/api/v1/ai/insight/systems', $this->as(2))->assertStatus(403);
        $this->getJson('/api/v1/ai/insight/sessions', $this->as(4))->assertOk();
        $this->postJson('/api/v1/ai/insight/reports', ['system_app_id' => 1], $this->as(4))->assertStatus(403);
        $this->assertNotSame(403, $this->postJson('/api/v1/ai/insight/reports', ['system_app_id' => 1], $this->as(5))->status());
    }

    public function test_tools_build_surface_needs_ai_tools_but_use_surface_stays_open(): void
    {
        $this->getJson('/api/v1/ai/tools/templates', $this->as(3))->assertStatus(403);
        $this->postJson('/api/v1/ai/tools', ['name' => 'x'], $this->as(7))->assertStatus(403);
        $this->getJson('/api/v1/ai/tools/templates', $this->as(4))->assertOk();
        // 使用面：填表的员工也能列工具（运行时再按栏目权限核验）
        $this->getJson('/api/v1/ai/tools', $this->as(7))->assertOk();
    }

    public function test_cube_build_needs_its_own_key(): void
    {
        $this->getJson('/api/v1/ai/cube-build/status', $this->as(3))->assertStatus(403);
        $this->getJson('/api/v1/ai/cube-build/runs', $this->as(5))->assertStatus(403);
        $this->assertNotSame(403, $this->getJson('/api/v1/ai/cube-build/status', $this->as(4))->status());
    }

    public function test_quota_needs_any_ai_app(): void
    {
        $this->getJson('/api/v1/ai/quota', $this->as(7))->assertStatus(403);
        $this->getJson('/api/v1/ai/quota', $this->as(2))->assertStatus(403);
        $this->assertNotSame(403, $this->getJson('/api/v1/ai/quota', $this->as(3))->status());
    }

    public function test_old_grant_list_can_only_be_shrunk_by_super_admin(): void
    {
        AiAclGrant::query()->create(['company_id' => 1, 'user_id' => 7, 'role' => 'editor']);

        // 旧名单里的员工照旧有权限（迁移不能让人失去权限）
        $this->getJson('/api/v1/ai/acl/me', $this->as(7))->assertOk()->assertJsonPath('data.role', 'editor')->assertJsonPath('data.legacy_grant', true);
        $this->getJson('/api/v1/ai/sessions', $this->as(7))->assertOk();

        // 管理员不能再往旧名单里加人（哪怕他有 AI 生成系统编辑权限）
        $this->putJson('/api/v1/ai/acl/grants', ['grants' => [['user_id' => 2, 'role' => 'admin']]], $this->as(4))->assertStatus(403);

        // 超管只能收回 / 降级：加新人不加，升级保持原样
        $this->putJson('/api/v1/ai/acl/grants', ['grants' => [
            ['user_id' => 7, 'role' => 'admin'],
            ['user_id' => 2, 'role' => 'editor'],
        ]], $this->as(1))->assertOk();
        $this->assertSame([7 => 'editor'], AiAclGrant::query()->pluck('role', 'user_id')->all());

        $this->putJson('/api/v1/ai/acl/grants', ['grants' => [['user_id' => 7, 'role' => 'viewer']]], $this->as(1))->assertOk();
        $this->assertSame([7 => 'viewer'], AiAclGrant::query()->pluck('role', 'user_id')->all());
        $this->putJson('/api/v1/ai/acl/grants', ['grants' => []], $this->as(1))->assertOk();
        $this->assertSame(0, AiAclGrant::query()->count());
    }

    public function test_meta_and_speech_stay_open(): void
    {
        $this->getJson('/api/v1/ai/acl/me', $this->as(7))->assertOk();
        $this->assertNotSame(403, $this->getJson('/api/v1/ai/speech/status', $this->as(7))->status());
    }
}
