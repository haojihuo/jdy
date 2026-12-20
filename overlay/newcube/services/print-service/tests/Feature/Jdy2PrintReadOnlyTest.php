<?php

namespace Tests\Feature;

use App\Domain\PrintTemplate\PrintTemplateService;
use App\Infrastructure\Pdf\GotenbergClient;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** 随便填系统编号查打印模板，不能在企业库里留下空表（S06-12）；坏格子回 422 不回 500（S06-13） */
class Jdy2PrintReadOnlyTest extends TestCase
{
    public function test_reading_never_creates_the_table(): void
    {
        $src = (string) file_get_contents((new \ReflectionClass(PrintTemplateService::class))->getFileName());
        foreach (['list', 'show', 'update', 'destroy', 'setDefault'] as $name) {
            $m = new \ReflectionMethod(PrintTemplateService::class, $name);
            $body = implode("\n", array_slice(explode("\n", $src), $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1));
            $this->assertStringNotContainsString('ensureMysqlTable(', $body, $name.' 不能建表');
        }
        $this->assertStringContainsString('ensureMysqlTable(', $src, '保存时仍然要建');
    }

    public function test_broken_cells_are_a_client_error(): void
    {
        $this->mock(PrintTemplateService::class, function ($mock): void {
            $mock->shouldReceive('show')->andReturn(['template' => ['id' => 7, 'system_id' => 8, 'column_id' => 5, 'name' => 'x'], 'data' => ['cells' => [['r' => ['x'], 'c' => ['y'], 'v' => ['a' => ['b']]]], 'rowCount' => 'abc', 'merges' => 'zz']]);
        });
        $this->mock(\App\Domain\Forms\FormsDefinitionClient::class, fn ($mock) => $mock->shouldReceive('fieldSchema')->andReturn([]));
        $this->mock(GotenbergClient::class, fn ($mock) => $mock->shouldReceive('convertHtml')->andReturnNull());
        $res = $this->postJson('/api/v1/print-templates/7/export', ['instance_data' => ['root_values' => ['t' => 1]]], ['X-Company-Id' => '1', 'X-System-Id' => '8']);
        $this->assertLessThan(500, $res->status(), $res->getContent());
    }
}
