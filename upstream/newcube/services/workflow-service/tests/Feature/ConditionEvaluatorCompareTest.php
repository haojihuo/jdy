<?php

namespace Tests\Feature;

use App\Domain\Workflow\Runtime\ApprovalFormValues;
use App\Domain\Workflow\Runtime\ConditionEvaluator;
use Tests\TestCase;

class ConditionEvaluatorCompareTest extends TestCase
{
    public function test_number_range_includes_both_ends(): void
    {
        $this->assertTrue($this->hit(16, 'between', '1', '16'));
        $this->assertTrue($this->hit(1, 'between', '1', '16'));
        $this->assertFalse($this->hit(17, 'between', '1', '16'));
    }

    public function test_date_range_compares_as_text_not_number(): void
    {
        $this->assertTrue($this->hit('2026-08-14', 'between', '2026-08-01', '2026-08-31'));
        $this->assertFalse($this->hit('2026-09-01', 'gte', '2026-10-01'));
        $this->assertTrue($this->hit('2026-10-01', 'gte', '2026-08-14'));
    }

    public function test_empty_expect_does_not_count_as_zero(): void
    {
        $this->assertFalse($this->hit(5, 'gt', ''));
        $this->assertFalse($this->hit(5, 'between', '', '10'));
    }

    public function test_checkbox_contains_any_and_all(): void
    {
        $picked = ['差旅', '餐费'];

        $this->assertTrue($this->hit($picked, 'containsAny', '餐费,办公'));
        $this->assertFalse($this->hit($picked, 'containsAny', '办公,住宿'));
        $this->assertTrue($this->hit($picked, 'containsAll', '差旅,餐费'));
        $this->assertFalse($this->hit($picked, 'containsAll', '差旅,办公'));
    }

    public function test_checkbox_equals_ignores_order(): void
    {
        $this->assertTrue($this->hit(['餐费', '差旅'], 'eq', '差旅,餐费'));
        $this->assertFalse($this->hit(['餐费'], 'eq', '差旅,餐费'));
    }

    public function test_text_contains_is_substring(): void
    {
        $this->assertTrue($this->hit('请假申请说明', 'contains', '请假'));
        $this->assertFalse($this->hit('请假申请说明', 'contains', '报销'));
    }

    public function test_member_object_matches_by_id_not_json(): void
    {
        $person = ['id' => '77', 'name' => '叶子'];

        $this->assertTrue($this->hit($person, 'eq', '77'));
        $this->assertTrue($this->hit($person, 'in', '12,77'));
        $this->assertFalse($this->hit($person, 'in', '12,34'));
        $this->assertTrue($this->hit($person, 'notIn', '12,34'));
        $this->assertFalse($this->hit($person, 'eq', '叶子'));
    }

    public function test_member_list_uses_set_operators(): void
    {
        $picked = [
            ['id' => '12', 'name' => 'Edward He'],
            ['id' => '34', 'name' => '叶子'],
        ];

        $this->assertTrue($this->hit($picked, 'containsAny', '34,99'));
        $this->assertFalse($this->hit($picked, 'containsAny', '99'));
        $this->assertTrue($this->hit($picked, 'containsAll', '12,34'));
        $this->assertFalse($this->hit($picked, 'containsAll', '12,99'));
        $this->assertTrue($this->hit($picked, 'eq', '34,12'));
    }

    public function test_include_empty_matches_blank_actual(): void
    {
        $this->assertTrue($this->hit(null, 'in', '12,34', '', true));
        $this->assertTrue($this->hit([], 'containsAny', '12', '', true));
        $this->assertFalse($this->hit(null, 'notIn', '12', '', true));
        $this->assertFalse($this->hit(['id' => '12', 'name' => '叶子'], 'in', '', '', true));
        $this->assertTrue($this->hit(['id' => '12', 'name' => '叶子'], 'in', '12', '', true));
    }

    private function hit(
        mixed $actual,
        string $operator,
        string $value,
        string $value2 = '',
        bool $includeEmpty = false,
    ): bool {
        $values = ApprovalFormValues::of(
            ['field_1' => $actual],
            '{"codes":{"f1":"field_1"},"subforms":{}}'
        );
        $branch = (new ConditionEvaluator)->matchBranch([
            'id' => 'c1',
            'type' => 'condition',
            'branches' => [
                [
                    'id' => 'b1',
                    'priority' => 1,
                    'condition' => [
                        'logic' => 'all',
                        'rules' => [[
                            'id' => 'r1',
                            'fieldId' => 'f1',
                            'operator' => $operator,
                            'value' => $value,
                            'value2' => $value2,
                            'includeEmpty' => $includeEmpty,
                        ]],
                    ],
                ],
                ['id' => 'b_default', 'priority' => 99, 'isDefault' => true],
            ],
        ], $values);

        return ($branch['branch']['id'] ?? '') === 'b1';
    }
}
