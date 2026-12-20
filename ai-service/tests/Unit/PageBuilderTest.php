<?php

namespace Tests\Unit;

use App\Domain\Generation\Artifacts\PageBuilder;
use App\Domain\Generation\Artifacts\WidgetCursor;
use App\Domain\Generation\Blueprint\Blueprint;
use PHPUnit\Framework\TestCase;

/**
 * 仪表盘与聚合页的摆放。
 *
 * 这里盯的大多是「不会报错但会很难看」的事：卡片算的是条数而不是金额、看板被压在
 * 目录最底下、报表页删完留一个空分组。生成器不会为这些抛异常，只有老板打开系统
 * 之后觉得这东西没用。
 */
class PageBuilderTest extends TestCase
{
    // ---------- 夹具 ----------

    /**
     * @param  array<int, array<string, mixed>>  $columns
     * @param  array<string, array<int, array<string, mixed>>>  $fields  columnKey => 字段行
     */
    private function blueprint(array $columns, array $fields, string $appName = '进销存管理系统'): Blueprint
    {
        $forms = [];

        foreach ($fields as $key => $rows) {
            $forms[$key] = ['fieldSchema' => array_map(static fn (array $f): array => $f + [
                'label' => $f['code'],
                'type' => 'input_text',
                'required' => false,
                'parentId' => null,
            ], $rows)];
        }

        return Blueprint::fromArray([
            'app' => ['name' => $appName],
            'columns' => $columns,
            'forms' => $forms,
        ]);
    }

    /** @return array<string, mixed> */
    private function group(string $key, string $name): array
    {
        return ['key' => $key, 'name' => $name, 'node_type' => 'group', 'parent_key' => null, 'module' => null];
    }

    /** @return array<string, mixed> */
    private function form(string $key, string $name, string $module, ?string $parent = null): array
    {
        return ['key' => $key, 'name' => $name, 'node_type' => 'form', 'parent_key' => $parent, 'module' => $module];
    }

    /**
     * @param  array<string, array{code: string, label: string, type: string}>  $slots
     * @return array<string, mixed>
     */
    private function flow(
        string $columnKey,
        string $formName,
        array $slots,
        string $kind = 'report',
        string $code = 'flow_a',
    ): array {
        return [
            '__columnKey' => $columnKey,
            'form_name' => $formName,
            'kind' => $kind,
            'pattern_code' => $code,
            'name' => $formName.'统计',
            'dataset_name' => $code.'_ds',
            'slots' => $slots,
            'data' => ['nodes' => [[
                'type' => 'output',
                'config' => ['output_visible_fields' => ['分组', '数量']],
            ]]],
        ];
    }

    /** @return array{code: string, label: string, type: string} */
    private function slot(string $code, string $label, string $type = 'number'): array
    {
        return ['code' => $code, 'label' => $label, 'type' => $type];
    }

    // ---------- 指标口径 ----------

    public function test_money_comes_before_quantity_and_quantity_before_row_counts(): void
    {
        $blueprint = $this->blueprint(
            [$this->form('frm_so', '销售订单', 'sales')],
            ['frm_so' => [
                ['code' => 'order_no', 'label' => '订单号', 'required' => true],
                ['code' => 'order_amount', 'label' => '订单金额', 'type' => 'number'],
                ['code' => 'undelivered_qty', 'label' => '未交数量', 'type' => 'number'],
            ]],
        );

        $flows = [$this->flow('frm_so', '销售订单', [
            'undelivered' => $this->slot('undelivered_qty', '未交数量'),
            'amount' => $this->slot('order_amount', '订单金额'),
        ], 'alert')];

        $widgets = (new PageBuilder)->build($blueprint, $flows)['dashboards'][0]['widgets'];
        $metrics = array_values(array_filter($widgets, static fn (array $w): bool => $w['kind'] === 'metric'));

        $this->assertSame('订单金额', $metrics[0]['metric']['alias'], '老板先看钱');
        $this->assertSame('未交数量', $metrics[1]['metric']['alias'], '再看量');
        $this->assertSame('销售订单总数', $metrics[2]['title'], '最后才是条数');
    }

