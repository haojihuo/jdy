import { describe, expect, it } from 'vitest';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import {
  hasRuntimeWritableField,
  resolveRuntimeFieldLabel,
  resolveRuntimeFieldRequired,
} from './runtime-node';

function field(overrides: Partial<FieldSchema>): FieldSchema {
  return {
    id: 'f1',
    type: 'query',
    label: '查询',
    specialSettings: {},
    children: [],
    ...overrides,
  } as FieldSchema;
}

describe('resolveRuntimeFieldLabel', () => {
  it('hides the title of a query control when showTitle is off', () => {
    expect(resolveRuntimeFieldLabel(field({ specialSettings: { showTitle: false } }))).toBe('');
  });

  it('keeps the title of a query control by default or when showTitle is on', () => {
    expect(resolveRuntimeFieldLabel(field({ specialSettings: {} }))).toBe('查询');
    expect(resolveRuntimeFieldLabel(field({ specialSettings: { showTitle: true } }))).toBe('查询');
  });

  it('ignores showTitle on other field types', () => {
    expect(
      resolveRuntimeFieldLabel(
        field({ type: 'text', label: '单行文本', specialSettings: { showTitle: false } }),
      ),
    ).toBe('单行文本');
  });

  it('hides the title of a divider field', () => {
    expect(resolveRuntimeFieldLabel(field({ type: 'divider', label: '分割线' }))).toBe('');
  });
});

describe('resolveRuntimeFieldRequired', () => {
  it('never marks divider as required', () => {
    expect(resolveRuntimeFieldRequired(field({ type: 'divider', required: true }), 'edit')).toBe(
      false,
    );
  });

  it('respects required flag in edit mode', () => {
    expect(resolveRuntimeFieldRequired(field({ type: 'text', required: true }), 'edit')).toBe(true);
    expect(resolveRuntimeFieldRequired(field({ type: 'text', required: false }), 'edit')).toBe(
      false,
    );
  });

  it('hides required star in view mode', () => {
    expect(resolveRuntimeFieldRequired(field({ type: 'text', required: true }), 'view')).toBe(
      false,
    );
  });
});

describe('hasRuntimeWritableField', () => {
  const text = (overrides: Partial<FieldSchema> = {}) => field({ type: 'text', ...overrides });

  it('returns false when every field is readonly', () => {
    expect(hasRuntimeWritableField([text({ readonly: true }), text({ readonly: true })])).toBe(
      false,
    );
  });

  it('returns true when one field is writable', () => {
    expect(hasRuntimeWritableField([text({ readonly: true }), text()])).toBe(true);
  });

  it('ignores hidden fields and non-input fields', () => {
    expect(
      hasRuntimeWritableField([
        text({ visible: false }),
        field({ type: 'divider' }),
        field({ type: 'query' }),
        field({ type: 'serial_number' }),
        text({ readonly: true }),
      ]),
    ).toBe(false);
  });

  it('looks into tabs children', () => {
    expect(
      hasRuntimeWritableField([
        text({ readonly: true }),
        field({ type: 'tabs', children: [text()] }),
      ]),
    ).toBe(true);
  });

  it('treats a subform as writable only when it has a writable column', () => {
    expect(
      hasRuntimeWritableField([field({ type: 'subform', children: [text({ readonly: true })] })]),
    ).toBe(false);
    expect(hasRuntimeWritableField([field({ type: 'subform', children: [text()] })])).toBe(true);
    expect(
      hasRuntimeWritableField([field({ type: 'subform', readonly: true, children: [text()] })]),
    ).toBe(false);
  });

  it('returns false for an empty field list', () => {
    expect(hasRuntimeWritableField([])).toBe(false);
  });
});
