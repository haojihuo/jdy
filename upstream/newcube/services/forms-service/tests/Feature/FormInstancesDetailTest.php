<?php

namespace Tests\Feature;

use Tests\TestCase;

class FormInstancesDetailTest extends TestCase
{
    public function test_detail_requires_company_header(): void
    {
        $response = $this->getJson('/api/v1/forms/instances/detail?definition_id=1&mongo_instance_id=661f2e3d1d4b8b7a3f6d0c11');

        $response->assertStatus(422);
        $response->assertJsonPath('code', 'MISSING_COMPANY_ID');
    }

    public function test_detail_requires_definition_id_and_mongo_instance_id(): void
    {
        $response = $this->getJson('/api/v1/forms/instances/detail', [
            'X-Company-Id' => '1',
        ]);

        $response->assertStatus(422);

        $response2 = $this->getJson('/api/v1/forms/instances/detail?definition_id=1', [
            'X-Company-Id' => '1',
        ]);

        $response2->assertStatus(422);
    }

    public function test_detail_validates_mongo_instance_id_length(): void
    {
        $response = $this->getJson('/api/v1/forms/instances/detail?definition_id=1&mongo_instance_id=short', [
            'X-Company-Id' => '1',
        ]);

        $response->assertStatus(422);
    }
}