    public function test_money_metrics_are_summed_not_counted(): void
    {
        $blueprint = $this->blueprint(
            [$this->form('frm_ar', '应收单', 'settlement')],
            ['frm_ar' => [
                ['code' => 'ar_no', 'label' => '应收单号', 'required' => true],
                ['code' => 'unsettled_amount', 'label' => '未核销金额', 'type' => 'number'],
            ]],
        );

        $flows = [$this->flow('frm_ar', '应收单', [
            'unsettled' => $this->slot('unsettled_amount', '未核销金额'),
        ])];

        $widgets = (new PageBuilder)->build($blueprint, $flows)['dashboards'][0]['widgets'];

        $this->assertSame('sum', $widgets[0]['metric']['aggregation'], 'count 一张应收单等于没说');
        $this->assertSame('unsettled_amount', $widgets[0]['metric']['code']);
    }

    /**
     * 卡片标题必须是表单口径。
     *
     * 仪表盘按表单取数，重现不了数据流里的过滤，所以这张卡算的是**全部**应收，
     * 不是逾期的那部分。标题要是写成「逾期金额」，老板看到的数字就是错的。
     */
    public function test_metric_titles_stay_in_form_terms(): void
    {
        $blueprint = $this->blueprint(
            [$this->form('frm_ar', '应收单', 'settlement')],
            ['frm_ar' => [
                ['code' => 'ar_no', 'label' => '应收单号', 'required' => true],
                ['code' => 'unsettled_amount', 'label' => '未核销金额', 'type' => 'number'],
            ]],
        );

        $flows = [$this->flow('frm_ar', '应收单', [
            'unsettled' => $this->slot('unsettled_amount', '未核销金额'),
        ], 'alert', 'overdue_alert')];

        $widgets = (new PageBuilder)->build($blueprint, $flows)['dashboards'][0]['widgets'];

        $this->assertSame('应收单·未核销金额', $widgets[0]['title']);
        $this->assertStringNotContainsString('逾期', $widgets[0]['title']);
    }

    public function test_a_slot_pointing_at_a_missing_field_is_skipped(): void
    {
        $blueprint = $this->blueprint(
            [$this->form('frm_so', '销售订单', 'sales')],
            ['frm_so' => [
                ['code' => 'order_no', 'label' => '订单号', 'required' => true],
            ]],
        );

        // 槽位没匹配上，code 指向一个表单里根本没有的字段
        $flows = [$this->flow('frm_so', '销售订单', [
            'amount' => $this->slot('order_amount', '订单金额'),
        ], 'alert')];

        $widgets = (new PageBuilder)->build($blueprint, $flows)['dashboards'][0]['widgets'];
        $metrics = array_values(array_filter($widgets, static fn (array $w): bool => $w['kind'] === 'metric'));

        $this->assertCount(1, $metrics);
        $this->assertSame('count', $metrics[0]['metric']['aggregation'], '认不出金额就退回数条数，不能挂一张永远是 0 的卡');
    }

    public function test_a_non_numeric_slot_is_never_summed(): void
    {
        $blueprint = $this->blueprint(
            [$this->form('frm_so', '销售订单', 'sales')],
            ['frm_so' => [
                ['code' => 'order_no', 'label' => '订单号', 'required' => true],
                ['code' => 'amount_text', 'label' => '金额说明'],
            ]],
        );

        $flows = [$this->flow('frm_so', '销售订单', [
            'amount' => $this->slot('amount_text', '金额说明', 'input_text'),
        ], 'alert')];

        $widgets = (new PageBuilder)->build($blueprint, $flows)['dashboards'][0]['widgets'];
        $metrics = array_values(array_filter($widgets, static fn (array $w): bool => $w['kind'] === 'metric'));

        $this->assertSame('count', $metrics[0]['metric']['aggregation']);
    }

    // ---------- 目录位置 ----------

    // ---------- 版面 ----------

    /** 平台栅格 gap 只有 1px，组件之间不自己留缝就贴成一块；行内平分、两边顶到画布边 */
    public function test_widgets_are_spread_across_the_row_with_gutters_between_them(): void
    {
        $cursor = new WidgetCursor(60);

        $row = $cursor->row(4, 12);
        $this->assertSame([0, 16, 31, 46], array_column($row, 'x'));
        $this->assertSame([15, 14, 14, 14], array_column($row, 'w'), '余数给前面的卡，两边都顶到边');
        $this->assertSame(60, $row[3]['x'] + $row[3]['w']);

        // 下一行从上一行底部空两行（20px）开始
        $next = $cursor->row(2, 32);
        $this->assertSame(12 + WidgetCursor::ROW_GAP, $next[0]['y']);
        $this->assertSame([0, 31], array_column($next, 'x'));
        $this->assertSame([30, 29], array_column($next, 'w'));

        // 指标卡不满一行也按 4 格的宽度靠左摆，不拉成横幅
        $short = (new WidgetCursor(60))->row(2, 12, 4);
        $this->assertSame([15, 14], array_column($short, 'w'));
        $this->assertSame([0, 16], array_column($short, 'x'));

        // 3 张图摆成 2+1，最后那张占满整行
        $this->assertSame([2, 1], WidgetCursor::splitRows(3, 2));
        $this->assertSame([1], WidgetCursor::splitRows(1, 2));
    }

