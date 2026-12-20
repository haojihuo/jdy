import type { Cell, MergeRegion, SubformRegionV2 } from '../types';
import { SHEET_DEFAULTS, makeCell } from '../types';

export const SUBFORM_CHILD_SKIP = new Set(['subform', 'divider', 'tabs', 'query']);

export type SubformFieldMeta = {
  fieldCode: string;
  fieldLabel: string;
  schemaFieldType?: string;
  subformFieldId: string;
  subformLabel: string;
};

export function rowsOverlap(a0: number, aSpan: number, b0: number, bSpan: number): boolean {
  return a0 < b0 + bSpan && b0 < a0 + aSpan;
}

export function subformRowsOverlapOthers(
  regions: SubformRegionV2[],
  excludeId: string | null,
  anchorRow: number,
  spanRows: number,
): boolean {
  return regions.some(
    (sr) => sr.id !== excludeId && rowsOverlap(anchorRow, spanRows, sr.anchorRow, sr.spanRows),
  );
}

export type SubformGridRect = { r1: number; c1: number; r2: number; c2: number };

function rectsOverlap(a: SubformGridRect, b: SubformGridRect): boolean {
  return a.r1 <= b.r2 && b.r1 <= a.r2 && a.c1 <= b.c2 && b.c1 <= a.c2;
}

function rectContains(rect: SubformGridRect, r: number, c: number): boolean {
  return r >= rect.r1 && r <= rect.r2 && c >= rect.c1 && c <= rect.c2;
}

/**
 * 找出整表子表的目标区域是否占用了主网格内容/格式/合并。
 * 移动现有区域时可传入 sourceRect，让它覆盖自己的旧镜像格，但不能覆盖其它格子。
 */
export function findSubformPlacementConflict(
  cells: Cell[][],
  merges: MergeRegion[],
  target: SubformGridRect,
  sourceRect?: SubformGridRect | null,
): { r: number; c: number } | null {
  for (const merge of merges) {
    const mergeRect = { r1: merge.r1, c1: merge.c1, r2: merge.r2, c2: merge.c2 };
    if (!rectsOverlap(target, mergeRect)) continue;
    if (
      sourceRect &&
      mergeRect.r1 >= sourceRect.r1 &&
      mergeRect.c1 >= sourceRect.c1 &&
      mergeRect.r2 <= sourceRect.r2 &&
      mergeRect.c2 <= sourceRect.c2
    ) {
      continue;
    }
    return { r: merge.r1, c: merge.c1 };
  }

  for (let r = target.r1; r <= target.r2; r += 1) {
    for (let c = target.c1; c <= target.c2; c += 1) {
      if (sourceRect && rectContains(sourceRect, r, c)) continue;
      const cell = cells[r]?.[c];
      if (!cell) continue;
      if (
        cell.value !== '' ||
        cell.binding != null ||
        cell.merge != null ||
        Object.keys(cell.style ?? {}).length > 0
      ) {
        return { r, c };
      }
    }
  }
  return null;
}

export function findSubformRegionAt(
  regions: SubformRegionV2[],
  r: number,
  c: number,
): SubformRegionV2 | null {
  return (
    regions.find(
      (sr) =>
        r >= sr.anchorRow &&
        r < sr.anchorRow + sr.spanRows &&
        c >= sr.anchorCol &&
        c < sr.anchorCol + sr.spanCols,
    ) ?? null
  );
}

export function findRegionBySubformId(
  regions: SubformRegionV2[],
  subformFieldId: string,
): SubformRegionV2 | null {
  return regions.find((r) => r.tables.some((t) => t.subformFieldId === subformFieldId)) ?? null;
}

export function initSubformCells(
  region: SubformRegionV2,
  mainRowHeights: number[],
  mainColWidths: number[],
): void {
  const rows = region.spanRows;
  const cols = region.spanCols;
  region.cells = Array.from({ length: rows }, () => Array.from({ length: cols }, () => makeCell()));
  region.rowHeights = Array.from(
    { length: rows },
    (_, i) => mainRowHeights[region.anchorRow + i] ?? SHEET_DEFAULTS.defaultRowHeight,
  );
  region.colWidths = Array.from(
    { length: cols },
    (_, j) => mainColWidths[region.anchorCol + j] ?? SHEET_DEFAULTS.defaultColWidth,
  );
}

