<?php

namespace Tests\Unit;

use App\Domain\Generation\Artifacts\Dashboard\ReportViewApplier;
use App\Domain\Generation\Artifacts\PageBuilder;
use App\Domain\Generation\Artifacts\PlatformFormula;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Publish\PageSchemaBuilder;
use PHPUnit\Framework\TestCase;

/**
 * jdy2-g6：
 *  - 两个日期相减的 DATEDIFF([a],[b]) 改写成求值器能算的日序号相减（以前不改写，整段按 0 算）；
 *  - 报表的「只看前 N 名 / 排序」（params.view）真正落到看板组件的 limit / sort 上。
 */
class G6ReportViewAndDateDiffTest extends TestCase
{
    public function test_datediff_between_two_dates_is_rewritten_to_serial_difference(): void
    {
        $out = PlatformFormula::rewrite('DATEDIFF([plan_finish],[plan_start])');
        $this->assertStringNotContainsString('DATEDIFF', $out);
        $this->assertSame('('.PlatformFormula::daysBetween('[plan_start]', '[plan_finish]').')', $out);

        // 和「距今」的两种写法混在一起也各改各的
        $mixed = PlatformFormula::rewrite('IF(DATEDIFF([due],TODAY())<0,DATEDIFF([closed],[due]),0)');
        $this->assertStringNotContainsString('DATEDIFF', $mixed);
        $this->assertStringContainsString(PlatformFormula::daysUntil('[due]'), $mixed);
        $this->assertStringContainsString(PlatformFormula::daysBetween('[due]', '[closed]'), $mixed);
    }

    private function blueprint(array $dashboards = []): Blueprint
    {
        $field = static fn (string $code, string $label, string $type = 'input_text', bool $required = false): array => [
            'id' => $code, 'code' => $code, 'label' => $label, 'type' => $type, 'required' => $required, 'parentId' => null,
        ];

        return Blueprint::fromArray([
            'app' => ['name' => '消防管理系统'],
            'columns' => [['key' => 'frm_fix', 'name' => '隐患整改单', 'node_type' => 'form', 'parent_key' => null, 'module' => 'safety']],
            'forms' => ['frm_fix' => ['fieldSchema' => [
                $field('fix_no', '整改单编号', 'input_text', true),
                $field('owner_dept', '责任部门', 'select'),
                $field('cost', '整改投入金额', 'number'),
            ]]],
            'dashboards' => $dashboards,
        ]);
    }

    private function flow(array $view, string $by = '隐患整改数', string $func = 'count', string $field = '整改单编号'): array
    {
        return [
            '__columnKey' => 'frm_fix',
            'form_name' => '隐患整改单',
            'kind' => 'report',
            'pattern_code' => 'report__abcd1234',
            'name' => '各部门整改排行',
            'params' => ['view' => $view],
            'slots' => ['dept' => ['code' => 'owner_dept', 'label' => '责任部门', 'type' => 'select']],
            'data' => ['nodes' => [[
                'type' => 'aggregate',
                'config' => [
                    'groupFields' => [['fieldCode' => '责任部门', 'fieldName' => '责任部门']],
                    'metrics' => [['aliasName' => $by, 'fieldCode' => $field, 'fieldName' => $field, 'aggregateFunc' => $func]],
                ],
            ]]],
        ];
    }

