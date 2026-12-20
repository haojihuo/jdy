/**
 * 图表数值轴：按数据区间生成「好看」的 min / max / interval。
 * 手填边界优先；未填时按当前系列数据自适应（不强制从 0 起）。
 */
/* eslint-disable complexity, no-continue -- 刻度推算包含多档边界与兜底 */
import {
  DASHBOARD_MAX_DECIMAL_PLACES,
  countEffectiveDecimals,
  parseManualDecimalPlaces,
  resolveAutoDecimalPlaces,
} from './number-format';

export type ChartValueAxisScale = {
  min?: number;
  max?: number;
  interval?: number;
};

function niceNumber(range: number, round: boolean): number {
  if (!Number.isFinite(range) || range <= 0) return 1;
  const exponent = Math.floor(Math.log10(range));
  const fraction = range / 10 ** exponent;
  let niceFraction: number;
  if (round) {
    if (fraction < 1.5) niceFraction = 1;
    else if (fraction < 3) niceFraction = 2;
    else if (fraction < 7) niceFraction = 5;
    else niceFraction = 10;
  } else if (fraction <= 1) niceFraction = 1;
  else if (fraction <= 2) niceFraction = 2;
  else if (fraction <= 5) niceFraction = 5;
  else niceFraction = 10;
  return niceFraction * 10 ** exponent;
}

function collectFiniteNumbers(values: Iterable<unknown>): number[] {
  const out: number[] = [];
  for (const value of values) {
    const n = typeof value === 'number' ? value : Number(value);
    if (Number.isFinite(n)) out.push(n);
  }
  return out;
}

/** 从多系列取值；堆叠时按类目求和，供纵轴上界使用。 */
export function collectChartAxisSampleValues(
  seriesList: Array<{ values?: Array<number | string | null | undefined> | null }>,
  mode: string = 'group',
): number[] {
  if (mode === 'percent_stack') return [];
  if (mode === 'stack') {
    const length = seriesList.reduce(
      (max, series) => Math.max(max, Array.isArray(series.values) ? series.values.length : 0),
      0,
    );
    const totals: number[] = [];
    for (let index = 0; index < length; index += 1) {
      let sum = 0;
      let hasValue = false;
      for (const series of seriesList) {
        const raw = series.values?.[index];
        const n = typeof raw === 'number' ? raw : Number(raw);
        if (!Number.isFinite(n)) continue;
        sum += n;
        hasValue = true;
      }
      if (hasValue) totals.push(sum);
    }
    return totals;
  }

  const flat: number[] = [];
  for (const series of seriesList) {
    if (!Array.isArray(series.values)) continue;
    flat.push(...collectFiniteNumbers(series.values));
  }
  return flat;
}

/**
 * 显示精度对应的最小步长，避免相邻刻度格式化成同一个标签。
 * 0 位小数至少为 1；「默认」按最多 8 位显示处理。
 */
function minimumIntervalForDecimalPlaces(decimalPlaces?: string): number {
  const places = parseManualDecimalPlaces(decimalPlaces) ?? DASHBOARD_MAX_DECIMAL_PLACES;
  return 10 ** -places;
}

function intervalForDisplay(interval: number, decimalPlaces?: string): number {
  const minimum = minimumIntervalForDecimalPlaces(decimalPlaces);
  if (interval * (1 + 1e-9) >= minimum) return interval;
  const widened = niceNumber(minimum, true);
  return widened * (1 + 1e-9) >= minimum ? widened : minimum;
}

/** 两侧都手填时，步长必须整除区间，否则 ECharts 会再补一个端点。 */
function intervalDividingSpan(interval: number, span: number, decimalPlaces?: string): number {
  if (!(span > 0) || !(interval > 0)) return interval;
  const minimum = minimumIntervalForDecimalPlaces(decimalPlaces);
  const maxSteps = Math.max(1, Math.floor((span / minimum) * (1 + 1e-9)));
  const steps = Math.min(Math.max(1, Math.round(span / interval)), maxSteps);
  return span / steps;
}

/**
 * 轴标签位数：手动优先；「默认」取能精确表示全部刻度的最少位数，各刻度统一补零。
 * 没有步长（无数据或两端相同）时返回 null，由调用方按单值显示。
 */
export function resolveAxisLabelDecimalPlaces(
  scale: ChartValueAxisScale,
  decimalPlaces?: string,
): number | null {
  const manual = parseManualDecimalPlaces(decimalPlaces);
  if (manual !== null) return manual;
  if (scale.interval === undefined) return null;
  return resolveAutoDecimalPlaces([scale.min, scale.max, scale.interval]);
}

/** 与 ECharts IntervalScale 相同的舍入精度，避免自行取整后再被追加一个端点。 */
function echartsTickPrecision(interval: number): number {
  const value = Math.abs(interval);
  let places = 0;
  if (value > 1e-14) {
    let factor = 1;
    for (let index = 0; index < 15; index += 1, factor *= 10) {
      if (Math.round(value * factor) / factor === value) {
        places = index;
        break;
      }
    }
  }
  if (!places) places = countEffectiveDecimals(interval);
  return Math.min(20, places + 2);
}

function roundEchartsTick(value: number, precision: number): number {
  return Number(value.toFixed(precision));
}

