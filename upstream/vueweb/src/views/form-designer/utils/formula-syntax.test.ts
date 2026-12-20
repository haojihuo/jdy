import assert from 'node:assert/strict';
import { test } from 'vitest';
import type { FieldSchema } from '../types/schema';
import { applyDefaultFormulasToRuntimeModel } from './default-value-formula-runtime';
import { formulaSyntaxError, listIncompleteDefaultFormulaFields } from './formula-syntax';

function field(
  partial: Pick<FieldSchema, 'id' | 'label' | 'type' | 'specialSettings'>,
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
    children: [],
    ...partial,
  };
}

test('accepts a complete formula and an empty argument list', () => {
  assert.equal(formulaSyntaxError(''), '');
  assert.equal(formulaSyntaxError('SUM()'), '');
  assert.equal(formulaSyntaxError('[基本工资]+[补贴]-[扣款]'), '');
  assert.equal(formulaSyntaxError('SUM([基本工资], [补贴])'), '');
  assert.equal(formulaSyntaxError('IF([数量]>1,"a(b)","c")'), '');
});

test('rejects an unclosed parenthesis, bracket, or quote', () => {
  assert.match(formulaSyntaxError('SUM('), /括号未闭合/);
  assert.match(formulaSyntaxError('SUM([基本工资]'), /括号未闭合/);
  assert.match(formulaSyntaxError('[基本工资'), /中括号未闭合/);
  assert.match(formulaSyntaxError('SUM([基本工资]))'), /多余的右括号/);
  assert.match(formulaSyntaxError('"未闭合'), /引号未闭合/);
});

test('unclosed SUM is not stored as zero, while SUM() still is', () => {
  const wage = field({
    id: 'wage',
    label: '基本工资',
    type: 'number',
    specialSettings: { defaultMode: 'custom', defaultValue: 99 },
  });
  const broken = field({
    id: 'pay',
    label: '实发',
    type: 'number',
    specialSettings: { defaultMode: 'formula', defaultFormulaText: 'SUM(' },
  });
  const model: Record<string, unknown> = { wage: 99, pay: 0 };

  applyDefaultFormulasToRuntimeModel([wage, broken], model, { recalculate: true });

  assert.equal(model.pay, '');
  assert.deepEqual(
    listIncompleteDefaultFormulaFields([wage, broken]).map((item) => item.label),
    ['实发'],
  );

  const emptySum = field({
    id: 'empty_sum',
    label: '空合计',
    type: 'number',
    specialSettings: { defaultMode: 'formula', defaultFormulaText: 'SUM()' },
  });
  const summed = field({
    id: 'summed',
    label: '工资合计',
    type: 'number',
    specialSettings: { defaultMode: 'formula', defaultFormulaText: 'SUM([基本工资])' },
  });
  const next: Record<string, unknown> = { wage: 99 };

  applyDefaultFormulasToRuntimeModel([wage, emptySum, summed], next, { recalculate: true });

  assert.equal(next.empty_sum, 0);
  assert.equal(next.summed, 99);
});
