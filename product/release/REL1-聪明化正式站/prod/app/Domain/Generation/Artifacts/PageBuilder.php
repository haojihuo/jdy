<?php

namespace App\Domain\Generation\Artifacts;

use App\Domain\Generation\Blueprint\Blueprint;

/**
 * 仪表盘与聚合页。
 *
 * 这两样产物不问模型，全部由已经生成好的数据流推导出来。原因是它们要的东西，
 * 数据流里已经有了：报表盯的是哪张表单、按哪个字段分组、算出来的那张输出表叫
 * 什么名字、有哪几列。再问一遍模型只会得到一份和报表口径不一致的答案。
 *
 * 分工与打印/审批一致：这里只决定「摆什么」，蓝图里存的是业务 key（栏目 key、
 * 数据流版式 code、字段 code）；真正的 column_id / flow_id 要等导入时才有，
 * 平台那套 DashboardSchema / AggregateSchema 由网关的 PageSchemaBuilder 组装。
 */
class PageBuilder
{
    /** 总览驾驶舱栏目的固定 key。前缀沿用 frm_，目录规范化再跑一遍时不会被改名 */
    public const DASHBOARD_KEY = 'frm_cockpit';

    /** 分业务域驾驶舱栏目 key 的前缀 */
    public const DASHBOARD_KEY_PREFIX = 'frm_cockpit_';

    /** 聚合页栏目 key 的前缀 */
    public const AGGREGATE_KEY_PREFIX = 'frm_view_';

    /** 装驾驶舱的一级分组 */
    public const COCKPIT_GROUP_KEY = 'grp_cockpit';

    /** 装聚合页的一级分组 */
    public const ANALYTICS_GROUP_KEY = 'grp_analytics';

    private const COCKPIT_GROUP_NAME = '经营驾驶舱';

    private const ANALYTICS_GROUP_NAME = '数据分析';

    /** 平台 system_columns.name 在树里的显示上限，与 ColumnTreeNormalizer 一致 */
    private const MAX_NAME = 20;

    /**
     * 最多给几条数据流配聚合页。
     *
     * 原来卡在 6，理由是目录里全是「XX 统计」就找不到业务表单了。现在聚合页收在
     * 「数据分析」分组里，不再和业务表单抢位置，这个顾虑没了，放宽到 8。
     * 仍然留一个上限：报表再多也不该让一个分组滚不到底，剩下的在数据工厂里照样能看。
     */
    private const MAX_AGGREGATE_PAGES = 8;

    /**
     * 最多分几个业务域驾驶舱（不含总览）。
     *
     * 超过这个数，左边一排看板名字长得差不多，老板反而不知道该点哪个。
     */
    private const MAX_DOMAIN_DASHBOARDS = 5;

    /** 驾驶舱上最多摆几个图表（指标卡不算） */
    private const MAX_CHARTS = 4;

    /** 业务域看板上最多摆几张指标卡 */
    private const MAX_METRICS = 4;

    /**
     * 总览驾驶舱上最多摆几张指标卡。
     *
     * 比业务域看板多：总览是老板唯一会天天打开的那一页，金额类数字摆满一屏
     * 也比让他逐个看板点过去强。
     */
    private const MAX_OVERVIEW_METRICS = 6;

    /** 明细表最多列几列，再多一屏就得横向滚 */
    private const MAX_TABLE_FIELDS = 6;

    /**
     * 可以直接求和的「钱」槽位，越靠前老板越关心。
     *
     * 和 DIMENSION_SLOTS 一个道理，按槽位名而不是字段名匹配：槽位名是知识包里写死
     * 的语义标签，字段名是模型按这套系统的说法起的，同一个意思可能叫「订单金额」
     * 也可能叫「合同总价」。
     */
    private const MONEY_SLOTS = [
        'revenue',
        'margin',
        'amount',
        'unsettled',
        'overdue',
        'loss',
        'refund',
        'deduct',
        'offset',
        'paid',
        'received',
        'est_amount',
        'cost',
    ];

