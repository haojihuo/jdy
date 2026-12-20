<?php

namespace Tests\Unit;

use App\Domain\Generation\Artifacts\DataFlowBuilder;
use App\Domain\Generation\Artifacts\DataFlowCatalog;
use PHPUnit\Framework\TestCase;

/**
 * 数据流展开的契约测试。
 *
 * 断言的都是「展开时看不出来、发布时才炸」的东西：列名在链路上有没有接上、
 * sum 有没有落在数值列上、输入节点的数据源占位是不是导入器认得的形状。
 */
class DataFlowBuilderTest extends TestCase
{
    /** 隐患台账的字段，够跑通一条「分组 + 比率」的完整链 */
    private function fields(): array
    {
        return [
            ['id' => 'f1', 'code' => 'hazard_no', 'label' => '隐患编号', 'type' => 'serial_number', 'parentId' => null],
            ['id' => 'f2', 'code' => 'owner_dept', 'label' => '整改责任部门', 'type' => 'department_picker', 'parentId' => null],
            ['id' => 'f3', 'code' => 'status', 'label' => '整改状态', 'type' => 'select', 'parentId' => null],
            ['id' => 'f4', 'code' => 'hazard_level', 'label' => '隐患等级', 'type' => 'select', 'parentId' => null],
            ['id' => 'f5', 'code' => 'items', 'label' => '整改明细', 'type' => 'subform', 'parentId' => null],
            ['id' => 'f6', 'code' => 'owner_dept', 'label' => '子表部门', 'type' => 'input_text', 'parentId' => 'f5'],
        ];
    }

    private function definition(array $overrides = []): array
    {
        return array_replace([
            'code' => 'hazard_close_rate_by_dept',
            'name' => '隐患整改闭环率',
            'priority' => 10,
            'schedule' => 'daily_1',
            'source' => [
                'form_key' => 'frm_hazard_item',
                'slots' => [
                    'no' => ['code' => 'hazard_no', 'label' => '隐患编号', 'type' => 'string'],
                    'dept' => ['code' => 'owner_dept', 'label' => '整改责任部门', 'type' => 'string'],
                    'status' => ['code' => 'status', 'label' => '整改状态', 'type' => 'string'],
                ],
            ],
            'steps' => [
                [
                    'type' => 'clean',
                    'name' => '列设置',
                    'keep' => [
                        ['slot' => 'dept', 'as' => '整改责任部门'],
                        ['slot' => 'no', 'as' => '隐患编号'],
                    ],
                    'formulas' => [
                        ['name' => '已闭环标记', 'type' => 'integer', 'expression' => "IF([{{status}}]='已闭环',1,0)"],
                    ],
                ],
                [
                    'type' => 'aggregate',
                    'name' => '分组',
                    'group' => [['column' => '整改责任部门', 'type' => 'string']],
                    'metrics' => [
                        ['func' => 'count', 'column' => '隐患编号', 'type' => 'string', 'as' => '隐患总数'],
                        ['func' => 'sum', 'column' => '已闭环标记', 'type' => 'integer', 'as' => '已闭环数'],
                    ],
                ],
                [
                    'type' => 'derive',
                    'name' => '指标计算',
                    'formulas' => [
                        ['name' => '闭环率(%)', 'type' => 'number', 'expression' => 'ROUND([已闭环数]/[隐患总数]*100,1)'],
                    ],
                ],
            ],
            'output' => ['name' => '输出', 'dataset_name' => '隐患整改闭环率'],
        ], $overrides);
    }

    private function build(array $definition, array $params = []): array
    {
        return (new DataFlowBuilder)->build($definition, $params, $this->fields(), 'col_hazard', '隐患登记台账');
    }

    public function test_a_full_chain_expands_into_a_linear_graph(): void
    {
        $outcome = $this->build($this->definition());
        $nodes = $outcome['data']['nodes'];
        $edges = $outcome['data']['edges'];

        $this->assertSame(
            ['input', 'field', 'aggregate', 'field', 'output'],
            array_column($nodes, 'type'),
        );

        // 链是一条线：每条边接住上一个节点
        $this->assertCount(4, $edges);
        foreach ($edges as $i => $edge) {
            $this->assertSame($nodes[$i]['client_id'], $edge['from_client_id']);
            $this->assertSame($nodes[$i + 1]['client_id'], $edge['to_client_id']);
        }

        $this->assertTrue(DataFlowBuilder::validate($outcome['data'], '隐患整改闭环率')->passed());
    }

