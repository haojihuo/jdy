<?php

namespace Tests\Feature;

use App\Models\DfDataSource;
use App\Models\DfDataSourceField;
use App\Services\Flow\DataSourcePreviewReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CubeDataSourceHttpTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'datafactory.company_url' => 'http://company.stub',
            'datafactory.forms_url' => 'http://forms.stub',
            'datafactory.cube_preview_limit' => 20,
            'datafactory.cube_query_page_size' => 100,
            'datafactory.cube_query_max_rows' => 50000,
        ]);
    }

    public function test_lists_apps_and_forwards_company_header(): void
    {
        $seenCompany = [];
        $this->fakeCubeUpstream($seenCompany);

        $this->withHeaders(['X-Company-Id' => '7'])
            ->getJson('/api/v1/cube/apps?app_id=1')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('data.0.id', 1001)
            ->assertJsonPath('data.0.name', 'Device');

        self::assertContains('7', $seenCompany);
    }

    public function test_menus_exclude_dashboard_and_aggregate(): void
    {
        $this->fakeCubeUpstream();

        $resp = $this->withHeaders(['X-Company-Id' => '1'])
            ->getJson('/api/v1/cube/apps/1001/menus?app_id=1')
            ->assertOk();

        $tree = $resp->json('data');
        self::assertIsArray($tree);
        $types = $this->collectNodeTypes($tree);
        self::assertContains('group', $types);
        self::assertContains('form', $types);
        self::assertContains('flow_form', $types);
        self::assertNotContains('dashboard', $types);
        self::assertNotContains('aggregate', $types);
    }

    public function test_fields_include_subform_children(): void
    {
        $this->fakeCubeUpstream();

        $resp = $this->withHeaders(['X-Company-Id' => '1'])
            ->getJson('/api/v1/cube/menus/2001/fields?app_id=1&system_id=1001')
            ->assertOk();

        $fields = collect($resp->json('data.fields'));
        $codes = $fields->pluck('field_code')->all();
        self::assertSame(['material_name', 'receive_qty', 'owner', 'lines__line_name', 'scores__score'], $codes);
        $sub = $fields->firstWhere('field_code', 'lines__line_name');
        self::assertIsArray($sub);
        self::assertSame('sub', $sub['table_type'] ?? null);
        self::assertSame('Lines', $sub['subform_name'] ?? null);
        self::assertSame('sf', $sub['subform_id'] ?? null);
    }

    public function test_preview_flattens_member_name(): void
    {
        $this->fakeCubeUpstream();

        $resp = $this->withHeaders(['X-Company-Id' => '1'])
            ->postJson('/api/v1/cube/menus/2001/preview?app_id=1', [
                'app_id' => 1,
                'system_id' => 1001,
                'field_codes' => ['material_name', 'owner'],
            ])
            ->assertOk();

        $rows = $resp->json('data.rows');
        self::assertSame('Bolt', $rows[0]['material_name']);
        self::assertSame('Alice', $rows[0]['owner']);
    }

    public function test_preview_expands_subform_lines(): void
    {
        $this->fakeCubeUpstream();

        $resp = $this->withHeaders(['X-Company-Id' => '1'])
            ->postJson('/api/v1/cube/menus/2001/preview?app_id=1', [
                'app_id' => 1,
                'system_id' => 1001,
                'field_codes' => ['material_name', 'lines__line_name'],
            ])
            ->assertOk();

        $rows = $resp->json('data.rows');
        // Preview limit applies to flattened subform rows across all available instance pages.
        self::assertCount(3, $rows);
        self::assertSame('Bolt', $rows[0]['material_name']);
        self::assertSame('Washer', $rows[0]['lines__line_name']);
        self::assertSame('Bolt', $rows[1]['material_name']);
        self::assertSame('Nut', $rows[1]['lines__line_name']);
        self::assertSame('Nut', $rows[2]['material_name']);
        self::assertSame('Cap', $rows[2]['lines__line_name']);
    }

    public function test_preview_empty_field_codes_keeps_first_subform_only(): void
    {
        $this->fakeCubeUpstream();

        $resp = $this->withHeaders(['X-Company-Id' => '1'])
            ->postJson('/api/v1/cube/menus/2001/preview?app_id=1', [
                'app_id' => 1,
                'system_id' => 1001,
            ])
            ->assertOk();

        $columns = $resp->json('data.columns');
        self::assertSame(['material_name', 'receive_qty', 'owner', 'lines__line_name'], $columns);
        self::assertNotContains('scores__score', $columns);
        $rows = $resp->json('data.rows');
        // Preview limit applies to flattened subform rows across all available instance pages.
        self::assertCount(3, $rows);
        self::assertSame('Washer', $rows[0]['lines__line_name']);
        self::assertSame('Cap', $rows[2]['lines__line_name']);
        self::assertSame('Nut', $rows[2]['material_name']);
    }

    public function test_preview_rejects_fields_from_two_subforms(): void
    {
        $this->fakeCubeUpstream();

        $this->withHeaders(['X-Company-Id' => '1'])
            ->postJson('/api/v1/cube/menus/2001/preview?app_id=1', [
                'app_id' => 1,
                'system_id' => 1001,
                'field_codes' => ['material_name', 'lines__line_name', 'scores__score'],
            ])
            ->assertStatus(422)
            ->assertJsonPath('ok', false);
    }

    public function test_register_empty_fields_keeps_first_subform_only(): void
    {
        $this->fakeCubeUpstream();

        $this->withHeaders(['X-Company-Id' => '1'])
            ->postJson('/api/v1/datasets/cube-menu', [
                'app_id' => 1,
                'system_id' => 1001,
                'column_id' => 2001,
                'dataset_name' => 'Ledger default',
            ])
            ->assertCreated()
            ->assertJsonPath('data.source_code', 'cube_1001_2001_sf');

        $ds = DfDataSource::query()->where('source_code', 'cube_1001_2001_sf')->first();
        self::assertNotNull($ds);
        self::assertSame('sf', (string) ($ds->config_json['subform_id'] ?? ''));
        $codes = DfDataSourceField::query()
            ->where('data_source_id', $ds->id)
            ->orderBy('sort_no')
            ->pluck('field_code')
            ->all();
        self::assertSame(['material_name', 'receive_qty', 'owner', 'lines__line_name'], $codes);
        $layout = (array) (($ds->config_json['preview_layout'] ?? []));
        self::assertSame(['lines__line_name'], $layout['sub_fields'] ?? null);
        self::assertNotContains('scores__score', $layout['sub_fields'] ?? []);
    }

    public function test_register_rejects_fields_from_two_subforms(): void
    {
        $this->fakeCubeUpstream();

        $this->withHeaders(['X-Company-Id' => '1'])
            ->postJson('/api/v1/datasets/cube-menu', [
                'app_id' => 1,
                'system_id' => 1001,
                'column_id' => 2001,
                'fields' => [
                    ['field_code' => 'material_name'],
                    ['field_code' => 'lines__line_name'],
                    ['field_code' => 'scores__score'],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonPath('ok', false);
    }

    public function test_register_upserts_without_sample_rows(): void
    {
        $this->fakeCubeUpstream();

        $resp = $this->withHeaders(['X-Company-Id' => '1'])
            ->postJson('/api/v1/datasets/cube-menu', [
                'app_id' => 1,
                'system_id' => 1001,
                'column_id' => 2001,
                'dataset_name' => 'Material ledger',
                'app_name' => 'Device',
                'app_code' => 'app_1001',
                'menu_name' => 'Ledger',
                'group_path' => ['Assets'],
                'fields' => [
                    ['field_code' => 'material_name', 'field_name' => 'Material', 'field_type' => 'string'],
                    ['field_code' => 'receive_qty', 'field_name' => 'Qty', 'field_type' => 'number'],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.source_code', 'cube_1001_2001');

        $ds = DfDataSource::query()->where('source_code', 'cube_1001_2001')->first();
        self::assertNotNull($ds);
        self::assertSame('cube_menu', $ds->source_type);
        self::assertSame(1, (int) $ds->company_id);
        $config = (array) $ds->config_json;
        self::assertArrayNotHasKey('sample_rows_json', $config);
        self::assertSame(1001, (int) $config['system_id']);
        self::assertSame(2001, (int) $config['column_id']);
        self::assertSame('Device', (string) ($config['app_name'] ?? ''));
        self::assertSame('app_1001', (string) ($config['app_code'] ?? ''));
        self::assertSame('Ledger', (string) ($config['menu_name'] ?? ''));
        self::assertSame(['Assets'], $config['group_path'] ?? null);
        self::assertNull($config['subform_id'] ?? null);
        $layout = is_array($config['preview_layout'] ?? null) ? $config['preview_layout'] : [];
        self::assertSame(['material_name', 'receive_qty'], $layout['main_fields'] ?? null);
        self::assertSame(2, DfDataSourceField::query()->where('data_source_id', $ds->id)->count());

        $list = $this->withHeaders(['X-Company-Id' => '1'])
            ->getJson('/api/v1/data-sources?app_id=1&source_type=cube_menu')
            ->assertOk();
        $listed = collect($list->json('data'))->firstWhere('source_code', 'cube_1001_2001');
        self::assertIsArray($listed);
        self::assertSame('Device', $listed['app_name'] ?? null);
        self::assertSame('Ledger', $listed['menu_name'] ?? null);
        self::assertSame(['Assets'], $listed['group_path'] ?? null);
        self::assertSame('Device / Assets / Ledger', $listed['origin_path'] ?? null);

        $this->withHeaders(['X-Company-Id' => '1'])
            ->postJson('/api/v1/datasets/cube-menu', [
                'app_id' => 1,
                'system_id' => 1001,
                'column_id' => 2001,
                'dataset_name' => 'Material ledger v2',
                'fields' => [
                    ['field_code' => 'material_name'],
                ],
            ])
            ->assertCreated();

        self::assertSame(1, DfDataSource::query()->where('source_code', 'cube_1001_2001')->count());
        $ds->refresh();
        self::assertSame('Material ledger v2', $ds->source_name);
        self::assertSame(1, DfDataSourceField::query()->where('data_source_id', $ds->id)->count());
        self::assertArrayNotHasKey('sample_rows_json', (array) $ds->config_json);

        $this->withHeaders(['X-Company-Id' => '1'])
            ->postJson('/api/v1/datasets/cube-menu', [
                'app_id' => 1,
                'system_id' => 1001,
                'column_id' => 2001,
                'dataset_name' => 'Ledger with lines',
                'fields' => [
                    ['field_code' => 'material_name'],
                    ['field_code' => 'lines__line_name'],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.source_code', 'cube_1001_2001_sf');
        self::assertSame(1, DfDataSource::query()->where('source_code', 'cube_1001_2001')->count());
        self::assertSame(1, DfDataSource::query()->where('source_code', 'cube_1001_2001_sf')->count());
        $ds->refresh();
        self::assertSame('Material ledger v2', $ds->source_name);
        self::assertSame(1, DfDataSourceField::query()->where('data_source_id', $ds->id)->count());
        $subDs = DfDataSource::query()->where('source_code', 'cube_1001_2001_sf')->first();
        self::assertNotNull($subDs);
        $layout = (array) (($subDs->config_json['preview_layout'] ?? []));
        self::assertSame(['lines__line_name'], $layout['sub_fields'] ?? null);
        self::assertSame('sub', $layout['table_types']['lines__line_name'] ?? null);
        self::assertSame('sf', (string) ($subDs->config_json['subform_id'] ?? ''));

        $this->withHeaders(['X-Company-Id' => '1'])
            ->getJson('/api/v1/data-sources/cube_1001_2001_sf/fields?app_id=1')
            ->assertOk()
            ->assertJsonPath('data.source_type', 'cube_menu')
            ->assertJsonPath('data.fields.1.field_code', 'lines__line_name')
            ->assertJsonPath('data.fields.1.table_type', 'sub');
    }

    public function test_register_same_subform_upserts_without_replacing_main(): void
    {
        $this->fakeCubeUpstream();

        $this->withHeaders(['X-Company-Id' => '1'])
            ->postJson('/api/v1/datasets/cube-menu', [
                'app_id' => 1,
                'system_id' => 1001,
                'column_id' => 2001,
                'dataset_name' => 'Ledger main',
                'fields' => [
                    ['field_code' => 'material_name'],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.source_code', 'cube_1001_2001');

        $this->withHeaders(['X-Company-Id' => '1'])
            ->postJson('/api/v1/datasets/cube-menu', [
                'app_id' => 1,
                'system_id' => 1001,
                'column_id' => 2001,
                'dataset_name' => 'Ledger lines v1',
                'fields' => [
                    ['field_code' => 'material_name'],
                    ['field_code' => 'lines__line_name'],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.source_code', 'cube_1001_2001_sf');

        $this->withHeaders(['X-Company-Id' => '1'])
            ->postJson('/api/v1/datasets/cube-menu', [
                'app_id' => 1,
                'system_id' => 1001,
                'column_id' => 2001,
                'dataset_name' => 'Ledger lines v2',
                'fields' => [
                    ['field_code' => 'lines__line_name'],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.source_code', 'cube_1001_2001_sf');

        self::assertSame(1, DfDataSource::query()->where('source_code', 'cube_1001_2001')->count());
        self::assertSame(1, DfDataSource::query()->where('source_code', 'cube_1001_2001_sf')->count());
        $main = DfDataSource::query()->where('source_code', 'cube_1001_2001')->first();
        $sub = DfDataSource::query()->where('source_code', 'cube_1001_2001_sf')->first();
        self::assertNotNull($main);
        self::assertNotNull($sub);
        self::assertSame('Ledger main', $main->source_name);
        self::assertSame('Ledger lines v2', $sub->source_name);
        self::assertSame(1, DfDataSourceField::query()->where('data_source_id', $sub->id)->count());

        $this->withHeaders(['X-Company-Id' => '1'])
            ->postJson('/api/v1/datasets/cube-menu', [
                'app_id' => 1,
                'system_id' => 1001,
                'column_id' => 2001,
                'dataset_name' => 'Ledger scores',
                'fields' => [
                    ['field_code' => 'material_name'],
                    ['field_code' => 'scores__score'],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.source_code', 'cube_1001_2001_sf2');
        self::assertSame(3, DfDataSource::query()->where('source_type', 'cube_menu')->count());
    }

    public function test_preview_reader_live_queries_and_keys_by_field_code(): void
    {
        $this->fakeCubeUpstream();
        $this->withHeaders(['X-Company-Id' => '1'])
            ->postJson('/api/v1/datasets/cube-menu', [
                'app_id' => 1,
                'system_id' => 1001,
                'column_id' => 2001,
                'dataset_name' => 'Ledger',
                'fields' => [
                    ['field_code' => 'material_name', 'field_name' => 'SelectData'],
                    ['field_code' => 'owner', 'field_name' => 'Picker'],
                ],
            ])
            ->assertCreated();

        $stored = DfDataSourceField::query()
            ->where('field_code', 'material_name')
            ->value('field_name');
        self::assertSame('Material', (string) $stored);

        $out = app(DataSourcePreviewReader::class)->preview(1, 'cube_1001_2001', 1);
        self::assertSame(['material_name', 'owner'], $out['columns']);
        self::assertSame('Bolt', $out['rows'][0]['material_name']);
        self::assertSame('Alice', $out['rows'][0]['owner']);
        $layout = is_array($out['preview_layout'] ?? null) ? $out['preview_layout'] : [];
        $display = is_array($layout['column_display_names'] ?? null) ? $layout['column_display_names'] : [];
        self::assertSame('Material', $display['material_name'] ?? null);
        self::assertSame('Owner', $display['owner'] ?? null);

        $full = app(DataSourcePreviewReader::class)->preview(1, 'cube_1001_2001', 1, true);
        self::assertGreaterThanOrEqual(2, count($full['rows']));
    }

    public function test_fields_and_preview_follow_renamed_cube_label(): void
    {
        $this->fakeCubeUpstream();
        $this->withHeaders(['X-Company-Id' => '1'])
            ->postJson('/api/v1/datasets/cube-menu', [
                'app_id' => 1,
                'system_id' => 1001,
                'column_id' => 2001,
                'fields' => [['field_code' => 'material_name']],
            ])
            ->assertCreated();

        DfDataSourceField::query()
            ->where('field_code', 'material_name')
            ->update(['field_name' => 'SelectData']);

        $this->fakeCubeUpstream(null, ['material_name' => 'WorkOrderNo']);

        $this->withHeaders(['X-Company-Id' => '1'])
            ->getJson('/api/v1/data-sources/cube_1001_2001/fields?app_id=1')
            ->assertOk()
            ->assertJsonPath('data.fields.0.field_code', 'material_name')
            ->assertJsonPath('data.fields.0.field_name', 'WorkOrderNo');

        $resp = $this->withHeaders(['X-Company-Id' => '1'])
            ->getJson('/api/v1/data-sources/cube_1001_2001/preview?app_id=1')
            ->assertOk();
        self::assertSame(['material_name'], $resp->json('data.columns'));
        self::assertSame('Bolt', $resp->json('data.rows.0.material_name'));
        self::assertSame('WorkOrderNo', $resp->json('data.preview_layout.column_display_names.material_name'));
        self::assertSame(
            'WorkOrderNo',
            (string) DfDataSourceField::query()->where('field_code', 'material_name')->value('field_name'),
        );
    }

    public function test_http_source_preview_does_not_use_sample_rows(): void
    {
        $this->fakeCubeUpstream();
        $this->withHeaders(['X-Company-Id' => '1'])
            ->postJson('/api/v1/datasets/cube-menu', [
                'app_id' => 1,
                'system_id' => 1001,
                'column_id' => 2001,
                'fields' => [['field_code' => 'material_name', 'field_name' => 'Material']],
            ])
            ->assertCreated();

        $resp = $this->withHeaders(['X-Company-Id' => '1'])
            ->getJson('/api/v1/data-sources/cube_1001_2001/preview?app_id=1')
            ->assertOk();

        self::assertSame(['material_name'], $resp->json('data.columns'));
        self::assertSame('Bolt', $resp->json('data.rows.0.material_name'));
        self::assertSame('Material', $resp->json('data.preview_layout.column_display_names.material_name'));

        $this->withHeaders(['X-Company-Id' => '2'])
            ->getJson('/api/v1/data-sources/cube_1001_2001/fields?app_id=1')
            ->assertStatus(404);
    }

    /**
     * @param  list<string>  $seenCompany
     */
    private function fakeCubeUpstream(?array &$seenCompany = null, array $labelOverrides = []): void
    {
        Http::fake(function (Request $request) use (&$seenCompany, $labelOverrides) {
            $header = $request->header('X-Company-Id');
            $cid = (string) (is_array($header) ? ($header[0] ?? '') : $header);
            if (is_array($seenCompany)) {
                $seenCompany[] = $cid;
            }

            $url = $request->url();
            if (str_contains($url, '/api/v1/internal/plan-quota-limits')) {
                return Http::response([
                    'company_id' => (int) $cid,
                    'plan_id' => 10,
                    'unlimited' => true,
                    'limits' => ['data_factory_cards' => PHP_INT_MAX],
                ], 200);
            }

            if (str_contains($url, '/api/v1/system-apps/1001/columns/tree')) {
                return Http::response($this->sampleTree(), 200);
            }
            if (preg_match('#/api/v1/system-apps/1001$#', $url) === 1) {
                return Http::response(['id' => 1001, 'name' => 'Device', 'code' => 'app_1001'], 200);
            }
            if (str_contains($url, '/api/v1/system-apps') && ! str_contains($url, '/columns')) {
                return Http::response([
                    ['id' => 1001, 'name' => 'Device', 'code' => 'app_1001', 'icon' => null],
                ], 200);
            }
            if (str_contains($url, '/api/v1/forms/designer/definitions')) {
                return Http::response($this->sampleDefinition($labelOverrides), 200);
            }
            if (str_contains($url, '/api/v1/forms/instances')) {
                $query = $request->data();
                $page = (int) ($query['page'] ?? 1);
                if ($page <= 0) {
                    $page = 1;
                }
                $includeRaw = $query['include_subform_values'] ?? '';
                $includeSub = in_array((string) $includeRaw, ['1', 'true', 'True'], true)
                    || $includeRaw === 1
                    || $includeRaw === true;
                $items = $page <= 1
                    ? [[
                        'index_id' => 1,
                        'mongo_instance_id' => '661f2e3d1d4b8b7a3f6d0c11',
                        'root_values' => [
                            'material_name' => 'Bolt',
                            'receive_qty' => 3,
                            'owner' => ['id' => 'u1', 'name' => 'Alice'],
                        ],
                        'subform_values' => $includeSub
                            ? [
                                'sf' => [
                                    ['line_name' => 'Washer'],
                                    ['line_name' => 'Nut'],
                                ],
                                'sf2' => [
                                    ['score' => 90],
                                ],
                            ]
                            : [],
                    ]]
                    : [[
                        'index_id' => 2,
                        'mongo_instance_id' => '661f2e3d1d4b8b7a3f6d0c22',
                        'root_values' => [
                            'material_name' => 'Nut',
                            'receive_qty' => 8,
                            'owner' => ['id' => 'u2', 'name' => 'Bob'],
                        ],
                        'subform_values' => $includeSub
                            ? [
                                'sf' => [
                                    ['line_name' => 'Cap'],
                                ],
                                'sf2' => [
                                    ['score' => 70],
                                ],
                            ]
                            : [],
                    ]];

                return Http::response([
                    'items' => $items,
                    'pagination' => ['total' => 2, 'page' => $page, 'per_page' => 20, 'last_page' => 2],
                ], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function sampleTree(): array
    {
        return [
            [
                'id' => 10,
                'node_type' => 'group',
                'name' => 'Assets',
                'children' => [
                    ['id' => 2001, 'node_type' => 'form', 'name' => 'Ledger', 'children' => []],
                    ['id' => 3001, 'node_type' => 'dashboard', 'name' => 'Dash', 'children' => []],
                    ['id' => 3002, 'node_type' => 'aggregate', 'name' => 'Agg', 'children' => []],
                    ['id' => 2002, 'node_type' => 'flow_form', 'name' => 'Repair', 'children' => []],
                ],
            ],
        ];
    }

    /**
     * @param  array<string, string>  $labelOverrides
     * @return array<string, mixed>
     */
    private function sampleDefinition(array $labelOverrides = []): array
    {
        $fieldSchema = [
            ['id' => 'f1', 'type' => 'input_text', 'code' => 'material_name', 'label' => 'Material', 'order' => 1],
            ['id' => 'f2', 'type' => 'number', 'code' => 'receive_qty', 'label' => 'Qty', 'order' => 2],
            ['id' => 'f3', 'type' => 'member_picker', 'code' => 'owner', 'label' => 'Owner', 'order' => 3],
            ['id' => 'sf', 'type' => 'subform', 'code' => 'lines', 'label' => 'Lines', 'order' => 4],
            ['id' => 'sf1', 'type' => 'input_text', 'code' => 'line_name', 'label' => 'Line', 'parentId' => 'sf', 'order' => 5],
            ['id' => 'sf2', 'type' => 'subform', 'code' => 'scores', 'label' => 'Scores', 'order' => 6],
            ['id' => 'sf2c', 'type' => 'number', 'code' => 'score', 'label' => 'Score', 'parentId' => 'sf2', 'order' => 7],
        ];
        foreach ($fieldSchema as $i => $field) {
            $code = (string) ($field['code'] ?? '');
            if ($code !== '' && isset($labelOverrides[$code])) {
                $fieldSchema[$i]['label'] = $labelOverrides[$code];
            }
        }

        return [
            'definition' => ['id' => 42, 'system_id' => 1001, 'column_id' => 2001, 'title' => 'Ledger'],
            'schema' => [
                'formSchema' => ['title' => 'Ledger'],
                'fieldSchema' => $fieldSchema,
            ],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $nodes
     * @return list<string>
     */
    private function collectNodeTypes(array $nodes): array
    {
        $types = [];
        foreach ($nodes as $n) {
            $types[] = (string) ($n['node_type'] ?? '');
            if (isset($n['children']) && is_array($n['children'])) {
                $types = array_merge($types, $this->collectNodeTypes($n['children']));
            }
        }

        return $types;
    }
}
