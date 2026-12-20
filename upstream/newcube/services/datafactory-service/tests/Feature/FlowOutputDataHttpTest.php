<?php

namespace Tests\Feature;

use App\Models\DfDataSource;
use App\Models\DfDataSourceField;
use App\Models\DfDataSourceObject;
use App\Models\DfFlow;
use App\Services\Flow\FlowOutputDataService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class FlowOutputDataHttpTest extends TestCase
{
    use RefreshDatabase;

    public function test_missing_result_table_returns_404(): void
    {
        $flow = DfFlow::query()->create([
            'app_id' => 1,
            'company_id' => 1,
            'flow_code' => 'flow_no_rt',
            'flow_name' => 'no output',
            'flow_type' => 'etl',
            'status' => 1,
        ]);

        $this->withHeaders(['X-Company-Id' => '1'])
            ->getJson('/api/v1/flows/'.$flow->id.'/output-data?app_id=1')
            ->assertStatus(404)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('message', FlowOutputDataService::UNAVAILABLE_MESSAGE);
    }

    public function test_wrong_app_id_returns_404(): void
    {
        $this->seedMinimalSource(1);
        $flowId = $this->createFlow();

        $this->withHeaders(['X-Company-Id' => '1'])
            ->getJson('/api/v1/flows/'.$flowId.'/output-data?app_id=99')
            ->assertStatus(404)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('message', "\u{6570}\u{636E}\u{6D41}\u{4E0D}\u{5B58}\u{5728}\u{6216}\u{4E0D}\u{5C5E}\u{4E8E}\u{5F53}\u{524D}\u{5E94}\u{7528}");
    }

    public function test_cross_company_returns_404(): void
    {
        $this->seedMinimalSource(1);
        $flowId = $this->createFlow();

        $this->withHeaders(['X-Company-Id' => '2'])
            ->getJson('/api/v1/flows/'.$flowId.'/output-data?app_id=1')
            ->assertStatus(404)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('message', "\u{6570}\u{636E}\u{6D41}\u{4E0D}\u{5B58}\u{5728}\u{6216}\u{4E0D}\u{5C5E}\u{4E8E}\u{5F53}\u{524D}\u{5E94}\u{7528}");
    }

    public function test_paginates_result_rows_with_display_column_names(): void
    {
        $this->seedMinimalSource(1);
        $flowId = $this->createFlow();

        $rt = DB::table('df_result_tables')->where('flow_id', $flowId)->first();
        self::assertNotNull($rt);
        $table = (string) $rt->table_name;
        self::assertTrue(Schema::hasTable($table));

        $before = (int) DB::table($table)->count();
        $now = now()->format('Y-m-d H:i:s');
        DB::table($table)->insert([
            'c1' => 'y',
            'df_created_at' => $now,
        ]);
        DB::table($table)->insert([
            'c1' => 'z',
            'df_created_at' => $now,
        ]);
        $expectedTotal = $before + 2;

        $res = $this->withHeaders(['X-Company-Id' => '1'])
            ->getJson('/api/v1/flows/'.$flowId.'/output-data?app_id=1&page=1&per_page=2');

        $res->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('data.dataset_name', 'output_dataset')
            ->assertJsonPath('data.pagination.per_page', 2)
            ->assertJsonPath('data.pagination.total', $expectedTotal);

        $columns = $res->json('data.columns');
        self::assertIsArray($columns);
        self::assertNotEmpty($columns);
        $firstName = (string) ($columns[0]['name'] ?? '');
        self::assertNotSame('', $firstName);
        // 列类型来自结果表登记，供下游按类型给出比较方式
        self::assertSame('string', (string) ($columns[0]['type'] ?? ''));

        $rows = $res->json('data.rows');
        self::assertIsArray($rows);
        self::assertCount(2, $rows);
        self::assertArrayHasKey($firstName, $rows[0]);

        $lastPage = (int) ceil($expectedTotal / 2);
        $page2 = $this->withHeaders(['X-Company-Id' => '1'])
            ->getJson('/api/v1/flows/'.$flowId.'/output-data?app_id=1&page=2&per_page=2');
        $page2->assertOk()
            ->assertJsonPath('data.pagination.current_page', min(2, $lastPage))
            ->assertJsonPath('data.pagination.last_page', $lastPage);
        self::assertNotEmpty($page2->json('data.rows'));
    }

    private function createFlow(): int
    {
        $create = $this->withHeaders(['X-Company-Id' => '1'])
            ->postJson('/api/v1/flows/save', [
                'app_id' => 1,
                'flow_name' => 'output data flow',
                'canvas_json' => null,
                'nodes' => [
                    [
                        'client_id' => 'in1',
                        'type' => 'input',
                        'name' => 'In',
                        'pos_x' => 0,
                        'pos_y' => 0,
                        'config' => [
                            'dataset_code' => 'src_out_data_test',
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
                            'output_dataset_name' => 'output_dataset',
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

    private function seedMinimalSource(int $companyId): void
    {
        $ds = DfDataSource::query()->create([
            'tenant_id' => null,
            'company_id' => $companyId,
            'app_id' => 1,
            'source_code' => 'src_out_data_test',
            'source_name' => 'Out data src',
            'source_type' => 'file',
            'source_category' => 'import',
            'connection_type' => 'push',
            'config_json' => ['sample_rows_json' => [['c1' => 'x']]],
            'status' => 1,
            'description' => null,
        ]);
        $obj = DfDataSourceObject::query()->create([
            'tenant_id' => null,
            'company_id' => $companyId,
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
            'company_id' => $companyId,
            'app_id' => 1,
            'data_source_id' => $ds->id,
            'object_id' => $obj->id,
            'field_code' => 'c1',
            'field_name' => 'C1',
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
