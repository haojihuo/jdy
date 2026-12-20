<?php

namespace App\Domain\Generation\Artifacts\Dashboard;

/**
 * 看板的配色主题、图表配色方案、组件种类：AI 设计、对话修改、导入平台三处共用这一张表。
 *
 * 取值全部来自平台仪表盘设计器（upstream/vueweb/src/views/dashboard-page）：
 *  - 主题：types/schema.ts 的 DASHBOARD_THEME_PRESETS（去掉 default —— 它是透明卡片 + 软阴影，组件一多整页发灰，
 *    见 Publish/PageSchemaBuilder 的说明），外加我们一直在用的「清爽白」（custom：浅灰底、白卡片、细边框、无阴影）；
 *  - 图表配色方案：editor/components/property-panel.vue 的 COLOR_SCHEME_SWATCHES；
 *  - 组件：constants/widget-registry.ts 的 DASHBOARD_PALETTE_ITEMS（时钟、计时计数两种和业务数据无关，AI 不摆）。
 *
 * 平台的一条运行规则决定了这里怎么存（components/widget-placeholder.vue::themeStyleValue）：页面用内置主题时，
 * 图表配色强制跟主题走，组件自己的 colorScheme 不生效。所以「单张图换个配色」只在「清爽白」这类自定义主题下成立，
 * 内置主题下要换整页主题 —— 对话里照实说。
 */
final class DashboardThemes
{
    /** 自定义主题（不走平台内置预设），单张图的配色能单独改 */
    public const CLEAN = 'clean';

    /**
     * key => [名称, 平台 themePreset, 深色, 一句话风格, 适合]
     *
     * @var array<string, array{0: string, 1: string, 2: bool, 3: string, 4: string}>
     */
    public const THEMES = [
        self::CLEAN => ['清爽白', 'custom', false, '浅灰底白卡片，干净克制', '日常办公、明细多的看板'],
        'deep-ocean' => ['商务蓝调', 'deep-ocean', true, '深蓝画布、白字，数据大屏感', '总览驾驶舱、领导大屏'],
        'dark-tech' => ['深色科技', 'dark-tech', true, '纯黑底、霓虹描边，科技感最强', '生产监控、安全态势大屏'],
        'graphite-pro' => ['石墨专业', 'graphite-pro', true, '石墨深灰，沉稳专业', '设备、质量、运维'],
        'mist-office' => ['雾白办公', 'mist-office', false, '雾蓝底白卡片，蓝色系图表', '人事、行政、培训'],
        'teal-ops' => ['青绿运营', 'teal-ops', false, '青绿色系，清新', '运营、巡检、环保'],
        'warm-sand' => ['暖砂人文', 'warm-sand', false, '米色暖调、大圆角', '人员、客户、服务'],
        'violet-analysis' => ['紫灰分析', 'violet-analysis', false, '紫灰色系，分析报告感', '经营分析、财务'],
        'high-contrast' => ['高对比清晰', 'high-contrast', false, '黑白高对比，粗边框，远处也看得清', '车间、现场看板'],
    ];

    /** 说法 → 主题，对话里用户不会说 key */
    public const THEME_WORDS = [
        '/大屏|深蓝|商务蓝|蓝调/u' => 'deep-ocean',
        '/科技|黑色|纯黑|霓虹|酷炫|炫/u' => 'dark-tech',
        '/石墨|深灰|暗色|深色|夜间/u' => 'graphite-pro',
        '/雾白|淡蓝|办公/u' => 'mist-office',
        '/青绿|绿色|清新|薄荷/u' => 'teal-ops',
        '/暖色|米色|暖砂|温暖|人文/u' => 'warm-sand',
        '/紫色|紫灰|淡紫/u' => 'violet-analysis',
        '/高对比|黑白|看得清|醒目/u' => 'high-contrast',
        '/白色|清爽|简洁|素雅|默认/u' => self::CLEAN,
    ];

