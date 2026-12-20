<?php

namespace Tests\Feature;

use App\Insight\Semantic\SemanticCardBuilder;
use App\Models\AiFormSemantic;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** FD8 E05 P2-4：问数语义卡列表带指标 / 维度的中文名，推荐问题不露字段 key */
class Fd8InsightLabelsTest extends TestCase
{
    use RefreshDatabase;

    public function test_semantics_carry_field_labels(): void
    {
        $field = static fn (string $id, string $code, string $label, string $type, array $settings = []): array => ['id' => $id, 'parentId' => null, 'code' => $code, 'label' => $label, 'type' => $type, 'required' => false, 'specialSettings' => $settings];
        $card = (new SemanticCardBuilder)->build(['key' => 'frm_visit', 'name' => '访客登记', 'node_type' => 'form', 'description' => ''], [
            $field('f1', 'visit_date', '来访日期', 'date_time'),
            $field('f2', 'visit_reason', '来访事由', 'select', ['options' => [['label' => '面试'], ['label' => '送货']]]),
            $field('f3', 'visit_duration', '停留时长(小时)', 'number'),
        ]);
        AiFormSemantic::query()->create([
            'company_id' => 7, 'system_app_id' => 18, 'column_id' => 102, 'definition_id' => 502, 'column_key' => 'frm_visit',
            'name' => '访客登记', 'node_type' => 'form', 'card' => $card, 'source' => 'generated', 'fingerprint' => 'x', 'stale' => false,
        ]);
        $row = $this->getJson('/api/v1/ai/insight/systems/18/semantics', ['X-Company-Id' => '7', 'X-User-Id' => '42'])->assertOk()->json('data.0');
        $this->assertNotEmpty($row['metrics']);
        $this->assertCount(count($row['metrics']), $row['metric_labels']);
        $this->assertCount(count($row['dimensions']), $row['dimension_labels']);
        $labels = ['visit_date' => '来访日期', 'visit_reason' => '来访事由', 'visit_duration' => '停留时长(小时)'];
        foreach ($row['metrics'] as $i => $code) {
            $this->assertSame($labels[$code] ?? $code, $row['metric_labels'][$i]);
        }
        foreach ($row['dimensions'] as $i => $code) {
            $this->assertSame($labels[$code] ?? $code, $row['dimension_labels'][$i]);
        }
    }
}
