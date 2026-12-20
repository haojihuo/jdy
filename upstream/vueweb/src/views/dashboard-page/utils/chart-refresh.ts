import type {
  DashboardFieldRef,
  DashboardMetricCalculation,
  DashboardMetricRef,
} from '../types/schema';
import { normalizeMetricCalculation } from './aggregation';

/** 一次聚合请求对应的绘制配置。响应成功前，图表继续使用上一份。 */
export interface AggregateChartView {
  metrics: DashboardMetricRef[];
  dimensions: DashboardFieldRef[];
  sortOrder: 'asc' | 'desc';
  rankingSortBy: 'value' | 'change';
  currentMetrics: DashboardMetricRef[];
  targetMetrics: DashboardMetricRef[];
  limit: number;
  showGrowth: boolean;
}

export function metricQueryKey(metric: DashboardMetricRef): string {
  return [
    metric.fieldId || '',
    metric.aggregation || 'sum',
    normalizeMetricCalculation(metric.calculation || metric.advancedCalculation),
  ].join('\u0000');
}

function dimensionQueryKey(dimension: DashboardFieldRef): string {
  return [
    dimension.fieldId || '',
    dimension.dateGranularity || '',
    dimension.dateFormat || '',
  ].join('\u0000');
}

/** 查询口径一致时，显示名和数值格式立即跟随；口径变化则保持上一份结果的配置。 */
export function overlayMetricPresentation(
  frozen: DashboardMetricRef,
  live: DashboardMetricRef | undefined,
): DashboardMetricRef {
  if (!live || metricQueryKey(live) !== metricQueryKey(frozen)) return frozen;
  return {
    ...frozen,
    alias: live.alias,
    fieldName: live.fieldName,
    numberFormat: live.numberFormat,
  };
}

export function resolveChartDisplayMetrics(input: {
  useServerAggregate: boolean;
  view: DashboardMetricRef[] | null;
  live: DashboardMetricRef[];
}): DashboardMetricRef[] {
  if (!input.useServerAggregate || !input.view) return input.live;
  return input.view.map((metric, index) => overlayMetricPresentation(metric, input.live[index]));
}

export interface ChartQueryDrawInput {
  useServerAggregate: boolean;
  datasetId: string;
  formQueryTick: number;
  dimensions: DashboardFieldRef[];
  metrics: DashboardMetricRef[];
  chartSort: string;
  chartLimit: number;
  limitEnabled: boolean;
  committedMetrics?: DashboardMetricRef[] | null;
  committedDimensions?: DashboardFieldRef[] | null;
}

function presentationMetric(frozen: DashboardMetricRef, live: DashboardMetricRef | undefined) {
  const source = live && metricQueryKey(live) === metricQueryKey(frozen) ? live : frozen;
  return {
    alias: source.alias || '',
    numberFormat: source.numberFormat || '',
  };
}

function presentationDimension(frozen: DashboardFieldRef, live: DashboardFieldRef | undefined) {
  const source = live && dimensionQueryKey(live) === dimensionQueryKey(frozen) ? live : frozen;
  return {
    alias: source.alias || '',
    numberFormat: source.numberFormat || '',
  };
}

export interface ChartQueryDrawMetricKey {
  alias: string;
  numberFormat: string;
  fieldId?: string;
  aggregation?: DashboardMetricRef['aggregation'];
  calculation?: string;
}

export interface ChartQueryDrawDimensionKey {
  alias: string;
  numberFormat: string;
  fieldId?: string;
  dateGranularity?: string;
  dateFormat?: string;
}

/** 可直接展开进图表签名；服务端分支用 null 表示该项不触发立即重绘。 */
export interface ChartQueryDrawKey {
  datasetId: string | null;
  formQueryTick: number | null;
  dimensions: ChartQueryDrawDimensionKey[];
  metrics: ChartQueryDrawMetricKey[];
  chartSort: string | null;
  chartLimit: number | null;
  limitEnabled: boolean | null;
}

/**
 * 服务端聚合时，汇总、计算、排序、粒度和数量都不进入立即重绘签名。
 * 显示名与格式在查询口径未变时仍然立即生效。
 */
