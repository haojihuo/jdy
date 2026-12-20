import type { Cell, LooseSideLabelEntry, MergeRegion, SubformRegionV2 } from '../types';
import { isCellInSubformRegion, resolveLooseSubformSideBand } from './loose-subform-region';

export const SIDE_LABEL_DEFAULT_WIDTH = 36;

export interface SideLabelBandView {
  labelCol: number;
  width: number;
  bandR1: number;
  bandR2: number;
  text: string;
}

export type SideLabelTarget =
  | { kind: 'region'; region: SubformRegionV2; view: SideLabelBandView }
  | { kind: 'loose'; entry: LooseSideLabelEntry; view: SideLabelBandView };

export interface SideLabelLayoutCtx {
  cells: Cell[][];
  merges: MergeRegion[];
  subformRegions: SubformRegionV2[];
  looseSideLabels: LooseSideLabelEntry[];
}

function isVerticalSideLabelCell(cell: Cell | null | undefined): boolean {
  if (!cell?.value && !cell?.style?.writingMode) return false;
  return cell.style?.writingMode === 'vertical-rl';
}

export function regionSideLabelCol(region: SubformRegionV2): number {
  return region.anchorCol - (region.sideLabel?.colOffset ?? 1);
}

export function regionSideLabelBandRows(
  region: SubformRegionV2,
  merges: MergeRegion[],
): { r1: number; r2: number } {
  const sl = region.sideLabel;
  if (sl?.bandR1 != null && sl?.bandR2 != null) {
    return { r1: sl.bandR1, r2: sl.bandR2 };
  }
  const labelCol = regionSideLabelCol(region);
  for (const m of merges) {
    if (m.c1 === labelCol && m.c2 === labelCol) {
      return { r1: m.r1, r2: m.r2 };
    }
  }
  return {
    r1: region.anchorRow,
    r2: region.anchorRow + Math.max(1, region.spanRows) - 1,
  };
}

function entryToView(entry: LooseSideLabelEntry): SideLabelBandView {
  return {
    labelCol: entry.labelCol,
    width: entry.width ?? SIDE_LABEL_DEFAULT_WIDTH,
    bandR1: entry.bandR1,
    bandR2: entry.bandR2,
    text: entry.text,
  };
}

function regionToView(region: SubformRegionV2, merges: MergeRegion[]): SideLabelBandView | null {
  if (!region.sideLabel) return null;
  const { r1, r2 } = regionSideLabelBandRows(region, merges);
  return {
    labelCol: regionSideLabelCol(region),
    width: region.sideLabel.width ?? SIDE_LABEL_DEFAULT_WIDTH,
    bandR1: r1,
    bandR2: r2,
    text: region.sideLabel.text,
  };
}

export function rowInSideLabelBand(r: number, view: SideLabelBandView): boolean {
  return r >= view.bandR1 && r <= view.bandR2;
}

/** 列出整表快捷 + 散字段的全部侧栏（渲染/列宽共用） */
export function listSideLabelTargets(ctx: SideLabelLayoutCtx): SideLabelTarget[] {
  const out: SideLabelTarget[] = [];
  for (const region of ctx.subformRegions) {
    const view = regionToView(region, ctx.merges);
    if (view) out.push({ kind: 'region', region, view });
  }
  for (const entry of ctx.looseSideLabels) {
    out.push({ kind: 'loose', entry, view: entryToView(entry) });
  }
  return out;
}

export function sideLabelColWidthAt(ctx: SideLabelLayoutCtx, r: number, c: number): number | null {
  for (const t of listSideLabelTargets(ctx)) {
    if (!rowInSideLabelBand(r, t.view)) continue;
    if (c !== t.view.labelCol) continue;
    return t.view.width;
  }
  return null;
}

export function sideLabelTargetAtRow(ctx: SideLabelLayoutCtx, r: number): SideLabelTarget | null {
  for (const t of listSideLabelTargets(ctx)) {
    if (rowInSideLabelBand(r, t.view)) return t;
  }
  return null;
}

/**
 * 侧栏列在「标签行带」之外的格子：
 * 只隐藏竖排侧栏合并的子格；空单元格仍渲染、可点选（否则整列空格都点不中）。
 */
