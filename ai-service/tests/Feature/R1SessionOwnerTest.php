<?php

namespace Tests\Feature;

use App\Domain\Generation\SessionMode;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * R1（2026-12-17，用户定「改成只看自己的」）：AI 工作台会话只给创建人。
 * 同企业的其他管理员（有 AI 生成系统查看 / 编辑权限）、企业超管、别的企业：一律 404，列表里也没有。
 */
class R1SessionOwnerTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, array{0:string,1:list<string>}> */
    private array $who = [
        1 => ['super_admin', []],
        2 => ['admin', ['aiStudio', 'aiStudioEdit', 'aiExperts']],
        3 => ['admin', ['aiStudio']],
        4 => ['admin', ['aiStudio', 'aiStudioEdit']],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'atomic.acl_enabled' => true,
            'atomic.company_url' => 'http://company.stub',
            'atomic.internal_token' => 'test-internal-token',
            'deepseek.quota.enforce' => false,
        ]);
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

    private function as(int $userId, int $companyId = 1): array
    {
        return ['X-Company-Id' => (string) $companyId, 'X-User-Id' => (string) $userId];
    }

    private function makeSession(int $userId, int $companyId = 1): AiGenSession
    {
        $s = app(\App\Domain\Generation\SessionService::class)->create($companyId, $userId, '做个巡检', SessionMode::Studio);
        $s->forceFill(['title' => "u{$userId} 的会话"])->save();

        return $s;
    }

    public function test_only_the_creator_sees_and_touches_a_session(): void
    {
        $mine = $this->makeSession(2);

        // 创建人照常
        $this->getJson("/api/v1/ai/sessions/{$mine->id}", $this->as(2))->assertOk();
        $this->getJson('/api/v1/ai/sessions', $this->as(2))->assertOk()->assertJsonPath('meta.total', 1);

        // 同企业只读管理员、编辑管理员、企业超管：详情、消息、对话上下文、改名、删除、发布、聊天全部 404
        foreach ([3, 4, 1] as $other) {
            $this->getJson('/api/v1/ai/sessions', $this->as($other))->assertOk()->assertJsonPath('meta.total', 0);
            foreach ([
                ['GET', "sessions/{$mine->id}"],
                ['GET', "sessions/{$mine->id}/messages"],
                ['GET', "sessions/{$mine->id}/studio"],
                ['GET', "sessions/{$mine->id}/events"],
                ['GET', "sessions/{$mine->id}/conversation"],
                ['POST', "sessions/{$mine->id}/conversation/clear"],
                ['PUT', "sessions/{$mine->id}/name"],
                ['DELETE', "sessions/{$mine->id}"],
                ['POST', "sessions/{$mine->id}/publish"],
                ['POST', "sessions/{$mine->id}/sync"],
                ['POST', "sessions/{$mine->id}/revert"],
                ['POST', "sessions/{$mine->id}/chat"],
            ] as [$m, $path]) {
                $r = $this->json($m, '/api/v1/ai/'.$path, ['name' => 'x', 'text' => 'x'], $this->as($other));
                $missing = $this->json($m, '/api/v1/ai/'.preg_replace("#^sessions/{$mine->id}(?=/|\$)#", 'sessions/999999', $path), ['name' => 'x', 'text' => 'x'], $this->as($other));
                // 跟「没有这个会话」一字不差（状态码和错误码），而且绝不成功
                $this->assertSame([$missing->getStatusCode(), $missing->json('code')], [$r->getStatusCode(), $r->json('code')], "u{$other} {$m} {$path}: ".$r->getContent());
                $this->assertGreaterThanOrEqual(400, $r->getStatusCode(), "u{$other} {$m} {$path}");
                if ($m === 'GET') {
                    $this->assertSame(404, $r->getStatusCode(), "u{$other} {$m} {$path}");
                }
            }
        }
        $this->assertNotNull(AiGenSession::query()->find($mine->id), '别人删不掉');
        $this->assertSame('u2 的会话', AiGenSession::query()->find($mine->id)->title);

        // 别的企业同号用户：404
        $this->getJson("/api/v1/ai/sessions/{$mine->id}", $this->as(2, 9))->assertNotFound();
    }

    public function test_enumerating_ids_gives_the_same_404_as_missing(): void
    {
        $other = $this->makeSession(4);
        $a = $this->getJson("/api/v1/ai/sessions/{$other->id}", $this->as(3));
        $b = $this->getJson('/api/v1/ai/sessions/999999', $this->as(3));
        $this->assertSame([404, 'SESSION_NOT_FOUND'], [$a->getStatusCode(), $a->json('code')]);
        $this->assertSame([404, 'SESSION_NOT_FOUND'], [$b->getStatusCode(), $b->json('code')]);
    }

    public function test_systems_page_lists_only_own_sessions(): void
    {
        $this->makeSession(2);
        $this->makeSession(4);
        $r = $this->getJson('/api/v1/ai/systems', $this->as(4))->assertOk();
        $ids = array_merge(array_column((array) $r->json('data.generating'), 'session_id'), array_column((array) $r->json('data.managed'), 'session_id'));
        $this->assertNotContains(AiGenSession::query()->where('user_id', 2)->value('id'), $ids);
    }
}
