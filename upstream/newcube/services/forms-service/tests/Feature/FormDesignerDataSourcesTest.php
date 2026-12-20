<?php

namespace Tests\Feature;

use Tests\TestCase;

class FormDesignerDataSourcesTest extends TestCase
{
    public function test_index_requires_company_header(): void
    {
        $this->getJson('/api/v1/forms/designer/data-sources?system_id=1')
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'company_id is required (header X-Company-Id)']);
    }

    public function test_index_requires_system_id(): void
    {
        $this->getJson('/api/v1/forms/designer/data-sources', [
            'X-Company-Id' => '1',
        ])
            ->assertStatus(422);
    }

    public function test_index_returns_empty_items_when_no_columns_table(): void
    {
        $response = $this->getJson('/api/v1/forms/designer/data-sources?system_id=1', [
            'X-Company-Id' => '1',
        ]);

        $response->assertOk()
            ->assertJsonPath('system_id', 1)
            ->assertJsonPath('category', 'form')
            ->assertJsonStructure(['items']);
    }
}
