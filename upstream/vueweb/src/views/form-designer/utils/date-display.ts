/** 与「表单设计器.html」中日期/日期范围类型选项、占位与预览文案一致 */

import dayjs from 'dayjs';

export const DATE_TYPE_SELECT_OPTIONS: { label: string; value: string }[] = [
  { label: '年-月', value: 'YYYY-MM' },
  { label: '年-月-日', value: 'YYYY-MM-DD' },
  { label: '年-月-日 时:分', value: 'YYYY-MM-DD HH:mm' },
  { label: '年-月-日 时:分:秒', value: 'YYYY-MM-DD HH:mm:ss' },
];

const ALLOWED_FORMATS = new Set(DATE_TYPE_SELECT_OPTIONS.map((o) => o.value));

export function normalizeDateTypeFormat(format: string | undefined): string {
  const v = String(format || '').trim();
  return ALLOWED_FORMATS.has(v) ? v : 'YYYY-MM-DD';
}

export function getDateTypeLabel(format: string | undefined): string {
  const v = normalizeDateTypeFormat(format);
  return DATE_TYPE_SELECT_OPTIONS.find((o) => o.value === v)?.label ?? '';
}

const DATE_TIME_DEFAULT_PLACEHOLDERS = new Set(['请选择日期', '请选择日期时间']);

/** 不带时间的类型用「请选择日期」，带时分的类型用「请选择日期时间」。 */
export function getDateTimeDefaultPlaceholder(format: string | undefined): string {
  const fmt = normalizeDateTypeFormat(format);
  const withTime = fmt === 'YYYY-MM-DD HH:mm' || fmt === 'YYYY-MM-DD HH:mm:ss';
  return withTime ? '请选择日期时间' : '请选择日期';
}

/**
 * 占位还是某一档默认文案时，按当前类型显示。
 * 用户自己写过的占位保持原样。
 */
export function resolveDateTimePlaceholder(
  format: string | undefined,
  placeholder: unknown,
): string {
  const expected = getDateTimeDefaultPlaceholder(format);
  const text = String(placeholder ?? '').trim();
  if (!text || DATE_TIME_DEFAULT_PLACEHOLDERS.has(text)) return expected;
  return text;
}

export function getDateRangeDefaultPlaceholder(
  format: string | undefined,
  edge: 'start' | 'end',
): string {
  const fmt = normalizeDateTypeFormat(format);
  const isTimeRange = fmt === 'YYYY-MM-DD HH:mm' || fmt === 'YYYY-MM-DD HH:mm:ss';
  if (edge === 'start') return isTimeRange ? '开始时间' : '开始日期';
  return isTimeRange ? '结束时间' : '结束日期';
}

/** 按字段 format 格式化当前系统时间（与 ElDatePicker value-format 一致） */
export function formatCurrentTimeByFieldFormat(
  format: string | undefined,
  now: Date = new Date(),
): string {
  return dayjs(now).format(normalizeDateTypeFormat(format));
}