    /** 可以求和的「量」槽位。钱看完才看量，所以排在 MONEY_SLOTS 后面 */
    private const QTY_SLOTS = [
        'undelivered',
        'unreceived',
        'diff',
        'casualty',
        'scrap',
        'defect',
        'remaining',
        'qty',
        'quantity',
        'change',
        'wip',
        'hours',
    ];

    /**
     * 拿来当分组维度的槽位，越靠前越优先。
     *
     * 按槽位名而不是字段名匹配：槽位名是知识包里写死的语义标签（dept 就是部门），
     * 而字段名是模型按这套系统的说法起的，同一个意思可能叫「责任部门」也可能叫
     * 「所属单位」。
     */
    private const DIMENSION_SLOTS = [
        'dept',
        'level',
        'type',
        'category',
        'special_type',
        'cert_type',
        'status',
        'result',
        'org',
        'location',
    ];

    /** 60 列栅格，与平台 DASHBOARD_GRID_COLUMNS 一致 */
    private const GRID_COLUMNS = 60;

    /** 行高 10px：指标卡 120px、图表 320px、明细表 360px */
    private const METRIC_HEIGHT = 12;

    private const CHART_HEIGHT = 32;

    private const TABLE_HEIGHT = 36;

    private const METRICS_PER_ROW = 4;

    private const CHARTS_PER_ROW = 2;

    /**
     * @param  array<int, array>  $dataFlows  buildDataFlows 的结果，已按 priority 排好
     * @return array{
     *   columns: array<int, array>,
     *   dashboards: array<int, array>,
     *   aggregate_pages: array<int, array>
     * }
     */
    public function build(Blueprint $blueprint, array $dataFlows): array
    {
        $columns = $blueprint->columns();

        // 一条报表都没有就不摆页面：空仪表盘和点开没内容的聚合页，比没有更糟
        if ($dataFlows === []) {
            return [
                'columns' => $this->withoutPageColumns($columns),
                'dashboards' => [],
                'aggregate_pages' => [],
            ];
        }

        $dashboards = $this->buildDashboards($blueprint, $dataFlows);
        $pages = $this->buildAggregatePages($dataFlows);

        return [
            'columns' => $this->mergeColumns($columns, $dashboards, $pages),
            'dashboards' => $dashboards,
            'aggregate_pages' => $pages,
        ];
    }

    // ---------- 驾驶舱 ----------

    /**
     * 总览一个，业务域各一个。
     *
     * 只有一个业务域时就别分了 —— 总览和那一个域的看板会长得一模一样，
     * 老板点进去两次看到同一张图，只会觉得这系统在凑数。
     *
     * @param  array<int, array>  $dataFlows
     * @return array<int, array<string, mixed>>
     */
    private function buildDashboards(Blueprint $blueprint, array $dataFlows): array
    {
        $domains = $this->groupByDomain($blueprint, $dataFlows);

        $overview = $this->buildDashboard(
            $blueprint,
            $dataFlows,
            self::DASHBOARD_KEY,
            $this->overviewName($blueprint),
            self::MAX_OVERVIEW_METRICS,
        );

        $out = $overview === null ? [] : [$overview];

        if (count($domains) < 2) {
            return $out;
        }

        foreach (array_slice($domains, 0, self::MAX_DOMAIN_DASHBOARDS, true) as $module => $domain) {
            $board = $this->buildDashboard(
                $blueprint,
                $domain['flows'],
                self::DASHBOARD_KEY_PREFIX.$module,
                $this->clip($domain['name'].'看板'),
                self::MAX_METRICS,
            );

            if ($board !== null) {
                $out[] = $board;
            }
        }

        return $out;
    }

