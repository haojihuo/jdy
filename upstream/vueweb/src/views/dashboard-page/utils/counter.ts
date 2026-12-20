/** 计时计数：按配置 + 当前时间实时计算，不靠定时器累加。 */
import {
  formatDisplayDecimal,
  parseManualDecimalPlaces,
  resolveDisplayDecimalPlaces,
} from './number-format';

export type CounterMode = 'day_up' | 'time_up' | 'countdown' | 'number_up' | 'number_down';
export type CounterStepPeriod = 'minute' | 'hour' | 'day' | 'week' | 'month';
export type CounterDisplayFormat = 'number' | 'currency' | 'percent' | 'days' | 'duration';
export type CounterOnReach = 'stop' | 'continue';
export type CounterStartMode = 'specified' | 'on_save';

export interface CounterConfig {
  mode: CounterMode;
  startMode: CounterStartMode;
  startPending: boolean;
  startAt: string;
  targetAt: string;
  initialValue: number;
  /** null / NaN 表示未设置目标 */
  targetValue: number | null;
  stepValue: number;
  stepPeriod: CounterStepPeriod;
  onReachTarget: CounterOnReach;
  expiredMessage: string;
  displayFormat: CounterDisplayFormat;
  prefix: string;
  suffix: string;
  /** null 表示「默认」：百分比两位，其余按初始值、步长、目标值的最大有效小数位。 */
  decimalPlaces: number | null;
  useThousands: boolean;
  showRuleHint: boolean;
}

export interface CounterComputeResult {
  primaryText: string;
  secondaryText: string;
  ruleHint: string;
  /** 定时器刷新间隔；仅用于触发重算；pending 时为 0 表示不刷新 */
  refreshMs: number;
  expired: boolean;
  pending: boolean;
}

const MS_MINUTE = 60_000;
const MS_HOUR = 3_600_000;
const MS_DAY = 86_400_000;
const MS_WEEK = 7 * MS_DAY;

export const COUNTER_MODE_OPTIONS: Array<{ label: string; value: CounterMode }> = [
  { label: '天数累计', value: 'day_up' },
  { label: '时间累计', value: 'time_up' },
  { label: '日期倒计时', value: 'countdown' },
  { label: '数值累计', value: 'number_up' },
  { label: '数值倒数', value: 'number_down' },
];

export const COUNTER_STEP_PERIOD_OPTIONS: Array<{ label: string; value: CounterStepPeriod }> = [
  { label: '每分钟', value: 'minute' },
  { label: '每小时', value: 'hour' },
  { label: '每天', value: 'day' },
  { label: '每周', value: 'week' },
  { label: '每月', value: 'month' },
];

export const COUNTER_DISPLAY_FORMAT_OPTIONS: Array<{
  label: string;
  value: CounterDisplayFormat;
}> = [
  { label: '普通数字', value: 'number' },
  { label: '金额', value: 'currency' },
  { label: '百分比', value: 'percent' },
  { label: '天数', value: 'days' },
  { label: '完整时间', value: 'duration' },
];

/** 数值累计 / 数值倒数可选显示格式 */
export const COUNTER_NUMERIC_DISPLAY_FORMAT_OPTIONS: Array<{
  label: string;
  value: CounterDisplayFormat;
}> = [
  { label: '普通数字', value: 'number' },
  { label: '金额', value: 'currency' },
  { label: '百分比', value: 'percent' },
];

export const COUNTER_START_MODE_OPTIONS: Array<{ label: string; value: CounterStartMode }> = [
  { label: '指定时间', value: 'specified' },
  { label: '保存后开始', value: 'on_save' },
];

export function pad2(value: number): string {
  return String(Math.trunc(Math.abs(value))).padStart(2, '0');
}

export function parseCounterTimestamp(raw: string | undefined | null): number | null {
  const text = String(raw ?? '').trim();
  if (!text) return null;
  if (/^\d{4}-\d{2}-\d{2}$/.test(text)) {
    const [y, m, d] = text.split('-').map((part) => Number(part));
    if (!y || !m || !d) return null;
    const date = new Date(y, m - 1, d, 0, 0, 0, 0);
    const t = date.getTime();
    return Number.isFinite(t) ? t : null;
  }
  const normalized = text.includes('T') ? text : text.replace(' ', 'T');
  const t = Date.parse(normalized);
  return Number.isFinite(t) ? t : null;
}

