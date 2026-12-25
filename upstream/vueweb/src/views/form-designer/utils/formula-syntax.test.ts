import assert from 'node:assert/strict';
import { test } from 'vitest';
import type { FieldSchema } from '../types/schema';
import {
  applyDefaultFormulasToRuntimeModel,
  listDefaultFormulaInputIssues,
} from './default-value-formula-runtime';
import {
  formulaPlaceholderError,
  buildDefaultValueFormulaCatalog,
} from './default-value-formula-catalog';
import {
  formulaFunctionError,
  formulaSyntaxError,
  listIncompleteDefaultFormulaFields,
} from './formula-syntax';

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

test('unknown functions and wrong arguments are caught when the formula is set', () => {
  for (const ok of [
    'EDATE([开始日],[有效期（月）])',
    'IF([类型]="甲（乙），丙",EDATE([开始日],12*[年数]),"")',
    'CONCAT("推算(1)",[开始日])',
    'DATEDIF([开始日],[结束日],[单位])',
    '([金额（元）]+1)*2',
    '',
  ])
    assert.equal(formulaFunctionError(ok), '', ok);
  for (const [bad, hint] of [
    ['ADDMONTHS([开始日],1)', 'ADDMONTHS'],
    ['推算([开始日],1)', '推算'],
    ['DATEDIFF([结束日],[开始日])', 'DATEDIF('],
    ['EDATE([开始日])', '2 项'],
    ['EDATE([开始日],)', '2 项'],
    ['EDATE（[开始日],1）', '英文括号'],
    ['EDATE([开始日]，1)', '2 项'],
    ['SUM([甲]，[乙])', '中文逗号'],
    ['EDATE ([开始日],1)', '空格'],
    ['DATEDIF([开始日],[结束日],"W")', '单位'],
  ] as const)
    assert.ok(formulaFunctionError(bad).includes(hint), `${bad} ${formulaFunctionError(bad)}`);
});

test('every built-in formula template and function passes the check, placeholders must be replaced', () => {
  const items = buildDefaultValueFormulaCatalog();
  const templates = items.filter((item) => item.group === '日期推算');
  assert.ok(templates.length >= 10);
  for (const item of templates) {
    assert.equal(formulaFunctionError(item.insertSnippet), '', item.name);
    assert.equal(formulaSyntaxError(item.insertSnippet), '', item.name);
    assert.notEqual(formulaPlaceholderError(item.insertSnippet, []), '', item.name);
  }
  assert.equal(formulaPlaceholderError('EDATE([日期],[月数])', ['日期', '月数']), '');
  for (const item of templates)
    assert.equal(items.filter((other) => other.name === item.name).length, 1, item.name);
  for (const item of items)
    assert.doesNotMatch(formulaFunctionError(item.insertSnippet), /不认识/, item.name);
});

test('wrong date or month count is reported and the result stays blank', () => {
  const text = (id: string, label: string, formula = '') =>
    field({
      id,
      label,
      type: 'input_text',
      specialSettings: formula ? { defaultMode: 'formula', defaultFormulaText: formula } : {},
    });
  const fields = [
    text('start', '开始日'),
    text('months', '月数'),
    text('due', '到期日', 'EDATE([开始日],[月数])'),
  ];
  const run = (model: Record<string, unknown>) => {
    applyDefaultFormulasToRuntimeModel(fields, model, { recalculate: true });
    return [model.due, listDefaultFormulaInputIssues(fields, model).length];
  };
  assert.deepEqual(run({ start: '2024-01-31', months: 1 }), ['2024-02-29', 0]);
  assert.deepEqual(run({ start: '', months: 1, due: '2020-01-01' }), ['', 0]);
  assert.deepEqual(run({ start: '乱写', months: 1, due: '2020-01-01' }), ['', 1]);
  assert.deepEqual(run({ start: '2024-01-31', months: '很多', due: '2020-01-01' }), ['', 1]);
});