    /**
     * 按业务域把数据流分堆。
     *
     * 域取自源表单栏目的 module，名字取它在目录树上的顶层祖先分组 ——
     * module 是 `sales` 这种内部 key，挂在左边菜单上老板看不懂；顶层分组名是模型
     * 按这套系统的说法起的（「销售履约」），正好是业务人员自己的叫法。
     *
     * 堆的顺序跟着数据流优先级走：第一条流属于哪个域，哪个域就排前面。
     *
     * @param  array<int, array>  $dataFlows
     * @return array<string, array{name: string, flows: array<int, array>}>
     */
    private function groupByDomain(Blueprint $blueprint, array $dataFlows): array
    {
        $byKey = $blueprint->columnsByKey();
        $out = [];
        // 几个模块挂在同一个顶层分组下时算一个域：各出一块的话，菜单上就是三个同名的「基础资料看板」
        $firstOf = [];

        foreach ($dataFlows as $flow) {
            $columnKey = (string) ($flow['__columnKey'] ?? '');
            $column = $byKey[$columnKey] ?? null;
            $module = trim((string) ($column['module'] ?? ''));

            // 没有归属的流只进总览：硬塞一个「其他」看板，点进去全是零散东西
            if ($column === null || $module === '') {
                continue;
            }

            $name = $this->domainName($byKey, $columnKey, $module);
            $module = $firstOf[$name] ??= $module;

            if (! isset($out[$module])) {
                $out[$module] = ['name' => $name, 'flows' => []];
            }

            $out[$module]['flows'][] = $flow;
        }

        return $out;
    }

    /**
     * 这张表单在目录树上的顶层祖先分组名，拿不到就退回模块 key。
     *
     * @param  array<string, array>  $byKey
     */
    private function domainName(array $byKey, string $columnKey, string $module): string
    {
        $cursor = $byKey[$columnKey]['parent_key'] ?? null;
        $top = null;
        $guard = 0;

        // 目录树在这一步已经规范化过，不该有环；加个计数只是不想让一份坏数据把生成卡死
        while ($cursor !== null && isset($byKey[$cursor]) && $guard++ < 20) {
            $top = $byKey[$cursor];
            $cursor = $top['parent_key'] ?? null;
        }

        $name = trim((string) ($top['name'] ?? ''));

        return $name !== '' ? $name : $module;
    }

    /**
     * @param  array<int, array>  $dataFlows
     * @return array<string, mixed>|null
     */
    private function buildDashboard(
        Blueprint $blueprint,
        array $dataFlows,
        string $columnKey,
        string $name,
        int $maxMetrics,
    ): ?array {
        $widgets = [];
        $cursor = new WidgetCursor(self::GRID_COLUMNS);

        // 指标卡先排：进来第一眼要看到的是金额和待办数，不是图表。一行最多 4 张，
        // 不满 4 张也按 4 格的宽度靠左摆，不拉成横幅
        $this->layRows(
            $widgets,
            $cursor,
            $this->pickMetrics($blueprint, $dataFlows, $maxMetrics),
            self::METRICS_PER_ROW,
            self::METRIC_HEIGHT,
            self::METRICS_PER_ROW,
        );

        // 图表两张一行；落单的那张占满整行，柱状图拉宽了反而更好读
        $this->layRows(
            $widgets,
            $cursor,
            $this->pickCharts($blueprint, $dataFlows),
            self::CHARTS_PER_ROW,
            self::CHART_HEIGHT,
        );

        $table = $this->pickTable($blueprint, $dataFlows);

        if ($table !== null) {
            $this->layRows($widgets, $cursor, [$table], 1, self::TABLE_HEIGHT);
        }

        if ($widgets === []) {
            return null;
        }

        return [
            '__columnKey' => $columnKey,
            'name' => $name,
            'widgets' => $widgets,
        ];
    }

    /**
     * 把一组同类组件按行摆进去。
     *
     * @param  array<int, array<string, mixed>>  $widgets  追加目标
     * @param  array<int, array<string, mixed>>  $items
     */
    private function layRows(
        array &$widgets,
        WidgetCursor $cursor,
        array $items,
        int $perRow,
        int $height,
        ?int $slots = null,
    ): void {
        $offset = 0;

        // 格宽固定（指标卡）就先填满一行再换行；平分宽度的（图表）才把行数摊匀，
        // 否则最后一行孤零零一张图拉到全宽，比例很怪
        $rows = $slots !== null
            ? array_fill(0, (int) ceil(count($items) / max(1, $perRow)), $perRow)
            : WidgetCursor::splitRows(count($items), $perRow);

        foreach ($rows as $count) {
            $count = min($count, count($items) - $offset);

            if ($count <= 0) {
                break;
            }

            $positions = $cursor->row($count, $height, $slots);

            foreach (array_slice($items, $offset, $count) as $i => $item) {
                $widgets[] = $item + ['position' => $positions[$i]];
            }

            $offset += $count;
        }
    }

