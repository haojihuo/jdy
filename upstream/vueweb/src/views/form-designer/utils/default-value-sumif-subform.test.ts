import { describe, expect, it } from 'vitest';
import type { FieldSchema } from '../types/schema';
import { buildDefaultValueFormulaCatalog } from './default-value-formula-catalog';
import { applyDefaultFormulasToRuntimeModel } from './default-value-formula-runtime';

function field(
  partial: Partial<FieldSchema> & Pick<FieldSchema, 'id' | 'label' | 'type'>,
): FieldSchema {
  return {
    span: '1/3',
    spanCustomized: false,
    required: false,
    readonly: false,
    visible: true,
    description: '',
    subformWidth: 'standard',
    tabId: null,
    specialSettings: {},
    children: [],
    ...partial,
  };
}

function formulaField(id: string, label: string, formulaText: string): FieldSchema {
  return field({
    id,
    label,
    type: 'number',
    specialSettings: { defaultMode: 'formula', defaultFormulaText: formulaText },
  });
}

function amountSubform(): FieldSchema {
  return field({
    id: 'field_subform',
    label: '采购明细',
    type: 'subform',
    span: 'full',
    children: [field({ id: 'field_amount', label: '金额', type: 'number' })],
  });
}

describe('SUMIF over a subform column', () => {
  it('sums only the rows whose amount is greater than zero', () => {
    const model: Record<string, unknown> = {
      field_subform: [
        { field_amount: -2 },
        { field_amount: 0 },
        { field_amount: 8 },
        { field_amount: '' },
      ],
    };

    applyDefaultFormulasToRuntimeModel(
      [
        amountSubform(),
        formulaField('field_positive', '正数合计', 'SUMIF([采购明细-金额],">0",[采购明细-金额])'),
        formulaField('field_sum', '金额合计', 'SUM([采购明细-金额])'),
      ],
      model,
    );

    expect(model.field_positive).toBe(8);
    expect(model.field_sum).toBe(6);
  });

  it('returns zero when no row matches', () => {
    const model: Record<string, unknown> = {
      field_subform: [{ field_amount: -2 }, { field_amount: 0 }],
    };

    applyDefaultFormulasToRuntimeModel(
      [amountSubform(), formulaField('field_positive', '正数合计', 'SUMIF([金额], ">0", [金额])')],
      model,
    );

    expect(model.field_positive).toBe(0);
  });

  it('keeps a single main-form SUMIF on that one value', () => {
    const model: Record<string, unknown> = { field_amount: 8 };

    applyDefaultFormulasToRuntimeModel(
      [
        field({ id: 'field_amount', label: '金额', type: 'number' }),
        formulaField('field_hit', '命中', 'SUMIF([金额], ">0", [金额])'),
      ],
      model,
    );

    expect(model.field_hit).toBe(8);
  });

  it('describes subform SUMIF as a row by row sum', () => {
    const item = buildDefaultValueFormulaCatalog().find((entry) => entry.name === 'SUMIF');
    expect(item?.help).toContain('逐行');
  });
});
