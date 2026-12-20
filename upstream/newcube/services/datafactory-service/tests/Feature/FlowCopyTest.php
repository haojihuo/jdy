<?php

namespace Tests\Feature;

use App\Models\DfDataSource;
use App\Models\DfDataSourceField;
use App\Models\DfDataSourceObject;
use App\Models\DfFlowEdge;
use App\Models\DfFlowNode;
use App\Models\DfNodeOutputConfig;
use App\Services\Flow\FlowCanvasLoadService;
use App\Services\Flow\FlowCanvasSaveService;
use App\Services\Flow\FlowCopyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FlowCopyTest extends TestCase
{
    use RefreshDatabase;

    public function test_copy_flow_duplicates_graph_and_resets_publish(): void
    {
        $this->seedMinimalSource();

        $svc = app(FlowCanvasSaveService::class);
        $saved = $svc->save([
            'app_id' => 1,
            'flow_name' => '源数据流',
            'canvas_json' => ['zoom' => 1, 'pan' => ['x' => 0, 'y' => 0]],
            'nodes' => [
                [
                    'client_id' => 'in_alpha',
                    'type' => 'input',
                    'name' => 'In',
                    'pos_x' => 10,
                    'pos_y' => 20,
                    'config' => [
                        'dataset_code' => 'src_pub_test',
                        'select_field_codes' => ['col_a'],
                    ],
                ],
                [
                    'client_id' => 'out_alpha',
                    'type' => 'output',
                    'name' => 'Out',
                    'pos_x' => 100,
                    'pos_y' => 20,
                    'config' => [
                        'output_dataset_name' => '结果集A',
                        'target_table_name' => 'df_rt_copy_src_only',
                        'output_visible_fields' => ['col_a'],
                    ],
                ],
            ],
            'edges' => [
                ['client_id' => 'edge1', 'from_client_id' => 'in_alpha', 'to_client_id' => 'out_alpha'],
            ],
        ]);

        $srcId = (int) $saved['flow_id'];
        DB::table('df_flows')->where('id', $srcId)->update([
            'publish_status' => 1,
            'publish_version' => 3,
            'published_at' => now(),
            'last_run_time' => now(),
            'last_run_status' => 'success',
        ]);

        $beforeRt = DB::table('df_result_tables')->where('flow_id', $srcId)->count();

        $copySvc = app(FlowCopyService::class);
        $newFlow = $copySvc->copy(1, $srcId, 99);

        self::assertNotSame($srcId, (int) $newFlow->id);
        self::assertSame('源数据流_副本', $newFlow->flow_name);
        self::assertSame(0, (int) ($newFlow->publish_status ?? 0));
        self::assertSame(0, (int) ($newFlow->publish_version ?? 0));
        self::assertNull($newFlow->published_at);
        self::assertNull($newFlow->last_run_time);
        self::assertNull($newFlow->last_run_status);

        $newNodes = DfFlowNode::query()->where('flow_id', $newFlow->id)->orderBy('sort_no')->get();
        self::assertCount(2, $newNodes);
        self::assertNotSame('in_alpha', $newNodes[0]->node_code);
        self::assertNotSame('out_alpha', $newNodes[1]->node_code);

        $edges = DfFlowEdge::query()->where('flow_id', $newFlow->id)->get();
        self::assertCount(1, $edges);

        $outCfg = DfNodeOutputConfig::query()->where('flow_id', $newFlow->id)->first();
        self::assertNotNull($outCfg);
        self::assertNull($outCfg->target_table_name);

        $outNodeRow = DfFlowNode::query()->where('flow_id', $newFlow->id)->where('node_type', 'output')->first();
        self::assertNotNull($outNodeRow);
        $nodeCfg = $outNodeRow->config_json;
        self::assertIsArray($nodeCfg);
        self::assertArrayNotHasKey('target_table_name', $nodeCfg);
        self::assertArrayNotHasKey('targetTableName', $nodeCfg);

        $afterRt = DB::table('df_result_tables')->where('flow_id', $newFlow->id)->count();
        self::assertSame(0, $afterRt);
        self::assertSame($beforeRt, DB::table('df_result_tables')->where('flow_id', $srcId)->count());

        $loaded = app(FlowCanvasLoadService::class)->loadForEdit(1, (int) $newFlow->id);
        self::assertSame((int) $newFlow->id, $loaded['flow_id']);
        self::assertCount(2, $loaded['nodes']);
        self::assertCount(1, $loaded['edges']);
        self::assertSame(0, $loaded['publish_status']);

        $outFromApi = collect($loaded['nodes'])->firstWhere('type', 'output');
        self::assertIsArray($outFromApi);
        self::assertArrayNotHasKey('target_table_name', $outFromApi['config'] ?? []);

        // 复制后按拉流结果再保存，不得复用旧物理表名触发 uk_df_result_tables_table_name
        $roundTrip = $svc->save([
            'app_id' => 1,
            'flow_id' => (int) $newFlow->id,
            'flow_name' => $loaded['flow_name'],
            'canvas_json' => $loaded['canvas_json'],
            'nodes' => array_map(static function (array $n): array {
                return [
                    'client_id' => (string) $n['client_id'],
                    'type' => (string) $n['type'],
                    'name' => (string) $n['name'],
                    'pos_x' => (float) ($n['pos_x'] ?? 0),
                    'pos_y' => (float) ($n['pos_y'] ?? 0),
                    'config' => is_array($n['config'] ?? null) ? $n['config'] : [],
                ];
            }, $loaded['nodes']),
            'edges' => array_map(static function (array $e): array {
                $row = [
                    'from_client_id' => (string) $e['from_client_id'],
                    'to_client_id' => (string) $e['to_client_id'],
                ];
                if (! empty($e['client_id'])) {
                    $row['client_id'] = (string) $e['client_id'];
                }

                return $row;
            }, $loaded['edges']),
        ]);
        self::assertSame((int) $newFlow->id, (int) $roundTrip['flow_id']);
    }

    public function test_copy_flow_respects_custom_name(): void
    {
        $this->seedMinimalSource();

        $svc = app(FlowCanvasSaveService::class);
        $saved = $svc->save([
            'app_id' => 1,
            'flow_name' => '源',
            'canvas_json' => ['zoom' => 1, 'pan' => ['x' => 0, 'y' => 0]],
            'nodes' => [
                [
                    'client_id' => 'in_only',
                    'type' => 'input',
                    'name' => 'In',
                    'pos_x' => 0,
                    'pos_y' => 0,
                    'config' => [
                        'dataset_code' => 'src_pub_test',
                        'select_field_codes' => ['col_a'],
                    ],
                ],
            ],
            'edges' => [],
        ]);

        $srcId = (int) $saved['flow_id'];
        $copySvc = app(FlowCopyService::class);
        $newFlow = $copySvc->copy(1, $srcId, 99, '  自定义标题某某  ');

        self::assertSame('自定义标题某某', $newFlow->flow_name);
    }

    private function seedMinimalSource(): void
    {
        $ds = DfDataSource::query()->create([
            'tenant_id' => null,
            'app_id' => 1,
            'source_code' => 'src_pub_test',
            'source_name' => 'Pub src',
            'source_type' => 'file',
            'source_category' => 'import',
            'connection_type' => 'push',
            'config_json' => [],
            'status' => 1,
            'description' => null,
        ]);
        $obj = DfDataSourceObject::query()->create([
            'tenant_id' => null,
            'app_id' => 1,
            'data_source_id' => $ds->id,
            'object_code' => 'o1',
            'object_name' => 'o1',
            'object_type' => 'file_sheet',
            'origin_name' => 'o1',
            'schema_name' => null,
            'primary_key_json' => null,
            'extra_json' => null,
            'status' => 1,
            'created_by' => null,
            'updated_by' => null,
        ]);
        DfDataSourceField::query()->create([
            'tenant_id' => null,
            'app_id' => 1,
            'data_source_id' => $ds->id,
            'object_id' => $obj->id,
            'field_code' => 'col_a',
            'field_name' => 'Col A',
            'field_type' => 'string',
            'field_length' => null,
            'field_scale' => null,
            'is_nullable' => 1,
            'is_primary_key' => 0,
            'is_partition_key' => 0,
            'default_value' => null,
            'sort_no' => 1,
            'status' => 1,
            'created_by' => null,
            'updated_by' => null,
        ]);
    }
}
