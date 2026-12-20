import type { Cell, FillWidthBand, SubformRegionV2 } from '../types';
import { SHEET_DEFAULTS } from '../types';
import {
  type SideLabelLayoutCtx,
  isSideLabelGutterCell as layoutIsSideLabelGutterCell,
  rowUsesSideLabelLocalColWidths,
  sideLabelColWidthAt,
  sideLabelTargetAtRow,
} from './row-band-layout';
import { isImageOnlyLayoutRow } from './image-fill-slot';

export type SheetLayoutCtx = SideLabelLayoutCtx & {
  colWidths: number[];
  fillWidthBands: FillWidthBand[];
  subformRegions: SubformRegionV2[];
  /** 按共用列前缀求 x（不含行内独立列宽） */
  xOfSharedCol: (c: number) => number;
  fastSumSharedCols: (c1: number, c2: number) => number;
};

/** 主表整列选框在独立子表处断开；只排除与选框水平相交的子表行。 */
export function mainColumnSelectionRowBands(
  firstRow: number,
  lastRow: number,
  left: number,
  width: number,
  regions: Array<{ anchorRow: number; spanRows: number; left: number; width: number }>,
): Array<{ r1: number; r2: number }> {
  if (firstRow > lastRow || width <= 0) return [];
  const right = left + width;
  const blocked = regions
    .filter((region) => region.left < right && region.left + region.width > left)
    .map((region) => ({
      r1: Math.max(firstRow, region.anchorRow),
      r2: Math.min(lastRow, region.anchorRow + region.spanRows - 1),
    }))
    .filter((range) => range.r1 <= range.r2)
    .sort((a, b) => a.r1 - b.r1);
  const bands: Array<{ r1: number; r2: number }> = [];
  let cursor = firstRow;
  for (const range of blocked) {
    if (range.r1 > cursor) bands.push({ r1: cursor, r2: range.r1 - 1 });
    cursor = Math.max(cursor, range.r2 + 1);
  }
  if (cursor <= lastRow) bands.push({ r1: cursor, r2: lastRow });
  return bands;
}

/**
 * Hide the worksheet's background grid beneath an independent subform region.
 * The subform cells render their own borders; leaving the shared grid visible
 * behind them makes the editor look like two tables are superimposed.
 */
export function markSubformRegionGridLinesSkipped(
  vSkip: Uint8Array[],
  hSkip: Uint8Array[],
  region: Pick<SubformRegionV2, 'anchorRow' | 'anchorCol' | 'spanRows' | 'spanCols'>,
): void {
  const rEnd = region.anchorRow + region.spanRows;
  const cEnd = region.anchorCol + region.spanCols;
  for (let r = region.anchorRow; r < rEnd; r += 1) {
    for (let c = region.anchorCol; c <= cEnd; c += 1) {
      if (vSkip[c]?.[r] !== undefined) vSkip[c]![r] = 1;
    }
  }
  for (let r = region.anchorRow; r <= rEnd; r += 1) {
    for (let c = region.anchorCol; c < cEnd; c += 1) {
      if (hSkip[r]?.[c] !== undefined) hSkip[r]![c] = 1;
    }
  }
}

function findSubformRegionAt(ctx: SheetLayoutCtx, r: number, c: number): SubformRegionV2 | null {
  return (
    ctx.subformRegions.find(
      (sr) =>
        r >= sr.anchorRow &&
        r < sr.anchorRow + sr.spanRows &&
        c >= sr.anchorCol &&
        c < sr.anchorCol + sr.spanCols,
    ) ?? null
  );
}

function findSubformRegionByRow(ctx: SheetLayoutCtx, r: number): SubformRegionV2 | null {
  return (
    ctx.subformRegions.find((sr) => r >= sr.anchorRow && r < sr.anchorRow + sr.spanRows) ?? null
  );
}

function findFillWidthBandForRow(ctx: SheetLayoutCtx, r: number): FillWidthBand | null {
  if (!ctx.fillWidthBands?.length) return null;
  const band = ctx.fillWidthBands.find((b) => r >= b.r1 && r <= b.r2) ?? null;
  if (band && isImageOnlyLayoutRow(ctx.cells, r, band.c1, band.c2)) return null;
  return band;
}

function findFillWidthBand(ctx: SheetLayoutCtx, r: number, c: number): FillWidthBand | null {
  const band = findFillWidthBandForRow(ctx, r);
  if (!band) return null;
  if (c < band.c1 || c > band.c2) return null;
  return band;
}

function regionOwnColWidths(region: SubformRegionV2 | null): number[] | null {
  if (!region || !Array.isArray(region.colWidths) || region.colWidths.length !== region.spanCols) {
    return null;
  }
  return region.colWidths;
}

function regionBandWidth(ctx: SheetLayoutCtx, sr: SubformRegionV2): number {
  const own = regionOwnColWidths(sr);
  if (own) return own.reduce((a, b) => a + (b || 0), 0);
  return ctx.fastSumSharedCols(sr.anchorCol, sr.anchorCol + sr.spanCols - 1);
}

