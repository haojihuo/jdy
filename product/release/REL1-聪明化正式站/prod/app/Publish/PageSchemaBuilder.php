<?php

namespace App\Publish;

/**
 * 蓝图里的页面描述 → 平台的 DashboardSchema / AggregateSchema。
 *
 * 这一层放在网关而不是 ai-service，原因只有一个：schema 里要写真实的 column_id
 * 和 flow_id，而这些 id 是导入过程中才产生的。ai-service 那边只决定「摆什么」
 * （见 Domain/Generation/Artifacts/PageBuilder），这里负责把它翻译成前端画布
 * 认得的形状。
 *
 * 前端的默认值（60 列栅格、主题色、组件圆角）在这里重复了一遍。不这么做的替代
 * 方案是让前端把缺省值补全，但那样一份 AI 建出来的仪表盘和手工建的就不是同一种
 * 东西了 —— 用户第一次点开编辑器，会看到自己从没设置过的样式被「改动」。
 */
class PageSchemaBuilder
{
    /** 与前端 DASHBOARD_GRID_* 一致 */
    private const GRID_COLUMNS = 60;

    private const GRID_ROW_HEIGHT = 10;

    private const GRID_GAP = 1;

    /** kind => [widgetType, rendererKey]，取自前端 DASHBOARD_PALETTE_ITEMS */
    private const WIDGETS = [
        'metric' => ['metric', 'MetricCardRenderer'],
        'bar' => ['bar', 'BarChartRenderer'],
        'line' => ['line', 'LineChartRenderer'],
        'pie' => ['pie', 'PieChartRenderer'],
        'table' => ['table', 'DetailTableRenderer'],
        'text' => ['text', 'TextRenderer'],
    ];

    /**
     * 画布配色：浅灰底、白卡片、细边框、无阴影。
     *
     * 走 custom 而不是内置主题：内置主题的阴影是写死在预设里的，运行态会无视
     * globalSettings.widgetShadow；而默认主题的组件又是透明底 + 阴影，AI 摆的
     * 组件一多，阴影叠在一起整页发灰。
     */
    private const CANVAS_BACKGROUND = '#f3f5f9';

    private const CARD_BACKGROUND = '#ffffff';

    private const CARD_BORDER = '#e3e8f0';

    private const FONT_COLOR = '#303847';

    private const CARD_RADIUS = 8;

    /**
     * widgetType => 组件一建出来就带的样式，取自前端 defaultWidgetStyle()，再加
     * 上白卡片底色（指标卡用 fillMode/fillColor，图表和表格用 plotBackground）。
     *
     * 没列出来的类型只带卡片底色。但 style 这一项必须存在：运行态的组件取数
     * 签名直接读 widget.style.xxx，缺了这一项整个组件就不发请求了。
     */
    private const WIDGET_STYLES = [
        'metric' => [
            'fillMode' => 'color',
            'fillColor' => self::CARD_BACKGROUND,
        ],
        'bar' => ['plotBackground' => self::CARD_BACKGROUND],
        'line' => ['plotBackground' => self::CARD_BACKGROUND],
        'pie' => [
            'plotBackground' => self::CARD_BACKGROUND,
            'pieLabelLayout' => 'outer',
            'pieLabelContent' => 'value',
            'pieLegendContent' => 'name',
            'pieCenterContent' => 'none',
            'showDataLabel' => true,
            'mergeOthers' => true,
        ],
        'table' => [
            'plotBackground' => self::CARD_BACKGROUND,
            'align' => 'left',
            'showSummary' => true,
            'freezeFirst' => true,
            'autoScroll' => false,
            'autoScrollSpeed' => 'normal',
            'columnWidth' => 'fit',
            'tableRowLimit' => 50,
        ],
        'text' => ['background' => 'transparent', 'showBorder' => false],
    ];