    private function overviewName(Blueprint $blueprint): string
    {
        $app = trim($blueprint->appName());
        // 「XX管理系统驾驶舱」里的「管理系统」是废字，去掉才放得下业务名
        $app = (string) preg_replace('/(管理)?(系统|平台)$/u', '', $app);
        $app = (string) mb_substr($app, 0, self::MAX_NAME - 3);

        return ($app !== '' ? $app : '业务').'驾驶舱';
    }

    private function clip(string $name): string
    {
        return (string) mb_substr($name, 0, self::MAX_NAME);
    }

    /**
     * 指标卡：先摆钱，再摆量，最后才摆条数。
     *
     * 老板打开驾驶舱想看的是「还有多少钱没收回来」，不是「应收单有多少条」。
     * 金额和数量从数据流槽位里认（见 MONEY_SLOTS / QTY_SLOTS），认不出来的才退回
     * 原来那套按预警流数条数。
     *
     * 口径上有一个必须守住的限制：仪表盘组件按表单取数，重现不了数据流里那套清洗
     * 加过滤，所以**算的是整张表单的合计，不是预警筛出来的那部分**。标题因此一律
     * 写成「表单名·字段名」，绝不能写成「逾期订单金额」—— 老板看到一个大数字以为
     * 是逾期欠款，那是事故。想看筛过的明细，点左边的聚合页。
     *
     * @param  array<int, array>  $dataFlows
     * @return array<int, array<string, mixed>>
     */
    private function pickMetrics(Blueprint $blueprint, array $dataFlows, int $max): array
    {
        $out = [];
        $seen = [];

        foreach ([self::MONEY_SLOTS, self::QTY_SLOTS] as $slotNames) {
            foreach ($dataFlows as $flow) {
                if (count($out) >= $max) {
                    return $out;
                }

                $columnKey = (string) ($flow['__columnKey'] ?? '');
                $summable = $this->summableSlot($blueprint, $flow, $slotNames);

                if ($summable === null) {
                    continue;
                }

                // 同一张表单的同一个字段，加两次就是两张一样的卡
                $fingerprint = $columnKey.'/'.$summable['code'];

                if (isset($seen[$fingerprint])) {
                    continue;
                }

                $seen[$fingerprint] = true;
                $out[] = [
                    'kind' => 'metric',
                    'title' => $this->clip(
                        (string) mb_substr((string) ($flow['form_name'] ?? '记录'), 0, 8)
                        .'·'.(string) mb_substr($summable['label'], 0, 8),
                    ),
                    'column_key' => $columnKey,
                    'metric' => $summable + ['aggregation' => 'sum', 'alias' => $summable['label']],
                ];
            }
        }

        // 一个金额和数量槽位都认不出来时的兜底：预警流的源表单数条数
        foreach ($dataFlows as $flow) {
            if (count($out) >= $max) {
                break;
            }

            if ((string) ($flow['kind'] ?? '') !== 'alert') {
                continue;
            }

            $columnKey = (string) ($flow['__columnKey'] ?? '');
            $anchor = $this->anchorField($blueprint, $columnKey);

            if ($anchor === null || isset($seen[$columnKey])) {
                continue;
            }

            $seen[$columnKey] = true;
            $out[] = [
                'kind' => 'metric',
                'title' => (string) mb_substr((string) ($flow['form_name'] ?? '记录'), 0, 12).'总数',
                'column_key' => $columnKey,
                'metric' => $anchor + ['aggregation' => 'count', 'alias' => '条数'],
            ];
        }

        return $out;
    }

