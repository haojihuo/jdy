<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ApprovalRuntimeGatewayTest extends TestCase
{
    private function setupConfig(): void
    {
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.workflow_url' => 'http://workflow.stub',
        ]);
    }

    public function test_todo_count_requires_bearer_token(): void
    {
        $this->setupConfig();

        $this->getJson('/api/v1/approval-runtime/tasks/mine/count')
            ->assertStatus(401);
    }

    public function test_todo_count_proxies_to_workflow_service(): void
    {
        $this->setupConfig();
        Http::fake(function (\Illuminate\Http\Client\Request $request) {
            $url = $request->url();
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response([
                    'user_id' => 5,
                    'company_id' => 1,
                    'username' => 'tester',
                ], 200);
            }
            if ($request->method() === 'GET'
                && str_starts_with($url, 'http://workflow.stub/api/v1/approval-runtime/tasks/mine/count')) {
                return Http::response(['count' => 4], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });

        $this->getJson('/api/v1/approval-runtime/tasks/mine/count', [
            'Authorization' => 'Bearer 1|valid',
        ])
            ->assertOk()
            ->assertJsonPath('count', 4);

        Http::assertSent(function (\Illuminate\Http\Client\Request $request): bool {
            return $request->method() === 'GET'
                && $request->url() === 'http://workflow.stub/api/v1/approval-runtime/tasks/mine/count'
                && ($request->header('X-Company-Id')[0] ?? '') === '1'
                && ($request->header('X-User-Id')[0] ?? '') === '5';
        });
    }

    public function test_my_tasks_accepts_system_ids_without_system_id(): void
    {
        $this->setupConfig();
        $this->fakeWorkflow('tasks/mine');

        $this->getJson('/api/v1/approval-runtime/tasks/mine?system_ids=1,2,6&status=pending', [
            'Authorization' => 'Bearer 1|valid',
        ])->assertOk();

        Http::assertSent(static function (\Illuminate\Http\Client\Request $request): bool {
            return $request->method() === 'GET'
                && str_contains($request->url(), '/approval-runtime/tasks/mine')
                && str_contains($request->url(), 'system_ids=1%2C2%2C6');
        });
    }

    public function test_my_initiated_accepts_system_ids_without_system_id(): void
    {
        $this->setupConfig();
        $this->fakeWorkflow('instances/mine');

        $this->getJson('/api/v1/approval-runtime/instances/mine?system_ids=1,2&status=all', [
            'Authorization' => 'Bearer 1|valid',
        ])->assertOk();

        Http::assertSent(static function (\Illuminate\Http\Client\Request $request): bool {
            return $request->method() === 'GET'
                && str_contains($request->url(), '/approval-runtime/instances/mine')
                && str_contains($request->url(), 'system_ids=1%2C2');
        });
    }

    public function test_states_by_forms_proxies_ids_with_tenant_headers(): void
    {
        $this->setupConfig();
        $this->fakeWorkflow('instances/by-forms');

        $this->getJson('/api/v1/approval-runtime/instances/by-forms?system_id=3&form_instance_ids=a1,b2', [
            'Authorization' => 'Bearer 1|valid',
        ])->assertOk()->assertJsonPath('items', []);

        Http::assertSent(static function (\Illuminate\Http\Client\Request $request): bool {
            return $request->method() === 'GET'
                && str_contains($request->url(), '/approval-runtime/instances/by-forms')
                && str_contains($request->url(), 'system_id=3')
                && str_contains($request->url(), 'form_instance_ids=a1%2Cb2')
                && ($request->header('X-Company-Id')[0] ?? '') === '1'
                && ($request->header('X-User-Id')[0] ?? '') === '5';
        });
    }

    public function test_states_by_forms_requires_system_and_ids(): void
    {
        $this->setupConfig();
        $this->fakeWorkflow('instances/by-forms');

        $this->getJson('/api/v1/approval-runtime/instances/by-forms?form_instance_ids=a1', [
            'Authorization' => 'Bearer 1|valid',
        ])->assertStatus(422);

        $this->getJson('/api/v1/approval-runtime/instances/by-forms?system_id=3', [
            'Authorization' => 'Bearer 1|valid',
        ])->assertStatus(422);
    }

    public function test_my_tasks_still_rejects_request_without_any_system_scope(): void
    {
        $this->setupConfig();
        $this->fakeWorkflow('tasks/mine');

        $this->getJson('/api/v1/approval-runtime/tasks/mine', [
            'Authorization' => 'Bearer 1|valid',
        ])->assertStatus(422);
    }

    private function fakeWorkflow(string $suffix): void
    {
        Http::fake(function (\Illuminate\Http\Client\Request $request) use ($suffix) {
            $url = $request->url();
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response([
                    'user_id' => 5,
                    'company_id' => 1,
                    'username' => 'tester',
                ], 200);
            }
            if (str_starts_with($url, 'http://workflow.stub/api/v1/approval-runtime/'.$suffix)) {
                return Http::response(['items' => []], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });
    }
}
