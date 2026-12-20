/** 筛选条件日期比对：按条件值精度（月 / 日 / 时刻）对齐，避免「等于某天」对不上带时分秒的提交时间。 */

export function normalizeFilterDateText(value: unknown): string {
  if (value === null || value === undefined) return '';
  return String(value).trim();
}

export function parseFilterComparableDate(value: unknown): number | null {
  const text = normalizeFilterDateText(value);
  if (!text) return null;
  if (/^\d{4}-\d{2}$/.test(text)) {
    const parsed = Date.parse(`${text}-01T00:00:00`);
    return Number.isFinite(parsed) ? parsed : null;
  }
  const parsed = Date.parse(text.replace(/\./g, '-').replace(' ', 'T'));
  return Number.isFinite(parsed) ? parsed : null;
}

export function inferFilterDatePrecision(value: string): 'month' | 'day' | 'datetime' {
  const text = normalizeFilterDateText(value);
  if (/^\d{4}-\d{2}$/.test(text)) return 'month';
  if (/^\d{4}-\d{2}-\d{2}$/.test(text)) return 'day';
  return 'datetime';
}

export function filterDateCompareToken(
  ts: number,
  precision: 'month' | 'day' | 'datetime',
): string {
  const d = new Date(ts);
  const y = d.getFullYear();
  const m = String(d.getMonth() + 1).padStart(2, '0');
  const day = String(d.getDate()).padStart(2, '0');
  if (precision === 'month') return `${y}-${m}`;
  if (precision === 'day') return `${y}-${m}-${day}`;
  const hh = String(d.getHours()).padStart(2, '0');
  const mm = String(d.getMinutes()).padStart(2, '0');
  const ss = String(d.getSeconds()).padStart(2, '0');
  return `${y}-${m}-${day} ${hh}:${mm}:${ss}`;
}

export function filterDateRangeBoundTs(raw: string, ts: number, endOfUnit: boolean): number {
  const precision = inferFilterDatePrecision(raw);
  const d = new Date(ts);
  if (precision === 'month') {
    if (endOfUnit) {
      return new Date(d.getFullYear(), d.getMonth() + 1, 0, 23, 59, 59, 999).getTime();
    }
    return new Date(d.getFullYear(), d.getMonth(), 1, 0, 0, 0, 0).getTime();
  }
  if (precision === 'day') {
    if (endOfUnit) {
      return new Date(d.getFullYear(), d.getMonth(), d.getDate(), 23, 59, 59, 999).getTime();
    }
    return new Date(d.getFullYear(), d.getMonth(), d.getDate(), 0, 0, 0, 0).getTime();
  }
  return ts;
}

export function matchFilterDateOperator(params: {
  raw: unknown;
  operator: string;
  value: string;
  valueEnd?: string;
}): boolean {
  const actualTs = parseFilterComparableDate(params.raw);
  if (params.operator === 'empty') return actualTs === null;
  if (params.operator === 'not_empty') return actualTs !== null;
  if (actualTs === null) return false;

  if (params.operator === 'between') {
    const startRaw = normalizeFilterDateText(params.value);
    const endRaw = normalizeFilterDateText(params.valueEnd ?? '');
    const startTs = parseFilterComparableDate(startRaw);
    const endTs = parseFilterComparableDate(endRaw);
    if (startTs === null || endTs === null) return true;
    const startBound = filterDateRangeBoundTs(startRaw, startTs, false);
    const endBound = filterDateRangeBoundTs(endRaw, endTs, true);
    return actualTs >= startBound && actualTs <= endBound;
  }

  const expectedRaw = normalizeFilterDateText(params.value);
  const expectedTs = parseFilterComparableDate(expectedRaw);
  if (expectedTs === null) return true;
  const precision = inferFilterDatePrecision(expectedRaw);
  const actualToken = filterDateCompareToken(actualTs, precision);
  const expectedToken = filterDateCompareToken(expectedTs, precision);
  if (params.operator === 'eq') return actualToken === expectedToken;
  if (params.operator === 'ne') return actualToken !== expectedToken;
  if (params.operator === 'lt') return actualToken < expectedToken;
  if (params.operator === 'gt') return actualToken > expectedToken;
  return false;
}
