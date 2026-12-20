import dayjs from 'dayjs';
import customParseFormat from 'dayjs/plugin/customParseFormat';
import { normalizeDateTypeFormat } from './date-display';

/**
 * 严格格式解析依赖该插件的第三个参数。
 * extend 可重复调用，只作用于显式传入 strict 的解析，不改变 dayjs(value) 的默认语义。
 */
dayjs.extend(customParseFormat);

export type StrictDateParseResult = { ok: true; value: string } | { ok: false; message: string };

export function invalidDateInputMessage(format: string | undefined): string {
  return `请输入有效日期（${normalizeDateTypeFormat(format)}）`;
}

/**
 * 按字段格式校验手工输入的原文。
 * 空字符串视为清空。非空必须同时通过严格解析，并且按同一格式格式化后与原文一致，
 * 这样 2 月 29 日、4 月 31 日这类会被宽松解析滚到下个月的值会在进入模型前被拒绝。
 */
export function parseStrictDateInput(
  raw: unknown,
  format: string | undefined,
): StrictDateParseResult {
  const fmt = normalizeDateTypeFormat(format);
  const text = String(raw ?? '').trim();
  if (!text) return { ok: true, value: '' };

  const parsed = dayjs(text, fmt, true);
  if (!parsed.isValid() || parsed.format(fmt) !== text) {
    return { ok: false, message: invalidDateInputMessage(fmt) };
  }
  return { ok: true, value: parsed.format(fmt) };
}

/** 与日期面板一致：开始晚于结束才算倒序，同一时刻允许。比较用字段格式的精度，不按字符串。 */
export function isDateRangeOutOfOrder(
  start: string,
  end: string,
  format: string | undefined,
): boolean {
  const fmt = normalizeDateTypeFormat(format);
  const left = dayjs(start, fmt, true);
  const right = dayjs(end, fmt, true);
  if (!left.isValid() || !right.isValid()) return false;
  return left.isAfter(right);
}

export function incompleteDateRangeMessage(format: string | undefined): string {
  return `请输入完整的日期范围（${normalizeDateTypeFormat(format)}）`;
}

export function reversedDateRangeMessage(format: string | undefined): string {
  const fmt = normalizeDateTypeFormat(format);
  return fmt.includes('HH') ? '结束时间不能早于开始时间' : '结束日期不能早于开始日期';
}