    /**
     * @param  array<int, array<string, mixed>>  $widgets  蓝图里的组件描述
     * @param  array<string, int>  $columnIds  栏目 key => column_id
     * @param  array<string, string>  $columnNames  栏目 key => 栏目名
     * @return array<string, mixed>|null  一个组件都绑不上时返回 null
     */
    public function dashboard(
        int $columnId,
        string $pageName,
        array $widgets,
        array $columnIds,
        array $columnNames,
    ): ?array {
        $built = [];

        foreach ($widgets as $index => $widget) {
            $one = $this->widget($widget, $index, $columnIds, $columnNames);

            if ($one !== null) {
                $built[] = $one;
            }
        }

        // 组件全都绑不上（比如引用的表单被用户删了）就别存这一版：
        // 存下来用户看到的是一张空画布，还得自己猜是哪里出了问题
        if ($built === []) {
            return null;
        }

        return [
            'pageId' => 'dashboard_'.$columnId,
            'pageType' => 'dashboard',
            'pageName' => $pageName,
            'versionNo' => 1,
            'layout' => [
                'type' => 'grid',
                'columns' => self::GRID_COLUMNS,
                'rowHeight' => self::GRID_ROW_HEIGHT,
                'gap' => self::GRID_GAP,
            ],
            'widgets' => $built,
            'globalSettings' => [
                'theme' => 'light',
                'themePreset' => 'custom',
                'autoRefresh' => false,
                'refreshInterval' => 0,
                'themeColor' => '#409eff',
                'canvasBackground' => self::CANVAS_BACKGROUND,
                'widgetFontColor' => self::FONT_COLOR,
                'widgetBorderColor' => self::CARD_BORDER,
                'widgetRadius' => self::CARD_RADIUS,
                'widgetShadow' => 'none',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $widget
     * @param  array<string, int>  $columnIds
     * @param  array<string, string>  $columnNames
     * @return array<string, mixed>|null
     */
    private function widget(array $widget, int $index, array $columnIds, array $columnNames): ?array
    {
        $kind = (string) ($widget['kind'] ?? '');
        $spec = self::WIDGETS[$kind] ?? null;

        if ($spec === null) {
            return null;
        }

        $columnKey = (string) ($widget['column_key'] ?? '');
        $sourceId = (int) ($columnIds[$columnKey] ?? 0);

        if ($sourceId <= 0) {
            return null;
        }

        $dimensions = [];
        $metrics = [];

        if (is_array($widget['dimension'] ?? null)) {
            $dimensions[] = $this->fieldRef($widget['dimension']);
        }

        if (is_array($widget['metric'] ?? null)) {
            $metrics[] = $this->metricRef($widget['metric']);
        }

        // 明细表不聚合，勾的是要显示哪几列，所以列都落在 dimensions 上
        foreach (is_array($widget['fields'] ?? null) ? $widget['fields'] : [] as $field) {
            if (is_array($field)) {
                $dimensions[] = $this->fieldRef($field);
            }
        }

        if ($dimensions === [] && $metrics === []) {
            return null;
        }

        $position = is_array($widget['position'] ?? null) ? $widget['position'] : [];

        return [
            'widgetId' => 'w_'.($index + 1),
            'widgetType' => $spec[0],
            'rendererKey' => $spec[1],
            'title' => (string) ($widget['title'] ?? ''),
            'position' => [
                'x' => (int) ($position['x'] ?? 0),
                'y' => (int) ($position['y'] ?? 0),
                'w' => (int) ($position['w'] ?? 30),
                'h' => (int) ($position['h'] ?? 32),
            ],
            'datasetId' => 'form:'.$sourceId,
            'dataSource' => [
                'sourceType' => 'form',
                'sourceId' => 'form:'.$sourceId,
                'sourceName' => (string) ($columnNames[$columnKey] ?? ''),
            ],
            'dataBinding' => [
                'dimensions' => $dimensions,
                'metrics' => $metrics,
                'filters' => [],
                'filterMatchMode' => 'all',
            ],
            // 空数组会被 json 成 []，前端要的是对象
            'style' => (object) (self::WIDGET_STYLES[$spec[0]] ?? []),
        ];
    }

    /**
     * @param  array<string, mixed>  $field
     * @return array<string, mixed>
     */
    private function fieldRef(array $field): array
    {
        $code = (string) ($field['code'] ?? '');

        return [
            'fieldId' => $code,
            'fieldName' => (string) ($field['label'] ?? $code),
            'sort' => 'default',
        ];
    }

    /**
     * @param  array<string, mixed>  $metric
     * @return array<string, mixed>
     */
    private function metricRef(array $metric): array
    {
        $ref = $this->fieldRef($metric);
        $alias = (string) ($metric['alias'] ?? '');

        if ($alias !== '') {
            $ref['alias'] = $alias;
        }

        $ref['aggregation'] = (string) ($metric['aggregation'] ?? 'count');
        $ref['calculation'] = 'none';

        return $ref;
    }

    /**
     * 聚合页。
     *
     * columns 故意留空：聚合页每次取数都会拿输出表最新的列覆盖它，勾选状态靠
     * selectedFields 里的业务列名维持。写一份猜出来的物理列名进去，只会在报表
     * 改过之后变成一份对不上的旧快照。
     *
     * @param  array<string, mixed>  $page
     * @return array<string, mixed>
     */
    public function aggregate(string $pageName, array $page, int $flowId): array
    {
        $fields = array_values(array_filter(
            (array) ($page['fields'] ?? []),
            static fn ($f): bool => is_string($f) && $f !== '',
        ));

        return [
            'pageType' => 'aggregate',
            'pageName' => $pageName,
            'versionNo' => 1,
            'sourceType' => 'data_factory',
            'source' => [
                'flowId' => $flowId,
                'datasetName' => (string) ($page['dataset_name'] ?? $pageName),
                // 物理表名只做展示与排查，取数只认 flowId，导入时没有必要再查一次
                'tableName' => '',
            ],
            'columns' => [],
            'selectedFields' => $fields,
            'colorRules' => [],
            'tableDisplay' => ['density' => 'standard', 'align' => 'left'],
        ];
    }
}