    /** 数据源要等导入建完表单才注册，所以这里只能留占位给导入器替换 */
    public function test_the_input_node_carries_a_cube_placeholder_and_the_used_field_codes(): void
    {
        $config = $this->build($this->definition())['data']['nodes'][0]['config'];

        $this->assertSame('{{cube:col_hazard}}', $config['dataset_code']);
        $this->assertSame(['hazard_no', 'owner_dept', 'status'], $config['select_field_codes']);
    }

    /** 公式里的 {{slot}} 要换成字段 code —— 清洗求值时上下文里是上游原始行 */
    public function test_formula_placeholders_resolve_to_field_codes(): void
    {
        $clean = $this->build($this->definition())['data']['nodes'][1]['config'];

        $this->assertSame("IF([status]='已闭环','1','0')", $clean['formula_fields'][0]['expression']);
        $this->assertSame('owner_dept', $clean['selected_fields'][0]['source_column']);
        $this->assertSame('整改责任部门', $clean['selected_fields'][0]['name']);
    }

    /**
     * 数据工厂的公式求值器对 IF 分支位上的裸数字会触发一条写坏的正则（HTTP 下变成异常，
     * 发布校验报「输出字段无法从上游推导」）。清洗列最终按类型 cast，所以统一改成 '1'/'0'。
     */
    public function test_bare_numeric_if_branches_are_quoted_for_the_datafactory_evaluator(): void
    {
        $cases = [
            "IF([status]='已闭环',1,0)" => "IF([status]='已闭环','1','0')",
            'IF(LENGTH([close_time])>0,1,0)' => "IF(LENGTH([close_time])>0,'1','0')",
            "IFS([a]<0,1,[a]<=30,2.5,TRUE(),-1)" => "IFS([a]<0,'1',[a]<=30,'2.5',TRUE(),'-1')",
            // 条件位、函数参数位的数字不能动；已经带引号的分支不重复加
            "IF([x]>100,'高','低')" => "IF([x]>100,'高','低')",
            'ROUND([a]/[b]*100,1)' => 'ROUND([a]/[b]*100,1)',
            "IF([a]='x',IF([b]='y',1,0),0)" => "IF([a]='x',IF([b]='y','1','0'),'0')",
            "IF([a]=',',1,0)" => "IF([a]=',','1','0')",
            'DATEDIFF([due],TODAY())' => 'DATEDIFF([due],TODAY())',
            '[a]+1' => '[a]+1',
        ];

        foreach ($cases as $in => $expected) {
            $this->assertSame($expected, DataFlowBuilder::quoteBareNumericBranches($in), $in);
        }
    }

    /** 分组之后列名变成 field_name / alias_name，输出节点要按这套列名可见 */
    public function test_columns_flow_through_the_chain_into_the_output_node(): void
    {
        $data = $this->build($this->definition())['data'];

        $this->assertSame(
            ['整改责任部门', '隐患总数', '已闭环数', '闭环率(%)'],
            DataFlowBuilder::outputColumns($data),
        );
        $this->assertSame('隐患整改闭环率', $data['nodes'][4]['config']['output_dataset_name']);
    }

    /** 模型可以改槽位指向别的字段：它看得到这套系统真实的字段清单 */
    public function test_model_supplied_slot_overrides_win(): void
    {
        $definition = $this->definition();
        $definition['source']['slots']['dept']['code'] = 'not_here';

        $outcome = $this->build($definition, ['slotFieldKeys' => ['dept' => 'hazard_level']]);

        $this->assertSame('hazard_level', $outcome['slots']['dept']['code']);
        $this->assertSame('hazard_level', $outcome['data']['nodes'][1]['config']['selected_fields'][0]['source_column']);
    }

    /** 槽位标签对不上时按别名再找一轮 */
    public function test_slots_fall_back_to_label_and_aliases(): void
    {
        $definition = $this->definition();
        $definition['source']['slots']['dept'] = [
            'code' => 'responsible_dept',
            'label' => '责任部门',
            'aliases' => ['整改责任部门'],
            'type' => 'string',
        ];

        $this->assertSame('owner_dept', $this->build($definition)['slots']['dept']['code']);
    }

