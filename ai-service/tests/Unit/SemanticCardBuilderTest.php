<?php

namespace Tests\Unit;

use App\Insight\Semantic\SemanticCardBuilder;
use App\Insight\Semantic\SemanticEnricher;
use PHPUnit\Framework\TestCase;

/**
 * 语义卡：字段角色按类型推导，业务日期优先取名字像业务动作的那个，
 * 子表字段不混进顶层维度 / 度量，关系字段既认 __targetFormKey 也认 sourceColumnId。
 */
class SemanticCardBuilderTest extends TestCase
{
    private function field(string $id, string $code, string $label, string $type, array $settings = [], ?string $parent = null): array
    {
        return [
            'id' => $id, 'parentId' => $parent, 'code' => $code, 'label' => $label, 'type' => $type,
            'required' => false, 'specialSettings' => $settings,
        ];
    }

    private function dailyReport(): array
    {
        return [
            $this->field('f1', 'report_no', '报工单号', 'serial_number'),
            $this->field('f2', 'created_time', '创建时间', 'date_time', ['format' => 'YYYY-MM-DD HH:mm']),
            $this->field('f3', 'report_date', '报工日期', 'date_time', ['format' => 'YYYY-MM-DD']),
            $this->field('f4', 'line', '产线', 'select', ['options' => [['label' => '一线'], ['label' => '二线'], ['label' => '']]]),
            $this->field('f5', 'qualified_qty', '合格数量（件）', 'number', ['precision' => 0]),
            $this->field('f6', 'pass_rate', '合格率', 'number', ['numberFormat' => 'percent', 'precision' => 2]),
            $this->field('f7', 'operator', '操作工', 'member_picker'),
            $this->field('f8', 'work_order', '工单', 'select_data', ['sourceColumnId' => 77, 'selectedDisplayFields' => ['工单号']]),
            $this->field('f9', 'customer', '客户', 'select_data', ['__targetFormKey' => 'frm_customer']),
            $this->field('f10', 'items', '明细', 'subform'),
            $this->field('f11', 'sku', '物料', 'input_text', [], 'f10'),
            $this->field('f12', 'qty', '数量', 'number', ['precision' => 0], 'f10'),
            $this->field('f13', 'sep', '', 'divider'),
            $this->field('f14', 'remark', '备注', 'textarea'),
        ];
    }

    public function test_roles_business_date_and_relations_are_derived(): void
    {
        $card = (new SemanticCardBuilder)->build(
            ['key' => 'frm_daily', 'name' => '生产日报', 'node_type' => 'form', 'description' => '每天每条产线的报工'],
            $this->dailyReport(),
            ['77' => 'frm_work_order'],
        );

        $this->assertSame('frm_daily', $card['form_key']);
        $this->assertSame('每天每条产线的报工', $card['purpose']);

        // 「报工日期」比「创建时间」更像业务日期
        $this->assertSame('report_date', $card['business_date_field']);
        $this->assertSame(['created_time', 'report_date'], $card['date_fields']);

        // 顶层度量 / 维度；子表里的 qty 不在顶层度量里
        $this->assertSame(['qualified_qty', 'pass_rate'], $card['metrics']);
        $this->assertSame(['line', 'operator', 'work_order', 'customer'], $card['dimensions']);

        $byCode = array_column($card['fields'], null, 'code');
        $this->assertSame(['一线', '二线'], $byCode['line']['options']);
        $this->assertSame('件', $byCode['qualified_qty']['unit']);
        $this->assertSame('%', $byCode['pass_rate']['unit']);
        $this->assertSame('frm_work_order', $byCode['work_order']['target_form_key']);
        $this->assertSame('frm_customer', $byCode['customer']['target_form_key']);
        $this->assertSame('items', $byCode['qty']['parent']);
        $this->assertArrayNotHasKey('sep', $byCode);

        $this->assertSame(
            [['field' => 'work_order', 'label' => '工单', 'target_form_key' => 'frm_work_order'], ['field' => 'customer', 'label' => '客户', 'target_form_key' => 'frm_customer']],
            $card['relations'],
        );
        $this->assertSame([['code' => 'items', 'label' => '明细', 'children' => ['sku', 'qty']]], $card['subforms']);
        $this->assertNotEmpty($card['caveats']);
    }

    public function test_form_without_dates_says_so_in_caveats(): void
    {
        $card = (new SemanticCardBuilder)->build(['key' => 'frm_x', 'name' => 'X'], [
            $this->field('f1', 'name', '名称', 'input_text'),
        ]);

        $this->assertNull($card['business_date_field']);
        $this->assertStringContainsString('没有日期字段', implode(' ', $card['caveats']));
    }

    public function test_fingerprint_changes_only_with_structure(): void
    {
        $a = SemanticCardBuilder::fingerprint($this->dailyReport());
        $reordered = array_reverse($this->dailyReport());
        $this->assertSame($a, SemanticCardBuilder::fingerprint($reordered));

        $changed = $this->dailyReport();
        $changed[4]['label'] = '良品数';
        $this->assertNotSame($a, SemanticCardBuilder::fingerprint($changed));
    }

    public function test_enrichment_is_applied_and_carried_over(): void
    {
        $builder = new SemanticCardBuilder;
        $card = $builder->build(['key' => 'frm_daily', 'name' => '生产日报'], $this->dailyReport());

        $enriched = SemanticEnricher::apply($card, [
            'purpose' => '记录每天每条产线的实际产出',
            'synonyms' => ['产量', '报工', '', '产量'],
            'field_synonyms' => ['qualified_qty' => ['良品', '合格品'], 'nope' => ['x']],
            'caveats' => ['作废单不计产量'],
        ]);

        $this->assertSame('记录每天每条产线的实际产出', $enriched['purpose']);
        $this->assertSame(['产量', '报工'], $enriched['synonyms']);
        $byCode = array_column($enriched['fields'], null, 'code');
        $this->assertSame(['良品', '合格品'], $byCode['qualified_qty']['synonyms']);
        $this->assertContains('作废单不计产量', $enriched['caveats']);

        // 结构重建后，字段仍存在的补充要搬过去；删掉的字段不搬
        $fields = $this->dailyReport();
        unset($fields[4]); // 删掉 qualified_qty
        $rebuilt = SemanticEnricher::carryOver($enriched, $builder->build(['key' => 'frm_daily', 'name' => '生产日报'], array_values($fields)));

        $this->assertSame('记录每天每条产线的实际产出', $rebuilt['purpose']);
        $this->assertSame(['产量', '报工'], $rebuilt['synonyms']);
        $this->assertArrayNotHasKey('qualified_qty', array_column($rebuilt['fields'], null, 'code'));
    }
}
