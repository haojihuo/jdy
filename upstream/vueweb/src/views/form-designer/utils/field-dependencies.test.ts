import assert from 'node:assert/strict';
import { test } from 'node:test';
import { computeFormulaUpdatesForFlatModel } from '@/features/formula-editor/runtime/apply-formulas-model';
import { formatBracketFormulaRef } from '@/features/formula-editor/utils/formula-atoms';
import { buildFormulaHighlightHtml } from '@/features/formula-editor/utils/formula-utils';
import type { FieldSchema } from '../types/schema';
import {
  buildFieldDependencyGraph,
  findFieldReferrers,
  formulaCycleMessage,
  formulaReferenceMessage,
  orderFieldDependencies,
} from './field-dependencies';
import { applyDefaultFormulasToRuntimeModel } from './default-value-formula-runtime';

function field(id: string, formula = '', children: FieldSchema[] = []): FieldSchema {
  return {
    id,
    label: id,
    type: children.length ? 'subform' : 'number',
    children,
    specialSettings: formula ? { defaultMode: 'formula', defaultFormulaText: formula } : {},
  } as FieldSchema;
}

test('detect direct, indirect and self cycles, including proposed formulas', () => {
  assert.match(formulaCycleMessage([field('A', '[B]'), field('B', '[A]')]), /A → B → A/);
  assert.match(
    formulaCycleMessage([field('A', '[B]'), field('B', '[C]'), field('C', '[A]')]),
    /A → B → C → A/,
  );
  assert.match(formulaCycleMessage([field('A', '[A]')]), /A → A/);
  assert.ok(formulaCycleMessage([field('A', '[B]'), field('B')], { id: 'B', text: '[A]' }));
});

test('resolve subform scopes and historical qualified names without confusing duplicate labels', () => {
  const fields = [field('A'), field('S', '', [field('A', '[S.B]'), field('B', '[S-A]')])];
  fields[1]!.children[0]!.id = 'rowA';
  assert.ok(formulaCycleMessage(fields));
  assert.deepEqual(buildFieldDependencyGraph(fields).get('B'), ['rowA']);
  const scoped = [
    field('S', '', [field('sa', '[S-B]'), field('sb')]),
    field('T', '', [field('ta'), field('tb', '[T-A]')]),
  ];
  for (const subform of scoped) {
    subform.children[0]!.label = 'A';
    subform.children[1]!.label = 'B';
  }
  assert.equal(formulaCycleMessage(scoped), '');
  assert.deepEqual(buildFieldDependencyGraph(scoped).get('sa'), ['sb']);
  assert.deepEqual(buildFieldDependencyGraph(scoped).get('tb'), ['ta']);
});

test('deletion finds formulas, relations, linkage filters and descendants, excluding deleted consumers', () => {
  const a = field('A');
  const b = field('B', '[S-A]');
  const c = field('C');
  c.relationConfig = { enabled: true, sourceFieldId: 'A', sourceFieldKey: 'A', value: '1' };
  const d = field('D');
  d.specialSettings.defaultLinkage = { filters: [{ valueType: 'form_field', targetFieldId: 'A' }] };
  const fields = [field('S', '', [a, field('inner', '[S-A]')]), b, c, d];
  assert.deepEqual(
    findFieldReferrers(fields, 'S').map((f) => f.id),
    ['B', 'C', 'D'],
  );
  assert.match(formulaReferenceMessage([b]), /S-A/);
});

test('legacy formulaText is checked and normal dependency order ignores canvas order', () => {
  const a = field('A');
  a.specialSettings.formulaText = '{B}';
  assert.ok(formulaCycleMessage([a, field('B', '[A]')]));
  assert.deepEqual(
    orderFieldDependencies(
      buildFieldDependencyGraph([field('C', '[B]'), field('B', '[A]'), field('A')]),
    ).ordered,
    ['A', 'B', 'C'],
  );
});

test('runtime keeps user values for cyclic fields and downstream fields, while healthy chains compute', () => {
  const fields = [
    field('A', '[B]+1'),
    field('B', '[A]+1'),
    field('C', '[A]+1'),
    field('Z', '[Y]+1'),
    field('Y', '[X]+1'),
    field('X'),
  ];
  const model = { A: 10, B: 20, C: 30, X: 2, Y: 0, Z: 0 };
  applyDefaultFormulasToRuntimeModel(fields, model, { recalculate: true });
  assert.deepEqual(model, { A: 10, B: 20, C: 30, X: 2, Y: 3, Z: 4 });
});

test('subform runtime skips cycles and computes reverse-order chains per row', () => {
  const fields = [
    field('S', '', [
      field('A', '[S-B]+1'),
      field('B', '[S-A]+1'),
      field('Z', '[S-Y]+1'),
      field('Y', '[S-X]+1'),
      field('X'),
    ]),
  ];
  const model = { S: [{ A: 10, B: 20, X: 2, Y: 0, Z: 0 }] };
  applyDefaultFormulasToRuntimeModel(fields, model, { recalculate: true });
  assert.deepEqual(model.S, [{ A: 10, B: 20, X: 2, Y: 3, Z: 4 }]);
});

