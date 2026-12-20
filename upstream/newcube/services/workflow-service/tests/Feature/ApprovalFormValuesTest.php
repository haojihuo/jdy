<?php

namespace Tests\Feature;

use App\Domain\Workflow\Runtime\ApprovalFormValues;
use App\Domain\Workflow\Runtime\ApproverResolver;
use App\Domain\Workflow\Runtime\ConditionEvaluator;
use Tests\TestCase;

/**
 * 审批侧按字段 id 取值：form_data 以 code 为键，靠启流时存下的 field_map 换算。
 *
 * 表单结构：标题(f_title→field_1)、经办人(f_owner→field_2)、明细子表(f_items→field_3)
 * 内含金额列(f_amount→field_4)。
 */
class ApprovalFormValuesTest extends TestCase
{
    private const FIELD_MAP = '{"codes":{"f_title":"field_1","f_owner":"field_2","f_items":"field_3","f_amount":"field_4"},"subforms":{"f_amount":"f_items"}}';

    public function test_reads_root_value_by_field_id(): void
    {
        $this->assertSame('请假申请', $this->values()->get('f_title'));
    }

    public function test_unknown_field_reads_null(): void
    {
        $this->assertNull($this->values()->get('f_nope'));
    }

    public function test_falls_back_to_field_id_key_without_map(): void
    {
        // 旧实例没有 field_map：调用方给的 id 恰好就是数据键时仍能取到
        $values = ApprovalFormValues::of(['f_title' => '请假申请'], '');

        $this->assertSame('请假申请', $values->get('f_title'));
    }

    public function test_reads_nested_root_values_structure(): void
    {
        $values = ApprovalFormValues::of(['root_values' => ['field_1' => '请假申请']], self::FIELD_MAP);

        $this->assertSame('请假申请', $values->get('f_title'));
    }

    public function test_subform_column_locates_rows_of_its_own_subform(): void
    {
        $rows = $this->values()->subformRows('f_amount');

        $this->assertCount(2, $rows);
        $this->assertSame(100, $this->values()->columnValue($rows[0], 'f_amount'));
        $this->assertSame(50, $this->values()->columnValue($rows[1], 'f_amount'));
    }

    public function test_subform_container_locates_its_own_rows(): void
    {
        $this->assertCount(2, $this->values()->subformRows('f_items'));
    }

    public function test_condition_matches_on_root_field(): void
    {
        $branch = (new ConditionEvaluator)->matchBranch(
            $this->conditionNode('f_title', 'eq', '请假申请'),
            $this->values()
        );

        $this->assertSame('b1', $branch['branch']['id']);
    }

    public function test_condition_falls_to_default_when_value_differs(): void
    {
        $branch = (new ConditionEvaluator)->matchBranch(
            $this->conditionNode('f_title', 'eq', '报销申请'),
            $this->values()
        );

        $this->assertSame('b_default', $branch['branch']['id']);
    }

    public function test_condition_matches_when_any_subform_row_satisfies(): void
    {
        $node = $this->conditionNode('f_amount', 'gt', '80');
        $node['branches'][0]['condition']['rules'][0]['isSubfield'] = true;

        $branch = (new ConditionEvaluator)->matchBranch($node, $this->values());

        $this->assertSame('b1', $branch['branch']['id']);
    }

    public function test_condition_misses_when_no_subform_row_satisfies(): void
    {
        $node = $this->conditionNode('f_amount', 'gt', '500');
        $node['branches'][0]['condition']['rules'][0]['isSubfield'] = true;

        $branch = (new ConditionEvaluator)->matchBranch($node, $this->values());

        $this->assertSame('b_default', $branch['branch']['id']);
    }

    public function test_member_field_approver_resolves_from_form_value(): void
    {
        $ids = (new ApproverResolver)->resolve(
            ['mode' => 'memberField', 'memberFieldId' => 'f_owner'],
            1,
            $this->values()
        );

        $this->assertSame([77], $ids);
    }

    public function test_member_field_approver_is_empty_when_field_not_filled(): void
    {
        $values = ApprovalFormValues::of(['field_1' => '请假申请'], self::FIELD_MAP);

        $ids = (new ApproverResolver)->resolve(
            ['mode' => 'memberField', 'memberFieldId' => 'f_owner'],
            1,
            $values
        );

        $this->assertSame([], $ids);
    }

    private function values(): ApprovalFormValues
    {
        return ApprovalFormValues::of([
            'field_1' => '请假申请',
            'field_2' => [['id' => 77, 'name' => '张三']],
            'field_3' => [['field_4' => 100], ['field_4' => 50]],
            '_subforms' => [
                'f_items' => [['field_4' => 100], ['field_4' => 50]],
            ],
        ], self::FIELD_MAP);
    }

    /**
     * @return array<string, mixed>
     */
    private function conditionNode(string $fieldId, string $operator, string $value): array
    {
        return [
            'id' => 'condition_1',
            'type' => 'condition',
            'branches' => [
                [
                    'id' => 'b1',
                    'priority' => 1,
                    'condition' => [
                        'logic' => 'all',
                        'rules' => [
                            [
                                'id' => 'r1',
                                'fieldId' => $fieldId,
                                'operator' => $operator,
                                'value' => $value,
                            ],
                        ],
                    ],
                ],
                ['id' => 'b_default', 'priority' => 99, 'isDefault' => true],
            ],
        ];
    }
}