    public function test_a_lone_metric_card_stays_a_quarter_wide_while_a_lone_chart_fills_the_row(): void
    {
        $blueprint = $this->blueprint(
            [$this->form('frm_ar', '应收单', 'settlement')],
            ['frm_ar' => [
                ['code' => 'ar_no', 'label' => '应收单号', 'required' => true],
                ['code' => 'unsettled_amount', 'label' => '未核销金额', 'type' => 'number'],
                ['code' => 'ar_status', 'label' => '核销状态', 'type' => 'select'],
            ]],
        );
        $flows = [$this->flow('frm_ar', '应收单', [
            'unsettled' => $this->slot('unsettled_amount', '未核销金额'),
            'status' => $this->slot('ar_status', '核销状态', 'select'),
        ])];

        $widgets = (new PageBuilder)->build($blueprint, $flows)['dashboards'][0]['widgets'];
        $byKind = [];
        foreach ($widgets as $w) {
            $byKind[$w['kind']][] = $w['position'];
        }

        $this->assertArrayHasKey('metric', $byKind);
        $this->assertArrayHasKey('bar', $byKind);
        $this->assertSame(15, $byKind['metric'][0]['w'], '指标卡不满一行也只占四分之一');
        $this->assertSame(60, $byKind['bar'][0]['w'], '落单的图占满整行');
        $this->assertSame(60, $byKind['table'][0]['w']);
    }

    public function test_no_two_widgets_on_a_board_touch_or_overlap(): void
    {
        $result = (new PageBuilder)->build(...$this->twoDomainFixture());

        foreach ($result['dashboards'] as $board) {
            $widgets = $board['widgets'];

            foreach ($widgets as $i => $a) {
                foreach ($widgets as $j => $b) {
                    if ($i >= $j) {
                        continue;
                    }
                    $pa = $a['position'];
                    $pb = $b['position'];
                    $apart = $pa['x'] + $pa['w'] < $pb['x'] || $pb['x'] + $pb['w'] < $pa['x']
                        || $pa['y'] + $pa['h'] < $pb['y'] || $pb['y'] + $pb['h'] < $pa['y'];
                    $this->assertTrue($apart, "「{$a['title']}」和「{$b['title']}」贴在一起了");
                }
            }
        }
    }

    public function test_the_two_page_groups_lead_the_directory(): void
    {
        $result = (new PageBuilder)->build(...$this->twoDomainFixture());
        $columns = $result['columns'];

        $this->assertSame(PageBuilder::COCKPIT_GROUP_KEY, $columns[0]['key'], '驾驶舱分组要排在最前');
        $this->assertSame('group', $columns[0]['node_type']);

        $topLevel = array_values(array_filter(
            $columns,
            static fn (array $c): bool => ($c['parent_key'] ?? null) === null,
        ));

        $this->assertSame(PageBuilder::COCKPIT_GROUP_KEY, $topLevel[0]['key']);
        $this->assertSame(PageBuilder::ANALYTICS_GROUP_KEY, $topLevel[1]['key']);

        // 业务栏目整体排在后面，一个都不能丢
        $keys = array_column($columns, 'key');
        $this->assertContains('frm_so', $keys);
        $this->assertContains('frm_stock', $keys);
    }

    public function test_pages_hang_under_their_group_instead_of_the_top_level(): void
    {
        $result = (new PageBuilder)->build(...$this->twoDomainFixture());
        $byKey = [];

        foreach ($result['columns'] as $column) {
            $byKey[$column['key']] = $column;
        }

        foreach ($result['dashboards'] as $dashboard) {
            $column = $byKey[$dashboard['__columnKey']];
            $this->assertSame(PageBuilder::COCKPIT_GROUP_KEY, $column['parent_key']);
            $this->assertSame('dashboard', $column['node_type']);
        }

        foreach ($result['aggregate_pages'] as $page) {
            $column = $byKey[$page['__columnKey']];
            $this->assertSame(PageBuilder::ANALYTICS_GROUP_KEY, $column['parent_key']);
            $this->assertSame('aggregate', $column['node_type']);
        }
    }

