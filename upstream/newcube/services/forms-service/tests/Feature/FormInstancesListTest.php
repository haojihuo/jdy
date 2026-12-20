<?php

namespace Tests\Feature;

use Tests\TestCase;

class FormInstancesListTest extends TestCase
{
    public function test_index_requires_company_header(): void
    {
        $response = $this->getJson('/api/v1/forms/instances?definition_id=1');

        $response->assertStatus(422);
        $response->assertJsonPath('code', 'MISSING_COMPANY_ID');
    }

    public function test_index_requires_definition_id(): void
    {
        $response = $this->getJson('/api/v1/forms/instances', [
            'X-Company-Id' => '1',
        ]);

        $response->assertStatus(422);
    }

    public function test_subform_lines_requires_company_header(): void
    {
        $response = $this->getJson('/api/v1/forms/instances/subform-lines?definition_id=1&mongo_instance_id=661f2e3d1d4b8b7a3f6d0c11&subform_field_id=a');

        $response->assertStatus(422);
        $response->assertJsonPath('code', 'MISSING_COMPANY_ID');
    }

    public function test_subform_lines_requires_subform_field_id(): void
    {
        $response = $this->getJson('/api/v1/forms/instances/subform-lines?definition_id=1&mongo_instance_id=661f2e3d1d4b8b7a3f6d0c11', [
            'X-Company-Id' => '1',
        ]);

        $response->assertStatus(422);
    }
}
