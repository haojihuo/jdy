<?php

namespace Tests\Feature;

use App\Domain\Workflow\Runtime\ApprovalFieldVisibility;
use Tests\TestCase;

/**
 * 审批节点字段可见性：审批人在哪个节点、该节点隐藏了什么、隐藏的值是否真的没下发。
 */
class ApprovalFieldVisibilityTest extends TestCase
{
    private ApprovalFieldVisibility $visibility;

    protected function setUp(): void
    {
        parent::setUp();
        $this->visibility = new ApprovalFieldVisibility;
    }

    public function test_collects_hidden_fields_of_the_task_node(): void
    {
        $hidden = $this->visibility->hiddenFieldIds(
            $this->snapshot(),
            [['id' => 11, 'node_id' => 'approval_1']],
        );

        $this->assertSame(['f_remark'], $hidden);
    }

    public function test_node_without_hidden_fields_returns_empty(): void
    {
        $hidden = $this->visibility->hiddenFieldIds(
            $this->snapshot(),
            [['id' => 12, 'node_id' => 'approval_2']],
        );

        $this->assertSame([], $hidden);
    }

    public function test_task_id_pins_the_node_when_viewer_has_several_tasks(): void
    {
        $tasks = [
            ['id' => 11, 'node_id' => 'approval_1'],
            ['id' => 12, 'node_id' => 'approval_2'],
        ];

        $this->assertSame([], $this->visibility->hiddenFieldIds($this->snapshot(), $tasks, 12));
        $this->assertSame(['f_remark'], $this->visibility->hiddenFieldIds($this->snapshot(), $tasks, 11));
    }

    public function test_falls_back_to_union_across_tasks_without_task_id(): void
    {
        // 定位不到具体任务时从严：任一节点隐藏就隐藏
        $hidden = $this->visibility->hiddenFieldIds($this->snapshot(), [
            ['id' => 11, 'node_id' => 'approval_1'],
            ['id' => 12, 'node_id' => 'approval_2'],
        ]);

        $this->assertSame(['f_remark'], $hidden);
    }

    public function test_finds_nodes_nested_in_condition_branches(): void
    {
        $hidden = $this->visibility->hiddenFieldIds(
            $this->snapshot(),
            [['id' => 21, 'node_id' => 'branch_approval']],
        );

        $this->assertSame(['f_salary'], $hidden);
    }

    public function test_unknown_node_returns_empty(): void
    {
        $this->assertSame([], $this->visibility->hiddenFieldIds($this->snapshot(), [
            ['id' => 99, 'node_id' => 'nope'],
        ]));
    }

    public function test_strips_root_value_by_code(): void
    {
        $stripped = $this->visibility->strip(
            ['title' => '请假', 'remark' => '涉密说明'],
            ['f_remark'],
            ['f_remark' => 'remark'],
        );

        $this->assertSame(['title' => '请假'], $stripped);
    }

    public function test_strips_subform_column_from_both_copies(): void
    {
        $formData = [
            'items' => [
                ['name' => '差旅', 'amount' => 100],
                ['name' => '餐费', 'amount' => 50],
            ],
            '_subforms' => [
                'f_items' => [
                    ['name' => '差旅', 'amount' => 100],
                    ['name' => '餐费', 'amount' => 50],
                ],
            ],
        ];

        $stripped = $this->visibility->strip(
            $formData,
            ['f_amount'],
            ['f_items' => 'items', 'f_amount' => 'amount'],
        );

        $this->assertSame([['name' => '差旅'], ['name' => '餐费']], $stripped['items']);
        $this->assertSame([['name' => '差旅'], ['name' => '餐费']], $stripped['_subforms']['f_items']);
    }

    public function test_strips_whole_subform_when_container_is_hidden(): void
    {
        $formData = [
            'title' => '报销',
            'items' => [['name' => '差旅']],
            '_subforms' => ['f_items' => [['name' => '差旅']]],
        ];

        $stripped = $this->visibility->strip($formData, ['f_items'], ['f_items' => 'items']);

        $this->assertSame(['title' => '报销', '_subforms' => []], $stripped);
    }

