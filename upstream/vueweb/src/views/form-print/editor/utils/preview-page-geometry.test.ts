import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
  cellNeedsMeasuredContentHeight,
  collectMaxRowHeights,
  collectMaxRowLineHeights,
  estimateTextLines,
  getCollapsedRowVerticalBorderOverheadPx,
  measurePreviewSliceBudget,
  previewLineHeightPx,
  resolveMeasuredPreviewRowHeight,
  resolvePreviewRowLineHeightPx,
  resolvePreviewRowMeasuredCellHeight,
  rowNeedsMeasuredContentHeight,
  shouldCommitPreviewPage,
  shouldMovePreviewRowToNextPage,
  sliceRowAcrossPages,
  textForHeightEstimate,
} from './preview-page-geometry';
import { removeDuplicateTopBorder } from './preview-cell-style';
import { getPreviewPaginationBodyHeightPx, getPrintableContentSizePx } from './paper-size';

test('预览分页正文高度只扣纸张上下边距，不重复扣页眉页脚和页码区域', () => {
  const paper = {
    type: 'custom',
    orientation: 'portrait',
    customWidth: 210,
    customHeight: 320,
    margins: { top: 10, bottom: 12, left: 15, right: 15 },
  } as const;

  const printable = getPrintableContentSizePx(paper);
  const exactCssHeight = (320 - 10 - 12) * (96 / 25.4);
  assert.equal(getPreviewPaginationBodyHeightPx(paper), exactCssHeight);
  assert.equal(printable.height, Math.round(exactCssHeight));
  assert.notEqual(
    getPreviewPaginationBodyHeightPx(paper),
    printable.height,
    '分页正文保留 CSS mm→px 的小数高度，不以网格像素取整值提前或延后切页',
  );
});

test('相邻表块共享完整底边时，去掉子表首行重复的顶边', () => {
  const previousRow = [
    { borderStyle: 'border-bottom: 1px solid #646C7A' },
    { borderStyle: 'border-bottom: 1px solid #646C7A' },
  ];
  const nextRow = [
    { borderStyle: 'border-top: 3px solid #646C7A; border-left: 1px solid #646C7A' },
    { borderStyle: 'border-top: 1px solid #646C7A; border-right: 1px solid #646C7A' },
  ];

  assert.deepEqual(removeDuplicateTopBorder(previousRow, nextRow, 100, 100), [
    { borderStyle: 'border-left: 1px solid #646C7A' },
    { borderStyle: 'border-right: 1px solid #646C7A' },
  ]);
});

test('前一表块没有完整底边时保留下一表块顶边', () => {
  const previousRow = [
    { borderStyle: 'border-bottom: 1px solid #646C7A' },
    { borderStyle: 'border-right: 1px solid #646C7A' },
  ];
  const nextRow = [{ borderStyle: 'border-top: 1px solid #646C7A' }];

  assert.deepEqual(removeDuplicateTopBorder(previousRow, nextRow, 100, 100), nextRow);
});

test('后续表块比前块更宽时保留其顶边，避免删除未被覆盖的边线', () => {
  const previousRow = [{ borderStyle: 'border-bottom: 1px solid #646C7A' }];
  const nextRow = [{ borderStyle: 'border-top: 3px solid #646C7A' }];

  assert.deepEqual(removeDuplicateTopBorder(previousRow, nextRow, 80, 100), nextRow);
});

test('行高测量按同一行所有列取最大值，而不是采用第一列的短值', () => {
  const result = collectMaxRowHeights([
    { key: '0:22', height: 21 },
    { key: '0:22', height: 944.44 },
    { key: '0:22', height: 184 },
    { key: '0:26', height: 21 },
    { key: '0:26', height: 560 },
    { key: null, height: 999 },
    { key: '0:bad', height: Number.NaN },
  ]);

  assert.equal(result.get('0:22'), 944.44);
  assert.equal(result.get('0:26'), 560);
  assert.equal(result.has('0:bad'), false);
});

test('分页切片使用同一行实测到的最大 CSS line-height', () => {
  const result = collectMaxRowLineHeights([
    { key: '0:22', lineHeight: 20.5333333333 },
    { key: '0:22', lineHeight: 24.4 },
    { key: '0:26', lineHeight: 18 },
    { key: '0:bad', lineHeight: Number.NaN },
  ]);

  assert.equal(result.get('0:22'), 24.4);
  assert.equal(result.get('0:26'), 18);
  assert.equal(result.has('0:bad'), false);
});

