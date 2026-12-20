import { describe, expect, it } from 'vitest';
import type { FieldSchema, PersistedFieldSchema } from '../types/schema';
import { flattenFields, inflateFields } from './schema-state';

function makeField(overrides: Partial<FieldSchema> = {}): FieldSchema {
  return {
    id: 'f1',
    label: '字段1',
    type: 'input_text',
    span: '1/2',
    spanCustomized: false,
    required: false,
    readonly: false,
    visible: true,
    description: '',
    subformWidth: 'standard',
    tabId: null,
    specialSettings: {},
    children: [],
    ...overrides,
  };
}

function makePersisted(overrides: Partial<PersistedFieldSchema> = {}): PersistedFieldSchema {
  return {
    id: 'f1',
    parentId: null,
    order: 1,
    code: 'field_1',
    label: '字段1',
    type: 'input_text',
    typeLabel: '单行文本',
    layoutSpan: '1/2',
    effectiveSpan: '1/2',
    required: false,
    readonly: false,
    visible: true,
    description: '',
    subformWidth: 'standard',
    tabId: null,
    specialSettings: {},
    placeholder: '',
    ...overrides,
  };
}

describe('layoutSpanCustomized persistence', () => {
  it('inflate: missing layoutSpanCustomized defaults spanCustomized to false', () => {
    const fields = inflateFields([makePersisted({ layoutSpan: 'full' })]);
    expect(fields[0]?.spanCustomized).toBe(false);
    expect(fields[0]?.span).toBe('full');
  });

  it('inflate: layoutSpanCustomized true restores manual width flag', () => {
    const fields = inflateFields([
      makePersisted({ layoutSpan: '2/3', layoutSpanCustomized: true }),
    ]);
    expect(fields[0]?.spanCustomized).toBe(true);
    expect(fields[0]?.span).toBe('2/3');
  });

  it('flatten roundtrip preserves layoutSpanCustomized', () => {
    const bucket: PersistedFieldSchema[] = [];
    flattenFields([makeField({ span: '2/3', spanCustomized: true })], bucket);
    expect(bucket[0]?.layoutSpanCustomized).toBe(true);
    expect(bucket[0]?.layoutSpan).toBe('2/3');

    const restored = inflateFields(bucket);
    expect(restored[0]?.spanCustomized).toBe(true);
    expect(restored[0]?.span).toBe('2/3');
  });

  it('old double-layout 1/2 span is not treated as customized', () => {
    const fields = inflateFields([makePersisted({ layoutSpan: '1/2' })]);
    expect(fields[0]?.spanCustomized).toBe(false);
  });

  it('subform always full with spanCustomized false', () => {
    const fields = inflateFields([
      makePersisted({
        id: 'sf1',
        type: 'subform',
        layoutSpan: '1/2',
        layoutSpanCustomized: true,
      }),
    ]);
    expect(fields[0]?.span).toBe('full');
    expect(fields[0]?.spanCustomized).toBe(false);
  });
});

function layoutModeToDefaultSpan(mode: string): 'full' | '1/2' | '1/3' | '1/4' {
  if (mode === 'single') return 'full';
  if (mode === 'double') return '1/2';
  if (mode === 'quad' || mode === 'four' || mode === '4') return '1/4';
  return '1/3';
}

const ROOT_FULL_WIDTH_TYPES = new Set(['subform', 'tabs', 'divider']);

function applyRootFieldSpanByLayoutMode(fields: FieldSchema[], mode: string): void {
  const targetSpan = layoutModeToDefaultSpan(mode);
  fields.forEach((field) => {
    if (ROOT_FULL_WIDTH_TYPES.has(field.type)) {
      field.span = 'full';
      field.spanCustomized = false;
      return;
    }
    if (field.spanCustomized === true) return;
    field.span = targetSpan;
    field.spanCustomized = false;
  });
}

