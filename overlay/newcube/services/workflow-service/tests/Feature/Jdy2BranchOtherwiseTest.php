<?php

namespace Tests\Feature;

use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * jdy2 overlay（P4 审批兜底）：启用检查、提交走不通不留单据、中途走不通转暂停、管理员处理。
 * 在没修之前的代码上跑，标「旧代码会失败」的几条会失败，即问题的证据。
 */
class Jdy2BranchOtherwiseTest extends TestCase
{
    private const H = ['X-Company-Id' => '1', 'X-User-Id' => '5'];

    private const C = TenantConnectionManager::MYSQL_CONNECTION;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        // withTenant 每次结束都会断开连接，内存库会丢，所以用文件库
        $this->file = (string) tempnam(sys_get_temp_dir(), 'p4');
        config(['tenant.enabled' => true, 'jdy2_audit.internal_token_enforce' => false,
            'database.connections.'.self::C => ['driver' => 'sqlite', 'database' => $this->file, 'prefix' => '', 'foreign_key_constraints' => false]]);
        DB::purge(self::C);
        $this->mock(TenantConnectionManager::class, fn ($m) => $m->shouldReceive('configureMysql')->andReturnNull());
        Schema::connection(self::C)->create('system_apps', function (Blueprint $t): void {
            $t->id();
        });
        DB::connection(self::C)->table('system_apps')->insert(['id' => 1]);
    }

    protected function tearDown(): void
    {
        DB::purge(self::C);
        @unlink($this->file);
        parent::tearDown();
    }

    private static function approval(string $id, int $user = 9): array
    {
        return ['id' => $id, 'type' => 'approval', 'name' => $id, 'approver' => ['mode' => 'member', 'members' => [['id' => $user, 'name' => 'u', 'user_id' => $user]], 'strategy' => 'any']];
    }

    private static function rule(string $op, string $value = '', array $more = []): array
    {
        return $more + ['id' => 'r', 'fieldId' => 'f1', 'fieldLabel' => '金额', 'fieldType' => 'number', 'isSubfield' => false, 'operator' => $op, 'value' => $value, 'value2' => ''];
    }

    private static function branch(string $id, array $rules, array $children = [], bool $default = false, string $logic = 'all'): array
    {
        return ['id' => $id, 'name' => $id, 'priority' => $default ? 9 : 1, 'isDefault' => $default, 'condition' => ['logic' => $logic, 'rules' => $rules], 'children' => $children];
    }

    private static function cond(array $branches, string $id = 'c1'): array
    {
        return ['id' => $id, 'type' => 'condition', 'name' => '金额判断', 'branches' => $branches];
    }

    /** 小于 100、大于 1000，中间的没人管 */
    private static function gap(): array
    {
        return self::cond([self::branch('小额', [self::rule('lt', '100')], [self::approval('a1')]), self::branch('大额', [self::rule('gt', '1000')], [self::approval('a2')])]);
    }

    /** 保存并启用；$human=false 等于 AI 发布、应用安装那样直接调本服务 */
    private function enable(array $nodes, bool $human = true, array $settings = []): \Illuminate\Testing\TestResponse
    {
        $id = $this->withHeaders(self::H)->postJson('/api/v1/approval-flows', ['system_id' => 1, 'column_id' => 7, 'flow' => ['nodes' => $nodes, 'settings' => $settings]])->assertSuccessful()->json('id');

        return $this->withHeaders(self::H + ['X-Jdy2-Flow-Check' => $human ? '1' : ''])->postJson("/api/v1/approval-flows/{$id}/enable", ['system_id' => 1]);
    }

    private function start(int $amount, string $form = 'form1'): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders(self::H)->postJson('/api/v1/approval-runtime/start', ['system_id' => 1, 'column_id' => 7, 'form_instance_id' => $form, 'form_data' => ['f1' => $amount]]);
    }

    private function act(string $action = 'approve', int $user = 9): \Illuminate\Testing\TestResponse
    {
        $task = $this->rows('tasks')->where('status', 'pending')->where('task_type', 'approve')->last();

        return $this->withHeaders(['X-User-Id' => (string) $user] + self::H)->postJson("/api/v1/approval-runtime/tasks/{$task->id}/actions", ['system_id' => 1, 'action' => $action]);
    }

    private function resolve(int $id, array $body): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders(['X-User-Id' => '2'] + self::H)->postJson("/api/v1/approval-flows/stuck/{$id}/resolve", ['system_id' => 1] + $body);
    }

    private function rows(string $t): \Illuminate\Support\Collection
    {
        return DB::connection(self::C)->table('system_1_approval_'.$t)->orderBy('id')->get();
    }

    // ---------------- 启用检查 ----------------

    /** 旧代码会失败 */
    public function test_enable_is_refused_and_says_which_node_and_how_to_fix(): void
    {
        $msg = (string) $this->enable([self::gap()])->assertStatus(422)->json('message');
        foreach (['金额判断', '小额', '大额', '补上其他情况', '保存后再启用'] as $word) {
            $this->assertStringContainsString($word, $msg);
        }
        $this->assertSame(['draft'], $this->rows('flows')->pluck('status')->all());
    }

    /** 旧代码会失败：外层有兜底、里层没有 */
    public function test_nested_condition_is_checked_too(): void
    {
        $outer = self::cond([self::branch('a', [self::rule('lt', '1')], [self::gap()]), self::branch('其他情况', [], [self::approval('x')], true)], 'c0');
        $this->enable([$outer])->assertStatus(422);
    }

    public static function coveredCases(): array
    {
        $a = [self::approval('a1')];
        $text = ['fieldType' => 'text'];
        $pick = ['fieldType' => 'select'];

        return [
            '有其他情况' => [true, [self::branch('a', [self::rule('lt', '100')], $a), self::branch('其他情况', [], $a, true)]],
            '为空或不为空（AI 的写法）' => [true, [self::branch('a', [self::rule('contains', 'x', $text)], $a), self::branch('兜底', [self::rule('empty', '', $text), self::rule('notEmpty', '', $text)], $a, false, 'any')]],
            '为空、不为空分两条' => [true, [self::branch('a', [self::rule('empty', '', $text)], $a), self::branch('b', [self::rule('notEmpty', '', $text)], $a)]],
            '等于、不等于' => [true, [self::branch('a', [self::rule('eq', 'x', $text)], $a), self::branch('b', [self::rule('ne', 'x', $text)], $a)]],
            '下拉选项和不等于任意一个' => [true, [self::branch('a', [self::rule('in', '甲,乙', $pick)], $a), self::branch('b', [self::rule('notIn', '甲', $pick)], $a)]],
            '数字全覆盖含未填' => [true, [self::branch('a', [self::rule('lte', '100'), self::rule('empty')], $a, false, 'any'), self::branch('b', [self::rule('gt', '100')], $a)]],
            '数字没管未填的' => [false, [self::branch('a', [self::rule('lte', '100')], $a), self::branch('b', [self::rule('gt', '100')], $a)]],
            '数字差一个点' => [false, [self::branch('a', [self::rule('lt', '100'), self::rule('empty')], $a, false, 'any'), self::branch('b', [self::rule('gt', '100')], $a)]],
            '为空且不为空' => [false, [self::branch('a', [self::rule('empty', '', $text), self::rule('notEmpty', '', $text)], $a), self::branch('b', [self::rule('eq', 'x', $text)], $a)]],
            '子表字段不算' => [false, [self::branch('a', [self::rule('empty', '', ['isSubfield' => true])], $a), self::branch('b', [self::rule('notEmpty', '', ['isSubfield' => true])], $a)]],
            '不同字段不算' => [false, [self::branch('a', [self::rule('empty', '', $text)], $a), self::branch('b', [self::rule('notEmpty', '', ['fieldId' => 'f2'] + $text)], $a)]],
            '还带着别的条件不算' => [false, [self::branch('a', [self::rule('empty', '', $text), self::rule('eq', '1', ['fieldId' => 'f2'])], $a), self::branch('b', [self::rule('notEmpty', '', $text)], $a)]],
            '空条件' => [false, [self::branch('a', [], $a), self::branch('b', [], $a)]],
        ];
    }

    /** 该拦的几条旧代码会失败 */
    #[DataProvider('coveredCases')]
    public function test_coverage(bool $ok, array $branches): void
    {
        $this->enable([self::cond($branches)])->assertStatus($ok ? 200 : 422);
    }

    public function test_internal_publish_and_old_active_flows_are_not_blocked(): void
    {
        $this->enable([self::gap()], false)->assertOk();
        $this->assertSame(['active'], $this->rows('flows')->pluck('status')->all());
        $this->start(50)->assertSuccessful();
        $this->assertSame('a1', $this->rows('tasks')->first()->node_id);
    }

    // ---------------- 运行时 ----------------

    /** 旧代码会失败：留下一条没有当前节点的「进行中」 */
    public function test_start_with_no_way_leaves_nothing_behind(): void
    {
        $this->enable([self::gap()], false);
        $msg = (string) $this->start(500)->assertStatus(422)->json('message');
        $this->assertStringContainsString('「金额判断」', $msg);
        foreach (['instances', 'tasks', 'node_runs', 'actions'] as $t) {
            $this->assertCount(0, $this->rows($t), $t);
        }
        $this->start(50)->assertSuccessful();
        $this->assertSame(['running'], $this->rows('instances')->pluck('status')->all());
    }

    /** 旧代码会失败：点同意一直报英文错，任务一直待办 */
    public function test_approve_into_dead_end_pauses_and_initiator_can_revoke(): void
    {
        $this->enable([self::approval('first'), self::gap()], false);
        $this->start(500)->assertSuccessful();
        $this->act()->assertOk()->assertJsonPath('instance_status', 'paused');
        $ins = $this->rows('instances')->first();
        $this->assertSame(['paused', 'c1'], [$ins->status, $ins->current_node_id]);
        $this->assertSame('done', $this->rows('tasks')->first()->status);

        $this->withHeaders(['X-User-Id' => '6'] + self::H)->postJson("/api/v1/approval-runtime/instances/{$ins->id}/revoke", ['system_id' => 1])->assertStatus(422);
        $this->withHeaders(self::H)->postJson("/api/v1/approval-runtime/instances/{$ins->id}/revoke", ['system_id' => 1])->assertOk();
        $this->assertSame('revoked', $this->rows('instances')->first()->status);
    }

    public function test_admin_sends_it_down_a_branch_and_the_rest_of_the_flow_goes_on(): void
    {
        $this->enable([self::approval('first'), self::gap(), self::approval('last')], false);
        $this->start(500);
        $this->act();
        $id = (int) $this->rows('instances')->first()->id;

        $item = $this->withHeaders(self::H)->getJson('/api/v1/approval-flows/stuck?system_id=1&column_id=7')->assertOk()->json('items.0');
        $this->assertSame(['no_branch', '金额判断', ['小额', '大额']], [$item['reason'], $item['node_name'], array_column($item['branches'], 'name')]);
        $this->assertArrayNotHasKey('form_data', $item);

        $this->resolve($id, ['action' => 'branch', 'branch_id' => '不存在的'])->assertStatus(422);
        $this->resolve($id, ['action' => 'branch', 'branch_id' => '大额'])->assertOk()->assertJsonPath('instance_status', 'running');
        $this->assertSame('a2', $this->rows('instances')->first()->current_node_id);
        $this->act()->assertOk();
        $this->assertSame('last', $this->rows('instances')->first()->current_node_id);
        $this->act()->assertOk()->assertJsonPath('instance_status', 'approved');
        $log = $this->rows('actions')->firstWhere('action', 'admin_branch');
        $this->assertSame([2, '大额'], [(int) $log->actor_id, $log->to_node_id]);
        $this->resolve($id, ['action' => 'return'])->assertStatus(422);
    }

    public function test_admin_picks_a_branch_without_approvers_and_flow_continues(): void
    {
        $gap = self::gap();
        $gap['branches'][1]['children'] = [];
        $this->enable([self::approval('first'), $gap, self::approval('last')], false);
        $this->start(500);
        $this->act();
        $this->resolve((int) $this->rows('instances')->first()->id, ['action' => 'branch', 'branch_id' => '大额'])->assertOk()->assertJsonPath('instance_status', 'running');
        $this->assertSame('last', $this->rows('instances')->first()->current_node_id);
    }

    public function test_admin_returns_it_and_resubmit_checks_again(): void
    {
        $this->enable([self::approval('first', 5), self::gap()], false);
        $this->start(500);
        $this->act('approve', 5);
        $id = (int) $this->rows('instances')->first()->id;
        $this->resolve($id, ['action' => 'return', 'comment' => '改一下'])->assertOk()->assertJsonPath('instance_status', 'returned');

        $again = fn (int $v) => $this->withHeaders(self::H)->postJson('/api/v1/approval-runtime/resubmit', ['system_id' => 1, 'column_id' => 7, 'form_instance_id' => 'form1', 'form_data' => ['f1' => $v]]);
        $again(50)->assertSuccessful();
        $this->act('approve', 5)->assertOk()->assertJsonPath('instance_status', 'running');
        $this->assertSame('a1', $this->rows('instances')->first()->current_node_id);
    }

    /** 旧代码会失败：重新提交时第一步就走不通，要整个回滚、仍是「已退回」，发起人还能再改 */
    public function test_resubmit_into_dead_end_rolls_back(): void
    {
        $this->enable([self::gap()], false);
        $this->start(50);
        $id = (int) $this->rows('instances')->first()->id;
        DB::connection(self::C)->table('system_1_approval_tasks')->update(['status' => 'cancelled']);
        DB::connection(self::C)->table('system_1_approval_instances')->update(['status' => 'returned', 'resume_mode' => 'restart', 'current_node_id' => null]);
        $again = fn (int $v) => $this->withHeaders(self::H)->postJson('/api/v1/approval-runtime/resubmit', ['system_id' => 1, 'column_id' => 7, 'form_instance_id' => 'form1', 'form_data' => ['f1' => $v]]);
        $this->assertStringContainsString('金额判断', (string) $again(500)->assertStatus(422)->json('message'));
        $row = $this->rows('instances')->first();
        $this->assertSame([$id, 'returned', '{"f1":50}'], [(int) $row->id, $row->status, $row->form_data]);
        $again(2000)->assertSuccessful();
        $this->assertSame('a2', $this->rows('instances')->first()->current_node_id);
    }

    public function test_legacy_half_instances_are_listed_and_can_only_be_returned(): void
    {
        $this->enable([self::gap()], false);
        $this->start(50, 'ok');
        $this->start(50, 'half');
        $half = (int) $this->rows('instances')->last()->id;
        DB::connection(self::C)->table('system_1_approval_tasks')->where('instance_id', $half)->delete();
        DB::connection(self::C)->table('system_1_approval_instances')->where('id', $half)->update(['current_node_id' => null]);

        $items = $this->withHeaders(self::H)->getJson('/api/v1/approval-flows/stuck?system_id=1&column_id=7')->json('items');
        $this->assertSame([[$half, 'legacy']], array_map(fn ($i) => [$i['instance_id'], $i['reason']], $items));
        $this->resolve($half, ['action' => 'branch', 'branch_id' => '大额'])->assertStatus(422);
        $this->resolve($half, ['action' => 'return'])->assertOk();
        $this->assertSame('resubmit', $this->rows('tasks')->last()->task_type);
        $this->resolve($half - 1, ['action' => 'return'])->assertStatus(422); // 正常在办的不许动
    }
}