    /**
     * 图表配色方案（只在「清爽白」下单张图可改）：key => [名称, 前 6 个色]
     *
     * @var array<string, array{0: string, 1: list<string>}>
     */
    public const SCHEMES = [
        'platform' => ['平台默认', ['#4f46e5', '#06b6d4', '#16a34a', '#f59e0b', '#ef4444', '#a855f7']],
        'business-steady' => ['商务稳重', ['#2563eb', '#0891b2', '#059669', '#d97706', '#7c3aed', '#64748b']],
        'warm-vibrant' => ['暖色活力', ['#ef4444', '#f97316', '#eab308', '#22c55e', '#3b82f6', '#a855f7']],
        'future-tech' => ['未来科技', ['#00e5ff', '#2979ff', '#7c4dff', '#00e676', '#ffea00', '#ff4081']],
        'cool' => ['经典多色', ['#4e79a7', '#f28e2b', '#e15759', '#76b7b2', '#59a14f', '#edc948']],
        'warm' => ['浓郁多彩', ['#1b9e77', '#d95f02', '#7570b3', '#e7298a', '#66a61e', '#e6ab02']],
        'vivid' => ['鲜艳', ['#e41a1c', '#377eb8', '#4daf4a', '#984ea3', '#ff7f00', '#ffff33']],
        'nature' => ['自然', ['#a6cee3', '#1f78b4', '#b2df8a', '#33a02c', '#fb9a99', '#e31a1c']],
        'muted' => ['低饱和', ['#577590', '#f4a261', '#e76f51', '#81b29a', '#6a994e', '#e9c46a']],
        'business' => ['柔和粉彩', ['#8dd3c7', '#ffffb3', '#bebada', '#fb8072', '#80b1d3', '#fdb462']],
        'tech' => ['紫红渐变', ['#003f5c', '#2f4b7c', '#665191', '#a05195', '#d45087', '#f95d6a']],
        'minimal' => ['极简灰', ['#111827', '#374151', '#6b7280', '#2563eb', '#10b981', '#f59e0b']],
        'contrast' => ['强对比', ['#0f172a', '#e11d48', '#2563eb', '#16a34a', '#f59e0b', '#7c3aed']],
        'ops-teal' => ['青绿', ['#0d9488', '#059669', '#2563eb', '#14b8a6', '#0ea5e9', '#047857']],
        'office-mist' => ['蓝色系', ['#2563eb', '#0ea5e9', '#14b8a6', '#3b82f6', '#06b6d4', '#0284c7']],
        'human-sand' => ['暖砂', ['#c2410c', '#65a30d', '#64748b', '#ea580c', '#4d7c0f', '#94a3b8']],
        'analysis-violet' => ['紫色系', ['#4f46e5', '#7c3aed', '#2563eb', '#06b6d4', '#6366f1', '#8b5cf6']],
        'graphite' => ['石墨', ['#3b82f6', '#22d3ee', '#8b5cf6', '#60a5fa', '#06b6d4', '#a78bfa']],
        'clear-contrast' => ['清晰对比', ['#0f172a', '#2563eb', '#dc2626', '#16a34a', '#ca8a04', '#7c3aed']],
    ];

    /** 说法 → 配色方案 */
    public const SCHEME_WORDS = [
        '/暖|红橙|热烈|活力/u' => 'warm-vibrant',
        '/科技|荧光|霓虹/u' => 'future-tech',
        '/稳重|商务|沉稳/u' => 'business-steady',
        '/多彩|五颜六色|丰富|花/u' => 'cool',
        '/鲜艳|亮/u' => 'vivid',
        '/柔和|淡|粉/u' => 'business',
        '/低调|低饱和|莫兰迪/u' => 'muted',
        '/绿|青/u' => 'ops-teal',
        '/蓝/u' => 'office-mist',
        '/紫/u' => 'analysis-violet',
        '/灰|极简|黑白/u' => 'minimal',
    ];

    /**
     * 组件种类：kind => [名称, 平台 widgetType, rendererKey]
     *
     * @var array<string, array{0: string, 1: string, 2: string}>
     */
    public const KINDS = [
        'metric' => ['指标卡', 'metric', 'MetricCardRenderer'],
        'bar' => ['柱状图', 'bar', 'BarChartRenderer'],
        'line' => ['折线图', 'line', 'LineChartRenderer'],
        'pie' => ['饼图', 'pie', 'PieChartRenderer'],
        'ranking' => ['排行榜', 'ranking', 'RankingRenderer'],
        'table' => ['明细表', 'table', 'DetailTableRenderer'],
        'progress' => ['进度图', 'progress', 'ProgressRenderer'],
        'text' => ['文字', 'text', 'TextRenderer'],
        'filter' => ['筛选', 'filter', 'FilterRenderer'],
    ];

