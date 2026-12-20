<?php

namespace Tests\Unit;

use App\Domain\Generation\Artifacts\PatternCatalog;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Modify\BlueprintPatcher;
use App\Domain\Generation\Modify\ModifyScope;
use PHPUnit\Framework\TestCase;

/**
 * 选区是硬边界。
 *
 * 用户选了「采购」分组说「加个到货检验单」，模型顺手把「销售」里的字段也改了 ——
 * 这种事以前拦不住，用户只看到「选了也没用」。这里保证：选区外的 op 被驳回并给出
 * 可以回灌给模型的原因；分组展开到后代；在选中的分组下新建栏目是允许的；带 because
 * 的连带改动在批次里有选区内 op 时放行。
 */
class ModifyScopeTest extends TestCase
{
    private function blueprint(): Blueprint
    {
        $field = static fn (string $id, string $code, string $label, string $type = 'input_text'): array => [
            'id' => $id, 'code' => $code, 'label' => $label, 'type' => $type, 'required' => false, 'parentId' => null,
        ];

        return Blueprint::fromArray([
            'app' => ['name' => '进销存'],
            'columns' => [
                ['key' => 'g_purchase', 'name' => '采购', 'node_type' => 'group', 'parent_key' => null, 'module' => null],
                ['key' => 'f_po', 'name' => '采购订单', 'node_type' => 'form', 'parent_key' => 'g_purchase', 'module' => 'purchase'],
                ['key' => 'g_sales', 'name' => '销售', 'node_type' => 'group', 'parent_key' => null, 'module' => null],
                ['key' => 'f_so', 'name' => '销售订单', 'node_type' => 'flow_form', 'parent_key' => 'g_sales', 'module' => 'sales'],
            ],
            'forms' => [
                'f_po' => ['fieldSchema' => [$field('fld_1', 'supplier', '供应商'), $field('fld_2', 'amount', '金额', 'input_number')]],
                'f_so' => ['fieldSchema' => [$field('fld_3', 'customer', '客户'), $field('fld_4', 'amount', '金额', 'input_number')]],
            ],
        ]);
    }

    private function patcher(): BlueprintPatcher
    {
        return new BlueprintPatcher(new PatternCatalog);
    }

    public function test_no_selection_means_no_boundary(): void
    {
        $this->assertNull(ModifyScope::fromSelection($this->blueprint(), []));
        $this->assertNull(ModifyScope::fromSelection($this->blueprint(), ['kind' => 'column', 'ids' => []]));
    }

    public function test_group_selection_expands_to_descendants(): void
    {
        $scope = ModifyScope::fromSelection($this->blueprint(), ['kind' => 'column', 'ids' => ['g_purchase']]);

        $this->assertNotNull($scope);
        $this->assertEqualsCanonicalizing(['g_purchase', 'f_po'], $scope->columnKeys());
    }

    public function test_out_of_scope_op_is_rejected_with_retryable_reason(): void
    {
        $result = $this->patcher()->apply($this->blueprint(), [
            ['op' => 'rename_column', 'key' => 'f_so', 'name' => '销售合同'],
        ], ['kind' => 'column', 'ids' => ['g_purchase']]);

        $this->assertSame(0, $result['applied']);
        $this->assertFalse($result['validation']->passed());

        $issues = $result['validation']->toArray()['issues'];
        $this->assertSame('modify.rejected', $issues[0]['code']);
        $this->assertStringContainsString('销售订单', $issues[0]['message']);
        $this->assertStringContainsString('采购', $issues[0]['message']);
        $this->assertStringContainsString('because', $issues[0]['hint']);

        $this->assertSame('销售订单', $result['blueprint']->findColumn('f_so')['name']);
    }

    public function test_add_form_under_selected_group_is_allowed(): void
    {
        $result = $this->patcher()->apply($this->blueprint(), [
            ['op' => 'add_form', 'parentKey' => 'g_purchase', 'name' => '到货检验单', 'nodeType' => 'form', 'fields' => [
                ['code' => 'po_no', 'label' => '采购单号', 'type' => 'input_text'],
            ]],
        ], ['kind' => 'column', 'ids' => ['g_purchase']]);

        $this->assertTrue($result['validation']->passed(), json_encode($result['validation']->toArray(), JSON_UNESCAPED_UNICODE));
        $this->assertSame(1, $result['applied']);
        $this->assertCount(1, $result['effects']['forms_added']);
        $this->assertSame('g_purchase', $result['blueprint']->findColumn($result['effects']['forms_added'][0])['parent_key']);
    }

    public function test_add_form_under_other_group_is_rejected(): void
    {
        $result = $this->patcher()->apply($this->blueprint(), [
            ['op' => 'add_form', 'parentKey' => 'g_sales', 'name' => '退货单', 'nodeType' => 'form', 'fields' => []],
        ], ['kind' => 'column', 'ids' => ['g_purchase']]);

        $this->assertSame(0, $result['applied']);
        $this->assertFalse($result['validation']->passed());
    }

    public function test_form_selection_allows_sibling_form_in_same_group(): void
    {
        $result = $this->patcher()->apply($this->blueprint(), [
            ['op' => 'add_field', 'formKey' => 'f_po', 'field' => ['code' => 'inspector', 'label' => '质检员', 'type' => 'member_picker']],
            ['op' => 'add_form', 'parentKey' => 'g_purchase', 'name' => '采购退货单', 'nodeType' => 'form', 'fields' => []],
        ], ['kind' => 'column', 'ids' => ['f_po'], 'formKey' => 'f_po']);

        $this->assertTrue($result['validation']->passed(), json_encode($result['validation']->toArray(), JSON_UNESCAPED_UNICODE));
        $this->assertSame(2, $result['applied']);
    }

    public function test_field_selection_blocks_other_form(): void
    {
        $result = $this->patcher()->apply($this->blueprint(), [
            ['op' => 'update_field', 'formKey' => 'f_so', 'fieldId' => 'fld_3', 'set' => ['required' => true]],
        ], ['kind' => 'field', 'formKey' => 'f_po', 'ids' => ['fld_1']]);

        $this->assertSame(0, $result['applied']);
        $this->assertFalse($result['validation']->passed());
    }

    public function test_linked_change_with_because_passes_when_batch_touches_scope(): void
    {
        $result = $this->patcher()->apply($this->blueprint(), [
            ['op' => 'add_field', 'formKey' => 'f_po', 'field' => ['code' => 'so_ref', 'label' => '关联销售单', 'type' => 'input_text']],
            ['op' => 'add_field', 'formKey' => 'f_so', 'because' => '采购单要回填到销售单上', 'field' => ['code' => 'po_ref', 'label' => '关联采购单', 'type' => 'input_text']],
        ], ['kind' => 'column', 'ids' => ['g_purchase']]);

        $this->assertTrue($result['validation']->passed(), json_encode($result['validation']->toArray(), JSON_UNESCAPED_UNICODE));
        $this->assertSame(2, $result['applied']);

        $codes = array_column($result['notes'], 'code');
        $this->assertContains('modify.out_of_scope_linked', $codes);
    }

    public function test_because_alone_does_not_bypass_scope(): void
    {
        $result = $this->patcher()->apply($this->blueprint(), [
            ['op' => 'add_field', 'formKey' => 'f_so', 'because' => '我觉得应该加', 'field' => ['code' => 'x', 'label' => 'X', 'type' => 'input_text']],
        ], ['kind' => 'column', 'ids' => ['g_purchase']]);

        $this->assertSame(0, $result['applied']);
        $this->assertFalse($result['validation']->passed());
    }
}
