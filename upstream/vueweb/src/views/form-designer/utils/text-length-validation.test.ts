import { describe, expect, it } from 'vitest';
import type { FieldSchema } from '../types/schema';
import {
  collectRuntimeTextLengthErrors,
  validateRuntimeRequiredFields,
} from '../modules/runtime/utils/validate-runtime';
import { findOverlongTextDefault, isTextOverMaxLength } from './text-length-validation';

function field(overrides: Partial<FieldSchema> = {}): FieldSchema {
  return {
    id: 'text',
    type: 'input_text',
    label: '姓名',
    visible: true,
    required: false,
    specialSettings: { maxLength: 5, defaultMode: 'custom', defaultValue: '1234567890' },
    children: [],
    ...overrides,
  } as FieldSchema;
}

describe('single-line text length regression', () => {
  it('blocks overlong custom defaults recursively without truncating the value', () => {
    const text = field();
    expect(findOverlongTextDefault([text])?.fieldId).toBe('text');
    expect(findOverlongTextDefault([field({ type: 'tabs', children: [text] })])?.fieldId).toBe(
      'text',
    );
    expect(text.specialSettings.defaultValue).toBe('1234567890');
  });
  it('allows exact limits and ignores inactive defaults and other control types', () => {
    expect(isTextOverMaxLength(field(), '12345')).toBe(false);
    expect(isTextOverMaxLength(field(), '123456')).toBe(true);
    expect(
      findOverlongTextDefault([
        field({ specialSettings: { maxLength: 5, defaultMode: 'none', defaultValue: '123456' } }),
      ]),
    ).toBeUndefined();
    expect(isTextOverMaxLength(field({ type: 'number' }), '123456')).toBe(false);
  });
  it('validates non-required submitted values while excluding hidden fields', () => {
    expect(validateRuntimeRequiredFields([field()], { text: '123456' }).valid).toBe(false);
    expect(
      validateRuntimeRequiredFields([field({ visible: false })], { text: '123456' }).valid,
    ).toBe(true);
    expect(validateRuntimeRequiredFields([field()], { text: '12345' }).valid).toBe(true);
  });
  it('checks tab fields and each visible subform cell', () => {
    const text = field();
    const tabs = field({ id: 'tabs', type: 'tabs', children: [text] });
    expect(collectRuntimeTextLengthErrors([tabs], { text: '123456' }).length).toBe(1);
    const subform = field({ id: 'sf', type: 'subform', children: [text] });
    const errors = collectRuntimeTextLengthErrors([subform], {
      sf: [{ text: '12345' }, { text: '123456' }],
    });
    expect(errors.length).toBe(1);
    expect(errors[0].message).toContain('第 2 行');
    expect(
      collectRuntimeTextLengthErrors([field({ ...subform, visible: false })], {
        sf: [{ text: '123456' }],
      }).length,
    ).toBe(0);
  });
});