function startOfLocalDay(timestamp: number): number {
  const d = new Date(timestamp);
  return new Date(d.getFullYear(), d.getMonth(), d.getDate(), 0, 0, 0, 0).getTime();
}

/** 开始当天为第 1 天；开始前为 0。 */
export function computeElapsedDays(startAt: number, now: number): number {
  const startDay = startOfLocalDay(startAt);
  const nowDay = startOfLocalDay(now);
  if (nowDay < startDay) return 0;
  return Math.floor((nowDay - startDay) / MS_DAY) + 1;
}

export function splitDuration(ms: number): {
  days: number;
  hours: number;
  minutes: number;
  seconds: number;
} {
  const safe = Math.max(0, Math.floor(ms));
  const days = Math.floor(safe / MS_DAY);
  const rem = safe % MS_DAY;
  const hours = Math.floor(rem / MS_HOUR);
  const rem2 = rem % MS_HOUR;
  const minutes = Math.floor(rem2 / MS_MINUTE);
  const seconds = Math.floor((rem2 % MS_MINUTE) / 1000);
  return { days, hours, minutes, seconds };
}

export function formatDurationText(ms: number): string {
  const { days, hours, minutes, seconds } = splitDuration(ms);
  return `${days}天 ${pad2(hours)}:${pad2(minutes)}:${pad2(seconds)}`;
}

function monthsBetween(startAt: number, now: number): number {
  if (now < startAt) return 0;
  const start = new Date(startAt);
  const end = new Date(now);
  let months = (end.getFullYear() - start.getFullYear()) * 12 + (end.getMonth() - start.getMonth());
  const startDay = start.getDate();
  const endDay = end.getDate();
  const startTod = start.getHours() * 3600 + start.getMinutes() * 60 + start.getSeconds();
  const endTod = end.getHours() * 3600 + end.getMinutes() * 60 + end.getSeconds();
  if (endDay < startDay || (endDay === startDay && endTod < startTod)) {
    months -= 1;
  }
  return Math.max(0, months);
}

export function countElapsedPeriods(
  startAt: number,
  now: number,
  period: CounterStepPeriod,
): number {
  if (now < startAt) return 0;
  const elapsed = now - startAt;
  switch (period) {
    case 'minute':
      return Math.floor(elapsed / MS_MINUTE);
    case 'hour':
      return Math.floor(elapsed / MS_HOUR);
    case 'day':
      return Math.floor(elapsed / MS_DAY);
    case 'week':
      return Math.floor(elapsed / MS_WEEK);
    case 'month':
      return monthsBetween(startAt, now);
    default:
      return 0;
  }
}

function periodLabel(period: CounterStepPeriod): string {
  return (
    {
      minute: '每分钟',
      hour: '每小时',
      day: '每天',
      week: '每周',
      month: '每月',
    }[period] ?? '每期'
  );
}

export function defaultDisplayFormatForMode(mode: CounterMode): CounterDisplayFormat {
  if (mode === 'day_up') return 'days';
  if (mode === 'time_up' || mode === 'countdown') return 'duration';
  return 'number';
}

export function coerceDisplayFormatForMode(
  mode: CounterMode,
  format: string | undefined | null,
): CounterDisplayFormat {
  const fallback = defaultDisplayFormatForMode(mode);
  if (mode === 'day_up') return 'days';
  if (mode === 'time_up' || mode === 'countdown') return 'duration';
  if (format === 'number' || format === 'currency' || format === 'percent') return format;
  return fallback;
}

export function normalizeCounterStepValue(raw: unknown): number {
  const n = Number(raw);
  if (!Number.isFinite(n)) return 1;
  return Math.abs(n);
}

export function formatCounterNumber(
  value: number,
  options: {
    format: CounterDisplayFormat;
    decimalPlaces: number | null;
    useThousands: boolean;
    /** 「默认」位数的统计范围，缺省只看当前值 */
    precisionValues?: Array<number | null>;
  },
): string {
  const { format, decimalPlaces, useThousands } = options;
  if (format === 'duration') return formatDurationText(Math.max(0, value));
  if (format === 'days') {
    const n = Math.trunc(value);
    return useThousands ? n.toLocaleString('zh-CN') : String(n);
  }
  const places = resolveDisplayDecimalPlaces(
    decimalPlaces,
    options.precisionValues ?? [value],
    format === 'percent',
  );
  const text = formatDisplayDecimal(value, places, {
    locale: 'en-US',
    grouping: useThousands && format !== 'percent',
  });
  return format === 'percent' ? `${text}%` : text;
}

