<?php

namespace Tests\Feature;

use App\Models\DfDataSource;
use App\Models\DfDataSourceField;
use App\Models\DfDataSourceObject;
use App\Models\DfFileImportJob;
use App\Services\Flow\FlowCanvasSaveService;
use App\Services\Flow\FlowOutputMaterializeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class FlowOutputTypedDdlTest extends TestCase
{
    use RefreshDatabase;

    public function test_file_default_and_varchar_source_create_varchar_255(): void
    {
        $this->seedSource('src_typed_file', [
            ['col_a', 'Name', 'string'],
            ['col_b', 'Note', 'varchar'],
        ], [['Name' => 'Ann', 'Note' => 'x']]);
        $table = 'df_rt_typed_file';
        $this->saveInputOutput('src_typed_file', $table, 'file_typed');

        self::assertTrue(Schema::hasTable($table));
        self::assertSame('varchar(255)', $this->columnType($table, 'name'));
        self::assertSame('varchar(255)', $this->columnType($table, 'note'));

        $rt = DB::table('df_result_tables')->where('table_name', $table)->first();
        self::assertNotNull($rt);
        $fields = DB::table('df_result_table_fields')->where('result_table_id', $rt->id)->orderBy('sort_no')->get();
        self::assertSame('string', (string) $fields[0]->field_type);
        self::assertSame('varchar(255)', (string) $fields[0]->mysql_type);
    }

    public function test_cube_date_and_db_decimal_column_types(): void
    {
        $this->seedSource('src_typed_cube', [
            ['happen_at', 'Happen', 'date'],
            ['amount', 'Amount', 'decimal'],
        ], [['Happen' => '2026-01-02', 'Amount' => '12.5']]);
        $table = 'df_rt_typed_cube_db';
        $this->saveInputOutput('src_typed_cube', $table, 'cube_db_typed');

        self::assertSame('date', $this->columnType($table, 'happen'));
        $amountType = $this->columnType($table, 'amount');
        self::assertTrue(str_starts_with($amountType, 'decimal(18,4)'), $amountType);

        $rt = DB::table('df_result_tables')->where('table_name', $table)->first();
        $byCode = DB::table('df_result_table_fields')->where('result_table_id', $rt->id)->get()->keyBy('field_code');
        self::assertSame('date', (string) $byCode['happen']->field_type);
        self::assertSame('number', (string) $byCode['amount']->field_type);
        self::assertSame('happen_at', (string) $byCode['happen']->source_expr);
    }

    public function test_high_risk_scalar_types_create_matching_ddl(): void
    {
        $this->seedSource('src_high_risk_types', [
            ['amt', 'Amt', 'decimal'],
            ['qty', 'Qty', 'integer'],
            ['happen_at', 'HappenAt', 'date'],
            ['happen_ts', 'HappenTs', 'datetime'],
            ['big_id', 'BigId', 'integer'],
            ['extra', 'Extra', 'json'],
        ], [
            [
                'Amt' => '12.50',
                'Qty' => 0,
                'HappenAt' => '2026-01-02',
                'HappenTs' => '2026-01-02 15:04:05',
                'BigId' => '9007199254740993',
                'Extra' => '{"k":1}',
            ],
        ]);
        $table = 'df_rt_high_risk_types';
        $this->saveInputOutput('src_high_risk_types', $table, 'high_risk_types');

        self::assertTrue(str_starts_with($this->columnType($table, 'amt'), 'decimal(18,4)'));
        self::assertSame('bigint', $this->columnType($table, 'qty'));
        self::assertSame('date', $this->columnType($table, 'happenat'));
        self::assertSame('datetime', $this->columnType($table, 'happents'));
        self::assertSame('bigint', $this->columnType($table, 'bigid'));
        self::assertSame('json', $this->columnType($table, 'extra'));
    }

    public function test_column_setting_decimal_overrides_upstream_string(): void
    {
        $this->seedSource('src_typed_clean', [
            ['amt', 'Amt', 'string'],
        ], [['Amt' => '3.14']]);
        $table = 'df_rt_typed_clean';
        $svc = app(FlowCanvasSaveService::class);
        $svc->save([
            'app_id' => 1,
            'flow_name' => 'clean_typed',
            'canvas_json' => null,
            'nodes' => [
                [
                    'client_id' => 'in1',
                    'type' => 'input',
                    'name' => 'In',
                    'pos_x' => 0,
                    'pos_y' => 0,
                    'config' => ['dataset_code' => 'src_typed_clean', 'select_field_codes' => []],
                ],
                [
                    'client_id' => 'cl1',
                    'type' => 'filter',
                    'name' => 'Clean',
                    'pos_x' => 1,
                    'pos_y' => 0,
                    'config' => [
                        'selected_fields' => [
                            [
                                'field_code' => 'amt',
                                'name' => 'Amt',
                                'type' => 'decimal',
                                'enabled' => true,
                                'source_column' => 'Amt',
                            ],
                        ],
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
                        'target_table_name' => $table,
                    ],
                ],
            ],
            'edges' => [
                ['from_client_id' => 'in1', 'to_client_id' => 'cl1'],
                ['from_client_id' => 'cl1', 'to_client_id' => 'out1'],
            ],
        ]);

        $amtType = $this->columnType($table, 'amt');
        self::assertTrue(str_starts_with($amtType, 'decimal(18,4)'), $amtType);
    }

    public function test_aggregate_count_is_bigint_and_sum_is_decimal(): void
    {
        $this->seedSource('src_typed_agg', [
            ['col_a', 'Col A', 'string'],
            ['col_b', 'Col B', 'number'],
        ], [
            ['Col A' => 'g1', 'Col B' => 10],
            ['Col A' => 'g1', 'Col B' => 20],
        ]);
        $table = 'df_rt_typed_agg';
        $svc = app(FlowCanvasSaveService::class);
        $saved = $svc->save([
            'app_id' => 1,
            'flow_name' => 'agg_typed',
            'canvas_json' => null,
            'nodes' => [
                [
                    'client_id' => 'in1',
                    'type' => 'input',
                    'name' => 'In',
                    'pos_x' => 0,
                    'pos_y' => 0,
                    'config' => ['dataset_code' => 'src_typed_agg', 'select_field_codes' => []],
                ],
                [
                    'client_id' => 'agg1',
                    'type' => 'aggregate',
                    'name' => 'Agg',
                    'pos_x' => 1,
                    'pos_y' => 0,
                    'config' => [
                        'groupFields' => [
                            ['fieldCode' => 'col_a', 'fieldName' => 'Col A', 'fieldType' => 'string', 'sortOrder' => 0],
                        ],
                        'metrics' => [
                            [
                                'fieldCode' => 'col_b',
                                'fieldName' => 'Col B',
                                'fieldType' => 'number',
                                'aggregateFunc' => 'count',
                                'aliasCode' => 'cnt_b',
                                'aliasName' => 'Cnt',
                                'sortOrder' => 0,
                            ],
                            [
                                'fieldCode' => 'col_b',
                                'fieldName' => 'Col B',
                                'fieldType' => 'number',
                                'aggregateFunc' => 'sum',
                                'aliasCode' => 'sum_b',
                                'aliasName' => 'SumB',
                                'sortOrder' => 1,
                            ],
                        ],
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
                        'target_table_name' => $table,
                    ],
                ],
            ],
            'edges' => [
                ['from_client_id' => 'in1', 'to_client_id' => 'agg1'],
                ['from_client_id' => 'agg1', 'to_client_id' => 'out1'],
            ],
        ]);

        self::assertTrue(str_contains($this->columnType($table, 'cnt'), 'bigint'));
        self::assertTrue(str_starts_with($this->columnType($table, 'sumb'), 'decimal(18,4)'));

        $mat = app(FlowOutputMaterializeService::class)->materialize(1, (int) $saved['flow_id']);
        self::assertSame($table, $mat['table']);
        self::assertGreaterThan(0, $mat['inserted']);
        $row = DB::table($table)->first();
        self::assertNotNull($row);
        self::assertSame('2', (string) $row->cnt);
    }

    public function test_code_like_student_id_stays_varchar_even_if_integer(): void
    {
        $stu = "\u{5b66}\u{53f7}";
        $this->seedSource('src_typed_code', [
            ['sid', $stu, 'integer'],
        ], [[$stu => '001']]);
        $table = 'df_rt_typed_code';
        $this->saveInputOutput('src_typed_code', $table, 'code_typed');
        self::assertTrue(Schema::hasColumn($table, 'c_0'));
        self::assertSame('varchar(255)', $this->columnType($table, 'c_0'));
    }

    public function test_materialize_rebuilds_column_type_and_nulls_illegal_values(): void
    {
        $this->seedSource('src_typed_rebuild', [
            ['qty', 'Qty', 'string'],
        ], [['Qty' => 'not-a-number']]);
        $table = 'df_rt_typed_rebuild';
        $saved = $this->saveInputOutput('src_typed_rebuild', $table, 'rebuild_typed');
        self::assertSame('varchar(255)', $this->columnType($table, 'qty'));

        DfDataSourceField::query()->where('field_code', 'qty')->update(['field_type' => 'integer']);

        Log::spy();
        $mat = app(FlowOutputMaterializeService::class)->materialize(1, (int) $saved['flow_id']);
        self::assertSame(1, $mat['inserted']);
        self::assertTrue(str_contains($this->columnType($table, 'qty'), 'bigint'));
        $row = DB::table($table)->first();
        self::assertNull($row->qty);
        Log::shouldHaveReceived('warning')->withArgs(function ($message) {
            return is_string($message) && str_contains($message, 'result_cell_cast_failed');
        })->atLeast()->once();
    }

    public function test_save_does_not_modify_existing_column_type(): void
    {
        $this->seedSource('src_typed_keep', [
            ['n', 'N', 'string'],
        ], [['N' => '1']]);
        $table = 'df_rt_typed_keep';
        $saved = $this->saveInputOutput('src_typed_keep', $table, 'keep_typed', 'keep_flow');
        self::assertSame('varchar(255)', $this->columnType($table, 'n'));

        DfDataSourceField::query()->where('field_code', 'n')->update(['field_type' => 'integer']);
        app(FlowCanvasSaveService::class)->save([
            'app_id' => 1,
            'flow_id' => $saved['flow_id'],
            'flow_name' => 'keep_flow',
            'canvas_json' => null,
            'nodes' => [
                [
                    'client_id' => 'in1',
                    'type' => 'input',
                    'name' => 'In',
                    'pos_x' => 0,
                    'pos_y' => 0,
                    'config' => ['dataset_code' => 'src_typed_keep', 'select_field_codes' => []],
                ],
                [
                    'client_id' => 'out1',
                    'type' => 'output',
                    'name' => 'Out',
                    'pos_x' => 1,
                    'pos_y' => 0,
                    'config' => [
                        'output_visible_fields' => [],
                        'target_table_name' => $table,
                    ],
                ],
            ],
            'edges' => [
                ['from_client_id' => 'in1', 'to_client_id' => 'out1'],
            ],
        ]);
        self::assertSame('varchar(255)', $this->columnType($table, 'n'));
    }

    public function test_join_duplicate_chinese_names_create_unique_physical_columns(): void
    {
        $name = "\u{5546}\u{54c1}\u{540d}\u{79f0}";
        $codeL = "\u{4ea7}\u{54c1}\u{7f16}\u{7801}";
        $codeR = "\u{5546}\u{54c1}\u{7f16}\u{7801}";
        $this->seedSource('src_join_dup_l', [
            ['left_name', $name, 'string'],
            ['left_code', $codeL, 'string'],
        ], [[$name => 'bbb', $codeL => 'vbbb']]);
        $this->seedSource('src_join_dup_r', [
            ['field_1', $name, 'string'],
            ['field_2', $codeR, 'string'],
        ], [[$name => 'bbb', $codeR => 'x']]);

        $table = 'df_rt_join_dup_cn';
        app(FlowCanvasSaveService::class)->save([
            'app_id' => 1,
            'flow_name' => 'join_dup_cn',
            'canvas_json' => null,
            'nodes' => [
                [
                    'client_id' => 'in1',
                    'type' => 'input',
                    'name' => 'L',
                    'pos_x' => 0,
                    'pos_y' => 0,
                    'config' => ['dataset_code' => 'src_join_dup_l', 'select_field_codes' => []],
                ],
                [
                    'client_id' => 'in2',
                    'type' => 'input',
                    'name' => 'R',
                    'pos_x' => 0,
                    'pos_y' => 1,
                    'config' => ['dataset_code' => 'src_join_dup_r', 'select_field_codes' => []],
                ],
                [
                    'client_id' => 'j1',
                    'type' => 'join',
                    'name' => 'Join',
                    'pos_x' => 1,
                    'pos_y' => 0,
                    'config' => [
                        'join_type' => 'inner',
                        'join_conditions' => [['leftField' => $name, 'rightField' => $name]],
                        'join_visible_fields' => [],
                    ],
                ],
                [
                    'client_id' => 'out1',
                    'type' => 'output',
                    'name' => 'Out',
                    'pos_x' => 2,
                    'pos_y' => 0,
                    'config' => [
                        'output_visible_fields' => [$name, $codeL, 'field_1', 'field_2'],
                        'target_table_name' => $table,
                    ],
                ],
            ],
            'edges' => [
                ['from_client_id' => 'in1', 'to_client_id' => 'j1'],
                ['from_client_id' => 'in2', 'to_client_id' => 'j1'],
                ['from_client_id' => 'j1', 'to_client_id' => 'out1'],
            ],
        ]);

        self::assertTrue(Schema::hasTable($table));
        $cols = Schema::getColumnListing($table);
        $dataCols = array_values(array_filter(
            $cols,
            static fn ($c) => ! in_array($c, ['id', 'df_row', 'df_created_at'], true),
        ));
        self::assertSame($dataCols, array_values(array_unique($dataCols)));
        self::assertGreaterThanOrEqual(3, count($dataCols));
        self::assertContains('c_0', $dataCols);
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string}>  $fields
     * @param  list<array<string, mixed>>  $rows
     */
    private function seedSource(string $code, array $fields, array $rows): void
    {
        $ds = DfDataSource::query()->create([
            'tenant_id' => null,
            'app_id' => 1,
            'source_code' => $code,
            'source_name' => $code,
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
            'object_code' => 'sheet1',
            'object_name' => 'Sheet1',
            'object_type' => 'file_sheet',
            'origin_name' => 's1',
            'schema_name' => null,
            'primary_key_json' => null,
            'extra_json' => null,
            'status' => 1,
        ]);
        foreach ($fields as $i => [$fcode, $fname, $ftype]) {
            DfDataSourceField::query()->create([
                'tenant_id' => null,
                'app_id' => 1,
                'data_source_id' => $ds->id,
                'object_id' => $obj->id,
                'field_code' => $fcode,
                'field_name' => $fname,
                'field_type' => $ftype,
                'field_length' => null,
                'field_scale' => null,
                'is_nullable' => 1,
                'is_primary_key' => 0,
                'is_partition_key' => 0,
                'default_value' => null,
                'sort_no' => $i,
                'status' => 1,
            ]);
        }
        $job = DfFileImportJob::query()->create([
            'tenant_id' => null,
            'app_id' => 1,
            'data_source_id' => $ds->id,
            'job_no' => 'job_'.$code.'_'.bin2hex(random_bytes(4)),
            'import_type' => 'csv',
            'file_name' => 't.csv',
            'file_ext' => 'csv',
            'mime_type' => 'text/csv',
            'file_size' => 1,
            'storage_disk' => 'local',
            'storage_path' => '/dev/null',
            'storage_url' => null,
            'sheet_name' => null,
            'delimiter' => ',',
            'header_mode' => 1,
            'encoding' => 'utf-8',
            'parse_status' => 'success',
            'parsed_rows' => count($rows),
            'sample_rows_json' => $rows,
            'error_code' => null,
            'error_message' => null,
            'parsed_at' => now(),
        ]);
        $ds->config_json = ['active_import_job_id' => (int) $job->id];
        $ds->save();
    }

    /**
     * @return array{flow_id: int, flow_code: string, flow_name: string}
     */
    private function saveInputOutput(string $sourceCode, string $table, string $flowName, ?string $existingName = null): array
    {
        $payload = [
            'app_id' => 1,
            'flow_name' => $existingName ?? $flowName,
            'canvas_json' => null,
            'nodes' => [
                [
                    'client_id' => 'in1',
                    'type' => 'input',
                    'name' => 'In',
                    'pos_x' => 0,
                    'pos_y' => 0,
                    'config' => ['dataset_code' => $sourceCode, 'select_field_codes' => []],
                ],
                [
                    'client_id' => 'out1',
                    'type' => 'output',
                    'name' => 'Out',
                    'pos_x' => 1,
                    'pos_y' => 0,
                    'config' => [
                        'output_visible_fields' => [],
                        'target_table_name' => $table,
                    ],
                ],
            ],
            'edges' => [
                ['from_client_id' => 'in1', 'to_client_id' => 'out1'],
            ],
        ];

        return app(FlowCanvasSaveService::class)->save($payload);
    }

    private function columnType(string $table, string $column): string
    {
        $row = DB::selectOne(
            'SELECT COLUMN_TYPE AS column_type FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$table, $column]
        );
        self::assertNotNull($row, $table.'.'.$column.' missing');

        return strtolower((string) ($row->column_type ?? ''));
    }
}
