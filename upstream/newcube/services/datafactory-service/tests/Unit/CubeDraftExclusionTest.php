<?php

namespace Tests\Unit;

use App\Services\DataFactory\Cube\CubeDataSourceAdapter;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * jdy2-g6：数据工厂从表单取数默认跳过草稿（没交上来的单子不进报表合计）；配置打开才算草稿。
 */
class CubeDraftExclusionTest extends TestCase
{
    private function fake(): void
    {
        config(['datafactory.forms_url' => 'http://forms.test']);
        Http::fake([
            '*/system-apps/states' => Http::response(['closed' => [], 'gone' => []]),
            'forms.test/api/v1/forms/designer/definitions*' => Http::response([
                'definition' => ['id' => 9, 'title' => '订单'],
                'schema' => ['fieldSchema' => [
                    ['id' => 'amount', 'code' => 'amount', 'label' => '金额', 'type' => 'number', 'parentId' => null],
                ]],
            ]),
            'forms.test/api/v1/forms/instances*' => Http::response([
                'items' => [
                    ['status' => 'submitted', 'root_values' => ['amount' => 100]],
                    ['status' => 'draft', 'root_values' => ['amount' => 999]],
                    ['status' => 'approving', 'root_values' => ['amount' => 5]],
                ],
                'pagination' => ['last_page' => 1],
            ]),
        ]);
    }

    public function test_drafts_are_skipped_by_default(): void
    {
        $this->fake();
        $out = app(CubeDataSourceAdapter::class)->query(24, ['system_id' => 1, 'column_id' => 2]);
        $amounts = array_map(static fn (array $r) => (string) reset($r), $out['rows']);
        $this->assertCount(2, $out['rows']);
        $this->assertNotContains('999', $amounts);
    }

    public function test_drafts_counted_when_configured(): void
    {
        $this->fake();
        config(['datafactory.cube_include_drafts' => true]);
        $out = app(CubeDataSourceAdapter::class)->query(24, ['system_id' => 1, 'column_id' => 2]);
        $this->assertCount(3, $out['rows']);
    }
}
