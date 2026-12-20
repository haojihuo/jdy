import { describe, expect, it } from 'vitest';
import type { FieldSchema, PersistedFieldSchema } from '../types/schema';
import { defaultFormSchema } from '../types/schema';
import { buildSchemaFromState, inflateFields } from './schema-state';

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

/** 走设计器真正的保存路径，返回各字段落库的 code 与新的发号水位线 */
function save(
  fields: FieldSchema[],
  fieldCodeSeq = 0,
): { codes: Record<string, string>; seq: number } {
  const schema = buildSchemaFromState({
    formSchema: { ...defaultFormSchema.formSchema, fieldCodeSeq },
    fields,
    selectedFieldId: null,
  });
  const codes: Record<string, string> = {};
  schema.fieldSchema.forEach((item) => {
    codes[item.id] = item.code;
  });
  return { codes, seq: Number(schema.formSchema.fieldCodeSeq) };
}

function codesOf(fields: FieldSchema[], fieldCodeSeq = 0): Record<string, string> {
  return save(fields, fieldCodeSeq).codes;
}

/** 已存过的三个字段：姓名 / 年龄 / 城市 */
function savedThreeFields(): PersistedFieldSchema[] {
  return [
    makePersisted({ id: 'a', code: 'field_1', label: '姓名', order: 1 }),
    makePersisted({ id: 'b', code: 'field_2', label: '年龄', order: 2 }),
    makePersisted({ id: 'c', code: 'field_3', label: '城市', order: 3 }),
  ];
}

describe('字段 code 稳定性', () => {
  it('加载再保存不改变任何字段的 code', () => {
    expect(codesOf(inflateFields(savedThreeFields()))).toEqual({
      a: 'field_1',
      b: 'field_2',
      c: 'field_3',
    });
  });

  it('删掉中间字段后，其余字段的 code 不跟着前移', () => {
    const fields = inflateFields(savedThreeFields()).filter((f) => f.id !== 'b');

    // 城市必须还是 field_3，否则会读到年龄的历史数据
    expect(codesOf(fields)).toEqual({ a: 'field_1', c: 'field_3' });
  });

  it('在最前面插入新字段不影响已有字段', () => {
    const fields = inflateFields(savedThreeFields());
    fields.unshift(makeField({ id: 'z', label: '新字段' }));

    expect(codesOf(fields)).toEqual({
      z: 'field_4',
      a: 'field_1',
      b: 'field_2',
      c: 'field_3',
    });
  });

  it('调整字段顺序不改变 code', () => {
    const fields = inflateFields(savedThreeFields()).reverse();

    expect(codesOf(fields)).toEqual({ a: 'field_1', b: 'field_2', c: 'field_3' });
  });

  it('新字段不会捡起已删除字段的号', () => {
    // 删掉 field_3 再新增：水位线记着已发到 3，新字段应拿 field_4
    const fields = inflateFields(savedThreeFields()).filter((f) => f.id !== 'c');
    fields.push(makeField({ id: 'z', label: '新字段' }));

    expect(codesOf(fields, 3).z).toBe('field_4');
  });

  it('水位线随保存推进并存回表单配置', () => {
    const kept = inflateFields(savedThreeFields());
    expect(save(kept).seq).toBe(3);

    kept.push(makeField({ id: 'z' }));
    const after = save(kept, 3);
    expect(after.codes.z).toBe('field_4');
    expect(after.seq).toBe(4);
  });

  it('多个新字段各自发号且互不重复', () => {
    const fields = inflateFields(savedThreeFields());
    fields.push(makeField({ id: 'y' }), makeField({ id: 'z' }));

    const codes = codesOf(fields);
    expect(codes.y).toBe('field_4');
    expect(codes.z).toBe('field_5');
  });

  it('子表列与根字段共用一套号，互不冲突', () => {
    const fields = inflateFields([
      makePersisted({ id: 'root', code: 'field_1', label: '标题', order: 1 }),
      makePersisted({ id: 'sf', code: 'field_2', type: 'subform', label: '明细', order: 2 }),
      makePersisted({ id: 'col', code: 'field_3', parentId: 'sf', label: '金额', order: 3 }),
    ]);
    const subform = fields.find((f) => f.id === 'sf');
    subform?.children.push(makeField({ id: 'newCol', label: '备注' }));

    const codes = codesOf(fields);
    expect(codes).toEqual({
      root: 'field_1',
      sf: 'field_2',
      col: 'field_3',
      newCol: 'field_4',
    });
  });

  it('全新表单从 field_1 开始发号', () => {
    const fields = [makeField({ id: 'a' }), makeField({ id: 'b' })];

    expect(codesOf(fields)).toEqual({ a: 'field_1', b: 'field_2' });
  });

  it('同一份状态重复保存得到一致的 code', () => {
    const fields = inflateFields(savedThreeFields());
    fields.push(makeField({ id: 'z' }));

    expect(codesOf(fields)).toEqual(codesOf(fields));
  });
});
