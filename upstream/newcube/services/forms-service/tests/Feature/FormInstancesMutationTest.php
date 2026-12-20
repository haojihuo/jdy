<?php

namespace Tests\Feature;

use Tests\TestCase;

class FormInstancesMutationTest extends TestCase
{
    public function test_update_requires_company_header(): void
    {
        $this->patchJson('/api/v1/forms/instances', [
            'definition_id' => 1,
            'mongo_instance_id' => str_repeat('a', 24),
            'root_values' => ['field_1' => 'x'],
        ])->assertStatus(422)
            ->assertJsonPath('code', 'MISSING_COMPANY_ID');
    }

    public function test_update_requires_at_least_one_mutable_field(): void
    {
        $this->patchJson('/api/v1/forms/instances', [
            'definition_id' => 1,
            'mongo_instance_id' => str_repeat('a', 24),
        ], ['X-Company-Id' => '1'])
            ->assertStatus(422);
    }

    public function test_store_accepts_empty_root_values_for_subform_only_form(): void
    {
        $this->postJson('/api/v1/forms/instances', [
            'definition_id' => 1,
            'submit_mode' => 'submit',
            'root_values' => [],
            'subform_values' => ['field_sub' => [['field_10' => 'x']]],
        ], ['X-Company-Id' => '1'])
            ->assertJsonMissingValidationErrors('root_values');
    }

    public function test_store_still_requires_root_values_key(): void
    {
        $this->postJson('/api/v1/forms/instances', [
            'definition_id' => 1,
            'submit_mode' => 'submit',
        ], ['X-Company-Id' => '1'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('root_values');
    }

    public function test_destroy_requires_mongo_instance_id(): void
    {
        $this->deleteJson('/api/v1/forms/instances', [
            'definition_id' => 1,
        ], ['X-Company-Id' => '1'])
            ->assertStatus(422);
    }

    public function test_store_subform_line_requires_values(): void
    {
        $this->postJson('/api/v1/forms/instances/subform-lines', [
            'definition_id' => 1,
            'mongo_instance_id' => str_repeat('b', 24),
            'subform_field_id' => 'field_sub',
        ], ['X-Company-Id' => '1'])
            ->assertStatus(422);
    }

    public function test_update_subform_line_requires_mongo_line_id(): void
    {
        $this->patchJson('/api/v1/forms/instances/subform-lines', [
            'definition_id' => 1,
            'mongo_instance_id' => str_repeat('c', 24),
            'values' => ['field_10' => 'x'],
        ], ['X-Company-Id' => '1'])
            ->assertStatus(422);
    }

    public function test_destroy_subform_line_requires_mongo_line_id(): void
    {
        $this->deleteJson('/api/v1/forms/instances/subform-lines', [
            'definition_id' => 1,
            'mongo_instance_id' => str_repeat('d', 24),
        ], ['X-Company-Id' => '1'])
            ->assertStatus(422);
    }
}
