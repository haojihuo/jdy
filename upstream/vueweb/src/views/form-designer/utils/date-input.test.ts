import { describe, expect, it } from 'vitest';
import {
  incompleteDateRangeMessage,
  isDateRangeOutOfOrder,
  parseStrictDateInput,
  reversedDateRangeMessage,
} from './date-input';

describe('parseStrictDateInput', () => {
  it('rejects dates that a loose parser would roll into the next month', () => {
    expect(parseStrictDateInput('2027-02-29', 'YYYY-MM-DD').ok).toBe(false);
    expect(parseStrictDateInput('2026-02-30', 'YYYY-MM-DD').ok).toBe(false);
    expect(parseStrictDateInput('2026-04-31', 'YYYY-MM-DD').ok).toBe(false);
    expect(parseStrictDateInput('1900-02-29', 'YYYY-MM-DD').ok).toBe(false);
  });

  it('accepts real calendar dates, including century leap days', () => {
    expect(parseStrictDateInput('2028-02-29', 'YYYY-MM-DD')).toEqual({
      ok: true,
      value: '2028-02-29',
    });
    expect(parseStrictDateInput('2000-02-29', 'YYYY-MM-DD')).toEqual({
      ok: true,
      value: '2000-02-29',
    });
    expect(parseStrictDateInput(' 2028-02-29 ', 'YYYY-MM-DD')).toEqual({
      ok: true,
      value: '2028-02-29',
    });
  });

  it('rejects impossible months and days, and treats blank text as clear', () => {
    expect(parseStrictDateInput('2026-00-01', 'YYYY-MM-DD').ok).toBe(false);
    expect(parseStrictDateInput('2026-13-01', 'YYYY-MM-DD').ok).toBe(false);
    expect(parseStrictDateInput('2026-04-00', 'YYYY-MM-DD').ok).toBe(false);
    expect(parseStrictDateInput('2026-00', 'YYYY-MM').ok).toBe(false);
    expect(parseStrictDateInput('2026-13', 'YYYY-MM').ok).toBe(false);
    expect(parseStrictDateInput('2026-02', 'YYYY-MM')).toEqual({ ok: true, value: '2026-02' });
    expect(parseStrictDateInput('   ', 'YYYY-MM-DD')).toEqual({ ok: true, value: '' });
  });

  it('checks hour minute and second boundaries and incomplete text', () => {
    expect(parseStrictDateInput('2028-02-29 23:59', 'YYYY-MM-DD HH:mm')).toEqual({
      ok: true,
      value: '2028-02-29 23:59',
    });
    expect(parseStrictDateInput('2028-02-29 24:00', 'YYYY-MM-DD HH:mm').ok).toBe(false);
    expect(parseStrictDateInput('2028-02-29 23:60', 'YYYY-MM-DD HH:mm').ok).toBe(false);
    expect(parseStrictDateInput('2028-02-29 12', 'YYYY-MM-DD HH:mm').ok).toBe(false);
    expect(parseStrictDateInput('2028-02-29 23:59:59', 'YYYY-MM-DD HH:mm:ss')).toEqual({
      ok: true,
      value: '2028-02-29 23:59:59',
    });
    expect(parseStrictDateInput('2028-02-29 23:59:60', 'YYYY-MM-DD HH:mm:ss').ok).toBe(false);
    expect(parseStrictDateInput('2028-02-29 23:59', 'YYYY-MM-DD HH:mm:ss').ok).toBe(false);
    expect(parseStrictDateInput('2027-02-29 10:00:00', 'YYYY-MM-DD HH:mm:ss').ok).toBe(false);
  });
});

describe('date range order', () => {
  it('treats an equal range as ordered and a later start as reversed at the field precision', () => {
    expect(isDateRangeOutOfOrder('2028-03-10', '2028-03-10', 'YYYY-MM-DD')).toBe(false);
    expect(isDateRangeOutOfOrder('2028-03-10', '2028-03-01', 'YYYY-MM-DD')).toBe(true);
    expect(isDateRangeOutOfOrder('2026-05', '2026-03', 'YYYY-MM')).toBe(true);
    expect(isDateRangeOutOfOrder('2026-03', '2026-05', 'YYYY-MM')).toBe(false);
    expect(isDateRangeOutOfOrder('2028-03-10 10:00', '2028-03-10 09:30', 'YYYY-MM-DD HH:mm')).toBe(
      true,
    );
    expect(isDateRangeOutOfOrder('2028-03-10 09:00', '2028-03-10 10:00', 'YYYY-MM-DD HH:mm')).toBe(
      false,
    );
    expect(reversedDateRangeMessage('YYYY-MM-DD HH:mm')).toContain('结束时间');
    expect(reversedDateRangeMessage('YYYY-MM-DD')).toContain('结束日期');
    expect(incompleteDateRangeMessage('YYYY-MM')).toContain('完整的日期范围');
  });
});
