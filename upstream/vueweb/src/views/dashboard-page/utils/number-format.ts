/**
 * 仪表盘数值显示精度。
 * 「默认」：普通数值按同一字段 / 系列的最大有效小数位补齐，百分比固定两位；
 * 手动 0～8 位优先。只影响显示，不改源数据。
 */
export const DASHBOARD_MAX_DECIMAL_PLACES = 8;
export const DASHBOARD_PERCENT_DEFAULT_PLACES = 2;
export const DASHBOARD_DECIMAL_AUTO = 'auto';

export const DASHBOARD_DECIMAL_OPTIONS: Array<{ label: string; value: string }> = [
  { label: '默认', value: DASHBOARD_DECIMAL_AUTO },
  ...Array.from({ length: DASHBOARD_MAX_DECIMAL_PLACES + 1 }, (_, places) => ({
    label: `${places} 位`,
    value: String(places),
  })),
];

/** 超过该量级的 double 已无可表示的小数部分。 */
const FLOAT_TAIL_LIMIT = 1e15;
/** 只吸收几个 ulp 内的二进制误差，不能按固定有效数字截断合法小数。 */
const BINARY_NOISE_ULPS = 16;

export type DashboardValueCalculation = 'none' | 'ratio' | 'mom' | 'yoy';

function clampPlaces(places: number): number {
  return Math.max(0, Math.min(DASHBOARD_MAX_DECIMAL_PLACES, Math.trunc(places)));
}

/** 手动位数返回 0～8；「默认」、未配置或无法识别时返回 null。 */
export function parseManualDecimalPlaces(config: unknown): number | null {
  if (config === null || config === undefined) return null;
  const text = String(config).trim();
  if (!text || text === DASHBOARD_DECIMAL_AUTO) return null;
  const places = Number(text);
  return Number.isFinite(places) ? clampPlaces(places) : null;
}

/** 空值、布尔、非数值都不参与精度统计。 */
export function readDisplayNumber(value: unknown): number | null {
  if (typeof value === 'number') return Number.isFinite(value) ? value : null;
  if (typeof value !== 'string' || !value.trim()) return null;
  const parsed = Number(value.trim());
  return Number.isFinite(parsed) ? parsed : null;
}

/**
 * 去掉 0.1+0.2 这类二进制尾数。
 * 只在误差处于几个 ulp 内时收到最多 8 位小数，避免 12345678.12345678 被截成 7 位。
 */
export function normalizeDisplayNumber(value: number): number {
  if (!Number.isFinite(value) || value === 0) return value === 0 ? 0 : value;
  const magnitude = Math.abs(value);
  if (magnitude >= FLOAT_TAIL_LIMIT) return value;
  const snapped = Number(value.toFixed(DASHBOARD_MAX_DECIMAL_PLACES));
  if (!Number.isFinite(snapped)) return value;
  const tolerance = magnitude * Number.EPSILON * BINARY_NOISE_ULPS;
  return Math.abs(value - snapped) <= tolerance ? snapped : value;
}

/** 系列只使用自己的计算类型。普通数值不能继承同图其他系列的同比、环比或占比。 */
export function resolveSeriesDisplayCalculation(calculation: unknown): DashboardValueCalculation {
  if (calculation === 'ratio' || calculation === 'mom' || calculation === 'yoy') return calculation;
  return 'none';
}

/**
 * 共享轴按显示类别判断，不要求占比、同比、环比的类型名称相同。
 * 全部是百分比时返回第一种百分比类型；只要含普通数值，或没有任何系列，就返回 none。
 */
export function resolveSharedAxisCalculation(
  calculations: Iterable<unknown>,
): DashboardValueCalculation {
  let shared: DashboardValueCalculation | undefined;
  for (const calculation of calculations) {
    const current = resolveSeriesDisplayCalculation(calculation);
    if (current === 'none') return 'none';
    if (shared === undefined) shared = current;
  }
  return shared ?? 'none';
}

