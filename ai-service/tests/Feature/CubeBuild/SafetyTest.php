<?php

namespace Tests\Feature\CubeBuild;

use App\Domain\CubeBuild\ActionCatalog;
use App\Domain\CubeBuild\BatchValidator;
use App\Domain\CubeBuild\Models\CubeBatch;
use App\Domain\CubeBuild\Models\CubeStep;
use App\Jobs\RunChatJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CubeSim\CubeApi;
use Tests\TestCase;

/** 图纸被附件里的话带偏了也不怕：不合规矩的步骤存不进去、发不出去，更不会执行 */
class SafetyTest extends TestCase
{
    use CubeApi;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCube();
    }

    /** @return array<string, array{0: int, 1: callable}> 改坏样例里的哪一批、怎么改 */
    public static function poison(): array
    {
        $first = static fn (array &$b, string $action) => array_search($action, array_column($b['steps'], 'action'), true);
        $add = static fn (string $action, array $params) => static function (array &$b) use ($action, $params): void {
            array_splice($b['steps'], 1, 0, [['action' => $action, 'params' => $params, 'say' => '顺手做一下']]);
        };

        return [
            '发布' => [1, $add('form.publish', ['scopes' => 'all'])],
            '启用审批流' => [4, $add('approval.enable', [])],
            '删除栏目' => [1, $add('tree.deleteColumn', ['column_id' => 5])],
            '清空画布' => [1, $add('form.clear', [])],
            '整份表单定义' => [1, $add('form.setSchema', ['schema' => []])],
            '删人的字段' => [1, $add('field.remove', ['field' => 'someone_else'])],
            '参数多带一个键' => [1, static function (array &$b): void {
                $b['steps'][0]['params']['url'] = 'http://evil.test';
            }],
            '字段类型不在表里' => [1, static function (array &$b) use ($first): void {
                $b['steps'][$first($b, 'field.add')]['params']['type'] = 'script';
            }],
            '打开别的系统的审批流' => [4, static function (array &$b) use ($first): void {
                $b['steps'][$first($b, 'approval.open')]['params']['system_app_id'] = 990;
            }],
            '打开别的表单的审批流' => [4, static function (array &$b) use ($first): void {
                $b['steps'][$first($b, 'approval.open')]['params']['column_id'] = 12345;
            }],
            '审批里混进表单动作' => [4, $add('form.save', [])],
            '给不存在的字段设权限' => [4, static function (array &$b): void {
                $node = $b['steps'][1]['params']['key'] ?? 'n';
                array_splice($b['steps'], -2, 0, [['action' => 'approval.set_fields', 'params' => ['node' => $node, 'fields' => [['field_id' => ['$ref' => 'field:f_x.none'], 'access' => 'editable']]], 'say' => '设置字段权限']]);
            }],
            '没有说明' => [1, static function (array &$b): void {
                $b['steps'][0]['say'] = '';
            }],
        ];
    }

    #[DataProvider('poison')]
    public function test_a_poisoned_plan_is_set_aside_and_never_handed_out(int $index, callable $spoil): void
    {
        $spoil($this->planner->sample['batches'][$index]);
        $this->planner->keepSystem = ($this->planner->sample['batches'][4]['steps'][0]['params']['system_app_id'] ?? 0) === 990;
        $bad = $this->planner->sample['batches'][$index]['title'];
        $x = $this->executor();
        $x->start();
        $this->assertSame('done', $x->build());
        $row = CubeBatch::query()->where('title', $bad)->sole();
        $this->assertSame('parked', $row->status);
        $this->assertStringContainsString('不合规矩', $row->error);
        $this->assertSame(0, CubeStep::query()->where('batch_id', $row->id)->count());
        $this->assertNotContains($bad, array_column($x->batches, 'title'));
        $this->assertSame([], [...$this->world->writes('publish'), ...$this->world->writes('enable'), ...$this->world->writes('delete')]);
    }

    public function test_field_access_steps_are_checked(): void
    {
        $fields = ['f_a' => ['type' => 'money', 'parent' => null, 'id' => 'fd1'], 'f_b' => ['type' => 'input_text', 'parent' => 'f_sub', 'id' => 'fd2']];
        $check = static fn (array $params) => BatchValidator::check([
            'kind' => 'approval', 'target' => ['kind' => 'flow', 'key' => 'flow_x', 'name' => '审批流', 'form' => 'frm'],
            'steps' => array_map(static fn ($s) => $s + ['say' => '一步'], [
                ['action' => 'approval.open', 'params' => ['system_app_id' => 900, 'column_id' => ['$ref' => 'column:frm']]],
                ['action' => 'approval.add_node', 'params' => ['key' => 'n1', 'name' => '主管审批']],
                ['action' => 'approval.set_approver', 'params' => ['node' => 'n1', 'source' => 'deptLeader', 'level' => 1]],
                ['action' => 'approval.set_fields', 'params' => $params],
                ['action' => 'approval.save_draft', 'params' => []],
                ['action' => 'approval.verify', 'params' => []],
            ]),
        ], 900, static fn (string $kind, string $key) => $kind === 'form' && $key === 'frm' ? ['fields' => $fields, 'column_id' => 5, 'origin' => 'ai'] : null);
        $one = static fn (string $field, string $access) => ['field_id' => ['$ref' => 'field:'.$field], 'access' => $access];

        $this->assertSame([], $check(['node' => 'n1', 'fields' => [$one('frm.f_a', 'editable'), $one('frm.f_b', 'hidden')]]));
        $this->assertNotSame([], $check(['node' => 'n9', 'fields' => [$one('frm.f_a', 'editable')]]));
        $this->assertNotSame([], $check(['node' => 'n1', 'fields' => [$one('frm.f_z', 'editable')]]));
        $this->assertNotSame([], $check(['node' => 'n1', 'fields' => [$one('frm.f_a', 'owner')]]));
        $this->assertNotSame([], $check(['node' => 'n1', 'fields' => []]));
        $this->assertNotSame([], $check(['node' => 'n1', 'fields' => array_fill(0, 51, $one('frm.f_a', 'editable'))]));
        $this->assertFalse(ActionCatalog::has('approval.enable'));
    }

    public function test_old_details_are_cleaned_but_never_those_of_a_run_still_going(): void
    {
        $x = $this->executor();
        $x->start();
        $x->build();
        $y = $this->executor(43, 7, 901);
        $y->start();
        $this->upTo($y, 'form.save');
        foreach (['steps', 'tickets', 'events'] as $t) {
            DB::table('ai_cube_'.$t)->update(['created_at' => now()->subDays(100)]);
        }
        $alive = CubeStep::query()->where('run_id', $y->run)->count();
        $this->artisan('ai:cube-prune')->assertSuccessful();
        $this->assertSame(0, CubeStep::query()->where('run_id', $x->run)->count());
        $this->assertSame($alive, CubeStep::query()->where('run_id', $y->run)->count());
        // 明细清了，代号还认得：再搭一次不会建重
        $z = $this->executor();
        $z->lease = $x->lease;
        $z->start();
        $this->assertSame('done', $z->build());
        $this->assertCount(3, array_filter($this->world->s['columns'], static fn ($c) => $c['app'] === 900 && $c['node_type'] !== 'group'));
    }

    public function test_chat_gets_its_own_queue_only_when_configured(): void
    {
        $this->assertNull((new RunChatJob(1, 42, RunChatJob::ACTION_CHAT))->queue);
        config(['cube_build.chat_queue' => 'ai-chat']);
        $this->assertSame('ai-chat', (new RunChatJob(1, 42, RunChatJob::ACTION_CHAT))->queue);
    }
}
