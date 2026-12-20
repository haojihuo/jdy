import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { useSheetState as UseSheetState } from '../composables/use-sheet-state';
import { makeCell } from '../types';
import {
  cloneTemplateForHistory,
  expandTemplateFromHistory,
  hasUnresolvedHeavyDataTokens,
} from './history-image-stash';
import {
  colWidthAt,
  mainColumnSelectionRowBands,
  markSubformRegionGridLinesSkipped,
  xOfCell,
} from './sheet-cell-layout';
import {
  distributeSpanWidths,
  setMergedRowsVisualWidth,
  setSheetColWidthValue,
  setSingleRowColWidth,
  setSingleRowMergedVisualWidth,
} from './sheet-fill-width';
import { rangeOuterHorizontalBounds, rowContentExceedsPrintWidth } from './sheet-merge-geometry';
import { toSheetFillPreviewBands } from './preview-subform-region-expand';

// useSheetState 内的自动列宽能力会初始化 canvas；本文件只测合并，不使用测字。
Object.assign(globalThis, {
  document: {
    createElement: () => ({ getContext: () => ({ measureText: () => ({ width: 0 }) }) }),
  },
});

type Sheet = ReturnType<typeof UseSheetState>;

test('主表整列选框遇到独立子表断开，未相交或相邻子表不误遮挡', () => {
  const regions = [
    { anchorRow: 4, spanRows: 2, left: 0, width: 800 },
    { anchorRow: 6, spanRows: 2, left: 0, width: 800 },
    { anchorRow: 12, spanRows: 2, left: 900, width: 100 },
  ];
  assert.deepEqual(mainColumnSelectionRowBands(0, 15, 600, 100, regions), [
    { r1: 0, r2: 3 },
    { r1: 8, r2: 15 },
  ]);
  assert.deepEqual(mainColumnSelectionRowBands(0, 15, 800, 100, regions), [{ r1: 0, r2: 15 }]);
});

test('主表列头与整表子表内部拖宽各写自己的列宽', () => {
  const state = { colWidths: [80, 90, 100], fillWidthBands: [] };
  const region = { anchorCol: 1, spanCols: 2, colWidths: [120, 160] } as any;
  setSheetColWidthValue(state, 1, 140, null);
  assert.deepEqual(state.colWidths, [80, 140, 100]);
  assert.deepEqual(region.colWidths, [120, 160]);
  setSheetColWidthValue(state, 1, 200, region);
  assert.deepEqual(state.colWidths, [80, 140, 100]);
  assert.deepEqual(region.colWidths, [200, 160]);
});

test('拖格边只改当前行列宽，不挤邻格也不改共用列', () => {
  const state = {
    colWidths: [80, 90, 100],
    fillWidthBands: [] as Array<{
      id: string;
      r1: number;
      r2: number;
      c1: number;
      c2: number;
      colWidths: number[];
      fillPaperWidth?: boolean;
    }>,
  };
  setSingleRowColWidth(state, 5, 0, 120);
  setSingleRowColWidth(state, 5, 2, 130);
  assert.deepEqual(state.colWidths, [80, 90, 100]);
  assert.deepEqual(state.fillWidthBands[0]?.colWidths, [120, 90, 130]);
  assert.equal(state.fillWidthBands[0]?.fillPaperWidth, false);
  assert.equal(state.fillWidthBands[0]?.r1, 5);
  assert.equal(state.fillWidthBands[0]?.r2, 5);
});

test('旧逻辑只改合并格末列时会被 30px 下限卡在 228，整组均分可收到 188', () => {
  // BUG-20261030-001：D:F=99+99+30，目标总宽 188
  const visualW = 99 + 99 + 30;
  const edgeW = 30;
  const target = 188;
  const oldNextEdge = Math.max(30, target - (visualW - edgeW));
  assert.equal(oldNextEdge, 30);
  assert.equal(99 + 99 + oldNextEdge, 228);

  const widths = distributeSpanWidths(target, 3, 30);
  assert.equal(
    widths.reduce((sum, w) => sum + w, 0),
    188,
  );
  assert.ok(widths.every((w) => w >= 30));

  const state = {
    colWidths: [213, 159, 99, 99, 99, 30],
    fillWidthBands: [] as Array<{
      id: string;
      r1: number;
      r2: number;
      c1: number;
      c2: number;
      colWidths: number[];
      fillPaperWidth?: boolean;
    }>,
  };
  // 先写入第 5 行局部列宽，模拟线上导出
  for (let c = 0; c < 6; c += 1) setSingleRowColWidth(state, 4, c, state.colWidths[c]!);
  const applied = setSingleRowMergedVisualWidth(state, 4, 3, 5, 188, null);
  assert.equal(applied, 188);
  const band = state.fillWidthBands.find((b) => b.r1 === 4 && b.r2 === 4);
  assert.deepEqual(band?.colWidths.slice(3, 6), widths);
});

test('跨两行合并格统一目标列宽，两行右缘回到红线内且不改其它行', () => {
  const colWidths = [213, 159, 99, 99, 99, 30];
  const state = {
    colWidths: [...colWidths],
    fillWidthBands: [] as Array<{
      id: string;
      r1: number;
      r2: number;
      c1: number;
      c2: number;
      colWidths: number[];
      fillPaperWidth?: boolean;
    }>,
  };
  for (let c = 0; c < 6; c += 1) {
    setSingleRowColWidth(state, 4, c, colWidths[c]!);
    setSingleRowColWidth(state, 5, c, colWidths[c]!);
  }
  setSingleRowColWidth(state, 5, 4, 129);
  const merges = [{ r1: 4, c1: 3, r2: 5, c2: 5 }];
  const ctx = {
    cells: Array.from({ length: 7 }, () => Array.from({ length: 6 }, () => makeCell())),
    merges,
    colWidths: state.colWidths,
    get fillWidthBands() {
      return state.fillWidthBands;
    },
    subformRegions: [],
    looseSideLabels: [],
    xOfSharedCol: (c: number) => colWidths.slice(0, c).reduce((sum, w) => sum + w, 0),
    fastSumSharedCols: (c1: number, c2: number) =>
      colWidths.slice(c1, c2 + 1).reduce((sum, w) => sum + w, 0),
  };
  assert.equal(rangeOuterHorizontalBounds(ctx, merges[0]!).width, 258);
  assert.equal(rowContentExceedsPrintWidth(ctx, 5, 700, 5), true);

  assert.equal(setMergedRowsVisualWidth(state, [4, 5], 3, 5, 218), 218);
  assert.equal(rangeOuterHorizontalBounds(ctx, merges[0]!).width, 218);
  assert.equal(rowContentExceedsPrintWidth(ctx, 4, 700, 5), false);
  assert.equal(rowContentExceedsPrintWidth(ctx, 5, 700, 5), false);
  for (let c = 3; c <= 5; c += 1) {
    assert.equal(colWidthAt(ctx, 4, c), colWidthAt(ctx, 5, c));
  }
  assert.deepEqual(state.colWidths, colWidths);
  assert.equal(colWidthAt(ctx, 3, 4), 99);

  // 重复设置目标宽度不会累计前一次的缩量，低于最小总宽时钳到 90px。
  assert.equal(setMergedRowsVisualWidth(state, [4, 5], 3, 5, 238), 238);
  assert.equal(rangeOuterHorizontalBounds(ctx, merges[0]!).width, 238);
  assert.equal(rowContentExceedsPrintWidth(ctx, 4, 700, 5), true);
  assert.equal(rowContentExceedsPrintWidth(ctx, 5, 700, 5), true);
  assert.equal(setMergedRowsVisualWidth(state, [4, 5], 3, 5, 1), 90);
  assert.equal(rangeOuterHorizontalBounds(ctx, merges[0]!).width, 90);
  assert.equal(rowContentExceedsPrintWidth(ctx, 4, 700, 5), false);
});

test('预览补齐局部调宽行的尾部合并格，不把局部宽度误铺满整页', () => {
  const cells = [Array.from({ length: 5 }, () => makeCell())];
  cells[0]![0]!.value = '作业许可证名称';
  cells[0]![3]!.value = '{{作业地点}}';
  cells[0]![3]!.merge = { rows: 1, cols: 2 };
  cells[0]![4]!.merge = { parent: '0:3' };
  const bands = toSheetFillPreviewBands(
    cells,
    [80, 80, 80, 54, 54],
    [{ r1: 0, c1: 3, r2: 0, c2: 4 }],
    [{ id: 'local', r1: 0, r2: 0, c1: 0, c2: 2, colWidths: [113, 58, 30] }],
  );
  assert.equal(bands[0]?.fillPaperWidth, false);
  assert.equal(bands[0]?.spanCols, 5);
  assert.deepEqual(bands[0]?.regionColWidths, [113, 58, 30, 54, 54]);
});

test('明确铺满纸宽的行带保留选定跨度，不吸入右侧其它内容', () => {
  const cells = [[makeCell(), makeCell(), makeCell()]];
  cells[0]![2]!.value = '带外内容';
  const bands = toSheetFillPreviewBands(
    cells,
    [80, 90, 100],
    [],
    [{ id: 'fill', r1: 0, r2: 0, c1: 0, c2: 1, colWidths: [150, 160], fillPaperWidth: true }],
  );
  assert.equal(bands[0]?.fillPaperWidth, true);
  assert.equal(bands[0]?.spanCols, 2);
  assert.deepEqual(bands[0]?.regionColWidths, [150, 160]);
});

test('局部调宽跨列合并格内部列时，预览保留左侧锚点和整格宽度', () => {
  const cells = [[makeCell(), makeCell(), makeCell(), makeCell()]];
  cells[0]![0]!.value = '合并格';
  cells[0]![0]!.merge = { rows: 1, cols: 4 };
  const bands = toSheetFillPreviewBands(
    cells,
    [80, 90, 100, 110],
    [{ r1: 0, c1: 0, r2: 0, c2: 3 }],
    [{ id: 'local', r1: 0, r2: 0, c1: 2, c2: 2, colWidths: [130], fillPaperWidth: false }],
  );
  assert.equal(bands[0]?.anchorCol, 0);
  assert.equal(bands[0]?.spanCols, 4);
  assert.deepEqual(bands[0]?.regionColWidths, [80, 90, 130, 110]);
});

test('历史图片 token 仅用于撤销栈，失效 token 不应被当成可恢复草稿', () => {
  const data = {
    cells: [
      [
        {
          value: '',
          style: {},
          merge: null,
          binding: {
            type: 'static_image' as const,
            dataUrl: `data:image/png;base64,${'x'.repeat(160)}`,
          },
        },
      ],
    ],
    rowHeights: [28],
    colWidths: [100],
    merges: [],
    printOptions: {},
    paper: {},
  } as any;
  const snapshot = cloneTemplateForHistory(data);
  const token = snapshot.cells[0]![0]!.binding;
  assert.equal(token?.type, 'static_image');
  assert.match((token as { dataUrl: string }).dataUrl, /^img:/);
  assert.equal(hasUnresolvedHeavyDataTokens(snapshot), false);
  assert.equal(
    (expandTemplateFromHistory(snapshot).cells[0]![0]!.binding as { dataUrl: string }).dataUrl,
    data.cells[0]![0]!.binding.dataUrl,
  );

  const expired = {
    ...snapshot,
    cells: [[{ ...snapshot.cells[0]![0]!, binding: { ...token!, dataUrl: 'img:expired' } }]],
  };
  assert.equal(hasUnresolvedHeavyDataTokens(expired), true);
});