/** 轴步长用的小数位。手动优先；百分比默认两位，普通数值保持传入配置。 */
export function resolveChartAxisDecimalPlaces(
  decimalPlaces: unknown,
  calculation?: unknown,
  unit?: string,
): string {
  if (
    parseManualDecimalPlaces(decimalPlaces) === null &&
    (resolveSeriesDisplayCalculation(calculation) !== 'none' || unit === 'percent')
  ) {
    return String(DASHBOARD_PERCENT_DEFAULT_PLACES);
  }
  const text = String(decimalPlaces ?? '').trim();
  return text || DASHBOARD_DECIMAL_AUTO;
}

function isPercentDisplay(calculation: DashboardValueCalculation, unit?: string): boolean {
  return calculation !== 'none' || unit === 'percent';
}

/** 按系列自己的计算类型格式化。百分比补百分号，普通数值不补。 */
export function formatDashboardValue(
  value: number | null | undefined,
  options: {
    decimalPlaces?: unknown;
    calculation?: unknown;
    unit?: string;
    unitSuffix?: string;
    precisionValues?: Iterable<unknown>;
  } = {},
): string {
  if (value === null || value === undefined || !Number.isFinite(value)) return '—';
  const calculation = resolveSeriesDisplayCalculation(options.calculation);
  const unit = options.unit ?? 'auto';
  const places = resolveDisplayDecimalPlaces(
    options.decimalPlaces,
    options.precisionValues ?? [value],
    isPercentDisplay(calculation, unit),
  );
  const formatted = formatDisplayDecimal(value, places);
  if (calculation !== 'none' && unit !== 'custom') return `${formatted}%`;
  if (unit === 'none') return formatted;
  if (unit === 'yuan') return `${formatted}元`;
  if (unit === 'percent') return `${formatted}%`;
  if (unit === 'custom') return `${formatted}${options.unitSuffix ?? ''}`;
  return formatted;
}

/** 有效小数位（最多 8 位），兼容 1e-7、1.5e-10 这类科学计数法。 */
export function countEffectiveDecimals(value: number): number {
  const normalized = normalizeDisplayNumber(value);
  if (!Number.isFinite(normalized) || Number.isInteger(normalized)) return 0;
  const [mantissa, exponentText] = String(Math.abs(normalized)).toLowerCase().split('e');
  const fraction = mantissa.split('.')[1] ?? '';
  const exponent = exponentText ? Number(exponentText) : 0;
  return clampPlaces(fraction.length - exponent);
}

/** 同一字段 / 系列内最大有效小数位；全为整数或无数值时为 0。 */
export function resolveAutoDecimalPlaces(values: Iterable<unknown>): number {
  let places = 0;
  for (const raw of values) {
    const value = readDisplayNumber(raw);
    if (value !== null) places = Math.max(places, countEffectiveDecimals(value));
    if (places >= DASHBOARD_MAX_DECIMAL_PLACES) break;
  }
  return places;
}

/** 手动优先；默认时百分比两位，普通数值取同组最大有效小数位。 */
export function resolveDisplayDecimalPlaces(
  config: unknown,
  values: Iterable<unknown>,
  percent = false,
): number {
  const manual = parseManualDecimalPlaces(config);
  if (manual !== null) return manual;
  if (percent) return DASHBOARD_PERCENT_DEFAULT_PLACES;
  return resolveAutoDecimalPlaces(values);
}

/** 先去尾数，再一次性舍入到目标位数并补零；舍入后为 0 的负数不显示负号。 */
export function formatDisplayDecimal(
  value: number,
  places: number,
  options: { locale?: string; grouping?: boolean } = {},
): string {
  const digits = clampPlaces(places);
  let normalized = normalizeDisplayNumber(value);
  if (normalized < 0 && Number(normalized.toFixed(digits)) === 0) normalized = 0;
  return normalized.toLocaleString(options.locale, {
    useGrouping: options.grouping !== false,
    minimumFractionDigits: digits,
    maximumFractionDigits: digits,
  });
}
