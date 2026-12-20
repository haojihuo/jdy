import { beforeEach, describe, expect, it } from 'vitest';
import type { FieldSchema } from '../types/schema';
import { useDesignerState } from './use-designer-state';

const { state, createFieldAfter, resetDesignerState, updateField } = useDesignerState();

function makeField(init: {
  id: string;
  type: string;
  label: string;
  children?: FieldSchema[];
}): FieldSchema {
  return {
    id: init.id,
    label: init.label,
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

describe('createFieldAfter', () => {
  beforeEach(() => {
    resetDesignerState();
  });

  it('inserts the new field as the next column inside the same subform', () => {
    state.fields = [
      makeField({ id: 'root_title', type: 'input_text', label: '标题' }),
      makeField({
        id: 'sf1',
        type: 'subform',
        label: '子表单',
        children: [
          makeField({ id: 'sf1_select', type: 'select_data', label: '商品信息' }),
          makeField({ id: 'sf1_name', type: 'input_text', label: '商品名称' }),
        ],
      }),
    ];

    const created = createFieldAfter('sf1_select', { type: 'number', label: '产品编码' });

    expect(created).not.toBeNull();
    expect(state.fields[1]?.children.map((item) => item.id)).toEqual([
      'sf1_select',
      created?.id,
      'sf1_name',
    ]);
    expect(created?.type).toBe('number');
    expect(created?.label).toBe('产品编码');
    expect(created?.span).toBe('1/4');
    expect(created?.subformWidth).toBe('standard');
    expect(created?.tabId).toBeNull();
  });

  it('inserts after the reference field at root level and inherits its tab', () => {
    const reference = makeField({ id: 'root_select', type: 'select_data', label: '商品信息' });
    reference.tabId = 'tab_1';
    state.fields = [reference, makeField({ id: 'root_remark', type: 'textarea', label: '备注' })];

    const created = createFieldAfter('root_select', { type: 'input_text', label: '产品编码' });

    expect(state.fields.map((item) => item.id)).toEqual([
      'root_select',
      created?.id,
      'root_remark',
    ]);
    expect(created?.tabId).toBe('tab_1');
    expect(created?.span).toBe('1/3');
  });

  it('returns null when the reference field does not exist', () => {
    state.fields = [makeField({ id: 'root_title', type: 'input_text', label: '标题' })];

    expect(createFieldAfter('missing', { type: 'input_text', label: '产品编码' })).toBeNull();
    expect(state.fields).toHaveLength(1);
  });
});

function amountColumn(id: string, formulaText: string): FieldSchema {
  const column = makeField({ id, type: 'number', label: '金额' });
  column.specialSettings = {
    defaultMode: 'formula',
    defaultFormulaText: formulaText,
    formulaText,
  };
  return column;
}

describe('renaming a copied subform retargets only its own formulas', () => {
  beforeEach(() => {
    resetDesignerState();
  });

  it('rewrites the copy and leaves the original and the main total alone', () => {
    const originalFormula = '[采购明细-数量]*[采购明细-单价]';
    const total = makeField({ id: 'field_total', type: 'number', label: '订单总额' });
    total.specialSettings = { defaultMode: 'formula', defaultFormulaText: 'SUM([采购明细-金额])' };
    state.fields = [
      makeField({
        id: 'sf_original',
        type: 'subform',
        label: '采购明细',
        children: [
          makeField({ id: 'orig_qty', type: 'number', label: '数量' }),
          makeField({ id: 'orig_price', type: 'number', label: '单价' }),
          amountColumn('orig_amount', originalFormula),
        ],
      }),
      makeField({
        id: 'sf_copy',
        type: 'subform',
        label: '采购明细',
        children: [
          makeField({ id: 'copy_qty', type: 'number', label: '数量' }),
          makeField({ id: 'copy_price', type: 'number', label: '单价' }),
          amountColumn('copy_amount', '[采购明细-数量]*[采购明细.单价]'),
        ],
      }),
      total,
    ];

    updateField('sf_copy', 'label', 'H24采购明细副本-0515');

    const originalAmount = state.fields[0]?.children[2];
    const copyAmount = state.fields[1]?.children[2];
    expect(originalAmount?.specialSettings.defaultFormulaText).toBe(originalFormula);
    expect(originalAmount?.specialSettings.formulaText).toBe(originalFormula);
    expect(copyAmount?.specialSettings.defaultFormulaText).toBe(
      '[H24采购明细副本-0515-数量]*[H24采购明细副本-0515.单价]',
    );
    expect(copyAmount?.specialSettings.formulaText).toBe(
      '[H24采购明细副本-0515-数量]*[H24采购明细副本-0515.单价]',
    );
    expect(total.specialSettings.defaultFormulaText).toBe('SUM([采购明细-金额])');
  });

  it('rewrites a renamed column only inside its subform', () => {
    const other = makeField({ id: 'field_note', type: 'number', label: '备注数量' });
    other.specialSettings = { defaultFormulaText: '[数量]+1' };
    state.fields = [
      makeField({
        id: 'sf_original',
        type: 'subform',
        label: '采购明细',
        children: [
          makeField({ id: 'orig_qty', type: 'number', label: '数量' }),
          amountColumn('orig_amount', '[采购明细-数量]*[数量]'),
        ],
      }),
      other,
    ];

    updateField('orig_qty', 'label', '件数');

    expect(state.fields[0]?.children[1]?.specialSettings.defaultFormulaText).toBe(
      '[采购明细-件数]*[件数]',
    );
    expect(other.specialSettings.defaultFormulaText).toBe('[数量]+1');
  });
});