    /**
     * 图形变体：variant => [所属 kind, 名称, 写进 style 的键值]
     *
     * 对话里「条形图」「环形图」「面积图」「堆叠」是变体，不是新组件（平台就是这么分的）。
     *
     * @var array<string, array{0: string, 1: string, 2: array<string, mixed>}>
     */
    public const VARIANTS = [
        'column' => ['bar', '竖向柱状', ['barDirection' => 'vertical']],
        'horizontal' => ['bar', '横向条形', ['barDirection' => 'horizontal']],
        'stack' => ['bar', '堆叠柱状', ['barMode' => 'stack']],
        'smooth' => ['line', '平滑折线', ['lineSmooth' => true, 'lineArea' => false]],
        'area' => ['line', '面积图', ['lineSmooth' => true, 'lineArea' => true]],
        'pie' => ['pie', '饼图', ['pieType' => 'pie']],
        'donut' => ['pie', '环形图', ['pieType' => 'donut', 'pieCenterContent' => 'total']],
        'podium' => ['ranking', 'Top3 领奖台', ['rankStyle' => 'podium']],
        'bars' => ['ranking', '条形排行', ['rankStyle' => 'bar']],
        'list' => ['ranking', '榜单列表', ['rankStyle' => 'list']],
        'bar_progress' => ['progress', '进度条', ['progressType' => 'bar']],
        'ring' => ['progress', '环形进度', ['progressType' => 'ring']],
    ];

    /** 说法 → kind / variant（对话里「换成饼图」） */
    public const KIND_WORDS = [
        '/环形图|环图|甜甜圈/u' => ['pie', 'donut'],
        '/饼图|饼状|占比图/u' => ['pie', 'pie'],
        '/面积图/u' => ['line', 'area'],
        '/折线|趋势图|曲线/u' => ['line', 'smooth'],
        '/条形图|横向柱|横着的/u' => ['bar', 'horizontal'],
        '/堆叠/u' => ['bar', 'stack'],
        '/柱状|柱形|柱子/u' => ['bar', 'column'],
        '/排行|排名|榜单|TOP|top/u' => ['ranking', 'bars'],
        '/指标卡|数字卡|大数字/u' => ['metric', null],
        '/明细|表格|清单/u' => ['table', null],
        '/进度|完成率/u' => ['progress', 'bar_progress'],
    ];

    /** 维度日期粒度（平台 DashboardDateGranularity） */
    public const GRANULARITIES = [
        'year' => '按年',
        'year_quarter' => '按季度',
        'year_month' => '按月',
        'year_week' => '按周',
        'year_month_day' => '按天',
    ];

    /** 指标聚合（平台 DashboardAggregation，earliest / latest 对看板意义不大不开放） */
    public const AGGREGATIONS = [
        'count' => '条数',
        'sum' => '合计',
        'avg' => '平均',
        'max' => '最大',
        'min' => '最小',
        'distinct_count' => '去重个数',
    ];

    /** 时间范围 → 平台组件过滤算子（后端 DashboardRuntimeQueryController::normalizeComponentFilterValue 支持的那几个） */
    public const TIME_RANGES = [
        'today' => '今天',
        'this_week' => '本周',
        'this_month' => '本月',
        'this_quarter' => '本季度',
        'this_year' => '本年',
        'recent_days' => '最近 N 天',
    ];

    /** 组件过滤算子（同上，去掉时间类） */
    public const FILTER_OPERATORS = ['eq', 'neq', 'in', 'not_in', 'contains', 'not_contains', 'gt', 'gte', 'lt', 'lte', 'between', 'is_empty', 'is_not_empty'];