test('legacy live calculation also skips cyclic formulas', () => {
  const fields = [
    { key: 'a', label: 'A', type: 'number', specialSettings: { formulaText: '{B}+1' } },
    { key: 'b', label: 'B', type: 'number', specialSettings: { formulaText: '{A}+1' } },
  ];
  assert.deepEqual(computeFormulaUpdatesForFlatModel({ a: 10, b: 20 }, fields), {});
});

test('runtime blocks cycles between root and subform fields', () => {
  const fields = [field('A', 'SUM([S-B])'), field('S', '', [field('B', '[A]+1')])];
  const model = { A: 10, S: [{ B: 20 }] };
  assert.ok(formulaCycleMessage(fields));
  applyDefaultFormulasToRuntimeModel(fields, model, { recalculate: true });
  assert.deepEqual(model, { A: 10, S: [{ B: 20 }] });
});

test('nested brackets in a field title survive validation and default formula evaluation', () => {
  const source = field('field_13');
  source.label = 'H24单价[含税]-0433';
  const ref = '[H24单价[含税]-0433]';
  const fields = [field('pure', ref), field('sum', `${ref}+1`), source];
  const model = { field_13: 3, pure: 0, sum: 0 };
  assert.equal(formulaReferenceMessage(fields), '');
  assert.deepEqual(buildFieldDependencyGraph(fields).get('sum'), ['field_13']);
  assert.ok(formulaCycleMessage(fields, { id: source.id, text: '[sum]' }));
  assert.match(buildFormulaHighlightHtml(`${ref}+1`, []), />\[H24单价\[含税\]-0433\]<\/span>\+1$/);
  applyDefaultFormulasToRuntimeModel(fields, model, { recalculate: true });
  assert.deepEqual(model, { field_13: 3, pure: 3, sum: 4 });
});

test('quoted brackets stay literal through validation, highlighting and evaluation', () => {
  const literal = 'CONCAT("[","客户","]")';
  const result = field('result', literal);
  result.type = 'input';
  const model = { result: '' };
  assert.equal(formulaReferenceMessage([result]), '');
  assert.deepEqual(buildFieldDependencyGraph([result]).get('result'), []);
  assert.doesNotMatch(buildFormulaHighlightHtml(literal, ['CONCAT']), /formula-token--field/);
  applyDefaultFormulasToRuntimeModel([result], model, { recalculate: true });
  assert.equal(model.result, '[客户]');
});

test('subform aggregates resolve a column title containing brackets and argument delimiters', () => {
  const column = field('price');
  column.label = '单价[含税,(元)]';
  const fields = [field('total', 'SUM([明细-单价[含税,(元)]])'), field('明细', '', [column])];
  const model = { total: 0, 明细: [{ price: 3 }, { price: 5 }] };
  assert.equal(formulaReferenceMessage(fields), '');
  applyDefaultFormulasToRuntimeModel(fields, model, { recalculate: true });
  assert.equal(model.total, 8);
});

test('subform SUMIF adds only positive row amounts and leaves empty rows out of the sum', () => {
  const amount = field('field_amount');
  amount.label = '金额';
  const detail = field('field_subform', '', [amount]);
  detail.label = '采购明细';
  const positive = field('field_positive', 'SUMIF([采购明细-金额],">0",[采购明细-金额])');
  const sum = field('field_sum', 'SUM([采购明细-金额])');
  const model: Record<string, unknown> = {
    field_subform: [
      { field_amount: -2 },
      { field_amount: 0 },
      { field_amount: 8 },
      { field_amount: '' },
    ],
  };

  applyDefaultFormulasToRuntimeModel([detail, positive, sum], model);

  assert.equal(model.field_positive, 8);
  assert.equal(model.field_sum, 6);
});

test('a title that is only one bracket still inserts a reference the formula can resolve', () => {
  for (const label of ['[', ']']) {
    const source = field('src');
    source.label = label;
    const target = field('out', `${formatBracketFormulaRef(label)}+1`);
    const model = { src: 3, out: '' };
    assert.equal(formulaReferenceMessage([source, target]), '', label);
    applyDefaultFormulasToRuntimeModel([source, target], model, { recalculate: true });
    assert.equal(model.out, 4, label);
  }
});

test('default ROUND resolves decimal half values before writing the numeric result to the model', () => {
  const source = field('field_7');
  source.label = 'H24联动补贴-1745';
  const fields = [source, field('field_11', 'ROUND([H24联动补贴-1745],2)')];
  const model = { field_7: 0, field_11: 0 };
  const cases = [
    [1.005, 1.01],
    [1.015, 1.02],
    [2.675, 2.68],
    [1.0051, 1.01],
    [1.0049999999999997, 1],
    [-1.234, -1.23],
    [-1.125, -1.12],
    [0, 0],
  ];
  for (const [input, expected] of cases) {
    model.field_7 = input;
    applyDefaultFormulasToRuntimeModel(fields, model, { recalculate: true });
    assert.equal(model.field_11, expected, String(input));
  }
});
