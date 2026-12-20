<?php

namespace Tests\Feature;

use App\Models\DfDataSource;
use App\Models\DfDataSourceField;
use App\Models\DfDataSourceObject;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FlowQuotaHttpTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();

        $this->replaceCompanyQuotaHttpFake([
            'company_id' => 1,
            'plan_id' => 10,
            'unlimited' => false,
            'limits' => [
                'data_factory_cards' => 1,
            ],
        ]);

        $this->seedMinimalSource(1);
    }

    /**
     * TestCase 默认 unlimited fake 先注册且先命中；换新 Factory 后再 stub，限额才能生效。
     *
     * @param  array<string, mixed>  $payload
     */
    private function replaceCompanyQuotaHttpFake(array $payload): void
    {
        $factory = new Factory($this->app->make(Dispatcher::class));
        $this->app->instance(Factory::class, $factory);
        Http::swap($factory);
        Http::fake([
            'company.stub/api/v1/internal/plan-quota-limits*' => Http::response($payload, 200),
        ]);
    }

    public function test_save_new_flow_rejects_when_quota_reached(): void
    {
        $payload = $this->minimalSavePayload('first');
        $this->withHeaders(['X-Company-Id' => '1'])
            ->postJson('/api/v1/flows/save', $payload)
            ->assertOk();

        $this->withHeaders(['X-Company-Id' => '1'])
            ->postJson('/api/v1/flows/save', $this->minimalSavePayload('second'))
            ->assertStatus(409)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('code', 'PLAN_DATA_FACTORY_QUOTA_EXCEEDED')
            ->assertJsonPath('limit', 1);
    }

    public function test_copy_rejects_when_quota_reached(): void
    {
        $create = $this->withHeaders(['X-Company-Id' => '1'])
            ->postJson('/api/v1/flows/save', $this->minimalSavePayload('source'));
        $create->assertOk();
        $flowId = (int) $create->json('data.flow_id');

        $this->withHeaders(['X-Company-Id' => '1'])
            ->postJson('/api/v1/flows/'.$flowId.'/copy', [
                'app_id' => 1,
                'flow_name' => '副本',
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'PLAN_DATA_FACTORY_QUOTA_EXCEEDED');
    }

    public function test_update_existing_flow_does_not_check_quota(): void
    {
        $create = $this->withHeaders(['X-Company-Id' => '1'])
            ->postJson('/api/v1/flows/save', $this->minimalSavePayload('only'));
        $create->assertOk();
        $flowId = (int) $create->json('data.flow_id');

        $payload = $this->minimalSavePayload('only-renamed');
        $payload['flow_id'] = $flowId;

        $this->withHeaders(['X-Company-Id' => '1'])
            ->postJson('/api/v1/flows/save', $payload)
            ->assertOk();
    }

    /**
     * @return array<string, mixed>
     */
    private function minimalSavePayload(string $name): array
    {
        return [
            'app_id' => 1,
            'flow_name' => $name,
            'canvas_json' => null,
            'nodes' => [
                [
                    'client_id' => 'in_'.$name,
                    'type' => 'input',
                    'name' => 'In',
                    'pos_x' => 0,
                    'pos_y' => 0,
                    'config' => [
                        'dataset_code' => 'src_quota_test',
                        'select_field_codes' => ['c1'],
                    ],
                ],
                [
                    'client_id' => 'out_'.$name,
                    'type' => 'output',
                    'name' => 'Out',
                    'pos_x' => 1,
                    'pos_y' => 0,
                    'config' => [
                        'output_visible_fields' => ['c1'],
                    ],
                ],
            ],
            'edges' => [
                ['from_client_id' => 'in_'.$name, 'to_client_id' => 'out_'.$name],
            ],
        ];
    }

    private function seedMinimalSource(int $companyId): void
    {
        $ds = DfDataSource::query()->create([
            'tenant_id' => null,
            'company_id' => $companyId,
            'app_id' => 1,
            'source_code' => 'src_quota_test',
            'source_name' => 'Quota src',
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
