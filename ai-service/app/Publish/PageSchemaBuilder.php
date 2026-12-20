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
        'ranking' => ['ranking', 'RankingRenderer'],
        'table' => ['table', 'DetailTableRenderer'],
        'progress' => ['progress', 'ProgressRenderer'],
        'text' => ['text', 'TextRenderer'],
        'filter' => ['filter', 'FilterRenderer'],
    ];

    /**
     * 画布配色：浅灰底、白卡片、细边框、无阴影（看板没指定主题、或主题是「清爽白」时）。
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
     * 平台内置主题的取值，抄自前端 types/schema.ts 的 DASHBOARD_THEME_PRESETS。
     *
     * 运行态按 themePreset 直接取预设，这里再写进组件 style 是为了和设计器里「切换主题」的结果一模一样
     * （前端 applyBuiltInThemeToWidget），用户以后在设计器里打开不会看到「被改动」的样式。
     */
    private const PRESETS = [
        'dark-tech' => ['canvasBackground' => '#000000', 'widgetBackground' => 'transparent', 'widgetFontColor' => '#e6f7ff', 'widgetBorderColor' => '#00b7ff', 'showBorder' => true, 'widgetRadius' => 24, 'widgetShadow' => 'none', 'borderWidth' => 1, 'trackColor' => '#164e63', 'pieLabelLineColor' => '#7dd3fc', 'schemes' => ['bar' => 'platform', 'line' => 'cool', 'pie' => 'nature', 'ranking' => 'vivid', 'progress' => 'warm']],
        'deep-ocean' => ['canvasBackground' => '#05224a', 'widgetBackground' => '#093562', 'widgetFontColor' => '#ffffff', 'widgetBorderColor' => '#3d8fd1', 'showBorder' => false, 'widgetRadius' => 0, 'widgetShadow' => 'none', 'borderWidth' => 1, 'trackColor' => '#0c4a6e', 'pieLabelLineColor' => '#ffffff', 'schemes' => ['bar' => 'cool', 'line' => 'vivid', 'pie' => 'warm', 'ranking' => 'nature', 'progress' => 'platform']],
        'mist-office' => ['canvasBackground' => '#dce4ef', 'widgetBackground' => '#ffffff', 'widgetFontColor' => '#1e293b', 'widgetBorderColor' => '#d8e0ea', 'showBorder' => false, 'widgetRadius' => 8, 'widgetShadow' => 'soft', 'borderWidth' => 1, 'trackColor' => '#e8eef6', 'pieLabelLineColor' => '#94a3b8', 'schemes' => ['bar' => 'office-mist', 'line' => 'office-mist', 'pie' => 'office-mist', 'ranking' => 'office-mist', 'progress' => 'office-mist']],
        'teal-ops' => ['canvasBackground' => '#def4ef', 'widgetBackground' => '#ffffff', 'widgetFontColor' => '#134e4a', 'widgetBorderColor' => '#5ec4b4', 'showBorder' => true, 'widgetRadius' => 16, 'widgetShadow' => 'none', 'borderWidth' => 1, 'trackColor' => '#e4f4f1', 'pieLabelLineColor' => '#5b7c78', 'schemes' => ['bar' => 'ops-teal', 'line' => 'ops-teal', 'pie' => 'ops-teal', 'ranking' => 'ops-teal', 'progress' => 'ops-teal']],
        'graphite-pro' => ['canvasBackground' => '#12151c', 'widgetBackground' => '#2a3140', 'widgetFontColor' => '#e8edf4', 'widgetBorderColor' => '#4b5568', 'showBorder' => true, 'widgetRadius' => 2, 'widgetShadow' => 'none', 'borderWidth' => 1, 'trackColor' => '#323a48', 'pieLabelLineColor' => '#c5cedb', 'schemes' => ['bar' => 'graphite', 'line' => 'graphite', 'pie' => 'graphite', 'ranking' => 'graphite', 'progress' => 'graphite']],
        'warm-sand' => ['canvasBackground' => '#eadfcb', 'widgetBackground' => '#fffaf2', 'widgetFontColor' => '#3f3428', 'widgetBorderColor' => '#e4d8c6', 'showBorder' => false, 'widgetRadius' => 20, 'widgetShadow' => 'strong', 'borderWidth' => 1, 'trackColor' => '#efe6d8', 'pieLabelLineColor' => '#8a7a68', 'schemes' => ['bar' => 'human-sand', 'line' => 'human-sand', 'pie' => 'human-sand', 'ranking' => 'human-sand', 'progress' => 'human-sand']],
        'violet-analysis' => ['canvasBackground' => '#e9e4f2', 'widgetBackground' => 'transparent', 'widgetFontColor' => '#312e42', 'widgetBorderColor' => '#8b7fb3', 'showBorder' => true, 'widgetRadius' => 0, 'widgetShadow' => 'none', 'borderWidth' => 1, 'trackColor' => '#ddd6eb', 'pieLabelLineColor' => '#8b85a1', 'schemes' => ['bar' => 'analysis-violet', 'line' => 'analysis-violet', 'pie' => 'analysis-violet', 'ranking' => 'analysis-violet', 'progress' => 'analysis-violet']],
        'high-contrast' => ['canvasBackground' => '#e2e8f0', 'widgetBackground' => '#ffffff', 'widgetFontColor' => '#0f172a', 'widgetBorderColor' => '#0f172a', 'showBorder' => true, 'widgetRadius' => 0, 'widgetShadow' => 'none', 'borderWidth' => 2, 'trackColor' => '#e2e8f0', 'pieLabelLineColor' => '#334155', 'schemes' => ['bar' => 'clear-contrast', 'line' => 'clear-contrast', 'pie' => 'clear-contrast', 'ranking' => 'clear-contrast', 'progress' => 'clear-contrast']],
    ];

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
        'ranking' => ['plotBackground' => self::CARD_BACKGROUND, 'rankStyle' => 'bar', 'showValue' => true],
        'progress' => ['plotBackground' => self::CARD_BACKGROUND, 'progressType' => 'bar', 'progressDisplay' => 'completion'],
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
        'filter' => ['plotBackground' => self::CARD_BACKGROUND],
    ];

    /** 文字组件（分区标题 / 说明）的样式：靠左、加粗一点，不要卡片 */
    private const TEXT_STYLE = ['fontSize' => 16, 'align' => 'left', 'padding' => 8, 'fontWeight' => 600, 'colorMode' => 'theme'];

    /** 变体写进 style 的键，和 Artifacts\Dashboard\DashboardThemes::VARIANTS 一致 */
    private const VARIANT_STYLES = [
        'column' => ['barDirection' => 'vertical'],
        'horizontal' => ['barDirection' => 'horizontal'],
        'stack' => ['barMode' => 'stack'],
        'smooth' => ['lineSmooth' => true, 'lineArea' => false],
        'area' => ['lineSmooth' => true, 'lineArea' => true],
        'pie' => ['pieType' => 'pie'],
        'donut' => ['pieType' => 'donut', 'pieCenterContent' => 'total'],
        'podium' => ['rankStyle' => 'podium'],
        'bars' => ['rankStyle' => 'bar'],
        'list' => ['rankStyle' => 'list'],
        'bar_progress' => ['progressType' => 'bar'],
        'ring' => ['progressType' => 'ring'],
    ];

    /** 表单控件 type → 仪表盘 fieldType（前端 dashboard-datasets.ts FORM_TYPE_MAP），筛选组件按它出控件 */
    private const FIELD_TYPES = [
        'number' => 'number', 'date_time' => 'date', 'date_range' => 'date',
        'select' => 'select', 'multi_select' => 'select', 'radio' => 'select', 'checkbox' => 'select',
        'member_picker' => 'member', 'member_multi' => 'member',
        'department_picker' => 'department', 'department_multi' => 'department',
        'select_data' => 'customer',
    ];

    /**
     * @param  array<int, array<string, mixed>>  $widgets  蓝图里的组件描述
     * @param  array<string, int>  $columnIds  栏目 key => column_id
     * @param  array<string, string>  $columnNames  栏目 key => 栏目名
     * @param  array<string, mixed>  $page  蓝图里这块看板本身（取 theme / color_scheme；老调用不传，按原来的清爽白）
     * @param  array<string, array<string, string>>  $fieldTypes  栏目 key => 字段 code => 控件 type（筛选组件用）
     * @return array<string, mixed>|null  一个组件都绑不上时返回 null
     */
    public function dashboard(
        int $columnId,
        string $pageName,
        array $widgets,
        array $columnIds,
        array $columnNames,
        array $page = [],
        array $fieldTypes = [],
    ): ?array {
        $theme = (string) ($page['theme'] ?? '');
        $preset = self::PRESETS[$theme] ?? null;
        $boardScheme = (string) ($page['color_scheme'] ?? '');
        $built = [];
        $ids = [];

        foreach ($widgets as $index => $widget) {
            if (is_array($widget)) {
                $ids[$this->widgetId($widget, $index)] = true;
            }
        }

        foreach ($widgets as $index => $widget) {
            $one = is_array($widget) ? $this->widget($widget, $index, $columnIds, $columnNames, $fieldTypes) : null;

            if ($one === null) {
                continue;
            }

            if ($one['widgetType'] === 'filter') {
                $one['style']['targetWidgetIds'] = $this->filterTargets($widget, $widgets, $ids);
            }

            $one['style'] = $preset !== null
                ? $this->presetStyle($one['style'], $one['widgetType'], $preset)
                : $this->cleanStyle($one['style'], $one['widgetType'], (string) ($widget['color_scheme'] ?? $boardScheme));
            // 空数组会被 json 成 []，前端要的是对象
            $one['style'] = (object) $one['style'];
            $built[] = $one;
        }

        // 只剩文字、或者组件全都绑不上（比如引用的表单被用户删了）就别存这一版：
        // 存下来用户看到的是一张空画布，还得自己猜是哪里出了问题
        if (array_filter($built, static fn (array $w): bool => $w['widgetType'] !== 'text') === []) {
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
            'globalSettings' => $preset !== null ? [
                'theme' => in_array($theme, ['dark-tech', 'deep-ocean', 'graphite-pro'], true) ? 'dark' : 'light',
                'themePreset' => $theme,
                'autoRefresh' => false,
                'refreshInterval' => 0,
                'themeColor' => '#409eff',
                'canvasBackground' => $preset['canvasBackground'],
                'widgetFontColor' => $preset['widgetFontColor'],
                'widgetBorderColor' => $preset['widgetBorderColor'],
                'widgetRadius' => $preset['widgetRadius'],
                'widgetShadow' => $preset['widgetShadow'],
            ] : [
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
     * 蓝图（数组形态）里每张表单主表字段的控件类型：栏目 key => code => type。筛选组件按它出控件。
     *
     * @param  array<string, mixed>  $blueprint
     * @return array<string, array<string, string>>
     */
    public static function fieldTypes(array $blueprint): array
    {
        $out = [];

        foreach (is_array($blueprint['forms'] ?? null) ? $blueprint['forms'] : [] as $key => $form) {
            foreach (is_array($form['fieldSchema'] ?? null) ? $form['fieldSchema'] : [] as $field) {
                $code = is_array($field) ? (string) ($field['code'] ?? '') : '';

                if ($code !== '' && ($field['parentId'] ?? null) === null) {
                    $out[(string) $key][$code] = (string) ($field['type'] ?? '');
                }
            }
        }

        return $out;
    }

    /** 蓝图组件有自己的编号就用它（筛选联动按编号指向），老蓝图没有就按顺序编 */
    private function widgetId(array $widget, int $index): string
    {
        $id = (string) ($widget['id'] ?? '');

        return $id !== '' ? $id : 'w_'.($index + 1);
    }

    /**
     * @param  array<string, mixed>  $widget
     * @param  array<string, int>  $columnIds
     * @param  array<string, string>  $columnNames
     * @param  array<string, array<string, string>>  $fieldTypes
     * @return array<string, mixed>|null
     */
    private function widget(array $widget, int $index, array $columnIds, array $columnNames, array $fieldTypes = []): ?array
    {
        $kind = (string) ($widget['kind'] ?? '');
        $spec = self::WIDGETS[$kind] ?? null;

        if ($spec === null) {
            return null;
        }

        $position = is_array($widget['position'] ?? null) ? $widget['position'] : [];
        $base = [
            'widgetId' => $this->widgetId($widget, $index),
            'widgetType' => $spec[0],
            'rendererKey' => $spec[1],
            'title' => (string) ($widget['title'] ?? ''),
            'position' => [
                'x' => (int) ($position['x'] ?? 0),
                'y' => (int) ($position['y'] ?? 0),
                'w' => (int) ($position['w'] ?? 30),
                'h' => (int) ($position['h'] ?? 32),
            ],
        ];

        if ($kind === 'text') {
            $content = trim((string) ($widget['content'] ?? ''));

            return $content === '' ? null : $base + [
                'content' => $content,
                'style' => self::WIDGET_STYLES['text'] + self::TEXT_STYLE,
            ];
        }

        $columnKey = (string) ($widget['column_key'] ?? '');
        $sourceId = (int) ($columnIds[$columnKey] ?? 0);

        if ($sourceId <= 0) {
            return null;
        }

        $dimensions = [];
        $metrics = [];
        $binding = [];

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

        // 进度图的当前值 / 目标值有自己的绑定槽（DashboardWidgetDataBinding.currentValueField / targetValueField）
        if ($kind === 'progress') {
            if ($metrics === [] || ! is_array($widget['target'] ?? null)) {
                return null;
            }

            $binding['currentValueField'] = $metrics;
            $binding['targetValueField'] = [$this->metricRef($widget['target'] + ['aggregation' => 'sum'])];
            $metrics = [];
        }

        if ($dimensions === [] && $metrics === [] && $binding === []) {
            return null;
        }

        $style = self::WIDGET_STYLES[$spec[0]] ?? [];
        $style = array_replace($style, self::VARIANT_STYLES[(string) ($widget['variant'] ?? '')] ?? []);
        $limit = (int) ($widget['limit'] ?? 0);

        if ($limit > 0) {
            $style = $kind === 'ranking' || $kind === 'table'
                ? array_replace($style, ['limitEnabled' => true, 'topN' => $limit])
                : array_replace($style, ['limit' => $limit, 'limitEnabled' => true, 'topN' => $limit]);
        }

        // jdy2-g6：报表的「从高到低 / 从低到高」（ReportViewApplier 写的 sort）；排行组件读 sortOrder，柱状 / 饼图读 sort
        $sort = (string) ($widget['sort'] ?? '');

        if ($sort === 'asc' || $sort === 'desc') {
            $style = $kind === 'ranking'
                ? array_replace($style, ['sortOrder' => $sort])
                : array_replace($style, ['sort' => $sort === 'asc' ? 'metric_asc' : 'metric_desc']);
        }

        if ($kind === 'filter') {
            $code = (string) ($widget['dimension']['code'] ?? '');
            $style['filterKind'] = (string) ($widget['filter_kind'] ?? 'dropdown');
            $style['filterFieldType'] = self::FIELD_TYPES[(string) ($fieldTypes[$columnKey][$code] ?? '')] ?? 'text';
            $style['filterLinkMode'] = 'single';
        }

        return $base + [
            'datasetId' => 'form:'.$sourceId,
            'dataSource' => [
                'sourceType' => 'form',
                'sourceId' => 'form:'.$sourceId,
                'sourceName' => (string) ($columnNames[$columnKey] ?? ''),
            ],
            'dataBinding' => [
                'dimensions' => $dimensions,
                'metrics' => $metrics,
                'filters' => $this->filters($widget),
                'filterMatchMode' => 'all',
            ] + $binding,
            'style' => $style,
        ];
    }

    /**
     * 组件自己的过滤：固定条件 + 时间范围。算子是平台组件过滤支持的那几个
     * （DashboardRuntimeQueryController::normalizeComponentFilterValue），recent_days 由平台换成上海自然日区间。
     *
     * @return list<array<string, mixed>>
     */
    private function filters(array $widget): array
    {
        $out = [];

        foreach (is_array($widget['filters'] ?? null) ? $widget['filters'] : [] as $filter) {
            $code = is_array($filter) ? (string) ($filter['code'] ?? '') : '';

            if ($code === '') {
                continue;
            }

            $one = ['fieldId' => $code, 'operator' => (string) ($filter['operator'] ?? 'eq')];

            if (array_key_exists('value', $filter) && $filter['value'] !== null) {
                $one['value'] = $filter['value'];
            }

            $out[] = $one;
        }

        $range = is_array($widget['time_range'] ?? null) ? $widget['time_range'] : null;

        if ($range !== null && (string) ($range['code'] ?? '') !== '') {
            $preset = (string) ($range['preset'] ?? '');
            $one = ['fieldId' => (string) $range['code'], 'operator' => $preset];

            if ($preset === 'recent_days') {
                $one['value'] = [(int) ($range['days'] ?? 30)];
            }

            $out[] = $one;
        }

        return $out;
    }

    /**
     * 筛选组件联动哪几个组件：写了 targets 就按编号；没写就联动同一张表单上的全部数据组件。
     *
     * @param  array<int, mixed>  $widgets
     * @param  array<string, true>  $ids
     * @return list<string>
     */
    private function filterTargets(array $filter, array $widgets, array $ids): array
    {
        $targets = array_values(array_filter(
            array_map('strval', is_array($filter['targets'] ?? null) ? $filter['targets'] : []),
            static fn (string $id): bool => isset($ids[$id]),
        ));

        if ($targets !== []) {
            return $targets;
        }

        foreach ($widgets as $index => $widget) {
            if (! is_array($widget) || in_array($widget['kind'] ?? '', ['text', 'filter'], true)) {
                continue;
            }

            if ((string) ($widget['column_key'] ?? '') === (string) ($filter['column_key'] ?? '')) {
                $targets[] = $this->widgetId($widget, $index);
            }
        }

        return $targets;
    }

    /** 清爽白：白卡片 + 组件自己的配色（看板默认配色 / 单张图改过的） */
    private function cleanStyle(array $style, string $type, string $scheme): array
    {
        if ($scheme !== '' && in_array($type, ['bar', 'line', 'pie', 'ranking', 'progress'], true)) {
            $style['colorScheme'] = $scheme;
        }

        return $style;
    }

    /** 内置主题：照前端 applyBuiltInThemeToWidget 写一遍 */
    private function presetStyle(array $style, string $type, array $preset): array
    {
        $solid = $preset['widgetBackground'] !== 'transparent';
        $card = $solid ? $preset['widgetBackground'] : 'transparent';

        $style['fontColor'] = $preset['widgetFontColor'];
        $style['fontColorMode'] = 'theme';
        $style['borderColor'] = $preset['widgetBorderColor'];
        $style['borderColorMode'] = 'theme';
        // 无边框主题下明细表仍保留描边，免得和画布糊成一块（themeShowsWidgetBorder）
        $style['showBorder'] = ! $preset['showBorder'] && $type === 'table' ? true : $preset['showBorder'];
        $style['borderRadius'] = $preset['widgetRadius'];
        $style['borderWidth'] = $preset['borderWidth'];

        if ($type === 'text') {
            $style['color'] = $preset['widgetFontColor'];
            $style['colorMode'] = 'theme';
            $style['background'] = 'transparent';
            $style['showBorder'] = false;
        }

        if ($type === 'metric') {
            $style['fillMode'] = $solid ? 'color' : 'transparent';

            if ($solid) {
                $style['fillColor'] = $preset['widgetBackground'];
            } else {
                unset($style['fillColor']);
            }
        }

        if (in_array($type, ['bar', 'line', 'pie', 'ranking', 'table', 'progress', 'filter'], true)) {
            $style['plotBackground'] = $card;
        }

        if ($type === 'table') {
            $style['headerBackgroundMode'] = 'auto';
        }

        if ($type === 'progress') {
            $style['trackColor'] = $preset['trackColor'];
        }

        if (isset($preset['schemes'][$type])) {
            $style['colorScheme'] = $preset['schemes'][$type];
        }

        if ($type === 'pie') {
            $style['pieLabelLineColor'] = $preset['pieLabelLineColor'];
        }

        return $style;
    }

    /**
     * @param  array<string, mixed>  $field
     * @return array<string, mixed>
     */
    private function fieldRef(array $field): array
    {
        $code = (string) ($field['code'] ?? '');
        $ref = [
            'fieldId' => $code,
            'fieldName' => (string) ($field['label'] ?? $code),
            'sort' => 'default',
        ];

        $granularity = (string) ($field['granularity'] ?? '');

        if ($granularity !== '') {
            $ref['dateGranularity'] = $granularity;
            $ref['sort'] = 'asc';
        }

        return $ref;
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
