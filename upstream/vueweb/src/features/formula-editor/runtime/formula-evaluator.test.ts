import { describe, expect, it } from 'vitest';
import { buildLabelToModelKeyMap, evaluateFormula } from './formula-evaluator';
import { isFormulaField } from './formula-field';
import type { RuntimeFormulaField } from './types';
const nameFieldKey = 'field_name';
const qtyFieldKey = 'field_qty';
const amountFieldKey = 'field_amount';
const codeFieldKey = 'field_code';

const lenFieldKey = 'field_len';
const tagFieldKey = 'field_tag';

const fields: RuntimeFormulaField[] = [
  { key: nameFieldKey, label: '商品名称', type: 'input_text' },
  { key: qtyFieldKey, label: '数量', type: 'number' },
  { key: amountFieldKey, label: '金额', type: 'number' },
  { key: codeFieldKey, label: '编号', type: 'input_text' },
  { key: lenFieldKey, label: '名称长度', type: 'number' },
  { key: tagFieldKey, label: '标签', type: 'input_text' },
];

function labelMap(excludeKey?: string) {
  return buildLabelToModelKeyMap(fields, excludeKey ? { excludeKey } : undefined);
}

describe('evaluateFormula MVP functions', () => {
  it('keeps arithmetic formula support', () => {
    const model = {
      [qtyFieldKey]: 10,
      [amountFieldKey]: 5,
    };
    const res = evaluateFormula('{数量} * {金额}', model, labelMap());
    expect(res).toEqual({ ok: true, value: 50 });
  });

  it('evaluates LEN({名称}) as string length', () => {
    const model = {
      [nameFieldKey]: '1111111',
    };
    const res = evaluateFormula('LEN({商品名称})', model, labelMap(lenFieldKey));
    expect(res).toEqual({ ok: true, value: 7 });
  });

  it('evaluates LEN({商品名称}) for long product name input', () => {
    const model = {
      [nameFieldKey]: '1111333444',
    };
    const res = evaluateFormula('LEN({商品名称})', model, labelMap(lenFieldKey));
    expect(res).toEqual({ ok: true, value: 10 });
  });

  it('evaluates CONCAT({姓名},"-",{编号})', () => {
    const model = {
      field_name_person: '张三',
      [codeFieldKey]: '001',
    };
    const concatFields: RuntimeFormulaField[] = [
      { key: 'field_name_person', label: '姓名', type: 'input_text' },
      { key: codeFieldKey, label: '编号', type: 'input_text' },
    ];
    const res = evaluateFormula(
      'CONCAT({姓名},"-",{编号})',
      model,
      buildLabelToModelKeyMap(concatFields),
    );
    expect(res).toEqual({ ok: true, value: '张三-001' });
  });

  it('evaluates ROUND({金额},2)', () => {
    const model = {
      [amountFieldKey]: 1234.5678,
    };
    const res = evaluateFormula('ROUND({金额},2)', model, labelMap('field_round'));
    expect(res).toEqual({ ok: true, value: 1234.57 });
  });

  it('evaluates IF({数量}>10,"大","小")', () => {
    const model = {
      [qtyFieldKey]: 15,
    };
    const res = evaluateFormula('IF({数量}>10,"大","小")', model, labelMap(tagFieldKey));
    expect(res).toEqual({ ok: true, value: '大' });
  });

  it('returns null when a dependency field is empty', () => {
    const model = {
      [nameFieldKey]: '',
    };
    const res = evaluateFormula('LEN({商品名称})', model, labelMap(lenFieldKey));
    expect(res).toEqual({ ok: true, value: null });
  });
});

describe('evaluateFormula chained formulas', () => {
  const chainFields: RuntimeFormulaField[] = [
    { key: 'a', label: 'A', type: 'number' },
    { key: 'b', label: 'B', type: 'number', specialSettings: { formulaText: '{A}+1' } },
    { key: 'c', label: 'C', type: 'number', specialSettings: { formulaText: '{B}+1' } },
  ];

  it('supports chained numeric formulas via repeated evaluation', async () => {
    const { computeFormulaUpdatesForFlatModel } = await import('./apply-formulas-model');
    const model = { a: 1 };
    const patch = computeFormulaUpdatesForFlatModel(model, chainFields);
    expect(patch).toEqual({ b: 2, c: 3 });
  });
});

describe('formulaText vs defaultFormulaText', () => {
  const productNameKey = 'field_product_name';
  const lenKey = 'field_name_len';

  it('isFormulaField only recognizes formulaText', () => {
    expect(isFormulaField({ formulaText: 'LEN({商品名称})' })).toBe(true);
    expect(isFormulaField({ defaultFormulaText: 'LEN([商品名称])' })).toBe(false);
    expect(
      isFormulaField({
        formulaText: 'LEN({商品名称})',
        defaultFormulaText: 'LEN([商品名称])',
      }),
    ).toBe(true);
  });

  it('computeFormulaUpdatesForFlatModel uses formulaText for live recalc', async () => {
    const { computeFormulaUpdatesForFlatModel } = await import('./apply-formulas-model');
    const runtimeFields: RuntimeFormulaField[] = [
      { key: productNameKey, label: '商品名称', type: 'input_text' },
      {
        key: lenKey,
        label: '名称长度',
        type: 'number',
        specialSettings: {
          formulaText: 'LEN({商品名称})',
          defaultFormulaText: 'LEN([商品名称])',
        },
      },
    ];
    const patch = computeFormulaUpdatesForFlatModel(
      { [productNameKey]: '1111333444' },
      runtimeFields,
    );
    expect(patch).toEqual({ [lenKey]: 10 });
  });

  it('computeFormulaUpdatesForFlatModel ignores defaultFormulaText-only fields', async () => {
    const { computeFormulaUpdatesForFlatModel } = await import('./apply-formulas-model');
    const runtimeFields: RuntimeFormulaField[] = [
      { key: productNameKey, label: '商品名称', type: 'input_text' },
      {
        key: lenKey,
        label: '名称长度',
        type: 'number',
        specialSettings: {
          defaultMode: 'formula',
          defaultFormulaText: 'LEN([商品名称])',
        },
      },
    ];
    const patch = computeFormulaUpdatesForFlatModel(
      { [productNameKey]: '1111333444' },
      runtimeFields,
    );
    expect(patch).toEqual({});
  });
});
