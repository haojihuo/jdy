import { describe, expect, it } from 'vitest';
import type { PersistedFieldSchema } from '@/views/form-designer/types/schema';
import {
  buildCubeFieldSchemaTree,
  findCubeFieldSchemaNodeByKey,
  flattenPersistableCubeFieldNodes,
  getPersistableCubeFieldNodesFromSchema,
  hasVisibleCubeFields,
  normalizeCubeFieldType,
  resolveCubeFieldReadonly,
  walkCubeFieldSchema,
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

describe('system-manage-field-schema-walker', () => {
  it('normalizeCubeFieldType maps rich text aliases', () => {
    expect(normalizeCubeFieldType('richtext')).toBe('rich_text');
    expect(normalizeCubeFieldType('rich-text')).toBe('rich_text');
    expect(normalizeCubeFieldType('input_text')).toBe('input_text');
  });

  it('resolveCubeFieldReadonly honors formula and dialogReadonly', () => {
    const formulaField = field({
      id: 'f1',
      type: 'input_text',
      specialSettings: { formulaText: '1+1' },
    });
    expect(resolveCubeFieldReadonly(formulaField)).toBe(true);
    expect(resolveCubeFieldReadonly(formulaField, { dialogReadonly: true })).toBe(true);

    const plain = field({ id: 'f2', type: 'input_text', readonly: false });
    expect(resolveCubeFieldReadonly(plain)).toBe(false);
    expect(resolveCubeFieldReadonly(plain, { dialogReadonly: true })).toBe(true);
  });

  it('builds root fields and filters invisible roots by default', () => {
    const schema: PersistedFieldSchema[] = [
      field({ id: 'f_visible', code: 'name', type: 'input_text', label: '名称', visible: true }),
      field({ id: 'f_hidden', code: 'hidden', type: 'input_text', label: '隐藏', visible: false }),
    ];

    const tree = buildCubeFieldSchemaTree(schema);
    expect(tree.map((n) => n.key)).toEqual(['name']);
  });

  it('builds tabs with tabId-scoped pane fields', () => {
    const schema: PersistedFieldSchema[] = [
      field({
        id: 'tabs_1',
        code: '',
        type: 'tabs',
        label: '标签',
        specialSettings: {
          tabs: [
            { id: 'tab_a', label: 'A' },
            { id: 'tab_b', label: 'B' },
          ],
        },
      }),
      field({
        id: 'note_a',
        code: 'note_a',
        type: 'textarea',
        label: '备注A',
        parentId: 'tabs_1',
        tabId: 'tab_a',
        order: 1,
      }),
      field({
        id: 'note_b',
        code: 'note_b',
        type: 'textarea',
        label: '备注B',
        parentId: 'tabs_1',
        tabId: 'tab_b',
        order: 1,
      }),
    ];

    const tree = buildCubeFieldSchemaTree(schema, { filterInvisibleRoots: false });
    const tabsNode = tree[0];
    expect(tabsNode.type).toBe('tabs');
    expect(tabsNode.tabsTabList).toEqual([
      { id: 'tab_a', label: 'A' },
      { id: 'tab_b', label: 'B' },
    ]);
    expect(tabsNode.tabsPaneFieldsByTabId?.tab_a?.[0]?.key).toBe('note_a');
    expect(tabsNode.tabsPaneFieldsByTabId?.tab_b?.[0]?.key).toBe('note_b');
  });

  it('builds subform columns with bounds and readonly inheritance', () => {
    const schema: PersistedFieldSchema[] = [
      field({
        id: 'sub_1',
        code: 'items',
        type: 'subform',
        label: '明细',
        readonly: true,
        specialSettings: { defaultRows: 2, minRows: 1, maxRows: 5 },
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

    const tree = buildCubeFieldSchemaTree(schema, { filterInvisibleRoots: false });
    const subform = tree[0];
    expect(subform.type).toBe('subform');
    expect(subform.subformDefaultRows).toBe(2);
    expect(subform.subformMinRows).toBe(1);
    expect(subform.subformColumnFields?.[0]).toMatchObject({
      key: 'qty',
      readonly: true,
      subformCellUnsupported: false,
    });
  });

  it('supports member and department columns inside subform', () => {
    const schema: PersistedFieldSchema[] = [
      field({ id: 'sub_1', code: 'items', type: 'subform', label: '明细' }),
      field({
        id: 'col_owner',
        code: 'owner',
        type: 'member_picker',
        label: '负责人',
        parentId: 'sub_1',
        order: 1,
      }),
      field({
        id: 'col_team',
        code: 'team',
        type: 'member_multi',
        label: '成员',
        parentId: 'sub_1',
        order: 2,
      }),
      field({
        id: 'col_dept',
        code: 'dept',
        type: 'department_picker',
        label: '部门',
        parentId: 'sub_1',
        order: 3,
      }),
      field({
        id: 'col_depts',
        code: 'depts',
        type: 'department_multi',
        label: '多部门',
        parentId: 'sub_1',
        order: 4,
      }),
    ];

    const tree = buildCubeFieldSchemaTree(schema, { filterInvisibleRoots: false });
    const cols = tree[0].subformColumnFields || [];
    expect(cols).toHaveLength(4);
    expect(cols.every((col) => col.subformCellUnsupported !== true)).toBe(true);
  });

  it('supports select data columns inside subform', () => {
    const schema: PersistedFieldSchema[] = [
      field({ id: 'sub_1', code: 'items', type: 'subform', label: '明细' }),
      field({
        id: 'col_product',
        code: 'product',
        type: 'select_data',
        label: '选择数据',
        parentId: 'sub_1',
        order: 1,
      }),
    ];

    const tree = buildCubeFieldSchemaTree(schema, { filterInvisibleRoots: false });
    expect(tree[0].subformColumnFields?.[0]).toMatchObject({
      key: 'product',
      type: 'select_data',
      subformCellUnsupported: false,
    });
  });

  it('marks nested tabs in subform column as unsupported placeholder', () => {
    const schema: PersistedFieldSchema[] = [
      field({ id: 'sub_1', code: 'items', type: 'subform', label: '明细' }),
      field({
        id: 'col_tabs',
        code: '',
        type: 'tabs',
        label: '嵌套标签',
        parentId: 'sub_1',
        order: 1,
      }),
    ];

    const tree = buildCubeFieldSchemaTree(schema, { filterInvisibleRoots: false });
    const col = tree[0].subformColumnFields?.[0];
    expect(col?.subformCellUnsupported).toBe(true);
  });

  it('marks nested tabs under tabs pane as tabsNestedPlaceholder', () => {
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
        code: '',
        type: 'tabs',
        label: '内层',
        parentId: 'tabs_root',
        tabId: 'tab_1',
      }),
    ];

    const tree = buildCubeFieldSchemaTree(schema, { filterInvisibleRoots: false });
    const nested = tree[0].tabsPaneFieldsByTabId?.tab_1?.[0];
    expect(nested).toMatchObject({
      type: 'tabs',
      tabsNestedPlaceholder: true,
      readonly: true,
    });
  });

  it('walkCubeFieldSchema visits root, tabs pane, and subform column contexts', () => {
    const schema: PersistedFieldSchema[] = [
      field({ id: 'name', code: 'name', type: 'input_text', label: '名称' }),
      field({
        id: 'tabs_1',
        code: '',
        type: 'tabs',
        label: '标签',
        specialSettings: { tabs: [{ id: 'tab_a', label: 'A' }] },
      }),
      field({
        id: 'note',
        code: 'note',
        type: 'textarea',
        label: '备注',
        parentId: 'tabs_1',
        tabId: 'tab_a',
      }),
      field({ id: 'sub_1', code: 'items', type: 'subform', label: '明细' }),
      field({
        id: 'qty',
        code: 'qty',
        type: 'number',
        label: '数量',
        parentId: 'sub_1',
      }),
    ];

    const leaves: Array<{ key: string; containerKind: string; tabId?: string }> = [];
    walkCubeFieldSchema(schema, {
      leaf: (node, ctx) => {
        leaves.push({
          key: node.key,
          containerKind: ctx.containerKind,
          tabId: ctx.tabId,
        });
      },
    });

    expect(leaves).toEqual([
      { key: 'name', containerKind: 'root' },
      { key: 'note', containerKind: 'tabs-pane', tabId: 'tab_a' },
      { key: 'qty', containerKind: 'subform-column' },
    ]);
  });

  it('flattenPersistableCubeFieldNodes skips tabs container and includes pane leaves', () => {
    const schema: PersistedFieldSchema[] = [
      field({ id: 'name', code: 'name', type: 'input_text', label: '名称' }),
      field({
        id: 'tabs_1',
        code: '',
        type: 'tabs',
        label: '标签',
        specialSettings: { tabs: [{ id: 'tab_a', label: 'A' }] },
      }),
      field({
        id: 'note',
        code: 'note',
        type: 'textarea',
        label: '备注',
        parentId: 'tabs_1',
        tabId: 'tab_a',
      }),
    ];

    const tree = buildCubeFieldSchemaTree(schema);
    const flat = flattenPersistableCubeFieldNodes(tree);
    expect(flat.map((n) => n.key)).toEqual(['name', 'note']);
  });

  it('findCubeFieldSchemaNodeByKey searches tabs panes', () => {
    const schema: PersistedFieldSchema[] = [
      field({
        id: 'tabs_1',
        code: '',
        type: 'tabs',
        label: '标签',
        specialSettings: { tabs: [{ id: 'tab_a', label: 'A' }] },
      }),
      field({
        id: 'note',
        code: 'note',
        type: 'textarea',
        label: '备注',
        parentId: 'tabs_1',
        tabId: 'tab_a',
      }),
    ];

    const tree = buildCubeFieldSchemaTree(schema, { filterInvisibleRoots: false });
    expect(findCubeFieldSchemaNodeByKey(tree, 'note')?.label).toBe('备注');
    expect(findCubeFieldSchemaNodeByKey(tree, 'missing')).toBeNull();
  });

  it('resolves table-panel subform detail columns and schemaFieldId', () => {
    const schema: PersistedFieldSchema[] = [
      field({ id: 'sub_1', code: 'order_items', type: 'subform', label: '明细' }),
      field({
        id: 'col_status',
        code: 'status',
        type: 'select',
        label: '状态',
        parentId: 'sub_1',
        order: 1,
        specialSettings: {
          enableOptionColor: true,
          options: [{ label: '待处理', value: 'pending', color: '#f00' }],
        },
      }),
      field({
        id: 'col_qty',
        code: 'qty',
        type: 'number',
        label: '数量',
        parentId: 'sub_1',
        order: 2,
      }),
    ];

    const tree = buildCubeFieldSchemaTree(schema);
    const subform = findCubeFieldSchemaNodeByKey(tree, 'order_items');
    expect(subform?.schemaFieldId).toBe('sub_1');
    expect(subform?.subformColumnFields).toHaveLength(2);
    expect(subform?.subformColumnFields?.[0]).toMatchObject({
      key: 'status',
      label: '状态',
      type: 'select',
      enableOptionColor: true,
      options: [{ label: '待处理', value: 'pending', color: '#f00' }],
    });
    expect(subform?.subformColumnFields?.[1]).toMatchObject({
      key: 'qty',
      label: '数量',
      type: 'number',
    });
  });

  it('finds subform node inside tabs pane for table lookup', () => {
    const schema: PersistedFieldSchema[] = [
      field({
        id: 'tabs_1',
        code: '',
        type: 'tabs',
        label: '标签',
        specialSettings: { tabs: [{ id: 'tab_a', label: 'A' }] },
      }),
      field({
        id: 'sub_1',
        code: 'order_items',
        type: 'subform',
        label: '明细',
        parentId: 'tabs_1',
        tabId: 'tab_a',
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

    const tree = buildCubeFieldSchemaTree(schema);
    const subform = findCubeFieldSchemaNodeByKey(tree, 'order_items');
    expect(subform?.schemaFieldId).toBe('sub_1');
    expect(subform?.subformColumnFields?.[0]?.key).toBe('qty');
  });

  it('hasVisibleCubeFields reflects visible root field guard semantics', () => {
    expect(hasVisibleCubeFields([])).toBe(false);

    const allHidden: PersistedFieldSchema[] = [
      field({ id: 'f_hidden', code: 'hidden', type: 'input_text', label: '隐藏', visible: false }),
    ];
    expect(hasVisibleCubeFields(allHidden)).toBe(false);

    const withVisible: PersistedFieldSchema[] = [
      field({ id: 'f_name', code: 'name', type: 'input_text', label: '名称', visible: true }),
    ];
    expect(hasVisibleCubeFields(withVisible)).toBe(true);

    const withVisibleTabsContainer: PersistedFieldSchema[] = [
      field({ id: 'tabs_1', code: '', type: 'tabs', label: '标签' }),
    ];
    expect(hasVisibleCubeFields(withVisibleTabsContainer)).toBe(true);
  });

  it('getPersistableCubeFieldNodesFromSchema matches legacy flatten keys', () => {
    const schema: PersistedFieldSchema[] = [
      field({ id: 'f_name', code: 'name', type: 'input_text', label: '名称' }),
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
    const legacyKeys = flattenPersistableCubeFieldNodes(buildCubeFieldSchemaTree(schema)).map(
      (item) => item.key,
    );
    expect(getPersistableCubeFieldNodesFromSchema(schema).map((item) => item.key)).toEqual(
      legacyKeys,
    );
  });
});
