<script setup lang="ts">
/* eslint-disable no-await-in-loop, no-continue, no-nested-ternary, no-underscore-dangle, no-void -- 表格分页/子表协议字段与图表调度需要这些写法 */
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import { useElementSize } from '@vueuse/core';
import { useAuthStore } from '@/store/modules/auth';
import { type ECOption, useEcharts } from '@/hooks/common/echarts';
import {
  resolveBuiltInThemePreset,
  resolveDashboardThemeSurface,
  themeShowsWidgetBorder,
} from '../types/schema';
import type {
  DashboardFilterCond,
  DashboardMetricRef,
  DashboardWidget,
  GlobalSettings,
} from '../types/schema';
import {
  type DashboardComponentFilterGroup,
  type DashboardFilterChange,
  type DashboardFilterState,
  componentFilterGroupNeedsDebounce,
  readComponentFilterGroup,
  widgetUsesDetailedComponentFilters,
} from '../utils/filter';
import { computeCounter, readCounterConfig } from '../utils/counter';
import {
  type ChartValueAxisScale,
  collectChartAxisSampleValues,
  createDistinctAxisLabelFormatter,
  resolveAxisLabelDecimalPlaces,
  resolveChartValueAxisScale,
} from '../utils/chart-axis';
import {
  barSeriesValueFormat,
  barSharedValueFormat,
  buildBarValueAxisSpec,
  formatBarAxisTooltip,
  jdy2EscapeTooltipText, // jdy2-audit: R2-10 import
} from '../utils/bar-chart-display';
import {
  layoutRankingBar,
  rankingBarAxis,
  resolveRankingBarScale,
  widestRankingValueLabel,
} from '../utils/ranking-bar-layout';
import {
  type AggregateChartView,
  acceptAggregateView,
  applyChartFontColor,
  chartQueryDrawKey,
  createChartDrawScheduler,
  metricAggregateQueries,
  resolveChartDisplayMetrics,
  resolveRankingAggregateSort,
} from '../utils/chart-refresh';
import {
  formatDashboardValue,
  formatDisplayDecimal,
  parseManualDecimalPlaces,
  resolveAutoDecimalPlaces,
  resolveChartAxisDecimalPlaces,
  resolveDisplayDecimalPlaces,
  resolveSeriesDisplayCalculation,
  resolveSharedAxisCalculation,
} from '../utils/number-format';
import { resolvePieSourceCategoryCount } from '../utils/pie-category-count';
import {
  PIE_MAX_SLICES,
  type PieLabelLayout,
  buildPieSeriesLabelOptions,
  limitPieSlices,
  pieBoxIsCompact,
  pieBoxIsTiny,
  resolvePieGeometry,
  resolvePieLabelLayout,
} from '../utils/pie-label-layout';
import {
  normalizeMetricCalculation,
  parseDashboardNumber,
  reconcileComparisonMetricGroups,
} from '../utils/aggregation';
import { coerceTableRowLimit } from '../utils/table-row-limit';
import {
  dataFactoryLastUpdateTime,
  parseDashboardDatasetRef,
} from '../services/dashboard-datasets';
import { formQueryRuntimeKey, loadFormQueryDataset } from '../services/dashboard-form-query';
import {
  loadDashboardRuntimeQuery,
  loadDashboardTablePage,
  loadDashboardWidgetAggregate,
} from '../services/dashboard-runtime-query';
import {
  type DashboardDetailTableColumn,
  type DashboardWidgetAggregateResult,
  barResultFromAggregate,
  chartBindingEmptyMessage,
  collectPageFilters,
  diagnoseChartBinding,
  displayDashboardValue,
  formatPieSharePercent,
  getQueryDataset,
  lineResultFromAggregate,
  metricChangeFromAggregate,
  metricValueFromAggregate,
  pieResultFromAggregate,
  pieTooltipVisible,
  pieValuesAreAllZero,
  progressFromAggregate,
  queryDashboardBarChart,
  queryDashboardDetailTable,
  queryDashboardLineChart,
  queryDashboardMetricCard,
  queryDashboardPieChart,
  queryDashboardProgress,
  queryDashboardRanking,
  rankingFromAggregate,
  resolveUnboundPreviewQuery,
} from '../services/dashboard-query-engine';
import DashboardFilterControl from './filter-control.vue';

defineOptions({ name: 'DashboardWidgetView' });

const props = withDefaults(
  defineProps<{
    widget: DashboardWidget;
    pageWidgets?: DashboardWidget[];
    filterRuntime?: DashboardFilterState;
    selected?: boolean;
    readonly?: boolean;
    systemAppId?: number;
    /** 仪表盘栏目 id；展示态 runtime-query 必填 */
    dashboardColumnId?: number;
    /**
     * design：编辑器/系统设置预览，走表单 instances（含用户表单权限）
     * published：CUBE 展示页，走 dashboard/runtime-query（全员同数）
     */
    dataQueryMode?: 'design' | 'published';
    queryRefreshSec?: number;
    globalSettings?: Partial<GlobalSettings>;
    /** 编辑页和系统设置预览显示配置引导；CUBE 展示页仅显示运行态空状态。 */
    showConfigHints?: boolean;
  }>(),
  {
    pageWidgets: () => [],
    filterRuntime: () => ({}),
    selected: false,
    readonly: false,
    systemAppId: 0,
    dashboardColumnId: 0,
    dataQueryMode: 'design',
    queryRefreshSec: 0,
    globalSettings: () => ({}),
    showConfigHints: false,
  },
);

const emit = defineEmits<{
  filterChange: [payload: DashboardFilterChange];
  pieCategoryCount: [payload: { widgetId: string; count: number | null }];
}>();

const chartWidth = ref(0);
const chartHeight = ref(0);

const typeLabel = computed(() => {
  const map: Record<string, string> = {
    text: '文本',
    clock: '时间',
    counter: '计时计数',
    metric: '指标卡',
    bar: '柱状图',
    line: '折线图',
    pie: '饼图 / 环形图',
    ranking: '排行榜',
    table: '明细表',
    progress: '进度图',
    filter: '筛选组件',
  };
  return map[props.widget.widgetType] || props.widget.widgetType;
});

const authStore = useAuthStore();
const companyId = computed(() => {
  const fromStore = Number(authStore.userInfo.companyId);
  if (Number.isFinite(fromStore) && fromStore > 0) return Math.trunc(fromStore);
  return 0;
});
const boundDatasetId = computed(
  () => props.widget.dataSource?.sourceId || props.widget.datasetId || '',
);
const datasetRef = computed(() => parseDashboardDatasetRef(boundDatasetId.value));
/** 表单或数据工厂数据源：行数据都由网关服务端取，走同一套 runtime-query 链路。 */
const isServerBound = computed(() => datasetRef.value !== null);
const isDataFactoryBound = computed(() => datasetRef.value?.sourceType === 'data_factory');
const SERVER_AGGREGATE_WIDGET_TYPES = new Set([
  'bar',
  'line',
  'pie',
  'metric',
  'ranking',
  'progress',
]);
/** 表单与数据工厂图表都走后端聚合，不再拉原始行在浏览器里 group by。 */
const useServerAggregate = computed(
  () => isServerBound.value && SERVER_AGGREGATE_WIDGET_TYPES.has(props.widget.widgetType),
);
const useTablePaging = computed(
  () =>
    props.widget.widgetType === 'table' &&
    isServerBound.value &&
    Math.trunc(props.systemAppId ?? 0) > 0 &&
    Math.trunc(props.dashboardColumnId ?? 0) > 0,
);
/** 未选数据源时不灌演示数据，展示空态。 */
const isDatasetUnbound = computed(() => !boundDatasetId.value);
const previewQuery = computed(() => resolveUnboundPreviewQuery(props.widget));
const formQueryTick = ref(0);
const formQueryLoading = ref(false);
const formQueryError = ref('');
const aggregateResult = ref<DashboardWidgetAggregateResult | null>(null);
/** 饼图合并前的分类数。null 表示尚未成功查到，不能当成 0。只在编辑器里上报，不写入配置。 */
const pieSourceCategoryCount = ref<number | null>(null);
const aggregateError = ref('');
/** 过滤刷新失败时保留原结果，只额外提示，不把画面换成空态。 */
const aggregateKeptError = ref('');
const aggregateLoading = ref(false);
const aggregateSeq = ref(0);
/** 最近一次成功聚合所对应的指标、维度和排序。新请求返回前继续用它绘制。 */
const aggregateView = ref<AggregateChartView | null>(null);
let aggregateInflight: Promise<void> | null = null;
let componentFilterTimer: ReturnType<typeof setTimeout> | null = null;
let componentFilterNeedsReload = false;
const queryRuntimeKey = computed(() => {
  if (!isServerBound.value) return boundDatasetId.value;
  return formQueryRuntimeKey(companyId.value, props.systemAppId ?? 0, boundDatasetId.value);
});
const datasetId = computed(() =>
  isDatasetUnbound.value ? previewQuery.value.datasetId : queryRuntimeKey.value,
);
const binding = computed(() => props.widget.dataBinding ?? null);
const dimensions = computed(() =>
  isDatasetUnbound.value ? previewQuery.value.dimensions : (binding.value?.dimensions ?? []),
);
const metrics = computed<DashboardMetricRef[]>(() => {
  const raw = isDatasetUnbound.value ? previewQuery.value.metrics : (binding.value?.metrics ?? []);
  if (props.widget.widgetType === 'progress') return raw;
  const [next] = reconcileComparisonMetricGroups([raw]);
  return next;
});
const chartDisplayMetrics = computed(() =>
  resolveChartDisplayMetrics({
    useServerAggregate: useServerAggregate.value,
    view: aggregateView.value?.metrics ?? null,
    live: metrics.value,
  }),
);
const hasTableDisplayFields = computed(() => dimensions.value.length + metrics.value.length > 0);
const pageFilters = computed<DashboardFilterCond[]>(() =>
  collectPageFilters({
    widgets: props.pageWidgets,
    target: props.widget,
    runtime: props.filterRuntime,
    resolveDatasetId: toRuntimeDatasetId,
  }),
);

const componentFilterScope = computed(() =>
  JSON.stringify([
    props.widget.widgetId,
    props.widget.widgetType,
    boundDatasetId.value,
    props.systemAppId,
    props.dashboardColumnId,
    props.dataQueryMode,
  ]),
);
const componentFilterSignature = computed(() =>
  JSON.stringify(readComponentFilterGroup(props.widget)),
);
const appliedComponentFilterGroup = ref(readComponentFilterGroup(props.widget));
const appliedComponentFilterScope = ref(componentFilterScope.value);

function clearComponentFilterTimer(): void {
  if (componentFilterTimer) clearTimeout(componentFilterTimer);
  componentFilterTimer = null;
}

function queryWidgetWithAppliedFilters(): DashboardWidget | undefined {
  if (props.dataQueryMode === 'published') return undefined;
  const group =
    appliedComponentFilterScope.value === componentFilterScope.value
      ? appliedComponentFilterGroup.value
      : readComponentFilterGroup(props.widget);
  return {
    ...props.widget,
    dataBinding: {
      dimensions: binding.value?.dimensions ?? [],
      metrics: binding.value?.metrics ?? [],
      ...binding.value,
      ...group,
    },
  };
}

function applyComponentFilterGroup(group: DashboardComponentFilterGroup): void {
  clearComponentFilterTimer();
  const changed = JSON.stringify(appliedComponentFilterGroup.value) !== JSON.stringify(group);
  appliedComponentFilterGroup.value = group;
  appliedComponentFilterScope.value = componentFilterScope.value;
  if (changed || componentFilterNeedsReload) {
    if (props.widget.widgetType === 'table') loadTablePage(true, false, true).catch(() => {});
    else if (useServerAggregate.value) reloadAggregate(false, true).catch(() => {});
  }
  componentFilterNeedsReload = false;
}

async function reloadFormQuery(force = false, silent = false): Promise<void> {
  // 表单/数据工厂图表改走 aggregate，不再拉原始行。
  if (useServerAggregate.value) {
    formQueryLoading.value = false;
    formQueryError.value = '';
    return;
  }
  const systemAppId = Math.trunc(props.systemAppId ?? 0);
  const sourceId = boundDatasetId.value;
  const dashboardColumnId = Math.trunc(props.dashboardColumnId ?? 0);
  if (!silent) formQueryError.value = '';
  if (!parseDashboardDatasetRef(sourceId) || systemAppId <= 0 || companyId.value <= 0) {
    formQueryLoading.value = false;
    return;
  }
  const previousData = JSON.stringify(getQueryDataset(queryRuntimeKey.value));
  if (!silent) formQueryLoading.value = true;
  try {
    if (dashboardColumnId <= 0) {
      throw new Error('缺少仪表盘栏目信息');
    }
    if (props.dataQueryMode === 'published') {
      await loadDashboardRuntimeQuery({
        companyId: companyId.value,
        systemAppId,
        dashboardColumnId,
        force,
      });
    } else {
      await loadFormQueryDataset({
        companyId: companyId.value,
        systemAppId,
        datasetId: sourceId,
        dashboardColumnId,
        force,
      });
    }
    formQueryError.value = '';
    // 后台查询结果一致时不增加刷新版本，避免无变化的组件重新计算。
    if (!silent || previousData !== JSON.stringify(getQueryDataset(queryRuntimeKey.value))) {
      formQueryTick.value += 1;
    }
  } catch (error) {
    const fallback = isDataFactoryBound.value ? '加载数据流输出数据失败' : '加载表单数据失败';
    if (!silent) formQueryError.value = error instanceof Error ? error.message : fallback;
  } finally {
    if (!silent) formQueryLoading.value = false;
  }
}

watch(
  () =>
    [
      companyId.value,
      Math.trunc(props.systemAppId ?? 0),
      boundDatasetId.value,
      props.dataQueryMode,
      Math.trunc(props.dashboardColumnId ?? 0),
    ] as const,
  () => {
    reloadFormQuery(false).catch(() => {});
  },
  { immediate: true },
);

const pollMs = computed(() => {
  const sec = Number(props.queryRefreshSec);
  if (!Number.isFinite(sec) || sec <= 0) return 0;
  return Math.max(5, Math.trunc(sec)) * 1000;
});

let pollTimer: ReturnType<typeof setInterval> | null = null;

watch(
  () => [isServerBound.value, pollMs.value, useServerAggregate.value] as const,
  ([serverBound, ms, formAggregate]) => {
    if (pollTimer) {
      clearInterval(pollTimer);
      pollTimer = null;
    }
    if (!serverBound || ms <= 0) return;
    pollTimer = setInterval(() => {
      // jdy2-audit: Z-133 hidden —— 页面在后台时不打接口（挂着不看的标签页原来会一直轮询）
      if (typeof document !== 'undefined' && document.visibilityState === 'hidden') return;
      if (formAggregate) {
        // 上一轮聚合还在途时跳过本次定时刷新，避免慢请求被后续轮询持续作废。
        if (aggregateInflight) return;
        reloadAggregate(true).catch(() => {});
        return;
      }
      // 明细表直接查询显示窗口，避免通过数据集版本间接清空表格。
      if (useTablePaging.value) {
        loadTablePage(true, true).catch(() => {});
        return;
      }
      reloadFormQuery(true, true).catch(() => {});
    }, ms);
  },
  { immediate: true },
);

onUnmounted(() => {
  if (pollTimer) clearInterval(pollTimer);
});

const sortOrder = computed<'asc' | 'desc'>(() =>
  props.widget.style?.sortOrder === 'asc' ? 'asc' : 'desc',
);
/** 限制数量开关：默认关闭=展示全部；开启后才按 topN / limit 截断。 */
const limitEnabled = computed(() => props.widget.style?.limitEnabled === true);
const topN = computed(() => {
  if (!limitEnabled.value) return 0;
  const n = Number(props.widget.style?.topN);
  return Number.isFinite(n) && n > 0 ? Math.trunc(n) : 10;
});
const targetValue = computed(() => {
  const n = Number(props.widget.style?.targetValue);
  return Number.isFinite(n) ? n : undefined;
});

function themeStyleValue(key: string): string | undefined {
  const preset = resolveBuiltInThemePreset(props.globalSettings?.themePreset);
  if (!preset) return undefined;
  const widgetBg = preset.widgetBackground;
  const solidCard = Boolean(widgetBg && widgetBg !== 'transparent');
  if (key === 'plotBackground') return solidCard ? widgetBg : 'transparent';
  if (key === 'fillMode') return solidCard ? 'color' : 'transparent';
  if (key === 'fillColor' && solidCard) return widgetBg;
  if (key === 'background') {
    if (props.widget.widgetType === 'text' || props.widget.widgetType === 'clock' || !solidCard) {
      return 'transparent';
    }
    return widgetBg;
  }
  if (key === 'color') return preset.widgetFontColor;
  if (key === 'pieLabelLineColor') return preset.pieLabelLineColor;
  if (key === 'trackColor') return preset.trackColor;
  if (key === 'colorScheme') {
    const schemeByWidget = preset.colorSchemeByWidget as Record<string, string>;
    return schemeByWidget[props.widget.widgetType] || 'platform';
  }
  return undefined;
}

function styleString(key: string, fallback: string): string {
  const themedValue = themeStyleValue(key);
  if (themedValue !== undefined) return themedValue;
  const value = props.widget.style?.[key];
  if (key === 'color' && props.widget.style?.colorMode === 'theme') {
    return props.globalSettings?.widgetFontColor || fallback;
  }
  if (
    key === 'color' &&
    props.widget.style?.colorMode === 'custom' &&
    value === props.widget.style?.borderColor
  ) {
    return props.globalSettings?.widgetFontColor || fallback;
  }
  return typeof value === 'string' && value ? value : fallback;
}

function styleColor(key: 'fontColor' | 'borderColor', fallback: string): string {
  const preset = resolveBuiltInThemePreset(props.globalSettings?.themePreset);
  if (preset) {
    return key === 'fontColor' ? preset.widgetFontColor : preset.widgetBorderColor;
  }
  const value = props.widget.style?.[key];
  const mode = props.widget.style?.[`${key}Mode`];
  if (typeof value === 'string' && value && mode === 'custom') {
    return value;
  }
  const globalKey = key === 'fontColor' ? 'widgetFontColor' : 'widgetBorderColor';
  const globalValue = props.globalSettings?.[globalKey];
  return typeof globalValue === 'string' && globalValue ? globalValue : fallback;
}

const widgetFontColor = computed(() => styleColor('fontColor', '#303847'));
const widgetMutedColor = computed(() => {
  const preset = resolveBuiltInThemePreset(props.globalSettings?.themePreset);
  return preset?.mutedFontColor || widgetFontColor.value;
});
const widgetAxisColor = computed(() => {
  const preset = resolveBuiltInThemePreset(props.globalSettings?.themePreset);
  return preset?.axisColor || widgetFontColor.value;
});
const widgetGridLineColor = computed(() => {
  const preset = resolveBuiltInThemePreset(props.globalSettings?.themePreset);
  if (preset?.gridLineColor) return preset.gridLineColor;
  return '#e8edf5';
});
const widgetShadowCss = computed(() => {
  const shadow = resolveDashboardThemeSurface(props.globalSettings).widgetShadow;
  if (shadow === 'none') return 'none';
  if (shadow === 'strong') {
    return '0 16px 40px rgb(15 23 42 / 20%), 0 4px 12px rgb(15 23 42 / 10%)';
  }
  return '0 8px 24px rgb(15 23 42 / 12%), 0 2px 6px rgb(15 23 42 / 6%)';
});
const widgetBorderWidth = computed(() => {
  const presetWidth = resolveDashboardThemeSurface(props.globalSettings).borderWidth;
  if (Number.isFinite(presetWidth) && presetWidth > 0) return presetWidth;
  const custom = Number(props.widget.style?.borderWidth);
  return Number.isFinite(custom) && custom > 0 ? custom : 1;
});
const widgetBorderColor = computed(() => styleColor('borderColor', '#dde4ef'));
const componentBorderVisible = computed(() => {
  const themed = themeShowsWidgetBorder(props.globalSettings?.themePreset, props.widget.widgetType);
  if (themed !== undefined) return themed;
  return styleBoolean('showBorder', true);
});

function styleNumber(key: string, fallback: number): number {
  const value = Number(props.widget.style?.[key]);
  return Number.isFinite(value) ? value : fallback;
}

function styleBoolean(key: string, fallback: boolean): boolean {
  const value = props.widget.style?.[key];
  return typeof value === 'boolean' ? value : fallback;
}

const textViewStyle = computed(() => {
  const background = styleString('background', 'transparent');
  const themeSurface = resolveDashboardThemeSurface(props.globalSettings);
  const customRadius = Number(props.widget.style?.borderRadius);
  let radius = props.globalSettings?.widgetRadius ?? 8;
  if (themeSurface.preset) {
    radius = themeSurface.widgetRadius;
  } else if (Number.isFinite(customRadius)) {
    radius = customRadius;
  }
  const align = styleString('align', 'center') as 'left' | 'center' | 'right';
  let justifyContent: 'flex-start' | 'center' | 'flex-end' = 'center';
  if (align === 'left') justifyContent = 'flex-start';
  if (align === 'right') justifyContent = 'flex-end';
  return {
    display: 'flex',
    alignItems: 'center',
    justifyContent,
    boxSizing: 'border-box' as const,
    width: '100%',
    height: '100%',
    fontSize: `${styleNumber('fontSize', props.widget.widgetType === 'clock' ? 22 : 15)}px`,
    fontWeight: styleString('fontWeight', props.widget.widgetType === 'clock' ? '700' : '400'),
    color: styleString('color', widgetFontColor.value),
    textAlign: align,
    padding: `${styleNumber('padding', props.widget.widgetType === 'clock' ? 8 : 30)}px`,
    borderRadius: `${radius}px`,
    background: background === 'transparent' ? 'transparent' : background,
    border: 'none',
  };
});

/** 仅组件内跳动，禁止写入 schema；固定按 UTC+8 换算显示 */
const clockNow = ref(Date.now());
let clockTimer: ReturnType<typeof setInterval> | undefined;
let clockAlignTimer: ReturnType<typeof setTimeout> | undefined;

function pad2(value: number): string {
  return String(value).padStart(2, '0');
}

/** 读取 UTC+8 日历分量（中国无夏令时，不跟浏览器本地时区走）。 */
function readBeijingParts(timestamp: number): {
  year: number;
  month: number;
  day: number;
  hour: number;
  minute: number;
  second: number;
  weekday: number;
} {
  const beijing = new Date(timestamp + 8 * 60 * 60 * 1000);
  return {
    year: beijing.getUTCFullYear(),
    month: beijing.getUTCMonth() + 1,
    day: beijing.getUTCDate(),
    hour: beijing.getUTCHours(),
    minute: beijing.getUTCMinutes(),
    second: beijing.getUTCSeconds(),
    weekday: beijing.getUTCDay(),
  };
}

function formatClockDisplay(timestamp: number): string {
  const { year, month, day, hour, minute, second, weekday } = readBeijingParts(timestamp);
  const format = styleString('clockFormat', 'datetime');
  const hour12 = styleBoolean('hour12', false);
  const showSeconds = styleBoolean('showSeconds', true);
  const weekdays = ['日', '一', '二', '三', '四', '五', '六'];

  let hours = hour;
  let period = '';
  if (hour12) {
    period = hours >= 12 ? ' 下午' : ' 上午';
    hours = hours % 12 || 12;
  }
  const hourText = pad2(hours);
  const minutes = pad2(minute);
  const seconds = pad2(second);
  const timeText = showSeconds
    ? `${hourText}:${minutes}:${seconds}${period}`
    : `${hourText}:${minutes}${period}`;
  const weekdayText = `星期${weekdays[weekday]}`;
  const y = String(year);
  const m = pad2(month);
  const d = pad2(day);
  const dashDate = `${y}-${m}-${d}`;
  const slashDate = `${y}/${m}/${d}`;
  const cnDate = `${y}年${m}月${d}日`;
  const cnMd = `${m}月${d}日`;

  switch (format) {
    case 'time':
      return timeText;
    case 'date':
      return dashDate;
    case 'slash_date':
      return slashDate;
    case 'cn_date':
      return cnDate;
    case 'slash_datetime':
      return `${slashDate} ${timeText}`;
    case 'slash_full':
      return `${slashDate} ${weekdayText} ${timeText}`;
    case 'cn_datetime':
      return `${cnDate} ${timeText}`;
    case 'cn_full':
      return `${cnDate} ${weekdayText} ${timeText}`;
    case 'cn_md_time':
      return `${cnMd} ${timeText}`;
    case 'cn_md_full':
      return `${cnMd} ${weekdayText} ${timeText}`;
    case 'full':
      return `${dashDate} ${weekdayText} ${timeText}`;
    case 'datetime':
    default:
      return `${dashDate} ${timeText}`;
  }
}

const clockDisplayText = computed(() => formatClockDisplay(clockNow.value));

onMounted(() => {
  if (props.widget.widgetType !== 'clock') return;
  const tick = () => {
    clockNow.value = Date.now();
  };
  tick();
  // 对齐到下一整秒，减少显示跳动误差
  const delay = 1000 - (Date.now() % 1000);
  clockAlignTimer = setTimeout(() => {
    tick();
    clockTimer = setInterval(tick, 1000);
  }, delay);
});

onUnmounted(() => {
  if (clockAlignTimer) clearTimeout(clockAlignTimer);
  if (clockTimer) clearInterval(clockTimer);
  clockAlignTimer = undefined;
  clockTimer = undefined;
});

/** 计时计数：仅本地 now 触发重算，禁止写入 schema */
const counterNow = ref(Date.now());
let counterTimer: ReturnType<typeof setInterval> | undefined;
let counterAlignTimer: ReturnType<typeof setTimeout> | undefined;

const counterConfig = computed(() => readCounterConfig(props.widget.style));
const counterResult = computed(() => computeCounter(counterConfig.value, counterNow.value));

const counterViewStyle = computed(() => {
  const align = styleString('align', 'center') as 'left' | 'center' | 'right';
  const alignItemsMap = {
    left: 'flex-start',
    center: 'center',
    right: 'flex-end',
  } as const;
  return {
    display: 'flex',
    flexDirection: 'column' as const,
    alignItems: alignItemsMap[align],
    justifyContent: 'center',
    boxSizing: 'border-box' as const,
    width: '100%',
    height: '100%',
    gap: '6px',
    padding: '16px',
    background: 'transparent',
    color: styleString('color', widgetFontColor.value),
    textAlign: align,
  };
});

const counterPrimaryStyle = computed(() => ({
  margin: 0,
  fontSize: `${styleNumber('fontSize', 28)}px`,
  fontWeight: styleString('fontWeight', '700'),
  lineHeight: 1.15,
  color: styleString('color', widgetFontColor.value),
  wordBreak: 'break-word' as const,
}));

const counterMutedStyle = computed(() => ({
  margin: 0,
  fontSize: '12px',
  lineHeight: 1.4,
  color: widgetMutedColor.value,
}));

function clearCounterTimers(): void {
  if (counterAlignTimer) clearTimeout(counterAlignTimer);
  if (counterTimer) clearInterval(counterTimer);
  counterAlignTimer = undefined;
  counterTimer = undefined;
}

function startCounterTimers(): void {
  clearCounterTimers();
  if (props.widget.widgetType !== 'counter') return;
  const tick = () => {
    counterNow.value = Date.now();
  };
  tick();
  const refreshMs = counterResult.value.refreshMs;
  if (!refreshMs || refreshMs <= 0) return;
  const delay = refreshMs === 1000 ? 1000 - (Date.now() % 1000) : 0;
  counterAlignTimer = setTimeout(() => {
    tick();
    counterTimer = setInterval(tick, refreshMs);
  }, delay);
}

