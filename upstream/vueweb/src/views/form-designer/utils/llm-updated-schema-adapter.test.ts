import { describe, expect, it } from 'vitest';
import {
  adaptLlmUpdatedSchema,
  extractSubformFieldsFromUpdatedSchema,
  hasNonEmptyUpdatedSchemaFields,
  inferFieldCodeFromId,
  mapLlmFieldItem,
  readLlmFieldMeta,
} from './llm-updated-schema-adapter';
import {
  buildCanvasRevisionKeyFromFlatFields,
  buildRevisionTreeFromFlatFields,
} from './canvas-fields-revision';

describe('hasNonEmptyUpdatedSchemaFields', () => {
  it('returns true whenever fields array is non-empty', () => {
    expect(hasNonEmptyUpdatedSchemaFields({ fields: [{ type: 'divider', id: 'd1' }] })).toBe(true);
    expect(hasNonEmptyUpdatedSchemaFields({ fields: [] })).toBe(false);
  });
});

describe('adaptLlmUpdatedSchema', () => {
  it('maps label to both label and title while preserving ids', () => {
    const result = adaptLlmUpdatedSchema({
      title: '请假单',
      fields: [
        {
          id: 'field_dept',
          key: 'field_dept',
          schemaFieldId: 'field_dept',
          label: '所属部门',
          type: 'input_text',
        },
      ],
    });

    expect(result.dslSchema?.fieldSchema[0]).toMatchObject({
      id: 'field_dept',
      key: 'field_dept',
      label: '所属部门',
      title: '所属部门',
      schemaFieldId: 'field_dept',
    });
  });

  it('normalizes minimal field with only id/label/type', () => {
    const result = adaptLlmUpdatedSchema({
      title: '测试表单',
      fields: [
        {
          id: 'fld_xxx',
          label: '手机号',
          type: 'input_text',
        },
      ],
    });

    expect(result.hasUpdatedSchema).toBe(true);
    expect(result.aiFields?.fields).toHaveLength(1);
    expect(result.dslSchema?.fieldSchema[0]).toMatchObject({
      id: 'fld_xxx',
      key: 'field_xxx',
      field: 'field_xxx',
      label: '手机号',
      type: 'input_text',
      schemaFieldId: 'fld_xxx',
      schemaFieldCode: 'field_xxx',
    });
  });

  it('adapts flat subform rows with parentId-only children', () => {
    const result = adaptLlmUpdatedSchema({
      title: '隐患上报',
      fields: [
        {
          id: 'fld_843125c2',
          label: '隐患上报明细',
          type: 'subform',
        },
        { label: '序列号', parentId: 'fld_843125c2' },
        { label: '名称', parentId: 'fld_843125c2' },
        { label: '时间', parentId: 'fld_843125c2' },
      ],
    });

    expect(result.dslSchema?.fieldSchema).toHaveLength(4);
    const subform = result.dslSchema?.fieldSchema.find((field) => field.type === 'subform');
    const children = result.dslSchema?.fieldSchema.filter(
      (field) => field.parentId === 'fld_843125c2',
    );
    expect(subform?.label).toBe('隐患上报明细');
    expect(children?.map((field) => field.label)).toEqual(['序列号', '名称', '时间']);
    expect(children?.[0]?.type).toBe('number');
    expect(children?.[2]?.type).toBe('date_time');
  });

  it('extractSubformFieldsFromUpdatedSchema ignores non-subform root fields', () => {
    const extracted = extractSubformFieldsFromUpdatedSchema({
      title: '请假申请',
      fields: [
        { id: 'main_1', label: '申请人', type: 'input_text' },
        {
          label: '请假明细子表',
          type: 'subform',
          children: [
            { id: 'c1', label: '序列号', type: 'number' },
            { id: 'c2', label: '名称', type: 'input_text' },
          ],
        },
      ],
    });

    expect(extracted.some((field) => field.label === '申请人')).toBe(false);
    expect(extracted.find((field) => field.type === 'subform')?.label).toBe('请假明细子表');
    expect(extracted.filter((field) => field.parentId).map((field) => field.label)).toEqual([
      '序列号',
      '名称',
    ]);
  });

  it('flattens subform children into fieldSchema with parentId', () => {
    const result = adaptLlmUpdatedSchema({
      title: '出差申请',
      fields: [
        {
          label: '出差明细',
          type: 'subform',
          children: [
            {
              id: 'fld_child_1',
              label: '目的地',
              type: 'input_text',
            },
            {
              id: 'fld_child_2',
              label: '天数',
              type: 'number',
            },
          ],
        },
      ],
    });

    expect(result.dslSchema?.fieldSchema).toHaveLength(3);
    const subform = result.dslSchema?.fieldSchema.find((field) => field.type === 'subform');
    const children = result.dslSchema?.fieldSchema.filter(
      (field) => field.parentId === subform?.id,
    );
    expect(subform?.label).toBe('出差明细');
    expect(subform?.layoutSpan).toBe('full');
    expect(children).toHaveLength(2);
    expect(children?.[0]).toMatchObject({
      label: '目的地',
      key: 'field_child_1',
      schemaFieldId: 'fld_child_1',
    });
  });
});