async function makeSheet(): Promise<Sheet> {
  const { useSheetState } = await import('../composables/use-sheet-state');
  const sheet = useSheetState();
  sheet.state.colWidths.fill(100);
  sheet.state.fillWidthBands = [
    { id: 'a', r1: 13, r2: 13, c1: 0, c2: 4, colWidths: [100, 80, 90, 130, 100] },
    { id: 'b', r1: 14, r2: 14, c1: 0, c2: 4, colWidths: [120, 90, 110, 80, 100] },
  ];
  sheet.state.selection = { r1: 13, c1: 1, r2: 14, c2: 2 };
  sheet.state.active = { r: 13, c: 1 };
  return sheet;
}

function layout(sheet: Sheet) {
  return {
    ...sheet.state,
    xOfSharedCol: sheet.xOf,
    fastSumSharedCols: (c1: number, c2: number) => sheet.sumRange(sheet.state.colWidths, c1, c2),
  };
}

test('整表子表区域隐藏下面的主网格线，但只作用于自身范围', () => {
  const vSkip = Array.from({ length: 5 }, () => new Uint8Array(4));
  const hSkip = Array.from({ length: 4 }, () => new Uint8Array(5));
  markSubformRegionGridLinesSkipped(vSkip, hSkip, {
    anchorRow: 1,
    anchorCol: 1,
    spanRows: 2,
    spanCols: 2,
  });

  for (let r = 0; r < 4; r += 1) {
    for (let c = 0; c < 5; c += 1) {
      assert.equal(Boolean(hSkip[r]![c]), r >= 1 && r <= 3 && c >= 1 && c <= 2);
    }
  }
  for (let c = 0; c < 5; c += 1) {
    for (let r = 0; r < 4; r += 1) {
      assert.equal(Boolean(vSkip[c]![r]), c >= 1 && c <= 3 && r >= 1 && r <= 2);
    }
  }
});

test('错位两行按选区最外沿合并，不动其它行或邻格内容', async () => {
  const sheet = await makeSheet();
  sheet.state.cells[13]![3]!.value = '右邻格保留';
  const shared = [...sheet.state.colWidths];
  assert.equal(sheet.toggleMerge(), 'merged');
  for (const r of [13, 14]) {
    const ctx = layout(sheet);
    assert.equal(xOfCell(ctx, r, 1), 100);
    assert.equal(xOfCell(ctx, r, 2) + colWidthAt(ctx, r, 2), 320);
    assert.equal(xOfCell(ctx, r, 4), 400);
  }
  assert.equal(sheet.state.cells[13]![3]!.value, '右邻格保留');
  assert.deepEqual(sheet.state.colWidths, shared);
  assert.equal(colWidthAt(layout(sheet), 12, 1), 100);
  assert.equal(colWidthAt(layout(sheet), 15, 1), 100);
});

test('合并后的各行使用同一套列宽，供预览以一个 rowspan 表格渲染', async () => {
  const sheet = await makeSheet();
  assert.equal(sheet.toggleMerge(), 'merged');
  const band = sheet.state.fillWidthBands.find((b) => b.r1 === 13 && b.r2 === 14);
  assert.ok(band);
  for (let c = band.c1; c <= band.c2; c += 1) {
    assert.equal(colWidthAt(layout(sheet), 13, c), colWidthAt(layout(sheet), 14, c));
  }
});

test('保留四周外框，清掉锚点原来的内部底边', async () => {
  const { useSheetState } = await import('../composables/use-sheet-state');
  const sheet = useSheetState();
  sheet.state.selection = { r1: 1, c1: 1, r2: 2, c2: 2 };
  sheet.state.active = { r: 1, c: 1 };
  sheet.state.cells[1]![1]!.style.border = { bottom: true };
  assert.equal(sheet.toggleMerge(), 'merged');
  assert.equal(Boolean(sheet.state.cells[1]![1]!.style.border?.bottom), false);
  sheet.toggleMerge();
  sheet.state.cells[1]![1]!.style.border = { top: true, left: true };
  sheet.state.cells[2]![2]!.style.border = { bottom: true, right: true };
  sheet.toggleMerge();
  assert.deepEqual(sheet.state.cells[1]![1]!.style.border, {
    top: true,
    bottom: true,
    left: true,
    right: true,
  });
});

test('合并尺寸与图片绑定可撤销、重做及保存后恢复', async () => {
  const { useSheetHistory } = await import('../composables/use-sheet-history');
  const { useSheetState } = await import('../composables/use-sheet-state');
  const sheet = await makeSheet();
  const history = useSheetHistory(sheet);
  const beforeMerges = JSON.parse(JSON.stringify(sheet.state.merges));
  const beforeBinding = sheet.state.cells[13]![1]!.binding;
  history.pushHistory();
  sheet.toggleMerge();
  sheet.state.cells[13]![1]!.binding = {
    type: 'static_image',
    dataUrl: 'data:image/png;base64,test',
  };
  const after = sheet.cloneData();
  assert.equal(history.undo(), true);
  assert.deepEqual(sheet.state.merges, beforeMerges);
  assert.equal(sheet.state.cells[13]![1]!.binding, beforeBinding);
  assert.equal(history.redo(), true);
  assert.equal(sheet.state.cells[13]![1]!.binding?.type, 'static_image');
  const reopened = useSheetState();
  reopened.restoreData(JSON.parse(JSON.stringify(after)));
  assert.equal(xOfCell(layout(reopened), 14, 1), 100);
  // 静态图行不再套用历史铺满带，回退到共享列宽以保持编辑器/预览一致。
  assert.equal(colWidthAt(layout(reopened), 13, 1) + colWidthAt(layout(reopened), 13, 2), 200);
  assert.equal(reopened.state.cells[13]![1]!.binding?.type, 'static_image');
});

test('旧模板载入时自动修正已经保存的错位合并', async () => {
  const { useSheetState } = await import('../composables/use-sheet-state');
  const source = await makeSheet();
  const legacy = source.cloneData();
  legacy.merges = [{ r1: 13, c1: 1, r2: 14, c2: 2 }];
  const reopened = useSheetState();
  reopened.restoreData(JSON.parse(JSON.stringify(legacy)));
  for (const r of [13, 14]) {
    assert.equal(xOfCell(layout(reopened), r, 1), 100);
    assert.equal(xOfCell(layout(reopened), r, 2) + colWidthAt(layout(reopened), r, 2), 320);
  }
});

test('二次合并吸收旧合并并让图片铺满新区域', async () => {
  const { validateBeforeSave } = await import('./template-data-validate');
  const sheet = await makeSheet();
  assert.equal(sheet.toggleMerge(), 'merged');
  sheet.state.cells[13]![1]!.binding = {
    type: 'static_image',
    dataUrl: 'data:image/png;base64,second-merge',
  };
  sheet.state.selection = { r1: 13, c1: 1, r2: 16, c2: 3 };
  sheet.state.active = { r: 13, c: 1 };
  assert.equal(sheet.toggleMerge(), 'merged');
  assert.deepEqual(sheet.state.merges, [{ r1: 13, c1: 1, r2: 16, c2: 3 }]);
  assert.deepEqual(sheet.getMergeAt(16, 3), sheet.state.merges[0]);
  assert.equal(sheet.state.cells[13]![1]!.binding?.type, 'static_image');
  assert.equal(validateBeforeSave(sheet.cloneData()).ok, true);
});

test('旧版重叠合并保留最后写入的大区域并可继续保存', async () => {
  const { useSheetState } = await import('../composables/use-sheet-state');
  const { validateBeforeSave } = await import('./template-data-validate');
  const source = await makeSheet();
  const legacy = source.cloneData();
  legacy.merges = [
    { r1: 13, c1: 1, r2: 14, c2: 2 },
    { r1: 13, c1: 1, r2: 16, c2: 3 },
  ];
  const reopened = useSheetState();
  reopened.restoreData(JSON.parse(JSON.stringify(legacy)));
  assert.deepEqual(reopened.state.merges, [{ r1: 13, c1: 1, r2: 16, c2: 3 }]);
  assert.equal(validateBeforeSave(reopened.cloneData()).ok, true);
});

test('载入校验直接修复旧版重叠合并，不再跳过整个模板', async () => {
  const { validateBeforeSave } = await import('./template-data-validate');
  const source = await makeSheet();
  const legacy = source.cloneData();
  legacy.merges = [
    { r1: 13, c1: 1, r2: 14, c2: 2 },
    { r1: 13, c1: 1, r2: 16, c2: 3 },
  ];
  const checked = validateBeforeSave(legacy);
  assert.equal(checked.ok, true);
  if (!checked.ok) return;
  assert.deepEqual(checked.data.merges, [{ r1: 13, c1: 1, r2: 16, c2: 3 }]);
  assert.match(checked.warnings.join('\n'), /已移除.*merges\[0\]/);
});

test('删除合并区内部列时保留剩余合并范围', async () => {
  const { validateBeforeSave } = await import('./template-data-validate');
  const sheet = await makeSheet();
  assert.equal(sheet.toggleMerge(), 'merged');
  sheet.state.cells[13]![1]!.binding = {
    type: 'static_image',
    dataUrl: 'data:image/png;base64,keep',
  };
  sheet.deleteCols(2, 1);
  assert.deepEqual(sheet.state.merges, [{ r1: 13, c1: 1, r2: 14, c2: 1 }]);
  assert.equal(sheet.state.cells[13]![1]!.binding?.type, 'static_image');
  assert.equal(sheet.getMergeAt(14, 1)?.c2, 1);
  assert.equal(validateBeforeSave(sheet.cloneData()).ok, true);
});

test('插入行列挤出网格末端时裁剪合并而不是丢失', async () => {
  const { useSheetState } = await import('../composables/use-sheet-state');
  const { validateBeforeSave } = await import('./template-data-validate');
  const sheet = useSheetState();
  const lastRow = sheet.state.cells.length - 1;
  const lastCol = sheet.state.cells[0]!.length - 1;
  sheet.state.selection = { r1: lastRow - 1, c1: 1, r2: lastRow, c2: 2 };
  sheet.state.active = { r: lastRow - 1, c: 1 };
  assert.equal(sheet.toggleMerge(), 'merged');
  sheet.insertRows(0, 1);
  assert.deepEqual(sheet.state.merges, [{ r1: lastRow, c1: 1, r2: lastRow, c2: 2 }]);

  sheet.resetToEmpty();
  sheet.state.selection = { r1: 1, c1: lastCol - 1, r2: 2, c2: lastCol };
  sheet.state.active = { r: 1, c: lastCol - 1 };
  assert.equal(sheet.toggleMerge(), 'merged');
  sheet.insertCols(0, 1);
  assert.deepEqual(sheet.state.merges, [{ r1: 1, c1: lastCol, r2: 2, c2: lastCol }]);
  assert.equal(validateBeforeSave(sheet.cloneData()).ok, true);
});

test('预览遇到旧版相交合并时使用最新矩形，不把图片单元格误铺满整行', async () => {
  const { buildMergeMap } = await import('./preview-page-geometry');
  const sameAnchor = buildMergeMap(
    [
      { r1: 15, c1: 0, r2: 16, c2: 1 },
      { r1: 15, c1: 0, r2: 16, c2: 7 },
    ],
    20,
    9,
  );
  assert.deepEqual([...sameAnchor.anchors.values()], [{ r1: 15, c1: 0, r2: 16, c2: 7 }]);
  assert.equal(sameAnchor.children.has('16:7'), true);
  assert.equal(sameAnchor.children.has('15:0'), false);

  // 不同锚点但相交：仍保留较新（数组更靠后）的区域
  const crossAnchor = buildMergeMap(
    [
      { r1: 10, c1: 0, r2: 12, c2: 2 },
      { r1: 11, c1: 1, r2: 13, c2: 4 },
    ],
    20,
    9,
  );
  assert.deepEqual([...crossAnchor.anchors.values()], [{ r1: 11, c1: 1, r2: 13, c2: 4 }]);
  assert.equal(crossAnchor.children.has('12:2'), true);
  assert.equal(crossAnchor.anchors.has('10:0'), false);
});

