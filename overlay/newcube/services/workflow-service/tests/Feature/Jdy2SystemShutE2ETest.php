<?php

namespace Tests\Feature;

use App\Domain\Workflow\ApprovalFlowService;
use App\Domain\Workflow\Runtime\ApprovalRuntimeSchema;
use App\Domain\Workflow\Runtime\ApprovalRuntimeService;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Tests\TestCase;

/** jdy2 overlay（契约 product/60 §4.3）：系统关了，审批看不到、办不了、不催办、不自动通过；恢复后接着办，限时不算关着的时间。真实 MySQL 临时库；没给 JDY2_E2E_COMPANY_ID 就跳过。 */
class Jdy2SystemShutE2ETest extends TestCase
{
    private int $cid = 0;

    private int $sid = 0;

    /** 审批人；库里有成员表时编号会换算，以实际派出的待办为准 */
    private int $who = 0;

    private ApprovalRuntimeService $rt;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cid = (int) env('JDY2_E2E_COMPANY_ID', 0);
        if ($this->cid <= 0) {
            $this->markTestSkipped('JDY2_E2E_COMPANY_ID 未设置');
        }
        config(['tenant.enabled' => true, 'jdy2_billing.enabled' => false]);
        Http::fake(['*' => Http::response([])]);
        $this->assertStringContainsString('tmp', $this->db()->getDatabaseName(), '只许跑在临时库上');
        $now = now();
        $row = ['name' => '仓库', 'created_at' => $now, 'updated_at' => $now];
        foreach (Schema::connection(TenantConnectionManager::MYSQL_CONNECTION)->getColumns('system_apps') as $c) {
            if (! $c['nullable'] && $c['default'] === null && ! $c['auto_increment'] && ! isset($row[$c['name']])) {
                $row[$c['name']] = str_contains($c['type_name'], 'int') ? 1 : 'x'.bin2hex(random_bytes(4));
            }
        }
        $this->sid = (int) $this->db()->table('system_apps')->insertGetId($row);
        $this->rt = app(ApprovalRuntimeService::class);
    }

    private function db(): \Illuminate\Database\Connection
    {
        app(TenantConnectionManager::class)->configureMysql($this->cid);

        return DB::connection(TenantConnectionManager::MYSQL_CONNECTION);
    }

    /** 起一张单，停在「告知确认、限 4 小时、超时自动通过」这一步。返回 [实例号, 待办号] */
    private function start(string $form = 'f1'): array
    {
        $none = ['mode' => 'member', 'members' => [], 'roles' => [], 'memberFieldId' => '', 'memberFieldLabel' => '', 'memberFieldMulti' => false, 'deptLeaderLevel' => 1];
        $flow = ['nodes' => [['id' => 'n1', 'type' => 'approval', 'kind' => 'notify', 'name' => '确认', 'notify' => ['deadlineHours' => 4, 'onTimeout' => 'autoPass'],
            'approver' => ['members' => [['id' => '5', 'user_id' => 5, 'name' => 'u']], 'strategy' => 'any'] + $none, 'cc' => $none, 'fields' => [],
            'buttons' => [['key' => 'approve', 'name' => '同意', 'label' => '同意', 'enabled' => true]], 'advanced' => ['autoApprove' => [], 'emptyPolicy' => 'skip', 'emptyPolicyMembers' => []]]]];
        $t = app(ApprovalFlowService::class);
        $saved = $t->save($this->cid, 9, $this->sid, 77, $flow, null);
        $t->enable($this->cid, 9, $this->sid, (int) $saved['id']);
        $i = $this->rt->start($this->cid, 9, $this->sid, 77, $form, ['a' => 1], [], 1)['instance'];

        $this->who = (int) $i['tasks'][0]['assignee_id'];

        return [(int) $i['id'], (int) $i['tasks'][0]['id']];
    }

    private function close(?string $at): void
    {
        $this->db()->table('system_apps')->where('id', $this->sid)->update(['closed_at' => $at]);
    }

    private function mine(): array
    {
        return array_values(array_filter($this->rt->listMyTasksAcross($this->cid, $this->who), fn (array $r): bool => (int) $r['system_id'] === $this->sid));
    }

    private function statuses(): array
    {
        $d = $this->db();

        return [$d->table(ApprovalRuntimeSchema::instancesTable($this->sid))->get()->all(), $d->table(ApprovalRuntimeSchema::tasksTable($this->sid))->get()->all(), $d->table(ApprovalRuntimeSchema::actionsTable($this->sid))->get()->all()];
    }

    public function test_closed_system_pauses_approvals_and_reopen_continues(): void
    {
        [$iid, $tid] = $this->start();
        $this->assertCount(1, $this->mine());
        $this->db()->table(ApprovalRuntimeSchema::nodeRunsTable($this->sid))->update(['started_at' => now()->subHours(10)]);
        $before = $this->statuses();

        $this->close(now()->toDateTimeString());
        $this->assertSame([], $this->mine());
        $this->assertSame([], $this->rt->listMyTasksAcross($this->cid, $this->who, [$this->sid])); // 点名要看也不给
        $this->assertSame(0, $this->rt->countMyPendingTodos($this->cid, $this->who, [$this->sid]));
        $this->assertSame([], $this->rt->listMyInitiatedAcross($this->cid, 9, [$this->sid]));
        foreach ([
            fn () => $this->rt->start($this->cid, 9, $this->sid, 77, 'f2', ['a' => 1], [], 1),
            fn () => $this->rt->actOnTask($this->cid, $this->sid, $tid, $this->who, 'approve', 'x'),
            fn () => $this->rt->revokeInstance($this->cid, $this->sid, $iid, 9),
            fn () => $this->rt->jdy2RemindInstance($this->cid, $this->sid, $iid, 9),
            fn () => $this->rt->listMyTasks($this->cid, $this->sid, $this->who),
        ] as $n => $do) {
            try {
                $do();
                $this->fail("第 $n 个应该被拦");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('已关闭', $e->getMessage());
            }
        }
        $this->rt->jdy2SweepCompany($this->cid); // 早就超时了，也不能自动通过
        $this->assertEquals($before, $this->statuses());

        $this->close(null);
        $this->assertCount(1, $this->mine());
        $this->assertSame('approved', $this->rt->actOnTask($this->cid, $this->sid, $tid, $this->who, 'approve', 'ok')['instance_status']);
    }

    public function test_closed_time_does_not_count_towards_the_deadline(): void
    {
        [$iid] = $this->start();
        $status = fn () => (string) $this->db()->table(ApprovalRuntimeSchema::instancesTable($this->sid))->where('id', $iid)->value('status');
        // 5 小时前开始，限 4 小时，中间关了 3 小时：只过了 2 小时，不到点
        $this->db()->table(ApprovalRuntimeSchema::nodeRunsTable($this->sid))->update(['started_at' => now()->subHours(5)]);
        $c = $this->db()->table('jdy2_system_closures')->insertGetId(['system_id' => $this->sid, 'closed_at' => now()->subHours(4), 'closed_by' => 1, 'reopened_at' => now()->subHour(), 'reopened_by' => 1]);
        $this->rt->jdy2SweepCompany($this->cid);
        $this->assertSame('running', $status());
        // 只关了半小时：过了 4.5 小时，到点，自动通过
        $this->db()->table('jdy2_system_closures')->where('id', $c)->update(['reopened_at' => now()->subMinutes(210)]);
        $this->rt->jdy2SweepCompany($this->cid);
        $this->assertSame('approved', $status());
    }

    public function test_deleted_system_with_a_trash_record_is_out_but_old_orphans_stay_as_they_were(): void
    {
        $this->start();
        $this->db()->table('system_apps')->where('id', $this->sid)->delete(); // 以前的删法，没有留底登记
        $this->assertCount(1, $this->mine());
        $this->db()->table('jdy2_system_trash')->insert(['system_id' => $this->sid, 'name' => '仓库', 'snapshot' => '{}', 'deleted_by' => 1, 'deleted_at' => now(), 'expires_at' => now()->addMonths(6), 'status' => 'KEPT', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame([], $this->mine());
    }
}