describe('readLlmFieldMeta', () => {
  it('auto fills key/field/schema identifiers from fld_* id', () => {
    expect(readLlmFieldMeta({ id: 'fld_123', label: '手机号', type: 'input_text' }, 0)).toEqual({
      label: '手机号',
      type: 'input_text',
      id: 'fld_123',
      key: 'field_123',
      field: 'field_123',
      schemaFieldId: 'fld_123',
      schemaFieldCode: 'field_123',
    });
  });
});

describe('inferFieldCodeFromId', () => {
  it('derives field code from fld prefix', () => {
    expect(inferFieldCodeFromId('fld_abc', 0)).toBe('field_abc');
    expect(inferFieldCodeFromId('', 2)).toBe('field_3');
  });
});

describe('mapLlmFieldItem', () => {
  it('does not drop field when key/field are missing', () => {
    const mapped = mapLlmFieldItem({ id: 'fld_xxx', label: '手机号', type: 'input_text' }, 0);
    expect(mapped.fieldSchemaItem.key).toBe('field_xxx');
    expect(mapped.fieldSchemaItem.field).toBe('field_xxx');
  });
});

describe('buildCanvasRevisionKeyFromFlatFields', () => {
  it('changes when label changes but ids stay the same', () => {
    const before = buildCanvasRevisionKeyFromFlatFields([
      { id: 'f1', label: '部门', type: 'input_text', layoutSpan: '1/3' },
    ]);
    const after = buildCanvasRevisionKeyFromFlatFields([
      { id: 'f1', label: '所属部门', type: 'input_text', layoutSpan: '1/3' },
    ]);
    expect(before).not.toBe(after);
  });

  it('changes when flat subform and parentId children are added', () => {
    const before = buildCanvasRevisionKeyFromFlatFields([
      { id: 'f1', label: '申请人', type: 'input_text', layoutSpan: '1/3', parentId: null },
    ]);
    const after = buildCanvasRevisionKeyFromFlatFields([
      { id: 'f1', label: '申请人', type: 'input_text', layoutSpan: '1/3', parentId: null },
      {
        id: 'fld_843125c2',
        label: '隐患上报明细',
        type: 'subform',
        layoutSpan: 'full',
        parentId: null,
      },
      { id: 'c1', label: '序列号', type: 'number', layoutSpan: '1/3', parentId: 'fld_843125c2' },
      { id: 'c2', label: '名称', type: 'input_text', layoutSpan: '1/3', parentId: 'fld_843125c2' },
      { id: 'c3', label: '时间', type: 'date_time', layoutSpan: '1/3', parentId: 'fld_843125c2' },
    ]);
    expect(before).not.toBe(after);
    const tree = buildRevisionTreeFromFlatFields([
      { id: 'fld_843125c2', label: '隐患上报明细', type: 'subform', parentId: null },
      { id: 'c1', label: '序列号', type: 'number', parentId: 'fld_843125c2' },
    ]);
    expect(tree[0]?.children?.map((child) => child.label)).toEqual(['序列号']);
  });

  it('changes when subform children change in nested revision input', () => {
    const before = buildCanvasRevisionKeyFromFlatFields([
      { id: 'sf1', label: '明细', type: 'subform', layoutSpan: 'full', parentId: null },
      { id: 'c1', label: '数量', type: 'number', layoutSpan: '1/4', parentId: 'sf1' },
    ]);
    const after = buildCanvasRevisionKeyFromFlatFields([
      { id: 'sf1', label: '明细', type: 'subform', layoutSpan: 'full', parentId: null },
      { id: 'c1', label: '数量', type: 'number', layoutSpan: '1/4', parentId: 'sf1' },
      { id: 'c2', label: '单价', type: 'number', layoutSpan: '1/4', parentId: 'sf1' },
    ]);
    expect(before).not.toBe(after);
  });
});
