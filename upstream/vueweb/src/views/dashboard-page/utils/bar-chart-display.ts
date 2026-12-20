import {
  type ChartValueAxisScale,
  createDistinctAxisLabelFormatter,
  resolveAxisLabelDecimalPlaces,
  resolveChartValueAxisScale,
} from './chart-axis';
import {
  type DashboardValueCalculation,
  formatDashboardValue,
  resolveChartAxisDecimalPlaces,
  resolveSeriesDisplayCalculation,
  resolveSharedAxisCalculation,
} from './number-format';

export type BarValueFormat = {
  decimalPlaces: string;
  unit: string;
  unitSuffix: string;
  calculation: DashboardValueCalculation;
  precisionValues?: Iterable<unknown>;
};

/** 共享数值轴的格式。全部是百分比时用百分比轴；含普通数值时用普通轴。 */
export function barSharedValueFormat(input: {
  series: Array<{ calculation?: unknown }>;
  decimalPlaces: string;
  unit: string;
  unitSuffix: string;
}): BarValueFormat {
  return {
    decimalPlaces: input.decimalPlaces,
    unit: input.unit,
    unitSuffix: input.unitSuffix,
    calculation: resolveSharedAxisCalculation(input.series.map((series) => series.calculation)),
  };
}

/** 系列标签和悬停只看本系列。百分比堆叠的每段都是占比。 */
export function barSeriesValueFormat(input: {
  mode: string;
  shared: BarValueFormat;
  series?: { calculation?: unknown; values?: Iterable<unknown> };
}): BarValueFormat {
  return {
    ...input.shared,
    calculation:
      input.mode === 'percent_stack'
        ? 'ratio'
        : resolveSeriesDisplayCalculation(input.series?.calculation),
    precisionValues: input.mode === 'percent_stack' ? [] : (input.series?.values ?? []),
  };
}

export function formatPercentStackAxisLabel(value: number, decimalPlaces: unknown): string {
  return formatDashboardValue(value, {
    decimalPlaces,
    calculation: 'ratio',
    unit: 'none',
  });
}

export function formatBarAxisTick(
  value: number,
  format: BarValueFormat,
  scale: ChartValueAxisScale,
): string {
  const axisDecimal = resolveChartAxisDecimalPlaces(
    format.decimalPlaces,
    format.calculation,
    format.unit,
  );
  const places = resolveAxisLabelDecimalPlaces(scale, axisDecimal);
  return formatDashboardValue(value, {
    ...format,
    decimalPlaces: places === null ? axisDecimal : String(places),
    precisionValues: undefined,
  });
}

/** 百分比堆叠固定 0～100；其余轴按共享格式和手动边界计算，不改源数据。 */
export function buildBarValueAxisSpec(input: {
  mode: string;
  format: BarValueFormat;
  values: Iterable<unknown>;
  manualMin?: number;
  manualMax?: number;
}): {
  min?: number;
  max?: number;
  interval?: number;
  scale: boolean;
  formatLabel: (value: number) => string;
} {
  if (input.mode === 'percent_stack') {
    return {
      min: 0,
      max: 100,
      interval: 20,
      scale: false,
      formatLabel: (value) => formatPercentStackAxisLabel(value, input.format.decimalPlaces),
    };
  }
  const axisDecimal = resolveChartAxisDecimalPlaces(
    input.format.decimalPlaces,
    input.format.calculation,
    input.format.unit,
  );
  const scale = resolveChartValueAxisScale({
    values: input.values,
    manualMin: input.manualMin,
    manualMax: input.manualMax,
    decimalPlaces: axisDecimal,
  });
  return {
    min: scale.min,
    max: scale.max,
    interval: scale.interval,
    scale: true,
    formatLabel: createDistinctAxisLabelFormatter(scale, (value) =>
      formatBarAxisTick(value, input.format, scale),
    ),
  };
}

function readTooltipNumber(value: unknown): number | null {
  if (value === null || value === undefined || value === '') return null;
  const numeric = typeof value === 'number' ? value : Number(value);
  return Number.isFinite(numeric) ? numeric : null;
}

// jdy2-audit: R2-10 escape —— tooltip 回调的返回值会被当成 HTML，拼进去的业务文字必须先转义
export function jdy2EscapeTooltipText(value: unknown): string {
  return String(value ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

export function formatBarAxisTooltip(
  params: Array<{
    seriesName?: string;
    value?: number | string | null;
    seriesIndex?: number;
    marker?: string;
    name?: string;
  }>,
  seriesFormats: BarValueFormat[],
): string {
  if (!params.length) return '';
  const lines = params.map((item) => {
    const format = seriesFormats[item.seriesIndex ?? 0];
    const text = format ? formatDashboardValue(readTooltipNumber(item.value), format) : '—';
    // jdy2-audit: R2-10 bar
    return `${item.marker ?? ''}${jdy2EscapeTooltipText(item.seriesName)}：${jdy2EscapeTooltipText(text)}`;
  });
  return [jdy2EscapeTooltipText(params[0]?.name), ...lines].join('<br/>');
}
