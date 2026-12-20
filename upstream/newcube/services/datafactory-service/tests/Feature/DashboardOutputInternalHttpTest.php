<?php

namespace Tests\Feature;

use App\Models\DfDataSource;
use App\Models\DfDataSourceField;
use App\Models\DfDataSourceObject;
use App\Models\DfFlow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * 仪表盘内部取数接口：数据流列表 / 字段 schema / 行查询（latest_n）/ 字段去重。
 */
class DashboardOutputInternalHttpTest extends TestCase
{
    use RefreshDatabase;

    private const FLOWS_URL = '/api/v1/internal/data-factory/dashboard-query/flows';

    private const ROWS_URL = '/api/v1/internal/data-factory/dashboard-query/rows';

    private const DISTINCT_URL = '/api/v1/internal/data-factory/dashboard-query/field-distinct';

    public function test_unpublished_flow_is_not_listed_and_rejected(): void
    {
        $flowId = $this->createFlow();

        $this->headers()->getJson(self::FLOWS_URL.'?app_id=1')
            ->assertOk()
            ->assertJsonPath('items', []);

        $this->headers()->postJson(self::ROWS_URL, ['app_id' => 1, 'flow_id' => $flowId])
            ->assertStatus(409)
            ->assertJsonPath('code', 'DATA_FACTORY_OUTPUT_UNAVAILABLE');
    }

    public function test_published_flow_exposes_fields_and_rows_keyed_by_field_code(): void
    {
        $flowId = $this->createPublishedFlow();
        $this->seedRows($flowId, [
            ['c1' => 'alpha', 'created' => '2026-01-01 10:00:00'],
            ['c1' => 'beta', 'created' => '2026-01-02 10:00:00'],
            ['c1' => 'gamma', 'created' => '2026-01-03 10:00:00'],
        ]);

        $this->headers()->getJson(self::FLOWS_URL.'?app_id=1')
            ->assertOk()
            ->assertJsonPath('items.0.flow_id', $flowId)
            ->assertJsonPath('items.0.status', 'ready');

        $fields = $this->headers()
            ->getJson('/api/v1/internal/data-factory/dashboard-query/flows/'.$flowId.'/fields?app_id=1')
            ->assertOk()
            ->json('fields');

        self::assertIsArray($fields);
        $codes = array_column($fields, 'field_code');
        self::assertContains('c1', $codes);
        self::assertNotContains('df_created_at', $codes);
        self::assertNotContains('id', $codes);

        $rows = $this->headers()->postJson(self::ROWS_URL, [
            'app_id' => 1,
            'flow_id' => $flowId,
            'field_codes' => ['c1'],
        ])->assertOk()->json('items');

        self::assertNotEmpty($rows);
        // 行以 field_code 为 key，不以 field_name 为 key
        self::assertArrayHasKey('c1', $rows[0]);
        self::assertArrayNotHasKey('C1', $rows[0]);
    }

    public function test_latest_n_takes_newest_rows_then_applies_display_sort(): void
    {
        $flowId = $this->createPublishedFlow();
        $this->truncateResultTable($flowId);
        $this->seedRows($flowId, [
            ['c1' => 'old', 'created' => '2026-01-01 10:00:00'],
            ['c1' => 'mid', 'created' => '2026-01-02 10:00:00'],
            ['c1' => 'new', 'created' => '2026-01-03 10:00:00'],
        ]);

        $res = $this->headers()->postJson(self::ROWS_URL, [
            'app_id' => 1,
            'flow_id' => $flowId,
            'field_codes' => ['c1'],
            'latest_n' => 2,
            'sort_field' => 'c1',
            'sort_order' => 'asc',
        ])->assertOk();

        $res->assertJsonPath('total', 2)->assertJsonPath('has_more', false);
        // 先按 df_created_at DESC 取最新 2 条（mid/new），再按 c1 升序展示
        self::assertSame(['mid', 'new'], array_column($res->json('items'), 'c1'));
    }

    public function test_filters_are_applied_server_side(): void
    {
        $flowId = $this->createPublishedFlow();
        $this->truncateResultTable($flowId);
        $this->seedRows($flowId, [
            ['c1' => 'keep', 'created' => '2026-01-01 10:00:00'],
            ['c1' => 'drop', 'created' => '2026-01-02 10:00:00'],
        ]);

        $items = $this->headers()->postJson(self::ROWS_URL, [
            'app_id' => 1,
            'flow_id' => $flowId,
            'field_codes' => ['c1'],
            'filters' => [['field_code' => 'c1', 'operator' => 'eq', 'value' => 'keep']],
        ])->assertOk()->json('items');

        self::assertSame(['keep'], array_column($items, 'c1'));
    }

    public function test_field_distinct_returns_deduped_values(): void
    {
        $flowId = $this->createPublishedFlow();
        $this->truncateResultTable($flowId);
        $this->seedRows($flowId, [
            ['c1' => 'a', 'created' => '2026-01-01 10:00:00'],
            ['c1' => 'a', 'created' => '2026-01-02 10:00:00'],
            ['c1' => 'b', 'created' => '2026-01-03 10:00:00'],
        ]);

        $rows = $this->headers()->postJson(self::DISTINCT_URL, [
            'app_id' => 1,
            'flow_id' => $flowId,
            'field_codes' => ['c1'],
        ])->assertOk()->json('rows');

        self::assertSame([['c1' => 'a'], ['c1' => 'b']], $rows);
    }