function onCounterVisibility(): void {
  if (document.visibilityState === 'visible' && props.widget.widgetType === 'counter') {
    startCounterTimers();
  }
}

watch(
  () =>
    [
      props.widget.widgetType,
      props.widget.style?.counterStartPending,
      props.widget.style?.counterStartMode,
      props.widget.style?.counterStartAt,
      props.widget.style?.counterMode,
      props.widget.style?.counterStepPeriod,
      props.widget.style?.counterDisplayFormat,
    ] as const,
  ([type]) => {
    if (type === 'counter') startCounterTimers();
    else clearCounterTimers();
  },
  { immediate: true },
);

onMounted(() => {
  document.addEventListener('visibilitychange', onCounterVisibility);
});

onUnmounted(() => {
  document.removeEventListener('visibilitychange', onCounterVisibility);
  clearCounterTimers();
});

const metricCardStyle = computed(() => {
  if (props.widget.widgetType !== 'metric' && props.widget.widgetType !== 'counter') return {};
  const fillMode = styleString('fillMode', 'transparent');
  const fillColor = styleString('fillColor', '#ffffff');
  return {
    background: fillMode === 'color' ? fillColor : 'transparent',
    borderColor: widgetBorderColor.value,
    '--dashboard-widget-title-color': widgetFontColor.value,
    '--dashboard-widget-type-color': widgetMutedColor.value,
  };
});

const metricPrefix = computed(() => styleString('prefix', ''));
const metricSuffix = computed(() => styleString('suffix', ''));

const showLegend = computed(() => styleBoolean('showLegend', true));
const showDataLabel = computed(() =>
  styleBoolean('showDataLabel', props.widget.widgetType === 'pie'),
);
const legendPosition = computed(() => styleString('legendPosition', 'bottom'));
const showAxis = computed(() => styleBoolean('showAxis', true));
const showGrid = computed(() => styleBoolean('showGrid', true));
const chartDecimal = computed(() => styleString('decimalPlaces', 'auto'));
const valueUnit = computed(() => styleString('valueUnit', 'auto'));
const customUnit = computed(() => styleString('customUnit', ''));
const chartFontColor = computed(() => styleColor('fontColor', '#303847'));
const colorScheme = computed(() => styleString('colorScheme', 'platform'));
const barDirection = computed(() => styleString('barDirection', 'vertical'));
const barMode = computed(() => styleString('barMode', 'normal'));
const pieType = computed(() => styleString('pieType', 'pie'));
const pieLabelLayout = computed(() => {
  const value = props.widget.style?.pieLabelLayout;
  if (value === 'outer' || value === 'inside' || value === 'legend') return value;
  return showDataLabel.value ? 'outer' : 'legend';
});
const pieLabelLineColor = computed(() => styleString('pieLabelLineColor', '#000000'));
const pieLabelContent = computed(() => styleString('pieLabelContent', 'value'));
const pieLegendContent = computed(() => styleString('pieLegendContent', 'name'));
const pieCenterContent = computed(() => styleString('pieCenterContent', 'none'));
const mergeOthers = computed(
  () => props.widget.widgetType === 'pie' || styleBoolean('mergeOthers', false),
);
const linePoint = computed(() => styleBoolean('linePoint', true));
const lineArea = computed(() => styleBoolean('lineArea', false));
const lineSmooth = computed(() => styleBoolean('lineSmooth', true));
const lineWidth = computed(() => styleNumber('lineWidth', 2));
const xLabelOrientation = computed(() => styleString('xLabelOrientation', 'horizontal'));
const forceAllLabels = computed(() => styleBoolean('forceAllLabels', false));
const xAxisAbbr = computed(() => styleBoolean('xAxisAbbr', false));
const xAxisTitle = computed(() => styleString('xAxisTitle', ''));
const yAxisTitle = computed(() => styleString('yAxisTitle', ''));
const yAxisMax = computed(() => styleString('yAxisMax', ''));
const yAxisMin = computed(() => styleString('yAxisMin', ''));

