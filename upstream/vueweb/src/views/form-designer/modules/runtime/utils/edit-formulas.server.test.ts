// jdy2-g6: 编辑已有数据时的公式重算（电脑端），场景与手机端 edit-formulas.test.mjs 对齐。
// 跑法：npx tsx --test src/views/form-designer/modules/runtime/utils/edit-formulas.server.test.ts
import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { FieldSchema } from '../../../types/schema';
import { applyDefaultFormulasToSubformRows } from '../../../utils/default-value-formula-runtime';
import { isNewSubformRow, markNewSubformRow } from '../../../utils/subform-row-identity';
import { createEditFormulas } from './edit-formulas';
import { mergeSubformRowValues, updateSubformRowValue } from './subform';

type Fx = (text: string) => Partial<FieldSchema>;
// eslint-disable-next-line max-params -- 测试夹具
const field = (id: string, label: string, type: string, extra: Partial<FieldSchema> = {}) =>
  ({
    id,
    label,
    type,
    visible: true,
    readonly: false,
    specialSettings: {},
    children: [],
    ...extra,
  }) as FieldSchema;
const live: Fx = (text) => ({ specialSettings: { precision: 2, formulaText: text } as never });
const byDesigner: Fx = (text) => ({
  specialSettings: {
    precision: 2,
    defaultMode: 'formula',
    defaultFormulaText: text,
    formulaText: '',
  } as never,
});
const STYLES: Record<string, Fx> = { 旧式: live, 设计器: byDesigner };

/** 明细（件数 × 单价 × 折扣 = 小计，含税 = 小计 × 1.13）→ 合计 → 总额（加运费）→ 半价 */
function order(fx: Fx, rootExtra: Partial<FieldSchema> = {}): FieldSchema[] {
  return [
    field('m', '备注', 'input_text'),
    field('s', '明细', 'subform', {
      children: [
        field('q', '件数', 'number'),
        field('p', '单价', 'number'),
        field('d', '折扣', 'number'),
        field('a', '小计', 'number', byDesigner('ROUND([件数]*[单价]*[折扣],2)')),
        field('b', '含税', 'number', byDesigner('ROUND([小计]*1.13,2)')),
      ],
    }),
    field('sum', '合计', 'number', { ...fx('SUM([小计])'), ...rootExtra }),
    field('f', '运费', 'number'),
    field('all', '总额', 'number', fx('[合计]+[运费]')),
    field('h', '半价', 'number', fx('ROUND([总额]/2,2)')),
  ];
}

const savedRow = () => ({ q: 2, p: 10, d: 1, a: 20, b: 22.6 });
const savedRecord = () => ({ m: '', s: [savedRow()], sum: 20, f: 5, all: 25, h: 12.5 });

function open(
  fields: FieldSchema[],
  model: Record<string, any>,
  payloadMode: 'edit' | 'approval' = 'edit',
) {
  const controller = createEditFormulas(fields, () => model, { payloadMode });
  controller.remember();
  controller.start();
  const step = () => {
    applyDefaultFormulasToSubformRows(fields, model, {
      recalculate: true,
      includeRow: isNewSubformRow,
    });
    controller.run();
  };
  return { step };
}

const pick = (model: Record<string, any>) => [
  model.s.map((row: any) => [row.a, row.b]),
  model.sum,
  model.all,
  model.h,
];

