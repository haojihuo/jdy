import type { DateTimeGroupMode } from '../types/flowAggregate';
import {
  DATETIME_GROUP_MODES,
  defaultDateTimeGroupMode,
  isDateTimeFieldType,
} from '../types/flowAggregate';

export { DATETIME_GROUP_MODES, defaultDateTimeGroupMode, isDateTimeFieldType };

/** 将配置中的分组方式规范为受支持的中文粒度 */
export function normalizeDateTimeGroupMode(
  raw: unknown,
  fieldType?: string,
): DateTimeGroupMode | undefined {
  const s = String(raw ?? '').trim();
  if ((DATETIME_GROUP_MODES as readonly string[]).includes(s)) {
    return s as DateTimeGroupMode;
  }
  if (fieldType && isDateTimeFieldType(fieldType)) {
    return defaultDateTimeGroupMode(fieldType);
  }
  return undefined;
}

function pad2(n: number): string {
  return String(n).padStart(2, '0');
}

/** 将单元格值规范为 `YYYY-MM-DD HH:mm:ss` 形态便于截断 */
export function toNormalizedDateTimeString(value: unknown): string | null {
  if (value === null || value === undefined) return null;
  if (value instanceof Date) {
    if (Number.isNaN(value.getTime())) return null;
    return `${value.getFullYear()}-${pad2(value.getMonth() + 1)}-${pad2(value.getDate())} ${pad2(value.getHours())}:${pad2(value.getMinutes())}:${pad2(value.getSeconds())}`;
  }
  let s = String(value).trim();
  if (s === '') return null;
  if (/^\d{10,13}$/.test(s)) {
    const n = Number(s);
    const ms = s.length <= 10 ? n * 1000 : n;
    return toNormalizedDateTimeString(new Date(ms));
  }
  s = s
    .replace('T', ' ')
    .replace(/\.\d+Z?$/i, '')
    .trim();
  return s;
}

/**
 * 按分组粒度截断/格式化时间字段（与后端 AggregateDateGroupMode 对齐）。
 */
export function formatGroupFieldValue(value: unknown, mode: DateTimeGroupMode): string | null {
  const s = toNormalizedDateTimeString(value);
  if (!s) return null;
  switch (mode) {
    case '年':
      return s.slice(0, 4);
    case '年-月':
      return s.length >= 7 ? s.slice(0, 7) : s.slice(0, 4);
    case '年-月-日':
      return s.length >= 10 ? s.slice(0, 10) : s.slice(0, Math.min(10, s.length));
    case '年-月-日 时':
      return s.length >= 13 ? s.slice(0, 13) : s.slice(0, Math.min(13, s.length));
    case '年-月-日 时:分':
      return s.length >= 16 ? s.slice(0, 16) : s.slice(0, Math.min(16, s.length));
    case '年-月-日 时:分:秒':
      return s.length >= 19 ? s.slice(0, 19) : s.slice(0, Math.min(19, s.length));
    default:
      return s;
  }
}