test('固定模式的实测高度不会缩小模板行，只会被更高内容撑开', () => {
  assert.equal(resolveMeasuredPreviewRowHeight(32, 20, false), 32);
  assert.equal(resolveMeasuredPreviewRowHeight(32, 48.2, false), 48.2);
  assert.equal(resolveMeasuredPreviewRowHeight(32, 20, true), 20);
  assert.equal(resolveMeasuredPreviewRowHeight(32, undefined, false), null);
});

test('固定模式的实测超高行跨页后，各片段连续且总高不丢失', () => {
  const fullHeight = resolveMeasuredPreviewRowHeight(240, 1200, false);
  assert.equal(fullHeight, 1200);
  const slices = sliceRowAcrossPages(fullHeight!, 350, 900, 20);
  assert.ok(slices.length > 1);
  assert.equal(slices[0]?.shiftPx, 0);
  for (let i = 1; i < slices.length; i += 1) {
    assert.equal(slices[i]?.shiftPx, slices[i - 1]!.shiftPx + slices[i - 1]!.heightPx);
  }
  assert.equal(
    slices.reduce((sum, slice) => sum + slice.heightPx, 0),
    fullHeight,
  );
});

test('固定模式为字段绑定和明确换行内容启用实测，竖排与显式不换行字段不触发', () => {
  assert.equal(cellNeedsMeasuredContentHeight({ value: '多行文本', style: { wrap: true } }), true);
  assert.equal(cellNeedsMeasuredContentHeight({ value: '第一行<br>第二行' }), true);
  assert.equal(
    cellNeedsMeasuredContentHeight({ value: '较长的字段内容', binding: { type: 'field' } }),
    true,
  );
  assert.equal(
    cellNeedsMeasuredContentHeight({
      value: '保持单行的字段内容',
      binding: { type: 'field' },
      style: { wrap: false },
    }),
    false,
  );
  assert.equal(
    cellNeedsMeasuredContentHeight({
      value: '竖排文本',
      style: { wrap: true, writingMode: 'vertical-rl' },
    }),
    false,
  );
  assert.equal(
    cellNeedsMeasuredContentHeight({ value: '单行文本', style: { wrap: false } }),
    false,
  );
  assert.equal(
    rowNeedsMeasuredContentHeight([
      { value: '单行文本', style: { wrap: false } },
      { value: '跨行内容', style: { wrap: true } },
    ]),
    true,
  );
});

test('编辑器中的真实单据空值占位不参与打印行高测量', () => {
  assert.equal(
    cellNeedsMeasuredContentHeight({
      value: '{{客户联系人}}',
      binding: { type: 'field' },
      measureIgnore: true,
    }),
    false,
  );
  assert.equal(
    rowNeedsMeasuredContentHeight([
      { value: '{{客户联系人}}', binding: { type: 'field' }, measureIgnore: true },
      { value: '', binding: { type: 'field' }, measureIgnore: true },
    ]),
    false,
  );
  assert.equal(
    rowNeedsMeasuredContentHeight([
      { value: 'HR-F4 实际内容', binding: { type: 'field' } },
      { value: '{{客户联系人}}', binding: { type: 'field' }, measureIgnore: true },
    ]),
    true,
  );
});

test('富文本高度估算将 br 和块级节点按显式换行计算', () => {
  const text = textForHeightEstimate(
    '<div>QA明细A第一行<br>QA明细A第二行</div><p>第三段</p>',
    true,
  );
  assert.equal(text, '\nQA明细A第一行\nQA明细A第二行\n\n第三段\n');
  assert.ok(estimateTextLines(text, 500, 12) >= 4);
});

test('普通文本测量不会把用户输入的字面 br 标签当成换行', () => {
  assert.equal(textForHeightEstimate('输入 <br> 作为文本'), '输入 <br> 作为文本');
});

test('续页只有重复表头时不生成独立页面', () => {
  assert.equal(shouldCommitPreviewPage(3, false), false);
  assert.equal(shouldCommitPreviewPage(4, true), true);
  assert.equal(shouldCommitPreviewPage(0, true), false);
});

test('放得下的行不拆', () => {
  const slices = sliceRowAcrossPages(120, 400, 700);
  assert.deepEqual(slices, [{ heightPx: 120, shiftPx: 0 }]);
});