    /** 总览用大屏感，业务域看板依次轮换：同一套系统里每块看板一眼能分清 */
    public const ROTATION = ['deep-ocean', 'teal-ops', 'warm-sand', 'violet-analysis', 'graphite-pro', 'mist-office', 'dark-tech', 'high-contrast', self::CLEAN];

    /** 「清爽白」下各看板轮换的图表配色，免得每张图都是同一套蓝紫 */
    public const CLEAN_SCHEMES = ['business-steady', 'warm-vibrant', 'cool', 'ops-teal', 'analysis-violet', 'muted'];

    public static function exists(string $theme): bool
    {
        return isset(self::THEMES[$theme]);
    }

    public static function label(string $theme): string
    {
        return self::THEMES[$theme][0] ?? self::THEMES[self::CLEAN][0];
    }

    public static function isDark(string $theme): bool
    {
        return (bool) (self::THEMES[$theme][2] ?? false);
    }

    /** 自定义主题（不是平台内置预设）：单张图的配色能单独改 */
    public static function allowsWidgetScheme(string $theme): bool
    {
        return (self::THEMES[$theme][1] ?? 'custom') === 'custom';
    }

    public static function kindLabel(string $kind, ?string $variant = null): string
    {
        if ($variant !== null && isset(self::VARIANTS[$variant]) && self::VARIANTS[$variant][0] === $kind) {
            return self::VARIANTS[$variant][1];
        }

        return self::KINDS[$kind][0] ?? $kind;
    }

    /** 用户的说法认成主题 key；本来就是 key 也认 */
    public static function resolveTheme(string $said): ?string
    {
        $said = trim($said);

        if (self::exists($said)) {
            return $said;
        }

        foreach (self::THEMES as $key => $def) {
            if ($said !== '' && ($said === $def[0] || str_contains($said, $def[0]))) {
                return $key;
            }
        }

        foreach (self::THEME_WORDS as $pattern => $key) {
            if (preg_match($pattern, $said) === 1) {
                return $key;
            }
        }

        return null;
    }

    public static function resolveScheme(string $said): ?string
    {
        $said = trim($said);

        if (isset(self::SCHEMES[$said])) {
            return $said;
        }

        foreach (self::SCHEMES as $key => $def) {
            if ($said !== '' && $said === $def[0]) {
                return $key;
            }
        }

        foreach (self::SCHEME_WORDS as $pattern => $key) {
            if (preg_match($pattern, $said) === 1) {
                return $key;
            }
        }

        return null;
    }

    /** 写进提示词的主题 / 配色 / 组件清单 */
    public static function promptMenu(): string
    {
        $themes = [];

        foreach (self::THEMES as $key => [$name, , $dark, $style, $fit]) {
            $themes[] = "  - {$key}：{$name}（".($dark ? '深色' : '浅色')."，{$style}；适合{$fit}）";
        }

        $schemes = [];

        foreach (self::SCHEMES as $key => [$name]) {
            $schemes[] = "{$key}={$name}";
        }

        $variants = [];

        foreach (self::VARIANTS as $key => [$kind, $name]) {
            $variants[$kind][] = "{$key}={$name}";
        }

        $kinds = [];

        foreach (self::KINDS as $key => [$name]) {
            $kinds[] = "  - {$key}：{$name}".(isset($variants[$key]) ? '（variant：'.implode('、', $variants[$key]).'）' : '');
        }

        return "整页主题 theme（每块看板一个）：\n".implode("\n", $themes)
            ."\n单张图配色 colorScheme（只在主题是 clean 时生效；其它主题下图表配色跟着主题走）：".implode('、', $schemes)
            ."\n组件 kind：\n".implode("\n", $kinds)
            ."\n时间粒度 granularity（维度是日期时）：".implode('、', array_map(static fn ($k, $v) => "{$k}={$v}", array_keys(self::GRANULARITIES), self::GRANULARITIES))
            ."\n聚合 aggregation：".implode('、', array_map(static fn ($k, $v) => "{$k}={$v}", array_keys(self::AGGREGATIONS), self::AGGREGATIONS))
            ."\n时间范围 time_range：".implode('、', array_map(static fn ($k, $v) => "{$k}={$v}", array_keys(self::TIME_RANGES), self::TIME_RANGES)).'（recent_days 要带 days）';
    }
}