test('预览不从过期的 cell.merge 标记反推正式合并，避免图片凭空扩大', async () => {
  const { buildMergeMap } = await import('./preview-page-geometry');
  const { makeCell } = await import('../types');
  const cells = Array.from({ length: 4 }, () => Array.from({ length: 8 }, () => makeCell()));
  cells[2]![0]!.merge = { rows: 1, cols: 8 };
  const map = buildMergeMap([{ r1: 2, c1: 0, r2: 2, c2: 1 }], 3, 7, cells);
  assert.deepEqual([...map.anchors.values()], [{ r1: 2, c1: 0, r2: 2, c2: 1 }]);
  assert.equal(map.anchors.get('2:0')?.c2, 1);
});

test('只有静态图片的空行不参与铺满纸宽，且不改变列宽', async () => {
  const { useSheetState } = await import('../composables/use-sheet-state');
  const sheet = useSheetState();
  sheet.state.cells[20]![1]!.binding = {
    type: 'static_image',
    dataUrl: 'data:image/png;base64:ratio',
    imageConfig: { maxWidthPercent: 100, maxHeightPx: 9999, objectFit: 'contain' },
  };
  sheet.state.selection = { r1: 20, c1: 1, r2: 20, c2: 1 };
  sheet.state.active = { r: 20, c: 1 };
  const before = [...sheet.state.colWidths];
  const result = sheet.fitSelectionToPaperWidth(undefined, { expandToContent: true });
  assert.equal(result.ok, false);
  assert.equal(result.reason, 'image-only');
  assert.deepEqual(sheet.state.colWidths, before);
});

test('混合选区铺满：写回共用列宽，清掉相交铺满带，含图行不做末格合并', async () => {
  const { useSheetState } = await import('../composables/use-sheet-state');
  const { colWidthAt } = await import('./sheet-cell-layout');
  const sheet = useSheetState();
  sheet.state.colWidths.fill(80);
  // 文字行
  sheet.state.cells[10]![0]!.value = '部门';
  sheet.state.cells[10]![1]!.binding = {
    type: 'field',
    fieldCode: 'dept',
    fieldLabel: '申请部门',
    fieldType: 'input_text',
  };
  sheet.state.cells[10]![1]!.value = '{{申请部门}}';
  // 含图行（插入图）
  sheet.state.cells[11]![1]!.binding = {
    type: 'static_image',
    dataUrl: 'data:image/png;base64,xx',
    imageConfig: { maxWidthPercent: 100, maxHeightPx: 9999, objectFit: 'cover' },
  };
  sheet.state.cells[11]![0]!.value = '旁注';
  // 历史带曾盖住含图行：铺满后应按写回列段清掉
  sheet.state.fillWidthBands = [
    {
      id: 'legacy_mix',
      r1: 10,
      r2: 11,
      c1: 0,
      c2: 3,
      colWidths: [100, 100, 100, 100],
    },
  ];
  sheet.state.selection = { r1: 10, c1: 0, r2: 11, c2: 3 };
  sheet.state.active = { r: 10, c: 0 };
  const beforeShared = [...sheet.state.colWidths];
  const result = sheet.fitSelectionToPaperWidth(undefined, { expandToContent: true });
  assert.equal(result.ok, true);
  assert.equal(
    sheet.state.fillWidthBands.some((b) => !(b.c2 < 0 || b.c1 > 3)),
    false,
  );
  // 共用列已变宽；列头（共用）与文字行/含图行正文同宽
  assert.notDeepEqual(sheet.state.colWidths.slice(0, 2), beforeShared.slice(0, 2));
  const ctx = {
    ...sheet.state,
    xOfSharedCol: sheet.xOf,
    fastSumSharedCols: (c1: number, c2: number) => sheet.sumRange(sheet.state.colWidths, c1, c2),
  };
  for (const c of [0, 1]) {
    const headerW = sheet.state.colWidths[c]!;
    assert.equal(colWidthAt(ctx, 10, c), headerW);
    assert.equal(colWidthAt(ctx, 11, c), headerW);
  }
});

test('含图行切开多段文字时，主表铺满只写一次共用列且贴红线', async () => {
  const { useSheetState } = await import('../composables/use-sheet-state');
  const { getPrintableContentSizePx } = await import('./paper-size');
  const sheet = useSheetState();
  sheet.state.colWidths.fill(80);
  // 上段文字
  sheet.state.cells[8]![0]!.value = '部门';
  sheet.state.cells[8]![1]!.value = '{{申请部门}}';
  sheet.state.cells[8]![1]!.binding = {
    type: 'field',
    fieldCode: 'dept',
    fieldLabel: '申请部门',
    fieldType: 'input_text',
  };
  // 中间含图行（会从 mainRows 剔除，旧算法会因此拆成多 run 互相覆盖）
  sheet.state.cells[9]![0]!.value = '图注';
  sheet.state.cells[9]![1]!.binding = {
    type: 'static_image',
    dataUrl: 'data:image/png;base64,xx',
    imageConfig: { maxWidthPercent: 100, maxHeightPx: 9999, objectFit: 'cover' },
  };
  // 下段文字（列跨度不同，旧多 run 会二次写共用列）
  sheet.state.cells[10]![0]!.value = '备注';
  sheet.state.cells[10]![1]!.value = '{{备注}}';
  sheet.state.cells[10]![2]!.value = '尾';
  sheet.state.selection = { r1: 8, c1: 0, r2: 10, c2: 2 };
  sheet.state.active = { r: 8, c: 0 };
  const pageW = getPrintableContentSizePx(sheet.state.paper).width;
  const result = sheet.fitSelectionToPaperWidth(undefined, { expandToContent: true });
  assert.equal(result.ok, true);
  assert.equal(result.bandCount, 1);
  // 右侧空列并入后，从左缘贴满可打印宽（允许 1px）
  const pageWRounded = Math.round(pageW);
  let right = 0;
  for (let c = 0; c < sheet.state.colWidths.length; c += 1) {
    right += sheet.state.colWidths[c] ?? 0;
    if (Math.abs(right - pageWRounded) <= 1) break;
    if (right > pageWRounded + 1) break;
  }
  assert.ok(Math.abs(right - pageWRounded) <= 1, `right=${right} pageW=${pageWRounded}`);
});

test('整列选中蓝框跟共用列宽，不被子表独立宽并集拉宽', async () => {
  const { rangeOuterHorizontalBounds, selectionPaintHorizontalBounds } = await import(
    './sheet-merge-geometry'
  );
  const { makeCell, SHEET_DEFAULTS } = await import('../types');
  const colWidths = [60, 60, 60, 60, 60, 60];
  const xOfSharedCol = (c: number) => {
    let x = 0;
    for (let i = 0; i < c; i += 1) x += colWidths[i] ?? 0;
    return x;
  };
  const fastSumSharedCols = (c1: number, c2: number) => {
    let n = 0;
    for (let i = c1; i <= c2; i += 1) n += colWidths[i] ?? 0;
    return n;
  };
  // 子表独立列宽：同列索引下左右缘与主表差很多
  const regionCols = [40, 180, 40, 40, 40, 40];
  const ctx = {
    cells: Array.from({ length: 30 }, () => Array.from({ length: 6 }, () => makeCell())),
    colWidths,
    merges: [] as { r1: number; c1: number; r2: number; c2: number }[],
    fillWidthBands: [] as never[],
    subformRegions: [
      {
        id: 'sf',
        mode: 'single' as const,
        displayDirection: 'row' as const,
        showHeaders: true,
        tables: [
          {
            subformFieldId: 'items',
            subformFieldCode: 'items',
            subformLabel: '明细',
            isPrimary: true,
          },
        ],
        cells: Array.from({ length: 2 }, () => Array.from({ length: 6 }, () => makeCell())),
        rowHeights: [28, 28],
        colWidths: regionCols,
        merges: [],
        anchorRow: 10,
        anchorCol: 0,
        spanRows: 2,
        spanCols: 6,
      },
    ],
    looseSideLabels: [] as never[],
    xOfSharedCol,
    fastSumSharedCols,
  };
  const fullColB = { r1: 0, c1: 1, r2: SHEET_DEFAULTS.rows - 1, c2: 1 };
  // 旧算法：含子表行并集会把 B 列蓝框拉得很宽
  const outer = rangeOuterHorizontalBounds(ctx, fullColB);
  assert.ok(outer.width > colWidths[1]! + 40);
  // 新算法：整列选中跟列头，宽度=共用列 B
  const paint = selectionPaintHorizontalBounds(ctx, fullColB, { rowCount: SHEET_DEFAULTS.rows });
  assert.equal(paint.left, 60);
  assert.equal(paint.width, 60);
  // 普通跨主表+子表的单元格选区仍走真实外接
  const cellSel = { r1: 9, c1: 1, r2: 11, c2: 1 };
  const cellPaint = selectionPaintHorizontalBounds(ctx, cellSel, { rowCount: SHEET_DEFAULTS.rows });
  assert.equal(cellPaint.width, outer.width);
});

test('主表精确铺满后列头宽等于正文宽，且不改选区外子表独立列宽', async () => {
  const { useSheetState } = await import('../composables/use-sheet-state');
  const { colWidthAt } = await import('./sheet-cell-layout');
  const { makeCell } = await import('../types');
  const sheet = useSheetState();
  sheet.state.colWidths.fill(60);
  sheet.state.cells[5]![0]!.value = '标题';
  sheet.state.cells[5]![1]!.value = '{{申请人}}';
  sheet.state.cells[5]![1]!.binding = {
    type: 'field',
    fieldCode: 'name',
    fieldLabel: '申请人',
    fieldType: 'input_text',
  };
  const regionCols = [40, 40, 40, 40, 40, 40];
  sheet.state.subformRegions = [
    {
      id: 'sf_test',
      mode: 'single',
      displayDirection: 'row',
      showHeaders: true,
      tables: [
        {
          subformFieldId: 'items',
          subformFieldCode: 'items',
          subformLabel: '明细',
          isPrimary: true,
        },
      ],
      cells: Array.from({ length: 2 }, () => Array.from({ length: 6 }, () => makeCell())),
      rowHeights: [28, 28],
      colWidths: [...regionCols],
      merges: [],
      anchorRow: 20,
      anchorCol: 0,
      spanRows: 2,
      spanCols: 6,
      fillPaperWidth: true,
    },
  ];
  sheet.state.selection = { r1: 5, c1: 0, r2: 5, c2: 3 };
  sheet.state.active = { r: 5, c: 0 };
  // 无 expandToContent：精确选区不扩到下方子表
  const result = sheet.fitSelectionToPaperWidth();
  assert.equal(result.ok, true);
  assert.equal(result.regionCount, 0);
  assert.deepEqual(sheet.state.subformRegions[0]!.colWidths, regionCols);
  const ctx = {
    ...sheet.state,
    xOfSharedCol: sheet.xOf,
    fastSumSharedCols: (c1: number, c2: number) => sheet.sumRange(sheet.state.colWidths, c1, c2),
  };
  for (let c = 0; c <= 1; c += 1) {
    assert.equal(colWidthAt(ctx, 5, c), sheet.state.colWidths[c]);
  }
  // 子表带内仍读独立宽，不被主表共用列盖掉
  assert.equal(colWidthAt(ctx, 20, 0), 40);
  assert.equal(colWidthAt(ctx, 20, 1), 40);
});

