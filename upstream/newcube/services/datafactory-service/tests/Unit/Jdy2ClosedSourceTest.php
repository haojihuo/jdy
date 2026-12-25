<?php

namespace Tests\Unit;

use App\Services\DataFactory\Cube\CubeDataSourceAdapter;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/** jdy2 overlay 新增测试（契约 product/60 §4）：来源系统关了、删了、查不到状态，都不出数（旧结果留着），不会当成空表算。 */
class Jdy2ClosedSourceTest extends TestCase
{
    private function fake(array $states, int $status = 200): void
    {
        config(['datafactory.forms_url' => 'http://forms.test']);
        Http::preventStrayRequests();
        Http::fake([
            '*/system-apps/states' => Http::response($states, $status),
            'forms.test/api/v1/forms/designer/definitions*' => Http::response(['definition' => ['id' => 9, 'title' => '订单'],
                'schema' => ['fieldSchema' => [['id' => 'amount', 'code' => 'amount', 'label' => '金额', 'type' => 'number', 'parentId' => null]]]]),
            'forms.test/api/v1/forms/instances*' => Http::response(['items' => [['status' => 'submitted', 'root_values' => ['amount' => 1]]], 'pagination' => ['last_page' => 1]]),
        ]);
    }

    private function rows(int $system = 1): int
    {
        return count(app(CubeDataSourceAdapter::class)->query(24, ['system_id' => $system, 'column_id' => 2])['rows']);
    }

    public function test_open_system_reads_as_before(): void
    {
        $this->fake(['closed' => [5], 'gone' => [6], 'names' => [5 => '五', 6 => '六']]);
        $this->assertSame(1, $this->rows());
    }

    public function test_company_service_without_the_interface_reads_as_before(): void
    {
        $this->fake(['message' => 'not found'], 404);
        $this->assertSame(1, $this->rows());
    }

    public function test_closed_deleted_or_unknown_fails_with_the_reason(): void
    {
        $this->fake(['closed' => [5], 'gone' => [6], 'names' => [5 => '五金仓', 6 => '旧台账']]);
        foreach ([5 => '来源系统「五金仓」已关闭', 6 => '来源系统「旧台账」已删除'] as $id => $say) {
            try {
                $this->rows($id);
                $this->fail('应该拦住');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString($say, $e->getMessage());
            }
        }
        Http::assertNotSent(static fn ($r) => str_contains($r->url(), 'forms.test'));
    }

    public function test_unreachable_state_does_not_read(): void
    {
        $this->fake(['message' => 'x'], 500);
        $this->expectException(RuntimeException::class);
        $this->rows();
    }
}
