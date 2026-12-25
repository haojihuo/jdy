import { describe, expect, it, vi } from 'vitest';
import type { PersistedFieldSchema } from '@/views/form-designer/types/schema';
import type { CubePersistedFileItem } from '../types';
import { type CubeFieldSchemaNode, buildCubeFieldSchemaTree } from './field-schema-walker';
import {
  assignScalarDialogFieldFromRow,
  buildEmptyRowDialogModelFromSchema,
  buildEmptyRowDialogModelFromWalkFields,
  buildRowDialogModelFromTableRowSchema,
  initRowDialogModelValueForWalkField,
  initScalarRowDialogModelValue,
  initSubformCellDefault,
} from './dialog-values';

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

/** 与 use-system-manage-page 内 legacy init 逻辑对齐，用于 parity 对照 */
function legacyInitRowDialogModelValueForField(
  node: CubeFieldSchemaNode,
  next: Record<string, unknown>,
): void {
  if (node.type === 'divider') return;
  if (node.type === 'tabs') {
    if (node.tabsNestedPlaceholder) return;
    for (const tab of node.tabsTabList || []) {
      (node.tabsPaneFieldsByTabId?.[tab.id] || []).forEach((child) =>
        legacyInitRowDialogModelValueForField(child, next),
      );
    }
    return;
  }
  if (node.type === 'subform') {
    const n = node.subformDefaultRows ?? 1;
    next[node.key] = Array.from({ length: n }, () => {
      const row: Record<string, unknown> = {};
      for (const col of node.subformColumnFields || []) {
        initSubformCellDefault(col, row);
      }
      return row;
    });
    return;
  }
  next[node.key] = initScalarRowDialogModelValue(node);
}

function buildEmptyRowDialogModelLegacy(
  dialogFields: CubeFieldSchemaNode[],
): Record<string, unknown> {
  const next: Record<string, unknown> = {};
  dialogFields.forEach((item) => legacyInitRowDialogModelValueForField(item, next));
  return next;
}

function expectEmptyModelParity(schema: PersistedFieldSchema[]): void {
  const dialogFields = buildCubeFieldSchemaTree(schema);
  const legacyModel = buildEmptyRowDialogModelLegacy(dialogFields);
  const schemaModel = buildEmptyRowDialogModelFromSchema(schema);
  expect(schemaModel).toEqual(legacyModel);
}