test('expandToContent：右侧空列并入并集后贴满红线', async () => {
  const { useSheetState } = await import('../composables/use-sheet-state');
  const { getPrintableContentSizePx } = await import('./paper-size');
  const sheet = useSheetState();
  sheet.state.colWidths.fill(80);
  // 内容只到 F(5)，G/H 空列；贴红线后右缘应到 printable 宽
  sheet.state.cells[5]![0]!.value = '部门';
  sheet.state.cells[5]![5]!.value = '{{地点}}';
  sheet.state.cells[5]![5]!.binding = {
    type: 'field',
    fieldCode: 'loc',
    fieldLabel: '地点',
    fieldType: 'input_text',
  };
  sheet.state.selection = { r1: 5, c1: 0, r2: 5, c2: 5 };
  sheet.state.active = { r: 5, c: 0 };
  const pageW = Math.round(getPrintableContentSizePx(sheet.state.paper).width);
  const beforeRight = sheet.xOf(6); // F 右缘 = G 左缘
  assert.ok(beforeRight < pageW - 40);
  const result = sheet.fitSelectionToPaperWidth(undefined, { expandToContent: true });
  assert.equal(result.ok, true);
  assert.equal(result.bandCount, 1);
  // 贴线后内容并集右缘贴 printable（允许 1px 取整）
  let right = 0;
  for (let c = 0; c < sheet.state.colWidths.length; c += 1) {
    const next = right + (sheet.state.colWidths[c] ?? 0);
    if (next > pageW + 1) break;
    right = next;
    if (Math.abs(right - pageW) <= 1) break;
  }
  assert.ok(Math.abs(right - pageW) <= 1, `right=${right} pageW=${pageW}`);
  // 末内容格须拉伸合并到红线列（只断言列宽会漏掉「表框停在 F」）
  const stretched = sheet.getMergeAt(5, 5);
  assert.ok(stretched, 'F should be inside stretched merge');
  let mergeRight = 0;
  for (let c = 0; c <= stretched!.c2; c += 1) mergeRight += sheet.state.colWidths[c] ?? 0;
  assert.ok(Math.abs(mergeRight - pageW) <= 1, `mergeRight=${mergeRight} pageW=${pageW}`);
});

test('贴红线：末列是横向合并子格时仍扩合并贴满（高处作业证形态）', async () => {
  const { useSheetState } = await import('../composables/use-sheet-state');
  const { getPrintableContentSizePx } = await import('./paper-size');
  const sheet = useSheetState();
  sheet.state.colWidths.fill(80);
  // 模拟真实表单：A 标签，B–F 横向合并放字段；G/H 空列在红线前
  sheet.state.cells[5]![0]!.value = '地点';
  sheet.state.cells[5]![1]!.value = '{{地点}}';
  sheet.state.cells[5]![1]!.binding = {
    type: 'field',
    fieldCode: 'loc',
    fieldLabel: '地点',
    fieldType: 'input_text',
  };
  sheet.state.merges.push({ r1: 5, c1: 1, r2: 5, c2: 5 });
  sheet.rebuildMergeMarkers();
  // 确认 F(5) 已是合并子格（旧 bug：在此直接 return，表格右边框停在 F）
  assert.ok(sheet.state.cells[5]![5]!.merge && 'parent' in sheet.state.cells[5]![5]!.merge!);
  sheet.state.selection = { r1: 5, c1: 0, r2: 5, c2: 5 };
  sheet.state.active = { r: 5, c: 0 };
  const pageW = Math.round(getPrintableContentSizePx(sheet.state.paper).width);
  const result = sheet.fitSelectionToPaperWidth(undefined, { expandToContent: true });
  assert.equal(result.ok, true);
  assert.equal(result.bandCount, 1);
  // 合并已扩到红线前最后一列
  const cover = sheet.getMergeAt(5, 1);
  assert.ok(cover, 'value merge should exist');
  assert.equal(cover!.c1, 1);
  // 右缘贴 printable
  let right = 0;
  for (let c = 0; c <= cover!.c2; c += 1) {
    right += sheet.state.colWidths[c] ?? 0;
  }
  assert.ok(Math.abs(right - pageW) <= 1, `mergeRight=${right} pageW=${pageW} c2=${cover!.c2}`);
  // 标签列未丢
  assert.equal(sheet.state.cells[5]![0]!.value, '地点');
  assert.equal(sheet.state.cells[5]![1]!.binding?.fieldCode, 'loc');
});

test('贴红线：多行合并右缘是子格时整块扩到红线', async () => {
  const { useSheetState } = await import('../composables/use-sheet-state');
  const { getPrintableContentSizePx } = await import('./paper-size');
  const sheet = useSheetState();
  sheet.state.colWidths.fill(70);
  sheet.state.cells[4]![0]!.value = '内容';
  sheet.state.cells[4]![1]!.value = '{{正文}}';
  sheet.state.cells[4]![1]!.binding = {
    type: 'field',
    fieldCode: 'body',
    fieldLabel: '正文',
    fieldType: 'textarea',
  };
  // B4:F5 多行合并；G 空列在红线内
  sheet.state.merges.push({ r1: 4, c1: 1, r2: 5, c2: 5 });
  sheet.rebuildMergeMarkers();
  sheet.state.selection = { r1: 4, c1: 0, r2: 5, c2: 5 };
  sheet.state.active = { r: 4, c: 0 };
  const pageW = Math.round(getPrintableContentSizePx(sheet.state.paper).width);
  const result = sheet.fitSelectionToPaperWidth(undefined, { expandToContent: true });
  assert.equal(result.ok, true);
  const cover = sheet.getMergeAt(4, 1);
  assert.ok(cover);
  assert.equal(cover!.r1, 4);
  assert.equal(cover!.r2, 5);
  assert.equal(cover!.c1, 1);
  let right = 0;
  for (let c = 0; c <= cover!.c2; c += 1) right += sheet.state.colWidths[c] ?? 0;
  assert.ok(Math.abs(right - pageW) <= 1, `right=${right} pageW=${pageW} c2=${cover!.c2}`);
});

test('贴红线：右侧空合并不抢末内容锚点，内容合并贴满', async () => {
  const { useSheetState } = await import('../composables/use-sheet-state');
  const { getPrintableContentSizePx } = await import('./paper-size');
  const sheet = useSheetState();
  sheet.state.colWidths.fill(80);
  sheet.state.cells[5]![0]!.value = '地点';
  sheet.state.cells[5]![1]!.value = '{{地点}}';
  sheet.state.cells[5]![1]!.binding = {
    type: 'field',
    fieldCode: 'loc',
    fieldLabel: '地点',
    fieldType: 'input_text',
  };
  sheet.state.merges.push({ r1: 5, c1: 1, r2: 5, c2: 5 }); // B–F 内容
  sheet.state.merges.push({ r1: 5, c1: 6, r2: 5, c2: 7 }); // G–H 空合并（旧逻辑会拉伸它而不是内容）
  sheet.rebuildMergeMarkers();
  sheet.state.selection = { r1: 5, c1: 0, r2: 5, c2: 5 };
  sheet.state.active = { r: 5, c: 0 };
  const pageW = Math.round(getPrintableContentSizePx(sheet.state.paper).width);
  const result = sheet.fitSelectionToPaperWidth(undefined, { expandToContent: true });
  assert.equal(result.ok, true);
  const cover = sheet.getMergeAt(5, 1);
  assert.ok(cover);
  assert.equal(cover!.c1, 1);
  let right = 0;
  for (let c = 0; c <= cover!.c2; c += 1) right += sheet.state.colWidths[c] ?? 0;
  assert.ok(Math.abs(right - pageW) <= 1, `right=${right} pageW=${pageW} c2=${cover!.c2}`);
});

test('贴红线：右侧竖向空合并挡住时拆掉并贴满', async () => {
  const { useSheetState } = await import('../composables/use-sheet-state');
  const { getPrintableContentSizePx } = await import('./paper-size');
  const sheet = useSheetState();
  sheet.state.colWidths.fill(80);
  sheet.state.cells[5]![0]!.value = '地点';
  sheet.state.cells[5]![1]!.value = '{{地点}}';
  sheet.state.cells[5]![1]!.binding = {
    type: 'field',
    fieldCode: 'loc',
    fieldLabel: '地点',
    fieldType: 'input_text',
  };
  sheet.state.merges.push({ r1: 5, c1: 1, r2: 5, c2: 5 });
  sheet.state.merges.push({ r1: 5, c1: 6, r2: 8, c2: 6 }); // G5:G8 空竖合并
  sheet.rebuildMergeMarkers();
  sheet.state.selection = { r1: 5, c1: 6, r2: 5, c2: 6 };
  sheet.state.active = { r: 5, c: 6 };
  const pageW = Math.round(getPrintableContentSizePx(sheet.state.paper).width);
  const result = sheet.fitSelectionToPaperWidth(undefined, { expandToContent: true });
  assert.equal(result.ok, true);
  const cover = sheet.getMergeAt(5, 1);
  assert.ok(cover);
  let right = 0;
  for (let c = 0; c <= cover!.c2; c += 1) right += sheet.state.colWidths[c] ?? 0;
  assert.ok(Math.abs(right - pageW) <= 1, `right=${right} pageW=${pageW} c2=${cover!.c2}`);
  assert.equal(sheet.getMergeAt(5, 6), cover);
});

test('贴红线：右侧仅空白字符仍可吸收贴满', async () => {
  const { useSheetState } = await import('../composables/use-sheet-state');
  const { getPrintableContentSizePx } = await import('./paper-size');
  const sheet = useSheetState();
  sheet.state.colWidths.fill(80);
  sheet.state.cells[5]![0]!.value = '地点';
  sheet.state.cells[5]![1]!.value = '{{地点}}';
  sheet.state.cells[5]![1]!.binding = {
    type: 'field',
    fieldCode: 'loc',
    fieldLabel: '地点',
    fieldType: 'input_text',
  };
  sheet.state.merges.push({ r1: 5, c1: 1, r2: 5, c2: 5 });
  sheet.state.cells[5]![6]!.value = '  ';
  sheet.rebuildMergeMarkers();
  sheet.state.selection = { r1: 5, c1: 6, r2: 5, c2: 6 };
  sheet.state.active = { r: 5, c: 6 };
  const pageW = Math.round(getPrintableContentSizePx(sheet.state.paper).width);
  const result = sheet.fitSelectionToPaperWidth(undefined, { expandToContent: true });
  assert.equal(result.ok, true);
  const cover = sheet.getMergeAt(5, 1);
  assert.ok(cover);
  let right = 0;
  for (let c = 0; c <= cover!.c2; c += 1) right += sheet.state.colWidths[c] ?? 0;
  assert.ok(Math.abs(right - pageW) <= 1, `right=${right} pageW=${pageW} c2=${cover!.c2}`);
});