describe('applyRootFieldSpanByLayoutMode', () => {
  it('layout switch sequence: single → double → triple → quad → double', () => {
    const fields = [
      makeField({ id: 'a' }),
      makeField({ id: 'b' }),
      makeField({ id: 'c' }),
      makeField({ id: 'd' }),
    ];

    applyRootFieldSpanByLayoutMode(fields, 'single');
    expect(fields.map((f) => f.span)).toEqual(['full', 'full', 'full', 'full']);

    applyRootFieldSpanByLayoutMode(fields, 'double');
    expect(fields.map((f) => f.span)).toEqual(['1/2', '1/2', '1/2', '1/2']);

    applyRootFieldSpanByLayoutMode(fields, 'triple');
    expect(fields.map((f) => f.span)).toEqual(['1/3', '1/3', '1/3', '1/3']);

    applyRootFieldSpanByLayoutMode(fields, 'quad');
    expect(fields.map((f) => f.span)).toEqual(['1/4', '1/4', '1/4', '1/4']);

    applyRootFieldSpanByLayoutMode(fields, 'double');
    expect(fields.map((f) => f.span)).toEqual(['1/2', '1/2', '1/2', '1/2']);
  });

  it('single then double does not stay stuck on full', () => {
    const fields = [makeField({ id: 'a' })];
    applyRootFieldSpanByLayoutMode(fields, 'single');
    expect(fields[0]?.span).toBe('full');
    applyRootFieldSpanByLayoutMode(fields, 'double');
    expect(fields[0]?.span).toBe('1/2');
    expect(fields[0]?.spanCustomized).toBe(false);
  });

  it('manual full in double is kept when switching to triple', () => {
    const fields = [
      makeField({ id: 'a', span: 'full', spanCustomized: true }),
      makeField({ id: 'b' }),
      makeField({ id: 'c' }),
    ];
    applyRootFieldSpanByLayoutMode(fields, 'triple');
    expect(fields[0]?.span).toBe('full');
    expect(fields[0]?.spanCustomized).toBe(true);
    expect(fields[1]?.span).toBe('1/3');
    expect(fields[2]?.span).toBe('1/3');
  });

  it('old data without customized flag follows layout on switch', () => {
    const fields = inflateFields([
      makePersisted({ id: 'a', layoutSpan: 'full' }),
      makePersisted({ id: 'b', layoutSpan: '1/2' }),
    ]);
    applyRootFieldSpanByLayoutMode(fields, 'triple');
    expect(fields.map((f) => f.span)).toEqual(['1/3', '1/3']);
    expect(fields.every((f) => f.spanCustomized === false)).toBe(true);
  });

  it('subform stays full; subformWidth unchanged', () => {
    const fields = [
      makeField({
        id: 'sf',
        type: 'subform',
        span: '1/2',
        subformWidth: 'wide',
        children: [makeField({ id: 'col', span: '1/2', subformWidth: 'narrow' })],
      }),
    ];
    applyRootFieldSpanByLayoutMode(fields, 'double');
    expect(fields[0]?.span).toBe('full');
    expect(fields[0]?.subformWidth).toBe('wide');
    expect(fields[0]?.children[0]?.subformWidth).toBe('narrow');
  });
});

describe('field formulaText designer persistence', () => {
  it('no longer exposes a standalone formula property in property registry', async () => {
    const { resolveFieldPropertyConfig } = await import('../modules/properties/property-registry');
    for (const type of [
      'input_text',
      'textarea',
      'number',
      'date_time',
      'select',
      'radio',
      'checkbox',
    ]) {
      const config = resolveFieldPropertyConfig(type);
      expect(config.custom.some((item) => item.path === 'specialSettings.formulaText')).toBe(false);
    }
  });

  it('flattenFields preserves formulaText separately from defaultFormulaText', () => {
    const bucket: PersistedFieldSchema[] = [];
    flattenFields(
      [
        makeField({
          id: 'amount',
          type: 'number',
          label: '金额',
          specialSettings: {
            formulaText: '{数量} * {单价}',
            formulaMode: 'auto',
            defaultMode: 'formula',
            defaultFormulaText: '[数量]+5',
          },
        }),
      ],
      bucket,
    );
    expect(bucket[0]?.specialSettings.formulaText).toBe('{数量} * {单价}');
    expect(bucket[0]?.specialSettings.defaultFormulaText).toBe('[数量]+5');
  });

  it('runtime field formula deps parse brace refs but not bracket refs', async () => {
    const { parseFormulaDependencyLabels } = await import(
      '@/features/formula-editor/runtime/formula-dependencies'
    );
    expect(parseFormulaDependencyLabels('LEN({商品名称})')).toEqual(['商品名称']);
    expect(parseFormulaDependencyLabels('LEN([商品名称])')).toEqual([]);
  });
});
