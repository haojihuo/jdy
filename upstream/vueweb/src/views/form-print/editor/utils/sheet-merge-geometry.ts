import type {
  Cell,
  FillWidthBand,
  LooseSideLabelEntry,
  MergeRegion,
  SelectionRange,
  SubformRegionV2,
} from '../types';
import { isMergeChild } from '../types';
import { type SheetLayoutCtx, colWidthAt, sumColWidthAt, xOfCell } from './sheet-cell-layout';

const ALIGN_EPS = 0.5;
const MIN_COL_WIDTH = 30;

export type MergeGeometryState = {
  cells: Cell[][];
  colWidths: number[];
  merges: MergeRegion[];
  fillWidthBands: FillWidthBand[];
  subformRegions: SubformRegionV2[];
  looseSideLabels: LooseSideLabelEntry[];
};

export type MergeLayoutAccess = {
  xOfSharedCol: (c: number) => number;
  fastSumSharedCols: (c1: number, c2: number) => number;
};

function layoutCtx(state: MergeGeometryState, access: MergeLayoutAccess): SheetLayoutCtx {
  return { ...state, ...access };
}

function rowBounds(ctx: SheetLayoutCtx, r: number, c1: number, c2: number) {
  const left = xOfCell(ctx, r, c1);
  return { left, right: left + sumColWidthAt(ctx, r, c1, c2) };
}

/** 选区/合并区真实外接矩形的水平范围；不能只读取第一行。 */
export function rangeOuterHorizontalBounds(
  ctx: SheetLayoutCtx,
  range: SelectionRange | MergeRegion,
): { left: number; right: number; width: number } {
  let left = Number.POSITIVE_INFINITY;
  let right = Number.NEGATIVE_INFINITY;
  for (let r = range.r1; r <= range.r2; r += 1) {
    const b = rowBounds(ctx, r, range.c1, range.c2);
    left = Math.min(left, b.left);
    right = Math.max(right, b.right);
  }
  if (!Number.isFinite(left) || !Number.isFinite(right)) return { left: 0, right: 0, width: 0 };
  return { left, right, width: Math.max(0, right - left) };
}

/** 当前行最右使用区是否越过打印内容区；供拖边和右键设宽共用同一判定。 */
export function rowContentExceedsPrintWidth(
  ctx: SheetLayoutCtx,
  row: number,
  printableWidth: number,
  focusCol: number,
  regionId: string | null = null,
): boolean {
  let last = focusCol;
  for (let c = 0; c < (ctx.cells[row]?.length ?? 0); c += 1) {
    const cell = ctx.cells[row]?.[c];
    if (cell && (cell.value?.trim() || cell.binding || (cell.merge && !isMergeChild(cell.merge)))) {
      last = Math.max(last, c);
    }
  }
  for (const merge of ctx.merges) {
    if (merge.r1 <= row && merge.r2 >= row) last = Math.max(last, merge.c2);
  }
  const region = regionId ? ctx.subformRegions.find((item) => item.id === regionId) : null;
  if (region) last = Math.max(last, region.anchorCol + region.spanCols - 1);
  return xOfCell(ctx, row, last) + colWidthAt(ctx, row, last) > printableWidth + 1;
}

/**
 * 选区蓝框用的水平范围。
 * 整列选中（点列头）必须跟共用列/列头 A·B·C… 对齐：若对含子表独立宽的所有行做并集，
 * 同列在主表与子表的左右缘不一致时，蓝框会被拉宽盖住相邻列头（点 B 像选中了 C/D）。
 * 普通单元格选区仍走各行真实外接，保证框住子表格。
 */
export function selectionPaintHorizontalBounds(
  ctx: SheetLayoutCtx,
  range: SelectionRange,
  options: { rowCount: number },
): { left: number; right: number; width: number } {
  const r1 = Math.min(range.r1, range.r2);
  const r2 = Math.max(range.r1, range.r2);
  const c1 = Math.min(range.c1, range.c2);
  const c2 = Math.max(range.c1, range.c2);
  const isFullColumnSel = r1 === 0 && r2 === options.rowCount - 1;
  if (isFullColumnSel) {
    const left = ctx.xOfSharedCol(c1);
    const width = Math.max(0, ctx.fastSumSharedCols(c1, c2));
    return { left, right: left + width, width };
  }
  return rangeOuterHorizontalBounds(ctx, { r1, c1, r2, c2 });
}

function widthsForRow(ctx: SheetLayoutCtx, r: number, c1: number, c2: number): number[] {
  return Array.from({ length: c2 - c1 + 1 }, (_, i) => colWidthAt(ctx, r, c1 + i));
}

