<?php

namespace Tests\Feature;

use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionStatus;
use App\Domain\Generation\Stage;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 「AI 系统设置 → 表单权限」弹窗用的三条代理：栏目树、某栏目发布权限的读与整份替换。
 * 只对本企业 AI 托管的系统开放；写入前校验权限类型 / 成员范围；表单按 form_key 发布，页面带回 definition_id。
 */
class SystemsPublishProxyTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, array{method: string, url: string, body: array<string, mixed>}> */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['atomic.acl_enabled' => false, 'atomic.company_url' => 'http://company.stub']);

        Http::fake(function (ClientRequest $request) {
            $body = json_decode($request->body() ?: '[]', true);
            $this->calls[] = ['method' => $request->method(), 'url' => $request->url(), 'body' => is_array($body) ? $body : []];

            if (str_ends_with($request->url(), '/columns/tree')) {
                // company-service 这条回的是裸数组
                return Http::response([['id' => 11, 'name' => '合同', 'node_type' => 'form']], 200);
            }

            if ($request->method() === 'GET' && str_ends_with($request->url(), '/columns/12/publish')) {
                return Http::response(['id' => 4, 'definition_id' => 77, 'status' => 1, 'scopes' => [['data_scope' => 'manage_all', 'member_scope' => 'all']]], 200);
            }

            if ($request->method() === 'GET' && str_ends_with($request->url(), '/publish')) {
                return Http::response(['id' => null, 'definition_id' => null, 'status' => 0, 'scopes' => []], 200);
            }

            if ($request->method() === 'PUT') {
                return Http::response(['id' => 5, 'status' => 1], 200);
            }

            return Http::response(['message' => 'unexpected'], 500);
        });
    }

    public function test_columns_tree_is_proxied_for_a_managed_system(): void
    {
        $this->managedSession(2);

        $this->getJson('/api/v1/ai/systems/2/columns', $this->headers())
            ->assertOk()
            ->assertJsonPath('0.name', '合同');

        $this->assertSame('GET http://company.stub/api/v1/system-apps/2/columns/tree', $this->lastCall());
    }

    public function test_a_system_not_managed_by_ai_is_rejected_before_touching_company_service(): void
    {
        $this->managedSession(2);

        $this->getJson('/api/v1/ai/systems/3/columns', $this->headers())
            ->assertStatus(404)
            ->assertJsonPath('code', 'SYSTEM_NOT_AI_MANAGED');
        $this->getJson('/api/v1/ai/systems/3/columns/11/publish', $this->headers())->assertStatus(404);
        $this->putJson('/api/v1/ai/systems/3/columns/11/publish', ['scopes' => [['data_scope' => 'manage_own', 'member_scope' => 'all']]], $this->headers())
            ->assertStatus(404);

        // 别家企业托管的也不算
        $this->getJson('/api/v1/ai/systems/2/columns', ['X-Company-Id' => '9', 'X-User-Id' => '1'])->assertStatus(404);

        $this->assertSame([], $this->calls);
    }

    public function test_column_publish_is_read_through(): void
    {
        $this->managedSession(2);

        $this->getJson('/api/v1/ai/systems/2/columns/12/publish', $this->headers())
            ->assertOk()
            ->assertJsonPath('definition_id', 77)
            ->assertJsonPath('scopes.0.data_scope', 'manage_all');
    }

    public function test_saving_a_form_sends_form_key_and_normalised_scopes(): void
    {
        $this->managedSession(2);

        $this->putJson('/api/v1/ai/systems/2/columns/11/publish', [
            'scopes' => [
                ['data_scope' => 'manage_all', 'member_scope' => 'custom', 'iam_user_ids' => [3, 3, 8]],
                ['data_scope' => 'manage_own', 'member_scope' => 'all', 'iam_user_ids' => [99]],
            ],
        ], $this->headers())->assertOk()->assertJsonPath('id', 5);

        $this->assertSame('PUT http://company.stub/api/v1/system-apps/2/columns/11/publish', $this->lastCall());
        $body = $this->calls[0]['body'];
        $this->assertSame('11', $body['form_key']);
        $this->assertArrayNotHasKey('definition_id', $body);
        $this->assertSame([
            ['data_scope' => 'manage_all', 'member_scope' => 'custom', 'sort_order' => 0, 'iam_user_ids' => [3, 8]],
            // 全员那条不该夹带成员名单
            ['data_scope' => 'manage_own', 'member_scope' => 'all', 'sort_order' => 1],
        ], $body['scopes']);
    }

    public function test_saving_a_page_keeps_the_pinned_definition_id(): void
    {
        $this->managedSession(2);

        $this->putJson('/api/v1/ai/systems/2/columns/12/publish', [
            'keep_definition' => true,
            'scopes' => [['data_scope' => 'manage_all', 'member_scope' => 'custom', 'iam_user_ids' => [3]]],
        ], $this->headers())->assertOk();

        $this->assertSame([
            'GET http://company.stub/api/v1/system-apps/2/columns/12/publish',
            'PUT http://company.stub/api/v1/system-apps/2/columns/12/publish',
        ], array_map(static fn (array $c): string => $c['method'].' '.$c['url'], $this->calls));
        $body = $this->calls[1]['body'];
        $this->assertSame(77, $body['definition_id']);
        $this->assertArrayNotHasKey('form_key', $body);
    }

    public function test_invalid_scopes_are_rejected_locally(): void
    {
        $this->managedSession(2);

        $this->putJson('/api/v1/ai/systems/2/columns/11/publish', ['scopes' => []], $this->headers())->assertStatus(422);
        $this->putJson('/api/v1/ai/systems/2/columns/11/publish', [
            'scopes' => [['data_scope' => 'delete_everything', 'member_scope' => 'all']],
        ], $this->headers())->assertStatus(422);
        $this->putJson('/api/v1/ai/systems/2/columns/11/publish', [
            'scopes' => [['data_scope' => 'manage_own', 'member_scope' => 'team']],
        ], $this->headers())->assertStatus(422);

        $this->assertSame([], $this->calls);
    }

    private function managedSession(int $appId): void
    {
        AiGenSession::query()->create([
            'company_id' => 1,
            'user_id' => 1,
            'mode' => SessionMode::Studio->value,
            'stage' => Stage::Precheck->value,
            'status' => SessionStatus::Active->value,
            'title' => 't',
            'intent_text' => 't',
            'target_system_app_id' => $appId,
        ]);
    }

    private function lastCall(): string
    {
        $last = end($this->calls);

        return $last === false ? '' : $last['method'].' '.$last['url'];
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return ['X-Company-Id' => '1', 'X-User-Id' => '1'];
    }
}
