<?php

namespace Tests\Feature;

use App\Models\Task;
use App\Tasks\TaskRegistry;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeHandler;
use Tests\TestCase;

final class TaskApiTest extends TestCase
{
    private function fake(): void
    {
        app(TaskRegistry::class)->set('sandbox_clone', FakeHandler::class);
    }

    public function test_token_required_and_selfcheck_route_matches_installer_script(): void
    {
        // 25-installer-service.sh 自检：不带口令 403，带口令 tasks/0 → 404
        $this->getJson('/api/v1/internal/installer/tasks/0')->assertStatus(403)->assertJsonPath('code', 'INTERNAL_TOKEN_REQUIRED');
        $this->getJson('/api/v1/internal/installer/tasks/0', ['X-Installer-Internal-Token' => 'wrong'])->assertStatus(403);
        $this->getJson('/api/v1/internal/installer/tasks/0', $this->token())->assertStatus(404)->assertJsonPath('code', 'NOT_FOUND');
        $this->postJson('/api/v1/internal/installer/tasks', ['kind' => 'sandbox_clone'])->assertStatus(403);
    }

    public function test_unconfigured_token_rejects_everyone(): void
    {
        config(['installer.internal_token' => '']);
        $this->getJson('/api/v1/internal/installer/tasks/0', ['X-Installer-Internal-Token' => ''])->assertStatus(403);
    }

    public function test_validation(): void
    {
        $this->postJson('/api/v1/internal/installer/tasks', ['kind' => 'rm_rf', 'idempotency_key' => 'k', 'payload' => ['a' => 1]], $this->token())->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        // 真处理器的 payload 校验
        $this->postJson('/api/v1/internal/installer/tasks', ['kind' => 'sandbox_clone', 'idempotency_key' => 'k1', 'payload' => ['origin_company_id' => 5]], $this->token())->assertStatus(422);
        $this->postJson('/api/v1/internal/installer/tasks', ['kind' => 'delegation_publish', 'idempotency_key' => 'k2', 'payload' => ['origin_company_id' => 5, 'operator_user_id' => 1]], $this->token())->assertStatus(422);
        // 回滚只能对发布成功的任务
        $this->postJson('/api/v1/internal/installer/tasks', ['kind' => 'delegation_rollback', 'idempotency_key' => 'k3', 'payload' => ['publish_task_id' => 999, 'operator_user_id' => 1]], $this->token())->assertStatus(404);
        $this->assertSame(0, Task::query()->count());
    }

    public function test_idempotent_create_returns_same_task(): void
    {
        $this->fake();
        $body = ['kind' => 'sandbox_clone', 'idempotency_key' => 'clone:7:1', 'payload' => ['delegation_id' => 7, 'mode' => 'ok']];
        $a = $this->postJson('/api/v1/internal/installer/tasks', $body, $this->token())->assertStatus(201)->assertJsonPath('data.replayed', false)->json('data.id');
        $b = $this->postJson('/api/v1/internal/installer/tasks', ['payload' => ['mode' => 'other']] + $body, $this->token())->assertStatus(200)->assertJsonPath('data.replayed', true)->json('data.id');
        $this->assertSame($a, $b);
        $this->assertSame(1, Task::query()->count());
        $this->assertSame(7, (int) Task::query()->find($a)->delegation_id);
    }

    public function test_logs_are_incremental_by_after_seq(): void
    {
        $this->fake();
        $id = $this->postJson('/api/v1/internal/installer/tasks', ['kind' => 'sandbox_clone', 'idempotency_key' => 'x', 'payload' => ['mode' => 'ok']], $this->token())->json('data.id');
        $this->artisan('installer:work')->assertExitCode(0);
        $all = $this->getJson('/api/v1/internal/installer/tasks/'.$id, $this->token())->assertOk()->assertJsonPath('data.status', 'SUCCEEDED')->json('data');
        $this->assertGreaterThanOrEqual(4, count($all['logs']));
        $this->assertSame($all['logs'][count($all['logs']) - 1]['seq'], $all['next_seq']);
        $rest = $this->getJson('/api/v1/internal/installer/tasks/'.$id.'?after_seq=2', $this->token())->json('data');
        $this->assertSame(3, $rest['logs'][0]['seq']);
        $none = $this->getJson('/api/v1/internal/installer/tasks/'.$id.'?after_seq='.$all['next_seq'], $this->token())->json('data');
        $this->assertSame([], $none['logs']);
        $this->assertSame($all['next_seq'], $none['next_seq']);
        $this->assertTrue($all['result']['done']);
    }

    public function test_cancel_only_pending_and_index_filter(): void
    {
        $this->fake();
        $id = $this->postJson('/api/v1/internal/installer/tasks', ['kind' => 'sandbox_clone', 'idempotency_key' => 'c1', 'payload' => ['delegation_id' => 3]], $this->token())->json('data.id');
        $this->postJson('/api/v1/internal/installer/tasks/'.$id.'/cancel', [], $this->token())->assertOk()->assertJsonPath('data.status', 'CANCELLED');
        $this->postJson('/api/v1/internal/installer/tasks/'.$id.'/cancel', [], $this->token())->assertStatus(409)->assertJsonPath('code', 'STATE_CONFLICT');
        $this->postJson('/api/v1/internal/installer/tasks/999/cancel', [], $this->token())->assertStatus(404);
        $this->postJson('/api/v1/internal/installer/tasks', ['kind' => 'sandbox_clone', 'idempotency_key' => 'c2', 'payload' => ['delegation_id' => 4]], $this->token());
        $items = $this->getJson('/api/v1/internal/installer/tasks?delegation_id=3', $this->token())->assertOk()->json('data.items');
        $this->assertCount(1, $items);
        $this->assertSame($id, $items[0]['id']);
        // 取消的不会被执行
        $this->artisan('installer:work');
        $this->assertSame('CANCELLED', Task::query()->find($id)->status);
        $this->assertSame(0, DB::table('installer_task_logs')->where('task_id', $id)->count());
    }

    public function test_artifact_missing_is_404(): void
    {
        $this->getJson('/api/v1/internal/installer/tasks/1/artifacts/base_package', $this->token())->assertStatus(404);
    }
}