test('expandToContent：只选主表一行也会贴齐下方紧邻子表', async () => {
  const { useSheetState } = await import('../composables/use-sheet-state');
  const { getPrintableContentSizePx } = await import('./paper-size');
  const { makeCell } = await import('../types');
  const sheet = useSheetState();
  sheet.state.colWidths.fill(60);
  sheet.state.cells[5]![0]!.value = '标题';
  sheet.state.cells[5]![1]!.value = '{{申请人}}';
  sheet.state.cells[5]![1]!.binding = {
    type: 'field',
    fieldCode: 'name',
    fieldLabel: '申请人',
    fieldType: 'input_text',
  };
  // 子表紧邻主表（中间仅空行），工具栏贴红线应一并纳入
  sheet.state.subformRegions = [
    {
      id: 'sf_adjacent',
      mode: 'single',
      displayDirection: 'row',
      showHeaders: true,
      tables: [
        {
          subformFieldId: 'items',
          subformFieldCode: 'items',
          subformLabel: '明细',
          isPrimary: true,
        },
      ],
      cells: Array.from({ length: 2 }, () => Array.from({ length: 4 }, () => makeCell())),
      rowHeights: [28, 28],
      colWidths: [40, 40, 40, 40],
      merges: [],
      anchorRow: 7,
      anchorCol: 0,
      spanRows: 2,
      spanCols: 4,
      fillPaperWidth: false,
    },
  ];
  // 仅选主表一行
  sheet.state.selection = { r1: 5, c1: 0, r2: 5, c2: 1 };
  sheet.state.active = { r: 5, c: 0 };
  const pageW = getPrintableContentSizePx(sheet.state.paper).width;
  const result = sheet.fitSelectionToPaperWidth(undefined, { expandToContent: true });
  assert.equal(result.ok, true);
  assert.equal(result.bandCount, 1);
  assert.equal(result.regionCount, 1);
  // 整表右缘贴红线（右侧空列会并入）
  const pageWRounded = Math.round(pageW);
  let right = 0;
  for (let c = 0; c < sheet.state.colWidths.length; c += 1) {
    right += sheet.state.colWidths[c] ?? 0;
    if (Math.abs(right - pageWRounded) <= 1) break;
    if (right > pageWRounded + 1) break;
  }
  assert.ok(Math.abs(right - pageWRounded) <= 1, `right=${right} pageW=${pageWRounded}`);
  // 有主表时：子表内容列独立贴红线（空 trailing 宽为 0），不再扩 span 吃空列
  const region = sheet.state.subformRegions[0]!;
  assert.equal(region.fillPaperWidth, false);
  assert.equal(region.spanCols, 4);
  let regionRight = 0;
  for (let i = 0; i < region.spanCols; i += 1) {
    regionRight += region.colWidths![i] ?? 0;
  }
  assert.ok(
    Math.abs(regionRight - pageWRounded) <= 1,
    `regionRight=${regionRight} pageW=${pageWRounded}`,
  );
});

test('铺满纸宽：一次撤销/重做完整恢复主表列宽、合并、子表和铺满带', async () => {
  const { useSheetHistory } = await import('../composables/use-sheet-history');
  const { useSheetState } = await import('../composables/use-sheet-state');
  const { makeCell } = await import('../types');
  const sheet = useSheetState();
  sheet.state.colWidths.fill(60);
  sheet.state.cells[5]![0]!.value = '主表标题';
  sheet.state.cells[5]![1]!.value = '主表内容';
  sheet.state.subformRegions = [
    {
      id: 'sf_history',
      mode: 'single',
      displayDirection: 'row',
      showHeaders: true,
      tables: [
        {
          subformFieldId: 'items',
          subformFieldCode: 'items',
          subformLabel: '明细',
          isPrimary: true,
        },
      ],
      cells: Array.from({ length: 2 }, () => Array.from({ length: 4 }, () => makeCell())),
      rowHeights: [28, 28],
      colWidths: [40, 40, 40, 40],
      merges: [],
      anchorRow: 7,
      anchorCol: 0,
      spanRows: 2,
      spanCols: 4,
      fillPaperWidth: false,
    },
  ];
  sheet.state.selection = { r1: 5, c1: 0, r2: 5, c2: 1 };
  sheet.state.active = { r: 5, c: 0 };

  const history = useSheetHistory(sheet);
  const before = JSON.stringify(sheet.cloneData());
  history.pushHistory();
  const result = sheet.fitSelectionToPaperWidth(undefined, { expandToContent: true });
  assert.equal(result.ok, true);
  const after = JSON.stringify(sheet.cloneData());
  assert.notEqual(after, before);

  assert.equal(history.undo(), true);
  assert.equal(JSON.stringify(sheet.cloneData()), before);
  assert.equal(history.redo(), true);
  assert.equal(JSON.stringify(sheet.cloneData()), after);
});

test('撤销铺宽后导出快照与重新打开保持一致', async () => {
  const { useSheetHistory } = await import('../composables/use-sheet-history');
  const { useSheetState } = await import('../composables/use-sheet-state');
  const { makeCell } = await import('../types');
  const sheet = useSheetState();
  sheet.state.colWidths.fill(72);
  sheet.state.rowHeights[5] = 96;
  sheet.state.cells[5]![0]!.value = '散落子表字段';
  sheet.state.cells[5]![0]!.binding = {
    type: 'field',
    fieldCode: 'description',
    fieldLabel: '描述',
    fieldType: 'input_text',
    subformFieldId: 'items',
  };
  sheet.state.merges = [{ r1: 6, c1: 0, r2: 6, c2: 1 }];
  sheet.state.cells[6]![0]!.merge = { rows: 1, cols: 2 };
  sheet.state.cells[6]![1]!.merge = { parent: '6:0' };
  sheet.state.subformRegions = [
    {
      id: 'undo-persist-subform',
      mode: 'single',
      displayDirection: 'row',
      showHeaders: true,
      tables: [],
      cells: [[makeCell(), makeCell()]],
      rowHeights: [96],
      colWidths: [80, 160],
      merges: [],
      anchorRow: 7,
      anchorCol: 0,
      spanRows: 1,
      spanCols: 2,
      fillPaperWidth: false,
    },
  ];
  sheet.state.fillWidthBands = [
    { id: 'undo-persist-band', r1: 5, r2: 5, c1: 0, c2: 0, colWidths: [120] },
  ];
  sheet.state.selection = { r1: 5, c1: 0, r2: 5, c2: 0 };
  sheet.state.active = { r: 5, c: 0 };

  const history = useSheetHistory(sheet);
  const before = JSON.stringify(sheet.cloneData());
  history.pushHistory();
  sheet.state.colWidths[0] = 430;
  sheet.state.merges = [];
  sheet.state.subformRegions[0]!.colWidths = [400, 300];
  sheet.state.fillWidthBands[0]!.colWidths = [430];
  assert.equal(history.undo(), true);
  assert.equal(JSON.stringify(sheet.cloneData()), before);

  // 与保存/导出的模板数据同形，重载后应保留撤销恢复的全部布局配置。
  const exported = JSON.stringify(sheet.cloneData());
  const reopened = useSheetState();
  reopened.restoreData(JSON.parse(exported));
  assert.equal(JSON.stringify(reopened.cloneData()), exported);
});

test('铺满纸宽：散落子表按行有效列宽比例贴红线，不吞尾部空列或覆盖公共列宽', async () => {
  const { useSheetState } = await import('../composables/use-sheet-state');
  const { getPrintableContentSizePx } = await import('./paper-size');
  const sheet = useSheetState();
  const originalWidths = [80, 120, 160, 236, 40];
  sheet.state.colWidths.fill(60);
  originalWidths.forEach((width, col) => (sheet.state.colWidths[col] = width));
  const fields = ['description', 'created_at', 'option', 'long_text', 'amount'];
  for (const [col, fieldCode] of fields.entries()) {
    const cell = sheet.state.cells[13]![col]!;
    cell.value = `{{${fieldCode}}}`;
    cell.style = { ...cell.style, wrap: true };
    cell.binding = {
      type: 'field',
      fieldCode,
      fieldLabel: fieldCode,
      fieldType: 'input_text',
      subformFieldId: 'items',
    };
  }
  const localWidths = [50, 100, 150, 250, 50];
  sheet.state.fillWidthBands = [
    { id: 'local-widths', r1: 13, r2: 13, c1: 0, c2: 4, colWidths: localWidths },
  ];
  const sharedWidthsBefore = [...sheet.state.colWidths];
  sheet.state.selection = { r1: 13, c1: 0, r2: 13, c2: 4 };
  sheet.state.active = { r: 13, c: 0 };

  const result = sheet.fitSelectionToPaperWidth();
  assert.equal(result.ok, true);
  const rowBand = sheet.state.fillWidthBands.find((band) => band.r1 === 13 && band.r2 === 13);
  assert.ok(rowBand, '应保留该行独立宽度配置');
  const expectedWidth = Math.round(getPrintableContentSizePx(sheet.state.paper).width);
  const fittedWidths = rowBand.colWidths.slice(0, fields.length);
  assert.equal(
    fittedWidths.reduce((sum, width) => sum + width, 0),
    expectedWidth,
  );
  for (let col = 0; col < fields.length; col += 1) {
    const actualRatio = fittedWidths[col]! / expectedWidth;
    const expectedRatio = localWidths[col]! / localWidths.reduce((sum, width) => sum + width, 0);
    assert.ok(
      Math.abs(actualRatio - expectedRatio) < 0.003,
      `column ${col} ratio was not preserved`,
    );
    assert.equal(sheet.state.cells[13]![col]!.style.wrap, true);
    assert.equal(sheet.state.cells[13]![col]!.binding?.type, 'field');
  }
  assert.deepEqual(sheet.state.colWidths, sharedWidthsBefore, '散落行铺宽不应改公共列宽');
  assert.equal(sheet.state.cells[13]![5]!.merge, null, '不得吞并末尾空列');
  assert.equal(
    sheet.state.merges.some((merge) => merge.r1 === 13),
    false,
  );
});

test('混合主表与散落子表选区铺宽：子表行保留本行比例，不回退到公共列宽', async () => {
  const { useSheetState } = await import('../composables/use-sheet-state');
  const { getPrintableContentSizePx } = await import('./paper-size');
  const sheet = useSheetState();
  const sourceWidths = [80, 120, 160, 236, 40];
  sheet.state.colWidths.fill(60);
  sourceWidths.forEach((width, col) => (sheet.state.colWidths[col] = width));

  const mainCell = sheet.state.cells[10]![0]!;
  mainCell.value = '{{department}}';
  mainCell.binding = {
    type: 'field',
    fieldCode: 'department',
    fieldLabel: '部门',
    fieldType: 'input_text',
  };

  for (const [col, fieldCode] of [
    'description',
    'created_at',
    'option',
    'long_text',
    'amount',
  ].entries()) {
    const cell = sheet.state.cells[13]![col]!;
    cell.value = `{{${fieldCode}}}`;
    cell.style = { ...cell.style, wrap: true };
    cell.binding = {
      type: 'field',
      fieldCode,
      fieldLabel: fieldCode,
      fieldType: 'input_text',
      subformFieldId: 'items',
    };
  }
  sheet.state.fillWidthBands = [
    { id: 'scatter-source-ratio', r1: 13, r2: 13, c1: 0, c2: 4, colWidths: [...sourceWidths] },
  ];
  sheet.state.selection = { r1: 10, c1: 0, r2: 13, c2: 4 };
  sheet.state.active = { r: 10, c: 0 };

  const result = sheet.fitSelectionToPaperWidth(undefined, { expandToContent: true });
  assert.equal(result.ok, true);
  const rowBand = sheet.state.fillWidthBands.find((band) => band.r1 <= 13 && band.r2 >= 13);
  assert.ok(rowBand, '散落子表行的局部宽度带必须保留');
  const fitted = rowBand.colWidths.slice(0, sourceWidths.length);
  const fittedTotal = fitted.reduce((sum, width) => sum + width, 0);
  const expectedTotal = Math.round(getPrintableContentSizePx(sheet.state.paper).width);
  assert.equal(fittedTotal, expectedTotal);
  for (let col = 0; col < sourceWidths.length; col += 1) {
    assert.ok(
      Math.abs(fitted[col]! / fittedTotal - sourceWidths[col]! / 636) < 0.003,
      `column ${col} local ratio should be retained`,
    );
  }
  assert.equal(sheet.state.cells[13]![5]!.merge, null, '铺宽不得吞并末尾空列');
});

