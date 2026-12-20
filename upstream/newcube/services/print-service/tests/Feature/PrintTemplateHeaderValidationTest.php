<?php

namespace Tests\Feature;

use Tests\TestCase;

class PrintTemplateHeaderValidationTest extends TestCase
{
    public function test_list_requires_x_system_id(): void
    {
        $response = $this->getJson('/api/v1/print-templates?system_id=1&column_id=1', [
            'X-Company-Id' => '1',
        ]);

        $response->assertStatus(422)
            ->assertJsonFragment(['message' => 'system_id is required (header X-System-Id)']);
    }

    public function test_list_rejects_mismatched_query_system_id(): void
    {
        $response = $this->getJson('/api/v1/print-templates?system_id=2&column_id=1', [
            'X-Company-Id' => '1',
            'X-System-Id' => '1',
        ]);

        $response->assertStatus(422)
            ->assertJsonFragment(['message' => 'system_id in query must match header X-System-Id']);
    }

    public function test_store_rejects_mismatched_body_system_id(): void
    {
        $response = $this->postJson('/api/v1/print-templates', [
            'system_id' => 2,
            'column_id' => 1,
            'name' => 't',
            'data' => ['cells' => []],
        ], [
            'X-Company-Id' => '1',
            'X-System-Id' => '1',
        ]);

        $response->assertStatus(422)
            ->assertJsonFragment(['message' => 'system_id in body must match header X-System-Id']);
    }

    public function test_show_requires_x_company_id(): void
    {
        $response = $this->getJson('/api/v1/print-templates/1', [
            'X-System-Id' => '1',
        ]);

        $response->assertStatus(422)
            ->assertJsonFragment(['message' => 'company_id is required (header X-Company-Id)']);
    }
}