const rankingStyle = computed(() => styleString('rankStyle', 'podium'));
const rankingShowValue = computed(() => styleBoolean('showValue', true));
const rankingShowDivider = computed(() => styleBoolean('showDivider', true));
const rankingRowHeight = computed(() => styleNumber('rowHeight', 34));
const rankingCalculation = computed(() =>
  normalizeMetricCalculation(
    chartDisplayMetrics.value[0]?.calculation || chartDisplayMetrics.value[0]?.advancedCalculation,
  ),
);
const rankingSortBy = computed(() =>
  styleString('rankingSortBy', 'value') === 'change' ? 'change' : 'value',
);
const tableShowHeader = computed(() => styleBoolean('showHeader', true));
const tableShowIndex = computed(() => styleBoolean('showIndex', false));
const tableShowBorder = computed(() => styleBoolean('tableBorderVisible', true));
const tableZebra = computed(() => styleBoolean('zebra', true));
const tableRowHeight = computed(() => styleNumber('rowHeight', 32));
const tableTextOverflow = computed(() => styleString('textOverflow', 'ellipsis'));
const tableAlign = computed(() => {
  const value = styleString('align', 'left');
  if (value === 'center' || value === 'right') return value;
  return 'left';
});
const tableShowSummary = computed(() => styleBoolean('showSummary', true));
/** 明细表显示前 N 条（主表窗口），与排序字段无关。 */
const tableRowLimit = computed(() => coerceTableRowLimit(props.widget.style?.tableRowLimit));
const tableFreezeFirst = computed(() => styleBoolean('freezeFirst', true));
const tableAutoScroll = computed(() => styleBoolean('autoScroll', false));
/** 自动滚动强制省略，避免变高打乱固定行高虚拟列表。 */
const tableTextOverflowEffective = computed(() =>
  tableAutoScroll.value ? 'ellipsis' : tableTextOverflow.value,
);
const tableAutoScrollSpeed = computed(() => {
  const value = styleString('autoScrollSpeed', 'normal');
  return value === 'slow' || value === 'fast' ? value : 'normal';
});
const tableAutoScrollPxPerSecond = computed(() => {
  const speeds = { slow: 18, normal: 36, fast: 72 } as const;
  return speeds[tableAutoScrollSpeed.value];
});
const tableColumnWidth = computed(() =>
  styleString('columnWidth', 'fit') === 'normal' ? 'normal' : 'fit',
);
const tableFreezeActive = computed(
  () => tableColumnWidth.value === 'normal' && tableFreezeFirst.value,
);
function isDarkHexColor(value: string): boolean {
  const matched = value.match(/^#([0-9a-f]{6})$/i);
  if (!matched) return false;
  const red = Number.parseInt(matched[1].slice(0, 2), 16);
  const green = Number.parseInt(matched[1].slice(2, 4), 16);
  const blue = Number.parseInt(matched[1].slice(4, 6), 16);
  return (red * 299 + green * 587 + blue * 114) / 1000 < 145;
}

/** 从纯色 / 渐变里取第一个 #rrggbb，供深浅判断与斑马纹混色。 */
function extractHexColor(value: string): string | undefined {
  const matched = value.match(/#([0-9a-f]{6})\b/i);
  return matched ? `#${matched[1]}` : undefined;
}

/**
 * 判断表体底是否偏深。
 * 渐变画布（如夜幕紫蓝）不是纯 hex，旧逻辑会误判成浅色，斑马纹落到近白。
 */
function isDarkTableSurface(background: string, fontHint?: string): boolean {
  const surfaceHex = extractHexColor(background);
  if (surfaceHex) return isDarkHexColor(surfaceHex);
  const fontHex = fontHint ? extractHexColor(fontHint) : undefined;
  // 无可用底色时用字色反推：浅色字 ≈ 深色底
  if (fontHex) return !isDarkHexColor(fontHex);
  return false;
}

/** 实色斑马纹，避免冻结列左右滚动时半透明底透视 */
function mixHexToward(hex: string, toward: 'white' | 'black', amount: number): string {
  const matched = hex.match(/^#([0-9a-f]{6})$/i);
  if (!matched) return toward === 'white' ? '#242424' : '#f3f5f9';
  const target = toward === 'white' ? 255 : 0;
  const parts = [0, 2, 4].map((offset) => {
    const channel = Number.parseInt(matched[1].slice(offset, offset + 2), 16);
    return Math.round(channel + (target - channel) * amount)
      .toString(16)
      .padStart(2, '0');
  });
  return `#${parts.join('')}`;
}

function tableTextColorForBackground(background: string): string {
  return isDarkTableSurface(background) ? '#f8fafc' : '#303847';
}

const tableCardBackground = computed(() => {
  const value = styleString('plotBackground', 'transparent');
  // 用户选透明：真正透出画布，不要再用画布色填实
  if (!value || value === 'transparent') return 'transparent';
  return value;
});
const tablePlotTransparent = computed(() => tableCardBackground.value === 'transparent');
const canvasSurfaceBackground = computed(() => {
  const surface = resolveDashboardThemeSurface(props.globalSettings);
  if (surface.preset) return surface.canvasBackground;
  const value = props.globalSettings?.canvasBackground;
  return typeof value === 'string' && value && value !== 'transparent'
    ? value
    : 'var(--el-bg-color)';
});

/**
 * 单元格用实色时：渐变不能直接铺到每个 th/td（会一块块重复）。
 * 组件背景为透明时返回 transparent，让画布透出来。
 */
function solidTablePaint(background: string): string {
  if (!background || background === 'transparent') return 'transparent';
  if (/^#[0-9a-f]{6}$/i.test(background)) return background;
  if (/^rgba?\(/i.test(background) || background.startsWith('var(')) return background;
  const hex = extractHexColor(background);
  if (hex) return hex;
  return isDarkTableSurface(background, widgetFontColor.value) ? '#111827' : '#ffffff';
}

/** 横向冻结列遮挡用实色（禁止渐变）；透明底时从表头色/画布取中间色标 */
function solidStickyCellPaint(background: string): string {
  const source =
    !background || background === 'transparent' ? canvasSurfaceBackground.value : background;
  if (/^#[0-9a-f]{6}$/i.test(source)) return source;
  const stops = source.match(/#[0-9a-f]{6}\b/gi);
  if (stops?.length) {
    return stops[Math.floor((stops.length - 1) / 2)] ?? stops[0];
  }
  if (source.startsWith('var(') || /^rgba?\(/i.test(source)) return source;
  return isDarkTableSurface(source, widgetFontColor.value) ? '#111827' : '#ffffff';
}

const tableSurfaceBackground = computed(() => {
  if (tablePlotTransparent.value) return 'transparent';
  return solidTablePaint(tableCardBackground.value);
});

/**
 * 透明底 + 仍要吸顶/吸底：
 * 表体透明透出画布；表头/合计用「与画布相同的背景 + background-attachment:fixed」
 * 视觉上像透视画布，实际不透明，滚动数据不会透出来。
 * 渐变只铺在整行上，格子保持 transparent，避免单格重复渐变。
 * （需去掉卡片常驻 will-change:transform，否则 fixed 会失效）
 */
const tableStickyOcclusionBackground = computed(() => {
  if (tablePlotTransparent.value) return canvasSurfaceBackground.value;
  return tableSurfaceBackground.value;
});
const tableStickyBackgroundAttachment = computed(() =>
  tablePlotTransparent.value && /gradient\(/i.test(canvasSurfaceBackground.value)
    ? 'fixed'
    : 'scroll',
);

const tableFreezeColumnBackground = computed(() => {
  if (tablePlotTransparent.value) return tableStickyOcclusionBackground.value;
  return tableSurfaceBackground.value;
});

const tableFooterBackground = computed(() => tableStickyOcclusionBackground.value);
const tableFooterCellBackground = computed(() => {
  if (tablePlotTransparent.value) return 'transparent';
  return tableSurfaceBackground.value;
});
const tableFontColor = computed(() => {
  const paintHint = tablePlotTransparent.value
    ? canvasSurfaceBackground.value
    : tableSurfaceBackground.value;
  return styleColor('fontColor', tableTextColorForBackground(paintHint));
});
const tableHeaderBackground = computed(() => styleString('headerBackground', '#f8fafc'));
const tableHeaderBackgroundMode = computed(() => {
  if (resolveBuiltInThemePreset(props.globalSettings?.themePreset)) return 'auto';
  const mode = props.widget.style?.headerBackgroundMode;
  if (mode === 'color') return 'color';
  if (mode === 'auto') return 'auto';
  return typeof props.widget.style?.headerBackground === 'string' ? 'color' : 'auto';
});
const tableHeaderSurfaceBackground = computed(() => {
  if (tablePlotTransparent.value) return tableStickyOcclusionBackground.value;
  if (tableHeaderBackgroundMode.value === 'color') {
    const raw = tableHeaderBackground.value;
    if (!raw || raw === 'transparent') return tableSurfaceBackground.value;
    return solidTablePaint(raw);
  }
  return tableSurfaceBackground.value;
});
const tableHeaderCellBackground = computed(() => {
  // 透明底：格子本身不铺色，靠整行 fixed 背景遮挡
  if (tablePlotTransparent.value) return 'transparent';
  if (tableHeaderBackgroundMode.value === 'color') {
    const raw = tableHeaderBackground.value;
    if (!raw || raw === 'transparent') return tableSurfaceBackground.value;
    return solidStickyCellPaint(raw);
  }
  return tableSurfaceBackground.value;
});
const tableBorderColor = computed(() => styleColor('borderColor', '#d9e2ef'));
const tableZebraBackground = computed(() => {
  if (tablePlotTransparent.value) {
    const dark = isDarkTableSurface(canvasSurfaceBackground.value, widgetFontColor.value);
    return dark ? 'rgb(255 255 255 / 8%)' : 'rgb(0 0 0 / 4%)';
  }
  const surface = tableSurfaceBackground.value;
  const surfaceHex = extractHexColor(surface);
  const dark = isDarkTableSurface(surface, widgetFontColor.value);
  if (surfaceHex) {
    return dark ? mixHexToward(surfaceHex, 'white', 0.14) : mixHexToward(surfaceHex, 'black', 0.04);
  }
  return dark ? '#242424' : '#f3f5f9';
});

/** 冻结列斑马纹必须实色，半透明会在横向滚动时透视后面的单元格 */
const tableFreezeZebraBackground = computed(() => {
  const base = tablePlotTransparent.value
    ? solidStickyCellPaint(canvasSurfaceBackground.value)
    : tableSurfaceBackground.value;
  const hex = extractHexColor(base);
  const dark = isDarkTableSurface(base, widgetFontColor.value);
  if (hex) {
    return dark ? mixHexToward(hex, 'white', 0.14) : mixHexToward(hex, 'black', 0.06);
  }
  return dark ? '#242424' : '#f3f5f9';
});

const progressTrackColor = computed(() => styleString('trackColor', '#edf1f7'));
const progressType = computed(() => styleString('progressType', 'bar'));
const progressFontColor = computed(() => styleColor('fontColor', '#303847'));
const progressDecimal = computed(() => styleString('decimalPlaces', 'auto'));
const progressShowPercent = computed(() => styleBoolean('showPercent', true));
const progressShowCurrent = computed(() => styleBoolean('showCurrentValue', true));
const progressShowTarget = computed(() => styleBoolean('showTargetValue', true));
const progressLimit = computed(() => {
  if (!limitEnabled.value) return 0;
  const raw = Number(props.widget.style?.limit);
  return Number.isFinite(raw) && raw > 0 ? Math.max(1, Math.trunc(raw)) : 8;
});

function readChartNumber(value: unknown): number | null {
  if (value === null || value === undefined || value === '') return null;
  const n = Number(value);
  return Number.isFinite(n) ? n : null;
}

/** 「默认」时 precisionValues 为同字段 / 系列的全部取值；缺省只看自身。 */
function formatNumber(
  v: number | null | undefined,
  decimalPlaces = 'auto',
  options: { percent?: boolean; precisionValues?: Iterable<unknown> } = {},
): string {
  if (v === null || v === undefined || !Number.isFinite(v)) return '—';
  const places = resolveDisplayDecimalPlaces(
    decimalPlaces,
    options.precisionValues ?? [v],
    options.percent,
  );
  return formatDisplayDecimal(v, places);
}

/** 坐标轴步长用：手动位数原样返回，百分比默认两位，普通数值保持「默认」。 */
function resolveChartDecimalPlaces(
  decimalPlaces: string,
  calculation?: string,
  unit?: string,
): string {
  return resolveChartAxisDecimalPlaces(decimalPlaces, calculation, unit);
}

type ChartValueFormat = {
  decimalPlaces: string;
  unit: string;
  unitSuffix: string;
  calculation?: string;
  /** 「默认」位数的统计范围：同一字段 / 聚合后的系列 */
  precisionValues?: Iterable<unknown>;
};

function formatChartValue(value: number | null | undefined, options: ChartValueFormat): string {
  return formatDashboardValue(value, options);
}

const chartSort = computed(() => styleString('sort', 'metric_desc'));
/** 0 = 不截断（限制数量关闭）；>0 = 截断到该条数。 */
const chartLimit = computed(() => {
  if (props.widget.widgetType === 'pie') return PIE_MAX_SLICES;
  if (!limitEnabled.value) return 0;
  const raw = Number(props.widget.style?.limit ?? props.widget.style?.topN);
  const fallback = props.widget.widgetType === 'line' ? 8 : 6;
  return Number.isFinite(raw) && raw > 0 ? Math.trunc(raw) : fallback;
});

const aggregateLimit = computed(() => {
  const type = props.widget.widgetType;
  if (type === 'pie' || type === 'metric') return 0;
  if (type === 'ranking') return topN.value;
  if (type === 'progress') return progressLimit.value;
  return chartLimit.value;
});

const aggregateSort = computed(() => {
  const type = props.widget.widgetType;
  if (type === 'bar' || type === 'line') {
    const hasComparison = metrics.value.some((item) => {
      const calc = normalizeMetricCalculation(item.calculation || item.advancedCalculation);
      return calc === 'mom' || calc === 'yoy';
    });
    if (hasComparison) return 'period_asc';
  }
  if (type === 'ranking') {
    const liveMetric = metrics.value[0];
    return resolveRankingAggregateSort({
      calculation: liveMetric?.calculation || liveMetric?.advancedCalculation,
      rankingSortBy: rankingSortBy.value,
      sortOrder: sortOrder.value,
    });
  }
  return chartSort.value === 'default' || !chartSort.value ? 'metric_desc' : chartSort.value;
});

const aggregateSignature = computed(() =>
  JSON.stringify({
    use: useServerAggregate.value,
    mode: props.dataQueryMode,
    widgetId: props.widget.widgetId,
    dashboardColumnId: props.dashboardColumnId,
    systemAppId: props.systemAppId,
    datasetId: boundDatasetId.value,
    dimensions: dimensions.value.map((item) => ({
      fieldId: item.fieldId,
      dateGranularity: item.dateGranularity || '',
      dateFormat: item.dateFormat || '',
    })),
    metrics: metricAggregateQueries(metrics.value),
    rankingSortBy: props.widget.style?.rankingSortBy || 'value',
    progressDisplay: props.widget.style?.progressDisplay || 'completion',
    current: metricAggregateQueries(binding.value?.currentValueField),
    target: metricAggregateQueries(binding.value?.targetValueField),
    sort: aggregateSort.value,
    limit: aggregateLimit.value,
    formQueryTick: formQueryTick.value,
  }),
);

function updateAggregateResult(result: DashboardWidgetAggregateResult): void {
  // 保留相同结果的对象引用，不触发图表、指标卡和排行榜更新。
  if (JSON.stringify(aggregateResult.value) !== JSON.stringify(result)) {
    aggregateResult.value = result;
  }
}

function rememberAggregateFailure(input: {
  seq: number;
  keepPicture: boolean;
  pageFilter: boolean;
  background: boolean;
  message: string;
}): void {
  if (input.seq !== aggregateSeq.value) return;
  if (input.keepPicture) {
    aggregateKeptError.value = input.pageFilter ? `筛选查询失败：${input.message}` : input.message;
    return;
  }
  if (!input.background) {
    aggregateResult.value = null;
    aggregateError.value = input.message;
  }
}

function clearPieCategoryCountForReload(): void {
  if (props.widget.widgetType !== 'pie') return;
  pieSourceCategoryCount.value = resolvePieSourceCategoryCount({
    isPie: true,
    pending: true,
    failed: false,
    labels: null,
  });
}

async function reloadAggregate(
  silent = false,
  filterChange = false,
  pageFilter = false,
): Promise<void> {
  if (!useServerAggregate.value) {
    aggregateResult.value = null;
    aggregateError.value = '';
    aggregateKeptError.value = '';
    aggregateLoading.value = false;
    return;
  }
  clearPieCategoryCountForReload();
  const systemAppId = Math.trunc(props.systemAppId ?? 0);
  const dashboardColumnId = Math.trunc(props.dashboardColumnId ?? 0);
  if (systemAppId <= 0 || dashboardColumnId <= 0 || !props.widget.widgetId.trim()) {
    return;
  }
  if (componentFilterTimer) {
    componentFilterNeedsReload = true;
    return;
  }
  const keepPicture = (filterChange || pageFilter) && aggregateResult.value !== null;
  const background = (silent || keepPicture) && aggregateResult.value !== null;
  if (background && aggregateLoading.value && !filterChange && !pageFilter) return;
  const seq = aggregateSeq.value + 1;
  aggregateSeq.value = seq;
  if (!background) {
    aggregateLoading.value = true;
    aggregateError.value = '';
  }
  await runAggregateRequest({
    seq,
    systemAppId,
    dashboardColumnId,
    keepPicture,
    pageFilter,
    background,
  });
}

function captureAggregateChartView(): AggregateChartView {
  const current = Array.isArray(binding.value?.currentValueField)
    ? binding.value.currentValueField
    : metrics.value.slice(0, 1);
  const target = Array.isArray(binding.value?.targetValueField)
    ? binding.value.targetValueField
    : metrics.value.slice(1, 2);
  const [currentMetrics, targetMetrics] = reconcileComparisonMetricGroups([current, target]);
  return {
    metrics: metrics.value.map((item) => ({ ...item })),
    dimensions: dimensions.value.map((item) => ({ ...item })),
    sortOrder: sortOrder.value,
    rankingSortBy: rankingSortBy.value,
    currentMetrics: currentMetrics.map((item) => ({ ...item })),
    targetMetrics: targetMetrics.map((item) => ({ ...item })),
    limit: aggregateLimit.value,
    showGrowth: styleString('progressDisplay', 'completion') === 'growth',
  };
}

async function runAggregateRequest(input: {
  seq: number;
  systemAppId: number;
  dashboardColumnId: number;
  keepPicture: boolean;
  pageFilter: boolean;
  background: boolean;
}): Promise<void> {
  const task = (async () => {
    const view = captureAggregateChartView();
    try {
      const result = await loadDashboardWidgetAggregate({
        systemAppId: input.systemAppId,
        dashboardColumnId: input.dashboardColumnId,
        widgetId: props.widget.widgetId,
        filters: pageFilters.value,
        sort: aggregateSort.value,
        limit: aggregateLimit.value,
        dataScope: props.globalSettings?.dataScope, // jdy2-xj
        mode: props.dataQueryMode === 'published' ? 'published' : 'design',
        widget: queryWidgetWithAppliedFilters(),
      });
      const accepted = acceptAggregateView(input.seq, aggregateSeq.value, view);
      if (!accepted) return;
      aggregateView.value = accepted;
      updateAggregateResult(result);
      aggregateError.value = '';
      aggregateKeptError.value = result.notice ?? ''; // jdy2-xj
      if (props.widget.widgetType === 'pie') {
        const pie = pieResultFromAggregate(result, accepted.metrics);
        pieSourceCategoryCount.value = resolvePieSourceCategoryCount({
          isPie: true,
          pending: false,
          failed: false,
          labels: pie?.labels ?? null,
        });
      }
    } catch (error) {
      const refused = input.pageFilter && (error as { refused?: boolean })?.refused === true; // jdy2-xj: refused
      if (refused && input.seq === aggregateSeq.value) aggregateKeptError.value = '';
      rememberAggregateFailure({
        seq: input.seq,
        keepPicture: input.keepPicture && !refused,
        pageFilter: input.pageFilter,
        background: input.background && !refused,
        message: error instanceof Error ? error.message : '加载图表数据失败',
      });
    } finally {
      if (input.seq === aggregateSeq.value) {
        aggregateLoading.value = false;
        if (props.widget.widgetType === 'pie' && aggregateError.value) {
          pieSourceCategoryCount.value = resolvePieSourceCategoryCount({
            isPie: true,
            pending: false,
            failed: true,
            labels: null,
          });
        }
      }
    }
  })();
  aggregateInflight = task;
  await task;
  if (aggregateInflight === task) aggregateInflight = null;
}

watch(
  aggregateSignature,
  () => {
    reloadAggregate().catch(() => {});
  },
  { immediate: true },
);

// jdy2-xj: reload on scope
watch(
  () => props.globalSettings?.dataScope,
  () => {
    reloadAggregate().catch(() => {});
  },
);

watch(pageFilters, (next, previous) => {
  if (!previous || JSON.stringify(next) === JSON.stringify(previous)) return;
  reloadAggregate(false, false, true).catch(() => {});
});

const queryInput = computed(() => ({
  datasetId: datasetId.value,
  dimensions: dimensions.value,
  metrics: metrics.value,
  filters: pageFilters.value,
  revision: formQueryTick.value,
}));

const barQueryInput = computed(() => ({
  ...queryInput.value,
  sort: chartSort.value === 'default' || !chartSort.value ? 'metric_desc' : chartSort.value,
  limit: chartLimit.value,
}));

const metricDecimalPlaces = computed(() => styleString('decimalPlaces', 'auto'));
const metricItems = computed(() => {
  if (props.widget.widgetType !== 'metric' || !datasetId.value) return [];
  if (useServerAggregate.value && !aggregateResult.value) return [];
  // 指标卡无维度：各指标独立汇总，互不影响。
  // 无分组时分子=分母；只有有效且非零的汇总结果才展示 100%。
  // 重新查询期间沿用已提交的指标配置，避免把新计算方式套到旧结果上。
  return chartDisplayMetrics.value.slice(0, 3).map((metric, index) => {
    const calculation = normalizeMetricCalculation(
      metric.calculation || metric.advancedCalculation,
    );
    const raw = useServerAggregate.value
      ? metricValueFromAggregate(aggregateResult.value, metric, index)
      : queryDashboardMetricCard({ ...queryInput.value, metrics: [metric] });
    let value = raw;
    if (calculation === 'ratio' && !useServerAggregate.value) {
      value = raw === null || raw === 0 ? null : 100;
    }
    const changePercent = useServerAggregate.value
      ? metricChangeFromAggregate(aggregateResult.value, metric, index)
      : null;
    return {
      fieldName: metric.alias || metric.fieldName,
      value,
      calculation,
      changePercent,
    };
  });
});
const metricFormatOptions = computed(() => ({
  decimalPlaces: metricDecimalPlaces.value,
  unit: valueUnit.value,
  unitSuffix: customUnit.value,
}));

function metricItemText(item: { value: number | null; calculation: string }): string {
  return formatChartValue(item.value, {
    ...metricFormatOptions.value,
    calculation: item.calculation === 'ratio' ? 'ratio' : 'none',
  });
}

/** 同比 / 环比增长率：默认两位，手动位数优先。 */
function metricChangeText(changePercent: number | null | undefined): string {
  if (changePercent === null || changePercent === undefined) return '—';
  const text = formatNumber(Math.abs(changePercent), metricDecimalPlaces.value, { percent: true });
  if (text === '—') return text;
  let arrow = '';
  if (changePercent > 0) arrow = '↑';
  else if (changePercent < 0) arrow = '↓';
  return `${arrow}${text}%`;
}

function metricValueFontSize(text: string): string {
  const base = Math.max(10, Math.min(72, styleNumber('valueSize', 30)));
  const length = text.replace(/\s/g, '').length;
  let size = base;
  if (length > 16) size = Math.max(12, Math.round(base * 0.45));
  else if (length > 12) size = Math.max(14, Math.round(base * 0.62));
  else if (length > 8) size = Math.max(16, Math.round(base * 0.8));
  return `${Math.min(base, size)}px`;
}

const metricViewStyle = computed(() => {
  const fontSize = Math.max(10, Math.min(72, styleNumber('valueSize', 30)));
  const fontColor = styleColor('fontColor', '#202938');
  return {
    color: fontColor,
    background: 'transparent',
    '--metric-value-size': `${fontSize}px`,
    '--metric-label-color': fontColor,
  };
});

const barResult = computed(() => {
  if (props.widget.widgetType !== 'bar' || !datasetId.value) return null;
  if (useServerAggregate.value) {
    return barResultFromAggregate(aggregateResult.value, chartDisplayMetrics.value);
  }
  return queryDashboardBarChart(barQueryInput.value);
});

const barLegendItems = computed(() => {
  const result = barResult.value;
  if (!result) return [];
  // 图例始终对应指标：X 轴=维度，图例=指标
  if (result.series?.length) {
    return result.series.map((series) => series.name);
  }
  const fallback = chartDisplayMetrics.value[0]?.alias || chartDisplayMetrics.value[0]?.fieldName;
  return fallback ? [fallback] : [];
});

const showInlineBarLegend = computed(
  () =>
    props.widget.widgetType === 'bar' &&
    showLegend.value &&
    legendPosition.value === 'bottom' &&
    barLegendItems.value.length > 0,
);

const lineResult = computed(() => {
  if (props.widget.widgetType !== 'line' || !datasetId.value) return null;
  if (useServerAggregate.value) {
    return lineResultFromAggregate(aggregateResult.value, chartDisplayMetrics.value);
  }
  return queryDashboardLineChart({
    ...queryInput.value,
    sort: chartSort.value,
    limit: chartLimit.value,
  });
});

const lineLegendItems = computed(() => {
  if (!lineResult.value) return [];
  return (
    lineResult.value.series?.map((series) => series.name) ?? [
      chartDisplayMetrics.value[0]?.fieldName || '指标',
    ]
  );
});

const showInlineBarRightLegend = computed(
  () =>
    props.widget.widgetType === 'bar' &&
    showLegend.value &&
    legendPosition.value === 'right' &&
    barLegendItems.value.length > 0,
);

const barRightLegendSideWidth = computed(() => estimateLegendSideWidth(barLegendItems.value));

const showInlineLineLegend = computed(
  () =>
    props.widget.widgetType === 'line' &&
    showLegend.value &&
    legendPosition.value === 'right' &&
    lineLegendItems.value.length > 0,
);

const pieResult = computed(() => {
  if (props.widget.widgetType !== 'pie' || !datasetId.value) return null;
  if (useServerAggregate.value) {
    return pieResultFromAggregate(aggregateResult.value, chartDisplayMetrics.value);
  }
  return queryDashboardPieChart({
    ...queryInput.value,
    sort: 'metric_desc',
  });
});

watch(
  pieResult,
  (result) => {
    if (props.widget.widgetType !== 'pie') {
      pieSourceCategoryCount.value = null;
      return;
    }
    if (useServerAggregate.value) return;
    pieSourceCategoryCount.value = resolvePieSourceCategoryCount({
      isPie: true,
      pending: false,
      failed: false,
      labels: result?.labels ?? null,
    });
  },
  { immediate: true },
);

watch(
  () => [props.widget.widgetId, pieSourceCategoryCount.value] as const,
  ([widgetId, count]) => {
    if (!props.showConfigHints) return;
    emit('pieCategoryCount', { widgetId, count });
  },
  { immediate: true },
);

const pieData = computed(() => {
  const result = pieResult.value;
  if (!result) return [];

  return limitPieSlices(
    result.labels.map((label, index) => ({
      label,
      value: Number(result.values[index] ?? 0),
    })),
  );
});

const pieCalculation = computed(() =>
  normalizeMetricCalculation(
    chartDisplayMetrics.value[0]?.calculation || chartDisplayMetrics.value[0]?.advancedCalculation,
  ) === 'ratio'
    ? 'ratio'
    : 'none',
);

/** 扇区值、合计、图例与悬停共用聚合（含「其他」）后的系列精度。 */
const piePrecisionValues = computed(() => pieData.value.map((item) => item.value));

function formatPieValue(value: number): string {
  return formatChartValue(value, {
    decimalPlaces: chartDecimal.value,
    unit: valueUnit.value,
    unitSuffix: customUnit.value,
    calculation: pieCalculation.value,
    precisionValues: piePrecisionValues.value,
  });
}

/** 日期时间维度拆成「日期」「时分」两段，其余文本原样返回。 */
function splitPieLabelSegments(raw: string): string[] {
  const text = String(raw ?? '').trim();
  const matched = text.match(/^(\d{4})[-/年](\d{1,2})[-/月](\d{1,2})日?(?:[ T](\d{1,2}):(\d{2}))?/);
  if (!matched) return [text];
  const date = `${matched[1]}-${matched[2].padStart(2, '0')}-${matched[3].padStart(2, '0')}`;
  return matched[4] ? [date, `${matched[4].padStart(2, '0')}:${matched[5]}`] : [date];
}

/** 单行短文案：日期去掉秒，超长文本截断，避免标签被切成碎片。 */
function compactPieLabel(raw: string, maxChars = 16): string {
  const base = splitPieLabelSegments(raw).join(' ');
  if (base.length <= maxChars) return base;
  return `${base.slice(0, Math.max(1, maxChars - 1))}…`;
}

/** 外侧标签的名称：日期时间按段换行，普通文本保持单行。 */
function pieOuterLabelName(raw: string): string {
  const segments = splitPieLabelSegments(raw);
  return segments.length > 1 ? segments.join('\n') : compactPieLabel(raw, 12);
}

const pieTotal = computed(() =>
  pieData.value.reduce((sum, item) => sum + Math.max(0, item.value), 0),
);

/** 有分类且有效数值全部为 0 时不画彩色扇区。负数沿用原饼图规则。 */
const pieZeroTotal = computed(
  () => pieData.value.length > 0 && pieValuesAreAllZero(pieData.value.map((item) => item.value)),
);

function formatPiePercent(value: number, total: number): string {
  return formatPieSharePercent(value, total, chartDecimal.value);
}

function formatPieSliceLabel(item: { label: string; value: number }, compactName: boolean): string {
  const name = compactName ? compactPieLabel(item.label, 10) : pieOuterLabelName(item.label);
  const value = formatPieValue(item.value);
  const percent = formatPiePercent(item.value, pieTotal.value);
  if (pieLabelContent.value === 'name_value') return `${name}\n${value}`;
  if (pieLabelContent.value === 'name_percent') return `${name}\n${percent}`;
  if (pieLabelContent.value === 'percent') return percent;
  return value;
}

function formatPieLegendText(item: { label: string; value: number }): string {
  const name = compactPieLabel(item.label, 16);
  if (pieZeroTotal.value) return `${name}：${formatPieValue(item.value)}`;
  if (pieLegendContent.value === 'name_value') return `${name} · ${formatPieValue(item.value)}`;
  if (pieLegendContent.value === 'name_percent') {
    return `${name} · ${formatPiePercent(item.value, pieTotal.value)}`;
  }
  return name;
}

const pieBoxWidth = computed(() => chartWidth.value || 560);
const pieBoxHeight = computed(() => chartHeight.value || 300);

const pieBoxCompact = computed(() => pieBoxIsCompact(pieBoxWidth.value, pieBoxHeight.value));
const pieBoxTiny = computed(() => pieBoxIsTiny(pieBoxWidth.value, pieBoxHeight.value));

const pieSliceLabelTexts = computed(() =>
  pieData.value.map((item) => formatPieSliceLabel(item, pieLabelLayout.value === 'inside')),
);

const piePercentTexts = computed(() =>
  pieData.value.map((item) => formatPiePercent(item.value, pieTotal.value)),
);

const pieLegendNames = computed(() => pieData.value.map((item) => item.label));

const pieLegendItems = computed(() => pieData.value.map((item) => formatPieLegendText(item)));

const showInlinePieLegend = computed(
  () =>
    props.widget.widgetType === 'pie' &&
    showLegend.value &&
    legendPosition.value === 'bottom' &&
    pieLegendItems.value.length > 0,
);

const showSidePieLegend = computed(
  () =>
    props.widget.widgetType === 'pie' &&
    showLegend.value &&
    (legendPosition.value === 'left' || legendPosition.value === 'right') &&
    pieLegendItems.value.length > 0,
);

const pieSideLegendItems = computed(() => pieLegendItems.value);

/** 用户选择的布局；侧边图例不应无条件吞掉外侧标签与引导线。 */
const pieLabelLayoutEffective = computed(() =>
  resolvePieLabelLayout({
    layout: pieLabelLayout.value,
    compact: pieBoxCompact.value,
    tiny: pieBoxTiny.value,
  }),
);

const showPieOutsideLabels = computed(
  () => !pieZeroTotal.value && pieLabelLayoutEffective.value === 'outer',
);
const showPieInsideLabels = computed(
  () => !pieZeroTotal.value && pieLabelLayoutEffective.value === 'inside',
);

const pieGeometry = computed(() =>
  resolvePieGeometry({
    width: pieBoxWidth.value,
    height: pieBoxHeight.value,
    outsideLabels: showPieOutsideLabels.value,
    legendTopRoom:
      showLegend.value && legendPosition.value === 'top'
        ? estimateLegendEdgeHeight(pieLegendItems.value) + 8
        : 0,
    donut: pieType.value === 'donut',
  }),
);

const tablePagedColumns = ref<DashboardDetailTableColumn[]>([]);
const tablePagedRows = ref<Record<string, unknown>[]>([]);
const tablePagedSummary = ref<Record<string, number | string | null>>({});
const tablePagedPage = ref(0);
const tablePagedHasMore = ref(false);
const tablePagedTotal = ref(0);
const tablePagedLoading = ref(false);
const tablePagedError = ref('');
/** 数据工厂明细表：最近一次成功物化时间 */
const tablePagedLastUpdate = ref('');
const tablePagedRequestSeq = ref(0);
let tablePagedInflight: Promise<void> | null = null;

watch(
  () => [componentFilterScope.value, componentFilterSignature.value] as const,
  ([scope, signature], [oldScope, oldSignature]) => {
    clearComponentFilterTimer();
    const group = JSON.parse(signature) as DashboardComponentFilterGroup;
    const detailed = widgetUsesDetailedComponentFilters(props.widget.widgetType);
    // 切换组件或数据源仍交给原有首次加载入口，过滤防抖不能跨页面保留。
    if (scope !== oldScope || !detailed) {
      if (props.widget.widgetType === 'table') tablePagedRequestSeq.value += 1;
      else if (SERVER_AGGREGATE_WIDGET_TYPES.has(props.widget.widgetType)) {
        aggregateSeq.value += 1;
        if (scope !== oldScope) aggregateKeptError.value = '';
      }
      appliedComponentFilterGroup.value = group;
      appliedComponentFilterScope.value = scope;
      componentFilterNeedsReload = false;
      return;
    }
    if (props.widget.widgetType === 'table') tablePagedRequestSeq.value += 1;
    else aggregateSeq.value += 1;
    componentFilterNeedsReload ||=
      props.widget.widgetType === 'table'
        ? tablePagedInflight !== null
        : aggregateInflight !== null;
    const previous = JSON.parse(oldSignature) as DashboardComponentFilterGroup;
    if (componentFilterGroupNeedsDebounce(previous, group)) {
      componentFilterTimer = setTimeout(() => applyComponentFilterGroup(group), 400);
    } else applyComponentFilterGroup(group);
  },
  { flush: 'sync' },
);

onUnmounted(() => {
  clearComponentFilterTimer();
  tablePagedRequestSeq.value += 1;
});

type RenderTableColumn = DashboardDetailTableColumn & { children?: DashboardDetailTableColumn[] };

function resolveSubformChildId(
  orderId: string,
  byChildId: Map<string, DashboardDetailTableColumn>,
): DashboardDetailTableColumn | undefined {
  if (byChildId.has(orderId)) return byChildId.get(orderId);
  const shortId = orderId.includes('.') ? orderId.split('.', 2)[1] : '';
  if (shortId && byChildId.has(shortId)) return byChildId.get(shortId);
  for (const [childId, column] of byChildId) {
    if (orderId === childId || orderId.endsWith(`.${childId}`)) return column;
  }
  return undefined;
}

function orderTableColumns(columns: DashboardDetailTableColumn[]): RenderTableColumn[] {
  const style = props.widget.style ?? {};
  const savedOrder = Array.isArray(style.detailFieldOrder)
    ? style.detailFieldOrder.filter((key): key is string => typeof key === 'string')
    : [];
  const childOrders =
    style.subformFieldOrder && typeof style.subformFieldOrder === 'object'
      ? (style.subformFieldOrder as Record<string, unknown>)
      : {};
  const byKey = new Map<string, RenderTableColumn>();
  for (const raw of columns) {
    const column = raw as RenderTableColumn;
    const key = column.fieldType === 'subform' ? `subform:${column.fieldId}` : column.fieldId;
    if (!byKey.has(key))
      byKey.set(key, { ...column, children: column.children ? [...column.children] : undefined });
  }
  const result: RenderTableColumn[] = [];
  const used = new Set<string>();
  const append = (key: string) => {
    const column = byKey.get(key);
    if (!column || used.has(key)) return;
    used.add(key);
    if (column.fieldType === 'subform' && Array.isArray(column.children)) {
      const childOrder = Array.isArray(childOrders[column.fieldId])
        ? (childOrders[column.fieldId] as unknown[]).filter(
            (id): id is string => typeof id === 'string',
          )
        : [];
      const byChildId = new Map(column.children.map((child) => [child.fieldId, child]));
      const children = childOrder
        .map((id) => resolveSubformChildId(id, byChildId))
        .filter(Boolean) as DashboardDetailTableColumn[];
      const usedChildren = new Set(children.map((child) => child.fieldId));
      column.children.forEach((child) => {
        if (!usedChildren.has(child.fieldId)) children.push(child);
      });
      result.push({ ...column, children });
      return;
    }
    result.push(column);
  };
  savedOrder.forEach((key) => append(key));
  // 兼容未写 detailFieldOrder 时，按当前 binding 顺序兜底
  if (savedOrder.length === 0) {
    for (const field of [...dimensions.value, ...metrics.value]) {
      const fieldId = field.fieldId;
      if (!fieldId) continue;
      if (fieldId.includes('.')) {
        append(`subform:${fieldId.split('.', 1)[0]}`);
      } else {
        append(fieldId);
      }
    }
  }
  columns.forEach((column) =>
    append(column.fieldType === 'subform' ? `subform:${column.fieldId}` : column.fieldId),
  );
  return result;
}

/** 仅字段集合/筛选等变化时重新拉数；列顺序变化不触发清空与重请求。 */
const tableDataSignature = computed(() =>
  JSON.stringify({
    mode: props.dataQueryMode,
    widgetId: props.widget.widgetId,
    dashboardColumnId: props.dashboardColumnId,
    systemAppId: props.systemAppId,
    datasetId: datasetId.value,
    dimensions: [...dimensions.value.map((item) => item.fieldId)].sort(),
    metrics: [...metrics.value.map((item) => `${item.fieldId}:${item.aggregation || ''}`)].sort(),
    filters: pageFilters.value,
    sortField: styleString('sortField', ''),
    sortOrder: sortOrder.value,
    /** 取数窗口变化需重新拉数 */
    tableRowLimit: tableRowLimit.value,
    formQueryTick: formQueryTick.value,
  }),
);

const tableOrderSignature = computed(() =>
  JSON.stringify({
    detailFieldOrder: props.widget.style?.detailFieldOrder ?? [],
    subformFieldOrder: props.widget.style?.subformFieldOrder ?? {},
    bindingOrder: [
      ...(props.widget.dataBinding?.dimensions ?? []).map((item) => item.fieldId),
      ...(props.widget.dataBinding?.metrics ?? []).map((item) => item.fieldId),
    ],
  }),
);

function applyTableColumnOrder(): void {
  if (!tablePagedColumns.value.length) return;
  tablePagedColumns.value = orderTableColumns(tablePagedColumns.value);
}

watch(tableOrderSignature, () => {
  applyTableColumnOrder();
});

async function loadTablePage(reset: boolean, silent = false, filterChange = false): Promise<void> {
  if (!useTablePaging.value) return;
  const systemAppId = Math.trunc(props.systemAppId ?? 0);
  const dashboardColumnId = Math.trunc(props.dashboardColumnId ?? 0);
  if (systemAppId <= 0 || dashboardColumnId <= 0) return;
  // 明细表固定窗口：只拉最新 N 条，禁止追加翻页。
  if (!reset) return;
  if (componentFilterTimer) {
    componentFilterNeedsReload = true;
    return;
  }
  if (silent && tablePagedInflight) return;

  const seq = tablePagedRequestSeq.value + 1;
  tablePagedRequestSeq.value = seq;
  const background = (silent || filterChange) && tablePagedPage.value > 0;
  if (filterChange) tablePagedError.value = '';
  if (!background) {
    tablePagedRows.value = [];
    tablePagedColumns.value = [];
    tablePagedSummary.value = {};
    tablePagedPage.value = 0;
    tablePagedHasMore.value = false;
    tablePagedTotal.value = 0;
    tablePagedError.value = '';
    tablePagedLoading.value = true;
  }
  const task = (async () => {
    try {
      const result = await loadDashboardTablePage({
        systemAppId,
        dashboardColumnId,
        widgetId: props.widget.widgetId,
        page: 1,
        // perPage = 显示前 N 条；后端按 created_at/_id 取最新 N 条主表
        perPage: tableRowLimit.value,
        // sortField 仅窗口内展示排序，不参与取数窗口
        sortField: styleString('sortField', ''),
        sortOrder: sortOrder.value,
        filters: pageFilters.value,
        mode: props.dataQueryMode === 'published' ? 'published' : 'design',
        widget: queryWidgetWithAppliedFilters(),
      });
      if (seq !== tablePagedRequestSeq.value) return;
      const columns = orderTableColumns(result.columns);
      if (JSON.stringify(tablePagedColumns.value) !== JSON.stringify(columns)) {
        tablePagedColumns.value = columns;
      }
      if (JSON.stringify(tablePagedSummary.value) !== JSON.stringify(result.summary)) {
        tablePagedSummary.value = result.summary;
      }
      tablePagedPage.value = result.page;
      tablePagedHasMore.value = false;
      tablePagedTotal.value = result.total;
      if (JSON.stringify(tablePagedRows.value) !== JSON.stringify(result.items)) {
        tablePagedRows.value = result.items;
      }
      tablePagedLastUpdate.value = result.lastUpdateTime;
      tablePagedError.value = '';
    } catch (error) {
      if (seq !== tablePagedRequestSeq.value) return;
      if (!background || filterChange) {
        tablePagedError.value = error instanceof Error ? error.message : '加载明细表失败';
        if (!background) {
          tablePagedRows.value = [];
          tablePagedHasMore.value = false;
        }
      }
    } finally {
      if (seq === tablePagedRequestSeq.value) {
        tablePagedLoading.value = false;
      }
    }
  })();
  tablePagedInflight = task;
  await task;
  if (tablePagedInflight === task) tablePagedInflight = null;
}

async function ensurePublishedTableFillsViewport(): Promise<void> {
  // 固定窗口后不再为铺满视口追加分页。
  if (!useTablePaging.value) return;
  await nextTick();
}

watch(
  tableDataSignature,
  () => {
    if (!useTablePaging.value) return;
    loadTablePage(true).catch(() => {});
  },
  { immediate: true },
);

const tableResult = computed(() => {
  if (props.widget.widgetType !== 'table' || !datasetId.value) return null;
  // 依赖顺序签名，确保上下移时立即重算列顺序
  void tableOrderSignature.value;
  if (useTablePaging.value) {
    if (!tablePagedColumns.value.length && !tablePagedLoading.value && !tablePagedError.value) {
      return null;
    }
    return {
      columns: orderTableColumns(tablePagedColumns.value),
      rows: tablePagedRows.value,
    };
  }
  const detail = queryDashboardDetailTable({
    ...queryInput.value,
    // 数据工厂等本地路径：同样按 tableRowLimit 做主表窗口
    limit: tableRowLimit.value,
    sortField: styleString('sortField', ''),
    sortOrder: sortOrder.value,
  });
  if (!detail) return null;
  return {
    columns: orderTableColumns(detail.columns),
    rows: detail.rows,
  };
});

const tableHasEmbeddedSubforms = computed(() =>
  (tableResult.value?.columns ?? []).some(
    (col) => col.fieldType === 'subform' && (col.children?.length ?? 0) > 0,
  ),
);

type TableLeafColumn = DashboardDetailTableColumn & {
  parentId?: string;
  parentName?: string;
};

/** 叶子列：普通字段 + 子表展开后的子字段（用于表体/列宽） */
const tableLeafColumns = computed((): TableLeafColumn[] => {
  const columns = tableResult.value?.columns ?? [];
  const leaves: TableLeafColumn[] = [];
  for (const col of columns) {
    if (col.fieldType === 'subform') {
      const children = col.children ?? [];
      if (!children.length) {
        leaves.push({
          fieldId: `${col.fieldId}.__empty`,
          fieldName: col.fieldName,
          fieldType: 'text',
          parentId: col.fieldId,
          parentName: col.fieldName,
        });
        continue;
      }
      for (const child of children) {
        leaves.push({
          ...child,
          parentId: col.fieldId,
          parentName: col.fieldName,
        });
      }
      continue;
    }
    leaves.push({ ...col });
  }
  return leaves;
});

/** 冻结目标：顶层第一列（非子表子字段） */
const tableFreezeColumnId = computed(() => tableResult.value?.columns[0]?.fieldId ?? '');

function isTableFreezeColumn(fieldId: string): boolean {
  return Boolean(tableFreezeActive.value && fieldId && fieldId === tableFreezeColumnId.value);
}

function isTableFreezeLeaf(leaf: TableLeafColumn): boolean {
  if (!tableFreezeActive.value) return false;
  const freezeId = tableFreezeColumnId.value;
  if (!freezeId) return false;
  // 首列是主字段
  if (!leaf.parentId) return leaf.fieldId === freezeId;
  // 首列是子表：只冻结该子表的第一个子列（等同「首列」）
  if (leaf.parentId !== freezeId) return false;
  const firstChild = tableLeafColumns.value.find((item) => item.parentId === freezeId);
  return Boolean(firstChild && firstChild.fieldId === leaf.fieldId);
}

type TableExpandedBodyRow = {
  key: string;
  masterIndex: number;
  lineIndex: number;
  rowSpan: number;
  isFirstLine: boolean;
  zebra: boolean;
  row: Record<string, unknown>;
};

function subformLineCountForRow(row: Record<string, unknown>): number {
  const columns = tableResult.value?.columns ?? [];
  const subforms = columns.filter((col) => col.fieldType === 'subform');
  if (!subforms.length) return 1;
  return Math.max(
    1,
    ...subforms.map((col) => {
      const lines = readEmbeddedSubformRows(row, col.fieldId);
      return lines.length > 0 ? lines.length : 1;
    }),
  );
}

function formatTableLeafCell(
  row: Record<string, unknown>,
  leaf: TableLeafColumn,
  lineIndex: number,
): string {
  if (!leaf.parentId) {
    return formatTableCell(row[leaf.fieldId], leaf, tableSummaryKey(leaf));
  }
  const lines = readEmbeddedSubformRows(row, leaf.parentId);
  if (!lines.length) {
    return lineIndex === 0 ? '—' : '';
  }
  const line = lines[lineIndex];
  // 多子表行数不一致时，较短子表补空行仍显示占位（与原型一致）
  if (!line) return '—';
  return formatTableCell(line[leaf.fieldId], leaf, tableSummaryKey(leaf));
}

type TableColumnKind = 'date' | 'number' | 'text';

function tableColumnKind(fieldType: string): TableColumnKind {
  if (fieldType === 'date' || fieldType === 'dateRange' || fieldType === 'datetime') return 'date';
  if (fieldType === 'number' || fieldType === 'currency' || fieldType === 'percent')
    return 'number';
  return 'text';
}

function tableColumnWidthPx(fieldType: string, col?: DashboardDetailTableColumn): number {
  if (fieldType === 'subform' || col?.fieldType === 'subform') {
    const children = col?.children ?? [];
    if (!children.length) return 180;
    return Math.max(
      180,
      children.reduce((sum, child) => sum + tableColumnWidthPx(child.fieldType), 0) + 16,
    );
  }
  const kind = tableColumnKind(fieldType);
  if (kind === 'date') return 148;
  if (kind === 'number') return 108;
  return 132;
}

function padDatePart(value: number): string {
  return String(value).padStart(2, '0');
}

function formatTableDate(value: unknown, pattern: string): string {
  const text = String(value);
  const matched = text.match(/^(\d{4})[-/年](\d{1,2})[-/月]?(\d{1,2})?/);
  if (!matched) return text;
  const year = matched[1];
  const month = padDatePart(Number(matched[2]));
  const day = padDatePart(Number(matched[3] || 1));
  const timeMatch = text.match(/(\d{1,2}):(\d{2})(?::(\d{2}))?/);
  const hour = padDatePart(Number(timeMatch?.[1] || 0));
  const minute = padDatePart(Number(timeMatch?.[2] || 0));
  const second = padDatePart(Number(timeMatch?.[3] || 0));
  return pattern
    .replace('YYYY', year)
    .replace('MM', month)
    .replace('DD', day)
    .replace('HH', hour)
    .replace('mm', minute)
    .replace('ss', second)
    .replace('M', String(Number(month)))
    .replace('D', String(Number(day)));
}

const tableSummaryTotals = computed(() => {
  const totals = new Map<string, number>();
  const result = tableResult.value;
  if (!result) return totals;
  const leaves = tableLeafColumns.value;
  if (useTablePaging.value) {
    leaves.forEach((leaf) => {
      if (leaf.fieldId.endsWith('.__empty')) return;
      const key = tableSummaryKey(leaf);
      const raw = tablePagedSummary.value[key] ?? tablePagedSummary.value[leaf.fieldId];
      if (typeof raw === 'number' && Number.isFinite(raw)) totals.set(key, raw);
    });
  } else {
    leaves.forEach((leaf) => {
      if (leaf.fieldId.endsWith('.__empty')) return;
      const sum = sumParseableLeafColumn(result.rows, leaf);
      if (sum !== null) totals.set(tableSummaryKey(leaf), sum);
    });
  }
  return totals;
});

/**
 * 「默认」小数位按列统计：取数窗口内全部行（含子表行）与该列合计，
 * 虚拟滚动、自动滚动时不随可见行变化。
 */
const tableColumnAutoPlaces = computed(() => {
  const placesByKey = new Map<string, number>();
  const rows = tableResult.value?.rows ?? [];
  const totals = tableSummaryTotals.value;
  tableLeafColumns.value.forEach((leaf) => {
    if (!tableCellShowsNumber(leaf)) return;
    const key = tableSummaryKey(leaf);
    const cells = rows.flatMap((row) =>
      leaf.parentId
        ? readEmbeddedSubformRows(row, leaf.parentId).map((line) => line[leaf.fieldId])
        : [row[leaf.fieldId]],
    );
    placesByKey.set(key, resolveAutoDecimalPlaces([...cells, totals.get(key)]));
  });
  return placesByKey;
});

/** 文本默认保留原值，避免编号丢失前导零或精度；显式选择数值格式时才转换。 */
function tableCellShowsNumber(col: DashboardDetailTableColumn): boolean {
  if (col.numberFormat === 'text') return false;
  const kind = tableColumnKind(col.fieldType);
  if (kind === 'date') return false;
  return kind === 'number' || Boolean(col.numberFormat && col.numberFormat !== 'auto');
}

function isTablePercentColumn(col: DashboardDetailTableColumn): boolean {
  return col.numberFormat === 'percent' || col.fieldType === 'percent';
}

function formatTableCell(
  value: unknown,
  col: DashboardDetailTableColumn,
  precisionKey?: string,
): string {
  if (value === null || value === undefined || value === '') return '—';
  if (col.numberFormat === 'text') return displayDashboardValue(value) || '—';
  if (tableColumnKind(col.fieldType) === 'date') {
    return formatTableDate(value, col.dateFormat || 'YYYY-MM-DD');
  }
  if (!tableCellShowsNumber(col)) return displayDashboardValue(value) || '—';
  const numeric = Number(value);
  if (!Number.isFinite(numeric)) return displayDashboardValue(value) || '—';
  const percent = isTablePercentColumn(col);
  const columnPlaces = precisionKey ? tableColumnAutoPlaces.value.get(precisionKey) : undefined;
  const places =
    parseManualDecimalPlaces(chartDecimal.value) !== null || percent
      ? resolveDisplayDecimalPlaces(chartDecimal.value, [], percent)
      : (columnPlaces ?? resolveAutoDecimalPlaces([numeric]));
  const text = formatDisplayDecimal(numeric, places);
  return percent ? `${text}%` : text;
}

function readEmbeddedSubformRows(
  row: Record<string, unknown>,
  containerFieldId: string,
): Record<string, unknown>[] {
  const bag = row.__subforms;
  if (bag && typeof bag === 'object' && !Array.isArray(bag)) {
    const lines = (bag as Record<string, unknown>)[containerFieldId];
    if (Array.isArray(lines)) {
      return lines.filter(
        (item): item is Record<string, unknown> => Boolean(item) && typeof item === 'object',
      );
    }
  }
  const nested = row[containerFieldId];
  if (Array.isArray(nested)) {
    return nested.filter(
      (item): item is Record<string, unknown> => Boolean(item) && typeof item === 'object',
    );
  }
  return [];
}

/** 合计 map 的键：主字段用 fieldId，子表叶子用 parentId.childId。 */
function tableSummaryKey(leaf: { fieldId: string; parentId?: string }): string {
  return leaf.parentId ? `${leaf.parentId}.${leaf.fieldId}` : leaf.fieldId;
}

/** 明细表合计：与指标卡相同，按值识别数字；无任何可解析数字则不展示该列合计。 */
function sumParseableLeafColumn(
  rows: Array<Record<string, unknown>>,
  leaf: TableLeafColumn,
): number | null {
  let sum = 0;
  let hasNumeric = false;
  for (const row of rows) {
    if (!leaf.parentId) {
      const n = parseDashboardNumber(row[leaf.fieldId]);
      if (n === null) continue;
      sum += n;
      hasNumeric = true;
      continue;
    }
    for (const line of readEmbeddedSubformRows(row, leaf.parentId)) {
      const n = parseDashboardNumber(line[leaf.fieldId]);
      if (n === null) continue;
      sum += n;
      hasNumeric = true;
    }
  }
  return hasNumeric ? sum : null;
}

const tableMinWidth = computed(() => {
  if (tableColumnWidth.value === 'fit') return 0;
  const columns = tableLeafColumns.value;
  const indexWidth = tableShowIndex.value ? 42 : 0;
  return indexWidth + columns.reduce((sum, col) => sum + tableColumnWidthPx(col.fieldType, col), 0);
});

const tableSummaryCells = computed(() => {
  const result = tableResult.value;
  if (!result) return [];
  const leaves = tableLeafColumns.value;
  const totals = tableSummaryTotals.value;
  // 「合计」放在尚无数值合计的首个叶子列
  const labelLeaf = leaves.find((leaf) => !totals.has(tableSummaryKey(leaf)));
  return leaves.map((leaf) => {
    const key = tableSummaryKey(leaf);
    if (totals.has(key)) {
      return {
        fieldId: key,
        text: formatTableCell(totals.get(key), leaf, key),
        colspan: 1,
        leaf,
      };
    }
    if (!tableShowIndex.value && labelLeaf && tableSummaryKey(labelLeaf) === key) {
      return { fieldId: key, text: '合计', colspan: 1, leaf };
    }
    return { fieldId: key, text: '', colspan: 1, leaf };
  });
});

const TABLE_AUTO_SCROLL_FRAME_MS = 16;
const TABLE_AUTO_SCROLL_RESUME_MS = 5000;
const TABLE_AUTO_SCROLL_BOTTOM_HOLD_MS = 1000;
const TABLE_VIRTUAL_ROW_THRESHOLD = 80;
const TABLE_VIRTUAL_OVERSCAN = 8;
const TABLE_SCROLL_PAUSE_KEYS = new Set([
  'ArrowUp',
  'ArrowDown',
  'PageUp',
  'PageDown',
  'Home',
  'End',
  ' ',
  'Spacebar',
  'Space',
]);

const tableScrollEl = ref<HTMLElement | null>(null);
const tableScrollTop = ref(0);
const tableViewportHeight = ref(0);
const tableRows = computed(() => tableResult.value?.rows ?? []);
const tableRowCount = computed(() => tableRows.value.length);
const tableColCount = computed(
  () => tableLeafColumns.value.length + (tableShowIndex.value ? 1 : 0),
);
/** 含子表时改用原生双行表头，避免冻结表头那套单行 flex 结构对不齐 */
const tableUseNativeHeader = computed(
  () => tableShowHeader.value && (!tableFreezeActive.value || tableHasEmbeddedSubforms.value),
);
const tableUseFrozenHeader = computed(
  () => tableShowHeader.value && tableFreezeActive.value && !tableHasEmbeddedSubforms.value,
);
const tableUseFrozenFooter = computed(
  () =>
    tableShowSummary.value &&
    Boolean(tableResult.value?.rows.length) &&
    tableFreezeActive.value &&
    !tableHasEmbeddedSubforms.value,
);
const tableVirtualEnabled = computed(
  () =>
    props.widget.widgetType === 'table' &&
    !tableHasEmbeddedSubforms.value &&
    tableTextOverflowEffective.value !== 'wrap' &&
    tableRowCount.value >= TABLE_VIRTUAL_ROW_THRESHOLD,
);
const tableVirtualRange = computed(() => {
  const total = tableRowCount.value;
  if (!tableVirtualEnabled.value || total === 0) {
    return { start: 0, end: total, offsetY: 0, padBottom: 0 };
  }
  const rowH = Math.max(1, tableRowHeight.value);
  const start = Math.max(0, Math.floor(tableScrollTop.value / rowH) - TABLE_VIRTUAL_OVERSCAN);
  const visible =
    Math.ceil(Math.max(tableViewportHeight.value, rowH) / rowH) + TABLE_VIRTUAL_OVERSCAN * 2;
  const end = Math.min(total, start + visible);
  return {
    start,
    end,
    offsetY: start * rowH,
    padBottom: Math.max(0, (total - end) * rowH),
  };
});
const tableVisibleRows = computed(() => {
  const rows = tableRows.value;
  if (!tableVirtualEnabled.value) {
    return rows.map((row, index) => ({ row, index }));
  }
  const { start, end } = tableVirtualRange.value;
  const slice: { row: Record<string, unknown>; index: number }[] = [];
  for (let index = start; index < end; index += 1) {
    const row = rows[index];
    if (row) slice.push({ row, index });
  }
  return slice;
});

const tableExpandedBodyRows = computed((): TableExpandedBodyRow[] => {
  const out: TableExpandedBodyRow[] = [];
  // 斑马纹按展开后的可视行计（与原型 tbody tr:nth-child(even) 一致）
  let visualIndex = 0;
  for (const item of tableVisibleRows.value) {
    const rowSpan = tableHasEmbeddedSubforms.value ? subformLineCountForRow(item.row) : 1;
    for (let lineIndex = 0; lineIndex < rowSpan; lineIndex += 1) {
      out.push({
        key: `${item.index}-${lineIndex}`,
        masterIndex: item.index,
        lineIndex,
        rowSpan,
        isFirstLine: lineIndex === 0,
        zebra: tableZebra.value && visualIndex % 2 === 1,
        row: item.row,
      });
      visualIndex += 1;
    }
  }
  return out;
});

const tableAutoScrollEligible = computed(
  () =>
    props.readonly &&
    props.widget.widgetType === 'table' &&
    tableAutoScroll.value &&
    tableRowCount.value > 0,
);

let tableAutoScrollFrameTimer = 0;
let tableAutoScrollResumeTimer = 0;
let tableAutoScrollBottomHoldTimer = 0;
let tableAutoScrollLastTs = 0;
let tableAutoScrollPosition = 0;
let tableAutoScrollPointerPaused = false;
let tableAutoScrollResizeObserver: ResizeObserver | null = null;
let tableScrollBoundEl: HTMLElement | null = null;

function clearTableAutoScrollTimer(id: number): number {
  if (id) window.clearTimeout(id);
  return 0;
}

function stopTableAutoScrollLoop(): void {
  if (tableAutoScrollFrameTimer) {
    window.clearInterval(tableAutoScrollFrameTimer);
    tableAutoScrollFrameTimer = 0;
  }
  tableAutoScrollLastTs = 0;
}

function clearTableAutoScrollTimers(): void {
  tableAutoScrollResumeTimer = clearTableAutoScrollTimer(tableAutoScrollResumeTimer);
  tableAutoScrollBottomHoldTimer = clearTableAutoScrollTimer(tableAutoScrollBottomHoldTimer);
}

function tableHasVerticalOverflow(el: HTMLElement | null = tableScrollBoundEl): boolean {
  if (!el) return false;
  return el.scrollHeight > el.clientHeight + 1;
}

function syncTableViewportMetrics(): void {
  const el = tableScrollBoundEl ?? tableScrollEl.value;
  if (!el) return;
  tableScrollTop.value = el.scrollTop;
  tableViewportHeight.value = el.clientHeight;
}

function scheduleTableAutoScrollResume(delayMs = TABLE_AUTO_SCROLL_RESUME_MS): void {
  tableAutoScrollResumeTimer = clearTableAutoScrollTimer(tableAutoScrollResumeTimer);
  if (!tableAutoScrollEligible.value) return;
  tableAutoScrollResumeTimer = window.setTimeout(() => {
    tableAutoScrollResumeTimer = 0;
    if (tableAutoScrollPointerPaused) return;
    evaluateTableAutoScroll();
  }, delayMs);
}

function pauseTableAutoScrollFromUser(): void {
  if (!tableAutoScrollEligible.value) return;
  stopTableAutoScrollLoop();
  tableAutoScrollBottomHoldTimer = clearTableAutoScrollTimer(tableAutoScrollBottomHoldTimer);
  scheduleTableAutoScrollResume(TABLE_AUTO_SCROLL_RESUME_MS);
}

function onTableUserWheel(): void {
  pauseTableAutoScrollFromUser();
}

function onTableUserPointerDown(event: PointerEvent): void {
  if (!tableAutoScrollEligible.value) return;
  // 触摸交给 touchstart/touchend，避免与 pointer 双通道互相抢恢复计时
  if (event.pointerType === 'touch') return;
  if (event.pointerType === 'mouse' && event.button !== 0) return;
  tableAutoScrollPointerPaused = true;
  stopTableAutoScrollLoop();
  tableAutoScrollResumeTimer = clearTableAutoScrollTimer(tableAutoScrollResumeTimer);
  tableAutoScrollBottomHoldTimer = clearTableAutoScrollTimer(tableAutoScrollBottomHoldTimer);
  window.addEventListener('pointerup', onTableUserPointerUp, true);
  window.addEventListener('pointercancel', onTableUserPointerUp, true);
}

function onTableUserPointerUp(): void {
  window.removeEventListener('pointerup', onTableUserPointerUp, true);
  window.removeEventListener('pointercancel', onTableUserPointerUp, true);
  if (!tableAutoScrollPointerPaused) return;
  tableAutoScrollPointerPaused = false;
  scheduleTableAutoScrollResume(TABLE_AUTO_SCROLL_RESUME_MS);
}

function onTableUserTouchStart(): void {
  if (!tableAutoScrollEligible.value) return;
  tableAutoScrollPointerPaused = true;
  stopTableAutoScrollLoop();
  tableAutoScrollResumeTimer = clearTableAutoScrollTimer(tableAutoScrollResumeTimer);
  tableAutoScrollBottomHoldTimer = clearTableAutoScrollTimer(tableAutoScrollBottomHoldTimer);
  window.addEventListener('touchend', onTableUserTouchEnd, true);
  window.addEventListener('touchcancel', onTableUserTouchEnd, true);
}

function onTableUserTouchEnd(): void {
  window.removeEventListener('touchend', onTableUserTouchEnd, true);
  window.removeEventListener('touchcancel', onTableUserTouchEnd, true);
  if (!tableAutoScrollPointerPaused) return;
  tableAutoScrollPointerPaused = false;
  scheduleTableAutoScrollResume(TABLE_AUTO_SCROLL_RESUME_MS);
}

function onTableUserKeyDown(event: KeyboardEvent): void {
  if (!tableAutoScrollEligible.value) return;
  if (!TABLE_SCROLL_PAUSE_KEYS.has(event.key)) return;
  pauseTableAutoScrollFromUser();
}

function onTableScrollForVirtual(): void {
  syncTableViewportMetrics();
  maybeLoadMorePublishedTable();
}

function maybeLoadMorePublishedTable(minRemainPx?: number): void {
  // 明细表已改为固定 Top N 窗口，不再滚动加载更多。
  void minRemainPx;
}

function stepTableAutoScroll(): void {
  if (
    !tableAutoScrollEligible.value ||
    tableAutoScrollPointerPaused ||
    tableAutoScrollResumeTimer
  ) {
    stopTableAutoScrollLoop();
    return;
  }
  const el = tableScrollBoundEl;
  if (!el || !tableHasVerticalOverflow(el)) {
    stopTableAutoScrollLoop();
    return;
  }
  if (tableAutoScrollBottomHoldTimer) {
    stopTableAutoScrollLoop();
    return;
  }

  const ts = performance.now();
  if (!tableAutoScrollLastTs) tableAutoScrollLastTs = ts;
  // 前台按约 60 帧连续滚动；偶发卡顿只补偿少量时间，避免画面突然跳跃。
  const dt = Math.min(50, Math.max(0, ts - tableAutoScrollLastTs));
  tableAutoScrollLastTs = ts;

  const maxScroll = el.scrollHeight - el.clientHeight;
  if (el.scrollTop >= maxScroll - 1) {
    stopTableAutoScrollLoop();
    if (useTablePaging.value && (tablePagedHasMore.value || tablePagedLoading.value)) {
      // 到底但下一页未到：停在加载态，等数据回来再继续
      maybeLoadMorePublishedTable();
      return;
    }
    tableAutoScrollBottomHoldTimer = window.setTimeout(() => {
      tableAutoScrollBottomHoldTimer = 0;
      const target = tableScrollBoundEl;
      if (!target || !tableAutoScrollEligible.value || tableAutoScrollPointerPaused) return;
      if (tableAutoScrollResumeTimer) return;
      if (!tableHasVerticalOverflow(target)) {
        evaluateTableAutoScroll();
        return;
      }
      target.scrollTop = 0;
      tableAutoScrollPosition = 0;
      syncTableViewportMetrics();
      evaluateTableAutoScroll();
    }, TABLE_AUTO_SCROLL_BOTTOM_HOLD_MS);
    return;
  }

  // 自动滚动提前提取下一页：按速度预留约 12～20 秒缓冲，尽量不断档
  const prefetchRows =
    tableAutoScrollSpeed.value === 'fast' ? 30 : tableAutoScrollSpeed.value === 'slow' ? 20 : 24;
  if (useTablePaging.value && maxScroll - el.scrollTop <= tableRowHeight.value * prefetchRows) {
    maybeLoadMorePublishedTable(tableRowHeight.value * prefetchRows);
  }

  tableAutoScrollPosition = Math.min(
    maxScroll,
    tableAutoScrollPosition + (tableAutoScrollPxPerSecond.value * dt) / 1000,
  );
  el.scrollTop = tableAutoScrollPosition;
  syncTableViewportMetrics();
}

function evaluateTableAutoScroll(): void {
  stopTableAutoScrollLoop();
  if (!tableAutoScrollEligible.value) {
    clearTableAutoScrollTimers();
    tableAutoScrollPointerPaused = false;
    return;
  }
  if (document.visibilityState === 'hidden') return;
  if (
    tableAutoScrollPointerPaused ||
    tableAutoScrollResumeTimer ||
    tableAutoScrollBottomHoldTimer
  ) {
    return;
  }
  const el = tableScrollBoundEl;
  if (!el || !tableHasVerticalOverflow(el)) return;
  tableAutoScrollPosition = el.scrollTop;
  tableAutoScrollLastTs = performance.now();
  tableAutoScrollFrameTimer = window.setInterval(stepTableAutoScroll, TABLE_AUTO_SCROLL_FRAME_MS);
}

function onTableAutoScrollVisibilityChange(): void {
  if (document.visibilityState === 'hidden') {
    stopTableAutoScrollLoop();
    return;
  }
  tableAutoScrollLastTs = 0;
  syncTableViewportMetrics();
  evaluateTableAutoScroll();
}

function onTableAutoScrollWindowFocus(): void {
  tableAutoScrollLastTs = 0;
  syncTableViewportMetrics();
  evaluateTableAutoScroll();
}

function bindTableScrollObservers(): void {
  const el = tableScrollEl.value;
  if (!el) {
    unbindTableScrollObservers();
    return;
  }
  if (tableScrollBoundEl === el) {
    syncTableViewportMetrics();
    evaluateTableAutoScroll();
    return;
  }
  unbindTableScrollObservers();
  tableScrollBoundEl = el;
  el.addEventListener('scroll', onTableScrollForVirtual, { passive: true });
  el.addEventListener('wheel', onTableUserWheel, { passive: true });
  el.addEventListener('pointerdown', onTableUserPointerDown);
  el.addEventListener('touchstart', onTableUserTouchStart, { passive: true });
  el.addEventListener('keydown', onTableUserKeyDown);
  if (!el.hasAttribute('tabindex')) el.setAttribute('tabindex', '0');
  tableAutoScrollResizeObserver = new ResizeObserver(() => {
    syncTableViewportMetrics();
    evaluateTableAutoScroll();
    ensurePublishedTableFillsViewport().catch(() => {});
  });
  tableAutoScrollResizeObserver.observe(el);
  document.addEventListener('visibilitychange', onTableAutoScrollVisibilityChange);
  window.addEventListener('focus', onTableAutoScrollWindowFocus);
  syncTableViewportMetrics();
  evaluateTableAutoScroll();
}

function unbindTableScrollObservers(): void {
  const el = tableScrollBoundEl;
  if (el) {
    el.removeEventListener('scroll', onTableScrollForVirtual);
    el.removeEventListener('wheel', onTableUserWheel);
    el.removeEventListener('pointerdown', onTableUserPointerDown);
    el.removeEventListener('touchstart', onTableUserTouchStart);
    el.removeEventListener('keydown', onTableUserKeyDown);
  }
  tableScrollBoundEl = null;
  tableAutoScrollResizeObserver?.disconnect();
  tableAutoScrollResizeObserver = null;
  document.removeEventListener('visibilitychange', onTableAutoScrollVisibilityChange);
  window.removeEventListener('focus', onTableAutoScrollWindowFocus);
  window.removeEventListener('pointerup', onTableUserPointerUp, true);
  window.removeEventListener('pointercancel', onTableUserPointerUp, true);
  window.removeEventListener('touchend', onTableUserTouchEnd, true);
  window.removeEventListener('touchcancel', onTableUserTouchEnd, true);
  tableAutoScrollPointerPaused = false;
  stopTableAutoScrollLoop();
  clearTableAutoScrollTimers();
}

watch(
  () => tablePagedLoading.value,
  (loading) => {
    if (loading) return;
    void nextTick(() => {
      evaluateTableAutoScroll();
      ensurePublishedTableFillsViewport().catch(() => {});
    });
  },
);

watch(
  () => [
    props.widget.widgetType,
    tableAutoScrollEligible.value,
    tableRowCount.value,
    tableRowHeight.value,
    tableShowHeader.value,
    tableShowSummary.value,
    tableFreezeActive.value,
    tableVirtualEnabled.value,
    tableTextOverflowEffective.value,
    tableAutoScrollSpeed.value,
    tablePagedRows.value.length,
    tablePagedHasMore.value,
    tablePagedLoading.value,
  ],
  async () => {
    if (props.widget.widgetType !== 'table') {
      unbindTableScrollObservers();
      return;
    }
    await nextTick();
    bindTableScrollObservers();
    await ensurePublishedTableFillsViewport();
  },
  { immediate: true },
);

onUnmounted(() => {
  unbindTableScrollObservers();
});

const rankingResult = computed(() => {
  if (props.widget.widgetType !== 'ranking' || !datasetId.value) return null;
  if (useServerAggregate.value) {
    const view = aggregateView.value;
    return rankingFromAggregate(aggregateResult.value, chartDisplayMetrics.value, {
      order: view?.sortOrder ?? sortOrder.value,
      by: view?.rankingSortBy ?? rankingSortBy.value,
    });
  }
  return queryDashboardRanking({
    ...queryInput.value,
    sortOrder: sortOrder.value,
    topN: topN.value,
  });
});

const rankingFormatOptions = computed(() => {
  const calculation = rankingCalculation.value;
  const sortBy =
    useServerAggregate.value && aggregateView.value
      ? aggregateView.value.rankingSortBy
      : rankingSortBy.value;
  const displayCalc =
    sortBy === 'change' && (calculation === 'mom' || calculation === 'yoy')
      ? calculation
      : calculation === 'ratio'
        ? 'ratio'
        : 'none';
  return {
    decimalPlaces: chartDecimal.value,
    unit: valueUnit.value,
    unitSuffix: customUnit.value,
    calculation: displayCalc,
    precisionValues: (rankingResult.value ?? []).map((item) => item.value),
  };
});

const rankingTopItems = computed(() => (rankingResult.value ?? []).slice(0, 3));
const rankingRestItems = computed(() => (rankingResult.value ?? []).slice(3));

const rankingBarScale = computed(() =>
  resolveRankingBarScale((rankingResult.value ?? []).map((item) => item.value)),
);
const rankingBarAxisMarks = computed(() => rankingBarAxis(rankingBarScale.value.polarity));
const rankingValueLabels = computed(() =>
  (rankingResult.value ?? []).map((item) =>
    formatChartValue(item.value, rankingFormatOptions.value),
  ),
);
const rankingListRef = ref<HTMLElement | null>(null);
const { width: rankingListWidth } = useElementSize(rankingListRef);
const rankingValueColumnPx = ref(0);
let rankingMeasureCanvas: CanvasRenderingContext2D | null | undefined;

function measureRankingLabel(text: string, font: string): number {
  if (rankingMeasureCanvas === undefined) {
    rankingMeasureCanvas = document.createElement('canvas').getContext('2d');
  }
  if (!rankingMeasureCanvas) return text.length;
  rankingMeasureCanvas.font = font;
  return rankingMeasureCanvas.measureText(text).width;
}

function syncRankingValueColumn(): void {
  if (rankingStyle.value !== 'bar' || !rankingShowValue.value) {
    rankingValueColumnPx.value = 0;
    return;
  }
  const probe = rankingListRef.value?.querySelector('.dashboard-widget-placeholder__rank-value');
  const font = probe instanceof HTMLElement ? getComputedStyle(probe).font : '900 12px sans-serif';
  const widest = widestRankingValueLabel(rankingValueLabels.value, (text) =>
    measureRankingLabel(text, font),
  );
  rankingValueColumnPx.value = widest.width > 0 ? Math.ceil(widest.width) : 0;
}

watch(
  [rankingValueLabels, rankingShowValue, rankingStyle, rankingListWidth],
  () => {
    nextTick(() => syncRankingValueColumn());
  },
  { immediate: true },
);

const rankingBarGridStyle = computed(() => {
  if (rankingStyle.value !== 'bar' || !rankingShowValue.value || rankingValueColumnPx.value <= 0) {
    return undefined;
  }
  return { '--ranking-value-width': `${rankingValueColumnPx.value}px` };
});

function rankingBarLayout(value: number | null) {
  return layoutRankingBar(value, rankingBarScale.value);
}

const progressMetricGroups = computed(() => {
  const current = isDatasetUnbound.value
    ? (previewQuery.value.currentValueField ?? [])
    : Array.isArray(binding.value?.currentValueField)
      ? binding.value.currentValueField
      : metrics.value.slice(0, 1);
  const target = isDatasetUnbound.value
    ? (previewQuery.value.targetValueField ?? [])
    : Array.isArray(binding.value?.targetValueField)
      ? binding.value.targetValueField
      : metrics.value.slice(1, 2);
  const [nextCurrent, nextTarget] = reconcileComparisonMetricGroups([current, target]);
  return { current: nextCurrent, target: nextTarget };
});

const progressCurrentMetrics = computed(() => progressMetricGroups.value.current);

const progressTargetMetrics = computed(() => progressMetricGroups.value.target);

const progressFormatOptions = computed(() => ({
  decimalPlaces: progressDecimal.value,
  unit: valueUnit.value,
  unitSuffix: customUnit.value,
}));

const progressResult = computed(() => {
  if (props.widget.widgetType !== 'progress' || !datasetId.value) return null;
  if (useServerAggregate.value) {
    const view = aggregateView.value;
    return progressFromAggregate(aggregateResult.value, {
      dimensions: view?.dimensions ?? dimensions.value,
      currentMetrics: resolveChartDisplayMetrics({
        useServerAggregate: true,
        view: view?.currentMetrics ?? null,
        live: progressCurrentMetrics.value,
      }),
      targetMetrics: resolveChartDisplayMetrics({
        useServerAggregate: true,
        view: view?.targetMetrics ?? null,
        live: progressTargetMetrics.value,
      }),
      targetValue: targetValue.value,
      limit: view?.limit ?? progressLimit.value,
      showGrowth: view
        ? view.showGrowth
        : styleString('progressDisplay', 'completion') === 'growth',
    });
  }
  return queryDashboardProgress({
    ...queryInput.value,
    currentMetrics: progressCurrentMetrics.value,
    targetMetrics: progressTargetMetrics.value,
    targetValue: targetValue.value,
    limit: progressLimit.value,
  });
});

const progressItems = computed(() => progressResult.value?.items ?? []);
/** 当前值、目标值各自按全部进度项统计「默认」小数位。 */
const progressPrecisionValues = computed(() => ({
  current: progressItems.value.map((item) => item.current),
  target: progressItems.value.map((item) => item.target),
}));

function formatProgressValue(
  value: number | null | undefined,
  calculation: string | undefined = 'none',
  field: 'current' | 'target' = 'current',
): string {
  return formatChartValue(value, {
    ...progressFormatOptions.value,
    calculation,
    precisionValues: progressPrecisionValues.value[field],
  });
}

/** 完成率 / 增长率：默认两位，手动位数优先。 */
function formatProgressPercent(percent: number | null | undefined): string {
  if (percent === null || percent === undefined) return '—';
  return `${formatNumber(percent, progressDecimal.value, { percent: true })}%`;
}
const progressTotalCount = computed(() => progressResult.value?.totalCount ?? 0);
const progressTruncated = computed(() => progressTotalCount.value > progressItems.value.length);

const progressSurface = computed(() => {
  const background = styleString('plotBackground', 'transparent');
  const preset = resolveBuiltInThemePreset(props.globalSettings?.themePreset);
  if (preset && background === 'transparent') {
    return 'rgb(255 255 255 / 10%)';
  }
  return background === 'transparent' ? 'var(--el-bg-color)' : background;
});

function progressPercentWidth(item: { percent: number }): string {
  const p = item.percent ?? 0;
  return `${Math.max(0, Math.min(100, p))}%`;
}

function progressIsOver(item: { percent: number }): boolean {
  return (item.percent ?? 0) > 100;
}

function progressItemColor(index: number): string {
  return chartSeriesColor(index);
}

function progressFillColor(index: number, item: { percent: number }): string {
  return progressIsOver(item) ? 'var(--el-color-warning)' : progressItemColor(index);
}

function toRuntimeDatasetId(sourceId: string): string {
  if (!parseDashboardDatasetRef(sourceId)) return sourceId;
  return formQueryRuntimeKey(companyId.value, props.systemAppId ?? 0, sourceId);
}

const textContent = computed(() => props.widget.content || props.widget.title || '请输入文本');

/** 服务端数据源取不到数据时的空态文案：区分表单和数据工厂。 */
const serverBoundEmptyText = computed(() =>
  isDataFactoryBound.value ? '数据流暂无输出数据' : '暂无表单数据',
);

/**
 * 数据工厂数据源展示「数据最后更新」：明细表取窗口查询回包，
 * 其它组件取运行时数据集；都拿不到时回落到编辑器加载字段时缓存的时间。
 */
const dataFactoryUpdatedText = computed(() => {
  if (!isDataFactoryBound.value) return '';
  // 运行时数据集存在模块级缓存里，靠 formQueryTick 触发重算
  void formQueryTick.value;
  const fromTable = useTablePaging.value ? tablePagedLastUpdate.value : '';
  const fromAggregate = useServerAggregate.value
    ? (aggregateResult.value?.lastUpdateTime ?? '')
    : '';
  const fromDataset = getQueryDataset(datasetId.value)?.lastUpdateTime ?? '';
  const value =
    fromTable || fromAggregate || fromDataset || dataFactoryLastUpdateTime(boundDatasetId.value);
  return value ? `数据最后更新 ${value}` : '';
});

const isEchartsWidget = computed(() => ['bar', 'line', 'pie'].includes(props.widget.widgetType));
const chartReady = computed(() => {
  if (!isEchartsWidget.value) return false;
  if (props.widget.widgetType === 'bar')
    return Boolean(barResult.value && barResult.value.categories.length);
  if (props.widget.widgetType === 'line')
    return Boolean(lineResult.value && lineResult.value.x.length);
  if (props.widget.widgetType === 'pie')
    return Boolean(pieResult.value && pieResult.value.labels.length);
  return false;
});

const chartEmptyMessage = computed(() => {
  if (!isEchartsWidget.value) return '暂无图表数据';
  if (useServerAggregate.value) {
    if (aggregateLoading.value) return '加载中...';
    if (aggregateError.value) return aggregateError.value;
    if (!boundDatasetId.value) {
      return props.showConfigHints ? '请先选择数据源' : '暂无图表数据';
    }
    if (
      !dimensions.value.some((item) => item.fieldId) ||
      !metrics.value.some((item) => item.fieldId)
    ) {
      return props.showConfigHints ? '请先配置维度和指标' : '暂无图表数据';
    }
    return '暂无图表数据';
  }
  if (isServerBound.value && formQueryLoading.value) return '加载中...';
  if (isServerBound.value && formQueryError.value) return formQueryError.value;
  if (!datasetId.value) {
    return props.showConfigHints ? '请先选择数据源' : '暂无图表数据';
  }
  return chartBindingEmptyMessage(
    diagnoseChartBinding({
      datasetId: datasetId.value,
      dimensions: dimensions.value,
      metrics: metrics.value,
      filters: pageFilters.value,
    }),
    props.showConfigHints,
  );
});

const formAggregateBusyText = computed(() => {
  if (formQueryLoading.value || (useServerAggregate.value && aggregateLoading.value)) {
    return '加载中...';
  }
  if (useServerAggregate.value && aggregateError.value) return aggregateError.value;
  return '';
});

const chartCardStyle = computed(() => {
  if (
    !['bar', 'line', 'pie', 'ranking', 'table', 'progress', 'filter'].includes(
      props.widget.widgetType,
    )
  ) {
    return {};
  }
  const background = styleString('plotBackground', 'transparent');
  const style: Record<string, string> = {
    background: background === 'transparent' ? 'transparent' : background,
    borderColor: widgetBorderColor.value,
    '--dashboard-widget-title-color': widgetFontColor.value,
    '--dashboard-widget-type-color': widgetMutedColor.value,
  };
  if (props.widget.widgetType === 'table') {
    style['--dashboard-widget-title-color'] = tableFontColor.value;
    style['--dashboard-widget-type-color'] = widgetMutedColor.value;
  }
  return style;
});

const cardShellStyle = computed(() => ({
  ...(props.widget.widgetType === 'metric' || props.widget.widgetType === 'counter'
    ? metricCardStyle.value
    : chartCardStyle.value),
  borderColor: componentBorderVisible.value ? widgetBorderColor.value : 'transparent',
  borderWidth: componentBorderVisible.value ? `${widgetBorderWidth.value}px` : '0',
  borderStyle: componentBorderVisible.value ? 'solid' : 'none',
  boxShadow:
    props.widget.widgetType === 'text' || props.widget.widgetType === 'clock'
      ? 'none'
      : widgetShadowCss.value,
}));

const CHART_COLOR_PALETTES: Record<string, string[]> = {
  platform: [
    '#4f46e5',
    '#06b6d4',
    '#16a34a',
    '#f59e0b',
    '#ef4444',
    '#a855f7',
    '#ec4899',
    '#64748b',
    '#14b8a6',
    '#f97316',
    '#84cc16',
    '#6366f1',
  ],
  business: [
    '#8dd3c7',
    '#ffffb3',
    '#bebada',
    '#fb8072',
    '#80b1d3',
    '#fdb462',
    '#b3de69',
    '#fccde5',
    '#d9d9d9',
    '#bc80bd',
    '#ccebc5',
    '#ffed6f',
  ],
  cool: [
    '#4e79a7',
    '#f28e2b',
    '#e15759',
    '#76b7b2',
    '#59a14f',
    '#edc948',
    '#b07aa1',
    '#ff9da7',
    '#9c755f',
    '#bab0ab',
    '#86bcb6',
    '#d37295',
  ],
  warm: [
    '#1b9e77',
    '#d95f02',
    '#7570b3',
    '#e7298a',
    '#66a61e',
    '#e6ab02',
    '#a6761d',
    '#666666',
    '#66c2a5',
    '#e78ac3',
    '#a6d854',
    '#ffd92f',
  ],
  tech: [
    '#003f5c',
    '#2f4b7c',
    '#665191',
    '#a05195',
    '#d45087',
    '#f95d6a',
    '#ff7c43',
    '#ffa600',
    '#7a5195',
    '#bc5090',
    '#ef5675',
    '#ffb000',
  ],
  nature: [
    '#a6cee3',
    '#1f78b4',
    '#b2df8a',
    '#33a02c',
    '#fb9a99',
    '#e31a1c',
    '#fdbf6f',
    '#ff7f00',
    '#cab2d6',
    '#6a3d9a',
    '#ffff99',
    '#b15928',
  ],
  vivid: [
    '#e41a1c',
    '#377eb8',
    '#4daf4a',
    '#984ea3',
    '#ff7f00',
    '#ffff33',
    '#a65628',
    '#f781bf',
    '#999999',
    '#00a6d6',
    '#00b894',
    '#ff5f52',
  ],
  muted: [
    '#577590',
    '#f4a261',
    '#e76f51',
    '#81b29a',
    '#6a994e',
    '#e9c46a',
    '#b5838d',
    '#f28482',
    '#a98467',
    '#b8b0ab',
    '#a8dadc',
    '#cdb4db',
  ],
  minimal: [
    '#111827',
    '#374151',
    '#6b7280',
    '#2563eb',
    '#10b981',
    '#f59e0b',
    '#1f2937',
    '#4b5563',
    '#9ca3af',
    '#d1d5db',
    '#60a5fa',
    '#34d399',
  ],
  'warm-vibrant': [
    '#ef4444',
    '#f97316',
    '#eab308',
    '#22c55e',
    '#3b82f6',
    '#a855f7',
    '#dc2626',
    '#fb923c',
    '#facc15',
    '#16a34a',
    '#2563eb',
    '#9333ea',
  ],
  'business-steady': [
    '#2563eb',
    '#0891b2',
    '#059669',
    '#d97706',
    '#7c3aed',
    '#64748b',
    '#1d4ed8',
    '#0e7490',
    '#047857',
    '#b45309',
    '#6d28d9',
    '#475569',
  ],
  'future-tech': [
    '#00e5ff',
    '#2979ff',
    '#7c4dff',
    '#00e676',
    '#ffea00',
    '#ff4081',
    '#00b0ff',
    '#651fff',
    '#00c853',
    '#ffd600',
    '#ff1744',
    '#d500f9',
  ],
  contrast: [
    '#0f172a',
    '#e11d48',
    '#2563eb',
    '#16a34a',
    '#f59e0b',
    '#7c3aed',
    '#0891b2',
    '#be123c',
    '#f97316',
    '#a855f7',
    '#84cc16',
    '#06b6d4',
  ],
  'office-mist': [
    '#2563eb',
    '#0ea5e9',
    '#14b8a6',
    '#3b82f6',
    '#06b6d4',
    '#0284c7',
    '#22d3ee',
    '#64748b',
  ],
  'ops-teal': [
    '#0d9488',
    '#059669',
    '#2563eb',
    '#14b8a6',
    '#0ea5e9',
    '#047857',
    '#38bdf8',
    '#115e59',
  ],
  graphite: [
    '#3b82f6',
    '#22d3ee',
    '#8b5cf6',
    '#60a5fa',
    '#06b6d4',
    '#a78bfa',
    '#38bdf8',
    '#6366f1',
  ],
  'human-sand': [
    '#c2410c',
    '#65a30d',
    '#64748b',
    '#ea580c',
    '#4d7c0f',
    '#94a3b8',
    '#b45309',
    '#3f6212',
  ],
  'analysis-violet': [
    '#4f46e5',
    '#7c3aed',
    '#2563eb',
    '#06b6d4',
    '#6366f1',
    '#8b5cf6',
    '#0ea5e9',
    '#4338ca',
  ],
  'clear-contrast': [
    '#0f172a',
    '#2563eb',
    '#dc2626',
    '#16a34a',
    '#ca8a04',
    '#7c3aed',
    '#0891b2',
    '#ea580c',
  ],
};

function chartPaletteColors(): string[] {
  return CHART_COLOR_PALETTES[colorScheme.value] || CHART_COLOR_PALETTES.platform;
}

function chartSeriesColor(index: number): string {
  const palette = chartPaletteColors();
  if (index < palette.length) return palette[index];
  const hue = (index * 137.508) % 360;
  return `hsl(${hue} 68% 48%)`;
}

function buildBarChartGrid(names: string[], isHorizontal: boolean) {
  const isBottomLegend = showLegend.value && legendPosition.value === 'bottom';
  const grid = { ...buildChartGrid(names, !isBottomLegend) };
  // 底部图例已经是图表外的独立区域，这里只保留 X 轴与图表边缘的间距。
  if (isBottomLegend) grid.bottom = 4;
  if (!isHorizontal && xLabelOrientation.value === 'vertical') {
    grid.bottom = (typeof grid.bottom === 'number' ? grid.bottom : 12) + 24;
  }
  return grid;
}

/** 图例展示用短文案，系列 name 仍用全称以保持联动 */
function shortenLegendLabel(name: string, maxLen = 12): string {
  const text = String(name ?? '');
  if (text.length <= maxLen) return text;
  return `${text.slice(0, Math.max(1, maxLen - 1))}…`;
}

/** 对齐原型 shortAxisLabel：日期完整保留，其它缩到约 4 字 */
function formatBarCategoryLabel(name: string): string {
  const text = String(name ?? '');
  if (!xAxisAbbr.value) return text;
  if (/^\d{4}[-年/]\d{1,2}/.test(text)) return text;
  return text.length > 4 ? `${text.slice(0, 4)}…` : text;
}

function estimateLegendSideWidth(names: string[]): number {
  const display = names.map((name) => shortenLegendLabel(name, 14));
  const maxLen = Math.max(...display.map((item) => item.length), 4);
  return Math.min(168, Math.max(108, maxLen * 8 + 36));
}

function estimateLegendEdgeHeight(names: string[]): number {
  const display = names.map((name) => shortenLegendLabel(name, 12));
  const avgLen = display.reduce((sum, item) => sum + item.length, 0) / Math.max(display.length, 1);
  const availableWidth = Math.max(160, (chartWidth.value || 560) * 0.92);
  const textWidth = Math.max(80, Math.min(168, Math.floor(availableWidth / 3) - 24));
  const itemWidth = Math.max(textWidth + 18, avgLen * 8 + 36);
  const perRow = Math.max(1, Math.floor(availableWidth / itemWidth));
  const rows = Math.ceil(names.length / perRow);
  const lineCount = textWidth < 130 ? 2 : 1;
  return Math.min(128, Math.max(28, rows * (lineCount * 14 + 8) + 8));
}

function buildLegendOption(names: string[]) {
  if (!showLegend.value) return { show: false };
  const legendPos = legendPosition.value;
  const availableWidth = Math.max(160, (chartWidth.value || 560) * 0.92);
  const textWidth = Math.max(80, Math.min(168, Math.floor(availableWidth / 3) - 24));
  const base = {
    show: true,
    data: names,
    formatter: (name: string) =>
      shortenLegendLabel(name, legendPos === 'bottom' || legendPos === 'top' ? 12 : 14),
    textStyle: {
      color: chartFontColor.value,
      fontSize: 11,
      fontWeight: 700 as const,
      overflow: 'break' as const,
      width: legendPos === 'left' || legendPos === 'right' ? 150 : textWidth,
      lineHeight: 14,
      ellipsis: '…',
    },
    itemWidth: 10,
    itemHeight: 10,
    itemGap: 10,
    padding: 4,
  };

  if (legendPos === 'left' || legendPos === 'right') {
    const sideWidth = estimateLegendSideWidth(names);
    return {
      ...base,
      type: 'scroll' as const,
      orient: 'vertical' as const,
      left: legendPos === 'left' ? 4 : null,
      right: legendPos === 'right' ? 4 : null,
      top: 4,
      bottom: null,
      height: '78%',
      width: sideWidth - 12,
      pageIconSize: 10,
      pageTextStyle: { color: chartFontColor.value, fontSize: 10 },
      pageIconColor: chartFontColor.value,
    };
  }

  // 底部/顶部：plain 换行，避免 scroll 分页挤成一行看不全
  return {
    ...base,
    type: 'plain' as const,
    orient: 'horizontal' as const,
    left: 'center' as const,
    right: null,
    top: legendPos === 'top' ? 2 : null,
    bottom: legendPos === 'bottom' ? 2 : null,
    width: '92%',
    itemGap: 8,
  };
}

function buildChartGrid(names: string[] = [], reserveLegend = true) {
  const legendPos = legendPosition.value;
  const show = showLegend.value && reserveLegend;
  if (!show) {
    return { containLabel: true, left: 12, right: 12, top: 28, bottom: 12 };
  }
  if (legendPos === 'right') {
    if (props.widget.widgetType === 'line') {
      return {
        containLabel: true,
        left: 12,
        right: 12,
        top: estimateLegendEdgeHeight(names) + 8,
        bottom: 12,
      };
    }
    // 柱状图沿用原型：右侧独立竖列图例，绘图区为其预留宽度。
    return {
      containLabel: true,
      left: 12,
      right: estimateLegendSideWidth(barLegendItems.value) + 8,
      top: 28,
      bottom: 12,
    };
  }
  if (legendPos === 'left') {
    return {
      containLabel: true,
      left: estimateLegendSideWidth(names) + 8,
      right: 12,
      top: 28,
      bottom: 12,
    };
  }
  if (legendPos === 'top') {
    return {
      containLabel: true,
      left: 12,
      right: 12,
      top: estimateLegendEdgeHeight(names) + 8,
      bottom: 12,
    };
  }
  return {
    containLabel: true,
    left: 12,
    right: 12,
    top: 28,
    bottom: estimateLegendEdgeHeight(names),
  };
}

type BarSeriesSource = {
  name: string;
  values: Array<number | null>;
  calculation?: 'none' | 'ratio' | 'mom' | 'yoy';
};

/** 轴标签统一位数：与步长协调，保证刻度准确且相邻标签不重复。 */
function axisLabelFormat(
  format: ChartValueFormat,
  scale: ChartValueAxisScale,
  axisDecimal: string,
): ChartValueFormat {
  const places = resolveAxisLabelDecimalPlaces(scale, axisDecimal);
  return {
    ...format,
    decimalPlaces: places === null ? axisDecimal : String(places),
    precisionValues: undefined,
  };
}

function buildBarValueAxis(input: {
  mode: string;
  formatOptions: ChartValueFormat;
  readAxisBound: (value: string) => number | undefined;
  seriesSource: BarSeriesSource[];
}) {
  const spec = buildBarValueAxisSpec({
    mode: input.mode,
    format: {
      decimalPlaces: input.formatOptions.decimalPlaces,
      unit: input.formatOptions.unit,
      unitSuffix: input.formatOptions.unitSuffix,
      calculation: resolveSeriesDisplayCalculation(input.formatOptions.calculation),
    },
    values: collectChartAxisSampleValues(input.seriesSource, input.mode),
    manualMin: input.readAxisBound(yAxisMin.value),
    manualMax: input.readAxisBound(yAxisMax.value),
  });
  return {
    type: 'value' as const,
    show: showAxis.value,
    min: spec.min,
    max: spec.max,
    interval: spec.interval,
    ...(spec.scale ? { scale: true as const } : {}),
    axisLabel: {
      show: showAxis.value,
      color: widgetAxisColor.value,
      formatter: spec.formatLabel,
    },
    splitLine: {
      show: showGrid.value,
      lineStyle: { color: widgetGridLineColor.value },
    },
  };
}

function buildBarCategoryAxis(categories: string[], labelRotate: number) {
  return {
    type: 'category' as const,
    data: categories,
    show: showAxis.value,
    axisLine: { show: showAxis.value, lineStyle: { color: widgetAxisColor.value } },
    axisLabel: {
      show: showAxis.value,
      color: widgetAxisColor.value,
      interval: forceAllLabels.value ? 0 : 'auto',
      rotate: labelRotate,
      hideOverlap: !forceAllLabels.value,
      formatter: (value: string) => formatBarCategoryLabel(value),
    },
    splitLine: { show: false },
  };
}

/** X 轴=维度类目，系列/图例=指标（单指标也走同一套，不再按类目拆色） */
function buildMetricBarOptions(input: {
  seriesSource: BarSeriesSource[];
  isHorizontal: boolean;
  mode: string;
  useStack: boolean;
  valueAxis: ReturnType<typeof buildBarValueAxis>;
  categoryAxis: ReturnType<typeof buildBarCategoryAxis>;
  formatOptions: ChartValueFormat;
}): ECOption {
  const seriesValues =
    input.mode === 'percent_stack'
      ? input.seriesSource.map((series) =>
          series.values.map((value, index) => {
            const total = input.seriesSource.reduce(
              (sum, item) => sum + (item.values[index] || 0),
              0,
            );
            return total ? (value / total) * 100 : 0;
          }),
        )
      : input.seriesSource.map((series) => series.values);
  const stackTotals = input.useStack
    ? (input.seriesSource[0]?.values ?? []).map((_, index) =>
        input.seriesSource.reduce((sum, item) => sum + (item.values[index] || 0), 0),
      )
    : [];
  /** 每个系列单独统计「默认」位数；百分比堆叠按占比处理。 */
  const sharedFormat = {
    decimalPlaces: input.formatOptions.decimalPlaces,
    unit: input.formatOptions.unit,
    unitSuffix: input.formatOptions.unitSuffix,
    calculation: resolveSeriesDisplayCalculation(input.formatOptions.calculation),
  };
  const seriesFormats = input.seriesSource.map((series) =>
    barSeriesValueFormat({ mode: input.mode, shared: sharedFormat, series }),
  );
  const seriesFormat = (index: number): ChartValueFormat => seriesFormats[index] ?? sharedFormat;

  const legendNames = input.seriesSource.map((series) => series.name);
  return {
    color: legendNames.map((_, index) => chartSeriesColor(index)),
    tooltip: {
      trigger: 'axis',
      axisPointer: { type: 'shadow' },
      formatter: (
        params: Array<{
          seriesName?: string;
          value?: number | string;
          seriesIndex?: number;
          marker?: string;
          name?: string;
        }>,
      ) => (Array.isArray(params) ? formatBarAxisTooltip(params, seriesFormats) : ''),
    },
    legend:
      legendPosition.value === 'bottom' || legendPosition.value === 'right'
        ? { show: false }
        : buildLegendOption(legendNames),
    grid: buildBarChartGrid(legendNames, input.isHorizontal),
    xAxis: input.isHorizontal ? input.valueAxis : input.categoryAxis,
    yAxis: input.isHorizontal ? input.categoryAxis : input.valueAxis,
    series: input.seriesSource.map((series, index) => ({
      name: series.name,
      type: 'bar',
      data: seriesValues[index],
      itemStyle: { color: chartSeriesColor(index) },
      // 同维度多指标紧挨（对齐原型分组柱）；类目之间再留空隙
      barGap: input.useStack ? undefined : '0%',
      barCategoryGap: '36%',
      barMaxWidth: input.useStack ? 48 : undefined,
      stack: input.useStack ? 'total' : undefined,
      label: {
        show: showDataLabel.value && (!input.useStack || index === input.seriesSource.length - 1),
        position: input.isHorizontal ? 'right' : 'top',
        color: chartFontColor.value,
        formatter: (params: { value?: number | string; dataIndex?: number }) => {
          if (input.useStack && input.mode !== 'percent_stack') {
            return formatChartValue(stackTotals[params.dataIndex ?? 0], {
              ...input.formatOptions,
              precisionValues: stackTotals,
            });
          }
          return formatChartValue(readChartNumber(params.value), seriesFormat(index));
        },
      },
    })),
  } as unknown as ECOption;
}

function buildBarChartOptions(): ECOption {
  const result = barResult.value;
  if (!result) return {} as ECOption;

  const isHorizontal = barDirection.value === 'horizontal';
  let labelRotate = 0;
  if (xLabelOrientation.value === 'rotate') labelRotate = 35;
  if (xLabelOrientation.value === 'vertical') labelRotate = -90;

  const readAxisBound = (value: string): number | undefined => {
    const parsed = Number(value);
    return value.trim() && Number.isFinite(parsed) ? parsed : undefined;
  };
  const mode = barMode.value;
  const seriesSource: BarSeriesSource[] =
    result.series?.length > 0
      ? result.series
      : [
          {
            name:
              chartDisplayMetrics.value[0]?.alias ||
              chartDisplayMetrics.value[0]?.fieldName ||
              '指标',
            values: result.values,
            calculation: 'none',
          },
        ];
  const useStack = seriesSource.length > 1 && (mode === 'stack' || mode === 'percent_stack');
  const formatOptions = barSharedValueFormat({
    series: seriesSource,
    decimalPlaces: chartDecimal.value,
    unit: valueUnit.value,
    unitSuffix: customUnit.value,
  });

  return buildMetricBarOptions({
    seriesSource,
    isHorizontal,
    mode,
    useStack,
    valueAxis: buildBarValueAxis({ mode, formatOptions, readAxisBound, seriesSource }),
    categoryAxis: buildBarCategoryAxis(result.categories, labelRotate),
    formatOptions,
  });
}

/** 饼图图例文案与柱图不同：不重复指标名，按图例内容配置拼接。 */
function buildPieLegendOption() {
  const option = buildLegendOption(pieLegendNames.value);
  if (!option.show) return option;
  return {
    ...option,
    formatter: (name: string) => {
      const item = pieData.value.find((row) => row.label === name);
      return item ? formatPieLegendText(item) : compactPieLabel(name, 18);
    },
  };
}

function buildPieCenterTitle(
  pieCenter: [string, number],
  innerRadius: number,
): { text: string; subtext: string; top: number } | null {
  if (pieType.value !== 'donut' || pieCenterContent.value === 'none' || innerRadius < 18) {
    return null;
  }
  const metricName =
    chartDisplayMetrics.value[0]?.alias || chartDisplayMetrics.value[0]?.fieldName || '指标';
  if (pieCenterContent.value === 'metric') {
    return { text: metricName, subtext: '', top: pieCenter[1] };
  }
  return {
    text: formatPieValue(pieTotal.value),
    subtext: metricName,
    top: pieCenter[1],
  };
}

function buildPieZeroTotalOptions(): ECOption {
  const { center: pieCenter } = pieGeometry.value;
  return {
    animation: false,
    title: {
      text: `合计 ${formatPieValue(0)}`,
      subtext: '暂无可展示占比',
      left: pieCenter[0],
      top: pieCenter[1],
      textAlign: 'center',
      textVerticalAlign: 'middle',
      padding: 0,
      itemGap: 8,
      textStyle: {
        color: chartFontColor.value,
        fontSize: 16,
        fontWeight: 700,
        lineHeight: 22,
      },
      subtextStyle: {
        color: chartFontColor.value,
        fontSize: 12,
        fontWeight: 400,
        lineHeight: 16,
      },
    },
    tooltip: { show: pieTooltipVisible(true) },
    legend: legendPosition.value === 'top' ? buildPieLegendOption() : { show: false },
    series: [
      {
        type: 'pie',
        radius: pieGeometry.value.radius,
        center: pieCenter,
        silent: true,
        stillShowZeroSum: false,
        label: { show: false },
        labelLine: { show: false },
        emphasis: { disabled: true },
        tooltip: { show: false },
        data: pieData.value.map((item, index) => ({
          name: item.label,
          value: 0,
          itemStyle: { color: chartSeriesColor(index) },
        })),
      },
    ],
  } as unknown as ECOption;
}

function buildPieChartOptions(): ECOption {
  const data = pieData.value;
  if (!data.length) return {} as ECOption;
  if (pieZeroTotal.value) return buildPieZeroTotalOptions();

  const colors = data.map((_, index) => chartSeriesColor(index));
  const { radius: pieRadius, center: pieCenter } = pieGeometry.value;
  let pieSeriesLabelLayout: PieLabelLayout = 'legend';
  if (showPieOutsideLabels.value) pieSeriesLabelLayout = 'outer';
  else if (showPieInsideLabels.value) pieSeriesLabelLayout = 'inside';
  const metricName =
    chartDisplayMetrics.value[0]?.alias || chartDisplayMetrics.value[0]?.fieldName || '指标';
  const centerTitle = buildPieCenterTitle(pieCenter, pieRadius[0]);
  return {
    color: colors,
    animation: false,
    title: centerTitle
      ? {
          text: centerTitle.text,
          subtext: centerTitle.subtext,
          left: pieCenter[0],
          top: centerTitle.top,
          textAlign: 'center',
          textVerticalAlign: 'middle',
          padding: 0,
          itemGap: 2,
          textStyle: {
            color: chartFontColor.value,
            fontSize: pieRadius[0] >= 48 ? 16 : 13,
            fontWeight: 700,
            lineHeight: pieRadius[0] >= 48 ? 20 : 16,
          },
          subtextStyle: {
            color: chartFontColor.value,
            fontSize: 11,
            fontWeight: 400,
            lineHeight: 14,
          },
        }
      : { show: false },
    tooltip: {
      show: pieTooltipVisible(false),
      trigger: 'item',
      formatter: (params: { dataIndex?: number }) => {
        const index = params.dataIndex ?? 0;
        const item = data[index];
        if (!item) return '';
        // jdy2-audit: R2-10 pie —— 分类名是表单字段值，转义后再拼
        return `${jdy2EscapeTooltipText(item.label)}<br/>${jdy2EscapeTooltipText(metricName)}：${jdy2EscapeTooltipText(formatPieValue(item.value))}（${jdy2EscapeTooltipText(piePercentTexts.value[index])}）`;
      },
    },
    legend: legendPosition.value === 'top' ? buildPieLegendOption() : { show: false },
    series: [
      {
        type: 'pie',
        radius: pieRadius,
        center: pieCenter,
        ...buildPieSeriesLabelOptions({
          layout: pieSeriesLabelLayout,
          width: pieBoxWidth.value,
          fontColor: chartFontColor.value,
          lineColor: pieLabelLineColor.value,
          texts: pieSliceLabelTexts.value,
        }),
        itemStyle: { borderWidth: 0 },
        animation: false,
        animationDurationUpdate: 0,
        data: data.map((item, idx) => ({
          name: item.label,
          value: item.value,
          itemStyle: { color: colors[idx] },
        })),
      },
    ],
  } as unknown as ECOption;
}

function buildChartOptions(): ECOption {
  if (props.widget.widgetType === 'bar' && barResult.value) return buildBarChartOptions();

  if (props.widget.widgetType === 'line' && lineResult.value) {
    const lineSeries =
      lineResult.value.series?.length > 0
        ? lineResult.value.series
        : [
            {
              name:
                chartDisplayMetrics.value[0]?.alias ||
                chartDisplayMetrics.value[0]?.fieldName ||
                '指标',
              values: lineResult.value.values,
            },
          ];
    const lineLegendNames = lineSeries.map((series) => series.name);
    /** 坐标轴只有一套刻度：全部是百分比时用百分比轴，含普通数值时用普通轴。 */
    const lineFormatOptions = {
      decimalPlaces: chartDecimal.value,
      unit: valueUnit.value,
      unitSuffix: customUnit.value,
      calculation: resolveSharedAxisCalculation(lineSeries.map((series) => series.calculation)),
    };
    let labelRotate = 0;
    if (xLabelOrientation.value === 'rotate') labelRotate = 35;
    if (xLabelOrientation.value === 'vertical') labelRotate = -90;
    const readAxisBound = (value: string): number | undefined => {
      const parsed = Number(value);
      return value.trim() && Number.isFinite(parsed) ? parsed : undefined;
    };
    const lineAxisDecimal = resolveChartDecimalPlaces(
      lineFormatOptions.decimalPlaces,
      lineFormatOptions.calculation,
      lineFormatOptions.unit,
    );
    const yScale = resolveChartValueAxisScale({
      values: collectChartAxisSampleValues(lineSeries),
      manualMin: readAxisBound(yAxisMin.value),
      manualMax: readAxisBound(yAxisMax.value),
      decimalPlaces: lineAxisDecimal,
    });
    const lineAxisFormat = axisLabelFormat(lineFormatOptions, yScale, lineAxisDecimal);
    const lineAxisLabelFormatter = createDistinctAxisLabelFormatter(yScale, (value) =>
      formatChartValue(value, lineAxisFormat),
    );
    /** 每个系列只用自己的计算类型，悬停与数据标签共用。 */
    const lineSeriesFormats: ChartValueFormat[] = lineSeries.map((series) => ({
      decimalPlaces: chartDecimal.value,
      unit: valueUnit.value,
      unitSuffix: customUnit.value,
      calculation: resolveSeriesDisplayCalculation(series.calculation),
      precisionValues: series.values,
    }));
    return {
      tooltip: {
        trigger: 'axis',
        formatter: (
          params:
            | Array<{
                seriesName?: string;
                value?: number | string | null;
                seriesIndex?: number;
                marker?: string;
                name?: string;
              }>
            | {
                seriesName?: string;
                value?: number | string | null;
                seriesIndex?: number;
                marker?: string;
                name?: string;
              },
        ) => {
          const rows = Array.isArray(params) ? params : [params];
          if (!rows.length) return '';
          const lines = rows.map((item) => {
            const format = lineSeriesFormats[item.seriesIndex ?? 0];
            const text = format ? formatChartValue(readChartNumber(item.value), format) : '—';
            // jdy2-audit: R2-10 line
            return `${item.marker ?? ''}${jdy2EscapeTooltipText(item.seriesName)}：${jdy2EscapeTooltipText(text)}`;
          });
          return [jdy2EscapeTooltipText(rows[0]?.name), ...lines].join('<br/>');
        },
      },
      legend:
        legendPosition.value === 'right' ? { show: false } : buildLegendOption(lineLegendNames),
      grid: buildChartGrid(lineLegendNames),
      xAxis: {
        type: 'category',
        data: lineResult.value.x,
        show: showAxis.value,
        axisLine: { show: showAxis.value, lineStyle: { color: widgetAxisColor.value } },
        axisLabel: {
          show: showAxis.value,
          color: widgetAxisColor.value,
          interval: forceAllLabels.value ? 0 : 'auto',
          rotate: labelRotate,
          hideOverlap: !forceAllLabels.value,
          formatter: (value: string) =>
            xAxisAbbr.value ? String(value).slice(0, 10) : String(value),
        },
      },
      yAxis: {
        type: 'value',
        show: showAxis.value,
        min: yScale.min,
        max: yScale.max,
        interval: yScale.interval,
        scale: true,
        splitLine: {
          show: showGrid.value,
          lineStyle: { color: widgetGridLineColor.value },
        },
        axisLabel: {
          show: showAxis.value,
          color: widgetAxisColor.value,
          formatter: lineAxisLabelFormatter,
        },
      },
      series: lineSeries.map((series, index) => {
        const seriesFormatOptions = lineSeriesFormats[index];
        return {
          type: 'line',
          name: series.name,
          data: series.values,
          smooth: lineSmooth.value,
          symbol: linePoint.value ? 'circle' : 'none',
          symbolSize: linePoint.value ? 6 : 0,
          itemStyle: { color: chartSeriesColor(index) },
          lineStyle: {
            color: chartSeriesColor(index),
            width: Math.max(1, Math.min(4, lineWidth.value)),
          },
          areaStyle: lineArea.value ? { color: chartSeriesColor(index), opacity: 0.14 } : undefined,
          label: {
            show: showDataLabel.value,
            color: chartFontColor.value,
            formatter: (params: { value?: number | string | null }) =>
              formatChartValue(readChartNumber(params.value), seriesFormatOptions),
          },
        };
      }),
    } as unknown as ECOption;
  }

  if (props.widget.widgetType === 'pie' && pieResult.value) return buildPieChartOptions();

  return {
    xAxis: { type: 'category', data: [] },
    yAxis: { type: 'value' },
    series: [],
  } as unknown as ECOption;
}

const { domRef, setOptions } = useEcharts<ECOption>(() => buildChartOptions());
const { width: measuredChartWidth, height: measuredChartHeight } = useElementSize(domRef);

function setDashboardChartOptions(): void {
  if (!chartReady.value) return;
  setOptions(buildChartOptions() as ECOption, {
    // series/xAxis/yAxis 必须替换，否则从空态切到真实字段后旧系列会残留
    replaceMerge:
      props.widget.widgetType === 'pie'
        ? ['legend', 'grid', 'title', 'series']
        : ['legend', 'grid', 'xAxis', 'yAxis', 'series'],
  });
}

const chartDrawScheduler = createChartDrawScheduler({
  draw: () => {
    setDashboardChartOptions();
  },
  afterTick: (callback) => {
    void nextTick(callback);
  },
  requestFrame: (callback) => requestAnimationFrame(callback),
  cancelFrame: (handle) => {
    cancelAnimationFrame(handle);
  },
});

function scheduleDashboardChartOptions(): void {
  chartDrawScheduler.schedule();
}

onUnmounted(() => {
  chartDrawScheduler.cancel();
});

watch([measuredChartWidth, measuredChartHeight], ([width, height]) => {
  let resized = false;
  if (width > 0 && Math.abs(width - chartWidth.value) >= 2) {
    chartWidth.value = width;
    resized = true;
  }
  if (height > 0 && Math.abs(height - chartHeight.value) >= 2) {
    chartHeight.value = height;
    resized = true;
  }
  if (!resized) return;
  scheduleDashboardChartOptions();
});

const chartSignature = computed(() =>
  JSON.stringify({
    widgetType: props.widget.widgetType,
    isDatasetUnbound: isDatasetUnbound.value,
    // 服务端重新查询的配置等结果返回后再绘；显示名和格式仍立即生效。
    ...chartQueryDrawKey({
      useServerAggregate: useServerAggregate.value,
      datasetId: datasetId.value,
      formQueryTick: formQueryTick.value,
      dimensions: dimensions.value,
      metrics: metrics.value,
      chartSort: chartSort.value,
      chartLimit: chartLimit.value,
      limitEnabled: limitEnabled.value,
      committedMetrics: aggregateView.value?.metrics ?? null,
      committedDimensions: aggregateView.value?.dimensions ?? null,
    }),
    colorScheme: colorScheme.value,
    showLegend: showLegend.value,
    showDataLabel: showDataLabel.value,
    legendPosition: legendPosition.value,
    showAxis: showAxis.value,
    showGrid: showGrid.value,
    chartDecimal: chartDecimal.value,
    valueUnit: valueUnit.value,
    customUnit: customUnit.value,
    barDirection: barDirection.value,
    barMode: barMode.value,
    linePoint: linePoint.value,
    lineArea: lineArea.value,
    lineSmooth: lineSmooth.value,
    lineWidth: lineWidth.value,
    pieType: pieType.value,
    pieLabelLayout: pieLabelLayout.value,
    pieLabelLineColor: pieLabelLineColor.value,
    pieLabelContent: pieLabelContent.value,
    pieLegendContent: pieLegendContent.value,
    pieCenterContent: pieCenterContent.value,
    mergeOthers: mergeOthers.value,
    xLabelOrientation: xLabelOrientation.value,
    forceAllLabels: forceAllLabels.value,
    xAxisAbbr: xAxisAbbr.value,
    xAxisTitle: xAxisTitle.value,
    yAxisTitle: yAxisTitle.value,
    yAxisMax: yAxisMax.value,
    yAxisMin: yAxisMin.value,
  }),
);

/** 聚合结果变化时也重绘，避免签名漏字段时只能靠 resize 才更新 */
const chartDataSignature = computed(() => {
  if (props.widget.widgetType === 'bar') return JSON.stringify(barResult.value);
  if (props.widget.widgetType === 'line') return JSON.stringify(lineResult.value);
  if (props.widget.widgetType === 'pie') {
    return JSON.stringify({ pie: pieResult.value, slices: pieData.value });
  }
  return '';
});

watch(chartSignature, () => {
  scheduleDashboardChartOptions();
});

watch(chartDataSignature, () => {
  if (!isEchartsWidget.value) return;
  scheduleDashboardChartOptions();
});

// 从空态切到可渲染时，dom 刚挂载，需等实例就绪后再写真实 option
watch(chartReady, (ready) => {
  if (!ready) return;
  scheduleDashboardChartOptions();
});

// 字体颜色：饼图只补外侧标签，避免全量重绘重算引导线；其余图表并入统一调度。
watch(chartFontColor, (color) => {
  if (!isEchartsWidget.value) return;
  applyChartFontColor({
    widgetType: props.widget.widgetType,
    color,
    showPieOutsideLabels: showPieOutsideLabels.value,
    scheduleFullDraw: scheduleDashboardChartOptions,
    patchPieLabel: (next) => {
      setOptions({
        series: [{ label: { color: next } }],
      } as ECOption);
    },
  });
});
</script>

<template>
  <article
    class="dashboard-widget-placeholder"
    :class="{
      'is-selected': selected,
      'is-readonly': readonly,
      'is-text': widget.widgetType === 'text' || widget.widgetType === 'clock',
    }"
    :aria-label="`${typeLabel}组件`"
    :style="cardShellStyle"
  >
    <header
      v-if="widget.widgetType !== 'text' && widget.widgetType !== 'clock'"
      class="dashboard-widget-placeholder__header"
    >
      <span class="dashboard-widget-placeholder__title">{{ widget.title || '未命名组件' }}</span>
      <span v-if="!readonly" class="dashboard-widget-placeholder__type">{{ typeLabel }}</span>
    </header>
    <div
      class="dashboard-widget-placeholder__body"
      :class="{
        'is-table': widget.widgetType === 'table',
        'is-progress': widget.widgetType === 'progress',
        'is-filter': widget.widgetType === 'filter',
        'has-kept-note': aggregateKeptError && useServerAggregate,
      }"
    >
      <p
        v-if="aggregateKeptError && useServerAggregate"
        class="dashboard-widget-placeholder__table-loadmore"
      >
        {{ aggregateKeptError }}
      </p>
      <template v-if="widget.widgetType === 'text'">
        <p class="dashboard-widget-placeholder__text" :style="textViewStyle">
          {{ textContent }}
        </p>
      </template>

      <template v-else-if="widget.widgetType === 'clock'">
        <p class="dashboard-widget-placeholder__clock" :style="textViewStyle">
          {{ clockDisplayText }}
        </p>
      </template>

      <template v-else-if="widget.widgetType === 'counter'">
        <div class="dashboard-widget-placeholder__counter" :style="counterViewStyle">
          <p class="dashboard-widget-placeholder__counter-primary" :style="counterPrimaryStyle">
            <span>{{ counterResult.primaryText }}</span>
            <span
              v-if="counterResult.secondaryText"
              class="dashboard-widget-placeholder__counter-secondary"
              :style="counterMutedStyle"
            >
              {{ counterResult.secondaryText }}
            </span>
          </p>
          <p
            v-if="counterResult.ruleHint"
            class="dashboard-widget-placeholder__counter-hint"
            :style="counterMutedStyle"
          >
            {{ counterResult.ruleHint }}
          </p>
        </div>
      </template>

      <template v-else-if="widget.widgetType === 'metric'">
        <div
          v-if="metricItems.length"
          class="dashboard-widget-placeholder__metric"
          :class="{ 'is-multi': metricItems.length > 1 }"
          :style="metricViewStyle"
        >
          <div
            v-for="item in metricItems"
            :key="item.fieldName"
            class="dashboard-widget-placeholder__metric-item"
          >
            <span
              v-if="metricItems.length > 1"
              class="dashboard-widget-placeholder__metric-item-label"
            >
              {{ item.fieldName }}
            </span>
            <div
              class="dashboard-widget-placeholder__metric-value"
              :style="{ fontSize: metricValueFontSize(metricItemText(item)) }"
              :title="metricItemText(item)"
            >
              <span v-if="metricPrefix" class="dashboard-widget-placeholder__metric-affix">
                {{ metricPrefix }}
              </span>
              <span class="dashboard-widget-placeholder__metric-figure">
                {{ metricItemText(item) }}
              </span>
              <span v-if="metricSuffix" class="dashboard-widget-placeholder__metric-affix">
                {{ metricSuffix }}
              </span>
            </div>
            <span
              v-if="item.calculation === 'mom' || item.calculation === 'yoy'"
              class="dashboard-widget-placeholder__metric-change"
              :class="{
                'is-up': (item.changePercent ?? 0) > 0,
                'is-down': (item.changePercent ?? 0) < 0,
              }"
            >
              {{ metricChangeText(item.changePercent) }}
            </span>
          </div>
        </div>
        <div v-else class="dashboard-widget-placeholder__empty">
          {{ formAggregateBusyText || '暂无指标数据' }}
        </div>
      </template>

      <template v-else-if="widget.widgetType === 'table'">
        <div
          v-if="tableResult && tableResult.columns.length"
          class="dashboard-widget-placeholder__table-wrap"
          :class="{
            'is-fit': tableColumnWidth === 'fit',
            'is-bordered': tableShowBorder,
            'is-freeze-first': tableFreezeActive,
            'is-align-center': tableAlign === 'center',
            'is-align-right': tableAlign === 'right',
            'is-plot-transparent': tablePlotTransparent,
            'has-frozen-header': tableUseFrozenHeader,
            'has-frozen-footer': tableUseFrozenFooter,
          }"
          :style="{
            color: tableFontColor,
            textAlign: tableAlign,
            background: tableCardBackground,
            '--dashboard-table-card-background': tableSurfaceBackground,
            '--dashboard-table-footer-background': tableFooterBackground,
            '--dashboard-table-footer-cell-background': tableFooterCellBackground,
            '--dashboard-table-zebra-background': tableZebraBackground,
            '--dashboard-table-header-background': tableHeaderSurfaceBackground,
            '--dashboard-table-header-cell-background': tableHeaderCellBackground,
            '--dashboard-table-freeze-column-background': tableFreezeColumnBackground,
            '--dashboard-table-freeze-zebra-background': tableFreezeZebraBackground,
            '--dashboard-table-sticky-attachment': tableStickyBackgroundAttachment,
            '--dashboard-table-border-color': tableBorderColor,
            '--dashboard-table-row-height': `${tableRowHeight}px`,
            '--dashboard-table-justify':
              tableAlign === 'center'
                ? 'center'
                : tableAlign === 'right'
                  ? 'flex-end'
                  : 'flex-start',
          }"
        >
          <div ref="tableScrollEl" class="dashboard-widget-placeholder__table-scroll">
            <div
              v-if="tableUseFrozenHeader"
              class="dashboard-widget-placeholder__table-frozen-row is-header"
              :style="{
                width: `${tableMinWidth}px`,
                minWidth: `${tableMinWidth}px`,
                background: tableHeaderSurfaceBackground,
                backgroundAttachment: tableStickyBackgroundAttachment,
              }"
            >
              <div
                v-if="tableShowIndex"
                class="dashboard-widget-placeholder__table-frozen-cell is-index is-freeze"
              >
                #
              </div>
              <div
                v-for="(col, colIndex) in tableResult.columns"
                :key="col.fieldId"
                class="dashboard-widget-placeholder__table-frozen-cell"
                :class="{
                  'is-freeze': colIndex === 0,
                  'is-freeze-after-index': tableShowIndex && colIndex === 0,
                }"
                :style="{
                  width: `${tableColumnWidthPx(col.fieldType, col)}px`,
                  flex: `0 0 ${tableColumnWidthPx(col.fieldType, col)}px`,
                }"
              >
                {{ col.fieldName }}
              </div>
            </div>
            <table
              class="dashboard-widget-placeholder__table"
              :class="{
                'is-bordered': tableShowBorder,
                'is-zebra': tableZebra,
                'is-indexed': tableShowIndex,
                'is-wrapped': tableTextOverflowEffective === 'wrap',
                'is-freeze-first': tableFreezeActive,
                'is-fit': tableColumnWidth === 'fit',
                'has-subform-header': tableHasEmbeddedSubforms,
                'has-leading-subform':
                  tableHasEmbeddedSubforms && tableResult.columns[0]?.fieldType === 'subform',
              }"
              :style="{
                width: tableColumnWidth === 'fit' ? '100%' : `${tableMinWidth}px`,
                minWidth: tableColumnWidth === 'fit' ? undefined : `${tableMinWidth}px`,
              }"
            >
              <colgroup>
                <col v-if="tableShowIndex" class="dashboard-widget-placeholder__table-col-index" />
                <col
                  v-for="col in tableLeafColumns"
                  :key="col.parentId ? `${col.parentId}.${col.fieldId}` : col.fieldId"
                  :style="
                    tableColumnWidth === 'fit'
                      ? undefined
                      : { width: `${tableColumnWidthPx(col.fieldType, col)}px` }
                  "
                />
              </colgroup>
              <thead v-if="tableUseNativeHeader">
                <tr>
                  <th
                    v-if="tableShowIndex"
                    :rowspan="tableHasEmbeddedSubforms ? 2 : 1"
                    :class="{
                      'is-freeze-cell': tableFreezeActive,
                      'is-freeze-index': tableFreezeActive,
                    }"
                  >
                    #
                  </th>
                  <template v-for="col in tableResult.columns" :key="col.fieldId">
                    <th
                      v-if="col.fieldType === 'subform'"
                      class="is-subform-group"
                      :class="{
                        'is-freeze-cell': isTableFreezeColumn(col.fieldId),
                        'is-freeze-after-index': tableShowIndex && isTableFreezeColumn(col.fieldId),
                      }"
                      :colspan="Math.max(1, col.children?.length ?? 1)"
                    >
                      {{ col.fieldName }}
                    </th>
                    <th
                      v-else
                      :rowspan="tableHasEmbeddedSubforms ? 2 : 1"
                      :class="{
                        'is-freeze-cell': isTableFreezeColumn(col.fieldId),
                        'is-freeze-after-index': tableShowIndex && isTableFreezeColumn(col.fieldId),
                      }"
                    >
                      {{ col.fieldName }}
                    </th>
                  </template>
                </tr>
                <tr v-if="tableHasEmbeddedSubforms">
                  <template v-for="col in tableResult.columns" :key="`${col.fieldId}-children`">
                    <template v-if="col.fieldType === 'subform'">
                      <th
                        v-for="(child, childIndex) in col.children?.length
                          ? col.children
                          : [{ fieldId: '__empty', fieldName: '—', fieldType: 'text' }]"
                        :key="`${col.fieldId}.${child.fieldId}`"
                        class="is-subform-child"
                        :class="{
                          'is-freeze-cell': isTableFreezeColumn(col.fieldId) && childIndex === 0,
                          'is-freeze-after-index':
                            tableShowIndex && isTableFreezeColumn(col.fieldId) && childIndex === 0,
                        }"
                      >
                        {{ child.fieldName }}
                      </th>
                    </template>
                  </template>
                </tr>
              </thead>
              <tbody>
                <tr
                  v-if="tableVirtualEnabled && tableVirtualRange.offsetY > 0"
                  class="dashboard-widget-placeholder__table-pad-row"
                  aria-hidden="true"
                >
                  <td
                    :colspan="Math.max(1, tableColCount)"
                    :style="{ height: `${tableVirtualRange.offsetY}px` }"
                  />
                </tr>
                <tr
                  v-for="item in tableExpandedBodyRows"
                  :key="item.key"
                  :class="{ 'is-zebra-row': item.zebra }"
                >
                  <td
                    v-if="tableShowIndex && item.isFirstLine"
                    class="is-master-cell"
                    :class="{
                      'is-freeze-cell': tableFreezeActive,
                      'is-freeze-index': tableFreezeActive,
                    }"
                    :rowspan="item.rowSpan > 1 ? item.rowSpan : undefined"
                  >
                    {{ item.masterIndex + 1 }}
                  </td>
                  <template
                    v-for="leaf in tableLeafColumns"
                    :key="`${item.key}-${leaf.parentId || ''}.${leaf.fieldId}`"
                  >
                    <td
                      v-if="!leaf.parentId ? item.isFirstLine : true"
                      :rowspan="!leaf.parentId && item.rowSpan > 1 ? item.rowSpan : undefined"
                      :class="{
                        'is-master-cell': !leaf.parentId,
                        'is-subform-leaf': Boolean(leaf.parentId),
                        'is-freeze-cell': isTableFreezeLeaf(leaf),
                        'is-freeze-after-index': tableShowIndex && isTableFreezeLeaf(leaf),
                      }"
                    >
                      {{ formatTableLeafCell(item.row, leaf, item.lineIndex) }}
                    </td>
                  </template>
                </tr>
                <tr
                  v-if="tableVirtualEnabled && tableVirtualRange.padBottom > 0"
                  class="dashboard-widget-placeholder__table-pad-row"
                  aria-hidden="true"
                >
                  <td
                    :colspan="Math.max(1, tableColCount)"
                    :style="{ height: `${tableVirtualRange.padBottom}px` }"
                  />
                </tr>
              </tbody>
              <tfoot
                v-if="tableShowSummary && tableResult.rows.length && !tableUseFrozenFooter"
                :style="{
                  background: tableFooterBackground,
                  backgroundAttachment: tableStickyBackgroundAttachment,
                }"
              >
                <tr>
                  <td
                    v-if="tableShowIndex"
                    :class="{
                      'is-freeze-cell': tableFreezeActive,
                      'is-freeze-index': tableFreezeActive,
                    }"
                  >
                    合计
                  </td>
                  <td
                    v-for="(cell, cellIndex) in tableSummaryCells"
                    :key="cell.fieldId"
                    :colspan="cell.colspan > 1 ? cell.colspan : undefined"
                    :class="{
                      'is-freeze-cell': tableFreezeActive && cellIndex === 0,
                      'is-freeze-after-index':
                        tableShowIndex && tableFreezeActive && cellIndex === 0,
                    }"
                  >
                    {{ cell.text }}
                  </td>
                </tr>
              </tfoot>
            </table>
            <div
              v-if="tableUseFrozenFooter"
              class="dashboard-widget-placeholder__table-frozen-row is-footer"
              :style="{
                width: `${tableMinWidth}px`,
                minWidth: `${tableMinWidth}px`,
                background: tableFooterBackground,
                backgroundAttachment: tableStickyBackgroundAttachment,
              }"
            >
              <div
                v-if="tableShowIndex"
                class="dashboard-widget-placeholder__table-frozen-cell is-index is-freeze"
              >
                合计
              </div>
              <div
                v-for="(cell, index) in tableSummaryCells"
                :key="cell.fieldId"
                class="dashboard-widget-placeholder__table-frozen-cell"
                :class="{
                  'is-freeze': index === 0,
                  'is-freeze-after-index': tableShowIndex && index === 0,
                }"
                :style="{
                  width: `${tableColumnWidthPx(cell.leaf?.fieldType ?? 'text', cell.leaf)}px`,
                  flex: `0 0 ${tableColumnWidthPx(cell.leaf?.fieldType ?? 'text', cell.leaf)}px`,
                }"
              >
                {{ cell.text }}
              </div>
            </div>
            <div
              v-if="useTablePaging && tablePagedLoading"
              class="dashboard-widget-placeholder__table-loadmore"
            >
              <span>加载中...</span>
            </div>
            <div
              v-if="useTablePaging && tablePagedError"
              class="dashboard-widget-placeholder__table-loadmore"
            >
              {{ tablePagedError }}
            </div>
          </div>
        </div>
        <div v-else class="dashboard-widget-placeholder__empty">
          {{
            formQueryLoading || tablePagedLoading
              ? '加载中...'
              : tablePagedError
                ? tablePagedError
                : !hasTableDisplayFields
                  ? showConfigHints
                    ? '请先选择展示字段'
                    : '暂无数据'
                  : formQueryError || (isServerBound ? serverBoundEmptyText : '暂无数据')
          }}
        </div>
      </template>

      <template v-else-if="widget.widgetType === 'filter'">
        <DashboardFilterControl
          :widget="widget"
          :widgets="pageWidgets"
          :runtime="filterRuntime"
          :resolve-dataset-id="toRuntimeDatasetId"
          :system-app-id="systemAppId"
          :dashboard-column-id="dashboardColumnId"
          :data-query-mode="dataQueryMode"
          :query-refresh-sec="queryRefreshSec"
          :style="{ color: styleColor('fontColor', '#303847') }"
          @change="emit('filterChange', $event)"
        />
      </template>

      <template v-else-if="widget.widgetType === 'progress'">
        <div
          v-if="progressItems.length"
          class="dashboard-widget-placeholder__progress-wrap"
          :style="{
            '--dashboard-progress-surface': progressSurface,
            color: progressFontColor,
          }"
        >
          <template v-if="progressType === 'ring'">
            <div
              class="dashboard-widget-placeholder__progress-ring-grid"
              :class="{ 'is-single': progressItems.length === 1 }"
            >
              <div
                v-for="(item, index) in progressItems"
                :key="`${item.name}-${item.currentFieldName}-${index}`"
                class="dashboard-widget-placeholder__progress-ring-layout"
              >
                <div class="dashboard-widget-placeholder__progress-ring-box">
                  <div
                    class="dashboard-widget-placeholder__progress-ring"
                    :style="{
                      background: `conic-gradient(${progressFillColor(index, item)} ${progressPercentWidth(item)}, ${progressTrackColor} 0)`,
                    }"
                  >
                    <div
                      class="dashboard-widget-placeholder__progress-ring-inner"
                      :style="{ color: progressFontColor }"
                    >
                      <strong
                        v-if="progressShowPercent"
                        :class="{ 'is-over': progressIsOver(item) }"
                      >
                        {{ formatProgressPercent(item.percent) }}
                      </strong>
                    </div>
                  </div>
                </div>
                <div
                  class="dashboard-widget-placeholder__progress-detail"
                  :style="{ color: progressFontColor }"
                >
                  <div v-if="item.name" class="dashboard-widget-placeholder__progress-title">
                    {{ item.name }}
                  </div>
                  <div
                    v-if="progressShowCurrent"
                    class="dashboard-widget-placeholder__progress-meta"
                  >
                    <span>当前值</span>
                    <strong>
                      {{ formatProgressValue(item.current, item.currentCalculation) }}
                    </strong>
                  </div>
                  <div
                    v-if="progressShowTarget"
                    class="dashboard-widget-placeholder__progress-meta"
                  >
                    <span>目标值</span>
                    <strong>
                      {{ formatProgressValue(item.target, item.targetCalculation, 'target') }}
                    </strong>
                  </div>
                </div>
              </div>
            </div>
          </template>
          <template v-else>
            <div
              v-for="(item, index) in progressItems"
              :key="`${item.name}-${item.currentFieldName}-${index}`"
              class="dashboard-widget-placeholder__progress-item"
            >
              <div
                v-if="item.name"
                class="dashboard-widget-placeholder__progress-title"
                :style="{ color: progressFontColor }"
              >
                {{ item.name }}
              </div>
              <div
                class="dashboard-widget-placeholder__progress"
                :style="{ background: progressTrackColor }"
              >
                <span
                  class="dashboard-widget-placeholder__progress-bar"
                  :style="{
                    width: progressPercentWidth(item),
                    background: progressFillColor(index, item),
                  }"
                />
              </div>
              <div
                class="dashboard-widget-placeholder__progress-meta"
                :style="{ color: progressFontColor }"
              >
                <span>
                  <template v-if="progressShowCurrent">
                    {{ formatProgressValue(item.current, item.currentCalculation) }}
                  </template>
                  <template v-if="progressShowCurrent && progressShowTarget">/</template>
                  <template v-if="progressShowTarget">
                    {{ formatProgressValue(item.target, item.targetCalculation, 'target') }}
                  </template>
                </span>
                <strong v-if="progressShowPercent" :class="{ 'is-over': progressIsOver(item) }">
                  {{ formatProgressPercent(item.percent) }}
                </strong>
              </div>
            </div>
          </template>
          <p v-if="progressTruncated" class="dashboard-widget-placeholder__progress-more">
            已显示 {{ progressItems.length }} / {{ progressTotalCount }} 条
          </p>
        </div>
        <div v-else class="dashboard-widget-placeholder__empty">
          {{ formAggregateBusyText || '暂无进度数据' }}
        </div>
      </template>

      <template v-else-if="widget.widgetType === 'ranking'">
        <div
          v-if="rankingResult && rankingResult.length"
          class="dashboard-widget-placeholder__ranking-view"
        >
          <template v-if="rankingStyle === 'podium'">
            <div class="dashboard-widget-placeholder__ranking-podium">
              <article
                v-for="item in rankingTopItems"
                :key="`${item.rank}-${item.label}`"
                class="dashboard-widget-placeholder__ranking-podium-item"
                :class="`is-rank-${item.rank}`"
              >
                <span class="dashboard-widget-placeholder__ranking-podium-rank">
                  {{ item.rank }}
                </span>
                <strong class="dashboard-widget-placeholder__ranking-podium-label">
                  {{ item.label }}
                </strong>
                <span
                  v-if="rankingShowValue"
                  class="dashboard-widget-placeholder__ranking-podium-value"
                >
                  {{ formatChartValue(item.value, rankingFormatOptions) }}
                </span>
              </article>
            </div>
            <ol
              v-if="rankingRestItems.length"
              class="dashboard-widget-placeholder__ranking dashboard-widget-placeholder__ranking--podium-rest"
              :class="{ 'is-divided': rankingShowDivider }"
            >
              <li
                v-for="item in rankingRestItems"
                :key="`${item.rank}-${item.label}`"
                :style="{ minHeight: `${rankingRowHeight}px` }"
              >
                <span class="dashboard-widget-placeholder__rank is-number">{{ item.rank }}</span>
                <span
                  class="dashboard-widget-placeholder__rank-label"
                  :style="{ color: chartFontColor }"
                >
                  {{ item.label }}
                </span>
                <span v-if="rankingShowValue" class="dashboard-widget-placeholder__rank-value">
                  {{ formatChartValue(item.value, rankingFormatOptions) }}
                </span>
              </li>
            </ol>
          </template>

          <ol
            v-else
            ref="rankingListRef"
            class="dashboard-widget-placeholder__ranking"
            :class="{
              'is-divided': rankingShowDivider,
              'is-bar': rankingStyle === 'bar',
              'is-value-hidden': rankingStyle === 'bar' && !rankingShowValue,
            }"
            :style="rankingBarGridStyle"
          >
            <li
              v-for="item in rankingResult"
              :key="`${item.rank}-${item.label}`"
              :class="{ 'with-bar': rankingStyle === 'bar' }"
              :style="{ minHeight: `${rankingRowHeight}px` }"
            >
              <span
                class="dashboard-widget-placeholder__rank"
                :class="{
                  'is-badge': rankingStyle === 'list',
                  'is-top': rankingStyle === 'bar' && item.rank <= 3,
                }"
              >
                {{ item.rank }}
              </span>
              <span
                class="dashboard-widget-placeholder__rank-label"
                :style="{ color: chartFontColor }"
              >
                {{ item.label }}
              </span>
              <span
                v-if="rankingStyle === 'bar'"
                class="dashboard-widget-placeholder__rank-bar"
                :class="`is-${rankingBarScale.polarity}`"
              >
                <i
                  v-if="rankingBarLayout(item.value).draw"
                  class="dashboard-widget-placeholder__rank-bar-fill"
                  :class="`is-${rankingBarLayout(item.value).origin}`"
                  :style="{
                    width: `${rankingBarLayout(item.value).widthPercent}%`,
                    background: chartSeriesColor(item.rank - 1),
                  }"
                />
              </span>
              <span
                v-if="rankingShowValue"
                class="dashboard-widget-placeholder__rank-value"
                :style="{ color: chartFontColor }"
              >
                {{ formatChartValue(item.value, rankingFormatOptions) }}
              </span>
            </li>
            <li
              v-if="rankingStyle === 'bar' && rankingBarAxisMarks.show"
              class="with-bar is-axis"
              aria-hidden="true"
            >
              <span class="dashboard-widget-placeholder__rank-axis">
                <span
                  v-if="rankingBarAxisMarks.negative"
                  class="dashboard-widget-placeholder__rank-axis-mark is-negative"
                >
                  −
                </span>
                <span
                  class="dashboard-widget-placeholder__rank-axis-mark is-zero"
                  :class="`is-${rankingBarAxisMarks.zero}`"
                >
                  0
                </span>
                <span
                  v-if="rankingBarAxisMarks.positive"
                  class="dashboard-widget-placeholder__rank-axis-mark is-positive"
                >
                  +
                </span>
              </span>
            </li>
          </ol>
        </div>
        <div v-else class="dashboard-widget-placeholder__empty">
          {{ formAggregateBusyText || '暂无排行数据' }}
        </div>
      </template>

      <template v-else>
        <div
          v-if="chartReady"
          class="dashboard-widget-placeholder__chart-wrap"
          :class="{
            'has-pie-side-legend': showSidePieLegend,
            'is-pie-legend-left': showSidePieLegend && legendPosition === 'left',
          }"
        >
          <span
            v-if="yAxisTitle"
            class="dashboard-widget-placeholder__chart-axis-title dashboard-widget-placeholder__chart-axis-title--y"
          >
            {{ yAxisTitle }}
          </span>
          <span
            v-if="xAxisTitle"
            class="dashboard-widget-placeholder__chart-axis-title dashboard-widget-placeholder__chart-axis-title--x"
          >
            {{ xAxisTitle }}
          </span>
          <div ref="domRef" class="dashboard-widget-placeholder__chart" />
          <div
            v-if="showInlineBarLegend"
            class="dashboard-widget-placeholder__bar-legend"
            data-widget-action="1"
            @pointerdown.stop
            @wheel.stop
          >
            <span
              v-for="(label, index) in barLegendItems"
              :key="`${label}-${index}`"
              class="dashboard-widget-placeholder__bar-legend-item"
              :style="{ color: chartFontColor }"
            >
              <i :style="{ background: chartSeriesColor(index) }" />
              {{ label }}
            </span>
          </div>
          <div
            v-if="showInlineBarRightLegend"
            class="dashboard-widget-placeholder__bar-right-legend"
            :style="{ width: `${barRightLegendSideWidth}px` }"
            data-widget-action="1"
            @pointerdown.stop
            @wheel.stop
          >
            <span
              v-for="(label, index) in barLegendItems"
              :key="`${label}-${index}`"
              class="dashboard-widget-placeholder__bar-legend-item"
              :style="{ color: chartFontColor }"
            >
              <i :style="{ background: chartSeriesColor(index) }" />
              {{ label }}
            </span>
          </div>
          <div
            v-if="showInlineLineLegend"
            class="dashboard-widget-placeholder__right-legend"
            data-widget-action="1"
            @pointerdown.stop
            @wheel.stop
          >
            <span
              v-for="(label, index) in lineLegendItems"
              :key="`${label}-${index}`"
              class="dashboard-widget-placeholder__right-legend-item"
            >
              <i :style="{ background: chartSeriesColor(index) }" />
              {{ label }}
            </span>
          </div>
          <div
            v-if="showSidePieLegend"
            class="dashboard-widget-placeholder__pie-side-legend"
            :class="{
              'is-left': legendPosition === 'left',
              'is-right': legendPosition === 'right',
            }"
            data-widget-action="1"
            @pointerdown.stop
            @wheel.stop
          >
            <span
              v-for="(label, index) in pieSideLegendItems"
              :key="`${label}-${index}`"
              class="dashboard-widget-placeholder__pie-side-legend-item"
              :style="{ color: chartFontColor }"
            >
              <i :style="{ background: chartSeriesColor(index) }" />
              {{ label }}
            </span>
          </div>
          <div
            v-if="showInlinePieLegend"
            class="dashboard-widget-placeholder__bar-legend"
            data-widget-action="1"
            @pointerdown.stop
            @wheel.stop
          >
            <span
              v-for="(label, index) in pieLegendItems"
              :key="`${label}-${index}`"
              class="dashboard-widget-placeholder__bar-legend-item dashboard-widget-placeholder__pie-legend-item"
              :style="{ color: chartFontColor }"
            >
              <i :style="{ background: chartSeriesColor(index) }" />
              {{ label }}
            </span>
          </div>
        </div>
        <div v-else class="dashboard-widget-placeholder__empty">{{ chartEmptyMessage }}</div>
      </template>
    </div>
    <footer v-if="dataFactoryUpdatedText" class="dashboard-widget-placeholder__data-updated">
      {{ dataFactoryUpdatedText }}
    </footer>
  </article>