describe('buildEmptyRowDialogModelFromSchema', () => {
  it('matches legacy builder for root scalar empty values', () => {
    const schema: PersistedFieldSchema[] = [
      field({ id: 'f_text', code: 'name', type: 'input_text', label: '名称' }),
      field({ id: 'f_num', code: 'qty', type: 'number', label: '数量' }),
      field({ id: 'f_tags', code: 'tags', type: 'checkbox', label: '标签' }),
      field({ id: 'f_rel', code: 'related', type: 'select_data', label: '关联' }),
      field({ id: 'f_owner', code: 'owner', type: 'member_picker', label: '负责人' }),
      field({ id: 'f_files', code: 'files', type: 'attachment', label: '附件' }),
    ];
    expectEmptyModelParity(schema);
    expect(buildEmptyRowDialogModelFromSchema(schema)).toEqual({
      name: '',
      qty: '',
      tags: [],
      related: null,
      owner: null,
      files: [],
    });
  });

  it('matches legacy builder for tabs pane fields', () => {
    const schema: PersistedFieldSchema[] = [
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
    expectEmptyModelParity(schema);
    expect(buildEmptyRowDialogModelFromSchema(schema)).toEqual({
      tab_note: '',
    });
  });

  it('matches legacy builder for subform default rows', () => {
    const schema: PersistedFieldSchema[] = [
      field({
        id: 'sub_1',
        code: 'order_items',
        type: 'subform',
        label: '明细',
        specialSettings: { defaultRows: 2, minRows: 1 },
      }),
      field({
        id: 'col_qty',
        code: 'qty',
        type: 'number',
        label: '数量',
        parentId: 'sub_1',
        order: 1,
      }),
      field({
        id: 'col_tags',
        code: 'tags',
        type: 'checkbox',
        label: '标签',
        parentId: 'sub_1',
        order: 2,
      }),
    ];
    expectEmptyModelParity(schema);
    expect(buildEmptyRowDialogModelFromSchema(schema)).toEqual({
      order_items: [
        { qty: '', tags: [] },
        { qty: '', tags: [] },
      ],
    });
  });

  it('matches legacy builder for nested tabs placeholder and unsupported subform columns', () => {
    const schema: PersistedFieldSchema[] = [
      field({
        id: 'tabs_root',
        code: '',
        type: 'tabs',
        label: '外层',
        specialSettings: { tabs: [{ id: 'tab_1', label: '页1' }] },
      }),
      field({
        id: 'tabs_nested',
        code: 'nested_tabs',
        type: 'tabs',
        label: '内层',
        parentId: 'tabs_root',
        tabId: 'tab_1',
      }),
      field({ id: 'sub_1', code: 'items', type: 'subform', label: '明细' }),
      field({
        id: 'col_qty',
        code: 'qty',
        type: 'number',
        label: '数量',
        parentId: 'sub_1',
        order: 1,
      }),
      field({
        id: 'col_nested_sub',
        code: 'nested_items',
        type: 'subform',
        label: '嵌套子表',
        parentId: 'sub_1',
        order: 2,
      }),
    ];
    expectEmptyModelParity(schema);
    expect(buildEmptyRowDialogModelFromSchema(schema)).toEqual({
      items: [{ qty: '', nested_items: '' }],
    });
  });

  it('initializes readonly and formula fields (readonly does not skip init)', () => {
    const schema: PersistedFieldSchema[] = [
      field({
        id: 'f_ro',
        code: 'readonly_field',
        type: 'input_text',
        label: '只读',
        readonly: true,
      }),
      field({
        id: 'f_formula',
        code: 'calc',
        type: 'input_text',
        label: '公式',
        specialSettings: { formulaText: '1+1' },
      }),
    ];
    expectEmptyModelParity(schema);
    expect(buildEmptyRowDialogModelFromSchema(schema)).toEqual({
      readonly_field: '',
      calc: '',
    });
  });

  it('skips divider and invisible root fields', () => {
    const schema: PersistedFieldSchema[] = [
      field({ id: 'div_1', code: '', type: 'divider', label: '分割' }),
      field({ id: 'f_visible', code: 'visible', type: 'input_text', label: '可见', visible: true }),
      field({ id: 'f_hidden', code: 'hidden', type: 'input_text', label: '隐藏', visible: false }),
    ];
    expectEmptyModelParity(schema);
    expect(buildEmptyRowDialogModelFromSchema(schema)).toEqual({
      visible: '',
    });
  });

  it('buildEmptyRowDialogModelFromWalkFields matches initRowDialogModelValueForWalkField loop', () => {
    const schema: PersistedFieldSchema[] = [
      field({ id: 'f_name', code: 'name', type: 'input_text', label: '名称' }),
    ];
    const tree = buildCubeFieldSchemaTree(schema);
    const manual: Record<string, unknown> = {};
    tree.forEach((node) => initRowDialogModelValueForWalkField(node, manual));
    expect(buildEmptyRowDialogModelFromWalkFields(tree)).toEqual(manual);
  });

  it('returns empty model when fieldSchema is missing', () => {
    expect(
      buildEmptyRowDialogModelFromSchema(undefined as unknown as PersistedFieldSchema[]),
    ).toEqual({});
  });
});

function testParseUpload(raw: unknown): CubePersistedFileItem[] {
  if (Array.isArray(raw)) return raw as CubePersistedFileItem[];
  if (typeof raw === 'string' && raw.trim()) {
    try {
      const parsed = JSON.parse(raw) as unknown;
      return Array.isArray(parsed) ? (parsed as CubePersistedFileItem[]) : [];
    } catch {
      return [];
    }
  }
  return [];
}

function legacyCoerceSubformCellFromStorage(
  col: Pick<CubeFieldSchemaNode, 'key' | 'type'>,
  val: unknown,
  parseUpload: (raw: unknown) => CubePersistedFileItem[],
): unknown {
  const t = String(col.type);
  if (t === 'checkbox' || t === 'multi_select') {
    if (Array.isArray(val)) return val.map((item) => String(item));
    if (typeof val === 'string') {
      return val
        .split(',')
        .map((item) => item.trim())
        .filter(Boolean);
    }
    return [];
  }
  if (t === 'date_range') {
    if (Array.isArray(val) && val.length === 2) return val.map(String);
    if (typeof val === 'string' && val.includes('~')) {
      const parts = val
        .split('~')
        .map((item) => item.trim())
        .filter(Boolean);
      return parts.length === 2 ? parts : [];
    }
    return [];
  }
  if (t === 'number') {
    if (val === '' || val === null || val === undefined) return '';
    // 与 dialog-values.ts 的 preserveStoredNumber 一致：编辑过程保留原文，提交时才转 number
    return typeof val === 'number' ? val : String(val);
  }
  if (t === 'attachment' || t === 'image_upload') {
    return parseUpload(val);
  }
  return val === null || val === undefined ? '' : String(val);
}

function legacyBuildEmptySubformRow(subformField: CubeFieldSchemaNode): Record<string, unknown> {
  const row: Record<string, unknown> = {};
  for (const col of subformField.subformColumnFields || []) {
    initSubformCellDefault(col, row);
  }
  return row;
}

function legacyMergeSubformRowWithDefaults(
  raw: unknown,
  subformField: CubeFieldSchemaNode,
  parseUpload: (raw: unknown) => CubePersistedFileItem[],
): Record<string, unknown> {
  const row = legacyBuildEmptySubformRow(subformField);
  if (!raw || typeof raw !== 'object') return row;
  const obj = raw as Record<string, unknown>;
  for (const col of subformField.subformColumnFields || []) {
    if (Object.hasOwn(obj, col.key)) {
      row[col.key] = legacyCoerceSubformCellFromStorage(col, obj[col.key], parseUpload);
    }
  }
  return row;
}

function legacyNormalizeSubformRowsFromStorage(
  raw: unknown,
  subformField: CubeFieldSchemaNode,
  parseUpload: (raw: unknown) => CubePersistedFileItem[],
): Record<string, unknown>[] {
  let rows: unknown[] = [];
  if (Array.isArray(raw)) rows = raw;
  else if (typeof raw === 'string' && raw.trim()) {
    try {
      const parsed = JSON.parse(raw) as unknown;
      if (Array.isArray(parsed)) rows = parsed;
    } catch {
      rows = [];
    }
  }
  if (!rows.length) {
    const n = subformField.subformDefaultRows ?? 1;
    return Array.from({ length: n }, () => legacyBuildEmptySubformRow(subformField));
  }
  const merged = rows.map((item) =>
    legacyMergeSubformRowWithDefaults(item, subformField, parseUpload),
  );
  const minR = subformField.subformMinRows ?? 1;
  while (merged.length < minR) {
    merged.push(legacyBuildEmptySubformRow(subformField));
  }
  return merged;
}

type LegacyRowAssignContext = {
  row: Record<string, unknown>;
  parseUpload: (raw: unknown) => CubePersistedFileItem[];
};

function legacyAssignRowValueToModelField(
  node: CubeFieldSchemaNode,
  next: Record<string, unknown>,
  ctx: LegacyRowAssignContext,
): void {
  if (node.type === 'divider') return;
  if (node.type === 'tabs') {
    if (node.tabsNestedPlaceholder) return;
    for (const tab of node.tabsTabList || []) {
      (node.tabsPaneFieldsByTabId?.[tab.id] || []).forEach((child) =>
        legacyAssignRowValueToModelField(child, next, ctx),
      );
    }
    return;
  }
  if (node.type === 'subform') {
    next[node.key] = legacyNormalizeSubformRowsFromStorage(
      ctx.row[node.key],
      node,
      ctx.parseUpload,
    );
    return;
  }
  assignScalarDialogFieldFromRow(node, {
    next,
    row: ctx.row,
    parseUpload: ctx.parseUpload,
  });
}

function buildLegacyRowDialogModelFromTableRow(
  dialogFields: CubeFieldSchemaNode[],
  row: Record<string, unknown>,
  parseUpload: (raw: unknown) => CubePersistedFileItem[],
): Record<string, unknown> {
  const next = buildEmptyRowDialogModelFromWalkFields(dialogFields);
  const ctx: LegacyRowAssignContext = { row, parseUpload };
  dialogFields.forEach((node) => legacyAssignRowValueToModelField(node, next, ctx));
  return next;
}

function expectRowDialogModelParity(
  schema: PersistedFieldSchema[],
  row: Record<string, unknown>,
): void {
  const dialogFields = buildCubeFieldSchemaTree(schema);
  const legacyModel = buildLegacyRowDialogModelFromTableRow(dialogFields, row, testParseUpload);
  const schemaModel = buildRowDialogModelFromTableRowSchema(schema, row, {
    parseUpload: testParseUpload,
  });
  expect(schemaModel).toEqual(legacyModel);
}

describe('buildRowDialogModelFromTableRowSchema', () => {
  it('matches schema tree assign parity for scalar and tabs fields', () => {
    const schema: PersistedFieldSchema[] = [
      field({ id: 'f_name', code: 'name', type: 'input_text', label: '名称' }),
      field({ id: 'f_tags', code: 'tags', type: 'checkbox', label: '标签' }),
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
    const row = {
      name: 'Widget',
      tags: 'a, b',
      tab_note: 'note text',
    };
    expectRowDialogModelParity(schema, row);
    expect(
      buildRowDialogModelFromTableRowSchema(schema, row, { parseUpload: testParseUpload }),
    ).toEqual({
      name: 'Widget',
      tags: ['a', 'b'],
      tab_note: 'note text',
    });
  });

  it('matches legacy assign for subform JSON rows and min rows padding', () => {
    const schema: PersistedFieldSchema[] = [
      field({
        id: 'sub_1',
        code: 'order_items',
        type: 'subform',
        label: '明细',
        specialSettings: { defaultRows: 1, minRows: 2 },
      }),
      field({
        id: 'col_qty',
        code: 'qty',
        type: 'number',
        label: '数量',
        parentId: 'sub_1',
        order: 1,
      }),
    ];
    const row = {
      order_items: JSON.stringify([{ qty: '3' }]),
    };
    expectRowDialogModelParity(schema, row);
    expect(
      buildRowDialogModelFromTableRowSchema(schema, row, { parseUpload: testParseUpload }),
    ).toEqual({
      order_items: [{ qty: '3' }, { qty: '' }],
    });
  });

  it('matches legacy assign for member, department, relation, and upload fields', () => {
    const schema: PersistedFieldSchema[] = [
      field({ id: 'f_owner', code: 'owner', type: 'member_picker', label: '负责人' }),
      field({ id: 'f_dept', code: 'dept', type: 'department_picker', label: '部门' }),
      field({ id: 'f_rel', code: 'related', type: 'select_data', label: '关联' }),
      field({ id: 'f_files', code: 'files', type: 'attachment', label: '附件' }),
    ];
    const relation = { id: 'r1', label: '客户A' };
    const files = [{ name: 'a.pdf', size: 100, type: 'application/pdf', uid: 'u1' }];
    const row = {
      owner: { id: 1, name: 'Alice' },
      dept: { id: 10, name: '研发部' },
      related: JSON.stringify(relation),
      files: JSON.stringify(files),
    };
    expectRowDialogModelParity(schema, row);
    expect(
      buildRowDialogModelFromTableRowSchema(schema, row, { parseUpload: testParseUpload }),
    ).toEqual({
      owner: { id: 1, name: 'Alice' },
      dept: { id: 10, name: '研发部' },
      related: relation,
      files,
    });
  });

  it('mergeSubformRowWithDefaultsFromWalkField preserves defaults for missing cells', () => {
    const schema: PersistedFieldSchema[] = [
      field({ id: 'sub_1', code: 'items', type: 'subform', label: '明细' }),
      field({
        id: 'col_qty',
        code: 'qty',
        type: 'number',
        label: '数量',
        parentId: 'sub_1',
        order: 1,
      }),
      field({
        id: 'col_tags',
        code: 'tags',
        type: 'checkbox',
        label: '标签',
        parentId: 'sub_1',
        order: 2,
      }),
    ];
    const row = { items: JSON.stringify([{ qty: '5' }]) };
    expectRowDialogModelParity(schema, row);
    expect(
      buildRowDialogModelFromTableRowSchema(schema, row, { parseUpload: testParseUpload }),
    ).toEqual({
      items: [{ qty: '5', tags: [] }],
    });
  });
});