test('高于本页剩余的行续到下一页，切高贴齐行高且覆盖全文', () => {
  const linePx = previewLineHeightPx(12);
  const slices = sliceRowAcrossPages(944, 500, 760, linePx);
  assert.ok(slices.length >= 2);
  assert.equal(slices[0]!.shiftPx, 0);
  assert.ok(
    Math.abs((slices[0]!.heightPx - 2) / linePx - Math.round((slices[0]!.heightPx - 2) / linePx)) <
      1e-6,
  );
  assert.equal(slices[1]!.shiftPx, slices[0]!.heightPx);
  for (const slice of slices.slice(1, -1)) {
    assert.ok(Math.abs(slice.heightPx / linePx - Math.round(slice.heightPx / linePx)) < 1e-6);
  }
  const covered = slices.reduce((sum, slice) => sum + slice.heightPx, 0);
  assert.equal(covered, 944);
});

test('首片窗口已够整行高时不追加续片', () => {
  const slices = sliceRowAcrossPages(400, 500, 700);
  assert.deepEqual(slices, [{ heightPx: 400, shiftPx: 0 }]);
});

test('尾段不足一行也必须保留，禁止丢字', () => {
  const linePx = previewLineHeightPx(12);
  const firstRoom = linePx * 10 + 3;
  const rowHeight = linePx * 10 + linePx * 0.4;
  const slices = sliceRowAcrossPages(rowHeight, firstRoom, 800, linePx);
  const covered = slices.reduce((sum, slice) => sum + slice.heightPx, 0);
  assert.ok(Math.abs(covered - rowHeight) < 0.5);
  assert.ok(slices.length >= 1);
});

test('首片扣除切片内容的顶内边距后再按整行切，避免行框错位裁字', () => {
  const linePx = previewLineHeightPx(12);
  const leadingInset = 2;
  const firstRoom = leadingInset + linePx * 3 + linePx * 0.8;
  const slices = sliceRowAcrossPages(leadingInset + linePx * 8, firstRoom, 500, linePx);

  assert.equal(slices[0]!.heightPx, leadingInset + linePx * 3);
  assert.equal(slices[1]!.shiftPx, slices[0]!.heightPx);
  assert.equal(slices[1]!.heightPx, linePx * 5);
});

test('不足一整行的首片空间不切出半行', () => {
  const linePx = previewLineHeightPx(12);
  const slices = sliceRowAcrossPages(300, linePx + 1, 500, linePx);

  assert.deepEqual(slices, []);
});

test('切片行预算按实际折叠上下边框宽度扣除，不硬编码补偿值', () => {
  assert.equal(
    getCollapsedRowVerticalBorderOverheadPx([
      { borderStyle: 'border-top: 1px solid #646C7A; border-bottom: 1px solid #646C7A' },
      { borderStyle: 'border-top: 2px solid #646C7A; border-bottom: 1px solid #646C7A' },
      { skip: true, borderStyle: 'border-top: 8px solid #000' },
    ]),
    1.5,
  );
  assert.equal(getCollapsedRowVerticalBorderOverheadPx([{ borderStyle: '' }]), 0);
});

test('普通行能在新页完整容纳时整行移页', () => {
  assert.equal(shouldMovePreviewRowToNextPage(395.094, 291.563, 913.891, true), true);
  assert.equal(shouldMovePreviewRowToNextPage(395.094, 291.563, 913.891, false), false);
});

test('必拆超高行先使用当前页空间，并精确落在最后一条完整文字行后', () => {
  const rowHeight = 944.438;
  const currentRoom = 285.984;
  const freshPageRoom = 913.891;
  const linePx = resolvePreviewRowLineHeightPx([11]);

  assert.equal(
    shouldMovePreviewRowToNextPage(rowHeight, currentRoom, freshPageRoom, true),
    false,
    '新页本身放不下整行，不应先把当前页剩余空间空掉',
  );
  const slices = sliceRowAcrossPages(rowHeight, currentRoom, freshPageRoom, linePx);
  const expectedFirstSlice = 2 + Math.floor((currentRoom - 2) / linePx) * linePx;
  assert.ok(Math.abs(slices[0]!.heightPx - expectedFirstSlice) < 1e-7);
  assert.equal(slices[0]!.shiftPx, 0);
  assert.equal(slices[1]!.shiftPx, slices[0]!.heightPx);
  assert.equal(
    Math.floor((currentRoom - slices[0]!.heightPx + 2) / linePx),
    0,
    '未使用余量不足下一整行，不能再提前多留一行空白',
  );
  assert.ok(Math.abs(slices.reduce((sum, slice) => sum + slice.heightPx, 0) - rowHeight) < 1e-7);
});