/** 保留首个标签，省略与前一刻度格式化后相同的文字；无状态，重复渲染结果一致。 */
export function createDistinctAxisLabelFormatter(
  scale: ChartValueAxisScale,
  formatLabel: (value: number) => string,
): (value: number) => string {
  const { min, interval } = scale;
  if (min === undefined || interval === undefined || !(interval > 0)) return formatLabel;
  const precision = echartsTickPrecision(interval);
  return (value) => {
    const text = formatLabel(value);
    if (Math.round((value - min) / interval) <= 0) return text;
    const previous = roundEchartsTick(value - interval, precision);
    return formatLabel(previous) === text ? '' : text;
  };
}

/** 沿步长走到刚好盖住目标值的那个刻度，结果可被 ECharts 原样复现。 */
function coverWithTicks(start: number, cover: number, interval: number): number {
  const towardCover = cover >= start ? 1 : -1;
  const precision = echartsTickPrecision(interval);
  let tick = roundEchartsTick(start, precision);
  let guard = 0;
  while (towardCover > 0 ? tick < cover : tick > cover) {
    const next = roundEchartsTick(tick + towardCover * interval, precision);
    if (towardCover > 0 ? !(next > tick) : !(next < tick)) break;
    tick = next;
    guard += 1;
    if (guard > 10000) break;
  }
  return tick;
}

/** 自动一侧以手动边界为锚点，按步长向外取整，刚好盖住数据。 */
function alignOutward(anchor: number, cover: number, interval: number): number {
  const toward = cover >= anchor ? 1 : -1;
  const distance = (cover - anchor) * toward;
  const steps = distance <= 1e-8 ? 1 : Math.max(1, Math.ceil(distance / interval - 1e-8));
  return anchor + toward * steps * interval;
}

/**
 * @param tickCount 期望刻度数（含两端），约 4～6；越小步长越大（如 180～256 → 约 50 一格）
 * @param decimalPlaces 轴标签小数位（0～8 或默认）。步长不小于该精度；手填范围不改。
 */
export function resolveChartValueAxisScale(input: {
  values: Iterable<unknown>;
  manualMin?: number;
  manualMax?: number;
  tickCount?: number;
  decimalPlaces?: string;
}): ChartValueAxisScale {
  const manualMin =
    input.manualMin !== undefined && Number.isFinite(input.manualMin) ? input.manualMin : undefined;
  const manualMax =
    input.manualMax !== undefined && Number.isFinite(input.manualMax) ? input.manualMax : undefined;

  if (manualMin !== undefined && manualMax !== undefined) {
    if (manualMin === manualMax) {
      return { min: manualMin, max: manualMax };
    }
    const lo = Math.min(manualMin, manualMax);
    const hi = Math.max(manualMin, manualMax);
    const ticks = Math.max(3, Math.min(8, Math.trunc(input.tickCount ?? 5)));
    const interval = intervalDividingSpan(
      intervalForDisplay(niceNumber((hi - lo) / Math.max(1, ticks - 1), true), input.decimalPlaces),
      hi - lo,
      input.decimalPlaces,
    );
    return { min: lo, max: hi, interval };
  }

  const samples = collectFiniteNumbers(input.values);
  if (!samples.length) {
    return {
      min: manualMin,
      max: manualMax,
    };
  }

  let dataMin = Math.min(...samples);
  let dataMax = Math.max(...samples);
  if (dataMin === dataMax) {
    const pad = Math.abs(dataMin) * 0.1 || 1;
    dataMin -= pad;
    dataMax += pad;
  }

  // 略放宽两端，避免点贴轴；手填一侧时只扩展另一侧。
  const span = dataMax - dataMin;
  const pad = span * 0.08;
  if (manualMin === undefined) dataMin -= pad;
  if (manualMax === undefined) dataMax += pad;

  if (manualMin !== undefined) dataMin = manualMin;
  if (manualMax !== undefined) dataMax = manualMax;
  if (dataMax < dataMin) {
    const mid = dataMin;
    dataMin = dataMax;
    dataMax = mid;
  }

  const ticks = Math.max(3, Math.min(8, Math.trunc(input.tickCount ?? 5)));
  const roughInterval = (dataMax - dataMin) / Math.max(1, ticks - 1);
  const interval = intervalForDisplay(niceNumber(roughInterval, true), input.decimalPlaces);

  let min: number;
  let max: number;
  if (manualMin !== undefined) {
    min = manualMin;
    max = alignOutward(min, dataMax, interval);
  } else if (manualMax !== undefined) {
    max = manualMax;
    min = alignOutward(max, dataMin, interval);
  } else {
    min = Math.floor(dataMin / interval) * interval;
    max = Math.ceil(dataMax / interval) * interval;
  }

  // 数据跨 0 时尽量保留 0 刻度；只调整仍为自动的一侧，避免拆开步长格子。
  if (manualMin === undefined && dataMin <= 0 && min > 0) {
    min = 0;
    if (manualMax === undefined) max = alignOutward(min, dataMax, interval);
  }
  if (manualMax === undefined && dataMax >= 0 && max < 0) {
    max = 0;
    if (manualMin === undefined) min = alignOutward(max, dataMin, interval);
  }

  if (min === max) {
    if (manualMax === undefined) max = min + interval;
    else min = max - interval;
  }

  // 只收回自动一侧，手填边界保持原值。
  if (manualMax === undefined) max = coverWithTicks(min, max, interval);
  else if (manualMin === undefined) min = coverWithTicks(max, min, interval);

  // 刻度太少时只向外扩展自动一侧，避免「只有两根线」。
  const steps = Math.round((max - min) / interval);
  if (steps < 3 && manualMax === undefined) {
    max = min + interval * 3;
  } else if (steps < 3 && manualMin === undefined) {
    min = max - interval * 3;
  }

  return { min, max, interval };
}
