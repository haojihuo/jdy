<?php

namespace Tests\Feature;

use App\Models\AiAclGrant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * AI 工作台自己的权限层：企业超管天然 admin；其余成员看 ai_acl_grants；内部回报接口只认内部令牌。
 */
class AiAccessControlTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> user_id => permission_level */
    private array $levels = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'atomic.acl_enabled' => true,
            'atomic.company_url' => 'http://company.stub',
            'atomic.internal_token' => 'test-internal-token',
        ]);

        Http::fake(function (ClientRequest $request) {
            $url = $request->url();

            if (str_contains($url, '/internal/admin-perm/effective')) {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
                $level = $this->levels[(int) ($q['user_id'] ?? 0)] ?? 'employee';

                return Http::response(['permission_level' => $level], 200);
            }

            if (str_contains($url, '/companies/me/subscription')) {
                return Http::response(['status' => 'active', 'is_platform' => false], 200);
            }

            if (str_contains($url, '/org/members')) {
                return Http::response(['items' => [
                    ['id' => 11, 'user_id' => 1, 'display_name' => '超管', 'permission_level' => 'super_admin'],
                    ['id' => 12, 'user_id' => 2, 'display_name' => '小编', 'permission_level' => 'employee'],
                    ['id' => 13, 'user_id' => 3, 'display_name' => '路人', 'permission_level' => 'employee'],
                ], 'total' => 3, 'page' => 1, 'page_size' => 100], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });
    }

    public function test_super_admin_is_admin_without_any_grant(): void
    {
        $this->levels = [1 => 'super_admin'];

        $this->getJson('/api/v1/ai/acl/me', $this->headers(1))
            ->assertOk()
            ->assertJsonPath('data.role', 'admin')
            ->assertJsonPath('data.inherited', true)
            ->assertJsonPath('data.can.acl', true);

        $this->getJson('/api/v1/ai/systems', $this->headers(1))->assertOk();
    }

    public function test_member_without_grant_is_locked_out_but_can_still_ask_who_am_i(): void
    {
        $this->getJson('/api/v1/ai/acl/me', $this->headers(3))
            ->assertOk()
            ->assertJsonPath('data.role', 'none')
            ->assertJsonPath('data.can.read', false);

        $this->getJson('/api/v1/ai/systems', $this->headers(3))
            ->assertStatus(403)
            ->assertJsonPath('code', 'AI_FORBIDDEN');

        $this->getJson('/api/v1/ai/sessions', $this->headers(3))->assertStatus(403);
    }

    public function test_viewer_can_read_but_not_write(): void
    {
        AiAclGrant::query()->create(['company_id' => 1, 'user_id' => 3, 'role' => 'viewer']);

        $this->getJson('/api/v1/ai/systems', $this->headers(3))->assertOk();
        $this->getJson('/api/v1/ai/experts', $this->headers(3))->assertOk();

        $this->postJson('/api/v1/ai/sessions', ['intent_text' => '做个系统'], $this->headers(3))
            ->assertStatus(403)
            ->assertJsonPath('code', 'AI_FORBIDDEN');
    }

    public function test_editor_can_create_but_cannot_touch_experts_or_acl(): void
    {
        AiAclGrant::query()->create(['company_id' => 1, 'user_id' => 2, 'role' => 'editor']);

        // 建会话是写操作，editor 放行（具体校验由控制器负责，这里只看没有被 403 挡住）
        $status = $this->postJson('/api/v1/ai/sessions', [], $this->headers(2))->status();
        $this->assertNotSame(403, $status);

        $this->postJson('/api/v1/ai/experts', ['name' => 'x'], $this->headers(2))->assertStatus(403);
        $this->putJson('/api/v1/ai/acl/grants', ['grants' => []], $this->headers(2))->assertStatus(403);
        // R1 复测 F6：旧名单读也只给企业超管
        $this->getJson('/api/v1/ai/acl/grants', $this->headers(2))->assertStatus(403);
    }

    /** R1：旧名单只读兼容，企业超管只能收回 / 降级，不能再加人或升级（新增授权去管理员权限配置） */
    public function test_admin_replaces_the_grant_list(): void
    {
        $this->levels = [1 => 'super_admin'];
        AiAclGrant::query()->create(['company_id' => 1, 'user_id' => 2, 'role' => 'editor', 'display_name' => '小编']);
        AiAclGrant::query()->create(['company_id' => 1, 'user_id' => 3, 'role' => 'viewer']);

        // 加新人（4）不加；给 3 升级保持原样
        $this->putJson('/api/v1/ai/acl/grants', ['grants' => [
            ['user_id' => 2, 'role' => 'editor', 'display_name' => '小编'],
            ['user_id' => 3, 'role' => 'admin'],
            ['user_id' => 4, 'role' => 'editor'],
        ]], $this->headers(1))
            ->assertOk()
            ->assertJsonCount(2, 'data.grants');

        $this->getJson('/api/v1/ai/acl/me', $this->headers(2))->assertJsonPath('data.role', 'editor');
        $this->getJson('/api/v1/ai/acl/me', $this->headers(3))->assertJsonPath('data.role', 'viewer');
        $this->getJson('/api/v1/ai/acl/me', $this->headers(4))->assertJsonPath('data.role', 'none');

        // 降级、收回可以：只剩 2，且降成只读
        $this->putJson('/api/v1/ai/acl/grants', ['grants' => [['user_id' => 2, 'role' => 'viewer']]], $this->headers(1))
            ->assertOk()
            ->assertJsonCount(1, 'data.grants');
        $this->getJson('/api/v1/ai/acl/me', $this->headers(2))->assertJsonPath('data.role', 'viewer');

        $index = $this->getJson('/api/v1/ai/acl/grants', $this->headers(1))->assertOk()->json('data');
        $this->assertSame([1], array_column($index['super_admins'], 'user_id'));
        $this->assertSame(['admin', 'editor', 'viewer'], $index['roles']);
    }

    public function test_internal_run_endpoints_reject_browsers_even_for_admins(): void
    {
        $this->levels = [1 => 'super_admin'];

        $this->postJson('/api/v1/ai/sessions/1/import-runs', [], $this->headers(1))
            ->assertStatus(403)
            ->assertJsonPath('code', 'AI_INTERNAL_ONLY');

        $this->getJson('/api/v1/ai/internal/managed-system-ids', $this->headers(1))->assertStatus(403);

        // 带内部令牌：放行到控制器（会话不存在 → 404）
        $this->postJson('/api/v1/ai/sessions/1/import-runs', [], $this->headers(1) + ['X-Ai-Internal-Token' => 'test-internal-token'])
            ->assertStatus(404);

        $this->getJson('/api/v1/ai/internal/managed-system-ids', $this->headers(1) + ['X-Ai-Internal-Token' => 'test-internal-token'])
            ->assertOk()
            ->assertJsonPath('data', []);
    }

    public function test_tools_usage_is_open_to_any_member_but_building_needs_write(): void
    {
        // 用户 3 没有任何 AI 名单：能看已发布工具、能 resolve / run / feedback，不能建 / 看模板
        $this->getJson('/api/v1/ai/tools', $this->headers(3))->assertOk()->assertJsonPath('meta.can_build', false);
        $this->postJson('/api/v1/ai/tools/resolve', ['refs' => [['tool_id' => 1]]], $this->headers(3))->assertOk();
        $this->postJson('/api/v1/ai/tools/1/run', ['inputs' => ['a' => 1]], $this->headers(3))->assertStatus(404)->assertJsonPath('code', 'TOOL_NOT_FOUND');
        $this->postJson('/api/v1/ai/tools/runs/1/feedback', ['accepted' => true], $this->headers(3))->assertStatus(404);

        $this->postJson('/api/v1/ai/tools', ['name' => 'x'], $this->headers(3))->assertStatus(403)->assertJsonPath('code', 'AI_FORBIDDEN');
        $this->getJson('/api/v1/ai/tools/templates', $this->headers(3))->assertStatus(403);

        // viewer 同样不能搭建；editor 可以
        AiAclGrant::query()->create(['company_id' => 1, 'user_id' => 3, 'role' => 'viewer']);
        $this->getJson('/api/v1/ai/tools/templates', $this->headers(3))->assertStatus(403);
        AiAclGrant::query()->create(['company_id' => 1, 'user_id' => 2, 'role' => 'editor']);
        $this->getJson('/api/v1/ai/tools/templates', $this->headers(2))->assertOk();
        $this->postJson('/api/v1/ai/tools', ['name' => '我的工具', 'template_key' => 'text_extract'], $this->headers(2))->assertCreated();
        $this->getJson('/api/v1/ai/tools?include_drafts=1', $this->headers(2))->assertOk()->assertJsonPath('meta.can_build', true)->assertJsonCount(1, 'data');
        // 草稿对使用面不可见
        $this->getJson('/api/v1/ai/tools', $this->headers(3))->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_client_supplied_platform_header_is_dropped(): void
    {
        $this->levels = [1 => 'super_admin'];

        // is_platform=false：即使客户端自带平台头，内置专家也不该被当成可改
        $me = $this->getJson('/api/v1/ai/acl/me', $this->headers(1) + ['X-Platform-Company' => '1'])->assertOk();
        $this->assertFalse($me->json('data.can.builtin_experts'));
    }

    /** @return array<string, string> */
    private function headers(int $userId): array
    {
        return ['X-Company-Id' => '1', 'X-User-Id' => (string) $userId];
    }
}