export function isSideLabelGutterCell(
  ctx: SideLabelLayoutCtx,
  r: number,
  c: number,
  cell: Cell | null | undefined,
): boolean {
  for (const t of listSideLabelTargets(ctx)) {
    if (c !== t.view.labelCol) continue;
    if (rowInSideLabelBand(r, t.view)) continue;
    if (cell?.merge && 'parent' in cell.merge) return true;
  }
  return false;
}

export function rowUsesSideLabelLocalColWidths(ctx: SideLabelLayoutCtx, r: number): boolean {
  return listSideLabelTargets(ctx).some((t) => rowInSideLabelBand(r, t.view));
}

/** 点选侧栏格本身 */
export function findSideLabelTargetAtCell(
  ctx: SideLabelLayoutCtx,
  r: number,
  c: number,
): SideLabelTarget | null {
  for (const t of listSideLabelTargets(ctx)) {
    if (c !== t.view.labelCol) continue;
    if (!rowInSideLabelBand(r, t.view)) continue;
    const cell = ctx.cells[r]?.[c];
    if (isVerticalSideLabelCell(cell) || t.view.text) return t;
  }
  return null;
}

export function findLooseSideLabelForBand(
  entries: LooseSideLabelEntry[],
  sfId: string,
  bandR1: number,
  bandR2: number,
  contentCol: number,
): LooseSideLabelEntry | undefined {
  return entries.find(
    (e) =>
      e.subformFieldId === sfId &&
      e.bandR1 === bandR1 &&
      e.bandR2 === bandR2 &&
      (e.contentCol === contentCol || e.labelCol === contentCol - 1),
  );
}

export interface SideLabelEditContext {
  target: SideLabelTarget | null;
  /** 整表快捷内首次添加侧栏 */
  pendingRegion: SubformRegionV2 | null;
  /** 散字段行带首次添加侧栏 */
  pendingLoose: {
    sfId: string;
    label: string;
    r1: number;
    r2: number;
    contentCol: number;
  } | null;
  existingText: string;
}

/** 配置「栏」：解析当前选中格是编辑已有侧栏，还是为子表字段新建 */
export function resolveSideLabelEditContext(input: {
  ctx: SideLabelLayoutCtx;
  activeR: number;
  activeC: number;
  selR1: number;
  selR2: number;
  region: SubformRegionV2 | null;
  fields?: Array<{ id?: string; code?: string; label?: string; parentId?: string }>;
}): SideLabelEditContext {
  const atCell = findSideLabelTargetAtCell(input.ctx, input.activeR, input.activeC);
  if (atCell) {
    return {
      target: atCell,
      pendingRegion: null,
      pendingLoose: null,
      existingText: atCell.view.text,
    };
  }

  if (input.region?.sideLabel) {
    const view = regionToView(input.region, input.ctx.merges)!;
    return {
      target: { kind: 'region', region: input.region, view },
      pendingRegion: null,
      pendingLoose: null,
      existingText: view.text,
    };
  }

  if (input.region) {
    return {
      target: null,
      pendingRegion: input.region,
      pendingLoose: null,
      existingText: '',
    };
  }

  const looseBand = resolveLooseSubformSideBand({
    cells: input.ctx.cells,
    activeR: input.activeR,
    activeC: input.activeC,
    selR1: input.selR1,
    selR2: input.selR2,
    fields: input.fields,
  });
  if (!looseBand) {
    return { target: null, pendingRegion: null, pendingLoose: null, existingText: '' };
  }

  const existing = findLooseSideLabelForBand(
    input.ctx.looseSideLabels,
    looseBand.sfId,
    looseBand.r1,
    looseBand.r2,
    looseBand.fieldCol,
  );
  if (existing) {
    return {
      target: { kind: 'loose', entry: existing, view: entryToView(existing) },
      pendingRegion: null,
      pendingLoose: null,
      existingText: existing.text,
    };
  }

  return {
    target: null,
    pendingRegion: null,
    pendingLoose: {
      sfId: looseBand.sfId,
      label: looseBand.label,
      r1: looseBand.r1,
      r2: looseBand.r2,
      contentCol: looseBand.fieldCol,
    },
    existingText: '',
  };
}

