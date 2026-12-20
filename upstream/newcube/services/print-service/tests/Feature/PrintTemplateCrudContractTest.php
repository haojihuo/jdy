<?php

namespace Tests\Feature;

use App\Domain\PrintTemplate\PrintTemplateService;
use Mockery\MockInterface;
use Tests\TestCase;

class PrintTemplateCrudContractTest extends TestCase
{
    public function test_crud_endpoints_use_header_scoped_tenant_context(): void
    {
        $this->mock(PrintTemplateService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('list')->once()->with(15, 8, 3)->andReturn([
                ['id' => 7, 'name' => '采购订单'],
            ]);
            $mock->shouldReceive('show')->once()->with(15, 7, 8)->andReturn($this->template());
            $mock->shouldReceive('store')->once()->with(15, 22, 8, 3, '采购订单', ['cells' => []])->andReturn([
                'id' => 7,
                'mongo_object_id' => '0123456789abcdef01234567',
            ]);
            $mock->shouldReceive('update')->once()->with(15, 7, 8, '采购订单（更新）', ['cells' => []]);
            $mock->shouldReceive('setDefault')->once()->with(15, 7, 8);
            $mock->shouldReceive('destroy')->once()->with(15, 7, 8);
        });

        $headers = [
            'X-Company-Id' => '15',
            'X-System-Id' => '8',
            'X-User-Id' => '22',
        ];

        $this->getJson('/api/v1/print-templates?system_id=8&column_id=3', $headers)
            ->assertOk()
            ->assertJsonPath('data.0.id', 7);
        $this->getJson('/api/v1/print-templates/7', $headers)
            ->assertOk()
            ->assertJsonPath('template.system_id', 8);
        $this->postJson('/api/v1/print-templates', [
            'system_id' => 8,
            'column_id' => 3,
            'name' => '采购订单',
            'data' => ['cells' => []],
        ], $headers)->assertCreated()->assertJsonPath('id', 7);
        $this->putJson('/api/v1/print-templates/7', [
            'name' => '采购订单（更新）',
            'data' => ['cells' => []],
        ], $headers)->assertOk();
        $this->patchJson('/api/v1/print-templates/7/default', [], $headers)->assertOk();
        $this->deleteJson('/api/v1/print-templates/7', [], $headers)->assertOk();
    }

    /**
     * @return array{template: array<string, mixed>, data: array<string, mixed>}
     */
    private function template(): array
    {
        return [
            'template' => [
                'id' => 7,
                'system_id' => 8,
                'column_id' => 3,
                'name' => '采购订单',
            ],
            'data' => ['cells' => []],
        ];
    }
}