    // ---------- 分几张看板 ----------

    public function test_several_business_domains_get_one_board_each_plus_an_overview(): void
    {
        $result = (new PageBuilder)->build(...$this->twoDomainFixture());
        $dashboards = $result['dashboards'];

        $this->assertCount(3, $dashboards, '总览 + 销售 + 库存');
        $this->assertSame(PageBuilder::DASHBOARD_KEY, $dashboards[0]['__columnKey']);

        $names = array_column($dashboards, 'name');
        $this->assertSame('进销存驾驶舱', $names[0]);
        $this->assertContains('销售履约看板', $names, '看板名要用业务人员自己的叫法，不是 sales');
        $this->assertContains('库存仓储看板', $names);
    }

    /** 一个顶层分组下挂了几个模块：只出一块看板，不要在菜单上排出几个同名的 */
    public function test_modules_sharing_a_top_group_share_one_board(): void
    {
        $blueprint = $this->blueprint(
            [
                $this->group('grp_base', '基础资料'), $this->group('grp_fix', '报修管理'),
                $this->form('frm_store', '门店档案', 'store', 'grp_base'),
                $this->form('frm_equip', '设备台账', 'equip', 'grp_base'),
                $this->form('frm_fix', '报修单', 'repair', 'grp_fix'),
            ],
            array_fill_keys(['frm_store', 'frm_equip', 'frm_fix'], [['code' => 'qty', 'label' => '数量', 'type' => 'number']]),
        );
        $flows = [];
        foreach (['frm_store' => '门店档案', 'frm_equip' => '设备台账', 'frm_fix' => '报修单'] as $key => $name) {
            $flows[] = $this->flow($key, $name, ['amount' => $this->slot('qty', '数量')], 'report', 'f_'.$key);
        }

        $names = array_column((new PageBuilder)->build($blueprint, $flows)['dashboards'], 'name');

        $this->assertCount(3, $names);
        $this->assertSame(1, array_count_values($names)['基础资料看板'] ?? 0);
    }

    public function test_a_single_domain_gets_only_the_overview(): void
    {
        $blueprint = $this->blueprint(
            [
                $this->group('grp_sales', '销售履约'),
                $this->form('frm_so', '销售订单', 'sales', 'grp_sales'),
            ],
            ['frm_so' => [
                ['code' => 'order_no', 'label' => '订单号', 'required' => true],
                ['code' => 'order_amount', 'label' => '订单金额', 'type' => 'number'],
            ]],
        );

        $flows = [$this->flow('frm_so', '销售订单', [
            'amount' => $this->slot('order_amount', '订单金额'),
        ], 'alert')];

        $dashboards = (new PageBuilder)->build($blueprint, $flows)['dashboards'];

        $this->assertCount(1, $dashboards, '只有一个业务域时分域看板会和总览一模一样');
    }

    // ---------- 增删与重跑 ----------

    public function test_no_data_flow_means_no_pages_and_no_empty_groups(): void
    {
        $blueprint = $this->blueprint(
            [$this->form('frm_so', '销售订单', 'sales')],
            ['frm_so' => [['code' => 'order_no', 'label' => '订单号', 'required' => true]]],
        );

        $result = (new PageBuilder)->build($blueprint, []);

        $this->assertSame([], $result['dashboards']);
        $this->assertSame([], $result['aggregate_pages']);
        $this->assertSame(['frm_so'], array_column($result['columns'], 'key'));
    }

    public function test_rebuilding_does_not_stack_up_page_columns(): void
    {
        [$blueprint, $flows] = $this->twoDomainFixture();

        $once = (new PageBuilder)->build($blueprint, $flows);
        $twice = (new PageBuilder)->build(
            $blueprint->with('columns', $once['columns']),
            $flows,
        );

        $this->assertSame(
            array_column($once['columns'], 'key'),
            array_column($twice['columns'], 'key'),
            '重跑一遍不该把分组和页面栏目又堆一层',
        );
    }

