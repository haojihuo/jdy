import { describe, expect, it } from 'vitest';
import type { FieldSchema } from '../types/schema';
import {
  type SerialRule,
  getSerialPreview,
  previewCustomDateFormat,
  validateSerialCustomDateFormat,
} from './serial-display';

function serialField(rules: SerialRule[]): FieldSchema {
  return { id: 's1', type: 'serial_number', specialSettings: { rules } } as unknown as FieldSchema;
}

const counter: SerialRule = { id: 'c', type: 'counter', digits: 5, fixedDigits: true };
const date: SerialRule = { id: 'd', type: 'date', formatMode: 'preset', preset: 'yyyyMMdd' };

describe('getSerialPreview', () => {
  it('joins non-empty parts with a single separator', () => {
    const literal: SerialRule = { id: 'l', type: 'literal', value: 'NO' };
    expect(getSerialPreview(serialField([literal, counter, date]))).toBe('NO-00001-20150101');
  });

  it('skips empty or blank literal parts wherever they are', () => {
    const empty: SerialRule = { id: 'l', type: 'literal', value: '' };
    const blank: SerialRule = { id: 'b', type: 'literal', value: '  ' };
    expect(getSerialPreview(serialField([counter, empty]))).toBe('00001');
    expect(getSerialPreview(serialField([empty, counter]))).toBe('00001');
    expect(getSerialPreview(serialField([counter, blank, date]))).toBe('00001-20150101');
  });
});

describe('validateSerialCustomDateFormat', () => {
  it('accepts tokens with common separators', () => {
    expect(validateSerialCustomDateFormat('yyyyMMdd')).toBe('');
    expect(validateSerialCustomDateFormat('yy-MM-dd HH:mm:ss')).toBe('');
    expect(validateSerialCustomDateFormat('yyyy年MM月dd日')).toBe('');
    expect(validateSerialCustomDateFormat('yyyy/MM/dd')).toBe('');
  });

  it('rejects empty input and formats without any date token', () => {
    expect(validateSerialCustomDateFormat('')).not.toBe('');
    expect(validateSerialCustomDateFormat('  ')).not.toBe('');
    expect(validateSerialCustomDateFormat('abcd')).not.toBe('');
  });

  it('rejects letters outside the supported tokens', () => {
    expect(validateSerialCustomDateFormat('yyyyabcd')).not.toBe('');
    expect(validateSerialCustomDateFormat('yyyyMdd')).not.toBe('');
    expect(validateSerialCustomDateFormat('yyyyTMM')).not.toBe('');
  });
});

describe('previewCustomDateFormat', () => {
  it('replaces tokens and keeps separators', () => {
    expect(previewCustomDateFormat('yyyyMMdd')).toBe('20150101');
    expect(previewCustomDateFormat('yy-MM-dd HH:mm:ss')).toBe('15-01-01 12:00:00');
    expect(previewCustomDateFormat('yyyy年MM月')).toBe('2015年01月');
  });

  it('falls back to yyyyMMdd when no token is present, like the server', () => {
    expect(previewCustomDateFormat('abcd')).toBe('20150101');
    expect(previewCustomDateFormat('')).toBe('20150101');
  });
});
