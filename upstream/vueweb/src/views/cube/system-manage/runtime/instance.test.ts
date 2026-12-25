import { describe, expect, it, vi } from 'vitest';
import type { FormInstanceDetailRes } from '@/service/api/form-designer';
import type { PersistedFieldSchema } from '@/views/form-designer/types/schema';
import { buildCubeFieldSchemaTree } from './field-schema-walker';
import { cubeModelToRuntimeModel, runtimeModelToCubeModel } from './form-runtime-adapter';
import {
  buildInstanceCreatePayloadFromSchema,
  buildInstanceEditPayloadFromSchema,
  buildInstanceSubmitPayload,
  buildInstanceSubmitPayloadFromSchema,
  buildSubformLineValuesFromSchema,
  mapDetailToDialogModel,
} from './instance';

vi.mock('@/views/form-designer/utils/department-field-utils', () => ({
  normalizeDepartmentFieldValue: (raw: unknown) => {
    if (raw === null || raw === undefined || raw === '') return null;
    if (typeof raw === 'object' && !Array.isArray(raw)) {
      const r = raw as Record<string, unknown>;
      return { id: r.id, name: String(r.name ?? '') };
    }
    return null;
  },
  normalizeDepartmentMultiValue: (raw: unknown) => {
    if (!Array.isArray(raw)) return [];
    return raw.map((item) => {
      const r = item as Record<string, unknown>;
      return { id: r.id, name: String(r.name ?? '') };
    });
  },
}));

