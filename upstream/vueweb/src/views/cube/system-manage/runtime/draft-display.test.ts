import { describe, expect, it } from 'vitest';
import type { PersistedFieldSchema } from '@/views/form-designer/types/schema';
import { resolveDraftRowSummary, resolveDraftRowTitle } from './draft-display';
import {
  type CubeFieldSchemaNode,
  buildCubeFieldSchemaTree,
  getPersistableCubeFieldNodesFromSchema,
} from './field-schema-walker';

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

function legacyPersistableFields(schema: PersistedFieldSchema[]): CubeFieldSchemaNode[] {
  return legacyFlattenPersistableDialogFields(buildCubeFieldSchemaTree(schema));
}

function testFormatDisplay(
  fieldItem: { key: string; label: string; type: string },
  value: unknown,
): string {
  if (value === null || value === undefined) return '';
  if (fieldItem.type === 'checkbox' || fieldItem.type === 'multi_select') {
    return Array.isArray(value) ? value.join(', ') : String(value);
  }
  return String(value);
}

describe('draft display via fieldSchema walker', () => {
  const schema: PersistedFieldSchema[] = [
    field({ id: 'f_title', code: 'title', type: 'input_text', label: '标题' }),
    field({ id: 'f_qty', code: 'qty', type: 'number', label: '数量' }),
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
  ];

  it('resolveDraftRowTitle matches legacy persistable-field title', () => {
    const row = { id: 9, title: '  草稿A  ', qty: 2, tab_note: 'note' };
    const legacyFields = legacyPersistableFields(schema);
    const schemaFields = getPersistableCubeFieldNodesFromSchema(schema);
    expect(resolveDraftRowTitle(schemaFields, row)).toBe(resolveDraftRowTitle(legacyFields, row));
    expect(resolveDraftRowTitle(schemaFields, row)).toBe('草稿A');
  });

  it('resolveDraftRowTitle falls back to row id and default label', () => {
    const fields = getPersistableCubeFieldNodesFromSchema(schema);
    expect(resolveDraftRowTitle(fields, { id: 12, title: '   ' })).toBe('编号 12');
    expect(resolveDraftRowTitle(fields, { id: null, title: '' })).toBe('未命名草稿');
  });

  it('resolveDraftRowSummary matches legacy persistable-field summary', () => {
    const row = { id: 1, title: '草稿A', qty: 2, tab_note: 'note text' };
    const legacyFields = legacyPersistableFields(schema);
    const schemaFields = getPersistableCubeFieldNodesFromSchema(schema);
    const legacySummary = resolveDraftRowSummary(legacyFields, row, testFormatDisplay);
    const schemaSummary = resolveDraftRowSummary(schemaFields, row, testFormatDisplay);
    expect(schemaSummary).toEqual(legacySummary);
    expect(schemaSummary).toEqual([
      { label: '标题', value: '草稿A' },
      { label: '数量', value: '2' },
      { label: '备注', value: 'note text' },
    ]);
  });
});