export function writeSubformFieldToColumn(
  region: SubformRegionV2,
  col: number,
  meta: SubformFieldMeta,
): void {
  const dataRow = region.showHeaders ? 1 : 0;
  const headerRow = region.showHeaders ? 0 : -1;
  const dotted = `${meta.subformLabel}.${meta.fieldLabel}`;
  const dataCell = region.cells[dataRow]?.[col];
  if (!dataCell) return;
  dataCell.value = `{{${dotted}}}`;
  dataCell.binding = {
    type: 'field',
    fieldCode: meta.fieldCode,
    fieldLabel: meta.fieldLabel,
    subformFieldId: meta.subformFieldId,
    ...(meta.schemaFieldType ? { fieldType: meta.schemaFieldType } : {}),
  };
  dataCell.style = {
    ...dataCell.style,
    fontSize: 11,
    vAlign: 'middle',
    border: { top: true, right: true, bottom: true, left: true },
  };
  if (dataCell.style.fill) delete dataCell.style.fill;
  if (headerRow >= 0) {
    const headerCell = region.cells[headerRow]?.[col];
    if (headerCell) {
      headerCell.value = meta.fieldLabel;
      headerCell.binding = null;
      headerCell.style = {
        bold: true,
        align: 'center',
        vAlign: 'middle',
        border: { top: true, right: true, bottom: true, left: true },
      };
    }
  }
}

export function findNextEmptyDataCol(region: SubformRegionV2): number {
  const dataRow = region.showHeaders ? 1 : 0;
  const row = region.cells[dataRow] ?? [];
  for (let c = 0; c < row.length; c += 1) {
    if (!row[c]?.binding) return c;
  }
  return -1;
}

export function appendSubformColumn(
  region: SubformRegionV2,
  defaultColWidth = SHEET_DEFAULTS.defaultColWidth,
): number {
  for (const row of region.cells) row.push(makeCell());
  region.colWidths.push(defaultColWidth);
  region.spanCols++;
  return region.spanCols - 1;
}

export function clearSubformFromMainGrid(
  cellAt: (r: number, c: number) => Cell | null,
  region: SubformRegionV2,
): void {
  for (let r = 0; r < region.spanRows; r += 1) {
    for (let c = 0; c < region.spanCols; c += 1) {
      const mainCell = cellAt(region.anchorRow + r, region.anchorCol + c);
      if (!mainCell) continue;
      mainCell.value = '';
      mainCell.binding = null;
      mainCell.style = {};
    }
  }
}

export function syncSubformToMainGrid(
  cellAt: (r: number, c: number) => Cell | null,
  region: SubformRegionV2,
): void {
  const {
    anchorRow,
    anchorCol,
    spanRows,
    spanCols,
    cells: tplCells,
    displayDirection,
    showHeaders,
  } = region;

  clearSubformFromMainGrid(cellAt, region);

  const tplRows = tplCells.length;
  const tplCols = tplCells[0]?.length ?? 0;

  const writeCell = (r: number, c: number, tplCell: Cell, headerAxis: 'row' | 'col') => {
    const mainCell = cellAt(anchorRow + r, anchorCol + c);
    if (!mainCell) return;
    mainCell.value = tplCell.value || '';
    mainCell.style = { ...tplCell.style };
    const isHeader = headerAxis === 'row' ? showHeaders && r === 0 : showHeaders && c === 0;
    if (isHeader) {
      mainCell.binding = null;
      if (!mainCell.style.bold) mainCell.style.bold = true;
    } else if (tplCell.binding) {
      mainCell.binding = { ...tplCell.binding } as Cell['binding'];
    } else {
      mainCell.binding = null;
    }
  };

  if (displayDirection === 'row') {
    for (let r = 0; r < Math.min(tplRows, spanRows); r += 1) {
      for (let c = 0; c < Math.min(tplCols, spanCols); c += 1) {
        const tplCell = tplCells[r]?.[c];
        if (tplCell) writeCell(r, c, tplCell, 'row');
      }
    }
  } else {
    for (let r = 0; r < Math.min(tplRows, spanRows); r += 1) {
      for (let c = 0; c < Math.min(tplCols, spanCols); c += 1) {
        const tplCell = tplCells[r]?.[c];
        if (tplCell) writeCell(r, c, tplCell, 'col');
      }
    }
  }
}

export function bandColIsEmpty(
  cellAt: (r: number, c: number) => Cell | null,
  r1: number,
  r2: number,
  col: number,
): boolean {
  for (let r = r1; r <= r2; r += 1) {
    const cell = cellAt(r, col);
    if (!cell) continue;
    if (cell.merge && 'parent' in cell.merge) continue;
    if (cell.value || cell.binding || (cell.merge && 'cols' in cell.merge)) return false;
  }
  return true;
}

export function restoreFillWidthBandsToMainCols(
  fillWidthBands: Array<{ c1: number; colWidths: number[] }>,
  colWidths: number[],
): void {
  for (const band of fillWidthBands) {
    if (!band.colWidths?.length) continue;
    for (let i = 0; i < band.colWidths.length; i += 1) {
      const col = band.c1 + i;
      if (col >= 0 && col < colWidths.length) {
        colWidths[col] = band.colWidths[i] ?? colWidths[col]!;
      }
    }
  }
}
