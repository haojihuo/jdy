/**
 * 数字字段最多 15 位有效数字：该范围内的十进制数存成 double 再读出与原文一致，
 * 因此录入与展示按文本处理，提交时转成 number 保存。
 */
export const NUMBER_MAX_SIGNIFICANT_DIGITS = 15;

export const NUMBER_DIGITS_LIMIT_MESSAGE =
  '数字最多 15 位有效数字，编号等长数字请使用单行文本字段。';

export function isNumberText(value: string): boolean {
  return /^[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:e[+-]?\d+)?$/i.test(value);
}

/** 有效数字位数：去掉符号、指数、小数点后，再去掉首尾的零；非数字文本返回 0。 */
export function countSignificantDigits(value: string): number {
  if (!isNumberText(value)) return 0;
  const mantissa = value.replace(/^[+-]/, '').split(/e/i)[0];
  return mantissa.replace('.', '').replace(/^0+/, '').replace(/0+$/, '').length;
}

export function exceedsNumberDigitLimit(value: string): boolean {
  return countSignificantDigits(value) > NUMBER_MAX_SIGNIFICANT_DIGITS;
}

/**
 * 提交用：合法且不超过 15 位有效数字的数字文本转成 number，空值转 null。
 * 超长或非数字内容原样返回，由后端保留，避免静默丢精度。
 */
export function toStoredNumber(value: unknown): unknown {
  if (value === '' || value === null || value === undefined) return null;
  if (typeof value === 'number') return Number.isFinite(value) ? value : null;
  if (typeof value !== 'string') return value;
  const text = value.trim();
  if (!text) return null;
  if (!isNumberText(text) || exceedsNumberDigitLimit(text)) return value;
  const num = Number(text);
  return Number.isFinite(num) ? num : value;
}

/** 按小数位四舍五入（逢五进一，远离零），在文本上进位，不经过浮点数；科学计数法原样返回。 */
export function roundNumberText(value: string, digits: number): string {
  if (!isNumberText(value) || /e/i.test(value)) return value;
  const negative = value.startsWith('-');
  const [integer, fraction = ''] = value.replace(/^[+-]/, '').split('.');
  if (fraction.length <= digits) return value;

  const kept = `${integer}${fraction.slice(0, digits)}` || '0';
  const rounded =
    fraction[digits] >= '5' ? (BigInt(kept) + 1n).toString().padStart(kept.length, '0') : kept;
  const pointAt = rounded.length - digits;
  const text = digits > 0 ? `${rounded.slice(0, pointAt)}.${rounded.slice(pointAt)}` : rounded;
  return normalizeNumberText(`${negative ? '-' : ''}${text}`);
}

/** 展示用：按小数位四舍五入后补足末尾零，如 2 位时 0.666 → 0.67、13 → 13.00。 */
export function fixNumberTextDecimals(value: string, digits: number): string {
  if (!isNumberText(value) || /e/i.test(value)) return value;
  const [integer, fraction = ''] = roundNumberText(value, digits).split('.');
  return digits > 0 ? `${integer}.${fraction.padEnd(digits, '0')}` : integer;
}

/** 去掉无意义的前导零、小数末尾零；整数末尾零和有效数字保持不变。 */
export function normalizeNumberText(value: string): string {
  if (!isNumberText(value)) return value;
  const [mantissa, exponent] = value.toLowerCase().split('e');
  const negative = mantissa.startsWith('-');
  const [integer, fraction = ''] = mantissa.replace(/^[+-]/, '').split('.');
  const whole = integer.replace(/^0+/, '') || '0';
  const decimal = fraction.replace(/0+$/, '');
  if (whole === '0' && !decimal) return '0';
  const normalized = `${negative ? '-' : ''}${whole}${decimal ? `.${decimal}` : ''}`;
  return exponent === undefined ? normalized : `${normalized}e${BigInt(exponent)}`;
}

/** 百分比量纲转换只移动小数点，不经过浮点数。 */
export function shiftNumberText(value: string, places: number): string {
  if (!isNumberText(value)) return value;
  const exponential = /^(.+?)[eE]([+-]?\d+)$/.exec(value);
  if (exponential) return `${exponential[1]}e${BigInt(exponential[2]) + BigInt(places)}`;
  const sign = /^[+-]/.test(value) ? value[0] : '';
  const unsigned = sign ? value.slice(1) : value;
  const [integer, fraction = ''] = unsigned.split('.');
  const digits = integer + fraction;
  const point = integer.length + places;
  let result: string;
  if (point <= 0) result = `0.${'0'.repeat(-point)}${digits}`;
  else if (point >= digits.length) result = digits + '0'.repeat(point - digits.length);
  else result = `${digits.slice(0, point)}.${digits.slice(point)}`;
  return sign + result.replace(/^0+(?=\d)/, '');
}
