<?php

namespace Tests\Feature;

use App\Domain\Workflow\Runtime\ApprovalRuntimeEngine;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * jdy2 overlay（需求 4 流转设置，product/47）：告知确认 / 下发办理节点、限时与提醒、向下发起的两种来源，
 * 以及老流程和在途单据不受影响。
 *
 * 组织：总部(1) → 华东区(2) → 门店A(3)、门店B(4)；华东区(2) → 仓库(5)
 *   区经理 20（华东区负责人）；店长 30（门店A）、40（门店B）；店员 31、41；仓管 50（仓库负责人）；离职店员 42
 */
class Jdy2FlowKindsTest extends TestCase
{
    private const H = ['X-Company-Id' => '1', 'X-User-Id' => '20'];

    private const C = TenantConnectionManager::MYSQL_CONNECTION;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = (string) tempnam(sys_get_temp_dir(), 'r4');
        config(['tenant.enabled' => true, 'jdy2_audit.internal_token_enforce' => false,
            'database.connections.'.self::C => ['driver' => 'sqlite', 'database' => $this->file, 'prefix' => '', 'foreign_key_constraints' => false]]);
        DB::purge(self::C);
        $this->mock(TenantConnectionManager::class, fn ($m) => $m->shouldReceive('configureMysql')->andReturnNull());
        $s = Schema::connection(self::C);
        $s->create('system_apps', fn (Blueprint $t) => $t->id());
        DB::connection(self::C)->table('system_apps')->insert(['id' => 1]);

