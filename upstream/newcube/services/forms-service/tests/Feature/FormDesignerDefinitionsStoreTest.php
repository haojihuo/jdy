<?php

namespace Tests\Feature;

use App\Domain\Forms\FormDesignerDefinitionService;
use App\Domain\Forms\MessagePush\InvalidFormPushTaskStopper;
use Mockery;
use Tests\TestCase;

class FormDesignerDefinitionsStoreTest extends TestCase
{
    public function test_deleted_field_save_returns_push_stop_warning_without_claiming_save_failed(): void
    {
        $definitions = Mockery::mock(FormDesignerDefinitionService::class);
        $definitions->shouldReceive('resolveLatestDefinitionId')->once()->with(7, 2, 11)->andReturn(1);
        $definitions->shouldReceive('getRawSchema')->once()->with(7, 1, null, 2)->andReturn([
            'schema' => ['fieldSchema' => [['id' => 'removed']]],
        ]);
        $definitions->shouldReceive('store')->once()->andReturn(['id' => 2]);
        $this->app->instance(FormDesignerDefinitionService::class, $definitions);

        $stopper = Mockery::mock(InvalidFormPushTaskStopper::class);
        $stopper->shouldReceive('removedFieldKeys')->once()->andReturn(['removed']);
        $stopper->shouldReceive('stop')->once()->with(7, 2, 11, ['removed'], 'Bearer test-token')->andReturn([
            'stopped' => 0, 'failed_task_ids' => [12], 'warning' => '关联任务停用失败',
        ]);
        $this->app->instance(InvalidFormPushTaskStopper::class, $stopper);

        $response = $this->postJson('/api/v1/forms/designer/definitions', [
            'system_id' => 2,
            'column_id' => 11,
            'schema' => ['formSchema' => ['title' => '测试'], 'fieldSchema' => []],
        ], ['X-Company-Id' => '7', 'Authorization' => 'Bearer test-token']);

        $response->assertStatus(201);
        $response->assertJsonPath('push_task_stop.failed_task_ids', [12]);
        $response->assertJsonPath('push_task_stop.warning', '关联任务停用失败');
    }

    public function test_unreadable_previous_schema_never_sends_an_empty_field_list(): void
    {
        $definitions = Mockery::mock(FormDesignerDefinitionService::class);
        $definitions->shouldReceive('resolveLatestDefinitionId')->once()->andThrow(new \RuntimeException('read failed'));
        $definitions->shouldReceive('store')->once()->andReturn(['id' => 2]);
        $this->app->instance(FormDesignerDefinitionService::class, $definitions);

        $stopper = Mockery::mock(InvalidFormPushTaskStopper::class);
        $stopper->shouldNotReceive('stop');
        $this->app->instance(InvalidFormPushTaskStopper::class, $stopper);

        $this->postJson('/api/v1/forms/designer/definitions', [
            'system_id' => 2,
            'column_id' => 11,
            'schema' => ['formSchema' => ['title' => '测试'], 'fieldSchema' => []],
        ], ['X-Company-Id' => '7', 'Authorization' => 'Bearer test-token'])
            ->assertStatus(201)
            ->assertJsonPath('push_task_stop.stopped', 0)
            ->assertJsonPath('push_task_stop.warning', '表单已保存，但无法核对删除字段及关联推送任务，请检查任务状态');
    }

    public function test_store_requires_x_company_id_header(): void
    {
        $response = $this->postJson('/api/v1/forms/designer/definitions', [
            'system_id' => 1,
            'column_id' => 1,
            'schema' => [
                'formSchema' => ['title' => '单元测试表单'],
                'fieldSchema' => [],
            ],
        ]);

        $response->assertStatus(422);
        $response->assertJsonFragment(['message' => 'company_id is required (header X-Company-Id)']);
    }

    public function test_store_rejects_invalid_schema_json_string(): void
    {
        $response = $this->postJson('/api/v1/forms/designer/definitions', [
            'system_id' => 1,
            'column_id' => 1,
            'schema' => 'not-json',
        ], ['X-Company-Id' => '1']);

        $response->assertStatus(422);
        $response->assertJsonFragment(['message' => 'schema must be valid JSON object']);
    }

    public function test_store_requires_form_schema_and_field_schema(): void
    {
        $response = $this->postJson('/api/v1/forms/designer/definitions', [
            'system_id' => 1,
            'column_id' => 1,
            'schema' => ['fieldSchema' => []],
        ], ['X-Company-Id' => '1']);

        $response->assertStatus(422);
        $response->assertJsonFragment(['message' => 'schema.formSchema is required']);
    }
}
