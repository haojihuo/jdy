import { describe, expect, it } from 'vitest';
import type { PersistedFieldSchema } from '@/views/form-designer/types/schema';
import { cubeModelToRuntimeModel, runtimeModelToCubeModel } from './form-runtime-adapter';

const fieldSchema: PersistedFieldSchema[] = [
  {
    id: 'field_product_name',
    code: 'product_name',
    type: 'input_text',
    label: '产品名称',
    parentId: null,
  },
  {
    id: 'field_tabs_1',
    code: '',
    type: 'tabs',
    label: '标签',
    parentId: null,
    specialSettings: { tabs: [{ id: 'tab_a', label: 'A' }] },
  },
  {
    id: 'field_tab_note',
    code: 'tab_note',
    type: 'textarea',
    label: '备注',
    parentId: 'field_tabs_1',
    tabId: 'tab_a',
  },
  {
    id: 'field_subform_1',
    code: 'order_items',
    type: 'subform',
    label: '明细',
    parentId: null,
  },
  {
    id: 'field_qty',
    code: 'qty',
    type: 'number',
    label: '数量',
    parentId: 'field_subform_1',
  },
];

describe('system-manage-form-runtime-adapter', () => {
  it('roundtrips scalar, tabs leaf, and subform keys without changing values', () => {
    const cubeModel = {
      product_name: 'Widget',
      tab_note: 'note text',
      order_items: [{ qty: 2 }, { qty: 5 }],
    };

    const runtimeModel = cubeModelToRuntimeModel(cubeModel, fieldSchema);
    expect(runtimeModel).toEqual({
      field_product_name: 'Widget',
      field_tab_note: 'note text',
      field_subform_1: [{ field_qty: 2 }, { field_qty: 5 }],
    });

    const back = runtimeModelToCubeModel(runtimeModel, fieldSchema);
    expect(back).toEqual(cubeModel);
  });

  it('maps id-only fields when code is absent', () => {
    const schema: PersistedFieldSchema[] = [
      {
        id: 'field_xxx',
        code: '',
        type: 'input_text',
        label: '无 code',
        parentId: null,
      },
    ];
    const cubeModel = { field_xxx: 'hello' };
    const runtimeModel = cubeModelToRuntimeModel(cubeModel, schema);
    expect(runtimeModel).toEqual({ field_xxx: 'hello' });
    expect(runtimeModelToCubeModel(runtimeModel, schema)).toEqual(cubeModel);
  });
});