        $s->create('iam_user', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('primary_dept_id')->nullable();
            $t->tinyInteger('employment_status')->default(1);
            $t->timestamp('deleted_at')->nullable();
        });
        $s->create('org_dept', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('parent_id')->default(0);
            $t->string('name');
            $t->integer('sort_order')->default(0);
            $t->tinyInteger('status')->default(1);
            $t->string('path')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        $s->create('org_user_dept', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('iam_user_id');
            $t->unsignedBigInteger('dept_id');
            $t->tinyInteger('is_primary')->default(1);
            $t->tinyInteger('is_dept_head')->default(0);
        });
        $db = DB::connection(self::C);
        foreach ([[1, 0, '总部', '/1/'], [2, 1, '华东区', '/1/2/'], [3, 2, '门店A', '/1/2/3/'], [4, 2, '门店B', '/1/2/4/'], [5, 2, '仓库', '/1/2/5/']] as [$id, $p, $n, $path]) {
            $db->table('org_dept')->insert(['id' => $id, 'parent_id' => $p, 'name' => $n, 'path' => $path, 'sort_order' => $id]);
        }
        // [iam id, 平台 user_id, 部门, 负责人, 在职]
        foreach ([[1, 20, 2, 1, 1], [2, 30, 3, 1, 1], [3, 40, 4, 1, 1], [4, 31, 3, 0, 1], [5, 41, 4, 0, 1], [6, 50, 5, 1, 1], [7, 42, 4, 0, 2], [8, 10, 1, 1, 1]] as [$iam, $uid, $dept, $head, $active]) {
            $db->table('iam_user')->insert(['id' => $iam, 'user_id' => $uid, 'primary_dept_id' => $dept, 'employment_status' => $active]);
            $db->table('org_user_dept')->insert(['iam_user_id' => $iam, 'dept_id' => $dept, 'is_dept_head' => $head]);
        }
    }

    protected function tearDown(): void
    {
        DB::purge(self::C);
        @unlink($this->file);
        parent::tearDown();
    }

    // ---------------- 工具 ----------------

    private static function members(int ...$ids): array
    {
        return array_map(static fn (int $id): array => ['id' => (string) $id, 'name' => 'u'.$id, 'user_id' => $id], $ids);
    }

    private static function node(string $id, array $approver, string $kind = '', array $notify = [], array $more = []): array
    {
        $node = $more + ['id' => $id, 'type' => 'approval', 'name' => $id, 'approver' => $approver + ['strategy' => 'all']];
        if ($kind !== '') {
            $node['kind'] = $kind;
            $node['notify'] = $notify;
            if ($kind === 'notify') {
                $node['buttons'] = [
                    ['key' => 'approve', 'name' => '同意', 'label' => '确认收到', 'enabled' => true],
                    ['key' => 'reject', 'name' => '拒绝', 'label' => '拒绝', 'enabled' => false],
                ];
            }
        }

        return $node;
    }

    private function enable(array $nodes): \Illuminate\Testing\TestResponse
    {
        $id = $this->withHeaders(self::H)->postJson('/api/v1/approval-flows', ['system_id' => 1, 'column_id' => 7, 'flow' => ['nodes' => $nodes]])->assertSuccessful()->json('id');

        return $this->withHeaders(self::H + ['X-Jdy2-Flow-Check' => '1'])->postJson("/api/v1/approval-flows/{$id}/enable", ['system_id' => 1]);
    }

    private function start(string $form = 'form1', int $initiator = 20): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders(['X-User-Id' => (string) $initiator] + self::H)->postJson('/api/v1/approval-runtime/start', ['system_id' => 1, 'column_id' => 7, 'form_instance_id' => $form, 'form_data' => ['f1' => 1]]);
    }

    private function actAs(int $user, string $action = 'approve', array $more = []): \Illuminate\Testing\TestResponse
    {
        $task = $this->rows('tasks')->where('status', 'pending')->where('assignee_id', $user)->last();
        $this->assertNotNull($task, "user {$user} has no pending task");

        return $this->withHeaders(['X-User-Id' => (string) $user] + self::H)->postJson("/api/v1/approval-runtime/tasks/{$task->id}/actions", ['system_id' => 1, 'action' => $action] + $more);
    }

    private function rows(string $t): \Illuminate\Support\Collection
    {
        return DB::connection(self::C)->table('system_1_approval_'.$t)->orderBy('id')->get();
    }

    private function pendingUsers(): array
    {
        return $this->rows('tasks')->where('status', 'pending')->pluck('assignee_id')->map(fn ($v) => (int) $v)->sort()->values()->all();
    }

    private function sweep(): array
    {
        return app(ApprovalRuntimeEngine::class)->jdy2SweepDeadlines(self::C, 1);
    }

    private function age(string $nodeId, int $hours): void
    {
        DB::connection(self::C)->table('system_1_approval_node_runs')->where('node_id', $nodeId)
            ->update(['started_at' => now()->subHours($hours)]);
    }

    // ---------------- 告知确认 ----------------

    public function test_notify_all_confirm_then_flow_goes_on(): void
    {
        $this->enable([self::node('n1', ['mode' => 'member', 'members' => self::members(30, 40)], 'notify'), self::node('a2', ['mode' => 'member', 'members' => self::members(10)])])->assertOk();
        $this->start()->assertSuccessful();
        $this->assertSame([30, 40], $this->pendingUsers());

        $this->actAs(30, 'approve', ['comment' => '收到'])->assertOk()->assertJsonPath('instance_status', 'running');
        $this->assertSame([40], $this->pendingUsers(), '全部确认：一个人确认不够');
        $this->actAs(40)->assertOk();
        $this->assertSame([10], $this->pendingUsers(), '都确认后流转到下一个节点');

        $done = $this->rows('tasks')->where('node_id', 'n1')->where('status', 'done');
        $this->assertSame(['收到', null], $done->pluck('comment')->all(), '确认意见留痕');
        $this->assertNotNull($done->first()->completed_at, '确认时间留痕');
    }

    public function test_notify_any_one_confirm_is_enough(): void
    {
        $node = self::node('n1', ['mode' => 'member', 'members' => self::members(30, 40)], 'notify');
        $node['approver']['strategy'] = 'any';
        $this->enable([$node]);
        $this->start();
        $this->actAs(40)->assertOk()->assertJsonPath('instance_status', 'approved');
        $this->assertSame(['cancelled'], $this->rows('tasks')->where('assignee_id', 30)->pluck('status')->all());
    }

    public function test_notify_cannot_be_rejected_or_rolled_back(): void
    {
        $this->enable([self::node('n1', ['mode' => 'member', 'members' => self::members(30)], 'notify')]);
        $this->start();
        $this->assertStringContainsString('告知确认', (string) $this->actAs(30, 'reject')->assertStatus(422)->json('message'));
        $this->actAs(30, 'rollback', ['target_node_id' => '__initiator__'])->assertStatus(422);
        $this->assertSame('running', $this->rows('instances')->first()->status);
    }

    public function test_notify_comment_required(): void
    {
        $this->enable([self::node('n1', ['mode' => 'member', 'members' => self::members(30)], 'notify', ['commentRequired' => true])]);
        $this->start();
        $this->assertStringContainsString('意见', (string) $this->actAs(30, 'approve', ['comment' => '  '])->assertStatus(422)->json('message'));
        $this->actAs(30, 'approve', ['comment' => '已阅，周五前整改'])->assertOk()->assertJsonPath('instance_status', 'approved');
    }

    public function test_handle_node_blocks_addsign_but_allows_rollback_to_initiator(): void
    {
        $node = self::node('h1', ['mode' => 'member', 'members' => self::members(30)], 'handle', [], [
            'buttons' => [
                ['key' => 'approve', 'enabled' => true],
                ['key' => 'reject', 'enabled' => false],
                ['key' => 'addSign', 'enabled' => true, 'candidates' => self::members(31)],
                ['key' => 'rollback', 'enabled' => true, 'scope' => 'all_before', 'resumeMode' => 'restart', 'commentRequired' => false],
            ],
        ]);
        $this->enable([$node]);
        $this->start();
        $this->actAs(30, 'reject')->assertStatus(422);
        $this->actAs(30, 'addsign', ['assignee_ids' => [31], 'sign_mode' => 'before'])->assertStatus(422);
        $this->actAs(30, 'rollback', ['target_node_id' => '__initiator__'])->assertOk();
        $this->assertSame('returned', $this->rows('instances')->first()->status);
    }

    // ---------------- 老流程、在途单据 ----------------

    public function test_old_flow_without_kind_still_rejects(): void
    {
        $this->enable([self::node('a1', ['mode' => 'member', 'members' => self::members(30)])]);
        $this->start();
        $this->actAs(30, 'reject')->assertOk()->assertJsonPath('instance_status', 'rejected');
    }

    public function test_in_flight_instance_keeps_its_frozen_snapshot(): void
    {
        $this->enable([self::node('a1', ['mode' => 'member', 'members' => self::members(30)])]);
        $this->start('old-form');
        // 管理员把同一栏目改成告知确认并启用新版本
        $this->enable([self::node('a1', ['mode' => 'member', 'members' => self::members(30)], 'notify')])->assertOk();
        $this->start('new-form');

        $old = $this->rows('instances')->firstWhere('form_instance_id', 'old-form');
        $oldTask = $this->rows('tasks')->firstWhere('instance_id', $old->id);
        $this->withHeaders(['X-User-Id' => '30'] + self::H)->postJson("/api/v1/approval-runtime/tasks/{$oldTask->id}/actions", ['system_id' => 1, 'action' => 'reject'])
            ->assertOk()->assertJsonPath('instance_status', 'rejected');

        $new = $this->rows('instances')->firstWhere('form_instance_id', 'new-form');
        $newTask = $this->rows('tasks')->firstWhere('instance_id', $new->id);
        $this->withHeaders(['X-User-Id' => '30'] + self::H)->postJson("/api/v1/approval-runtime/tasks/{$newTask->id}/actions", ['system_id' => 1, 'action' => 'reject'])
            ->assertStatus(422);
    }

    // ---------------- 限时 ----------------

    public function test_deadline_auto_pass(): void
    {
        $this->enable([self::node('n1', ['mode' => 'member', 'members' => self::members(30, 40)], 'notify', ['deadlineHours' => 24, 'onTimeout' => 'autoPass'])]);
        $this->start();
        $this->actAs(30)->assertOk();
        $this->age('n1', 23);
        $this->assertSame(0, $this->sweep()['auto_passed'], '没到点不处理');
        $this->age('n1', 25);
        $this->assertSame(1, $this->sweep()['auto_passed']);
        $this->assertSame('approved', $this->rows('instances')->first()->status);
        $t = $this->rows('tasks')->firstWhere('assignee_id', 40);
        $this->assertSame(['done', 'auto_approve'], [$t->status, $t->action]);
        $this->assertStringContainsString('超时', (string) $t->comment);
        $this->assertSame('approve', $this->rows('tasks')->firstWhere('assignee_id', 30)->action, '按时确认的人不受影响');
    }

    public function test_deadline_escalate_once_and_escalated_person_finishes_node(): void
    {
        $this->enable([self::node('n1', ['mode' => 'member', 'members' => self::members(30, 40)], 'notify', ['deadlineHours' => 2, 'onTimeout' => 'escalate', 'escalateMembers' => self::members(20)])]);
        $this->start('f', 10);
        $this->age('n1', 3);
        $this->assertSame(1, $this->sweep()['escalated']);
        $this->assertSame(0, $this->sweep()['escalated'], '只升级一次');
        $this->assertSame([20], $this->pendingUsers());
        $this->assertSame('escalate', $this->rows('tasks')->firstWhere('assignee_id', 20)->source);
        $this->assertSame(['cancelled', 'cancelled'], $this->rows('tasks')->whereIn('assignee_id', [30, 40])->pluck('status')->all());
        $this->actAs(20)->assertOk()->assertJsonPath('instance_status', 'approved');
        $log = $this->rows('actions')->firstWhere('action', 'deadline_escalate');
        $this->assertSame(['from' => [30, 40], 'to' => [20]], json_decode($log->payload, true));
    }

    public function test_enable_refuses_escalate_without_target(): void
    {
        $msg = (string) $this->enable([self::node('n1', ['mode' => 'member', 'members' => self::members(30)], 'notify', ['deadlineHours' => 2, 'onTimeout' => 'escalate'])])->assertStatus(422)->json('message');
        $this->assertStringContainsString('升级给谁', $msg);
    }

    public function test_deadline_remind_once_and_todo_list_shows_it(): void
    {
        $this->enable([self::node('n1', ['mode' => 'member', 'members' => self::members(30, 40)], 'notify', ['deadlineHours' => 1])]);
        $this->start();
        $this->actAs(30);
        $this->age('n1', 2);
        $this->assertSame(1, $this->sweep()['reminded']);
        $this->assertSame(0, $this->sweep()['reminded']);

        $item = $this->withHeaders(['X-User-Id' => '40'] + self::H)->getJson('/api/v1/approval-runtime/tasks/mine?system_id=1')->assertOk()->json('items.0');
        $this->assertSame(['notify', 1], [$item['node_kind'], $item['jdy2_remind_count']]);
        $this->assertSame('running', $this->rows('instances')->first()->status, '提醒不推进流程');
    }

    public function test_manual_remind_only_initiator_and_throttled(): void
    {
        $this->enable([self::node('n1', ['mode' => 'member', 'members' => self::members(30)], 'notify')]);
        $this->start();
        $id = (int) $this->rows('instances')->first()->id;
        $url = "/api/v1/approval-runtime/instances/{$id}/remind";
        $this->withHeaders(['X-User-Id' => '30'] + self::H)->postJson($url, ['system_id' => 1])->assertStatus(422);
        $this->withHeaders(self::H)->postJson($url, ['system_id' => 1])->assertOk()->assertJsonPath('reminded', [30]);
        $this->assertStringContainsString('10 分钟', (string) $this->withHeaders(self::H)->postJson($url, ['system_id' => 1])->assertStatus(422)->json('message'));
        $item = $this->withHeaders(['X-User-Id' => '30'] + self::H)->getJson('/api/v1/approval-runtime/tasks/mine?system_id=1')->json('items.0');
        $this->assertSame(1, $item['jdy2_remind_count']);
    }

    public function test_old_tasks_get_approve_kind(): void
    {
        $this->enable([self::node('a1', ['mode' => 'member', 'members' => self::members(30)])]);
        $this->start();
        $item = $this->withHeaders(['X-User-Id' => '30'] + self::H)->getJson('/api/v1/approval-runtime/tasks/mine?system_id=1')->json('items.0');
        $this->assertSame(['approve', 0], [$item['node_kind'], $item['jdy2_remind_count']]);
    }

    // ---------------- 向下发起 ----------------

    public function test_subordinates_members_of_own_department(): void
    {
        $this->enable([self::node('d1', ['mode' => 'subordinates', 'subordinateScope' => 'members'], 'notify')])->assertOk();
        $this->start();
        $this->assertSame([], $this->pendingUsers(), '华东区本部门只有区经理自己，去掉自己后为空，按空人策略跳过');
    }

    public function test_subordinates_members_including_child_departments(): void
    {
        $this->enable([self::node('d1', ['mode' => 'subordinates', 'subordinateScope' => 'members', 'includeChildDepts' => true], 'handle')]);
        $this->start();
        $this->assertSame([30, 31, 40, 41, 50], $this->pendingUsers(), '离职的 42 不算，发起人自己不算');
    }

    public function test_subordinates_child_leaders_store_managers(): void
    {
        $this->enable([self::node('d1', ['mode' => 'subordinates', 'subordinateScope' => 'childLeaders'], 'notify')]);
        $this->start();
        $this->assertSame([30, 40, 50], $this->pendingUsers(), '领导下发给各门店店长 / 下级部门负责人');
    }

    public function test_subordinates_for_non_leader_is_empty_and_follows_empty_policy(): void
    {
        $this->enable([self::node('d1', ['mode' => 'subordinates', 'subordinateScope' => 'childLeaders'], 'notify', [], ['advanced' => ['emptyPolicy' => 'pause']])]);
        $this->start('f', 31);
        $this->assertSame('paused', $this->rows('instances')->first()->status);
    }

    public function test_dept_members_leaders_and_members(): void
    {
        $this->enable([
            self::node('d1', ['mode' => 'deptMembers', 'depts' => [['id' => '2', 'name' => '华东区']], 'deptPick' => 'leaders', 'includeChildDepts' => true], 'notify'),
        ]);
        $this->start('f', 10);
        $this->assertSame([20, 30, 40, 50], $this->pendingUsers());
    }

    public function test_dept_members_without_depts_cannot_be_enabled(): void
    {
        $this->assertStringContainsString('还没有选择部门', (string) $this->enable([self::node('d1', ['mode' => 'deptMembers', 'depts' => []])])->assertStatus(422)->json('message'));
    }

    public function test_downward_then_back_to_initiator(): void
    {
        $this->enable([
            self::node('h1', ['mode' => 'subordinates', 'subordinateScope' => 'childLeaders'], 'handle'),
            self::node('back', ['mode' => 'initiator']),
        ]);
        $this->start();
        foreach ([30, 40, 50] as $u) {
            $this->actAs($u, 'approve', ['comment' => '已整改'])->assertOk();
        }
        $this->assertSame([20], $this->pendingUsers(), '下属办完回到发起人');
        $this->actAs(20)->assertOk()->assertJsonPath('instance_status', 'approved');
    }

    // ---------------- 复测修复（2026-12-18） ----------------

    public function test_handle_without_buttons_cannot_reject_but_explicit_button_can(): void
    {
        $this->enable([self::node('h1', ['mode' => 'member', 'members' => self::members(30)], 'handle')]);
        $this->start();
        $this->actAs(30, 'reject')->assertStatus(422)->assertJsonPath('message', '下发办理节点没有开放拒绝，有问题请退回给发起人');

        $this->enable([self::node('h1', ['mode' => 'member', 'members' => self::members(30)], 'handle', [], [
            'buttons' => [['key' => 'approve', 'enabled' => true], ['key' => 'reject', 'enabled' => true]],
        ])]);
        $this->start('form2');
        $this->actAs(30, 'reject')->assertOk()->assertJsonPath('instance_status', 'rejected');
    }

    public function test_save_refuses_bad_notify_config(): void
    {
        $bad = [
            ['deadlineHours' => 'abc'],
            ['deadlineHours' => -5],
            ['deadlineHours' => 1.5],
            ['deadlineHours' => 1000000000],
            ['onTimeout' => 'explode'],
            ['commentRequired' => 'true'],
            ['escalateMembers' => 'x'],
        ];
        foreach ($bad as $cfg) {
            $node = self::node('n1', ['mode' => 'member', 'members' => self::members(30)], 'notify', $cfg);
            $this->withHeaders(self::H)->postJson('/api/v1/approval-flows', ['system_id' => 1, 'column_id' => 7, 'flow' => ['nodes' => [$node]]])
                ->assertStatus(422);
        }
        $notArray = self::node('n1', ['mode' => 'member', 'members' => self::members(30)], 'notify') + [];
        $notArray['notify'] = 'oops';
        $this->withHeaders(self::H)->postJson('/api/v1/approval-flows', ['system_id' => 1, 'column_id' => 7, 'flow' => ['nodes' => [$notArray]]])->assertStatus(422);
        $badKind = self::node('n1', ['mode' => 'member', 'members' => self::members(30)]) + ['kind' => 'boss'];
        $this->withHeaders(self::H)->postJson('/api/v1/approval-flows', ['system_id' => 1, 'column_id' => 7, 'flow' => ['nodes' => [$badKind]]])->assertStatus(422);

        // 正确的照样能存、能启用；条件分支里的节点也查
        $this->enable([self::node('n1', ['mode' => 'member', 'members' => self::members(30)], 'notify', ['deadlineHours' => 24, 'onTimeout' => 'autoPass', 'commentRequired' => true])])->assertOk();
        $branchBad = ['id' => 'c1', 'type' => 'condition', 'branches' => [['id' => 'b1', 'children' => [
            self::node('n2', ['mode' => 'member', 'members' => self::members(30)], 'notify', ['deadlineHours' => -1]),
        ]]]];
        $this->withHeaders(self::H)->postJson('/api/v1/approval-flows', ['system_id' => 1, 'column_id' => 7, 'flow' => ['nodes' => [$branchBad]]])->assertStatus(422);
    }

    public function test_sweep_does_not_touch_nodes_without_deadline(): void
    {
        $this->enable([self::node('a1', ['mode' => 'member', 'members' => self::members(30)])]);
        $this->start('plain');
        $this->age('a1', 9999);
        $stats = $this->sweep();
        $this->assertSame(1, $stats['checked']);
        $this->assertSame(0, $stats['due']);

        $this->enable([self::node('n1', ['mode' => 'member', 'members' => self::members(40)], 'notify', ['deadlineHours' => 24])]);
        $this->start('limited');
        $stats = $this->sweep();
        $this->assertSame(0, $stats['due']);
        $this->age('n1', 25);
        $stats = $this->sweep();
        $this->assertSame(1, $stats['due']);
        $this->assertSame(1, $stats['reminded']);
    }

    public function test_concurrent_style_any_confirm_after_other_finished_is_not_500(): void
    {
        // 「任一确认」：第一个人确认后，第二个人手上的任务已被取消，再点只该是 422，不是 500
        $this->enable([self::node('n1', ['mode' => 'member', 'members' => self::members(30, 40), 'strategy' => 'any'], 'notify')]);
        $this->start();
        $tasks = $this->rows('tasks')->where('status', 'pending')->values();
        $this->assertCount(2, $tasks);
        $this->withHeaders(['X-User-Id' => (string) $tasks[0]->assignee_id] + self::H)->postJson("/api/v1/approval-runtime/tasks/{$tasks[0]->id}/actions", ['system_id' => 1, 'action' => 'approve'])->assertOk();
        $this->withHeaders(['X-User-Id' => (string) $tasks[1]->assignee_id] + self::H)->postJson("/api/v1/approval-runtime/tasks/{$tasks[1]->id}/actions", ['system_id' => 1, 'action' => 'approve'])->assertStatus(422);
    }
}