function applyTargetClamp(
  value: number,
  options: { target: number | null; mode: 'up' | 'down'; onReach: CounterOnReach },
): number {
  const { target, mode, onReach } = options;
  if (target === null || !Number.isFinite(target) || onReach !== 'stop') return value;
  if (mode === 'up') return Math.min(value, target);
  return Math.max(value, target);
}

export function buildCounterRuleHint(config: CounterConfig): string {
  if (!config.showRuleHint) return '';
  if (config.mode === 'day_up') return '每天 +1';
  if (config.mode === 'time_up' || config.mode === 'countdown') return '';
  const abs = Math.abs(config.stepValue);
  const formatted = Number.isInteger(abs) ? String(abs) : String(abs);
  const sign = config.mode === 'number_down' ? '-' : '+';
  return `${periodLabel(config.stepPeriod)} ${sign}${formatted}${config.suffix}`;
}

export function resolveCounterRefreshMs(config: CounterConfig): number {
  if (config.startPending && config.mode !== 'countdown') return 0;
  if (config.mode === 'time_up' || config.mode === 'countdown') return 1000;
  if (config.mode === 'day_up') return 60_000;
  if (config.stepPeriod === 'minute') return 1000;
  if (config.stepPeriod === 'hour') return 60_000;
  return 60_000;
}

function supportsSaveStart(mode: CounterMode): boolean {
  return mode === 'day_up' || mode === 'time_up' || mode === 'number_up' || mode === 'number_down';
}

function readCounterMode(style: Record<string, unknown> | undefined | null): CounterMode {
  const modeRaw = String(style?.counterMode ?? 'day_up');
  if (['day_up', 'time_up', 'countdown', 'number_up', 'number_down'].includes(modeRaw)) {
    return modeRaw as CounterMode;
  }
  return 'day_up';
}

function readCounterStepPeriod(
  style: Record<string, unknown> | undefined | null,
): CounterStepPeriod {
  const periodRaw = String(style?.counterStepPeriod ?? 'day');
  if (['minute', 'hour', 'day', 'week', 'month'].includes(periodRaw)) {
    return periodRaw as CounterStepPeriod;
  }
  return 'day';
}

function readCounterTargetValue(
  style: Record<string, unknown> | undefined | null,
  mode: CounterMode,
  initialValue: number,
): number | null {
  const targetRaw = style?.counterTargetValue;
  const targetNum = Number(targetRaw);
  if (
    targetRaw === '' ||
    targetRaw === null ||
    targetRaw === undefined ||
    !Number.isFinite(targetNum)
  ) {
    return null;
  }
  let targetValue = targetNum;
  if (mode === 'day_up') targetValue = Math.max(1, Math.trunc(targetValue));
  if (mode === 'number_up' && Number.isFinite(initialValue) && targetValue < initialValue) {
    targetValue = initialValue;
  }
  if (mode === 'number_down' && Number.isFinite(initialValue) && targetValue > initialValue) {
    targetValue = initialValue;
  }
  return targetValue;
}

/** 从组件 style 归一化计时计数配置；分支多属字段兼容，保持单入口。 */
// eslint-disable-next-line complexity -- style 字段兼容分支多
export function readCounterConfig(
  style: Record<string, unknown> | undefined | null,
): CounterConfig {
  const mode = readCounterMode(style);
  const stepPeriod = readCounterStepPeriod(style);
  const startMode: CounterStartMode =
    supportsSaveStart(mode) && style?.counterStartMode === 'on_save' ? 'on_save' : 'specified';
  const startPending = supportsSaveStart(mode) && style?.counterStartPending === true;
  const initialValueRaw = Number(style?.counterInitialValue);
  const initialValue = Number.isFinite(initialValueRaw) ? initialValueRaw : 0;
  return {
    mode,
    startMode,
    startPending,
    startAt: String(style?.counterStartAt ?? ''),
    targetAt: String(style?.counterTargetAt ?? ''),
    initialValue,
    targetValue: readCounterTargetValue(style, mode, initialValue),
    stepValue: normalizeCounterStepValue(style?.counterStepValue),
    stepPeriod,
    onReachTarget: style?.counterOnReach === 'continue' ? 'continue' : 'stop',
    expiredMessage: String(style?.counterExpiredMessage ?? '已到期'),
    displayFormat: coerceDisplayFormatForMode(mode, String(style?.counterDisplayFormat ?? '')),
    prefix: String(style?.counterPrefix ?? ''),
    suffix: String(style?.counterSuffix ?? ''),
    decimalPlaces: parseManualDecimalPlaces(style?.decimalPlaces ?? style?.counterDecimalPlaces),
    useThousands: style?.useThousands !== false && style?.counterUseThousands !== false,
    showRuleHint: style?.showRuleHint !== false && style?.counterShowRuleHint !== false,
  };
}