/** 旧模板：从主网格竖排合并格反推 looseSideLabels */
export function inferLooseSideLabelsFromSheet(ctx: SideLabelLayoutCtx): LooseSideLabelEntry[] {
  const inferred: LooseSideLabelEntry[] = [...ctx.looseSideLabels];
  const hasEntry = (labelCol: number, bandR1: number, bandR2: number) =>
    inferred.some((e) => e.labelCol === labelCol && e.bandR1 === bandR1 && e.bandR2 === bandR2);

  for (const m of ctx.merges) {
    if (m.c1 !== m.c2) continue;
    if (hasEntry(m.c1, m.r1, m.r2)) continue;
    const anchor = ctx.cells[m.r1]?.[m.c1];
    if (!isVerticalSideLabelCell(anchor)) continue;
    if (ctx.subformRegions.some((sr) => sr.sideLabel && regionSideLabelCol(sr) === m.c1)) {
      continue;
    }

    let sfId: string | null = null;
    let contentCol = m.c1 + 1;
    for (let r = m.r1; r <= m.r2; r += 1) {
      const row = ctx.cells[r];
      if (!row) continue;
      for (let c = m.c1 + 1; c < row.length; c += 1) {
        if (isCellInSubformRegion(r, c, ctx.subformRegions)) continue;
        const b = row[c]?.binding;
        if (b?.type === 'field' && b.subformFieldId) {
          sfId = b.subformFieldId;
          contentCol = Math.min(contentCol, c);
          break;
        }
      }
      if (sfId) break;
    }
    if (!sfId) continue;

    inferred.push({
      id: `lsl_inf_${m.r1}_${m.c1}`,
      subformFieldId: sfId,
      labelCol: m.c1,
      contentCol,
      text: String(anchor?.value ?? ''),
      width: SIDE_LABEL_DEFAULT_WIDTH,
      bandR1: m.r1,
      bandR2: m.r2,
      writingMode: 'vertical-rl',
    });
  }

  return inferred;
}

export function shiftLooseSideLabelsInRowBand(
  entries: LooseSideLabelEntry[],
  bandR1: number,
  bandR2: number,
  atCol: number,
  delta: number,
): void {
  for (const e of entries) {
    if (e.bandR2 < bandR1 || e.bandR1 > bandR2) continue;
    if (atCol <= e.labelCol) e.labelCol += delta;
    if (atCol <= e.contentCol) e.contentCol += delta;
  }
}

/** 整行插入/删除时平移或收缩散落侧栏行带 */
export function shiftLooseSideLabelsForRows(
  entries: LooseSideLabelEntry[],
  at: number,
  delta: number,
): void {
  if (!entries.length || delta === 0) return;
  if (delta > 0) {
    for (const e of entries) {
      if (e.bandR1 >= at) {
        e.bandR1 += delta;
        e.bandR2 += delta;
      } else if (e.bandR2 >= at) {
        e.bandR2 += delta;
      }
    }
    return;
  }

  const count = -delta;
  const delEnd = at + count;
  for (let i = entries.length - 1; i >= 0; i -= 1) {
    const e = entries[i]!;
    if (e.bandR2 < at) continue;
    if (e.bandR1 >= delEnd) {
      e.bandR1 -= count;
      e.bandR2 -= count;
      continue;
    }
    if (e.bandR1 >= at && e.bandR2 < delEnd) {
      entries.splice(i, 1);
      continue;
    }
    if (e.bandR1 < at && e.bandR2 >= delEnd) {
      e.bandR2 -= count;
      continue;
    }
    if (e.bandR1 < at) {
      e.bandR2 = at - 1;
      if (e.bandR2 < e.bandR1) entries.splice(i, 1);
      continue;
    }
    e.bandR1 = at;
    e.bandR2 -= count;
    if (e.bandR2 < e.bandR1) entries.splice(i, 1);
  }
}

export function canShowSideLabelTool(
  ctx: SideLabelLayoutCtx,
  activeR: number,
  activeC: number,
): boolean {
  if (findSideLabelTargetAtCell(ctx, activeR, activeC)) return true;
  const cell = ctx.cells[activeR]?.[activeC];
  const b = cell?.binding;
  if (b?.type === 'field' && b.subformFieldId) return true;
  return ctx.subformRegions.some(
    (sr) =>
      activeR >= sr.anchorRow &&
      activeR < sr.anchorRow + sr.spanRows &&
      activeC >= sr.anchorCol &&
      activeC < sr.anchorCol + sr.spanCols,
  );
}
