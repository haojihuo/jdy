import assert from 'node:assert/strict';
import { test } from 'node:test';
import { type Cell, type MergeRegion, makeCell } from '../types';
import { expandLooseSubformRows } from './preview-loose-subform-expand';
import { buildMergeMap } from './preview-page-geometry';

test('散落子表扩行：每条明细复制横向合并，样式居中一致', () => {
  const rows = 5;
  const cols = 6;
  const cells: Cell[][] = Array.from({ length: rows }, () =>
    Array.from({ length: cols }, () => makeCell()),
  );
  // 第 2 行：左侧标签 + 内容字段横向合并到右缘
  cells[2]![1]!.value = '我是测试';
  cells[2]![1]!.style = { align: 'center', writingMode: 'vertical-rl' };
  cells[2]![2]!.binding = {
    type: 'field',
    fieldCode: 'content',
    fieldLabel: '内容',
    fieldType: 'input',
    subformFieldId: 'sf_remarks',
  };
  cells[2]![2]!.style = { align: 'center' };
  cells[2]![2]!.merge = { rows: 1, cols: 3 };
  cells[2]![3]!.merge = { parent: '2:2' };
  cells[2]![4]!.merge = { parent: '2:2' };

  const merges: MergeRegion[] = [
    { r1: 2, c1: 1, r2: 2, c2: 1 },
    { r1: 2, c1: 2, r2: 2, c2: 4 },
  ];
  const rowHeights = Array.from({ length: rows }, () => 24);
  const colWidths = Array.from({ length: cols }, () => 80);

  const records = Array.from({ length: 4 }, (_, i) => ({
    content: `【演示】内容-${i + 1}`,
  }));

  const result = expandLooseSubformRows(
    cells,
    rowHeights,
    colWidths,
    merges,
    { subform_values: { sf_remarks: records } },
    {
      fields: [{ id: 'sf_remarks', code: 'sf_remarks', type: 'subform' }],
      fieldKeyAliases: new Map(),
      emptySfText: () => '（空）',
      formatSubformCellValue: (_code, val) => ({ text: String(val ?? '') }),
    },
  );

  assert.equal(result.cells.length, rows + 3); // 1 样板行 → 4 明细行
  const map = buildMergeMap(result.merges, result.cells.length, cols - 1, result.cells);

  for (let i = 0; i < 4; i += 1) {
    const r = 2 + i;
    const cell = result.cells[r]![2]!;
    assert.equal(cell.value, `【演示】内容-${i + 1}`);
    assert.equal(cell.style.align, 'center');
    assert.equal(cell.style.wrap, true, '散落子表真实数据默认换行');
    const view = map.anchors.get(`${r}:2`);
    assert.ok(view, `row ${r} should keep horizontal merge anchor`);
    assert.equal(view!.c1, 2);
    assert.equal(view!.c2, 4);
    assert.equal(map.children.has(`${r}:3`), true);
    assert.equal(map.children.has(`${r}:4`), true);
  }

  // 左侧标签被拉高覆盖全部明细行
  const side = result.merges.find((m) => m.c1 === 1 && m.c2 === 1 && m.r1 === 2);
  assert.ok(side);
  assert.equal(side!.r2, 5);
});

test('散落子表扩行：保留模板显式关闭换行的设置', () => {
  const cell = makeCell();
  cell.binding = {
    type: 'field',
    fieldCode: 'content',
    fieldLabel: '内容',
    subformFieldId: 'sf_items',
  };
  cell.style.wrap = false;

  const result = expandLooseSubformRows(
    [[cell]],
    [28],
    [120],
    [],
    { subform_values: { sf_items: [{ content: '仍保持单行' }] } },
    {
      fields: [{ id: 'sf_items', code: 'sf_items', type: 'subform' }],
      fieldKeyAliases: new Map(),
      emptySfText: () => '（空）',
      formatSubformCellValue: (_code, val) => ({ text: String(val ?? '') }),
    },
  );

  assert.equal(result.cells[0]![0]!.value, '仍保持单行');
  assert.equal(result.cells[0]![0]!.style.wrap, false);
});

test('标签页字段不按子表展开，保留主表绑定', () => {
  const cells: Cell[][] = [[makeCell(), makeCell()]];
  cells[0]![1]!.binding = {
    type: 'field',
    fieldCode: 'tab_text',
    fieldLabel: '页一文本',
    fieldType: 'input_text',
    subformFieldId: 'tabs_1',
  };
  const result = expandLooseSubformRows(
    cells,
    [28],
    [80, 80],
    [],
    { subform_values: { detail: [{ content: '明细' }] } },
    {
      fields: [
        { id: 'tabs_1', code: 'tabs_1', type: 'tabs' },
        { id: 'detail', code: 'detail', type: 'subform' },
      ],
      fieldKeyAliases: new Map(),
      emptySfText: () => '本单据无明细行',
      formatSubformCellValue: (_code, val) => ({ text: String(val ?? '') }),
    },
  );
  assert.equal(result.cells.length, 1);
  assert.equal(result.cells[0]![1]!.value, '');
  assert.equal(result.cells[0]![1]!.binding?.type, 'field');
  if (result.cells[0]![1]!.binding?.type === 'field') {
    assert.equal(result.cells[0]![1]!.binding.fieldCode, 'tab_text');
  }
});