    public function test_leaves_attachment_lists_alone(): void
    {
        // 附件行的键是 id/url/name，不能被同名字段 code 误伤
        $formData = [
            'attach' => [['id' => 'a1', 'name' => 'a.png', 'url' => 'http://x/a.png']],
            'name' => '张三',
        ];

        $stripped = $this->visibility->strip($formData, ['f_name'], ['f_name' => 'name']);

        $this->assertSame([['id' => 'a1', 'name' => 'a.png', 'url' => 'http://x/a.png']], $stripped['attach']);
        $this->assertArrayNotHasKey('name', $stripped);
    }

    public function test_without_code_map_only_field_id_keys_can_be_stripped(): void
    {
        // 本次改动之前创建的实例没有 field_map，root 值剪不掉，至少不报错
        $formData = ['remark' => '涉密说明', '_subforms' => ['f_items' => [['name' => 'x']]]];

        $stripped = $this->visibility->strip($formData, ['f_remark', 'f_items'], []);

        $this->assertSame(['remark' => '涉密说明', '_subforms' => []], $stripped);
    }

    public function test_collects_editable_fields_of_the_task_node(): void
    {
        $editable = $this->visibility->editableFieldIds(
            $this->snapshot(),
            [['id' => 11, 'node_id' => 'approval_1']],
        );

        $this->assertSame(['f_title'], $editable);
    }

    public function test_readonly_and_legacy_visible_are_not_editable(): void
    {
        // approval_2 上的字段标的是只读，早期数据里等价的 'visible' 同样不该算可编辑
        $this->assertSame([], $this->visibility->editableFieldIds(
            $this->snapshot(),
            [['id' => 12, 'node_id' => 'approval_2']],
        ));

        $legacy = ['nodes' => [[
            'id' => 'approval_legacy',
            'type' => 'approval',
            'fields' => [['fieldId' => 'f_title', 'visibility' => 'visible']],
        ]]];

        $this->assertSame([], $this->visibility->editableFieldIds(
            $legacy,
            [['id' => 13, 'node_id' => 'approval_legacy']],
        ));
    }

    public function test_editable_fields_are_pinned_by_task_id(): void
    {
        $tasks = [
            ['id' => 11, 'node_id' => 'approval_1'],
            ['id' => 12, 'node_id' => 'approval_2'],
        ];

        $this->assertSame(['f_title'], $this->visibility->editableFieldIds($this->snapshot(), $tasks, 11));
        $this->assertSame([], $this->visibility->editableFieldIds($this->snapshot(), $tasks, 12));
    }

    public function test_no_hidden_fields_returns_form_data_untouched(): void
    {
        $formData = ['title' => '请假', '_subforms' => ['f_items' => [['name' => 'x']]]];

        $this->assertSame($formData, $this->visibility->strip($formData, [], ['f_remark' => 'remark']));
    }

    /**
     * 开始 → 审批1（隐藏备注）→ 条件（分支内审批隐藏薪资）→ 审批2（不隐藏）
     *
     * @return array<string, mixed>
     */
    private function snapshot(): array
    {
        return [
            'nodes' => [
                ['id' => 'start', 'type' => 'start'],
                [
                    'id' => 'approval_1',
                    'type' => 'approval',
                    'fields' => [
                        ['fieldId' => 'f_title', 'visibility' => 'editable'],
                        ['fieldId' => 'f_remark', 'visibility' => 'hidden'],
                    ],
                ],
                [
                    'id' => 'condition_1',
                    'type' => 'condition',
                    'branches' => [
                        [
                            'id' => 'b1',
                            'children' => [
                                [
                                    'id' => 'branch_approval',
                                    'type' => 'approval',
                                    'fields' => [
                                        ['fieldId' => 'f_salary', 'visibility' => 'hidden'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
                [
                    'id' => 'approval_2',
                    'type' => 'approval',
                    'fields' => [['fieldId' => 'f_title', 'visibility' => 'readonly']],
                ],
            ],
        ];
    }
}