</template>

<style scoped lang="scss">
.dashboard-widget-placeholder {
  display: flex;
  flex-direction: column;
  width: 100%;
  height: 100%;
  padding: 12px;
  border: 1px solid var(--el-border-color);
  border-radius: inherit;
  background: var(--el-bg-color);
  overflow: visible;
  transition:
    border-color 0.16s ease,
    box-shadow 0.16s ease;
}

.dashboard-widget-placeholder.is-selected {
  border-color: var(--el-color-primary);
  box-shadow: 0 0 0 2px rgb(64 158 255 / 16%);
}

.dashboard-widget-placeholder.is-text {
  padding: 0;
  border: none;
  background: transparent;
  box-shadow: none;
}

.dashboard-widget-placeholder.is-text.is-selected {
  /* 选中反馈交给上方操作条与缩放角标，避免再套一层描边 */
  border: none;
  box-shadow: none;
}

.dashboard-widget-placeholder__header {
  display: flex;
  align-items: center;
  gap: 8px;
  min-width: 0;
  min-height: 26px;
  padding: 0;
  background: transparent;
}

.dashboard-widget-placeholder.is-readonly .dashboard-widget-placeholder__header {
  padding-right: 0;
}

.dashboard-widget-placeholder__title {
  min-width: 0;
  flex: 1;
  font-size: 13px;
  font-weight: 900;
  color: var(--dashboard-widget-title-color, var(--el-text-color-primary));
  white-space: nowrap;
  text-overflow: ellipsis;
  overflow: hidden;
  text-align: left;
}