for (const [name, fx] of Object.entries(STYLES)) {
  test(`${name}: 打开不改，公式值不动（含和公式对不上的老数据）`, () => {
    const model = { ...savedRecord(), all: 888 };
    const { step } = open(order(fx), model);
    step();
    assert.deepEqual(pick(model), [[[20, 22.6]], 20, 888, 12.5]);
  });

  test(`${name}: 改件数，小计、含税、合计、总额、半价一起重算；改回原样回到库里的值`, () => {
    const model = savedRecord();
    const { step } = open(order(fx), model);
    model.s[0].q = 5;
    step();
    assert.deepEqual(pick(model), [[[50, 56.5]], 50, 55, 27.5]);
    model.s[0].q = 2;
    step();
    assert.deepEqual(pick(model), [[[20, 22.6]], 20, 25, 12.5]);
  });

  test(`${name}: 页面改格子会换掉整行对象，照样重算；改回原样回到库里的值`, () => {
    const model: Record<string, any> = {
      ...savedRecord(),
      s: [{ ...savedRow(), a: 19 }, savedRow()],
    };
    const { step } = open(order(fx), model);
    model.s = updateSubformRowValue(model.s, 1, 'q', 5);
    step();
    assert.deepEqual(pick(model), [
      [
        [19, 22.6],
        [50, 56.5],
      ],
      69,
      74,
      37,
    ]);
    model.s = mergeSubformRowValues(model.s, 1, { q: 3, p: 1 });
    step();
    assert.deepEqual([model.s[0].a, model.s[1].a, model.sum], [19, 3, 22]);
    model.s = mergeSubformRowValues(model.s, 1, { q: 2, p: 10 });
    step();
    assert.deepEqual(pick(model), [
      [
        [19, 22.6],
        [20, 22.6],
      ],
      20,
      25,
      12.5,
    ]);
    model.s = updateSubformRowValue(model.s, 0, 'q', 4);
    model.s.splice(1, 1);
    step();
    assert.deepEqual([model.s[0].a, model.sum], [40, 40]);
  });

  test(`${name}: 只改运费，只有总额和半价重算`, () => {
    const model = savedRecord();
    const { step } = open(order(fx), model);
    model.f = 9;
    step();
    assert.deepEqual(pick(model), [[[20, 22.6]], 20, 29, 14.5]);
  });

  test(`${name}: 加一行、删一行后合计按现有明细重算；加空行不影响`, () => {
    const model = savedRecord();
    const { step } = open(order(fx), model);
    model.s.push(markNewSubformRow({}));
    step();
    assert.equal(model.sum, 20);
    model.s[1].q = 1;
    model.s[1].p = 7;
    model.s[1].d = 1;
    step();
    assert.deepEqual([model.s[1].a, model.sum, model.all], [7, 27, 32]);
    model.s.splice(0, 1);
    step();
    assert.deepEqual([model.sum, model.all, model.h], [7, 12, 6]);
  });

  test(`${name}: 空草稿续填，填了数就算出来`, () => {
    const model: Record<string, any> = {
      m: '',
      s: [{ q: '', p: '', d: '', a: '', b: '' }],
      sum: '',
      f: '',
      all: '',
      h: '',
    };
    const { step } = open(order(fx), model);
    step();
    assert.deepEqual(pick(model), [[['', '']], '', '', '']);
    Object.assign(model.s[0], { q: 3, p: 9.99, d: 0.33 });
    model.f = 5;
    step();
    assert.deepEqual(pick(model), [[[9.89, 11.18]], 9.89, 14.89, 7.45]);
  });

  test(`${name}: 改第二行时第一行的旧小计不动，合计按各行现在的小计加总`, () => {
    const model = { ...savedRecord(), s: [{ ...savedRow(), a: 19 }, savedRow()] };
    const { step } = open(order(fx), model);
    model.s[1].q = 3;
    step();
    assert.deepEqual([model.s[0].a, model.s[1].a, model.sum], [19, 30, 49]);
  });
}

test('设计器设为只读的主表默认值公式：编辑时重算（服务端收），审批时算给他看', () => {
  for (const [mode, expected] of [
    ['edit', 50],
    ['approval', 50],
  ] as const) {
    const model = savedRecord();
    const { step } = open(order(byDesigner, { readonly: true }), model, mode);
    model.s[0].q = 5;
    step();
    assert.equal(model.sum, expected, mode);
  }
});

test('审批时公式用到了节点隐藏的字段（不在表单里），不重算', () => {
  const fields = order(byDesigner).filter((item) => item.id !== 'f');
  const model: Record<string, any> = savedRecord();
  Reflect.deleteProperty(model, 'f');
  const { step } = open(fields, model, 'approval');
  model.s[0].q = 5;
  step();
  assert.deepEqual([model.sum, model.all, model.h], [50, 25, 12.5]);
});

test('循环引用的公式不算', () => {
  const fields = [
    field('x', '甲', 'number', byDesigner('[乙]+1')),
    field('y', '乙', 'number', byDesigner('[甲]+1')),
    field('z', '丙', 'number'),
  ];
  const model: Record<string, any> = { x: 1, y: 2, z: 0 };
  const { step } = open(fields, model);
  model.z = 5;
  step();
  assert.deepEqual([model.x, model.y], [1, 2]);
});
