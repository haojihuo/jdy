<?php

namespace Tests\Feature;

use App\Domain\Forms\FormsDefinitionClient;
use App\Domain\PrintTemplate\PrintTemplateService;
use App\Infrastructure\Pdf\GotenbergClient;
use Mockery\MockInterface;
use Tests\TestCase;

class PrintTemplateExportTest extends TestCase
{
    public function test_export_requires_x_system_id(): void
    {
        $response = $this->postJson('/api/v1/print-templates/1/export', [], [
            'X-Company-Id' => '1',
        ]);

        $response->assertStatus(422)
            ->assertJsonFragment(['message' => 'system_id is required (header X-System-Id)']);
    }

    public function test_single_export_returns_html_when_gotenberg_is_unavailable(): void
    {
        $this->mockTemplate(8, 5);
        $this->mock(FormsDefinitionClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('fieldSchema')->once()->andReturn([
                ['code' => 'title', 'type' => 'input'],
            ]);
        });
        $this->mock(GotenbergClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('convertHtml')->once()->andReturnNull();
        });

        $response = $this->postJson('/api/v1/print-templates/4/export', [
            'instance_data' => ['root_values' => ['title' => '订单 A']],
        ], [
            'X-Company-Id' => '1',
            'X-System-Id' => '8',
        ]);

        $response->assertOk()
            ->assertJsonPath('message', 'Gotenberg not available, returning HTML')
            ->assertJsonPath('html', fn (string $html): bool => str_contains($html, '订单 A'));
    }

    public function test_batch_export_returns_pdf_for_the_header_scoped_template(): void
    {
        $this->mockTemplate(8, 5);
        $this->mock(FormsDefinitionClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('fieldSchema')->once()->with(1, 8, 5, null)->andReturn([
                ['code' => 'title', 'type' => 'input'],
            ]);
        });
        $this->mock(GotenbergClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('convertHtml')
                ->once()
                ->withArgs(fn (string $html, int $timeout): bool => str_contains($html, '订单 A')
                    && str_contains($html, '订单 B')
                    && $timeout === 70)
                ->andReturn('%PDF-1.7 batch');
        });

        $response = $this->postJson('/api/v1/print-templates/4/export-batch', [
            'instances' => [
                ['root_values' => ['title' => '订单 A']],
                ['root_values' => ['title' => '订单 B']],
            ],
        ], [
            'X-Company-Id' => '1',
            'X-System-Id' => '8',
        ]);

        $response->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertContent('%PDF-1.7 batch');
    }

    private function mockTemplate(int $systemId, int $columnId): void
    {
        $this->mock(PrintTemplateService::class, function (MockInterface $mock) use ($systemId, $columnId): void {
            $mock->shouldReceive('show')->once()->with(1, 4, $systemId)->andReturn([
                'template' => [
                    'id' => 4,
                    'system_id' => $systemId,
                    'column_id' => $columnId,
                    'name' => '订单模板',
                ],
                'data' => [
                    'cells' => [[[
                        'value' => '{{标题}}',
                        'style' => [],
                        'merge' => null,
                        'binding' => [
                            'type' => 'field',
                            'fieldCode' => 'title',
                            'fieldLabel' => '标题',
                        ],
                    ]]],
                    'rowHeights' => [24],
                    'colWidths' => [100],
                    'merges' => [],
                    'paper' => [
                        'type' => 'A4',
                        'orientation' => 'portrait',
                        'margins' => ['top' => 10, 'right' => 10, 'bottom' => 10, 'left' => 10],
                    ],
                    'printOptions' => [],
                ],
            ]);
        });
    }
}