test('子表独立列宽行按指针坐标命中实际显示列，而非主表共用列坐标', async () => {
  const { makeCell } = await import('../types');
  const { pointToGridCell } = await import('./sheet-cell-layout');
  const colWidths = [100, 100, 100, 100, 100];
  const cells = Array.from({ length: 5 }, () => Array.from({ length: 5 }, () => makeCell()));
  const region = {
    id: 'hit-test-region',
    mode: 'single' as const,
    displayDirection: 'row' as const,
    showHeaders: true,
    tables: [],
    cells: [
      [makeCell(), makeCell()],
      [makeCell(), makeCell()],
    ],
    rowHeights: [20, 20],
    colWidths: [30, 80],
    merges: [],
    anchorRow: 2,
    anchorCol: 1,
    spanRows: 2,
    spanCols: 2,
  };
  const ctx = {
    cells,
    merges: [],
    subformRegions: [region],
    looseSideLabels: [],
    colWidths,
    fillWidthBands: [],
    xOfSharedCol: (c: number) => colWidths.slice(0, c).reduce((sum, width) => sum + width, 0),
    fastSumSharedCols: (c1: number, c2: number) =>
      colWidths.slice(c1, c2 + 1).reduce((sum, width) => sum + width, 0),
  };

  // 第 3 行子表从 x=100 开始；第 2 个子表列实际起于 x=130，主表列线却在 x=200。
  assert.deepEqual(pointToGridCell(ctx, [20, 20, 20, 20, 20], 150, 50, 5, 5), { r: 2, c: 2 });
  assert.deepEqual(pointToGridCell(ctx, [20, 20, 20, 20, 20], 215, 50, 5, 5), { r: 2, c: 3 });
});

test('整表子表落点校验会挡住主表内容/格式/合并，移动时只忽略自身旧格', async () => {
  const { makeCell } = await import('../types');
  const { findSubformPlacementConflict } = await import('./subform-region-core');
  const cells = Array.from({ length: 5 }, () => Array.from({ length: 5 }, () => makeCell()));
  const target = { r1: 1, c1: 1, r2: 2, c2: 2 };
  const merges = [{ r1: 1, c1: 1, r2: 1, c2: 2 }];

  assert.deepEqual(findSubformPlacementConflict(cells, [], target), null);
  assert.deepEqual(findSubformPlacementConflict(cells, merges, target), { r: 1, c: 1 });

  cells[2]![2]!.value = '主表内容';
  assert.deepEqual(findSubformPlacementConflict(cells, [], target), { r: 2, c: 2 });
  const source = { r1: 2, c1: 2, r2: 3, c2: 3 };
  assert.deepEqual(findSubformPlacementConflict(cells, [], target, source), null);
  cells[1]![1]!.style.border = { bottom: true };
  assert.deepEqual(findSubformPlacementConflict(cells, [], target, source), { r: 1, c: 1 });
});

test('铺满散落子表无局部宽度带时按公共列当前比例缩放到红线', async () => {
  const { useSheetState } = await import('../composables/use-sheet-state');
  const { getPrintableContentSizePx } = await import('./paper-size');
  const sheet = useSheetState();
  sheet.state.colWidths.fill(60);
  const sourceWidths = [80, 120, 160, 236, 40];
  sourceWidths.forEach((width, col) => (sheet.state.colWidths[col] = width));
  for (const [col, fieldCode] of ['a', 'b', 'c', 'd', 'e'].entries()) {
    const cell = sheet.state.cells[17]![col]!;
    cell.binding = {
      type: 'field',
      fieldCode,
      fieldLabel: fieldCode,
      fieldType: 'input_text',
      subformFieldId: 'items',
    };
  }
  const sharedBefore = [...sheet.state.colWidths];
  sheet.state.selection = { r1: 17, c1: 0, r2: 17, c2: 4 };
  sheet.state.active = { r: 17, c: 0 };
  assert.equal(sheet.fitSelectionToPaperWidth().ok, true);

  const band = sheet.state.fillWidthBands.find(
    (candidate) => candidate.r1 === 17 && candidate.r2 === 17,
  );
  assert.ok(band);
  const target = Math.round(getPrintableContentSizePx(sheet.state.paper).width);
  const fitted = band.colWidths.slice(0, sourceWidths.length);
  assert.equal(
    fitted.reduce((sum, width) => sum + width, 0),
    target,
  );
  for (let col = 0; col < sourceWidths.length; col += 1) {
    assert.ok(
      Math.abs(fitted[col]! / target - sourceWidths[col]! / 636) < 0.003,
      `column ${col} ratio was not preserved`,
    );
  }
  assert.deepEqual(sheet.state.colWidths, sharedBefore);
  assert.equal(sheet.state.cells[17]![5]!.merge, null);
});

test('主表和子表按内容估宽只改列宽，不清除手工换行或重置其他行高', async () => {
  const originalDocument = globalThis.document;
  Object.assign(globalThis, {
    document: {
      createElement: () => ({
        getContext: () => ({ measureText: (text: string) => ({ width: text.length * 24 }) }),
      }),
    },
  });

  try {
    const { useSheetState } = await import('../composables/use-sheet-state');
    const sheet = useSheetState();
    const wrapped = sheet.state.cells[4]![0]!;
    wrapped.value = '一段需要自动换行的长文本';
    wrapped.style = { ...wrapped.style, wrap: true };
    sheet.state.cells[24]![0]!.value = '主表估宽的目标文本';
    sheet.state.rowHeights[4] = 88;
    sheet.state.rowHeights[7] = 72;
    sheet.state.fillWidthBands = [
      {
        id: 'unselected-loose-subform',
        r1: 26,
        r2: 26,
        c1: 0,
        c2: 4,
        colWidths: [80, 120, 160, 236, 63],
      },
    ];
    const unrelatedBand = {
      ...sheet.state.fillWidthBands[0]!,
      colWidths: [...sheet.state.fillWidthBands[0]!.colWidths],
    };

    sheet.autoFitColWidth([0]);
    const region = {
      id: 'wrap-regression',
      anchorRow: 4,
      anchorCol: 0,
      spanRows: 1,
      spanCols: 1,
      cells: [[wrapped]],
      rowHeights: [88],
      colWidths: [100],
    } as any;
    sheet.autoFitRegionColWidths(region);

    assert.equal(wrapped.style.wrap, true);
    assert.equal(sheet.state.rowHeights[4], 88);
    assert.equal(sheet.state.rowHeights[7], 72);
    assert.deepEqual(sheet.state.fillWidthBands[0], unrelatedBand);
    assert.ok(sheet.state.colWidths[0]! > 100);
    assert.ok(region.colWidths[0]! > 100);
  } finally {
    Object.assign(globalThis, { document: originalDocument });
  }
});

test('全选估宽同时处理主表、多个整表子表和散落局部宽度，单选不改其他区域', async () => {
  const originalDocument = globalThis.document;
  Object.assign(globalThis, {
    document: {
      createElement: () => ({
        getContext: () => ({ measureText: (text: string) => ({ width: text.length * 12 }) }),
      }),
    },
  });

  try {
    const { useSheetState } = await import('../composables/use-sheet-state');
    const { makeCell } = await import('../types');
    const sheet = useSheetState();
    sheet.state.colWidths.fill(60);
    sheet.state.cells[1]![0]!.value = '主表字段内容';
    sheet.state.cells[11]![3]!.value = '散落子表字段内容';
    sheet.state.fillWidthBands = [{ id: 'loose', r1: 11, r2: 11, c1: 3, c2: 3, colWidths: [60] }];
    const makeRegion = (id: string, row: number, col: number, value: string) => {
      const cell = makeCell();
      cell.value = value;
      return {
        id,
        mode: 'single',
        displayDirection: 'row',
        showHeaders: true,
        tables: [],
        cells: [[cell]],
        rowHeights: [28],
        colWidths: [60],
        merges: [],
        anchorRow: row,
        anchorCol: col,
        spanRows: 1,
        spanCols: 1,
        fillPaperWidth: false,
      } as any;
    };
    const first = makeRegion('first', 4, 1, '第一个子表的字段');
    const second = makeRegion('second', 7, 2, '第二个子表的字段');
    sheet.state.subformRegions = [first, second];
    sheet.state.selection = { r1: 0, c1: 0, r2: 49, c2: 19 };
    sheet.autoFitSelectionColWidths();

    assert.ok(sheet.state.colWidths[0]! > 60);
    assert.ok(first.colWidths[0] > 60);
    assert.ok(second.colWidths[0] > 60);
    assert.ok(sheet.state.fillWidthBands[0]!.colWidths[0]! > 60);
    const mainWidth = sheet.state.colWidths[0];
    const secondWidth = second.colWidths[0];
    const looseWidth = sheet.state.fillWidthBands[0]!.colWidths[0];

    first.cells[0][0].value = '第一个子表新增更长的字段内容';
    sheet.state.selection = { r1: 4, c1: 1, r2: 4, c2: 1 };
    sheet.autoFitSelectionColWidths();
    assert.ok(first.colWidths[0] > 60);
    assert.equal(sheet.state.colWidths[0], mainWidth);
    assert.equal(second.colWidths[0], secondWidth);
    assert.equal(sheet.state.fillWidthBands[0]!.colWidths[0], looseWidth);
  } finally {
    Object.assign(globalThis, { document: originalDocument });
  }
});

test('估宽无变化时不增加撤销点，也不清除重做记录', async () => {
  const { useSheetState } = await import('../composables/use-sheet-state');
  const { useSheetHistory } = await import('../composables/use-sheet-history');
  const sheet = useSheetState();
  const history = useSheetHistory(sheet);
  assert.equal(
    history.runWithHistory(() => {
      sheet.state.colWidths[0] = 144;
    }),
    true,
  );
  assert.equal(history.undo(), true);
  assert.equal(history.canRedo.value, true);
  assert.equal(
    history.runWithHistory(() => sheet.autoFitSelectionColWidths()),
    false,
  );
  assert.equal(history.canRedo.value, true);
  assert.equal(history.redo(), true);
  assert.equal(sheet.state.colWidths[0], 144);
});

