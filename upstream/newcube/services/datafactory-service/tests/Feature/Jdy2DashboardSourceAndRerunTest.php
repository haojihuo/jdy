<?php

namespace Tests\Feature;

use App\Models\DfDataSource;
use App\Models\DfFlow;
use App\Models\DfFlowRun;
use App\Services\Dashboard\Jdy2FlowSourceForms;
use App\Services\DataFactory\FlowRunnerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** XJ：运行中的数据流重新运行回 409，不再起第二个；看板要知道数据流用了哪些表单。 */
class Jdy2DashboardSourceAndRerunTest extends TestCase
{
    use RefreshDatabase;

    private function flow(): DfFlow
    {
        return DfFlow::query()->create(['app_id' => 1, 'company_id' => 7, 'flow_code' => 'xj_'.substr(uniqid(), -8), 'flow_name' => 'xj', 'flow_type' => 'etl', 'status' => 1]);
    }

    private function rerun(DfFlow $flow, DfFlowRun $parent)
    {
        return $this->withHeaders(['X-Company-Id' => '7'])->postJson('/api/v1/flows/'.$flow->id.'/run-logs/'.$parent->id.'/rerun', ['app_id' => 1]);
    }

    public function test_rerun_while_pending_or_running_is_409_and_starts_nothing(): void
    {
        $flow = $this->flow();
        $run = app(FlowRunnerService::class)->createPendingMaterializeRun(1, (int) $flow->id, 'manual', 'manual', 7, null, null);
        foreach (['pending', 'running'] as $status) {
            $run->forceFill(['status' => $status])->save();
            $this->rerun($flow, $run)->assertStatus(409)->assertJsonPath('message', '当前数据流已有执行中的任务，请稍后再试');
        }
        $this->assertSame(1, DfFlowRun::query()->where('flow_id', $flow->id)->count());
    }

    public function test_second_click_at_the_same_moment_is_409_and_a_finished_one_can_run_again(): void
    {
        $flow = $this->flow();
        $run = app(FlowRunnerService::class)->createPendingMaterializeRun(1, (int) $flow->id, 'manual', 'manual', 7, null, null);
        $run->forceFill(['status' => 'success'])->save();
        $other = Cache::lock('df:rerun:'.$flow->id, 15);
        $this->assertTrue($other->get());
        $this->rerun($flow, $run)->assertStatus(409);
        $other->release();
        $this->rerun($flow, $run)->assertOk();
        $this->rerun($flow, $run)->assertOk();
    }

    public function test_source_forms_lists_every_form_once_and_keeps_unknown_ones(): void
    {
        $flow = $this->flow();
        Schema::disableForeignKeyConstraints();
        foreach ([['cube_menu', ['system_id' => 3, 'column_id' => 14]], ['cube_menu', ['system_id' => 3, 'column_id' => 14]], ['cube_menu', []], ['file', ['a' => 1]]] as $i => [$type, $config]) {
            $source = DfDataSource::query()->create(['company_id' => 7, 'app_id' => 1, 'source_code' => 'xj'.$i, 'source_name' => 's'.$i, 'source_type' => $type,
                'source_category' => 'import', 'connection_type' => 'push', 'config_json' => $config, 'status' => 1]);
            $node = DB::table('df_flow_nodes')->insertGetId(['app_id' => 1, 'flow_id' => $flow->id, 'node_code' => 'n'.$i, 'node_name' => 'n'.$i, 'node_type' => 'input']);
            $object = DB::table('df_data_source_objects')->insertGetId(['app_id' => 1, 'data_source_id' => $source->id, 'object_code' => 'o'.$i, 'object_name' => 'o', 'object_type' => 'table']);
            DB::table('df_node_input_config')->insert(['app_id' => 1, 'flow_id' => $flow->id, 'node_id' => $node, 'data_source_id' => $source->id, 'object_id' => $object]);
        }
        $this->assertSame([['system_id' => 3, 'column_id' => 14], ['system_id' => 0, 'column_id' => 0]], Jdy2FlowSourceForms::of((int) $flow->id));
        $this->assertSame([], Jdy2FlowSourceForms::of(999999));
    }

    /** 自定义页面：结果全是汇总过的，没有全部数据权限的人也能看；有一条路没经过分组就不算。 */
    public function test_all_grouped_needs_every_path_to_pass_a_grouping_node(): void
    {
        $make = function (array $types, array $edges): int {
            $flow = $this->flow();
            $ids = [];
            foreach ($types as $name => $type) {
                $ids[$name] = DB::table('df_flow_nodes')->insertGetId(['app_id' => 1, 'flow_id' => $flow->id, 'node_code' => $name, 'node_name' => $name, 'node_type' => $type]);
            }
            foreach ($edges as $i => [$a, $b]) {
                DB::table('df_flow_edges')->insert(['app_id' => 1, 'flow_id' => $flow->id, 'edge_code' => 'e'.$i, 'from_node_id' => $ids[$a], 'to_node_id' => $ids[$b]]);
            }

            return (int) $flow->id;
        };
        $base = ['i' => 'input', 'f' => 'filter', 'g' => 'aggregate', 'o' => 'output'];
        $this->assertTrue(Jdy2FlowSourceForms::allGrouped($make($base, [['i', 'f'], ['f', 'g'], ['g', 'o']])));
        $this->assertTrue(Jdy2FlowSourceForms::allGrouped($make(['i' => 'input', 'k' => 'input', 'm' => 'multi_join', 'o' => 'output'], [['i', 'm'], ['k', 'm'], ['m', 'o']])));
        $this->assertFalse(Jdy2FlowSourceForms::allGrouped($make(['i' => 'input', 'o' => 'output'], [['i', 'o']])));
        // 汇总以后又和没汇总的明细关联
        $this->assertFalse(Jdy2FlowSourceForms::allGrouped($make($base + ['k' => 'input', 'j' => 'join'], [['i', 'g'], ['g', 'j'], ['k', 'j'], ['j', 'o']])));
        $this->assertFalse(Jdy2FlowSourceForms::allGrouped(999999));
    }
}