vi.mock('@/views/form-designer/utils/member-field-utils', () => ({
  normalizeMemberFieldValue: (raw: unknown) => {
    if (raw === null || raw === undefined || raw === '') return null;
    if (typeof raw === 'object' && !Array.isArray(raw)) {
      const r = raw as Record<string, unknown>;
      return { id: r.id, name: String(r.name ?? '') };
    }
    return null;
  },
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

function makeDetail(
  partial: Pick<FormInstanceDetailRes, 'root_values' | 'subform_values'> &
    Partial<Omit<FormInstanceDetailRes, 'root_values' | 'subform_values'>>,
): FormInstanceDetailRes {
  return {
    index_id: 1,
    mongo_instance_id: 'mongo_1',
    definition_id: 1,
    status: 'submitted',
    created_by: 1,
    created_at: null,
    updated_at: null,
    root_values: partial.root_values,
    subform_values: partial.subform_values,
    ...partial,
  };
}

describe.each([
  { type: 'member_picker', setting: 'defaultCurrentAccount' },
  { type: 'department_picker', setting: 'defaultCurrentDepartment' },
] as const)('readonly organization default: $type', ({ type, setting }) => {
  function schema(enabled = true): PersistedFieldSchema[] {
    return [
      field({
        id: 'org-id',
        code: 'org',
        type,
        label: '组织字段',
        readonly: true,
        specialSettings: { [setting]: enabled },
      }),
    ];
  }

  it('submits an untouched default through the actual runtime-to-payload chain', () => {
    const fields = schema();
    const value = { id: '101', name: '默认值' };
    const model = runtimeModelToCubeModel({ 'org-id': value }, fields);
    expect(buildInstanceSubmitPayloadFromSchema(fields, model).root_values).toEqual({ org: value });
  });

  it('preserves the saved value on edit and subsequent detail display', () => {
    const fields = schema();
    const value = { id: 'saved-id', name: '之前保存的值' };
    const detailModel = mapDetailToDialogModel(
      makeDetail({ root_values: { org: value }, subform_values: {} }),
      fields,
    );
    const runtime = cubeModelToRuntimeModel(detailModel, fields);
    const payload = buildInstanceSubmitPayloadFromSchema(
      fields,
      runtimeModelToCubeModel(runtime, fields),
    );
    expect(payload.root_values).toEqual({ org: value });
    expect(mapDetailToDialogModel(makeDetail({ ...payload }), fields)).toEqual({ org: value });
  });

  it('keeps ordinary readonly organization fields excluded', () => {
    expect(
      buildInstanceSubmitPayloadFromSchema(schema(false), { org: { id: '1', name: '值' } })
        .root_values,
    ).toEqual({});
  });

  it.each([null, undefined, ''])('does not send an empty readonly default: %s', (value) => {
    expect(buildInstanceSubmitPayloadFromSchema(schema(), { org: value }).root_values).toEqual({});
  });

  it('still excludes fields hidden by a relation', () => {
    expect(
      buildInstanceSubmitPayloadFromSchema(
        schema(),
        { org: { id: '1', name: '值' } },
        new Set(['org-id']),
      ).root_values,
    ).toEqual({});
  });

  it('does not allow this exception to submit a formula field', () => {
    const fields = schema();
    fields[0].specialSettings = { ...fields[0].specialSettings, formulaText: '1+1' };
    expect(
      buildInstanceSubmitPayloadFromSchema(fields, { org: { id: '1', name: '值' } }).root_values,
    ).toEqual({});
  });
});

describe('mapDetailToDialogModel', () => {
  it('maps root scalar fields by schema code to model key', () => {
    const schema: PersistedFieldSchema[] = [
      field({ id: 'f_name', code: 'product_name', type: 'input_text', label: '名称' }),
      field({ id: 'f_qty', code: 'qty', type: 'number', label: '数量' }),
    ];
    const detail = makeDetail({
      root_values: { product_name: 'Widget', qty: 3 },
      subform_values: {},
    });

    expect(mapDetailToDialogModel(detail, schema)).toEqual({
      product_name: 'Widget',
      qty: 3,
    });
  });

  it('maps tabs pane fields from root_values', () => {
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
    const detail = makeDetail({
      root_values: { tab_note: 'hello tabs' },
      subform_values: {},
    });

    expect(mapDetailToDialogModel(detail, schema)).toEqual({
      tab_note: 'hello tabs',
    });
  });

  it('maps subform_values by schemaFieldId and column codes to row keys', () => {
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
      field({
        id: 'col_name',
        code: 'item_name',
        type: 'input_text',
        label: '品名',
        parentId: 'sub_1',
        order: 2,
      }),
    ];
    const detail = makeDetail({
      root_values: {},
      subform_values: {
        sub_1: [
          { qty: 2, item_name: 'A' },
          { qty: 5, item_name: 'B' },
        ],
      },
    });

    expect(mapDetailToDialogModel(detail, schema)).toEqual({
      order_items: [
        { qty: 2, item_name: 'A' },
        { qty: 5, item_name: 'B' },
      ],
    });
  });

  it('submits and remaps member/department columns inside subform', () => {
    const schema: PersistedFieldSchema[] = [
      field({ id: 'sub_1', code: 'order_items', type: 'subform', label: '明细' }),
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

    const model = {
      order_items: [
        {
          owner: { id: 'u1', name: '张三' },
          team: [{ id: 'u2', name: '李四' }],
          dept: { id: 'd1', name: '研发部' },
          depts: [{ id: 'd2', name: '产品部' }],
        },
      ],
    };

    const payload = buildInstanceSubmitPayloadFromSchema(schema, model);
    expect(payload.subform_values.sub_1).toEqual([
      {
        owner: { id: 'u1', name: '张三' },
        team: [{ id: 'u2', name: '李四' }],
        dept: { id: 'd1', name: '研发部' },
        depts: [{ id: 'd2', name: '产品部' }],
      },
    ]);

    const detail = makeDetail({
      root_values: {},
      subform_values: payload.subform_values,
    });
    expect(mapDetailToDialogModel(detail, schema)).toEqual(model);
  });

  it('normalizes member and department fields', () => {
    const schema: PersistedFieldSchema[] = [
      field({ id: 'f_owner', code: 'owner', type: 'member_picker', label: '负责人' }),
      field({ id: 'f_team', code: 'team', type: 'member_multi', label: '成员' }),
      field({ id: 'f_dept', code: 'dept', type: 'department_picker', label: '部门' }),
      field({ id: 'f_depts', code: 'depts', type: 'department_multi', label: '多部门' }),
    ];
    const detail = makeDetail({
      root_values: {
        owner: { id: 1, name: 'Alice' },
        team: [{ id: 2, name: 'Bob' }],
        dept: { id: 10, name: '研发部' },
        depts: [{ id: 11, name: '产品部' }],
      },
      subform_values: {},
    });

    const model = mapDetailToDialogModel(detail, schema);
    expect(model.owner).toEqual({ id: 1, name: 'Alice' });
    expect(model.team).toEqual([{ id: 2, name: 'Bob' }]);
    expect(model.dept).toEqual({ id: 10, name: '研发部' });
    expect(model.depts).toEqual([{ id: 11, name: '产品部' }]);
  });

  it('passes through relation and upload values', () => {
    const schema: PersistedFieldSchema[] = [
      field({ id: 'f_rel', code: 'related', type: 'select_data', label: '关联' }),
      field({ id: 'f_files', code: 'files', type: 'attachment', label: '附件' }),
      field({ id: 'f_img', code: 'images', type: 'image_upload', label: '图片' }),
    ];
    const files = [{ name: 'a.pdf', size: 100, uid: 'u1' }];
    const images = [{ name: 'b.png', size: 200, uid: 'u2' }];
    const relation = { id: 'r1', label: '客户A' };
    const detail = makeDetail({
      root_values: {
        related: relation,
        files,
        images,
      },
      subform_values: {},
    });

    expect(mapDetailToDialogModel(detail, schema)).toEqual({
      related: relation,
      files,
      images,
    });
  });

  it('skips invisible root fields per schema walker visibility', () => {
    const schema: PersistedFieldSchema[] = [
      field({ id: 'f_visible', code: 'visible', type: 'input_text', label: '可见', visible: true }),
      field({ id: 'f_hidden', code: 'hidden', type: 'input_text', label: '隐藏', visible: false }),
    ];
    const detail = makeDetail({
      root_values: { visible: 'yes', hidden: 'no' },
      subform_values: {},
    });

    expect(mapDetailToDialogModel(detail, schema)).toEqual({
      visible: 'yes',
    });
  });

  it('uses field id as key and root_values lookup when code is absent', () => {
    const schema: PersistedFieldSchema[] = [
      field({ id: 'field_only_id', code: '', type: 'input_text', label: '无 code' }),
    ];
    const detail = makeDetail({
      root_values: { field_only_id: 'by-id' },
      subform_values: {},
    });

    expect(mapDetailToDialogModel(detail, schema)).toEqual({
      field_only_id: 'by-id',
    });
  });
});

function expectPayloadBuilderParity(
  schema: PersistedFieldSchema[],
  model: Record<string, unknown>,
): void {
  const dialogFields = buildCubeFieldSchemaTree(schema);
  const legacyPayload = buildInstanceSubmitPayload(dialogFields, model);
  const schemaPayload = buildInstanceSubmitPayloadFromSchema(schema, model);
  expect(schemaPayload).toEqual(legacyPayload);
}

describe('buildInstanceSubmitPayloadFromSchema', () => {
  it('matches legacy builder for root scalar fields', () => {
    const schema: PersistedFieldSchema[] = [
      field({ id: 'f_name', code: 'product_name', type: 'input_text', label: '名称' }),
      field({ id: 'f_qty', code: 'qty', type: 'number', label: '数量' }),
    ];
    expectPayloadBuilderParity(schema, {
      product_name: 'Widget',
      qty: '12',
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
    expectPayloadBuilderParity(schema, { tab_note: 'hello tabs' });
  });

  it('matches legacy builder for subform rows and schemaFieldId mapping', () => {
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
      field({
        id: 'col_name',
        code: 'item_name',
        type: 'input_text',
        label: '品名',
        parentId: 'sub_1',
        order: 2,
      }),
    ];
    expectPayloadBuilderParity(schema, {
      order_items: [
        { qty: '2', item_name: 'A' },
        { qty: '', item_name: 'B' },
      ],
    });
  });

  it('matches legacy builder when skipping readonly, formula, and divider fields', () => {
    const schema: PersistedFieldSchema[] = [
      field({ id: 'f_ok', code: 'ok', type: 'input_text', label: '可提交' }),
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
      field({ id: 'div_1', code: '', type: 'divider', label: '分割' }),
    ];
    expectPayloadBuilderParity(schema, {
      ok: 'yes',
      readonly_field: 'ignored',
      calc: 'ignored',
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
    expectPayloadBuilderParity(schema, {
      nested_tabs: 'ignored',
      items: [{ qty: '3', nested_items: [{ x: 1 }] }],
    });
  });

  it('matches legacy builder for member, department, relation, and upload normalization', () => {
    const schema: PersistedFieldSchema[] = [
      field({ id: 'f_owner', code: 'owner', type: 'member_picker', label: '负责人' }),
      field({ id: 'f_team', code: 'team', type: 'member_multi', label: '成员' }),
      field({ id: 'f_dept', code: 'dept', type: 'department_picker', label: '部门' }),
      field({ id: 'f_rel', code: 'related', type: 'select_data', label: '关联' }),
      field({ id: 'f_files', code: 'files', type: 'attachment', label: '附件' }),
      field({ id: 'f_tags', code: 'tags', type: 'checkbox', label: '标签' }),
    ];
    const relation = { id: 'r1', label: '客户A' };
    const files = [{ name: 'a.pdf', size: 100, type: 'application/pdf', uid: 'u1', extra: 'x' }];
    expectPayloadBuilderParity(schema, {
      owner: { id: 1, name: 'Alice', extra: 'drop-me' },
      team: [{ id: 2, name: 'Bob' }, null],
      dept: { id: 10, name: '研发部' },
      related: relation,
      files,
      tags: 'a,b',
    });
  });

  it('matches legacy builder when invisible root fields are filtered out', () => {
    const schema: PersistedFieldSchema[] = [
      field({ id: 'f_visible', code: 'visible', type: 'input_text', label: '可见', visible: true }),
      field({ id: 'f_hidden', code: 'hidden', type: 'input_text', label: '隐藏', visible: false }),
    ];
    expectPayloadBuilderParity(schema, { visible: 'yes', hidden: 'no' });
  });

  it('returns empty payload when fieldSchema is missing (production guard path)', () => {
    expect(
      buildInstanceSubmitPayloadFromSchema(undefined as unknown as PersistedFieldSchema[], {}),
    ).toEqual({
      root_values: {},
      subform_values: {},
    });
  });

  it('keeps a retired checkbox answer when loading and submitting an existing record', () => {
    const schema: PersistedFieldSchema[] = [
      field({
        id: 'f_tags',
        code: 'tags',
        type: 'checkbox',
        label: '标签',
        specialSettings: {
          options: [{ label: '选项2', value: '选项2' }],
          retiredOptionValues: ['选项1'],
          defaultMode: 'custom',
          defaultValue: ['选项1', '选项2'],
        },
      }),
    ];
    const detail = makeDetail({
      root_values: { tags: ['选项1', '选项2'] },
      subform_values: {},
    });

    expect(mapDetailToDialogModel(detail, schema).tags).toEqual(['选项1', '选项2']);
    expect(
      buildInstanceEditPayloadFromSchema(schema, { tags: ['选项1', '选项2'] }).root_values.tags,
    ).toEqual(['选项1', '选项2']);
  });

  it('produces identical payload for submit and draft actions', () => {
    const schema: PersistedFieldSchema[] = [
      field({ id: 'f_name', code: 'product_name', type: 'input_text', label: '名称' }),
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
    const model = {
      product_name: 'Widget',
      order_items: [{ qty: '1' }],
    };
    const submitPayload = buildInstanceSubmitPayloadFromSchema(schema, model);
    const draftPayload = buildInstanceSubmitPayloadFromSchema(schema, model);
    expect(draftPayload).toEqual(submitPayload);
    expect(submitPayload).toEqual({
      root_values: { product_name: 'Widget' },
      subform_values: { sub_1: [{ qty: 1 }] },
    });
  });
});

describe('buildInstanceCreatePayloadFromSchema', () => {
  const readonlyDefaultSchema: PersistedFieldSchema[] = [
    field({
      id: 'f_status',
      code: 'status',
      type: 'input_text',
      readonly: true,
      specialSettings: { defaultMode: 'custom', defaultValue: '待处理' },
    }),
    field({ id: 'f_locked', code: 'locked', type: 'input_text', readonly: true }),
    field({ id: 'f_note', code: 'note', type: 'input_text' }),
  ];
  const model = { status: '待处理', locked: 'hack', note: 'hi' };

  it('keeps readonly fields that have a default, drops readonly fields without one', () => {
    expect(buildInstanceCreatePayloadFromSchema(readonlyDefaultSchema, model).root_values).toEqual({
      status: '待处理',
      note: 'hi',
    });
  });

  it('edit payload keeps readonly fields whose default is a formula (jdy2-g6)', () => {
    const schema: PersistedFieldSchema[] = [
      field({ id: 'f_amount', code: 'amount', type: 'number' }),
      field({
        id: 'f_total',
        code: 'total',
        type: 'number',
        readonly: true,
        specialSettings: { defaultMode: 'formula', defaultFormulaText: 'ROUND([amount] * 2, 2)' },
      }),
      field({ id: 'f_locked', code: 'locked', type: 'input_text', readonly: true }),
    ];
    expect(
      buildInstanceEditPayloadFromSchema(schema, { amount: 3, total: 6, locked: 'hack' })
        .root_values,
    ).toEqual({ amount: 3, total: 6 });
  });

  it('edit payload still skips every readonly field', () => {
    expect(buildInstanceSubmitPayloadFromSchema(readonlyDefaultSchema, model).root_values).toEqual({
      note: 'hi',
    });
  });

  it('reaches defaulted fields inside readonly tabs', () => {
    const schema: PersistedFieldSchema[] = [
      field({
        id: 'tabs_1',
        type: 'tabs',
        readonly: true,
        specialSettings: { tabs: [{ id: 'tab_a', label: 'A' }] },
      }),
      field({
        id: 'f_applicant',
        code: 'applicant',
        type: 'member_picker',
        parentId: 'tabs_1',
        tabId: 'tab_a',
        specialSettings: { defaultCurrentAccount: true },
      }),
      field({ id: 'f_memo', code: 'memo', type: 'input_text', parentId: 'tabs_1', tabId: 'tab_a' }),
    ];
    const payload = buildInstanceCreatePayloadFromSchema(schema, {
      applicant: { id: 7, name: '张三' },
      memo: 'x',
    });
    expect(payload.root_values).toEqual({ applicant: { id: 7, name: '张三' } });
  });

  it('respects relation-hidden fields', () => {
    const payload = buildInstanceCreatePayloadFromSchema(
      readonlyDefaultSchema,
      model,
      new Set(['f_status']),
    );
    expect(payload.root_values).toEqual({ note: 'hi' });
  });
});

describe('number values are submitted as numbers', () => {
  const schema: PersistedFieldSchema[] = [
    field({ id: 'f_qty', code: 'qty', type: 'number' }),
    field({ id: 'f_code', code: 'code', type: 'input_text' }),
    field({ id: 'sub_1', code: 'lines', type: 'subform' }),
    field({ id: 'col_price', code: 'price', type: 'number', parentId: 'sub_1', order: 1 }),
    field({ id: 'col_memo', code: 'memo', type: 'input_text', parentId: 'sub_1', order: 2 }),
  ];

  it('converts numeric text of number fields only, in root and subform rows', () => {
    const payload = buildInstanceEditPayloadFromSchema(schema, {
      qty: '12.50',
      code: '007',
      lines: [{ price: '3', memo: '9' }, { price: '' }],
    });
    expect(payload.root_values).toEqual({ qty: 12.5, code: '007' });
    expect(payload.subform_values).toEqual({
      sub_1: [
        { price: 3, memo: '9' },
        { price: null, memo: null },
      ],
    });
  });

  it('keeps over-long numeric text so precision is never silently lost', () => {
    const payload = buildInstanceEditPayloadFromSchema(schema, { qty: '1234567890123456' });
    expect(payload.root_values.qty).toBe('1234567890123456');
  });

  it('single subform line values use the same column mapping and conversion', () => {
    expect(
      buildSubformLineValuesFromSchema(schema, 'sub_1', { price: '0.6667', memo: '1' }),
    ).toEqual({ price: 0.6667, memo: '1' });
    expect(buildSubformLineValuesFromSchema(schema, 'missing', { price: '1' })).toEqual({
      price: '1',
    });
  });

  it('finds subforms placed inside tabs', () => {
    const tabsSchema: PersistedFieldSchema[] = [
      field({
        id: 'tabs_1',
        type: 'tabs',
        specialSettings: { tabs: [{ id: 'tab_a', label: 'A' }] },
      }),
      field({ id: 'sub_1', code: 'lines', type: 'subform', parentId: 'tabs_1', tabId: 'tab_a' }),
      field({ id: 'col_price', code: 'price', type: 'number', parentId: 'sub_1', order: 1 }),
    ];
    expect(buildSubformLineValuesFromSchema(tabsSchema, 'sub_1', { price: '2' })).toEqual({
      price: 2,
    });
  });
});

describe('formula field payload', () => {
  const formulaSchema: PersistedFieldSchema[] = [
    field({ id: 'f_price', code: 'price', type: 'number' }),
    field({
      id: 'f_total',
      code: 'total',
      type: 'number',
      specialSettings: { formulaText: '[price]*2' },
    }),
    field({
      id: 'f_total_ro',
      code: 'total_ro',
      type: 'number',
      readonly: true,
      specialSettings: { formulaText: '[price]*3' },
    }),
    field({ id: 'f_locked', code: 'locked', type: 'input_text', readonly: true }),
  ];
  const model = { price: 5, total: 10, total_ro: 15, locked: 'hack' };

  it('create payload saves computed formula values', () => {
    expect(buildInstanceCreatePayloadFromSchema(formulaSchema, model).root_values).toEqual({
      price: 5,
      total: 10,
      total_ro: 15,
    });
  });

  it('edit payload saves recomputed formula values but not other readonly fields', () => {
    expect(buildInstanceEditPayloadFromSchema(formulaSchema, model).root_values).toEqual({
      price: 5,
      total: 10,
      total_ro: 15,
    });
  });

  it('relation-hidden formula fields are not submitted', () => {
    const payload = buildInstanceEditPayloadFromSchema(formulaSchema, model, new Set(['f_total']));
    expect(payload.root_values).toEqual({ price: 5, total_ro: 15 });
  });

  it('formula fields inside readonly tabs are submitted', () => {
    const schema: PersistedFieldSchema[] = [
      field({
        id: 'tabs_1',
        type: 'tabs',
        readonly: true,
        specialSettings: { tabs: [{ id: 'tab_a', label: 'A' }] },
      }),
      field({
        id: 'f_total',
        code: 'total',
        type: 'number',
        parentId: 'tabs_1',
        tabId: 'tab_a',
        specialSettings: { formulaText: '[price]*2' },
      }),
      field({ id: 'f_memo', code: 'memo', type: 'input_text', parentId: 'tabs_1', tabId: 'tab_a' }),
    ];
    expect(buildInstanceEditPayloadFromSchema(schema, { total: 4, memo: 'x' }).root_values).toEqual(
      { total: 4 },
    );
  });

  it('shared submit payload still skips formula fields for approver edits', () => {
    expect(buildInstanceSubmitPayloadFromSchema(formulaSchema, model).root_values).toEqual({
      price: 5,
    });
  });
});
