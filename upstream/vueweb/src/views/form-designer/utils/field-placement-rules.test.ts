import { describe, expect, it } from 'vitest';
import type { FieldSchema } from '../types/schema';
import {
  isSingletonFieldType,
  resolveDroppedField,
  resolveDroppedSingletonRejection,
  resolveSingletonFieldCopyLimitMessage,
  resolveSingletonFieldLimitMessage,
} from './field-placement-rules';

function makeField(init: { id: string; type: string; children?: FieldSchema[] }): FieldSchema {
  return {
    id: init.id,
    label: init.id,
    type: init.type,
    span: '1/3',
    spanCustomized: false,
    required: false,
    readonly: false,
    visible: true,
    description: '',
    subformWidth: 'standard',
    tabId: null,
    specialSettings: {},
    children: init.children ?? [],
  } as unknown as FieldSchema;
}

const SERIAL_MESSAGE = '每个表单最多只能添加一个流水号';

describe('isSingletonFieldType', () => {
  it('只有流水号是单例类型', () => {
    expect(isSingletonFieldType('serial_number')).toBe(true);
    expect(isSingletonFieldType('input_text')).toBe(false);
    expect(isSingletonFieldType('subform')).toBe(false);
  });
});

describe('resolveSingletonFieldLimitMessage', () => {
  it('表单里还没有流水号时允许新增', () => {
    const fields = [makeField({ id: 'f_text', type: 'input_text' })];
    expect(resolveSingletonFieldLimitMessage(fields, 'serial_number')).toBeNull();
  });

  it('表单里已有流水号时拒绝再新增', () => {
    const fields = [makeField({ id: 'f_serial', type: 'serial_number' })];
    expect(resolveSingletonFieldLimitMessage(fields, 'serial_number')).toBe(SERIAL_MESSAGE);
  });

  it('已有流水号藏在标签页里也能被统计到', () => {
    const fields = [
      makeField({
        id: 'f_tabs',
        type: 'tabs',
        children: [makeField({ id: 'f_serial', type: 'serial_number' })],
      }),
    ];
    expect(resolveSingletonFieldLimitMessage(fields, 'serial_number')).toBe(SERIAL_MESSAGE);
  });

  it('已落位的字段按 id 排除自身，不会把自己算成重复', () => {
    const fields = [makeField({ id: 'f_serial', type: 'serial_number' })];
    expect(resolveSingletonFieldLimitMessage(fields, 'serial_number', 'f_serial')).toBeNull();
  });

  it('移动过程中同一字段被短暂计入两处也不误判', () => {
    const moving = makeField({ id: 'f_serial', type: 'serial_number' });
    const fields = [moving, makeField({ id: 'f_tabs', type: 'tabs', children: [moving] })];
    expect(resolveSingletonFieldLimitMessage(fields, 'serial_number', 'f_serial')).toBeNull();
  });

  it('非单例类型不受限制', () => {
    const fields = [
      makeField({ id: 'f_text1', type: 'input_text' }),
      makeField({ id: 'f_text2', type: 'input_text' }),
    ];
    expect(resolveSingletonFieldLimitMessage(fields, 'input_text')).toBeNull();
  });
});

describe('resolveDroppedField', () => {
  it('按 newIndex 取刚落位的字段', () => {
    const fields = [
      makeField({ id: 'f_text', type: 'input_text' }),
      makeField({ id: 'f_serial', type: 'serial_number' }),
    ];
    expect(resolveDroppedField(fields, 1)?.id).toBe('f_serial');
  });

  it('newIndex 缺失或越界时退化为取末位', () => {
    const fields = [
      makeField({ id: 'f_text', type: 'input_text' }),
      makeField({ id: 'f_serial', type: 'serial_number' }),
    ];
    expect(resolveDroppedField(fields)?.id).toBe('f_serial');
    expect(resolveDroppedField(fields, 9)?.id).toBe('f_serial');
  });

  it('空列表返回 null', () => {
    expect(resolveDroppedField([], 0)).toBeNull();
  });
});

describe('resolveDroppedSingletonRejection', () => {
  it('落位的是第二个流水号时给出该撤回的字段与提示语', () => {
    const fields = [
      makeField({ id: 'f_serial', type: 'serial_number' }),
      makeField({ id: 'f_serial_dropped', type: 'serial_number' }),
    ];

    expect(resolveDroppedSingletonRejection(fields, 1)).toEqual({
      fieldId: 'f_serial_dropped',
      message: SERIAL_MESSAGE,
    });
  });

  it('已有流水号藏在标签页里也会拦下根画布的落位', () => {
    const fields = [
      makeField({
        id: 'f_tabs',
        type: 'tabs',
        children: [makeField({ id: 'f_serial', type: 'serial_number' })],
      }),
      makeField({ id: 'f_serial_dropped', type: 'serial_number' }),
    ];

    expect(resolveDroppedSingletonRejection(fields, 1)?.fieldId).toBe('f_serial_dropped');
  });

  it('落位的是表单里唯一一个流水号时放行', () => {
    const fields = [
      makeField({ id: 'f_text', type: 'input_text' }),
      makeField({ id: 'f_serial_dropped', type: 'serial_number' }),
    ];

    expect(resolveDroppedSingletonRejection(fields, 1)).toBeNull();
  });

  it('落位的是普通字段时放行', () => {
    const fields = [
      makeField({ id: 'f_serial', type: 'serial_number' }),
      makeField({ id: 'f_text', type: 'input_text' }),
    ];

    expect(resolveDroppedSingletonRejection(fields, 1)).toBeNull();
  });

  it('空列表不产生拦截', () => {
    expect(resolveDroppedSingletonRejection([], 0)).toBeNull();
  });
});

describe('resolveSingletonFieldCopyLimitMessage', () => {
  it('直接复制流水号被拒绝', () => {
    const serial = makeField({ id: 'f_serial', type: 'serial_number' });
    expect(resolveSingletonFieldCopyLimitMessage([serial], serial)).toBe(SERIAL_MESSAGE);
  });

  it('复制内含流水号的容器同样被拒绝', () => {
    const tabs = makeField({
      id: 'f_tabs',
      type: 'tabs',
      children: [makeField({ id: 'f_serial', type: 'serial_number' })],
    });
    expect(resolveSingletonFieldCopyLimitMessage([tabs], tabs)).toBe(SERIAL_MESSAGE);
  });

  it('复制不含流水号的容器正常放行', () => {
    const tabs = makeField({
      id: 'f_tabs',
      type: 'tabs',
      children: [makeField({ id: 'f_text', type: 'input_text' })],
    });
    const fields = [tabs, makeField({ id: 'f_serial', type: 'serial_number' })];
    expect(resolveSingletonFieldCopyLimitMessage(fields, tabs)).toBeNull();
  });

  it('复制普通字段不受限制', () => {
    const text = makeField({ id: 'f_text', type: 'input_text' });
    expect(resolveSingletonFieldCopyLimitMessage([text], text)).toBeNull();
  });
});