test('expandToContent：子表仅内容列贴红线，空 trailing 不分宽', async () => {
  const { useSheetState } = await import('../composables/use-sheet-state');
  const { getPrintableContentSizePx } = await import('./paper-size');
  const { makeCell } = await import('../types');
  const sheet = useSheetState();
  sheet.state.colWidths.fill(48);
  sheet.state.cells[3]![0]!.value = '主表';
  sheet.state.cells[3]![1]!.binding = {
    type: 'field',
    fieldCode: 'title',
    fieldLabel: '标题',
    fieldType: 'input_text',
  };
  const header = Array.from({ length: 7 }, () => makeCell());
  const data = Array.from({ length: 7 }, () => makeCell());
  header[0]!.value = '内容';
  header[1]!.value = '确认人';
  header[2]!.value = '备注';
  data[0]!.binding = {
    type: 'field',
    fieldCode: 'c',
    fieldLabel: '内容',
    fieldType: 'input_text',
    subformFieldId: 'note',
  };
  data[1]!.binding = {
    type: 'field',
    fieldCode: 'p',
    fieldLabel: '确认人',
    fieldType: 'input_text',
    subformFieldId: 'note',
  };
  data[2]!.binding = {
    type: 'field',
    fieldCode: 'r',
    fieldLabel: '备注',
    fieldType: 'input_text',
    subformFieldId: 'note',
  };
  sheet.state.subformRegions = [
    {
      id: 'sf_trim',
      mode: 'single',
      displayDirection: 'row',
      showHeaders: true,
      tables: [
        {
          subformFieldId: 'note',
          subformFieldCode: 'note',
          subformLabel: '备注',
          isPrimary: true,
        },
      ],
      cells: [header, data],
      rowHeights: [28, 28],
      colWidths: [40, 40, 40, 40, 40, 40, 40],
      merges: [],
      anchorRow: 5,
      anchorCol: 0,
      spanRows: 2,
      spanCols: 7,
      fillPaperWidth: false,
    },
  ];
  sheet.state.selection = {
    r1: 0,
    c1: 0,
    r2: 40,
    c2: 20,
  };
  sheet.state.active = { r: 3, c: 0 };
  const pageW = Math.round(getPrintableContentSizePx(sheet.state.paper).width);
  const beforeContent = (sheet.state.subformRegions[0]!.colWidths ?? [])
    .slice(0, 3)
    .reduce((a, b) => a + (b || 0), 0);
  const result = sheet.fitSelectionToPaperWidth(undefined, { expandToContent: true });
  assert.equal(result.ok, true);
  const region = sheet.state.subformRegions[0]!;
  assert.equal(region.spanCols, 7);
  const contentSum = (region.colWidths ?? []).slice(0, 3).reduce((a, b) => a + (b || 0), 0);
  assert.ok(contentSum > beforeContent, `contentSum=${contentSum} before=${beforeContent}`);
  assert.ok(Math.abs(contentSum - pageW) <= 1, `contentSum=${contentSum} pageW=${pageW}`);
  for (let i = 3; i < 7; i += 1) {
    assert.equal(region.colWidths![i], 0, `trailing col ${i} should be 0`);
  }
});

test('历史铺满带遇到纯图片行会切段，编辑器和预览保持原列宽', async () => {
  const { makeCell } = await import('../types');
  const { isImageOnlyLayoutRow, splitFillWidthBandAroundImageRows } = await import(
    './image-fill-slot'
  );
  const cells = Array.from({ length: 5 }, () => Array.from({ length: 4 }, () => makeCell()));
  cells[1]![1]!.binding = {
    type: 'static_image',
    dataUrl: 'data:image/png;base64,image',
    imageConfig: { maxWidthPercent: 100, maxHeightPx: 9999, objectFit: 'cover' },
  };
  cells[1]![1]!.merge = { rows: 2, cols: 2 };
  cells[2]![1]!.merge = { parent: '1:1' };
  cells[2]![2]!.merge = { parent: '1:1' };
  assert.equal(isImageOnlyLayoutRow(cells, 1, 0, 3), true);
  assert.equal(isImageOnlyLayoutRow(cells, 2, 0, 3), true);
  cells[2]![0]!.value = '标题';
  assert.equal(isImageOnlyLayoutRow(cells, 2, 0, 3), false);
  const bands = splitFillWidthBandAroundImageRows(cells, {
    id: 'legacy',
    r1: 0,
    r2: 4,
    c1: 0,
    c2: 3,
    colWidths: [80, 80, 80, 80],
  });
  assert.deepEqual(
    bands.map((b) => [b.r1, b.r2]),
    [
      [0, 0],
      [2, 4],
    ],
  );
});

test('字段图片选区也不参与铺满纸宽', async () => {
  const { useSheetState } = await import('../composables/use-sheet-state');
  const sheet = useSheetState();
  sheet.state.cells[21]![2]!.binding = {
    type: 'field',
    fieldCode: 'photo',
    fieldLabel: '照片',
    fieldType: 'image_upload',
    imageConfig: { maxWidthPercent: 100, maxHeightPx: 200, objectFit: 'contain' },
  };
  sheet.state.selection = { r1: 21, c1: 2, r2: 21, c2: 2 };
  sheet.state.active = { r: 21, c: 2 };
  const before = [...sheet.state.colWidths];
  const result = sheet.fitSelectionToPaperWidth(undefined, { expandToContent: true });
  assert.equal(result.ok, false);
  assert.equal(result.reason, 'image-only');
  assert.deepEqual(sheet.state.colWidths, before);
});

test('跨页合并：本页裁剪 rowspan，续页生成虚拟锚点避免左列丢失', async () => {
  const { buildMergeMap, resolveMergeOnPage } = await import('./preview-page-geometry');
  const merges = [{ r1: 10, c1: 0, r2: 19, c2: 0 }];
  const map = buildMergeMap(merges, 30, 4);

  // 第 1 页只到 14：锚点 rowspan 裁到 5，不再按整段 10 行撑破纸面
  const page1 = [10, 11, 12, 13, 14];
  const p1Anchor = resolveMergeOnPage(10, 0, map, page1);
  assert.equal(p1Anchor.skip, false);
  assert.equal(p1Anchor.rowspan, 5);
  assert.equal(p1Anchor.colspan, 1);
  assert.equal(resolveMergeOnPage(12, 0, map, page1).skip, true);

  // 第 2 页从 15 续：原锚点不在本页，15:0 应成为续页锚点并带上原内容坐标
  const page2 = [15, 16, 17, 18, 19];
  const p2Cont = resolveMergeOnPage(15, 0, map, page2);
  assert.equal(p2Cont.skip, false);
  assert.equal(p2Cont.rowspan, 5);
  assert.equal(p2Cont.anchorR, 10);
  assert.equal(p2Cont.anchorC, 0);
  assert.equal(resolveMergeOnPage(17, 0, map, page2).skip, true);

  // 续页若先注入表头再跟数据：rowspan 只数合并区内的本页行
  const page2WithHeader = [8, 15, 16, 17];
  const p2h = resolveMergeOnPage(15, 0, map, page2WithHeader);
  assert.equal(p2h.skip, false);
  assert.equal(p2h.rowspan, 3);
});

test('铺满图合并块：可识别多行 static_image 起始行', async () => {
  const { buildMergeMap, findFillImageMergeBlockAt } = await import('./preview-page-geometry');
  const { makeCell } = await import('../types');
  const merges = [{ r1: 5, c1: 0, r2: 8, c2: 2 }];
  const map = buildMergeMap(merges, 20, 5);
  const cells = Array.from({ length: 12 }, () => Array.from({ length: 5 }, () => makeCell()));
  const anchor = cells[5]![0]!;
  anchor.binding = {
    type: 'static_image',
    dataUrl: 'data:image/png;base64,xx',
    imageConfig: { maxWidthPercent: 100, maxHeightPx: 9999, objectFit: 'cover' },
  };
  anchor.merge = { rows: 4, cols: 3 };
  const block = findFillImageMergeBlockAt(5, 4, cells, map);
  assert.ok(block);
  assert.equal(block!.r1, 5);
  assert.equal(block!.r2, 8);
  assert.equal(findFillImageMergeBlockAt(6, 4, cells, map), null);
});

test('跨页铺满图切片：offset 是本页之前行高之和', async () => {
  const { computeFillImageSlice } = await import('./preview-page-geometry');
  const merge = { r1: 5, c1: 0, r2: 8, c2: 2 };
  const heights = [40, 40, 40, 80];
  const rowHAt = (r: number) => heights[r - 5] ?? 24;
  const page1 = computeFillImageSlice(merge, 5, 2, [5, 6], rowHAt);
  assert.equal(page1.totalH, 200);
  assert.equal(page1.fragmentH, 80);
  assert.equal(page1.offsetY, 0);
  const page2 = computeFillImageSlice(merge, 7, 2, [7, 8], rowHAt);
  assert.equal(page2.totalH, 200);
  assert.equal(page2.fragmentH, 120);
  assert.equal(page2.offsetY, 80);
});

test('findLastUsedRow：多行图片合并算到尾行，避免预览截断', async () => {
  const { findLastUsedRow } = await import('./preview-page-geometry');
  const { makeCell } = await import('../types');
  const cells = Array.from({ length: 20 }, () => Array.from({ length: 4 }, () => makeCell()));
  // 子表占 0..9，下方图片合并 10..14
  cells[10]![1]!.binding = {
    type: 'static_image',
    dataUrl: 'data:image/png;base64,aa',
    imageConfig: { maxWidthPercent: 100, maxHeightPx: 9999, objectFit: 'cover' },
  };
  cells[10]![1]!.merge = { rows: 5, cols: 2 };
  for (let r = 11; r <= 14; r += 1) {
    cells[r]![1]!.merge = { parent: '10:1' };
    cells[r]![2]!.merge = { parent: '10:1' };
  }
  cells[10]![2]!.merge = { parent: '10:1' };

  // 旧逻辑只看到锚点行 10；新逻辑必须到 14
  assert.equal(findLastUsedRow(cells), 14);
  assert.equal(findLastUsedRow(cells, [{ r1: 10, c1: 1, r2: 14, c2: 2 }]), 14);
});

test('findLastUsedRow：烘焙 previewMedia 也算有内容', async () => {
  const { findLastUsedRow } = await import('./preview-page-geometry');
  const { makeCell } = await import('../types');
  const cells = Array.from({ length: 8 }, () => Array.from({ length: 3 }, () => makeCell()));
  cells[5]![0]!.previewMedia = { imageUrl: 'https://example.com/a.png' };
  assert.equal(findLastUsedRow(cells), 5);
});

test('formatImageUpload 多图不返回 gallery HTML 文本', async () => {
  const { formatPrintValue } = await import('./print-value-formatter');
  const result = formatPrintValue(
    'img',
    [{ url: 'https://example.com/1.png' }, { url: 'https://example.com/2.png' }],
    { fieldMap: new Map() },
    'image_upload',
  );
  assert.equal(result.isHtml, false);
  assert.ok(!(result.text || '').includes('print-image-gallery'));
  assert.equal(result.imageUrls?.length, 2);
});

test('resolvePaintColWidths：identity 不静默 shrink，fill 才拉到目标宽', async () => {
  const { resolvePaintColWidths } = await import('./preview-page-geometry');
  const raw = [100, 100, 100];
  const identity = resolvePaintColWidths(raw, 200, 'identity');
  assert.deepEqual(identity, [100, 100, 100]);
  const filled = resolvePaintColWidths(raw, 450, 'fill');
  assert.equal(
    filled.reduce((a, b) => a + b, 0),
    450,
  );
  assert.notDeepEqual(filled, raw);
});