    /**
     * 这条流上第一个能求和的槽位。
     *
     * 两道校验缺一不可：槽位自己声明的类型得是数值，解析出来的字段还得真的在这张
     * 表单的主表上。槽位的 code 是按知识包的语义标签去匹配模型生成的字段的，匹配
     * 偏了就会指到一个不存在的字段，导入后那张卡永远是 0。
     *
     * @param  array<string, mixed>  $flow
     * @param  array<int, string>  $slotNames
     * @return array{code: string, label: string}|null
     */
    private function summableSlot(Blueprint $blueprint, array $flow, array $slotNames): ?array
    {
        $slots = is_array($flow['slots'] ?? null) ? $flow['slots'] : [];
        $columnKey = (string) ($flow['__columnKey'] ?? '');
        $codes = array_column($this->topLevelFields($blueprint, $columnKey), 'code');

        if ($codes === []) {
            return null;
        }

        foreach ($slotNames as $slot) {
            $spec = $slots[$slot] ?? null;

            if (! is_array($spec)) {
                continue;
            }

            $code = (string) ($spec['code'] ?? '');
            $type = (string) ($spec['type'] ?? '');

            if ($code === '' || ! in_array($type, ['number', 'integer'], true)) {
                continue;
            }

            if (! in_array($code, $codes, true)) {
                continue;
            }

            return ['code' => $code, 'label' => (string) ($spec['label'] ?? $slot)];
        }

        return null;
    }

    /**
     * 柱状图：每条报表流一张，按报表自己分组的那个字段分组。
     *
     * @param  array<int, array>  $dataFlows
     * @return array<int, array<string, mixed>>
     */
    private function pickCharts(Blueprint $blueprint, array $dataFlows): array
    {
        $out = [];
        $seen = [];

        foreach ($dataFlows as $flow) {
            if (count($out) >= self::MAX_CHARTS) {
                break;
            }

            $columnKey = (string) ($flow['__columnKey'] ?? '');
            $dimension = $this->pickDimension($flow);
            $anchor = $this->anchorField($blueprint, $columnKey);

            if ($dimension === null || $anchor === null) {
                continue;
            }

            // 同一张表单按同一个字段分组两次，画出来是两张一样的图
            $fingerprint = $columnKey.'/'.$dimension['code'];

            if (isset($seen[$fingerprint])) {
                continue;
            }

            $seen[$fingerprint] = true;
            $out[] = [
                'kind' => 'bar',
                'title' => (string) mb_substr((string) ($flow['form_name'] ?? '记录'), 0, 10)
                    .'按'.(string) mb_substr($dimension['label'], 0, 8).'分布',
                'column_key' => $columnKey,
                'dimension' => $dimension,
                'metric' => $anchor + ['aggregation' => 'count', 'alias' => '条数'],
            ];
        }

        return $out;
    }

    /**
     * 明细表：优先级最高的那张源表单，摆在图表下面。
     *
     * @param  array<int, array>  $dataFlows
     * @return array<string, mixed>|null
     */
    private function pickTable(Blueprint $blueprint, array $dataFlows): ?array
    {
        foreach ($dataFlows as $flow) {
            $columnKey = (string) ($flow['__columnKey'] ?? '');
            $fields = $this->topLevelFields($blueprint, $columnKey);

            if ($fields === []) {
                continue;
            }

            return [
                'kind' => 'table',
                'title' => (string) mb_substr((string) ($flow['form_name'] ?? '记录'), 0, 12).'明细',
                'column_key' => $columnKey,
                'fields' => array_slice($fields, 0, self::MAX_TABLE_FIELDS),
            ];
        }

        return null;
    }

    /**
     * 这条流是按哪个字段分组的。
     *
     * @param  array<string, mixed>  $flow
     * @return array{code: string, label: string}|null
     */
    private function pickDimension(array $flow): ?array
    {
        $slots = is_array($flow['slots'] ?? null) ? $flow['slots'] : [];

        foreach (self::DIMENSION_SLOTS as $slot) {
            $code = (string) ($slots[$slot]['code'] ?? '');

            if ($code === '') {
                continue;
            }

            return [
                'code' => $code,
                'label' => (string) ($slots[$slot]['label'] ?? $slot),
            ];
        }

        return null;
    }

