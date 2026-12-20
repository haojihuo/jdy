<?php

namespace Tests\Feature;

use App\Models\AiAclGrant;
use App\Models\AiUsageLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 审计 Z-023：%xx 编码的路径仍会命中路由，但以前的中间件按未解码路径判断，于是内部口令、
 * 管理员专属检查、额度门禁全部失效。现在判定只看命中的路由定义。
 */
class EncodedPathBypassTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    private array $levels = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'atomic.acl_enabled' => true,
            'atomic.company_url' => 'http://company.stub',
            'atomic.internal_token' => 'test-internal-token',
            'deepseek.quota.enforce' => true,
        ]);

        Http::fake(function (ClientRequest $request) {
            $url = $request->url();
            if (str_contains($url, '/internal/admin-perm/effective')) {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

                return Http::response(['permission_level' => $this->levels[(int) ($q['user_id'] ?? 0)] ?? 'employee'], 200);
            }
            if (str_contains($url, '/companies/me/subscription')) {
                return Http::response(['status' => 'active', 'is_platform' => false], 200);
            }
            if (str_contains($url, '/internal/plan-quota-limits')) {
                // 额度 0：任何判额的写操作都应该 403 AI_NOT_IN_PLAN
                return Http::response(['plan_id' => 1, 'limits' => ['ai_traffic_quota' => 0], 'unlimited' => false], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });
    }

    /** @return array<string, string> */
    private function headers(int $userId): array
    {
        return ['X-Company-Id' => '1', 'X-User-Id' => (string) $userId];
    }

    public function test_encoded_internal_paths_still_require_the_internal_token(): void
    {
        AiAclGrant::query()->create(['company_id' => 1, 'user_id' => 2, 'role' => 'editor']);

        foreach ([
            ['GET', '/api/v1/ai/internal/usage'],
            ['GET', '/api/v1/ai/%69nternal/usage'],
            ['GET', '/api/v1/ai/%49nternal/usage'],
            ['GET', '/api/v1/ai/internal%2Fusage'],
            ['GET', '/api/v1/ai/sessions/1/import-runs/latest'],
            ['GET', '/api/v1/ai/sessions/1/import%2druns/latest'],
            ['POST', '/api/v1/ai/sessions/1/%69mport-runs'],
            ['POST', '/api/v1/ai/sessions/1/demo-data/%72ows'],
            ['GET', '/api/v1/ai/%69nternal/managed-system-ids'],
        ] as [$method, $path]) {
            $status = $this->json($method, $path, [], $this->headers(2))->status();
            // 命中内部路由 → 403；编码后压根匹配不到任何路由 → 404。两种都行，唯独不能当成普通业务接口放过去
            $this->assertContains($status, [403, 404], "{$method} {$path} 返回了 {$status}");
        }

        // 带编码路径往别的企业账本上记用量：必须被拦住，账本不能多出一行
        $this->postJson('/api/v1/ai/%69nternal/usage', [
            'company_id' => 999, 'scene' => 'other', 'model' => 'x', 'prompt_tokens' => 1000000, 'completion_tokens' => 1000000,
        ], $this->headers(2))->assertStatus(403)->assertJsonPath('code', 'AI_INTERNAL_ONLY');
        $this->assertSame(0, AiUsageLedger::query()->count());

        // 正确的内部口令照常可用（hardsys / 网关的调用路径不变）
        $this->getJson('/api/v1/ai/internal/usage', ['X-Company-Id' => '1', 'X-Ai-Internal-Token' => 'test-internal-token'])->assertOk();
    }

    public function test_internal_group_refuses_everything_when_token_is_not_configured(): void
    {
        config(['atomic.internal_token' => '']);

        $this->getJson('/api/v1/ai/internal/usage', ['X-Company-Id' => '1', 'X-Ai-Internal-Token' => ''])->assertStatus(403);
        $this->getJson('/api/v1/ai/internal/usage', ['X-Company-Id' => '1'])->assertStatus(403);
    }

    public function test_encoded_admin_paths_are_still_admin_only(): void
    {
        AiAclGrant::query()->create(['company_id' => 1, 'user_id' => 2, 'role' => 'editor']);
        $grants = ['grants' => [['user_id' => 2, 'role' => 'admin']]];

        foreach (['/api/v1/ai/acl/grants', '/api/v1/ai/%61cl/grants', '/api/v1/ai/acl/%67rants', '/api/v1/ai/%41cl/grants'] as $path) {
            $status = $this->putJson($path, $grants, $this->headers(2))->status();
            $this->assertContains($status, [403, 404], "PUT {$path} 返回了 {$status}");
        }
        $this->assertSame('editor', AiAclGrant::query()->where('user_id', 2)->value('role'), 'editor 不能把自己提成 admin');

        foreach (['/api/v1/ai/experts', '/api/v1/ai/%65xperts', '/api/v1/ai/experts/route%2Dtest', '/api/v1/ai/%65xperts/route-test'] as $path) {
            $status = $this->postJson($path, ['name' => 'x', 'text' => 'x'], $this->headers(2))->status();
            $this->assertContains($status, [403, 404], "POST {$path} 返回了 {$status}");
        }
    }

    public function test_encoded_paths_do_not_skip_the_quota_gate(): void
    {
        AiAclGrant::query()->create(['company_id' => 1, 'user_id' => 2, 'role' => 'editor']);

        foreach ([
            '/api/v1/ai/sessions/1/modify',
            '/api/v1/ai/sessions/1/%6dodify',
            '/api/v1/ai/sessions/1/pipeline/%73tart',
            '/api/v1/ai/tools/draft',
            '/api/v1/ai/tools/%64raft',
            '/api/v1/ai/tools/1/batch',
            '/api/v1/ai/tools/1/%62atch',
            '/api/v1/ai/tools/1/refine',
        ] as $path) {
            $this->postJson($path, [], $this->headers(2))
                ->assertStatus(403)
                ->assertJsonPath('code', 'AI_NOT_IN_PLAN');
        }
    }

    public function test_controller_rechecks_admin_role_even_if_middleware_did_not_mark_it(): void
    {
        // 模拟「路由被挂错分组、AiAccessControl 没跑」：请求上没有 ai_role，控制器自己也必须拒绝
        $this->withoutMiddleware(\App\Http\Middleware\AiAccessControl::class);

        $this->putJson('/api/v1/ai/acl/grants', ['grants' => []], $this->headers(2))
            ->assertStatus(403)->assertJsonPath('code', 'AI_FORBIDDEN');
        $this->postJson('/api/v1/ai/experts', ['name' => 'x'], $this->headers(2))
            ->assertStatus(403)->assertJsonPath('code', 'AI_FORBIDDEN');
    }
}
