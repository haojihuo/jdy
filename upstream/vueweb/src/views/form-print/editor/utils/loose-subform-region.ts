import type { Cell, SubformRegionV2 } from '../types';

/** 单元格是否落在整表快捷方式（SubformRegion）的 anchor 矩形内 */
export function isCellInSubformRegion(
  r: number,
  c: number,
  regions: SubformRegionV2[] | null | undefined,
): boolean {
  if (!regions?.length) return false;
  return regions.some(
    (sr) =>
      r >= sr.anchorRow &&
      r < sr.anchorRow + sr.spanRows &&
      c >= sr.anchorCol &&
      c < sr.anchorCol + sr.spanCols,
  );
}

export type LooseSubformSideBand = {
  r1: number;
  r2: number;
  fieldCol: number;
  sfId: string;
  label: string;
};

/**
 * 解析散落子表字段侧栏行带：只含多列明细块，单行散落字段不连通。
 * 与整表快捷 SubformRegion 无关——供「栏」等主网格布局能力复用。
 */
export function resolveLooseSubformSideBand(ctx: {
  cells: Cell[][];
  activeR: number;
  activeC: number;
  selR1: number;
  selR2: number;
  fields?: Array<{ id?: string; code?: string; label?: string; parentId?: string }>;
}): LooseSubformSideBand | null {
  const { cells, activeR, activeC, selR1, selR2, fields } = ctx;
  const row = cells[activeR];
  const b = row?.[activeC]?.binding;
  if (!b || b.type !== 'field' || !b.subformFieldId) return null;

  const sfId = b.subformFieldId;
  const maxR = cells.length - 1;
  const maxC = (cells[0]?.length ?? 1) - 1;

  const colsInRow = (r: number): number[] => {
    const rw = cells[r];
    if (!rw) return [];
    const out: number[] = [];
    for (let c = 0; c <= maxC; c += 1) {
      const cb = rw[c]?.binding;
      if (cb?.type === 'field' && cb.subformFieldId === sfId) out.push(c);
    }
    return out;
  };

  const sharesTableBand = (rA: number, rB: number): boolean => {
    const a = colsInRow(rA);
    const bCols = colsInRow(rB);
    if (a.length < 2 || bCols.length < 2) return false;
    const setB = new Set(bCols);
    let overlap = 0;
    for (const c of a) if (setB.has(c)) overlap += 1;
    return overlap >= Math.min(2, Math.min(a.length, bCols.length));
  };

  let r1 = activeR;
  let r2 = activeR;

  if (selR2 > selR1) {
    const bandRows: number[] = [];
    for (let r = selR1; r <= selR2; r += 1) {
      if (colsInRow(r).length) bandRows.push(r);
    }
    if (bandRows.length >= 2) {
      let contiguous = true;
      for (let i = 1; i < bandRows.length; i += 1) {
        if (bandRows[i]! - bandRows[i - 1]! !== 1) {
          contiguous = false;
          break;
        }
      }
      if (contiguous) {
        r1 = bandRows[0]!;
        r2 = bandRows[bandRows.length - 1]!;
      }
    }
  }

  if (r1 === r2) {
    while (r1 > 0 && sharesTableBand(r1 - 1, r1)) r1 -= 1;
    while (r2 < maxR && sharesTableBand(r2, r2 + 1)) r2 += 1;
  }

  let fieldCol = maxC;
  for (let r = r1; r <= r2; r += 1) {
    for (const c of colsInRow(r)) if (c < fieldCol) fieldCol = c;
  }
  if (fieldCol > maxC) fieldCol = activeC;

  const sfField = fields?.find((f) => f.id === sfId || f.code === sfId);
  const parent = sfField?.parentId ? fields?.find((f) => f.id === sfField.parentId) : undefined;
  const label = parent?.label || sfField?.label || b.fieldLabel || '子表';
  return { r1, r2, fieldCol, sfId, label };
}
