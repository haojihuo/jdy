import {
  fixNumberTextDecimals,
  normalizeNumberText,
  shiftNumberText,
} from '@/views/form-designer/utils/number-text';

/** 列表数字列与高级搜索共用的显示设置。兼容 formatType / numberFormat 两套键。 */
export interface NumberDisplaySettings {
  formatType: 'number' | 'percent';
  decimalEnabled: boolean;
  precision: number;
  thousandSeparator: boolean;
}

/**
 * 读数字显示设置。
 * 新数据写 numberFormat，旧数据写 formatType；小数位和千分符同样有两套键。
 */
export function readNumberDisplaySettings(
  specialSettings: Record<string, unknown> | undefined,
): NumberDisplaySettings {
  const settings = specialSettings ?? {};
  const rawFormatType = String(settings.formatType || settings.numberFormat || 'number');
  const precisionRaw = settings.precision;
  const precisionNumber =
    precisionRaw === null || precisionRaw === undefined || precisionRaw === ''
      ? 0
      : Number(precisionRaw);
  const decimalEnabled =
    typeof settings.decimalEnabled === 'boolean'
      ? settings.decimalEnabled
      : Boolean(settings.keepDecimalDigits);
  const thousandSeparator =
    typeof settings.thousandSeparator === 'boolean'
      ? settings.thousandSeparator
      : Boolean(settings.showThousandsSeparator);
  return {
    formatType: rawFormatType === 'percent' ? 'percent' : 'number',
    decimalEnabled,
    precision: Number.isFinite(precisionNumber) ? Math.max(0, precisionNumber) : 0,
    thousandSeparator,
  };
}

function addThousandsSeparator(valueText: string): string {
  const [intPart, decimalPart] = valueText.split('.');
  const withSeparator = String(intPart).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
  return decimalPart !== undefined ? `${withSeparator}.${decimalPart}` : withSeparator;
}

/**
 * 与数据管理列表同一套数字显示。
 * 百分比先把小数点右移两位，再按小数位四舍五入，最后加 %。
 */
export function formatNumberDisplayText(value: unknown, settings: NumberDisplaySettings): string {
  if (value === '' || value === null || value === undefined) return '';
  let text = settings.formatType === 'percent' ? shiftNumberText(String(value), 2) : String(value);
  text = normalizeNumberText(text);
  if (settings.decimalEnabled) {
    text = fixNumberTextDecimals(text, Math.min(100, settings.precision));
  }
  if (settings.formatType === 'number' && settings.thousandSeparator) {
    text = addThousandsSeparator(text);
  }
  if (settings.formatType === 'percent') return `${text}%`;
  return text;
}

/**
 * 非接口模式的百分比包含：先按列表规则格式化存量值，再对显示文本做字面包含。
 * 空搜索词视为不限制。接口查询不走这里。
 */
export function percentDisplayContains(
  stored: unknown,
  settings: NumberDisplaySettings,
  typed: string,
): boolean {
  const needle = typed.trim();
  if (!needle) return true;
  return formatNumberDisplayText(stored, settings).includes(needle);
}
