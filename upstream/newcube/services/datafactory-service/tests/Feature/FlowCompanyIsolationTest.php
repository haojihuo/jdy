<?php

namespace Tests\Feature;

use App\Models\DfDataSource;
use App\Models\DfDataSourceField;
use App\Models\DfDataSourceObject;
use App\Models\DfFlow;
use App\Services\Flow\FlowCanvasLoadService;
use App\Services\Flow\FlowCanvasSaveService;
use App\Services\Flow\FlowDeleteService;
use App\Services\Flow\FlowPublishService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * 多企业隔离：company_id 维度的 Flow CRUD / 发布 / 删除。
 */
class FlowCompanyIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_load_for_edit_rejects_cross_company_flow(): void
    {
        $this->seedMinimalSource();
        $flowId = $this->createFlowForCompany(1);

        $this->expectException(ModelNotFoundException::class);
        app(FlowCanvasLoadService::class)->loadForEdit(1, $flowId, 2);
    }

    public function test_http_show_returns_404_for_cross_company(): void
    {
        $this->seedMinimalSource();
        $flowId = $this->createFlowForCompany(1);

        $this->withHeaders(['X-Company-Id' => '2'])
            ->getJson('/api/v1/flows/'.$flowId.'?app_id=1')
            ->assertStatus(404)
            ->assertJsonPath('ok', false);
    }

    public function test_http_publish_returns_404_for_cross_company(): void
    {
        $this->seedMinimalSource();
        $flowId = $this->createFlowForCompany(1);

        $this->withHeaders(['X-Company-Id' => '2'])
            ->postJson('/api/v1/flows/'.$flowId.'/publish', ['app_id' => 1])
            ->assertStatus(422)
            ->assertJsonPath('ok', false);
    }

    public function test_http_delete_returns_404_for_cross_company(): void
    {
        $this->seedMinimalSource();
        $flowId = $this->createFlowForCompany(1);

        $this->withHeaders(['X-Company-Id' => '2'])
            ->deleteJson('/api/v1/flows/'.$flowId, [
                'app_id' => 1,
                'drop_physical_tables' => false,
            ])
            ->assertStatus(404);

        self::assertNotNull(DfFlow::query()->find($flowId));
    }

    public function test_publish_service_rejects_cross_company(): void
    {
        $this->seedMinimalSource();
        $flowId = $this->createFlowForCompany(1);

        $this->expectException(ValidationException::class);
        app(FlowPublishService::class)->publish(1, $flowId, 2);
    }

    public function test_delete_service_rejects_cross_company(): void
    {
        $this->seedMinimalSource();
        $flowId = $this->createFlowForCompany(1);

        $this->expectException(ModelNotFoundException::class);
        app(FlowDeleteService::class)->delete(1, $flowId, 2, null, false, '127.0.0.1');
    }

    public function test_two_companies_can_own_same_app_id_flows_independently(): void
    {
        $this->seedMinimalSource();
        $flowId1 = $this->createFlowForCompany(1, '企业1流');
        $flowId2 = $this->createFlowForCompany(2, '企业2流');

        self::assertNotSame($flowId1, $flowId2);
        self::assertSame(1, (int) DfFlow::query()->find($flowId1)?->company_id);
        self::assertSame(2, (int) DfFlow::query()->find($flowId2)?->company_id);

        $onlyCompany1 = DfFlow::query()->where('app_id', 1)->where('company_id', 1)->count();
        $onlyCompany2 = DfFlow::query()->where('app_id', 1)->where('company_id', 2)->count();
        self::assertSame(1, $onlyCompany1);
        self::assertSame(1, $onlyCompany2);
    }

    private function createFlowForCompany(int $companyId, string $flowName = '隔离测试流'): int
    {
        $saved = app(FlowCanvasSaveService::class)->save([
            'app_id' => 1,
            'flow_name' => $flowName,
            'canvas_json' => null,
            'nodes' => [
                [
                    'client_id' => 'in_c'.$companyId,
                    'type' => 'input',
                    'name' => 'In',
                    'pos_x' => 0,
                    'pos_y' => 0,
                    'config' => [
                        'dataset_code' => 'src_iso_test',
                        'select_field_codes' => ['c1'],
                    ],
                ],
                [
                    'client_id' => 'out_c'.$companyId,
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
                ['from_client_id' => 'in_c'.$companyId, 'to_client_id' => 'out_c'.$companyId],
            ],
        ], $companyId);

        return (int) $saved['flow_id'];
    }

    private function seedMinimalSource(): void
    {
        foreach ([1, 2] as $companyId) {
            $this->seedMinimalSourceForCompany($companyId);
        }
    }

    private function seedMinimalSourceForCompany(int $companyId): void
    {
        if (DfDataSource::query()->where('company_id', $companyId)->where('source_code', 'src_iso_test')->exists()) {
            return;
        }

        $ds = DfDataSource::query()->create([
            'tenant_id' => null,
            'company_id' => $companyId,
            'app_id' => 1,
            'source_code' => 'src_iso_test',
            'source_name' => 'Iso src',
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
