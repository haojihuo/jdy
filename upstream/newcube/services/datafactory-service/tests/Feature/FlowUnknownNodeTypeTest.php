<?php

namespace Tests\Feature;

use App\Models\DfDataSource;
use App\Models\DfDataSourceField;
use App\Models\DfDataSourceObject;
use App\Models\DfFileImportJob;
use App\Models\DfFlowNode;
use App\Services\Flow\FlowCanvasLoadService;
use App\Services\Flow\FlowCanvasSaveService;
use App\Services\Flow\FlowGraphPublishValidator;
use App\Services\Flow\OutputPreviewShapeBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class FlowUnknownNodeTypeTest extends TestCase
{
    use RefreshDatabase;

    public function test_save_rejects_unknown_and_typo_node_types(): void
    {
        $this->seedSource('src_unk_save');
        foreach (['__df_unknown_node__', 'filter_typo'] as $bad) {
            try {
                app(FlowCanvasSaveService::class)->save($this->linearPayload('src_unk_save', $bad, 'Ghost'));
                self::fail('expected ValidationException for '.$bad);
            } catch (ValidationException $e) {
                $flat = implode(' ', \Illuminate\Support\Arr::flatten($e->errors()));
                self::assertStringContainsString("\u{7c7b}\u{578b}\u{4e0d}\u{53d7}\u{652f}\u{6301}", $flat);
                self::assertStringContainsString($bad, $flat);
            }
        }
        self::assertSame(0, DfFlowNode::query()->whereIn('node_type', ['__df_unknown_node__', 'filter_typo', 'filter'])->count());
    }

    public function test_save_accepts_field_alias_and_canonical_types(): void
    {
        $this->seedSource('src_unk_ok');
        foreach (['field', 'filter', 'join', 'union'] as $type) {
            if ($type === 'join' || $type === 'union') {
                $this->seedSource('src_unk_ok_b');
                $saved = app(FlowCanvasSaveService::class)->save($this->twoInputPayload('src_unk_ok', 'src_unk_ok_b', $type));
            } else {
                $saved = app(FlowCanvasSaveService::class)->save($this->linearPayload('src_unk_ok', $type, 'N'));
            }
            self::assertGreaterThan(0, (int) $saved['flow_id']);
            self::assertTrue(
                DfFlowNode::query()->where('flow_id', $saved['flow_id'])->where('node_type', $type)->exists()
            );
        }
    }

    public function test_http_save_rejects_missing_null_empty_and_unknown_types(): void
    {
        $this->seedSource('src_unk_http');
        $base = $this->linearPayload('src_unk_http', 'filter', 'N');

        $missing = $base;
        unset($missing['nodes'][1]['type']);
        $this->withHeaders(['X-Company-Id' => '1'])
            ->postJson('/api/v1/flows/save', $missing)
            ->assertStatus(422);

        $nullType = $base;
        $nullType['nodes'][1]['type'] = null;
        $this->withHeaders(['X-Company-Id' => '1'])
            ->postJson('/api/v1/flows/save', $nullType)
            ->assertStatus(422);

        $empty = $base;
        $empty['nodes'][1]['type'] = '';
        $this->withHeaders(['X-Company-Id' => '1'])
            ->postJson('/api/v1/flows/save', $empty)
            ->assertStatus(422);

        $unknown = $base;
        $unknown['nodes'][1]['type'] = '__df_unknown_node__';
        $this->withHeaders(['X-Company-Id' => '1'])
            ->postJson('/api/v1/flows/save', $unknown)
            ->assertStatus(422);

        $fieldOk = $base;
        $fieldOk['nodes'][1]['type'] = 'field';
        $this->withHeaders(['X-Company-Id' => '1'])
            ->postJson('/api/v1/flows/save', $fieldOk)
            ->assertOk();
    }

    public function test_load_keeps_historical_unknown_type(): void
    {
        $this->seedSource('src_unk_load');
        $saved = app(FlowCanvasSaveService::class)->save($this->linearPayload('src_unk_load', 'filter', 'Ghost'));
        DfFlowNode::query()
            ->where('flow_id', $saved['flow_id'])
            ->where('node_type', 'filter')
            ->update(['node_type' => '__df_unknown_node__']);

        $loaded = app(FlowCanvasLoadService::class)->loadForEdit(1, (int) $saved['flow_id']);
        $mid = collect($loaded['nodes'])->firstWhere('client_id', 'mid1');
        self::assertSame('__df_unknown_node__', $mid['type'] ?? null);
        self::assertNotSame('filter', $mid['type'] ?? null);
    }

    public function test_publish_rejects_historical_unknown_with_explicit_message(): void
    {
        $this->seedSource('src_unk_pub');
        $saved = app(FlowCanvasSaveService::class)->save($this->linearPayload('src_unk_pub', 'filter', 'Ghost'));
        DfFlowNode::query()
            ->where('flow_id', $saved['flow_id'])
            ->where('node_type', 'filter')
            ->update(['node_type' => '__df_unknown_node__']);

        try {
            app(FlowGraphPublishValidator::class)->validate(1, (int) $saved['flow_id']);
            self::fail('expected ValidationException');
        } catch (ValidationException $e) {
            $flat = implode(' ', \Illuminate\Support\Arr::flatten($e->errors()));
            self::assertStringContainsString("\u{7c7b}\u{578b}\u{4e0d}\u{53d7}\u{652f}\u{6301}", $flat);
            self::assertStringContainsString('__df_unknown_node__', $flat);
            self::assertStringNotContainsString("\u{8f93}\u{51fa}\u{5b57}\u{6bb5}\u{65e0}\u{6cd5}\u{4ece}\u{4e0a}\u{6e38}\u{63a8}\u{5bfc}", $flat);
        }
    }

    public function test_runtime_fail_fast_on_historical_unknown(): void
    {
        $this->seedSource('src_unk_rt');
        $saved = app(FlowCanvasSaveService::class)->save($this->linearPayload('src_unk_rt', 'filter', 'Ghost'));
        DfFlowNode::query()
            ->where('flow_id', $saved['flow_id'])
            ->where('node_type', 'filter')
            ->update(['node_type' => '__df_unknown_node__']);
        $outId = (int) DfFlowNode::query()
            ->where('flow_id', $saved['flow_id'])
            ->where('node_type', 'output')
            ->value('id');

        try {
            app(OutputPreviewShapeBuilder::class)->buildForOutputNode(1, (int) $saved['flow_id'], $outId, null);
            self::fail('expected ValidationException');
        } catch (ValidationException $e) {
            $flat = implode(' ', \Illuminate\Support\Arr::flatten($e->errors()));
            self::assertStringContainsString("\u{7c7b}\u{578b}\u{4e0d}\u{53d7}\u{652f}\u{6301}", $flat);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function linearPayload(string $source, string $midType, string $midName): array
    {
        return [
            'app_id' => 1,
            'flow_name' => 'unk_'.$midType,
            'canvas_json' => null,
            'nodes' => [
                [
                    'client_id' => 'in1',
                    'type' => 'input',
                    'name' => 'In',
                    'pos_x' => 0,
                    'pos_y' => 0,
                    'config' => ['dataset_code' => $source, 'select_field_codes' => []],
                ],
                [
                    'client_id' => 'mid1',
                    'type' => $midType,
                    'name' => $midName,
                    'pos_x' => 1,
                    'pos_y' => 0,
                    'config' => [
                        'selected_fields' => [
                            [
                                'field_code' => 'c1',
                                'name' => 'C1',
                                'type' => 'string',
                                'enabled' => true,
                                'source_column' => 'C1',
                                'sort_order' => 0,
                            ],
                        ],
                        'formula_fields' => [],
                        'filters' => ['logic' => 'AND', 'children' => []],
                    ],
                ],
                [
                    'client_id' => 'out1',
                    'type' => 'output',
                    'name' => 'Out',
                    'pos_x' => 2,
                    'pos_y' => 0,
                    'config' => [
                        'output_visible_fields' => [],
                        'output_dataset_name' => 'unk_out',
                        'target_table_name' => 'df_rt_unk_'.substr(md5($midType), 0, 8),
                    ],
                ],
            ],
            'edges' => [
                ['from_client_id' => 'in1', 'to_client_id' => 'mid1'],
                ['from_client_id' => 'mid1', 'to_client_id' => 'out1'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function twoInputPayload(string $left, string $right, string $midType): array
    {
        $midConfig = $midType === 'join'
            ? [
                'join_type' => 'inner',
                'join_conditions' => [['leftField' => 'C1', 'rightField' => 'C1']],
                'join_visible_fields' => [],
            ]
            : [
                'result_fields' => [['output_name' => 'C1']],
                'source_mappings' => [['output_name' => 'C1', 'sources' => ['C1', 'C1']]],
            ];

        return [
            'app_id' => 1,
            'flow_name' => 'unk_two_'.$midType,
            'canvas_json' => null,
            'nodes' => [
                [
                    'client_id' => 'in1',
                    'type' => 'input',
                    'name' => 'L',
                    'pos_x' => 0,
                    'pos_y' => 0,
                    'config' => ['dataset_code' => $left, 'select_field_codes' => []],
                ],
                [
                    'client_id' => 'in2',
                    'type' => 'input',
                    'name' => 'R',
                    'pos_x' => 0,
                    'pos_y' => 1,
                    'config' => ['dataset_code' => $right, 'select_field_codes' => []],
                ],
                [
                    'client_id' => 'mid1',
                    'type' => $midType,
                    'name' => 'Mid',
                    'pos_x' => 1,
                    'pos_y' => 0,
                    'config' => $midConfig,
                ],
                [
                    'client_id' => 'out1',
                    'type' => 'output',
                    'name' => 'Out',
                    'pos_x' => 2,
                    'pos_y' => 0,
                    'config' => ['output_visible_fields' => [], 'output_dataset_name' => 'two_out'],
                ],
            ],
            'edges' => [
                ['from_client_id' => 'in1', 'to_client_id' => 'mid1'],
                ['from_client_id' => 'in2', 'to_client_id' => 'mid1'],
                ['from_client_id' => 'mid1', 'to_client_id' => 'out1'],
            ],
        ];
    }

    private function seedSource(string $code): void
    {
        if (DfDataSource::query()->where('source_code', $code)->exists()) {
            return;
        }
        $ds = DfDataSource::query()->create([
            'tenant_id' => null,
            'company_id' => 1,
            'app_id' => 1,
            'source_code' => $code,
            'source_name' => $code,
            'source_type' => 'file',
            'source_category' => 'import',
            'connection_type' => 'push',
            'config_json' => [],
            'status' => 1,
        ]);
        $obj = DfDataSourceObject::query()->create([
            'tenant_id' => null,
            'company_id' => 1,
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
        ]);
        DfDataSourceField::query()->create([
            'tenant_id' => null,
            'app_id' => 1,
            'data_source_id' => $ds->id,
            'object_id' => $obj->id,
            'field_code' => 'c1',
            'field_name' => 'C1',
            'field_type' => 'string',
            'is_nullable' => 1,
            'is_primary_key' => 0,
            'is_partition_key' => 0,
            'sort_no' => 1,
            'status' => 1,
        ]);
        $job = DfFileImportJob::query()->create([
            'tenant_id' => null,
            'app_id' => 1,
            'data_source_id' => $ds->id,
            'job_no' => 'job_'.$code,
            'import_type' => 'csv',
            'file_name' => 't.csv',
            'file_ext' => 'csv',
            'mime_type' => 'text/csv',
            'file_size' => 1,
            'storage_disk' => 'local',
            'storage_path' => '/dev/null',
            'parse_status' => 'success',
            'parsed_rows' => 1,
            'sample_rows_json' => [['C1' => 'x']],
            'parsed_at' => now(),
        ]);
        $ds->config_json = ['active_import_job_id' => (int) $job->id];
        $ds->save();
    }
}