    public function test_unknown_field_code_is_rejected(): void
    {
        $flowId = $this->createPublishedFlow();

        $this->headers()->postJson(self::ROWS_URL, [
            'app_id' => 1,
            'flow_id' => $flowId,
            'field_codes' => ['not_a_column'],
        ])->assertStatus(422);

        $this->headers()->postJson(self::ROWS_URL, [
            'app_id' => 1,
            'flow_id' => $flowId,
            'filters' => [['field_code' => 'not_a_column', 'operator' => 'eq', 'value' => 'x']],
        ])->assertStatus(422);
    }

    public function test_cross_company_and_cross_app_are_rejected(): void
    {
        $flowId = $this->createPublishedFlow();

        $this->withHeaders(['X-Company-Id' => '2'])
            ->postJson(self::ROWS_URL, ['app_id' => 1, 'flow_id' => $flowId])
            ->assertStatus(409);

        $this->headers()
            ->postJson(self::ROWS_URL, ['app_id' => 99, 'flow_id' => $flowId])
            ->assertStatus(409);
    }

    private function headers(): TestResponse|\Illuminate\Foundation\Testing\TestCase|static
    {
        return $this->withHeaders(['X-Company-Id' => '1']);
    }

    private function createPublishedFlow(): int
    {
        $flowId = $this->createFlow();
        $this->headers()->postJson('/api/v1/flows/'.$flowId.'/publish', ['app_id' => 1])->assertOk();
        DfFlow::query()->where('id', $flowId)->update(['publish_status' => 1]);
        // 物化登记时间：列表与查询都要求「最近一次成功物化结果」
        DB::table('df_result_tables')
            ->where('flow_id', $flowId)
            ->update(['last_update_time' => '2026-01-03 12:00:00', 'status' => 1]);

        return $flowId;
    }

    private function resultTableName(int $flowId): string
    {
        $rt = DB::table('df_result_tables')->where('flow_id', $flowId)->first();
        self::assertNotNull($rt);

        return (string) $rt->table_name;
    }

    private function truncateResultTable(int $flowId): void
    {
        DB::table($this->resultTableName($flowId))->delete();
    }

    /**
     * @param  list<array{c1: string, created: string}>  $rows
     */
    private function seedRows(int $flowId, array $rows): void
    {
        $table = $this->resultTableName($flowId);
        foreach ($rows as $row) {
            DB::table($table)->insert([
                'c1' => $row['c1'],
                'df_created_at' => $row['created'],
            ]);
        }
    }

    private function createFlow(): int
    {
        $this->seedMinimalSource();

        $create = $this->headers()->postJson('/api/v1/flows/save', [
            'app_id' => 1,
            'flow_name' => 'dashboard output flow',
            'canvas_json' => null,
            'nodes' => [
                [
                    'client_id' => 'in1',
                    'type' => 'input',
                    'name' => 'In',
                    'pos_x' => 0,
                    'pos_y' => 0,
                    'config' => [
                        'dataset_code' => 'src_dashboard_out_test',
                        'select_field_codes' => ['c1'],
                    ],
                ],
                [
                    'client_id' => 'out1',
                    'type' => 'output',
                    'name' => 'Out',
                    'pos_x' => 1,
                    'pos_y' => 0,
                    'config' => [
                        'output_dataset_name' => 'dashboard_output',
                        'output_visible_fields' => ['c1'],
                    ],
                ],
            ],
            'edges' => [
                ['from_client_id' => 'in1', 'to_client_id' => 'out1'],
            ],
        ]);
        $create->assertOk();

        return (int) $create->json('data.flow_id');
    }

    private function seedMinimalSource(): void
    {
        if (DfDataSource::query()->where('source_code', 'src_dashboard_out_test')->exists()) {
            return;
        }

        $ds = DfDataSource::query()->create([
            'tenant_id' => null,
            'company_id' => 1,
            'app_id' => 1,
            'source_code' => 'src_dashboard_out_test',
            'source_name' => 'Dashboard out src',
            'source_type' => 'file',
            'source_category' => 'import',
            'connection_type' => 'push',
            'config_json' => ['sample_rows_json' => [['c1' => 'x']]],
            'status' => 1,
            'description' => null,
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
            'company_id' => 1,
            'app_id' => 1,
            'data_source_id' => $ds->id,
            'object_id' => $obj->id,
            'field_code' => 'c1',
            // 文件源预览 key = field_name；须与 output_visible_fields / sample_rows 的 c1 对齐
            'field_name' => 'c1',
            'field_type' => 'string',
            'field_length' => null,
            'field_scale' => null,
            'is_nullable' => 1,
            'is_primary_key' => 0,
            'is_partition_key' => 0,
            'default_value' => null,
            'sort_no' => 1,
            'status' => 1,
        ]);
    }
}