function hasCurrencyPrefix(prefix: string): boolean {
  const text = prefix.trim();
  if (!text) return false;
  return /[¥￥$€£]|USD|CNY|RMB/i.test(text);
}

function counterPlaceholderResult(options: {
  prefix: string;
  suffix: string;
  ruleHint: string;
  refreshMs: number;
}): CounterComputeResult {
  return {
    primaryText: `${options.prefix}—${options.suffix}`,
    secondaryText: '',
    ruleHint: options.ruleHint,
    refreshMs: options.refreshMs,
    expired: false,
    pending: false,
  };
}

function computeDayUpCounter(config: CounterConfig, now: number): CounterComputeResult {
  const refreshMs = resolveCounterRefreshMs(config);
  const ruleHint = buildCounterRuleHint(config);
  const startAt = parseCounterTimestamp(config.startAt);
  if (startAt === null) {
    return counterPlaceholderResult({
      prefix: config.prefix,
      suffix: config.suffix,
      ruleHint,
      refreshMs,
    });
  }
  let days = computeElapsedDays(startAt, now);
  if (config.targetValue !== null && config.onReachTarget === 'stop') {
    days = Math.min(days, Math.max(1, Math.trunc(config.targetValue)));
  }
  const primary = formatCounterNumber(days, {
    format: 'days',
    decimalPlaces: 0,
    useThousands: config.useThousands,
  });
  const secondary =
    config.targetValue !== null
      ? `/ ${formatCounterNumber(config.targetValue, {
          format: 'days',
          decimalPlaces: 0,
          useThousands: config.useThousands,
        })} 天`
      : '天';
  return {
    primaryText: `${config.prefix}${primary}${config.suffix}`,
    secondaryText: secondary,
    ruleHint,
    refreshMs,
    expired: false,
    pending: false,
  };
}

function computeTimeUpCounter(config: CounterConfig, now: number): CounterComputeResult {
  const refreshMs = resolveCounterRefreshMs(config);
  const startAt = parseCounterTimestamp(config.startAt);
  if (startAt === null) {
    return counterPlaceholderResult({
      prefix: config.prefix,
      suffix: config.suffix,
      ruleHint: '',
      refreshMs,
    });
  }
  return {
    primaryText: `${config.prefix}${formatDurationText(Math.max(0, now - startAt))}${config.suffix}`,
    secondaryText: '',
    ruleHint: '',
    refreshMs,
    expired: false,
    pending: false,
  };
}

function computeCountdownCounter(config: CounterConfig, now: number): CounterComputeResult {
  const refreshMs = resolveCounterRefreshMs(config);
  const targetAt = parseCounterTimestamp(config.targetAt);
  if (targetAt === null) {
    return counterPlaceholderResult({
      prefix: config.prefix,
      suffix: config.suffix,
      ruleHint: '',
      refreshMs,
    });
  }
  if (now >= targetAt) {
    const message = config.expiredMessage.trim() || '已到期';
    return {
      primaryText: `${config.prefix}${message}${config.suffix}`,
      secondaryText: '',
      ruleHint: '',
      refreshMs,
      expired: true,
      pending: false,
    };
  }
  return {
    primaryText: `${config.prefix}${formatDurationText(targetAt - now)}${config.suffix}`,
    secondaryText: '',
    ruleHint: '',
    refreshMs,
    expired: false,
    pending: false,
  };
}