    /**
     * 计数用的锚点字段。
     *
     * 仪表盘的指标必须指到一个具体字段上（count 也一样），所以挑一个一定有值的：
     * 必填的排最前，都不必填就用第一个。挑到可能为空的字段，数出来的数会偏小。
     *
     * @return array{code: string, label: string}|null
     */
    private function anchorField(Blueprint $blueprint, string $columnKey): ?array
    {
        $fields = $this->topLevelFields($blueprint, $columnKey);

        if ($fields === []) {
            return null;
        }

        foreach ($fields as $field) {
            if ($field['required']) {
                return ['code' => $field['code'], 'label' => $field['label']];
            }
        }

        return ['code' => $fields[0]['code'], 'label' => $fields[0]['label']];
    }

    /**
     * 这张表单主表上的字段。
     *
     * 子表字段（parentId 非空）在仪表盘里要用 父.子 的写法引用，不适合当锚点或
     * 明细列；布局类控件没有取值，也一并排除。
     *
     * @return array<int, array{code: string, label: string, required: bool}>
     */
    private function topLevelFields(Blueprint $blueprint, string $columnKey): array
    {
        if ($columnKey === '' || ! $blueprint->isFormColumn($columnKey)) {
            return [];
        }

        $out = [];

        foreach ($blueprint->fields($columnKey) as $field) {
            $code = (string) ($field['code'] ?? '');
            $type = (string) ($field['type'] ?? '');

            if ($code === '' || ($field['parentId'] ?? null) !== null) {
                continue;
            }

            if (in_array($type, ['divider', 'description', 'subform', 'grid'], true)) {
                continue;
            }

            $out[] = [
                'code' => $code,
                'label' => (string) ($field['label'] ?? $code),
                'required' => (bool) ($field['required'] ?? false),
            ];
        }

        return $out;
    }

    // ---------- 聚合页 ----------

    /**
     * 每条数据流一个聚合页：报表算出来的那张输出表，在系统里得有地方看。
     *
     * @param  array<int, array>  $dataFlows
     * @return array<int, array<string, mixed>>
     */
    private function buildAggregatePages(array $dataFlows): array
    {
        $out = [];

        foreach ($dataFlows as $flow) {
            if (count($out) >= self::MAX_AGGREGATE_PAGES) {
                break;
            }

            $patternCode = (string) ($flow['pattern_code'] ?? '');
            $fields = DataFlowBuilder::outputColumns(is_array($flow['data'] ?? null) ? $flow['data'] : []);

            if ($patternCode === '' || $fields === []) {
                continue;
            }

            $name = (string) ($flow['dataset_name'] ?? $flow['name'] ?? '');
            $name = $name !== '' ? $name : $patternCode;

            $out[] = [
                '__columnKey' => self::AGGREGATE_KEY_PREFIX.$patternCode,
                'name' => (string) mb_substr($name, 0, self::MAX_NAME),
                'pattern_code' => $patternCode,
                'dataset_name' => (string) ($flow['dataset_name'] ?? $name),
                // 聚合页按业务列名勾选展示列，取数后再和输出表最新的列对齐
                'fields' => array_values($fields),
            ];
        }

        return $out;
    }

    // ---------- 栏目 ----------

