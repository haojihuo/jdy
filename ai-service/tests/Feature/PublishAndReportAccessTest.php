<?php

namespace Tests\Feature;

use App\Models\AiAclGrant;
use App\Models\AiReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 审计 Z-048：发布 / 同步 / 导入 / 放弃导入前核对操作人在平台上有没有搭建系统的权限。
 * 审计 Z-089：数据报告默认只有生成者本人和 AI 管理员可见。
 */
class PublishAndReportAccessTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, array{level: string, keys: list<string>}> */
    private array $perms = [];

    /** @var list<string> */
    private array $outbound = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'atomic.mode' => 'remote',
            'atomic.acl_enabled' => true,
            'atomic.publish_require_build_perm' => true,
            'atomic.company_url' => 'http://company.stub',
            'atomic.self_url' => 'http://ai.stub',
            'atomic.internal_token' => 'test-internal-token',
            'atomic.internal_service_token' => 'svc-test-token',
        ]);

        Http::fake(function (ClientRequest $request) {
            $url = $request->url();
            $this->outbound[] = $request->method().' '.$url;

            if (str_contains($url, '/internal/admin-perm/effective')) {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
                $perm = $this->perms[(int) ($q['user_id'] ?? 0)] ?? ['level' => 'employee', 'keys' => []];
                // 出站请求带服务间口令（审计 Z-044 的调用方一侧）
                $this->assertSame('svc-test-token', $request->header('X-Internal-Service-Token')[0] ?? null);

                return Http::response(['permission_level' => $perm['level'], 'perm_keys' => $perm['keys']], 200);
            }
            if (str_contains($url, '/companies/me/subscription')) {
                return Http::response(['status' => 'active', 'is_platform' => false], 200);
            }
            if (str_starts_with($url, 'http://ai.stub/')) {
                // 发布器回环：到了这里说明权限检查已经放行
                return Http::response(['code' => 'SESSION_NOT_FOUND', 'message' => 'x'], 404);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });
    }

    /** @return array<string, string> */
    private function headers(int $userId): array
    {
        return ['X-Company-Id' => '1', 'X-User-Id' => (string) $userId];
    }

    private function loopbackCalls(): int
    {
        return count(array_filter($this->outbound, static fn (string $c): bool => str_contains($c, 'http://ai.stub/')));
    }

    public function test_ai_editor_without_platform_build_permission_cannot_publish_or_sync(): void
    {
        // 用户 2：AI 工作台 editor，但在平台上只是普通员工
        AiAclGrant::query()->create(['company_id' => 1, 'user_id' => 2, 'role' => 'editor']);

        foreach (['publish', 'sync', 'import', 'import/abandon'] as $action) {
            $this->postJson('/api/v1/ai/sessions/9/'.$action, [], $this->headers(2))
                ->assertStatus(403)
                ->assertJsonPath('code', 'AI_PUBLISH_FORBIDDEN');
        }
        $this->assertSame(0, $this->loopbackCalls(), '被拒绝的发布不该走到发布器');
    }

    public function test_admin_without_form_designer_permission_is_also_refused(): void
    {
        AiAclGrant::query()->create(['company_id' => 1, 'user_id' => 3, 'role' => 'editor']);
        $this->perms[3] = ['level' => 'admin', 'keys' => ['wechatService']];

        $this->postJson('/api/v1/ai/sessions/9/publish', [], $this->headers(3))->assertStatus(403);
    }

    public function test_super_admin_and_form_designer_admin_pass_the_check(): void
    {
        $this->perms[1] = ['level' => 'super_admin', 'keys' => []];
        AiAclGrant::query()->create(['company_id' => 1, 'user_id' => 4, 'role' => 'editor']);
        $this->perms[4] = ['level' => 'admin', 'keys' => ['formDesignerMaintain']];

        foreach ([1, 4] as $user) {
            $before = $this->loopbackCalls();
            $response = $this->postJson('/api/v1/ai/sessions/9/publish', [], $this->headers($user));
            $this->assertNotSame('AI_PUBLISH_FORBIDDEN', $response->json('code'));
            $this->assertGreaterThan($before, $this->loopbackCalls(), '放行后应当走到发布器');
        }
    }

    public function test_reports_are_visible_only_to_their_author_and_ai_admins(): void
    {
        $this->perms[1] = ['level' => 'super_admin', 'keys' => []];
        AiAclGrant::query()->create(['company_id' => 1, 'user_id' => 2, 'role' => 'editor']);
        AiAclGrant::query()->create(['company_id' => 1, 'user_id' => 3, 'role' => 'viewer']);

        $mk = static fn (int $company, int $user, string $title): AiReport => AiReport::query()->create([
            'company_id' => $company, 'user_id' => $user, 'system_app_id' => 18, 'title' => $title, 'prompt' => '生成一份报告',
            'status' => AiReport::STATUS_DONE, 'structure' => ['summary' => '全量数据：营收 100 万'], 'markdown' => '# 全量',
        ]);
        $admins = $mk(1, 1, '管理员的全量报告');
        $editors = $mk(1, 2, '编辑的报告');
        $mk(2, 9, '别的企业的报告');

        // viewer（只有本人数据范围）看不到别人的报告：列表里没有，详情 / 导出当作不存在
        $this->getJson('/api/v1/ai/insight/reports', $this->headers(3))->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/ai/insight/reports/'.$admins->id, $this->headers(3))->assertStatus(404);
        $this->get('/api/v1/ai/insight/reports/'.$admins->id.'/export', $this->headers(3))->assertStatus(404);

        // 生成者看得到自己的，看不到管理员的；也删不了别人的
        $this->getJson('/api/v1/ai/insight/reports', $this->headers(2))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $editors->id);
        $this->getJson('/api/v1/ai/insight/reports/'.$editors->id, $this->headers(2))->assertOk();
        $this->getJson('/api/v1/ai/insight/reports/'.$admins->id, $this->headers(2))->assertStatus(404);
        $this->deleteJson('/api/v1/ai/insight/reports/'.$admins->id, [], $this->headers(2))->assertStatus(404);

        // AI 管理员（企业超管）看得到本企业全部，看不到别的企业
        $this->getJson('/api/v1/ai/insight/reports', $this->headers(1))->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/ai/insight/reports/'.$editors->id, $this->headers(1))->assertOk();
    }

    public function test_company_wide_sharing_can_be_switched_back_on(): void
    {
        config(['atomic.report_shared_in_company' => true]);
        AiAclGrant::query()->create(['company_id' => 1, 'user_id' => 3, 'role' => 'viewer']);
        $report = AiReport::query()->create([
            'company_id' => 1, 'user_id' => 1, 'system_app_id' => 18, 'title' => 't', 'prompt' => '生成一份报告', 'status' => AiReport::STATUS_DONE,
        ]);

        $this->getJson('/api/v1/ai/insight/reports/'.$report->id, $this->headers(3))->assertOk();
    }
}