test('超高行切片先扣真实折叠边框预算，外框不超当前正文且下一文字行放不下', () => {
  const linePx = resolvePreviewRowLineHeightPx([11]);
  const currentRoom = 285.984;
  const borderH = getCollapsedRowVerticalBorderOverheadPx([
    { borderStyle: 'border-top: 1px solid #646C7A; border-bottom: 1px solid #646C7A' },
  ]);
  const clipSlices = sliceRowAcrossPages(944.438, currentRoom - borderH, 913.891 - borderH, linePx);
  const clipFirst = clipSlices[0]!.heightPx;
  const firstOuter = clipFirst + borderH;

  assert.ok(firstOuter <= currentRoom + 1e-7);
  assert.ok(firstOuter + linePx > currentRoom, '再放下一整文字行会越过正文底');
  assert.equal(clipSlices[1]!.shiftPx, clipFirst, '下一页从本页文字裁切框的准确末尾续接');
});

test('超高行以渲染页的实际剩余盒高切片，不沿用低估的行高累计值', () => {
  const linePx = resolvePreviewRowLineHeightPx([11]);
  const budget = measurePreviewSliceBudget({
    bodyBottomPx: 1000,
    rowTopPx: 714.016,
    rowOuterHeightPx: 290.453,
    clipHeightPx: 289.453,
  });
  assert.ok(budget);
  assert.ok(Math.abs(budget.outerRoomPx - 285.984) < 1e-6);
  assert.ok(Math.abs(budget.frameOverheadPx - 1) < 1e-6);

  const slices = sliceRowAcrossPages(
    944.438,
    budget.clipRoomPx,
    913.891 - budget.frameOverheadPx,
    linePx,
  );
  const firstOuter = slices[0]!.heightPx + budget.frameOverheadPx;
  assert.ok(firstOuter <= budget.outerRoomPx + 1e-6);
  assert.equal(
    slices[0]!.heightPx,
    2 + 13 * linePx,
    '285.984px 的实际空间最多放 13 行，不可沿用估算空间放 14 行',
  );
  assert.ok(firstOuter + linePx > budget.outerRoomPx);
});

test('切片行测量首片完整文字流，不把裁切视口或续页片高当成整行高', () => {
  assert.equal(
    resolvePreviewRowMeasuredCellHeight({
      clipScrollHeightPx: 289,
      shiftScrollHeightPx: 944,
      sliced: true,
      sliceOffsetPx: 0,
    }),
    944,
  );
  assert.equal(
    resolvePreviewRowMeasuredCellHeight({
      clipScrollHeightPx: 623,
      shiftScrollHeightPx: 944,
      sliced: true,
      sliceOffsetPx: 289.45,
    }),
    0,
  );
  assert.equal(
    resolvePreviewRowMeasuredCellHeight({
      clipScrollHeightPx: 28,
      sliced: false,
      sliceOffsetPx: 0,
      paddingTopPx: 2,
      paddingBottomPx: 2,
    }),
    32,
  );
});

test('当前页剩余不足一个完整文字行时，超高行才从新页开始切', () => {
  const linePx = resolvePreviewRowLineHeightPx([11]);
  const currentRoom = linePx + 1;
  assert.equal(shouldMovePreviewRowToNextPage(944, currentRoom, 913.891, true), false);
  assert.deepEqual(sliceRowAcrossPages(944, currentRoom, 913.891, linePx), []);
  const slices = sliceRowAcrossPages(944, 913.891, 913.891, linePx);
  assert.ok(slices.length > 1);
  assert.equal(slices[0]!.shiftPx, 0);
});

test('动态超高行按当前单元格字号对齐切点（HR-F4 使用 11pt）', () => {
  const linePx = resolvePreviewRowLineHeightPx([11]);
  const firstRoom = 2 + linePx * 3 + linePx * 0.8;
  const slices = sliceRowAcrossPages(2 + linePx * 8, firstRoom, linePx * 5, linePx);

  assert.equal(linePx, previewLineHeightPx(11));
  assert.ok(Math.abs(linePx - ((11 * 96) / 72) * 1.4) < 1e-10);
  assert.equal(slices[0]!.heightPx, 2 + linePx * 3);
  assert.equal(slices[1]!.shiftPx, slices[0]!.heightPx);
  assert.equal(slices[1]!.heightPx, linePx * 5);
  assert.equal(resolvePreviewRowLineHeightPx([]), previewLineHeightPx(9));
});
