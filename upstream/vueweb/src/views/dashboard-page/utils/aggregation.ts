import type {
  DashboardAggregation,
  DashboardMetricCalculation,
  DashboardMetricRef,
} from '../types/schema';

/** 当前允许作为指标的字段类型（按 fieldType，不按字段名）。 */
export const METRIC_FIELD_TYPES = new Set(['currency', 'number', 'percent']);

/** 数字指标可选汇总方式（本期不含最早/最晚日期）。 */
export const NUMERIC_AGGREGATION_OPTIONS: Array<{ label: string; value: DashboardAggregation }> = [
  { label: '求和', value: 'sum' },
  { label: '平均', value: 'avg' },
  { label: '最大', value: 'max' },
  { label: '最小', value: 'min' },
  { label: '计数', value: 'count' },
  { label: '去重计数', value: 'distinct_count' },
];

export function isMetricFieldType(fieldType: string | undefined | null): boolean {
  return Boolean(fieldType && METRIC_FIELD_TYPES.has(fieldType));
}

/**
 * 从单元格值识别阿拉伯数字（不看 fieldType）。
 * 指标卡/图表汇总与明细表合计共用，文本里存数字也可参与计算。
 */
export function parseDashboardNumber(value: unknown): number | null {
  if (typeof value === 'number' && Number.isFinite(value)) return value;
  if (typeof value === 'string') {
    const trimmed = value.trim();
    if (!trimmed) return null;
    const n = Number(trimmed);
    if (Number.isFinite(n)) return n;
  }
  return null;
}

/**
 * 按字段类型返回可选汇总。
 * 非标准数字类型也可能被用户选作指标（如文本里存数字），仍给出数字汇总选项。
 */
export function aggregationOptionsForFieldType(
  _fieldType?: string | null,
): Array<{ label: string; value: DashboardAggregation }> {
  return NUMERIC_AGGREGATION_OPTIONS;
}

export function defaultAggregationForFieldType(_fieldType?: string | null): DashboardAggregation {
  return 'sum';
}

/** 非法或不适用于该类型的汇总（含历史 earliest/latest）纠正为默认值。 */
export function coerceAggregation(
  fieldType: string | undefined | null,
  aggregation: string | undefined | null,
): DashboardAggregation {
  const options = aggregationOptionsForFieldType(fieldType);
  if (aggregation && options.some((item) => item.value === aggregation)) {
    return aggregation as DashboardAggregation;
  }
  return defaultAggregationForFieldType(fieldType);
}

export function aggregationLabel(value: DashboardAggregation | string): string {
  return (
    NUMERIC_AGGREGATION_OPTIONS.find((item) => item.value === value)?.label ??
    {
      earliest: '最早日期',
      latest: '最晚日期',
    }[value] ??
    value
  );
}

const DATE_DIMENSION_TYPES = new Set([
  'date',
  'datetime',
  'dateRange',
  'date_range',
  'date_time',
  'time',
]);

export function isDateDimensionFieldType(fieldType: string | undefined | null): boolean {
  return Boolean(fieldType && DATE_DIMENSION_TYPES.has(fieldType));
}

/** 旧 Schema 的 yoy_mom 不猜测同比或环比，一律回原值。 */
export function normalizeMetricCalculation(value: unknown): DashboardMetricCalculation {
  if (value === 'ratio' || value === 'mom' || value === 'yoy') return value;
  return 'none';
}

function withMetricCalculation(
  metric: DashboardMetricRef,
  calculation: DashboardMetricCalculation,
): DashboardMetricRef {
  if (
    metric.calculation === calculation &&
    (metric.advancedCalculation === undefined || metric.advancedCalculation === calculation)
  ) {
    return metric;
  }
  if (
    calculation === 'none' &&
    (metric.calculation === undefined || metric.calculation === 'none') &&
    (metric.advancedCalculation === undefined || metric.advancedCalculation === 'none')
  ) {
    return metric;
  }
  return { ...metric, calculation, advancedCalculation: calculation };
}

/**
 * 同一组件内 mom / yoy 只能有一种。
 * 按分组顺序保留第一个，其后的冲突项改为 none；原值和占比可以共存。
 */
export function reconcileComparisonMetricGroups(
  groups: DashboardMetricRef[][],
): DashboardMetricRef[][] {
  let mode: 'mom' | 'yoy' | null = null;
  return groups.map((group) =>
    (group ?? []).map((metric) => {
      const calc = normalizeMetricCalculation(metric.calculation || metric.advancedCalculation);
      if (calc !== 'mom' && calc !== 'yoy') return withMetricCalculation(metric, calc);
      if (mode === null || calc === mode) {
        mode ??= calc;
        return withMetricCalculation(metric, calc);
      }
      return withMetricCalculation(metric, 'none');
    }),
  );
}

/** 进度图按当前值、目标值的顺序；其他图表只看指标列表。 */
export function reconcileWidgetComparisonMetrics(widget: {
  widgetType?: string;
  dataBinding?: {
    metrics?: DashboardMetricRef[];
    currentValueField?: DashboardMetricRef[];
    targetValueField?: DashboardMetricRef[];
  } | null;
}): boolean {
  const binding = widget.dataBinding;
  if (!binding) return false;
  const metrics = binding.metrics ?? [];
  const current = binding.currentValueField ?? [];
  const target = binding.targetValueField ?? [];
  const useProgressSlots =
    widget.widgetType === 'progress' && (current.length > 0 || target.length > 0);
  if (useProgressSlots) {
    const [nextCurrent, nextTarget] = reconcileComparisonMetricGroups([current, target]);
    const changed =
      nextCurrent.some((metric, index) => metric !== current[index]) ||
      nextTarget.some((metric, index) => metric !== target[index]);
    if (!changed) return false;
    binding.currentValueField = nextCurrent;
    binding.targetValueField = nextTarget;
    return true;
  }
  const [nextMetrics] = reconcileComparisonMetricGroups([metrics]);
  if (nextMetrics.every((metric, index) => metric === metrics[index])) return false;
  binding.metrics = nextMetrics;
  return true;
}

export function coerceMetricRef(
  metric: DashboardMetricRef,
  fieldType: string | undefined | null,
): DashboardMetricRef {
  const aggregation = coerceAggregation(fieldType, metric.aggregation);
  const calculation = normalizeMetricCalculation(metric.calculation || metric.advancedCalculation);
  const previous = metric.calculation || metric.advancedCalculation || 'none';
  if (aggregation === metric.aggregation && calculation === previous) return metric;
  return { ...metric, aggregation, calculation, advancedCalculation: calculation };
}

export function coerceMetricRefs(
  metrics: DashboardMetricRef[] | undefined,
  resolveFieldType: (fieldId: string) => string | undefined,
): DashboardMetricRef[] | undefined {
  if (!metrics?.length) return metrics;
  let changed = false;
  const next = metrics.map((metric) => {
    const coerced = coerceMetricRef(metric, resolveFieldType(metric.fieldId));
    if (coerced !== metric) changed = true;
    return coerced;
  });
  return changed ? next : metrics;
}