/** 某行某列渲染宽度（侧栏 / 子表 region / 铺满带 / 共用列） */
export function colWidthAt(ctx: SheetLayoutCtx, r: number, c: number): number {
  const sideW = sideLabelColWidthAt(ctx, r, c);
  if (sideW != null) return sideW;

  const region = findSubformRegionAt(ctx, r, c);
  const own = regionOwnColWidths(region);
  if (region && own) {
    const local = c - region.anchorCol;
    if (local >= 0 && local < region.spanCols) {
      return own[local] ?? SHEET_DEFAULTS.defaultColWidth;
    }
  }
  const band = findFillWidthBand(ctx, r, c);
  if (band) {
    const local = c - band.c1;
    if (local >= 0 && local < band.colWidths.length) {
      return band.colWidths[local] ?? SHEET_DEFAULTS.defaultColWidth;
    }
  }
  return ctx.colWidths[c] ?? SHEET_DEFAULTS.defaultColWidth;
}

/** 单元格左缘 x（含侧栏窄列、子表独立列宽、铺满带） */
export function xOfCell(ctx: SheetLayoutCtx, r: number, c: number): number {
  const sideTarget = sideLabelTargetAtRow(ctx, r);
  if (sideTarget) {
    const { labelCol, width: labelW } = sideTarget.view;
    if (c === labelCol) return ctx.xOfSharedCol(labelCol);
    if (c > labelCol) {
      let x = ctx.xOfSharedCol(labelCol) + labelW;
      for (let i = labelCol + 1; i < c; i += 1) {
        x += colWidthAt(ctx, r, i);
      }
      return x;
    }
  }

  const region = findSubformRegionAt(ctx, r, c);
  const own = regionOwnColWidths(region);
  if (region && own) {
    const local = c - region.anchorCol;
    if (local >= 0 && local < region.spanCols) {
      let x = ctx.xOfSharedCol(region.anchorCol);
      for (let i = 0; i < local; i += 1) x += own[i] ?? SHEET_DEFAULTS.defaultColWidth;
      return x;
    }
    if (c > region.anchorCol + region.spanCols - 1) {
      let x = ctx.xOfSharedCol(region.anchorCol) + regionBandWidth(ctx, region);
      for (let i = region.anchorCol + region.spanCols; i < c; i += 1) {
        x += ctx.colWidths[i] ?? SHEET_DEFAULTS.defaultColWidth;
      }
      return x;
    }
  }

  const rowBand = findFillWidthBandForRow(ctx, r);
  if (rowBand) {
    if (c >= rowBand.c1 && c <= rowBand.c2) {
      const local = c - rowBand.c1;
      let x = ctx.xOfSharedCol(rowBand.c1);
      for (let i = 0; i < local; i += 1) {
        x += rowBand.colWidths[i] ?? SHEET_DEFAULTS.defaultColWidth;
      }
      return x;
    }
    if (c > rowBand.c2) {
      let x = ctx.xOfSharedCol(rowBand.c1);
      for (let i = 0; i < rowBand.colWidths.length; i += 1) {
        x += rowBand.colWidths[i] ?? SHEET_DEFAULTS.defaultColWidth;
      }
      for (let i = rowBand.c2 + 1; i < c; i += 1) {
        x += ctx.colWidths[i] ?? SHEET_DEFAULTS.defaultColWidth;
      }
      return x;
    }
  }
  return ctx.xOfSharedCol(c);
}

export function sumColWidthAt(ctx: SheetLayoutCtx, r: number, c1: number, c2: number): number {
  let s = 0;
  for (let c = c1; c <= c2; c += 1) s += colWidthAt(ctx, r, c);
  return s;
}

/** 按屏幕坐标反查单元格；必须使用行内实际宽度（含散落铺宽带和整表子表列宽）。 */
export function pointToGridCell(
  ctx: SheetLayoutCtx,
  rowHeights: number[],
  x: number,
  y: number,
  rowCount: number,
  colCount: number,
): { r: number; c: number } | null {
  if (
    !Number.isFinite(x) ||
    !Number.isFinite(y) ||
    x < 0 ||
    y < 0 ||
    rowCount <= 0 ||
    colCount <= 0
  ) {
    return null;
  }

  let top = 0;
  let r = 0;
  while (r < rowCount - 1 && top + (rowHeights[r] ?? 0) <= y) {
    top += rowHeights[r] ?? 0;
    r += 1;
  }

  let left = 0;
  let c = 0;
  while (c < colCount - 1 && left + colWidthAt(ctx, r, c) <= x) {
    left += colWidthAt(ctx, r, c);
    c += 1;
  }
  return { r, c };
}

export function rowUsesLocalColWidths(ctx: SheetLayoutCtx, r: number): boolean {
  if (findFillWidthBandForRow(ctx, r)) return true;
  if (rowUsesSideLabelLocalColWidths(ctx, r)) return true;
  const region = findSubformRegionByRow(ctx, r);
  return Boolean(region && regionOwnColWidths(region));
}

export function isSideLabelGutterCell(
  ctx: SheetLayoutCtx,
  r: number,
  c: number,
  cell: Cell | null | undefined,
): boolean {
  return layoutIsSideLabelGutterCell(ctx, r, c, cell);
}

// Re-export find helpers for sheet-grid
export {
  findSubformRegionAt,
  findSubformRegionByRow,
  findFillWidthBandForRow,
  findFillWidthBand,
  regionOwnColWidths,
  regionBandWidth,
};
