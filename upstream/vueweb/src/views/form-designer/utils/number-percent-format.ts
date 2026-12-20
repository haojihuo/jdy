/**
 * 数字字段「格式=百分比」的量纲约定。
 *
 * model 里存的是规范比值（0.13），与前端 parseNumericish、后端 CleanFormulaEvaluator
 * 对 "13%" 的解析结果一致，因此公式与后端计算都不需要感知格式。
 * 百分比只是显示层的事：展示时换成百分比量纲（13）并加 % 后缀，录入时换回比值。
 */

/** 展示方向的噪声收敛位数：0.07 * 100 会得到 7.000000000000001 */
const DISPLAY_FIXED_DIGITS = 10;

/** 录入方向小数位会右移两位，留出更多位数避免截断用户输入 */
const MODEL_FIXED_DIGITS = 12;

export function isPercentNumberFormat(
  specialSettings: Record<string, unknown> | undefined,
): boolean {
  return String(specialSettings?.numberFormat ?? 'number') === 'percent';
}

/** 规范比值 → 百分比量纲：0.13 → 13 */
export function toPercentDisplayNumber(ratio: number): number {
  if (!Number.isFinite(ratio)) return ratio;
  return Number((ratio * 100).toFixed(DISPLAY_FIXED_DIGITS));
}

/** 百分比量纲 → 规范比值：13 → 0.13 */
export function toPercentModelNumber(displayNumber: number): number {
  if (!Number.isFinite(displayNumber)) return displayNumber;
  return Number((displayNumber / 100).toFixed(MODEL_FIXED_DIGITS));
}

export type NumberFormatKind = 'number' | 'percent';

/** 某一格式下的小数位 / 千分符设置 */
export interface NumberFormatDisplaySettings {
  keepDecimalDigits: boolean;
  precision: number;
  showThousandsSeparator: boolean;
}

/** 各格式最近一次的设置，切回时恢复；使用方只读平铺字段，不读这里 */
export type NumberFormatMemory = Partial<Record<NumberFormatKind, NumberFormatDisplaySettings>>;

const PRECISION_MAX = 6;

const DEFAULT_DISPLAY_SETTINGS: NumberFormatDisplaySettings = {
  keepDecimalDigits: false,
  precision: 0,
  showThousandsSeparator: false,
};

function clampPrecision(raw: unknown): number {
  const n = Number(raw ?? 0);
  return Number.isFinite(n) ? Math.min(PRECISION_MAX, Math.max(0, Math.trunc(n))) : 0;
}

function readDisplaySettings(source: Record<string, unknown>): NumberFormatDisplaySettings {
  return {
    keepDecimalDigits: source.keepDecimalDigits === true,
    precision: clampPrecision(source.precision),
    showThousandsSeparator: source.showThousandsSeparator === true,
  };
}

function readFormatMemory(raw: unknown): NumberFormatMemory {
  if (!raw || typeof raw !== 'object' || Array.isArray(raw)) return {};
  const memory: NumberFormatMemory = {};
  for (const kind of ['number', 'percent'] as const) {
    const entry = (raw as Record<string, unknown>)[kind];
    if (entry && typeof entry === 'object' && !Array.isArray(entry)) {
      memory[kind] = readDisplaySettings(entry as Record<string, unknown>);
    }
  }
  return memory;
}

/**
 * 切换数字格式：记下当前格式的小数位 / 千分符，恢复目标格式上次的设置（首次用默认值）。
 * 返回需写回 specialSettings 的字段；格式未变时返回空对象。
 * 百分比不支持千分符，写回时固定为 false，避免未区分格式的使用方误加千分位。
 */
export function buildNumberFormatSwitchPatch(
  specialSettings: Record<string, unknown> | undefined,
  nextFormat: NumberFormatKind,
): Record<string, unknown> {
  const settings = specialSettings ?? {};
  const prevFormat: NumberFormatKind = isPercentNumberFormat(settings) ? 'percent' : 'number';
  if (prevFormat === nextFormat) return {};

  const memory = readFormatMemory(settings.numberFormatMemory);
  memory[prevFormat] = readDisplaySettings(settings);
  const restored = memory[nextFormat] ?? DEFAULT_DISPLAY_SETTINGS;

  return {
    numberFormat: nextFormat,
    keepDecimalDigits: restored.keepDecimalDigits,
    precision: restored.precision,
    showThousandsSeparator: nextFormat === 'percent' ? false : restored.showThousandsSeparator,
    numberFormatMemory: memory,
  };
}
