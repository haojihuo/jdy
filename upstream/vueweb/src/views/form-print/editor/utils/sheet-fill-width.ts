import type { FillWidthBand, SubformRegionV2 } from '../types';
import { SHEET_DEFAULTS } from '../types';

/**
 * 清除指定行/列范围内的旧铺宽带，保留选区外和明确例外行的局部宽度。
 * 按行拆段，避免一次主表铺宽把其它行的散落子表宽度配置一并删掉。
 */
export function removeFillWidthBandsForRows(
  bands: FillWidthBand[],
  rows: number[],
  c1: number,
  c2: number,
): { bands: FillWidthBand[]; changed: boolean } {
  const affected = new Set(rows);
  const next: FillWidthBand[] = [];
  let changed = false;

  for (const band of bands) {
    if (band.c2 < c1 || band.c1 > c2) {
      next.push(band);
      continue;
    }

    const removedRows: number[] = [];
    for (const r of affected) {
      if (r >= band.r1 && r <= band.r2) removedRows.push(r);
    }
    if (!removedRows.length) {
      next.push(band);
      continue;
    }

    changed = true;
    removedRows.sort((a, b) => a - b);
    let segmentStart = band.r1;
    let keepIndex = 0;
    for (const r of removedRows) {
      if (segmentStart < r) {
        next.push({
          ...band,
          id: `${band.id}_keep_${keepIndex++}`,
          r1: segmentStart,
          r2: r - 1,
          colWidths: [...band.colWidths],
        });
      }
      segmentStart = r + 1;
    }
    if (segmentStart <= band.r2) {
      next.push({
        ...band,
        id: `${band.id}_keep_${keepIndex}`,
        r1: segmentStart,
        colWidths: [...band.colWidths],
      });
    }
  }

  return { bands: next, changed };
}

/** 改列宽：子表只写 region；主表只写共用列 + 铺满带，互不覆盖 */
export function setSheetColWidthValue(
  state: {
    colWidths: number[];
    fillWidthBands: FillWidthBand[];
  },
  c: number,
  w: number,
  region: SubformRegionV2 | null = null,
): void {
  const width = Math.max(30, w);

  if (region) {
    if (!Array.isArray(region.colWidths)) region.colWidths = [];
    while (region.colWidths.length < region.spanCols) {
      region.colWidths.push(
        state.colWidths[region.anchorCol + region.colWidths.length] ??
          SHEET_DEFAULTS.defaultColWidth,
      );
    }
    const local = c - region.anchorCol;
    if (local >= 0 && local < region.spanCols) region.colWidths[local] = width;
    return;
  }

  state.colWidths[c] = width;

  for (const band of state.fillWidthBands) {
    if (c < band.c1 || c > band.c2) continue;
    const local = c - band.c1;
    const span = band.c2 - band.c1 + 1;
    if (!Array.isArray(band.colWidths)) band.colWidths = [];
    while (band.colWidths.length < span) {
      band.colWidths.push(
        state.colWidths[band.c1 + band.colWidths.length] ?? SHEET_DEFAULTS.defaultColWidth,
      );
    }
    band.colWidths[local] = width;
  }
}

/** 仅改变指定行的一列；合并格可传末列，后续格随之平移但不被压窄。 */
export function setSingleRowColWidth(
  state: { colWidths: number[]; fillWidthBands: FillWidthBand[] },
  r: number,
  c: number,
  w: number,
  region: SubformRegionV2 | null = null,
): void {
  if (region) {
    setSheetColWidthValue(state, c, w, region);
    region.fillPaperWidth = false;
    return;
  }
  const band = ensureSingleRowFillBand(state, r, c, c);
  band.colWidths[c - band.c1] = Math.max(30, Math.round(w));
  band.fillPaperWidth = false;
}

/**
 * 把总宽均分到 count 列（合并格按「一个格子」调宽时用）。
 * 每列至少 minEach；总宽不足时抬到 minEach * count。
 */
export function distributeSpanWidths(total: number, count: number, minEach = 30): number[] {
  if (count <= 0) return [];
  const safeTotal = Math.max(minEach * count, Math.round(total));
  const base = Math.floor(safeTotal / count);
  let rem = safeTotal - base * count;
  const widths: number[] = [];
  for (let i = 0; i < count; i += 1) {
    const extra = rem > 0 ? 1 : 0;
    if (rem > 0) rem -= 1;
    widths.push(Math.max(minEach, base + extra));
  }
  return widths;
}

/**
 * 当前行把横跨合并区的可见总宽写回各列（只写本行 fillWidthBand / 子表 region）。
 * 避免「只改末列、卡在 30px」导致合并格无法缩回打印红线内。
 */
export function setSingleRowMergedVisualWidth(
  state: { colWidths: number[]; fillWidthBands: FillWidthBand[] },
  r: number,
  c1: number,
  c2: number,
  visualW: number,
  region: SubformRegionV2 | null = null,
): number {
  const count = c2 - c1 + 1;
  const widths = distributeSpanWidths(visualW, count, 30);
  for (let i = 0; i < count; i += 1) {
    setSingleRowColWidth(state, r, c1 + i, widths[i]!, region);
  }
  return widths.reduce((sum, w) => sum + w, 0);
}

/** 跨行合并格使用同一套列宽，保证预览可作为一个 rowspan 表格渲染。 */
export function setMergedRowsVisualWidth(
  state: { colWidths: number[]; fillWidthBands: FillWidthBand[] },
  rows: number[],
  c1: number,
  c2: number,
  visualW: number,
): number {
  let applied = 0;
  for (const row of rows) {
    applied = setSingleRowMergedVisualWidth(state, row, c1, c2, visualW);
  }
  return applied;
}

/**
 * 确保某行有独立的 fillWidthBand（从多行带拆出），供「只改本格、邻格补偿」使用。
 * 不写回共用列宽，上下行不受影响。
 */
export function ensureSingleRowFillBand(
  state: {
    colWidths: number[];
    fillWidthBands: FillWidthBand[];
  },
  r: number,
  colA: number,
  colB: number,
): FillWidthBand {
  let c1 = Math.min(colA, colB);
  let c2 = Math.max(colA, colB);
  const rowBands = state.fillWidthBands.filter((b) => r >= b.r1 && r <= b.r2);
  const kept: FillWidthBand[] = [];

  for (const b of state.fillWidthBands) {
    if (r < b.r1 || r > b.r2) {
      kept.push(b);
      continue;
    }
    c1 = Math.min(c1, b.c1);
    c2 = Math.max(c2, b.c2);
    if (b.r1 < r) {
      kept.push({
        ...b,
        id: `fwb_${Date.now().toString(36)}_${b.r1}`,
        r2: r - 1,
        colWidths: [...b.colWidths],
      });
    }
    if (b.r2 > r) {
      kept.push({
        ...b,
        id: `fwb_${Date.now().toString(36)}_${r + 1}`,
        r1: r + 1,
        colWidths: [...b.colWidths],
      });
    }
  }

  const widths: number[] = [];
  for (let c = c1; c <= c2; c += 1) {
    const sourceBand = rowBands.find((b) => c >= b.c1 && c <= b.c2);
    const sourceWidth = sourceBand?.colWidths[c - (sourceBand?.c1 ?? 0)];
    widths.push(sourceWidth ?? state.colWidths[c] ?? SHEET_DEFAULTS.defaultColWidth);
  }

  const band: FillWidthBand = {
    id: `fwb_${Date.now().toString(36)}_r${r}`,
    r1: r,
    r2: r,
    c1,
    c2,
    colWidths: widths,
  };
  kept.push(band);
  state.fillWidthBands = kept;
  return band;
}