    /**
     * 目录阶段自己起了一个 grp_analytics（专家蓝本里的「分析与预警」模块），底下挂着
     * 业务表单。这个分组不是我们建的，重新展开时不能摘掉，否则那些表单成了孤儿。
     */
    public function test_an_outline_group_sharing_our_key_is_kept_and_reused(): void
    {
        [$blueprint, $flows] = $this->twoDomainFixture();
        $columns = $blueprint->columns();
        $columns[] = $this->group(PageBuilder::ANALYTICS_GROUP_KEY, '分析与预警');
        $columns[] = $this->form('frm_metric_caliber', '经营指标口径', 'analytics', PageBuilder::ANALYTICS_GROUP_KEY);
        $columns[] = $this->form('frm_alert_rule', '预警规则配置', 'analytics', PageBuilder::ANALYTICS_GROUP_KEY);
        $blueprint = $blueprint->with('columns', $columns);

        $once = (new PageBuilder)->build($blueprint, $flows);
        $byKey = array_column($once['columns'], null, 'key');

        $this->assertArrayHasKey(PageBuilder::ANALYTICS_GROUP_KEY, $byKey);
        $this->assertSame('分析与预警', $byKey[PageBuilder::ANALYTICS_GROUP_KEY]['name'], '目录起的名字不能被改成「数据分析」');
        $this->assertSame(PageBuilder::ANALYTICS_GROUP_KEY, $byKey['frm_metric_caliber']['parent_key']);
        $this->assertSame(PageBuilder::ANALYTICS_GROUP_KEY, $byKey['frm_alert_rule']['parent_key']);

        // 聚合页挂到这个已有分组下，并且紧跟在分组后面（导入按顺序建，父先于子）
        $keys = array_column($once['columns'], 'key');
        $groupAt = array_search(PageBuilder::ANALYTICS_GROUP_KEY, $keys, true);

        foreach ($once['aggregate_pages'] as $page) {
            $this->assertSame(PageBuilder::ANALYTICS_GROUP_KEY, $byKey[$page['__columnKey']]['parent_key']);
            $this->assertGreaterThan($groupAt, array_search($page['__columnKey'], $keys, true));
        }

        // 分组只出现一次，驾驶舱分组照常排在最前
        $this->assertSame(1, count(array_keys($keys, PageBuilder::ANALYTICS_GROUP_KEY, true)));
        $this->assertSame(PageBuilder::COCKPIT_GROUP_KEY, $keys[0]);

        // 报表删光再重跑：聚合页走了，但分组和它的业务表单得留下
        $again = (new PageBuilder)->build($blueprint->with('columns', $once['columns']), []);
        $againKeys = array_column($again['columns'], 'key');

        $this->assertContains(PageBuilder::ANALYTICS_GROUP_KEY, $againKeys);
        $this->assertContains('frm_metric_caliber', $againKeys);
        $this->assertNotContains('frm_view_so_alert', $againKeys);
        $this->assertNotContains(PageBuilder::COCKPIT_GROUP_KEY, $againKeys, '我们自己建的空分组照旧要清');

        // 再跑一遍带报表的，不该把分组或页面堆一层
        $third = (new PageBuilder)->build($blueprint->with('columns', $once['columns']), $flows);
        $this->assertSame($keys, array_column($third['columns'], 'key'));
    }

    /**
     * 夹具：两个业务域，各一张表单、各一条带金额槽位的流。
     *
     * @return array{0: Blueprint, 1: array<int, array<string, mixed>>}
     */
    private function twoDomainFixture(): array
    {
        $blueprint = $this->blueprint(
            [
                $this->group('grp_sales', '销售履约'),
                $this->form('frm_so', '销售订单', 'sales', 'grp_sales'),
                $this->group('grp_stock', '库存仓储'),
                $this->form('frm_stock', '库存流水', 'inventory', 'grp_stock'),
            ],
            [
                'frm_so' => [
                    ['code' => 'order_no', 'label' => '订单号', 'required' => true],
                    ['code' => 'order_amount', 'label' => '订单金额', 'type' => 'number'],
                    ['code' => 'order_status', 'label' => '订单状态'],
                ],
                'frm_stock' => [
                    ['code' => 'txn_no', 'label' => '流水号', 'required' => true],
                    ['code' => 'change_qty', 'label' => '变动数量', 'type' => 'number'],
                    ['code' => 'warehouse', 'label' => '仓库'],
                ],
            ],
        );

        $flows = [
            $this->flow('frm_so', '销售订单', [
                'amount' => $this->slot('order_amount', '订单金额'),
                'status' => $this->slot('order_status', '订单状态', 'select'),
            ], 'alert', 'so_alert'),
            $this->flow('frm_stock', '库存流水', [
                'change' => $this->slot('change_qty', '变动数量'),
                'location' => $this->slot('warehouse', '仓库', 'select'),
            ], 'report', 'stock_report'),
        ];

        return [$blueprint, $flows];
    }
}