test('快捷子表估宽不把合并多出来的空列撑开', async () => {
  const originalDocument = globalThis.document;
  Object.assign(globalThis, {
    document: {
      createElement: () => ({
        getContext: () => ({ measureText: (text: string) => ({ width: text.length * 10 }) }),
      }),
    },
  });
  try {
    const { useSheetState } = await import('../composables/use-sheet-state');
    const { makeCell } = await import('../types');
    const sheet = useSheetState();
    const header = makeCell();
    header.value = '备注';
    header.merge = { rows: 1, cols: 6 };
    const bodyA = makeCell();
    bodyA.binding = {
      type: 'field',
      fieldCode: 'content',
      fieldLabel: '内容',
      subformFieldId: 'sf1',
    };
    const bodyB = makeCell();
    bodyB.binding = {
      type: 'field',
      fieldCode: 'confirm',
      fieldLabel: '确认人',
      subformFieldId: 'sf1',
    };
    const bodyC = makeCell();
    bodyC.binding = {
      type: 'field',
      fieldCode: 'note',
      fieldLabel: '备注',
      subformFieldId: 'sf1',
    };
    const empty = () => makeCell();
    const region = {
      id: 'nested-shortcut',
      mode: 'single',
      displayDirection: 'row',
      showHeaders: true,
      tables: [],
      cells: [
        [header, empty(), empty(), empty(), empty(), empty()],
        [bodyA, bodyB, bodyC, empty(), empty(), empty()],
      ],
      rowHeights: [28, 28],
      colWidths: [80, 80, 80, 80, 80, 80],
      merges: [{ r1: 0, c1: 0, r2: 0, c2: 5 }],
      anchorRow: 10,
      anchorCol: 1,
      spanRows: 2,
      spanCols: 6,
      fillPaperWidth: false,
    } as any;
    sheet.autoFitRegionColWidths(region);
    assert.ok(region.colWidths[0]! > 0);
    assert.ok(region.colWidths[1]! > 0);
    assert.ok(region.colWidths[2]! > 0);
    assert.equal(region.colWidths[3], 0);
    assert.equal(region.colWidths[4], 0);
    assert.equal(region.colWidths[5], 0);
  } finally {
    Object.assign(globalThis, { document: originalDocument });
  }
});

test('resolveBandPaintSpan：保留完整 region 列宽，不因尾列空内容缩短', async () => {
  const { resolveBandPaintSpan } = await import('./preview-page-geometry');
  const painted = resolveBandPaintSpan({
    anchorCol: 1,
    spanCols: 4,
    regionColWidths: [80, 120, 60, 40],
  });
  assert.equal(painted.anchorCol, 1);
  assert.equal(painted.spanCols, 4);
  assert.deepEqual(painted.regionColWidths, [80, 120, 60, 40]);
});

test('resolveBandPaintSpan：估宽收成 0 的尾列不再画成空表头', async () => {
  const { resolveBandPaintSpan } = await import('./preview-page-geometry');
  const painted = resolveBandPaintSpan({
    anchorCol: 1,
    spanCols: 6,
    regionColWidths: [90, 80, 70, 0, 0, 0],
  });
  assert.equal(painted.spanCols, 3);
  assert.deepEqual(painted.regionColWidths, [90, 80, 70]);
});

test('可打印正文宽 mm 与 rounded printablePx 同源', async () => {
  const { getPrintableContentSizePx } = await import('./paper-size');
  const { pxToMm } = await import('./preview-page-geometry');
  const paper = {
    type: 'A4' as const,
    orientation: 'portrait' as const,
    margins: { top: 19.1, bottom: 19.1, left: 17.8, right: 17.8 },
  };
  const printablePx = getPrintableContentSizePx(paper).width;
  const fromPx = Number(pxToMm(printablePx).toFixed(4));
  const rawMm = 210 - 17.8 - 17.8;
  // rounded px 再转回 mm，应接近 rawMm，且与预览 printableContentWidthMm 公式一致
  assert.ok(Math.abs(fromPx - rawMm) < 0.05);
  assert.equal(fromPx, Number(pxToMm(Math.round(rawMm * (96 / 25.4))).toFixed(4)));
});

test('贴红线：子表按锚列左缘贴满（侧栏「栏」已下线，不再按侧栏视觉左缘）', async () => {
  const { useSheetState } = await import('../composables/use-sheet-state');
  const { getPrintableContentSizePx } = await import('./paper-size');
  const { makeCell } = await import('../types');
  const sheet = useSheetState();
  sheet.state.colWidths.fill(70);
  sheet.state.cells[2]![1]!.value = '标题';
  sheet.state.cells[2]![1]!.binding = {
    type: 'field',
    fieldCode: 'title',
    fieldLabel: '标题',
    fieldType: 'input_text',
  };
  sheet.state.merges.push({ r1: 2, c1: 1, r2: 2, c2: 5 });
  const header = Array.from({ length: 4 }, () => makeCell());
  const data = Array.from({ length: 4 }, () => makeCell());
  header[0]!.value = '工序';
  header[1]!.value = '名称';
  data[0]!.binding = {
    type: 'field',
    fieldCode: 'code',
    fieldLabel: '工序',
    fieldType: 'input_text',
    subformFieldId: 'route',
  };
  data[1]!.binding = {
    type: 'field',
    fieldCode: 'name',
    fieldLabel: '名称',
    fieldType: 'input_text',
    subformFieldId: 'route',
  };
  sheet.state.subformRegions = [
    {
      id: 'sf_side',
      mode: 'single',
      displayDirection: 'row',
      showHeaders: true,
      tables: [
        {
          subformFieldId: 'route',
          subformFieldCode: 'route',
          subformLabel: '工艺路线',
          isPrimary: true,
        },
      ],
      cells: [header, data],
      rowHeights: [28, 28],
      colWidths: [50, 50, 50, 50],
      merges: [],
      anchorRow: 4,
      anchorCol: 1,
      spanRows: 2,
      spanCols: 4,
      fillPaperWidth: false,
    },
  ];
  sheet.rebuildMergeMarkers();
  sheet.state.selection = { r1: 2, c1: 0, r2: 5, c2: 5 };
  sheet.state.active = { r: 2, c: 0 };
  const pageW = Math.round(getPrintableContentSizePx(sheet.state.paper).width);
  const result = sheet.fitSelectionToPaperWidth(undefined, { expandToContent: true });
  assert.equal(result.ok, true);
  assert.equal(result.regionCount, 1);
  const region = sheet.state.subformRegions[0]!;
  const target = pageW - 70; // anchorCol=1，共用列宽 70
  const contentSum = (region.colWidths ?? []).reduce((a, b) => a + (b || 0), 0);
  assert.ok(
    Math.abs(contentSum - target) <= 1,
    `contentSum=${contentSum} target=${target} pageW=${pageW}`,
  );
});

test('贴红线：图片行不自动并入右侧空列（保持用户合并范围）', async () => {
  const { useSheetState } = await import('../composables/use-sheet-state');
  const sheet = useSheetState();
  sheet.state.colWidths.fill(70);
  sheet.state.cells[1]![0]!.value = '名称';
  sheet.state.cells[1]![1]!.value = '{{产品名称}}';
  sheet.state.cells[1]![1]!.binding = {
    type: 'field',
    fieldCode: 'name',
    fieldLabel: '产品名称',
    fieldType: 'input_text',
  };
  sheet.state.merges.push({ r1: 1, c1: 1, r2: 1, c2: 5 });
  sheet.state.cells[3]![0]!.value = '{{产品图片}}';
  sheet.state.cells[3]![0]!.binding = {
    type: 'field',
    fieldCode: 'product_image',
    fieldLabel: '产品图片',
    fieldType: 'image_upload',
  };
  sheet.state.merges.push({ r1: 3, c1: 0, r2: 3, c2: 5 });
  sheet.rebuildMergeMarkers();
  sheet.state.selection = { r1: 1, c1: 0, r2: 3, c2: 8 };
  sheet.state.active = { r: 1, c: 0 };
  const result = sheet.fitSelectionToPaperWidth(undefined, { expandToContent: true });
  assert.equal(result.ok, true);
  const imageMerge = sheet.getMergeAt(3, 0);
  assert.ok(imageMerge, 'image merge should exist');
  assert.equal(imageMerge!.c1, 0);
  assert.equal(imageMerge!.c2, 5, 'image merge must not auto-stretch to red line');
});

test('插入单元格左移/上移按菜单方向让位，删除相反方向从另一侧补位', async () => {
  const sheet = await makeSheet();
  const row = 23;
  sheet.state.cells[row]![0]!.value = 'A24';
  sheet.state.cells[row]![1]!.value = 'B24';
  sheet.state.cells[row]![2]!.value = 'C24';
  sheet.state.cells[22]![1]!.value = 'B23';
  sheet.state.cells[24]![1]!.value = 'B25';

  assert.equal(sheet.insertCellsShiftLeft(row, row, 1, 1), true);
  assert.equal(sheet.state.cells[row]![0]!.value, 'B24');
  assert.equal(sheet.state.cells[row]![1]!.value, '');
  assert.equal(sheet.state.cells[row]![2]!.value, 'C24');

  sheet.state.cells[row]![0]!.value = 'A24';
  sheet.state.cells[row]![1]!.value = 'B24';
  sheet.state.cells[row]![2]!.value = 'C24';
  assert.equal(sheet.insertCellsShiftUp(1, 1, row, row), true);
  assert.equal(sheet.state.cells[row - 1]![1]!.value, 'B24');
  assert.equal(sheet.state.cells[row]![1]!.value, '');
  assert.equal(sheet.state.cells[row + 1]![1]!.value, 'B25');

  sheet.state.cells[row]![0]!.value = 'A24';
  sheet.state.cells[row]![1]!.value = 'B24';
  sheet.state.cells[row]![2]!.value = 'C24';
  assert.equal(sheet.deleteCellsShiftRight(row, row, 1, 1), true);
  assert.equal(sheet.state.cells[row]![0]!.value, '');
  assert.equal(sheet.state.cells[row]![1]!.value, 'A24');
  assert.equal(sheet.state.cells[row]![2]!.value, 'C24');

  sheet.state.cells[row - 2]![1]!.value = '';
  sheet.state.cells[row - 1]![1]!.value = 'B23';
  sheet.state.cells[row]![1]!.value = 'B24';
  sheet.state.cells[row + 1]![1]!.value = 'B25';
  assert.equal(sheet.deleteCellsShiftDown(1, 1, row, row), true);
  assert.equal(sheet.state.cells[row - 1]![1]!.value, '');
  assert.equal(sheet.state.cells[row]![1]!.value, 'B23');
  assert.equal(sheet.state.cells[row + 1]![1]!.value, 'B25');
});

test('主表删列保留列号重叠但不在选区行内的子表字段', async () => {
  const sheet = await makeSheet();
  const { makeCell } = await import('../types');
  const header = makeCell();
  header.value = '确认情况';
  const body = makeCell();
  body.value = '已确认';
  sheet.state.subformRegions.push({
    id: 'remark',
    mode: 'single',
    displayDirection: 'row',
    showHeaders: true,
    tables: [],
    cells: [
      [makeCell(), header, makeCell(), makeCell()],
      [makeCell(), body, makeCell(), makeCell()],
    ],
    rowHeights: [24, 24],
    colWidths: [80, 80, 80, 80],
    merges: [],
    anchorRow: 0,
    anchorCol: 0,
    spanRows: 2,
    spanCols: 4,
  });
  sheet.state.cells[0]![1]!.value = '确认情况';
  sheet.state.cells[23]![1]!.value = 'B24';
  sheet.state.cells[23]![2]!.value = 'C24';

  sheet.deleteCols(1, 1, { preserveSubformFields: true });

  assert.equal(sheet.state.subformRegions[0]!.spanCols, 4);
  assert.equal(sheet.state.subformRegions[0]!.cells[0]![1]!.value, '确认情况');
  assert.equal(sheet.state.cells[0]![1]!.value, '确认情况');
  assert.equal(sheet.state.cells[23]![1]!.value, 'C24');
});
