import { describe, expect, it, vi } from 'vitest';
import type { PersistedFieldSchema } from '@/views/form-designer/types/schema';
import { formatDialogValueForTable } from './dialog-values';
import {
  type CubeFieldSchemaNode,
  buildCubeFieldSchemaTree,
  flattenPersistableCubeFieldNodes,
} from './field-schema-walker';
import { buildMockTableRowValues } from './mock-persist';

vi.mock('@/views/form-designer/utils/department-field-utils', () => ({
  normalizeDepartmentFieldValue: (raw: unknown) => raw,
  normalizeDepartmentMultiValue: (raw: unknown) => (Array.isArray(raw) ? raw : []),
}));

vi.mock('@/views/form-designer/utils/member-field-utils', () => ({
  normalizeMemberFieldValue: (raw: unknown) => raw,
}));

function field(
  partial: Partial<PersistedFieldSchema> & Pick<PersistedFieldSchema, 'id' | 'type'>,
): PersistedFieldSchema {
  return {
    code: '',
    label: '',
    parentId: null,
    ...partial,
  } as PersistedFieldSchema;
}

function legacyFlattenPersistableDialogFields(
  fields: CubeFieldSchemaNode[],
): CubeFieldSchemaNode[] {
  const out: CubeFieldSchemaNode[] = [];
  for (const node of fields) {
    if (node.type === 'tabs') {
      if (!node.tabsNestedPlaceholder) {
        for (const tab of node.tabsTabList || []) {
          out.push(
            ...legacyFlattenPersistableDialogFields(node.tabsPaneFieldsByTabId?.[tab.id] || []),
          );
        }
      }
    } else {
      out.push(node);
    }
  }
  return out;
}

function testFormatValue(type: string, value: unknown): string | number {
  return formatDialogValueForTable(type, value, (raw) => {
    if (Array.isArray(raw)) return JSON.stringify(raw);
    return String(raw ?? '');
  });
}

function expectMockPersistParity(
  schema: PersistedFieldSchema[],
  submitModel: Record<string, unknown>,
): void {
  const tree = buildCubeFieldSchemaTree(schema);
  const legacyFields = legacyFlattenPersistableDialogFields(tree);
  const schemaFields = flattenPersistableCubeFieldNodes(tree);
  const ctx = { submitModel, formatValue: testFormatValue };
  const legacyRow = buildMockTableRowValues(legacyFields, ctx);
  const schemaRow = buildMockTableRowValues(schemaFields, ctx);
  expect(schemaRow).toEqual(legacyRow);
}

describe('mock persist via fieldSchema walker', () => {
  it('flattenPersistableCubeFieldNodes matches legacy flatten field keys', () => {
    const schema: PersistedFieldSchema[] = [
      field({ id: 'f_name', code: 'name', type: 'input_text', label: '名称' }),
      field({ id: 'div_1', code: '', type: 'divider', label: '分割' }),
      field({
        id: 'tabs_1',
        code: '',
        type: 'tabs',
        label: '标签',
        specialSettings: { tabs: [{ id: 'tab_a', label: 'A' }] },
      }),
      field({
        id: 'f_note',
        code: 'tab_note',
        type: 'textarea',
        label: '备注',
        parentId: 'tabs_1',
        tabId: 'tab_a',
      }),
      field({ id: 'sub_1', code: 'items', type: 'subform', label: '明细' }),
    ];
    const tree = buildCubeFieldSchemaTree(schema);
    expect(flattenPersistableCubeFieldNodes(tree).map((item) => item.key)).toEqual(
      legacyFlattenPersistableDialogFields(tree).map((item) => item.key),
    );
  });

  it('buildMockTableRowValues matches legacy persist for scalar and tabs fields', () => {
    const schema: PersistedFieldSchema[] = [
      field({ id: 'f_name', code: 'name', type: 'input_text', label: '名称' }),
      field({ id: 'div_1', code: '', type: 'divider', label: '分割' }),
      field({
        id: 'tabs_1',
        code: '',
        type: 'tabs',
        label: '标签',
        specialSettings: { tabs: [{ id: 'tab_a', label: 'A' }] },
      }),
      field({
        id: 'f_note',
        code: 'tab_note',
        type: 'textarea',
        label: '备注',
        parentId: 'tabs_1',
        tabId: 'tab_a',
      }),
      field({
        id: 'f_ro',
        code: 'readonly_field',
        type: 'input_text',
        label: '只读',
        readonly: true,
      }),
    ];
    expectMockPersistParity(schema, {
      name: 'Widget',
      tab_note: 'note',
      readonly_field: 'ignored in table? no - still written',
    });
    expect(
      buildMockTableRowValues(flattenPersistableCubeFieldNodes(buildCubeFieldSchemaTree(schema)), {
        submitModel: { name: 'Widget', tab_note: 'note', readonly_field: 'RO' },
        formatValue: testFormatValue,
      }),
    ).toEqual({
      name: 'Widget',
      tab_note: 'note',
      readonly_field: 'RO',
    });
  });

  it('buildMockTableRowValues matches legacy persist for subform JSON format', () => {
    const schema: PersistedFieldSchema[] = [
      field({ id: 'sub_1', code: 'order_items', type: 'subform', label: '明细' }),
      field({
        id: 'col_qty',
        code: 'qty',
        type: 'number',
        label: '数量',
        parentId: 'sub_1',
        order: 1,
      }),
    ];
    const submitModel = {
      order_items: [{ qty: 2 }, { qty: 5 }],
    };
    expectMockPersistParity(schema, submitModel);
    expect(
      buildMockTableRowValues(flattenPersistableCubeFieldNodes(buildCubeFieldSchemaTree(schema)), {
        submitModel,
        formatValue: testFormatValue,
      }),
    ).toEqual({
      order_items: JSON.stringify([{ qty: 2 }, { qty: 5 }]),
    });
  });

  it('skips member and divider types in mock table row values', () => {
    const schema: PersistedFieldSchema[] = [
      field({ id: 'div_1', code: '', type: 'divider', label: '分割' }),
      field({ id: 'f_owner', code: 'owner', type: 'member_picker', label: '负责人' }),
      field({ id: 'f_name', code: 'name', type: 'input_text', label: '名称' }),
    ];
    const values = buildMockTableRowValues(
      flattenPersistableCubeFieldNodes(buildCubeFieldSchemaTree(schema)),
      {
        submitModel: { owner: { id: 1, name: 'Alice' }, name: 'Widget' },
        formatValue: testFormatValue,
      },
    );
    expect(values).toEqual({ name: 'Widget' });
  });
});