    public function test_view_lands_on_the_matching_chart_with_limit_sort_and_metric(): void
    {
        $board = ['__columnKey' => 'frm_cockpit', 'name' => '驾驶舱', '__designed' => 'ai', 'widgets' => [
            ['id' => 'w1', 'kind' => 'bar', 'title' => '整改单按部门分布', 'column_key' => 'frm_fix',
                'dimension' => ['code' => 'owner_dept', 'label' => '责任部门'],
                'metric' => ['code' => 'fix_no', 'label' => '整改单编号', 'aggregation' => 'count', 'alias' => '条数'],
                'position' => ['x' => 0, 'y' => 0, 'w' => 30, 'h' => 32]],
        ]];
        $bp = $this->blueprint([$board]);

        $res = ReportViewApplier::apply($bp, $bp->dashboards(), $this->flow(['sort' => 'desc', 'by' => '整改投入合计', 'limit' => 10], '整改投入合计', 'sum', '整改投入金额'));

        $w = $res['dashboards'][0]['widgets'][0];
        $this->assertSame(['整改单按部门分布'], $res['applied']);
        $this->assertSame(10, $w['limit']);
        $this->assertSame('desc', $w['sort']);
        $this->assertSame(['code' => 'cost', 'label' => '整改投入金额', 'aggregation' => 'sum', 'alias' => '整改投入合计'], $w['metric']);
        $this->assertStringContainsString('只显示前 10 名', ReportViewApplier::describe('各部门整改排行', ['sort' => 'desc', 'limit' => 10], $res));

        // 发布时写进组件样式：柱状图读 limit + sort
        $schema = (new PageSchemaBuilder)->dashboard(9, '驾驶舱', $res['dashboards'][0]['widgets'], ['frm_fix' => 7], ['frm_fix' => '隐患整改单']);
        $json = json_encode($schema, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('"limit":10', $json);
        $this->assertStringContainsString('"limitEnabled":true', $json);
        $this->assertStringContainsString('"sort":"metric_desc"', $json);
    }

    public function test_no_matching_chart_adds_a_ranking_on_the_first_board(): void
    {
        $board = ['__columnKey' => 'frm_cockpit', 'name' => '驾驶舱', 'widgets' => [
            ['id' => 'w1', 'kind' => 'metric', 'title' => '整改单总数', 'column_key' => 'frm_fix',
                'metric' => ['code' => 'fix_no', 'label' => '整改单编号', 'aggregation' => 'count'],
                'position' => ['x' => 0, 'y' => 0, 'w' => 15, 'h' => 12]],
        ]];
        $bp = $this->blueprint([$board]);

        $res = ReportViewApplier::apply($bp, $bp->dashboards(), $this->flow(['sort' => 'asc', 'by' => '隐患整改数', 'limit' => 5]));

        $this->assertTrue($res['added']);
        $added = $res['dashboards'][0]['widgets'][1];
        $this->assertSame('ranking', $added['kind']);
        $this->assertSame('owner_dept', $added['dimension']['code']);
        $this->assertSame(5, $added['limit']);
        $this->assertSame('asc', $added['sort']);
        $this->assertSame(12, $added['position']['y']);

        $schema = (new PageSchemaBuilder)->dashboard(9, '驾驶舱', $res['dashboards'][0]['widgets'], ['frm_fix' => 7], ['frm_fix' => '隐患整改单']);
        $json = json_encode($schema, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('"sortOrder":"asc"', $json);
        $this->assertStringContainsString('"topN":5', $json);
    }

    public function test_page_builder_applies_report_view_when_expanding(): void
    {
        $bp = $this->blueprint();
        $flow = $this->flow(['sort' => 'desc', 'by' => '隐患整改数', 'limit' => 3]);
        $boards = (new PageBuilder)->build($bp, [$flow])['dashboards'];
        $charts = array_values(array_filter($boards[0]['widgets'], static fn (array $w): bool => in_array($w['kind'], ['bar', 'pie', 'ranking'], true)
            && ($w['dimension']['code'] ?? '') === 'owner_dept'));

        $this->assertNotEmpty($charts);
        $this->assertSame(3, $charts[0]['limit']);
        $this->assertSame('desc', $charts[0]['sort']);
    }

    public function test_without_view_nothing_changes(): void
    {
        $bp = $this->blueprint([['__columnKey' => 'frm_cockpit', 'name' => '驾驶舱', 'widgets' => []]]);
        $res = ReportViewApplier::apply($bp, $bp->dashboards(), $this->flow([]));
        $this->assertSame([], $res['applied']);
        $this->assertSame($bp->dashboards(), $res['dashboards']);
    }
}
