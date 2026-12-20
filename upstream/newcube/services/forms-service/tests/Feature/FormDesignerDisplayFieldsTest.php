<?php

namespace Tests\Feature;

use App\Domain\Forms\FormDesignerDisplayFieldService;
use Tests\TestCase;

class FormDesignerDisplayFieldsTest extends TestCase
{
    public function test_display_fields_requires_company_header(): void
    {
        $this->getJson('/api/v1/forms/designer/data-sources/display-fields?definition_id=1')
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'company_id is required (header X-Company-Id)']);
    }

    public function test_display_fields_requires_definition_or_column(): void
    {
        $this->getJson('/api/v1/forms/designer/data-sources/display-fields', [
            'X-Company-Id' => '1',
        ])
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'definition_id or (system_id and column_id) is required']);
    }

    public function test_display_fields_returns_404_when_source_column_deleted(): void
    {
        $this->mock(FormDesignerDisplayFieldService::class, function ($mock): void {
            $mock->shouldReceive('listDisplayFields')
                ->once()
                ->with(1, null, 7, 9, true)
                ->andThrow(new \RuntimeException(FormDesignerDisplayFieldService::ERR_SOURCE_COLUMN_DELETED));
        });

        $this->getJson('/api/v1/forms/designer/data-sources/display-fields?system_id=7&column_id=9&require_active_column=1', [
            'X-Company-Id' => '1',
        ])
            ->assertStatus(404)
            ->assertJsonFragment(['code' => 'SOURCE_FORM_DELETED']);
    }

    public function test_display_fields_skips_column_check_by_default(): void
    {
        $this->mock(FormDesignerDisplayFieldService::class, function ($mock): void {
            $mock->shouldReceive('listDisplayFields')
                ->once()
                ->with(1, null, 7, 9, false)
                ->andReturn(['definition_id' => 3, 'column_id' => 9, 'system_id' => 7, 'form_title' => null, 'items' => []]);
        });

        $this->getJson('/api/v1/forms/designer/data-sources/display-fields?system_id=7&column_id=9', [
            'X-Company-Id' => '1',
        ])
            ->assertOk()
            ->assertJsonFragment(['definition_id' => 3]);
    }
}