function scaleWidthsToTotal(source: number[], targetTotal: number): number[] | null {
  if (!source.length) return [];
  const minTotal = source.length * MIN_COL_WIDTH;
  if (targetTotal < minTotal - ALIGN_EPS) return null;
  const flexible = source.map((w) => Math.max(0, w - MIN_COL_WIDTH));
  const flexibleSum = flexible.reduce((sum, w) => sum + w, 0);
  const available = targetTotal - minTotal;
  const out = source.map((_, i) => {
    const share = flexibleSum > ALIGN_EPS ? flexible[i]! / flexibleSum : 1 / source.length;
    return MIN_COL_WIDTH + available * share;
  });
  const diff = targetTotal - out.reduce((sum, w) => sum + w, 0);
  out[out.length - 1] = Math.max(MIN_COL_WIDTH, out[out.length - 1]! + diff);
  return out;
}

function splitBandOutsideRows(band: FillWidthBand, r1: number, r2: number): FillWidthBand[] {
  const result: FillWidthBand[] = [];
  if (band.r1 < r1) {
    result.push({
      ...band,
      id: `${band.id}_before_${r1}`,
      r2: r1 - 1,
      colWidths: [...band.colWidths],
    });
  }
  if (band.r2 > r2) {
    result.push({
      ...band,
      id: `${band.id}_after_${r2}`,
      r1: r2 + 1,
      colWidths: [...band.colWidths],
    });
  }
  return result;
}

/**
 * 跨行合并前，把所选行统一成同一套行内列宽。
 * 合并矩形取各行最左/最右外沿；只改所选行，不改其它行和任何格子内容。
 * 冲突返回具体原因，便于界面提示。
 */
export type AlignMergeResult =
  | 'unchanged'
  | 'aligned'
  | 'conflict-side-label'
  | 'conflict-no-fill-band'
  | 'conflict-cannot-scale'
  | 'conflict-verify-failed';

export function alignRowsForRectangularMerge(
  state: MergeGeometryState,
  range: SelectionRange,
  access: MergeLayoutAccess,
): AlignMergeResult {
  if (range.r1 >= range.r2) return 'unchanged';
  const before = layoutCtx(state, access);
  const bounds = Array.from({ length: range.r2 - range.r1 + 1 }, (_, i) => {
    const r = range.r1 + i;
    return { r, ...rowBounds(before, r, range.c1, range.c2) };
  });
  const targetLeft = Math.min(...bounds.map((b) => b.left));
  const targetRight = Math.max(...bounds.map((b) => b.right));
  const alreadyRect = bounds.every(
    (b) =>
      Math.abs(b.left - targetLeft) <= ALIGN_EPS && Math.abs(b.right - targetRight) <= ALIGN_EPS,
  );
  if (alreadyRect) return 'unchanged';

  // 子表在入口已禁止合并；侧栏宽度优先级高于 fillWidthBand，不能安全覆盖。
  const hasSideLabelLayout = state.looseSideLabels.some(
    (entry) => entry.bandR1 <= range.r2 && entry.bandR2 >= range.r1,
  );
  if (hasSideLabelLayout) return 'conflict-side-label';

  const affectedBands = state.fillWidthBands.filter(
    (band) => band.r1 <= range.r2 && band.r2 >= range.r1,
  );
  if (!affectedBands.length) return 'conflict-no-fill-band';

  const bandC1 = Math.min(range.c1, ...affectedBands.map((b) => b.c1));
  const bandC2 = Math.max(range.c2, ...affectedBands.map((b) => b.c2));
  const leftSource = bounds.reduce((best, item) => (item.left < best.left ? item : best));
  const rightSource = bounds.reduce((best, item) => (item.right > best.right ? item : best));

  const prefix = bandC1 < range.c1 ? widthsForRow(before, leftSource.r, bandC1, range.c1 - 1) : [];
  const selectedSource = widthsForRow(before, rightSource.r, range.c1, range.c2);
  const selected = scaleWidthsToTotal(selectedSource, targetRight - targetLeft);
  if (!selected) return 'conflict-cannot-scale';
  const suffix = range.c2 < bandC2 ? widthsForRow(before, rightSource.r, range.c2 + 1, bandC2) : [];
  const canonical = [...prefix, ...selected, ...suffix];

  const previousBands = state.fillWidthBands;

  const kept = state.fillWidthBands.filter((band) => band.r2 < range.r1 || band.r1 > range.r2);
  for (const band of affectedBands) kept.push(...splitBandOutsideRows(band, range.r1, range.r2));
  kept.push({
    id: `merge_band_${Date.now().toString(36)}_${range.r1}_${range.r2}`,
    r1: range.r1,
    r2: range.r2,
    c1: bandC1,
    c2: bandC2,
    colWidths: canonical,
  });
  state.fillWidthBands = kept;

  const after = layoutCtx(state, access);
  for (let r = range.r1; r <= range.r2; r += 1) {
    const b = rowBounds(after, r, range.c1, range.c2);
    if (Math.abs(b.left - targetLeft) > ALIGN_EPS || Math.abs(b.right - targetRight) > ALIGN_EPS) {
      state.fillWidthBands = previousBands;
      return 'conflict-verify-failed';
    }
  }
  return 'aligned';
}