function computeNumericCounter(config: CounterConfig, now: number): CounterComputeResult {
  const refreshMs = resolveCounterRefreshMs(config);
  const ruleHint = buildCounterRuleHint(config);
  const startAt = parseCounterTimestamp(config.startAt);
  if (startAt === null) {
    return counterPlaceholderResult({
      prefix: config.prefix,
      suffix: config.suffix,
      ruleHint,
      refreshMs,
    });
  }
  const periods = countElapsedPeriods(startAt, now, config.stepPeriod);
  const delta = periods * config.stepValue;
  let value =
    config.mode === 'number_down' ? config.initialValue - delta : config.initialValue + delta;
  if (config.mode === 'number_down') {
    const floor =
      config.targetValue !== null && Number.isFinite(config.targetValue) ? config.targetValue : 0;
    value = applyTargetClamp(value, {
      target: floor,
      mode: 'down',
      onReach: config.onReachTarget,
    });
  } else {
    value = applyTargetClamp(value, {
      target: config.targetValue,
      mode: 'up',
      onReach: config.onReachTarget,
    });
  }

  const format = coerceDisplayFormatForMode(config.mode, config.displayFormat);
  let primary = formatCounterNumber(value, {
    format,
    decimalPlaces: config.decimalPlaces,
    useThousands: config.useThousands,
    precisionValues: [config.initialValue, config.stepValue, config.targetValue, value],
  });
  if (format === 'currency' && !hasCurrencyPrefix(config.prefix)) {
    primary = `¥${primary}`;
  }
  return {
    primaryText: `${config.prefix}${primary}${config.suffix}`,
    secondaryText: '',
    ruleHint,
    refreshMs,
    expired: false,
    pending: false,
  };
}

export function computeCounter(
  config: CounterConfig,
  nowInput: number = Date.now(),
): CounterComputeResult {
  const now = Number.isFinite(nowInput) ? nowInput : Date.now();

  if (config.startPending && config.mode !== 'countdown') {
    return {
      primaryText: `${config.prefix}保存后开始${config.suffix}`,
      secondaryText: '',
      ruleHint: buildCounterRuleHint(config),
      refreshMs: 0,
      expired: false,
      pending: true,
    };
  }

  if (config.mode === 'day_up') return computeDayUpCounter(config, now);
  if (config.mode === 'time_up') return computeTimeUpCounter(config, now);
  if (config.mode === 'countdown') return computeCountdownCounter(config, now);
  return computeNumericCounter(config, now);
}

export function defaultCounterStartAt(now = new Date()): string {
  const y = now.getFullYear();
  const m = pad2(now.getMonth() + 1);
  const d = pad2(now.getDate());
  return `${y}-${m}-${d}`;
}

export function defaultCounterDateTime(now = new Date()): string {
  const y = now.getFullYear();
  const m = pad2(now.getMonth() + 1);
  const d = pad2(now.getDate());
  const hh = pad2(now.getHours());
  const mm = pad2(now.getMinutes());
  const ss = pad2(now.getSeconds());
  return `${y}-${m}-${d} ${hh}:${mm}:${ss}`;
}

type CounterStartBackup = {
  widgetId: string;
  counterStartAt: unknown;
  counterStartPending: unknown;
};

/**
 * 保存前：仅处理 pending 的计时计数，写入当前时间并清除 pending。
 * 返回回滚函数，供保存失败时恢复。
 */
export function applyCounterStartsBeforeSave(
  widgets: Array<{ widgetId: string; widgetType: string; style?: Record<string, unknown> }>,
  now = new Date(),
): () => void {
  const backups: CounterStartBackup[] = [];
  for (const widget of widgets) {
    const style = widget.style;
    const mode = String(style?.counterMode ?? 'day_up') as CounterMode;
    const canStart =
      widget.widgetType === 'counter' &&
      Boolean(style) &&
      style?.counterStartPending === true &&
      supportsSaveStart(mode);
    if (canStart && style) {
      backups.push({
        widgetId: widget.widgetId,
        counterStartAt: style.counterStartAt,
        counterStartPending: style.counterStartPending,
      });
      style.counterStartAt =
        mode === 'day_up' ? defaultCounterStartAt(now) : defaultCounterDateTime(now);
      style.counterStartPending = false;
      style.counterStartMode = 'on_save';
    }
  }
  return () => {
    for (const backup of backups) {
      const widget = widgets.find((item) => item.widgetId === backup.widgetId);
      if (widget?.style) {
        widget.style.counterStartAt = backup.counterStartAt;
        widget.style.counterStartPending = backup.counterStartPending;
      }
    }
  };
}