    /**
     * 必填槽位对不上就整条流不出。
     *
     * 一张少了「整改状态」的闭环率表不是「差一列」，是这个指标根本算不出来。
     */
    public function test_an_unmapped_slot_drops_the_whole_flow(): void
    {
        $definition = $this->definition();
        $definition['source']['slots']['status'] = ['code' => 'nope', 'label' => '压根没有的字段', 'type' => 'string'];

        $outcome = $this->build($definition);

        $this->assertSame([], $outcome['data']['nodes']);
        $this->assertSame('data_flow.slot_unmapped', $outcome['notes'][0]['code']);
    }

    /** 子表字段进不了数据工厂的主列，同名的 code 不能把它认回来 */
    public function test_subform_fields_are_not_eligible_sources(): void
    {
        $definition = $this->definition();
        $definition['source']['slots']['dept'] = ['code' => 'x', 'label' => '子表部门', 'type' => 'string'];

        $this->assertSame([], $this->build($definition)['data']['nodes']);
    }

    /** 引用上游没有的列 = 发布必挂，这里就要拦下来 */
    public function test_referencing_a_column_the_upstream_does_not_have_drops_the_flow(): void
    {
        $definition = $this->definition();
        $definition['steps'][1]['group'] = [['column' => '不存在的列', 'type' => 'string']];

        $outcome = $this->build($definition);

        $this->assertSame([], $outcome['data']['nodes']);
        $this->assertSame('data_flow.group_column_missing', $outcome['notes'][0]['code']);
    }

    /** sum / avg 落在文本列上，datafactory 的发布校验会直接拒 */
    public function test_numeric_aggregates_must_sit_on_numeric_columns(): void
    {
        $definition = $this->definition();
        $definition['steps'][1]['metrics'][1]['type'] = 'string';

        $outcome = $this->build($definition);

        $this->assertSame([], $outcome['data']['nodes']);
        $this->assertSame('data_flow.metric_not_numeric', $outcome['notes'][0]['code']);
    }

    public function test_row_filter_keeps_the_column_shape_and_rejects_unknown_operators(): void
    {
        $definition = $this->definition();
        array_splice($definition['steps'], 1, 0, [[
            'type' => 'row_filter',
            'name' => '筛选',
            'logic' => 'AND',
            'conditions' => [['column' => '隐患编号', 'operator' => 'like', 'value' => 'YH']],
        ]]);

        $outcome = $this->build($definition);
        $filter = $outcome['data']['nodes'][2];

        $this->assertSame('row_filter', $filter['type']);
        $this->assertSame('LIKE', $filter['config']['row_filter_conditions'][0]['operator']);
        $this->assertSame('AND', $filter['config']['row_filter_logic']);
        $this->assertTrue(DataFlowBuilder::validate($outcome['data'], '隐患整改闭环率')->passed());

        $definition['steps'][1]['conditions'][0]['operator'] = '≈';
        $this->assertSame([], $this->build($definition)['data']['nodes']);
    }

    public function test_validate_catches_a_graph_that_lost_its_output(): void
    {
        $data = $this->build($this->definition())['data'];
        array_pop($data['nodes']);
        array_pop($data['edges']);

        $report = DataFlowBuilder::validate($data, '隐患整改闭环率');

        $this->assertFalse($report->passed());
        $this->assertContains('data_flow.output_count', array_column($report->errors(), 'code'));
    }

    // ---------- 版式库 ----------

    public function test_the_catalog_is_empty_without_an_expert_and_never_mutates_in_place(): void
    {
        $catalog = new DataFlowCatalog;

        $this->assertTrue($catalog->isEmpty());

        $with = $catalog->withExpertFlows(['a' => $this->definition()]);

        $this->assertTrue($catalog->isEmpty(), '叠专家版式不能就地改动共享实例');
        $this->assertFalse($with->isEmpty());
        $this->assertNotNull($with->get('a'));
        $this->assertStringContainsString('隐患整改闭环率', $with->menu());
    }

    /** 额度不够时按 priority 从后面截断，所以清单必须是排好序的 */
    public function test_the_catalog_orders_flows_by_priority(): void
    {
        $catalog = (new DataFlowCatalog)->withExpertFlows([
            'late' => $this->definition(['code' => 'late', 'priority' => 90]),
            'early' => $this->definition(['code' => 'early', 'priority' => 5]),
        ]);

        $this->assertSame(['early', 'late'], array_keys($catalog->all()));
    }
}