export function chartQueryDrawKey(input: ChartQueryDrawInput): ChartQueryDrawKey {
  if (!input.useServerAggregate) {
    return {
      datasetId: input.datasetId,
      formQueryTick: input.formQueryTick,
      dimensions: input.dimensions.map((item) => ({
        fieldId: item.fieldId,
        alias: item.alias || '',
        dateGranularity: item.dateGranularity || '',
        dateFormat: item.dateFormat || '',
        numberFormat: item.numberFormat || '',
      })),
      metrics: input.metrics.map((item) => ({
        fieldId: item.fieldId,
        alias: item.alias || '',
        aggregation: item.aggregation,
        calculation: item.calculation || item.advancedCalculation || 'none',
        numberFormat: item.numberFormat || '',
      })),
      chartSort: input.chartSort,
      chartLimit: input.chartLimit,
      limitEnabled: input.limitEnabled,
    };
  }
  const metrics = input.committedMetrics ?? input.metrics;
  const dimensions = input.committedDimensions ?? input.dimensions;
  return {
    datasetId: null,
    formQueryTick: null,
    dimensions: dimensions.map((item, index) =>
      presentationDimension(item, input.dimensions[index]),
    ),
    metrics: metrics.map((item, index) => presentationMetric(item, input.metrics[index])),
    chartSort: null,
    chartLimit: null,
    limitEnabled: null,
  };
}

/** 聚合请求只携带后端使用的字段，显示名和数值格式不参与查询签名。 */
export function metricAggregateQueries(
  metrics: readonly DashboardMetricRef[] | null | undefined,
): Array<{
  fieldId: string;
  aggregation: DashboardMetricRef['aggregation'];
  calculation: string;
}> {
  if (!metrics) return [];
  return metrics.map((item) => ({
    fieldId: item.fieldId,
    aggregation: item.aggregation,
    calculation: item.calculation || 'none',
  }));
}

/**
 * 排行榜查询排序只看实时计算方式。
 * 展示快照里的旧计算方式不能把「按变化率」先发成当前值查询。
 */
export function resolveRankingAggregateSort(input: {
  calculation: DashboardMetricCalculation | string | undefined;
  rankingSortBy: 'value' | 'change';
  sortOrder: 'asc' | 'desc';
}): string {
  const calculation = normalizeMetricCalculation(input.calculation);
  const byChange =
    input.rankingSortBy === 'change' && (calculation === 'mom' || calculation === 'yoy');
  if (byChange) return input.sortOrder === 'asc' ? 'change_asc' : 'change_desc';
  return input.sortOrder === 'asc' ? 'metric_asc' : 'metric_desc';
}

/** 非饼图的字体色走统一绘制调度；饼图仍只补外侧标签颜色。 */
export function applyChartFontColor(input: {
  widgetType: string;
  color: string;
  showPieOutsideLabels: boolean;
  scheduleFullDraw: () => void;
  patchPieLabel: (color: string) => void;
}): void {
  if (input.widgetType === 'pie') {
    if (input.showPieOutsideLabels) input.patchPieLabel(input.color);
    return;
  }
  input.scheduleFullDraw();
}

/** 过期响应不能覆盖当前正在绘制的配置。 */
export function acceptAggregateView<T>(seq: number, currentSeq: number, view: T): T | null {
  return seq === currentSeq ? view : null;
}

export function createChartDrawScheduler(hooks: {
  draw: () => void;
  afterTick: (callback: () => void) => void;
  requestFrame: (callback: () => void) => number;
  cancelFrame: (handle: number) => void;
}): { schedule: () => void; cancel: () => void } {
  let queued = false;
  let frame = 0;
  return {
    schedule() {
      if (queued) return;
      queued = true;
      hooks.afterTick(() => {
        if (!queued) return;
        frame = hooks.requestFrame(() => {
          frame = 0;
          if (!queued) return;
          queued = false;
          hooks.draw();
        });
      });
    },
    cancel() {
      queued = false;
      if (frame) hooks.cancelFrame(frame);
      frame = 0;
    },
  };
}