.dashboard-widget-placeholder__type {
  flex: none;
  font-size: 12px;
  font-weight: 800;
  color: var(--dashboard-widget-type-color, var(--el-text-color-secondary));
  white-space: nowrap;
}

.dashboard-widget-placeholder__body {
  flex: 1;
  min-height: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 8px 0 0;
}

.dashboard-widget-placeholder__body.is-table,
.dashboard-widget-placeholder__body.is-progress {
  align-items: stretch;
  justify-content: flex-start;
  flex-direction: column;
}

.dashboard-widget-placeholder__body.is-filter {
  align-items: stretch;
  justify-content: flex-start;
  padding-top: 4px;
}

.dashboard-widget-placeholder__body.has-kept-note {
  flex-direction: column;
  align-items: stretch;

  > .dashboard-widget-placeholder__table-loadmore {
    padding: 0 0 4px;
    text-align: center;
  }
}

.dashboard-widget-placeholder__data-updated {
  flex: none;
  padding-top: 4px;
  font-size: 12px;
  line-height: 16px;
  color: #9aa3b0;
  text-align: right;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.dashboard-widget-placeholder.is-text .dashboard-widget-placeholder__body {
  padding-top: 0;
}

.dashboard-widget-placeholder__text {
  margin: 0;
  font-size: 14px;
  line-height: 1.5;
  color: var(--el-text-color-regular);
  white-space: pre-wrap;
  word-break: break-word;
  overflow: hidden;
  border: none !important;
}

.dashboard-widget-placeholder__clock {
  margin: 0;
  line-height: 1.35;
  letter-spacing: 0.02em;
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  border: none !important;
}

.dashboard-widget-placeholder__counter {
  min-height: 0;
}

.dashboard-widget-placeholder__counter-primary {
  display: inline-flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 6px;
  font-variant-numeric: tabular-nums;
}

.dashboard-widget-placeholder__counter-secondary {
  font-weight: 500;
}

.dashboard-widget-placeholder__counter-hint {
  opacity: 0.92;
}

.dashboard-widget-placeholder__metric {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: center;
  box-sizing: border-box;
  gap: 16px 24px;
  width: 100%;
  max-width: 100%;
  min-width: 0;
  padding: 8px 12px;
  border-radius: 8px;
  font-weight: 600;
  color: var(--el-color-primary);
}

.dashboard-widget-placeholder__metric-item {
  display: flex;
  max-width: 100%;
  min-width: 0;
  flex-direction: column;
  align-items: center;
  gap: 4px;
}

.dashboard-widget-placeholder__metric-item-label {
  max-width: 100%;
  overflow: hidden;
  color: color-mix(in srgb, var(--metric-label-color, #303847) 58%, transparent);
  font-size: 12px;
  font-weight: 800;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.dashboard-widget-placeholder__metric-value {
  display: flex;
  align-items: baseline;
  justify-content: center;
  gap: 4px;
  width: 100%;
  max-width: 100%;
  min-width: 0;
  overflow: hidden;
  color: inherit;
  font-size: var(--metric-value-size, 30px);
  font-weight: 600;
  line-height: 1.1;
}

.dashboard-widget-placeholder__metric-figure {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.dashboard-widget-placeholder__metric-change {
  font-size: 12px;
  font-weight: 700;
  opacity: 0.88;

  &.is-up {
    color: var(--el-color-success);
  }

  &.is-down {
    color: var(--el-color-danger);
  }
}

.dashboard-widget-placeholder__metric-affix {
  color: inherit;
  font-size: 0.55em;
  font-weight: 500;
  opacity: 0.8;
}

.dashboard-widget-placeholder__progress-wrap {
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: 8px;
  width: 100%;
  min-height: 0;
  max-height: 100%;
  overflow: auto;
}

.dashboard-widget-placeholder__progress-item {
  display: grid;
  flex: none;
  gap: 6px;
}

.dashboard-widget-placeholder__progress-more {
  flex: none;
  margin: 0;
  padding-top: 2px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.dashboard-widget-placeholder__progress-title {
  overflow: hidden;
  color: inherit;
  font-size: 13px;
  font-weight: 800;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.dashboard-widget-placeholder__progress-meta {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  font-size: 12px;
  color: inherit;

  span,
  strong {
    color: inherit;
  }

  strong {
    font-size: 16px;
  }
}

.dashboard-widget-placeholder__progress {
  width: 100%;
  height: 10px;
  border-radius: 999px;
  background: var(--el-fill-color);
  overflow: hidden;
}

.dashboard-widget-placeholder__progress-bar {
  display: block;
  height: 100%;
  background: var(--el-color-success);
}

.dashboard-widget-placeholder__progress-ring-layout {
  display: grid;
  grid-template-columns: minmax(96px, 116px) minmax(0, 1fr);
  align-items: center;
  gap: 14px;
  min-width: 0;
}

.dashboard-widget-placeholder__progress-ring-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
  gap: 12px;
  width: 100%;
}

.dashboard-widget-placeholder__progress-ring-grid.is-single {
  grid-template-columns: minmax(0, 1fr);
}

.dashboard-widget-placeholder__progress-ring-box {
  position: relative;
  display: grid;
  place-items: center;
}

.dashboard-widget-placeholder__progress-ring {
  display: grid;
  place-items: center;
  width: min(110px, 100%);
  aspect-ratio: 1;
  border-radius: 50%;
}

.dashboard-widget-placeholder__progress-ring-inner {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 72%;
  height: 72%;
  flex-direction: column;
  gap: 4px;
  border-radius: 50%;
  background: var(--dashboard-progress-surface, var(--el-bg-color));
  text-align: center;
}

.dashboard-widget-placeholder__progress-ring-inner strong {
  font-size: 20px;
  font-weight: 900;
}

.dashboard-widget-placeholder__progress-ring-inner strong.is-over,
.dashboard-widget-placeholder__progress-meta strong.is-over {
  color: var(--el-color-warning);
}

.dashboard-widget-placeholder__progress-detail {
  display: grid;
  min-width: 0;
  gap: 8px;
}

.dashboard-widget-placeholder__ranking {
  width: 100%;
  height: auto;
  max-height: 100%;
  align-self: flex-start;
  align-content: start;
  margin: 0;
  padding: 0;
  overflow: auto;
  list-style: none;
  display: grid;
  gap: 8px;

  li {
    display: grid;
    grid-template-columns: 22px minmax(0, 1fr) auto;
    grid-template-areas: 'rank name value';
    align-items: center;
    gap: 8px;
    padding: 0;
    font-size: 12px;
    font-weight: 800;
  }

  li.with-bar {
    grid-template-areas:
      'rank name value'
      'rank bar value';
  }
}

.dashboard-widget-placeholder__ranking.is-bar li.with-bar {
  grid-template-columns: 22px minmax(0, 1fr) var(--ranking-value-width, max-content);
}

.dashboard-widget-placeholder__ranking.is-bar.is-value-hidden li.with-bar {
  grid-template-columns: 22px minmax(0, 1fr);
  grid-template-areas:
    'rank name'
    'rank bar';
}

.dashboard-widget-placeholder__ranking.is-bar li.with-bar.is-axis {
  grid-template-areas: 'rank bar value';
  min-height: 16px;
}

.dashboard-widget-placeholder__ranking.is-bar.is-value-hidden li.with-bar.is-axis {
  grid-template-areas: 'rank bar';
}

.dashboard-widget-placeholder__ranking.is-divided li + li {
  padding-top: 8px;
  border-top: 1px solid var(--el-border-color-extra-light);
}

.dashboard-widget-placeholder__rank {
  color: var(--el-text-color-secondary);
  grid-area: rank;
  display: grid;
  place-items: center;
  width: 22px;
  height: 22px;
  border-radius: 50%;
  background: var(--el-fill-color-light);
}

.dashboard-widget-placeholder__rank.is-badge {
  border-radius: 6px;
}

.dashboard-widget-placeholder__rank.is-number {
  width: auto;
  height: auto;
  border-radius: 0;
  background: transparent;
}

.dashboard-widget-placeholder__rank.is-top {
  color: #fff;
  background: var(--el-color-primary);
}

.dashboard-widget-placeholder__rank-label {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  grid-area: name;
  color: var(--el-text-color-primary);
}

.dashboard-widget-placeholder__rank-bar {
  position: relative;
  grid-area: bar;
  width: 100%;
  height: 6px;
  border-radius: 999px;
  background: var(--el-fill-color);
  overflow: visible;
}

.dashboard-widget-placeholder__rank-bar.is-mixed::before {
  content: '';
  position: absolute;
  top: -3px;
  bottom: -3px;
  left: 50%;
  z-index: 1;
  width: 1px;
  background: rgb(48 56 71 / 22%);
  transform: translateX(-50%);
}

.dashboard-widget-placeholder__rank-bar-fill {
  position: absolute;
  top: 0;
  display: block;
  height: 100%;
  border-radius: 999px;
}

.dashboard-widget-placeholder__rank-bar-fill.is-start {
  left: 0;
}

.dashboard-widget-placeholder__rank-bar-fill.is-end {
  right: 0;
}

.dashboard-widget-placeholder__rank-bar-fill.is-center-positive {
  left: 50%;
}

.dashboard-widget-placeholder__rank-bar-fill.is-center-negative {
  right: 50%;
}

.dashboard-widget-placeholder__rank-axis {
  position: relative;
  grid-area: bar;
  height: 14px;
  color: var(--el-text-color-secondary);
  font-size: 10px;
  font-weight: 800;
  line-height: 14px;
}

.dashboard-widget-placeholder__rank-axis-mark {
  position: absolute;
  top: 0;
}

.dashboard-widget-placeholder__rank-axis-mark.is-negative,
.dashboard-widget-placeholder__rank-axis-mark.is-zero.is-start {
  left: 0;
}

.dashboard-widget-placeholder__rank-axis-mark.is-positive,
.dashboard-widget-placeholder__rank-axis-mark.is-zero.is-end {
  right: 0;
}

.dashboard-widget-placeholder__rank-axis-mark.is-zero.is-center {
  left: 50%;
  transform: translateX(-50%);
}

.dashboard-widget-placeholder__rank-value {
  grid-area: value;
  width: 100%;
  font-weight: 900;
  color: var(--el-text-color-primary);
  text-align: right;
  white-space: nowrap;
}

.dashboard-widget-placeholder__ranking-view {
  width: 100%;
  min-height: 0;
  max-height: 100%;
  align-self: flex-start;
  display: flex;
  flex-direction: column;
  gap: 12px;
  overflow: auto;
}

.dashboard-widget-placeholder__ranking-podium {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  align-items: end;
  gap: 8px;
}

.dashboard-widget-placeholder__ranking-podium-item {
  display: flex;
  min-width: 0;
  min-height: 84px;
  flex-direction: column;
  align-items: center;
  justify-content: flex-end;
  gap: 6px;
  padding: 12px 8px 10px;
  border: 1px solid transparent;
  border-radius: 10px;
  box-shadow: inset 0 1px 0 rgb(255 255 255 / 55%);
}

/* 第 1 名：金色 — 暖金底 + 深琥珀字，徽章最醒目 */
.dashboard-widget-placeholder__ranking-podium-item.is-rank-1 {
  grid-column: 2;
  grid-row: 1;
  min-height: 132px;
  gap: 8px;
  border-color: #e2b84a;
  background: linear-gradient(165deg, #fff9eb 0%, #f7e2a8 58%, #f0d07a 100%);
}

.dashboard-widget-placeholder__ranking-podium-item.is-rank-1
  .dashboard-widget-placeholder__ranking-podium-rank {
  width: 34px;
  height: 34px;
  font-size: 16px;
  color: #fffdf5;
  background: linear-gradient(145deg, #f2c94c 0%, #c8920e 100%);
  box-shadow:
    0 2px 6px rgb(168 120 12 / 28%),
    inset 0 1px 0 rgb(255 255 255 / 35%);
}

.dashboard-widget-placeholder__ranking-podium-item.is-rank-1
  .dashboard-widget-placeholder__ranking-podium-label {
  color: #8a6410;
  font-size: 14px;
  font-weight: 700;
}

.dashboard-widget-placeholder__ranking-podium-item.is-rank-1
  .dashboard-widget-placeholder__ranking-podium-value {
  color: #5c4208;
  font-size: 17px;
  font-weight: 800;
  letter-spacing: -0.02em;
}

/* 第 2 名：银色 — 冷灰银底，字色偏石板，弱于金牌 */
.dashboard-widget-placeholder__ranking-podium-item.is-rank-2 {
  grid-column: 1;
  grid-row: 1;
  min-height: 108px;
  border-color: #b7c0cc;
  background: linear-gradient(165deg, #f7f9fb 0%, #e6ebf1 55%, #d5dde6 100%);
}

.dashboard-widget-placeholder__ranking-podium-item.is-rank-2
  .dashboard-widget-placeholder__ranking-podium-rank {
  color: #fff;
  background: linear-gradient(145deg, #c5ced8 0%, #7b8796 100%);
  box-shadow:
    0 2px 5px rgb(71 85 105 / 22%),
    inset 0 1px 0 rgb(255 255 255 / 40%);
}

.dashboard-widget-placeholder__ranking-podium-item.is-rank-2
  .dashboard-widget-placeholder__ranking-podium-label {
  color: #5b6573;
  font-size: 13px;
  font-weight: 600;
}

.dashboard-widget-placeholder__ranking-podium-item.is-rank-2
  .dashboard-widget-placeholder__ranking-podium-value {
  color: #334155;
  font-size: 15px;
  font-weight: 800;
  letter-spacing: -0.02em;
}

/* 第 3 名：铜色 — 暖铜底，字色偏棕，体量最小 */
.dashboard-widget-placeholder__ranking-podium-item.is-rank-3 {
  grid-column: 3;
  grid-row: 1;
  min-height: 92px;
  border-color: #c9956c;
  background: linear-gradient(165deg, #fcf4ec 0%, #f0d9c2 55%, #e4c09a 100%);
}

.dashboard-widget-placeholder__ranking-podium-item.is-rank-3
  .dashboard-widget-placeholder__ranking-podium-rank {
  color: #fffaf5;
  background: linear-gradient(145deg, #d29a63 0%, #9a5b2f 100%);
  box-shadow:
    0 2px 5px rgb(122 66 30 / 24%),
    inset 0 1px 0 rgb(255 255 255 / 30%);
}

.dashboard-widget-placeholder__ranking-podium-item.is-rank-3
  .dashboard-widget-placeholder__ranking-podium-label {
  color: #8b5428;
  font-size: 12px;
  font-weight: 600;
}

.dashboard-widget-placeholder__ranking-podium-item.is-rank-3
  .dashboard-widget-placeholder__ranking-podium-value {
  color: #6b3a16;
  font-size: 14px;
  font-weight: 800;
  letter-spacing: -0.02em;
}

.dashboard-widget-placeholder__ranking-podium-rank {
  display: grid;
  place-items: center;
  width: 26px;
  height: 26px;
  border-radius: 50%;
  color: #fff;
  font-size: 13px;
  font-weight: 800;
}

.dashboard-widget-placeholder__ranking-podium-label {
  max-width: 100%;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  line-height: 1.2;
  text-align: center;
}

.dashboard-widget-placeholder__ranking-podium-value {
  line-height: 1.15;
  white-space: nowrap;
}

.dashboard-widget-placeholder__ranking--podium-rest {
  max-height: none;
}

.dashboard-widget-placeholder__chart-wrap,
.dashboard-widget-placeholder__chart {
  width: 100%;
  height: 100%;
}

.dashboard-widget-placeholder__chart-wrap {
  position: relative;
  display: flex;
  flex-direction: column;
  min-height: 0;
}

.dashboard-widget-placeholder__chart-wrap.has-pie-side-legend {
  flex-direction: row;
  align-items: stretch;
}

.dashboard-widget-placeholder__chart-wrap.is-pie-legend-left {
  flex-direction: row-reverse;
}

.dashboard-widget-placeholder__chart-wrap.has-pie-side-legend
  > .dashboard-widget-placeholder__chart {
  flex: 1 1 0;
  width: auto;
  min-width: 0;
}

.dashboard-widget-placeholder__chart-axis-title {
  position: absolute;
  z-index: 1;
  color: var(--el-text-color-regular);
  font-size: 12px;
  font-weight: 700;
  line-height: 1.2;
  pointer-events: none;
}

.dashboard-widget-placeholder__chart-axis-title--y {
  top: 4px;
  left: 6px;
}

.dashboard-widget-placeholder__chart-axis-title--x {
  right: 6px;
  bottom: 4px;
}

.dashboard-widget-placeholder__chart {
  display: block;
  flex: 1;
  min-height: 0;
  height: auto;
}

.dashboard-widget-placeholder__bar-legend {
  position: relative;
  z-index: 3;
  display: flex;
  flex: none;
  flex-wrap: wrap;
  align-items: center;
  justify-content: center;
  gap: 6px 14px;
  align-content: center;
  max-height: min(92px, 40%);
  overflow: auto;
  padding: 2px 8px;
}

.dashboard-widget-placeholder__bar-legend-item {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  color: var(--el-text-color-primary);
  font-size: 11px;
  font-weight: 700;
  line-height: 16px;
  white-space: normal;
  overflow-wrap: anywhere;
}

.dashboard-widget-placeholder__bar-legend-item i {
  display: block;
  width: 10px;
  height: 10px;
  flex: none;
  border-radius: 3px;
}

.dashboard-widget-placeholder__bar-right-legend {
  position: absolute;
  top: 4px;
  right: 4px;
  bottom: 4px;
  z-index: 3;
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  justify-content: flex-start;
  gap: 8px;
  overflow: auto;
  padding: 4px 0;
}

.dashboard-widget-placeholder__bar-right-legend .dashboard-widget-placeholder__bar-legend-item i {
  width: 8px;
  height: 8px;
}

.dashboard-widget-placeholder__right-legend {
  position: absolute;
  top: 4px;
  right: 8px;
  left: auto;
  z-index: 3;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: flex-end;
  gap: 6px 14px;
  max-height: 120px;
  max-width: calc(100% - 24px);
  overflow: auto;
  padding: 2px 0 2px 8px;
}

.dashboard-widget-placeholder__right-legend-item {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  color: var(--el-text-color-primary);
  font-size: 11px;
  font-weight: 700;
  line-height: 16px;
  white-space: nowrap;
}

.dashboard-widget-placeholder__right-legend-item i {
  display: block;
  width: 10px;
  height: 10px;
  flex: none;
  border-radius: 50%;
}

.dashboard-widget-placeholder__pie-side-legend {
  position: relative;
  z-index: 3;
  display: flex;
  flex-direction: column;
  justify-content: center;
  align-items: flex-start;
  gap: 6px;
  flex: 0 1 34%;
  min-width: 96px;
  max-width: 40%;
  height: 100%;
  max-height: none;
  overflow: auto;
  padding: 4px 8px;
  box-sizing: border-box;
}

.dashboard-widget-placeholder__pie-side-legend-item {
  display: inline-flex;
  align-items: flex-start;
  gap: 6px;
  max-width: 100%;
  color: var(--el-text-color-primary);
  font-size: 11px;
  font-weight: 700;
  line-height: 15px;
  white-space: normal;
  overflow-wrap: anywhere;
}

.dashboard-widget-placeholder__pie-legend-item {
  white-space: normal;
  overflow-wrap: anywhere;
}

.dashboard-widget-placeholder__pie-side-legend-item i {
  display: block;
  width: 10px;
  height: 10px;
  flex: none;
  margin-top: 2px;
  border-radius: 3px;
}

.dashboard-widget-placeholder__empty {
  display: flex;
  width: 100%;
  min-height: 72px;
  flex: 1;
  align-items: center;
  justify-content: center;
  padding: 16px;
  color: var(--el-text-color-placeholder);
  font-size: 13px;
  font-weight: 600;
  line-height: 1.5;
  text-align: center;
}

.dashboard-widget-placeholder__hint {
  margin: 6px 0 0;
  font-size: 12px;
  line-height: 1.5;
  color: var(--el-text-color-secondary);
}

.dashboard-widget-placeholder__table-wrap {
  display: flex;
  flex-direction: column;
  flex: 1 1 auto;
  // 卡片宽度作为滚动视口，真实表格仍按常规列宽渲染。
  width: 100%;
  max-width: 100%;
  height: auto;
  min-width: 0;
  min-height: 0;
}

.dashboard-widget-placeholder__table-wrap.is-fit {
  width: 100%;
  max-width: 100%;
}

// 滚动视口独立于表格本身：滚动条在表格外侧，边框只跟随真实表格宽度。
.dashboard-widget-placeholder__table-scroll {
  display: flex;
  flex: 1 1 auto;
  flex-direction: column;
  width: 100%;
  min-width: 0;
  min-height: 0;
  max-width: 100%;
  overflow: auto;
  overscroll-behavior: contain;
  scrollbar-gutter: stable;
  touch-action: pan-x pan-y;
  outline: none;
}

.dashboard-widget-placeholder__table-loadmore {
  display: flex;
  flex: none;
  align-items: center;
  justify-content: center;
  padding: 8px 0 10px;
  color: var(--el-text-color-secondary);
  font-size: 12px;
  line-height: 1.4;
}

.dashboard-widget-placeholder__table-wrap.is-fit .dashboard-widget-placeholder__table-scroll {
  width: 100%;
  overflow-x: hidden;
}

// 边框只跟随表格实际宽度，不能画在滚动容器上，否则拉宽卡片会留下延长的上下框线。
// 上下外框画在吸顶 thead / 吸底 tfoot（或冻结行）上，避免滚动后 table 的 border 滚出视口丢失。
.dashboard-widget-placeholder__table-wrap.is-bordered {
  .dashboard-widget-placeholder__table {
    border-top: 0;
    border-bottom: 0;
  }

  .dashboard-widget-placeholder__table-frozen-row.is-header {
    border-top: 2px solid var(--dashboard-table-border-color, var(--el-border-color-lighter));
  }

  .dashboard-widget-placeholder__table-frozen-row.is-footer {
    border-bottom: 2px solid var(--dashboard-table-border-color, var(--el-border-color-lighter));
  }
}

.dashboard-widget-placeholder__table-wrap.is-bordered.has-frozen-header
  .dashboard-widget-placeholder__table {
  border-top: 0;
}

.dashboard-widget-placeholder__table-wrap.is-bordered.has-frozen-footer
  .dashboard-widget-placeholder__table {
  border-bottom: 0;
}

.dashboard-widget-placeholder__table-frozen-row {
  display: flex;
  width: max-content;
  max-width: none;
  box-sizing: border-box;
}

.dashboard-widget-placeholder__table-wrap.is-fit .dashboard-widget-placeholder__table-frozen-row {
  width: 100%;
  min-width: 100%;
}

.dashboard-widget-placeholder__table-frozen-row.is-header {
  position: sticky;
  top: 0;
  z-index: 4;
  flex-shrink: 0;
  background: var(--dashboard-table-header-background, var(--el-bg-color));
  background-attachment: var(--dashboard-table-sticky-attachment, scroll);
}

.dashboard-widget-placeholder__table-frozen-row.is-footer {
  position: sticky;
  bottom: 0;
  z-index: 4;
  flex-shrink: 0;
  font-weight: 700;
  background: var(--dashboard-table-footer-background, var(--el-bg-color));
  background-attachment: var(--dashboard-table-sticky-attachment, scroll);
}

.dashboard-widget-placeholder__table-frozen-cell {
  box-sizing: border-box;
  display: flex;
  flex: 0 0 auto;
  align-items: center;
  justify-content: var(--dashboard-table-justify, flex-start);
  height: var(--dashboard-table-row-height, 32px);
  padding: 6px;
  overflow: hidden;
  font-size: 12px;
  font-weight: 700;
  white-space: nowrap;
  text-align: inherit;
  text-overflow: ellipsis;
}

.dashboard-widget-placeholder__table-frozen-cell.is-index {
  flex: 0 0 42px;
  width: 42px;
  justify-content: center;
  text-align: center;
}

.dashboard-widget-placeholder__table-frozen-cell.is-freeze {
  position: sticky;
  left: 0;
  z-index: 5;
  background: inherit;
}

.dashboard-widget-placeholder__table-frozen-row.is-header .is-freeze {
  background: var(
    --dashboard-table-freeze-column-background,
    var(--dashboard-table-header-cell-background, var(--el-bg-color))
  );
  background-attachment: var(--dashboard-table-sticky-attachment, scroll);
}

.dashboard-widget-placeholder__table-frozen-row.is-footer .is-freeze {
  background: var(
    --dashboard-table-freeze-column-background,
    var(--dashboard-table-footer-cell-background, var(--el-bg-color))
  );
  background-attachment: var(--dashboard-table-sticky-attachment, scroll);
}

/*
 * 透明底：恢复吸顶/吸底；整行用画布同款背景 + fixed（看起来透、实际挡住数据）。
 * 格子保持 transparent，禁止把渐变铺进每个 th/td。
 */
.dashboard-widget-placeholder__table-wrap.is-plot-transparent {
  .dashboard-widget-placeholder__table-frozen-cell:not(.is-freeze) {
    background: transparent;
  }

  .dashboard-widget-placeholder__table th {
    position: sticky;
    top: 0;
    z-index: 1;
    /* 无冻结行时 th 各自 sticky：用 fixed 对齐视口，避免本地渐变单格重复 */
    background: var(--dashboard-table-header-background, var(--el-bg-color));
    background-attachment: var(--dashboard-table-sticky-attachment, scroll);
  }

  .dashboard-widget-placeholder__table tfoot td {
    position: sticky;
    bottom: 0;
    z-index: 1;
    background: var(--dashboard-table-footer-background, var(--el-bg-color));
    background-attachment: var(--dashboard-table-sticky-attachment, scroll);
  }

  .dashboard-widget-placeholder__table.is-freeze-first:not(.has-subform-header).is-indexed
    tbody
    td:first-child,
  .dashboard-widget-placeholder__table.is-freeze-first:not(.has-subform-header).is-indexed
    tbody
    td:nth-child(2),
  .dashboard-widget-placeholder__table.is-freeze-first:not(.has-subform-header):not(.is-indexed)
    tbody
    td:first-child {
    background: var(--dashboard-table-freeze-column-background, transparent);
    background-attachment: var(--dashboard-table-sticky-attachment, scroll);
  }

  .dashboard-widget-placeholder__table.is-zebra.is-freeze-first:not(.has-subform-header).is-indexed
    tbody
    tr.is-zebra-row
    td:first-child,
  .dashboard-widget-placeholder__table.is-zebra.is-freeze-first:not(.has-subform-header).is-indexed
    tbody
    tr.is-zebra-row
    td:nth-child(2),
  .dashboard-widget-placeholder__table.is-zebra.is-freeze-first:not(.has-subform-header):not(
      .is-indexed
    )
    tbody
    tr.is-zebra-row
    td:first-child {
    background: var(
      --dashboard-table-freeze-zebra-background,
      var(--dashboard-table-freeze-column-background, transparent)
    );
    background-attachment: var(--dashboard-table-sticky-attachment, scroll);
  }

  .dashboard-widget-placeholder__table.is-freeze-first.has-subform-header th.is-freeze-cell,
  .dashboard-widget-placeholder__table.is-freeze-first.has-subform-header td.is-freeze-cell {
    background: var(--dashboard-table-freeze-column-background, transparent);
    background-attachment: var(--dashboard-table-sticky-attachment, scroll);
  }

  .dashboard-widget-placeholder__table.is-zebra.is-freeze-first.has-subform-header
    tbody
    tr.is-zebra-row
    td.is-freeze-cell {
    background: var(
      --dashboard-table-freeze-zebra-background,
      var(--dashboard-table-freeze-column-background, transparent)
    );
    background-attachment: var(--dashboard-table-sticky-attachment, scroll);
  }
}

.dashboard-widget-placeholder__table-frozen-cell.is-freeze-after-index {
  left: 42px;
}

.dashboard-widget-placeholder__table-wrap.is-bordered
  .dashboard-widget-placeholder__table-frozen-cell {
  border-right: 2px solid var(--dashboard-table-border-color, var(--el-border-color-lighter));
}

.dashboard-widget-placeholder__table-wrap.is-bordered
  .dashboard-widget-placeholder__table-frozen-cell:first-child {
  border-left: 2px solid var(--dashboard-table-border-color, var(--el-border-color-lighter));
}

.dashboard-widget-placeholder__table-wrap.is-bordered
  .dashboard-widget-placeholder__table-frozen-row.is-header
  .dashboard-widget-placeholder__table-frozen-cell {
  border-bottom: 2px solid var(--dashboard-table-border-color, var(--el-border-color-lighter));
}

.dashboard-widget-placeholder__table-wrap.is-bordered
  .dashboard-widget-placeholder__table-frozen-row.is-footer
  .dashboard-widget-placeholder__table-frozen-cell {
  border-top: 2px solid var(--dashboard-table-border-color, var(--el-border-color-lighter));
}

.dashboard-widget-placeholder__table-wrap.is-bordered
  .dashboard-widget-placeholder__table-frozen-cell.is-freeze:not(.is-index),
.dashboard-widget-placeholder__table-wrap.is-bordered
  .dashboard-widget-placeholder__table-frozen-cell.is-freeze-after-index {
  box-shadow: inset -2px 0 0 0 var(--dashboard-table-border-color, var(--el-border-color-lighter));
}

.dashboard-widget-placeholder__table {
  width: max-content;
  height: auto;
  background: var(--dashboard-table-card-background, var(--el-bg-color));
  border-collapse: separate;
  border-spacing: 0;
  table-layout: fixed;
  font-size: 12px;
  color: inherit;
}

/* 双行表头：第一行吸顶，第二行叠在第一行高度之下（对齐原型） */
.dashboard-widget-placeholder__table.has-subform-header thead th {
  /*
   * 吸顶表头必须用不透明底。
   * --dashboard-table-header-cell-background 在组件透明底时是 transparent，
   * 若用在 sticky th 上，滚动时表体数字会透视到「语文/数学/英语」上。
   */
  background: var(--dashboard-table-header-background, var(--el-bg-color));
  background-attachment: var(--dashboard-table-sticky-attachment, scroll);
  background-clip: border-box;
}

.dashboard-widget-placeholder__table.has-subform-header thead tr:first-child th {
  position: sticky;
  top: 0;
  z-index: 3;
}

.dashboard-widget-placeholder__table.has-subform-header thead th.is-subform-group {
  text-align: center;
  font-weight: 700;
}

.dashboard-widget-placeholder__table.has-subform-header thead th.is-subform-child {
  position: sticky;
  top: var(--dashboard-table-row-height, 32px);
  z-index: 2;
  font-weight: 600;
}

/* 关边框时清分割线，但不改背景（避免再次透视） */
.dashboard-widget-placeholder__table.has-subform-header:not(.is-bordered) thead th.is-subform-group,
.dashboard-widget-placeholder__table.has-subform-header:not(.is-bordered)
  thead
  th.is-subform-child {
  border-color: transparent;
  border-width: 0;
  box-shadow: none;
}

.dashboard-widget-placeholder__table td.is-master-cell {
  vertical-align: middle;
}

.dashboard-widget-placeholder__table td.is-subform-leaf {
  vertical-align: middle;
}

/* 含子表时斑马纹只作用在展开后的可视行；rowspan 主列背景跟首行 */
.dashboard-widget-placeholder__table.has-subform-header.is-zebra
  tbody
  tr.is-zebra-row
  td.is-master-cell {
  background: var(--dashboard-table-zebra-background, var(--el-fill-color-lighter));
}

.dashboard-widget-placeholder__table.is-fit {
  width: 100%;
  min-width: 0;
  max-width: 100%;
  table-layout: fixed;
  box-sizing: border-box;
}

.dashboard-widget-placeholder__table.is-fit th,
.dashboard-widget-placeholder__table.is-fit td {
  min-width: 0;
  max-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.dashboard-widget-placeholder__table.is-bordered {
  border: none;
}

.dashboard-widget-placeholder__table.is-bordered th,
.dashboard-widget-placeholder__table.is-bordered td {
  border-right: 2px solid var(--dashboard-table-border-color, var(--el-border-color-lighter));
  border-bottom: 2px solid var(--dashboard-table-border-color, var(--el-border-color-lighter));
}

.dashboard-widget-placeholder__table.is-bordered th:first-child,
.dashboard-widget-placeholder__table.is-bordered td:first-child {
  border-left: 2px solid var(--dashboard-table-border-color, var(--el-border-color-lighter));
}

/* 吸顶表头顶边：跟着 sticky 格子走，滚到顶部也不会丢 */
.dashboard-widget-placeholder__table.is-bordered thead tr:first-child > th {
  border-top: 2px solid var(--dashboard-table-border-color, var(--el-border-color-lighter));
}

/*
 * 子表第二行表头 / 主列 rowspan 后的续行：行内第一个格子往往是子表字段，
 * 不是表格左缘。若再画 border-left，会与左侧列 border-right 叠成双线。
 */
.dashboard-widget-placeholder__table.is-bordered.has-subform-header:not(.has-leading-subform)
  thead
  tr
  + tr
  > th:first-child,
.dashboard-widget-placeholder__table.is-bordered.has-subform-header.is-indexed
  thead
  tr
  + tr
  > th:first-child,
.dashboard-widget-placeholder__table.is-bordered.has-subform-header:not(.has-leading-subform)
  tbody
  td.is-subform-leaf:first-child,
.dashboard-widget-placeholder__table.is-bordered.has-subform-header.is-indexed
  tbody
  td.is-subform-leaf:first-child {
  border-left: 0;
}

.dashboard-widget-placeholder__table.is-bordered.has-subform-header thead th.is-subform-group {
  /* 与其它格同为 2px，避免再单独压成 1px 显得像多一条线 */
  border-bottom-width: 2px;
}

/* 吸底合计底边：跟着 sticky tfoot 走，滚到底部也不会丢 */
.dashboard-widget-placeholder__table.is-bordered tfoot td {
  border-top: 2px solid var(--dashboard-table-border-color, var(--el-border-color-lighter));
  border-bottom: 2px solid var(--dashboard-table-border-color, var(--el-border-color-lighter));
}

.dashboard-widget-placeholder__table.is-zebra tbody tr.is-zebra-row td {
  background: var(--dashboard-table-zebra-background, var(--el-fill-color-lighter));
}

.dashboard-widget-placeholder__table th,
.dashboard-widget-placeholder__table td {
  box-sizing: border-box;
}

.dashboard-widget-placeholder__table th {
  position: sticky;
  top: 0;
  z-index: 1;
  height: var(--dashboard-table-row-height, 32px);
  background: var(
    --dashboard-table-header-cell-background,
    var(--dashboard-table-header-background, var(--el-bg-color))
  );
  padding: 6px 6px;
  text-align: inherit;
  white-space: nowrap;
}

.dashboard-widget-placeholder__table td {
  height: var(--dashboard-table-row-height, 32px);
  padding: 6px 6px;
  overflow: hidden;
  text-align: inherit;
  text-overflow: ellipsis;
  white-space: nowrap;
  background: transparent;
}

.dashboard-widget-placeholder__table-pad-row td {
  height: auto;
  padding: 0 !important;
  border: 0 !important;
  line-height: 0;
  background: transparent !important;
}

.dashboard-widget-placeholder__table-col-index {
  width: 42px;
}

.dashboard-widget-placeholder__table.is-indexed th:first-child,
.dashboard-widget-placeholder__table.is-indexed td:first-child {
  text-align: center;
}

.dashboard-widget-placeholder__table.is-wrapped th,
.dashboard-widget-placeholder__table.is-wrapped td {
  white-space: normal;
  overflow: visible;
  overflow-wrap: anywhere;
  text-overflow: clip;
}

.dashboard-widget-placeholder__table.is-fit.is-wrapped th,
.dashboard-widget-placeholder__table.is-fit.is-wrapped td {
  overflow: hidden;
  overflow-wrap: anywhere;
}

.dashboard-widget-placeholder__table tfoot td {
  position: sticky;
  bottom: 0;
  z-index: 1;
  font-weight: 700;
  background: var(
    --dashboard-table-footer-cell-background,
    var(--dashboard-table-footer-background, var(--el-bg-color))
  );
}

.dashboard-widget-placeholder__table.is-freeze-first:not(.has-subform-header).is-indexed
  tbody
  td:first-child,
.dashboard-widget-placeholder__table.is-freeze-first:not(.has-subform-header):not(.is-indexed)
  tbody
  td:first-child {
  position: sticky;
  left: 0;
  z-index: 3;
  background: var(
    --dashboard-table-freeze-column-background,
    var(--dashboard-table-card-background, var(--el-bg-color))
  );
  background-clip: border-box;
}

.dashboard-widget-placeholder__table.is-zebra.is-freeze-first:not(.has-subform-header).is-indexed
  tbody
  tr.is-zebra-row
  td:first-child,
.dashboard-widget-placeholder__table.is-zebra.is-freeze-first:not(.has-subform-header).is-indexed
  tbody
  tr.is-zebra-row
  td:nth-child(2),
.dashboard-widget-placeholder__table.is-zebra.is-freeze-first:not(.has-subform-header):not(
    .is-indexed
  )
  tbody
  tr.is-zebra-row
  td:first-child {
  background: var(
    --dashboard-table-freeze-zebra-background,
    var(--dashboard-table-zebra-background, var(--el-fill-color-lighter))
  );
  background-clip: border-box;
}

.dashboard-widget-placeholder__table.is-freeze-first:not(.has-subform-header).is-indexed
  tbody
  td:nth-child(2) {
  position: sticky;
  left: 42px;
  z-index: 3;
  background: var(
    --dashboard-table-freeze-column-background,
    var(--dashboard-table-card-background, var(--el-bg-color))
  );
  background-clip: border-box;
}

.dashboard-widget-placeholder__table.is-freeze-first:not(.has-subform-header).is-bordered:not(
    .is-indexed
  )
  tbody
  td:first-child,
.dashboard-widget-placeholder__table.is-freeze-first:not(.has-subform-header).is-bordered.is-indexed
  tbody
  td:nth-child(2) {
  border-right: 0;
  box-shadow: inset -2px 0 0 0 var(--dashboard-table-border-color, var(--el-border-color-lighter));
}

/* 含子表：用明确 class 冻结，避免 rowspan 续行 :first-child 错位 */
.dashboard-widget-placeholder__table.is-freeze-first.has-subform-header th.is-freeze-cell,
.dashboard-widget-placeholder__table.is-freeze-first.has-subform-header td.is-freeze-cell {
  position: sticky;
  left: 0;
  z-index: 3;
  background: var(
    --dashboard-table-freeze-column-background,
    var(--dashboard-table-card-background, var(--el-bg-color))
  );
  background-clip: border-box;
  background-attachment: var(--dashboard-table-sticky-attachment, scroll);
}

.dashboard-widget-placeholder__table.is-freeze-first.has-subform-header thead th.is-freeze-cell {
  z-index: 5;
  /* 表头冻结格同样禁止用 transparent 的 cell 变量 */
  background: var(--dashboard-table-header-background, var(--el-bg-color));
  background-attachment: var(--dashboard-table-sticky-attachment, scroll);
  background-clip: border-box;
}

.dashboard-widget-placeholder__table.is-freeze-first.has-subform-header tfoot td.is-freeze-cell {
  z-index: 4;
  background: var(
    --dashboard-table-footer-cell-background,
    var(--dashboard-table-footer-background, var(--el-bg-color))
  );
}

.dashboard-widget-placeholder__table.is-freeze-first.has-subform-header
  th.is-freeze-cell.is-freeze-after-index,
.dashboard-widget-placeholder__table.is-freeze-first.has-subform-header
  td.is-freeze-cell.is-freeze-after-index {
  left: 42px;
}

.dashboard-widget-placeholder__table.is-freeze-first.has-subform-header th.is-freeze-index,
.dashboard-widget-placeholder__table.is-freeze-first.has-subform-header td.is-freeze-index {
  left: 0;
  z-index: 4;
}

.dashboard-widget-placeholder__table.is-freeze-first.has-subform-header thead th.is-freeze-index {
  z-index: 6;
}

.dashboard-widget-placeholder__table.is-zebra.is-freeze-first.has-subform-header
  tbody
  tr.is-zebra-row
  td.is-freeze-cell {
  background: var(
    --dashboard-table-freeze-zebra-background,
    var(--dashboard-table-zebra-background, var(--el-fill-color-lighter))
  );
  background-clip: border-box;
  background-attachment: var(--dashboard-table-sticky-attachment, scroll);
}

.dashboard-widget-placeholder__table.is-freeze-first.has-subform-header.is-bordered
  th.is-freeze-cell:not(.is-freeze-index),
.dashboard-widget-placeholder__table.is-freeze-first.has-subform-header.is-bordered
  td.is-freeze-cell:not(.is-freeze-index) {
  border-right: 0;
  box-shadow: inset -2px 0 0 0 var(--dashboard-table-border-color, var(--el-border-color-lighter));
}
</style>