    /**
     * 把页面栏目并回目录树，并且摆在最前面。
     *
     * 顺序就是最终顺序：导入时 company-service 按创建顺序递增 sort_no，而创建顺序
     * 就是这个数组的顺序。所以「让老板先看到看板」这件事，在这里就是把它们拼在
     * 业务栏目前面。
     *
     * 驾驶舱和聚合页各收进一个一级分组。原来不敢这么做，怕分组被目录规范化当成
     * 空分组清掉 —— 这个顾虑不成立：PageBuilder 跑在产物阶段，产出不再过
     * ColumnTreeNormalizer；而且规范化判空时 dashboard / aggregate 算非分组节点，
     * 父分组不会被判空。真正要守的是别让这些栏目回流到目录阶段，那里的别名表会把
     * node_type 改写成 form。
     *
     * 每次展开都先摘掉上一轮生成的页面栏目再重新拼：报表变了（用户删掉一条、或者
     * 换了知识包），对应的聚合页也得跟着走，不能留一个点开没数据的入口。
     *
     * 两个分组的 key 可能和目录阶段撞车：专家蓝本里有「分析与预警」模块时，模型
     * 顺手就会起一个 grp_analytics，底下挂着五张业务表单。这种分组不是我们建的，
     * 不能摘 —— 摘了那五张表单就成了孤儿，预检直接报「父节点不存在」。规则是：
     * 分组只有在摘掉页面栏目之后一个孩子都不剩时才算我们上一轮留下的，才清掉；
     * 还有业务孩子的就沿用它，把页面挂到它底下，名字也不改。
     *
     * @param  array<int, array>  $columns
     * @param  array<int, array>  $dashboards
     * @param  array<int, array>  $pages
     * @return array<int, array>
     */
    private function mergeColumns(array $columns, array $dashboards, array $pages): array
    {
        $business = $this->withoutPageColumns($columns);
        $existing = [];

        foreach ($business as $column) {
            $existing[(string) ($column['key'] ?? '')] = $column;
        }

        $head = [];
        /** @var array<string, array<int, array>> $under 要插到已有分组后面的页面栏目 */
        $under = [];

        $place = function (string $groupKey, string $groupName, string $purpose, array $items, string $nodeType) use (&$head, &$under, $existing): void {
            if ($items === []) {
                return;
            }

            $owner = $existing[$groupKey] ?? null;
            $depth = $owner === null ? 1 : (int) ($owner['depth'] ?? 0) + 1;

            if ($owner === null) {
                $head[] = $this->groupColumn($groupKey, $groupName, $purpose);
            }

            foreach ($items as $item) {
                $column = $this->pageColumn((string) $item['__columnKey'], (string) $item['name'], $nodeType, $groupKey, $depth);

                if ($owner === null) {
                    $head[] = $column;
                } else {
                    $under[$groupKey][] = $column;
                }
            }
        };

        $place(self::COCKPIT_GROUP_KEY, self::COCKPIT_GROUP_NAME, '老板最关心的经营指标总览', $dashboards, 'dashboard');
        $place(self::ANALYTICS_GROUP_KEY, self::ANALYTICS_GROUP_NAME, '数据工厂算出来的报表明细', $pages, 'aggregate');

        if ($under === []) {
            return array_merge($head, $business);
        }

        // 挂到已有分组下的页面紧跟在分组后面：导入按数组顺序建栏目，父节点得先于子节点
        $out = $head;

        foreach ($business as $column) {
            $out[] = $column;
            $key = (string) ($column['key'] ?? '');

            if (isset($under[$key])) {
                array_push($out, ...$under[$key]);
            }
        }

        return $out;
    }

    /**
     * 摘掉上一轮生成的页面栏目，以及因此变空的页面分组。
     *
     * @param  array<int, array>  $columns
     * @return array<int, array>
     */
    private function withoutPageColumns(array $columns): array
    {
        $kept = array_values(array_filter(
            $columns,
            static fn (array $column): bool => ! in_array($column['node_type'] ?? '', ['dashboard', 'aggregate'], true),
        ));

        $hasChildren = [];

        foreach ($kept as $column) {
            $parent = (string) ($column['parent_key'] ?? '');

            if ($parent !== '') {
                $hasChildren[$parent] = true;
            }
        }

        return array_values(array_filter(
            $kept,
            static fn (array $column): bool => ! (
                in_array($column['key'] ?? '', [self::COCKPIT_GROUP_KEY, self::ANALYTICS_GROUP_KEY], true)
                && ! isset($hasChildren[(string) ($column['key'] ?? '')])
            ),
        ));
    }

    /** @return array<string, mixed> */
    private function groupColumn(string $key, string $name, string $purpose): array
    {
        return [
            'key' => $key,
            'name' => $name,
            'node_type' => 'group',
            'parent_key' => null,
            'module' => null,
            'purpose' => $purpose,
            'needs_print' => false,
            'depth' => 0,
        ];
    }

    /** @return array<string, mixed> */
    private function pageColumn(string $key, string $name, string $nodeType, string $parentKey, int $depth = 1): array
    {
        return [
            'key' => $key,
            'name' => $name,
            'node_type' => $nodeType,
            'parent_key' => $parentKey,
            'module' => null,
            'purpose' => $nodeType === 'dashboard' ? '整套系统的核心指标总览' : '数据工厂算出来的报表明细',
            'needs_print' => false,
            'depth' => $depth,
        ];
    }
}
