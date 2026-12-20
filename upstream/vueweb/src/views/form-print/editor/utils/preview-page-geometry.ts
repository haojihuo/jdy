import type { Cell, MergeRegion } from '../types';
import { isMergeAnchor, isMergeChild } from '../types';
import { cellUsesFillSlotImage } from './image-fill-slot';
import { MM_TO_PX } from './paper-size';
import type { PreviewHeaderBand } from './preview-expand-types';

export type PreviewMergeMap = {
  anchors: Map<string, MergeRegion>;
  children: Set<string>;
};

export function pxToMm(px: number): number {
  return px / MM_TO_PX;
}

export function sumColWidth(colWidths: number[], c: number, colspan: number): number {
  let w = 0;
  for (let i = 0; i < colspan; i += 1) w += colWidths[c + i] ?? 80;
  return w;
}

/** Convert rendered HTML to text while preserving explicit line breaks for height estimation. */
export function textForHeightEstimate(value: string, isHtml = false): string {
  if (!isHtml) return value;
  return value
    .replace(/<br\s*\/?\s*>/gi, '\n')
    .replace(/<(?:p|div|li|tr|h[1-6])\b[^>]*>/gi, '\n')
    .replace(/<\/(?:p|div|li|tr|h[1-6])\s*>/gi, '\n')
    .replace(/<[^>]*>/g, '')
    .replace(/&nbsp;|&#160;|&#xA0;/gi, ' ')
    .replace(/&lt;/gi, '<')
    .replace(/&gt;/gi, '>')
    .replace(/&quot;/gi, '"')
    .replace(/&#39;|&apos;/gi, "'")
    .replace(/&amp;/gi, '&');
}

/** A row's measured height is the tallest cell, not whichever column happens to occur first. */
export function collectMaxRowHeights(
  measurements: Array<{ key: string | null; height: number }>,
): Map<string, number> {
  const maxHeights = new Map<string, number>();
  for (const { key, height } of measurements) {
    if (!key || !Number.isFinite(height) || height <= 0) continue;
    maxHeights.set(key, Math.max(maxHeights.get(key) ?? 0, height));
  }
  return maxHeights;
}

/** Collect the tallest computed text line box in each row, including per-cell styles. */
export function collectMaxRowLineHeights(
  measurements: Array<{ key: string | null; lineHeight: number }>,
): Map<string, number> {
  const maxLineHeights = new Map<string, number>();
  for (const { key, lineHeight } of measurements) {
    if (!key || !Number.isFinite(lineHeight) || lineHeight <= 0) continue;
    maxLineHeights.set(key, Math.max(maxLineHeights.get(key) ?? 0, lineHeight));
  }
  return maxLineHeights;
}

export interface PreviewHeightCell {
  value?: unknown;
  style?: { wrap?: boolean; writingMode?: string };
  binding?: { type?: string } | null;
  measureIgnore?: boolean;
}

/** 固定模式只允许内容把模板行高撑大，动态模式直接采用实测内容高。 */
export function resolveMeasuredPreviewRowHeight(
  baseHeight: number,
  measuredHeight: number | undefined,
  isDynamic: boolean,
): number | null {
  if (
    typeof measuredHeight !== 'number' ||
    !Number.isFinite(measuredHeight) ||
    measuredHeight <= 0
  ) {
    return null;
  }
  const base = Math.max(20, Number.isFinite(baseHeight) ? baseHeight : 20);
  const measured = Math.max(20, measuredHeight);
  return isDynamic ? measured : Math.max(base, measured);
}

/** 固定模式测量明确换行的行，以及默认自动换行的字段绑定行。 */
export function cellNeedsMeasuredContentHeight(
  cell: PreviewHeightCell | null | undefined,
): boolean {
  if (!cell || cell.measureIgnore || cell.style?.writingMode === 'vertical-rl') return false;
  const value = String(cell.value ?? '');
  const wraps = cell.style?.wrap ?? cell.binding?.type === 'field';
  return Boolean(wraps) || /[\r\n]|<(?:br|p|div|li)\b/i.test(value);
}

export function rowNeedsMeasuredContentHeight(
  cells: readonly (PreviewHeightCell | null | undefined)[],
): boolean {
  return cells.some(cellNeedsMeasuredContentHeight);
}

/** 续页上的重复表头不构成独立内容页，避免 flush 出只有列名的空白页。 */
export function shouldCommitPreviewPage(pieceCount: number, hasBody: boolean): boolean {
  return pieceCount > 0 && hasBody;
}

/**
 * 只有能在一张新页完整容纳的普通行，才应从当前页整体移走。
 * 若一行连扣除重复表头后的新页正文都放不下，它必然要切片；此时应先用当前页剩余空间，
 * 而不是先空出整块页尾再从新页顶部开始切。
 */
export function shouldMovePreviewRowToNextPage(
  rowHeight: number,
  currentRoom: number,
  freshPageRoom: number,
  hasCurrentBody: boolean,
  tolerancePx = 0.5,
): boolean {
  return (
    hasCurrentBody &&
    rowHeight > currentRoom + tolerancePx &&
    rowHeight <= freshPageRoom + tolerancePx
  );
}

export function colLeftPx(colWidths: number[], c: number): number {
  let x = 0;
  for (let i = 0; i < c; i += 1) x += colWidths[i] ?? 80;
  return x;
}

/** 多图：从本列左缘铺到可打印右缘，保证横排有真实可用宽 */
export function galleryWidthMmOf(
  colWidths: number[],
  c: number,
  colspan: number,
  printablePx: number,
): number {
  const left = colLeftPx(colWidths, c);
  const cellW = sumColWidth(colWidths, c, colspan);
  const toPaper = Math.max(0, printablePx - left);
  return Number(pxToMm(Math.max(cellW, toPaper)).toFixed(4));
}

/** 列宽缩放可打印宽：shrink 仅收拢，fill 可放大铺满；始终保持各列相对比例，不裁掉列 */
export function fitColWidthsPxToPrintable(
  colWidthsPx: number[],
  printablePx: number,
  mode: 'shrink' | 'fill' = 'shrink',
): number[] {
  const n = colWidthsPx.length;
  if (n <= 0 || printablePx <= 0) return colWidthsPx.map((w) => Math.max(1, w || 1));
  const raw = colWidthsPx.map((w) => Math.max(1, w || 1));
  const total = raw.reduce((a, b) => a + b, 0);
  if (total <= 0) return raw;
  if (mode === 'shrink' && total <= printablePx + 0.5) return raw;
  if (mode === 'fill' && Math.abs(total - printablePx) <= 0.5) return raw;

  const softFloor = Math.max(1, Math.min(20, Math.floor(printablePx / Math.max(n, 1))));
  const scale = printablePx / total;
  let allocated = 0;
  const out = raw.map((w, i) => {
    if (i === n - 1) return Math.max(softFloor, Math.round(printablePx - allocated));
    const next = Math.max(softFloor, Math.round(w * scale));
    allocated += next;
    return next;
  });
  const sum = out.reduce((a, b) => a + b, 0);
  if (sum > printablePx) {
    const s2 = printablePx / sum;
    allocated = 0;
    for (let i = 0; i < n; i += 1) {
      if (i === n - 1) {
        out[i] = Math.max(1, printablePx - allocated);
      } else {
        const next = Math.max(1, Math.round((out[i] || 1) * s2));
        out[i] = next;
        allocated += next;
      }
    }
  }
  return out;
}

/**
 * 编辑器 / 预览共用的绘制列宽：
 * - identity：原样存库宽（超红线由 overflow 裁剪，不静默压窄）
 * - fill：仅用户铺满后的带，等比拉到可打印目标宽
 */
export function resolvePaintColWidths(
  colWidthsPx: number[],
  printablePx: number,
  mode: 'identity' | 'fill' = 'identity',
): number[] {
  const raw = colWidthsPx.map((w) => Math.max(1, w || 1));
  if (mode === 'identity' || printablePx <= 0) return raw;
  return fitColWidthsPxToPrintable(raw, printablePx, 'fill');
}

/**
 * 子表/铺满带绘制跨度：与编辑器 region.colWidths 对齐。
 * 尾列宽为 0 是估宽故意收掉的空列，预览不再画成空表头；有正宽度的列即使没字也保留。
 */
export function resolveBandPaintSpan(band: {
  anchorCol?: number;
  spanCols?: number;
  regionColWidths?: number[];
}): { anchorCol: number; spanCols: number; regionColWidths: number[] } {
  const anchorCol = band.anchorCol ?? 0;
  const rawSpan = Math.max(1, band.spanCols ?? band.regionColWidths?.length ?? 1);
  const rawWidths = Array.from({ length: rawSpan }, (_, i) =>
    Math.max(0, band.regionColWidths?.[i] ?? 80),
  );
  let last = rawSpan - 1;
  while (last > 0 && (rawWidths[last] ?? 0) <= 0) last -= 1;
  const regionColWidths = rawWidths.slice(0, last + 1).map((w) => Math.max(1, w || 1));
  return { anchorCol, spanCols: regionColWidths.length, regionColWidths };
}

/**
 * 铺满纸宽带：保留锚点左侧列 + 带内列。
 * 带内尾部无内容 / 宽为 0 的列也不输出。
 */
export function trimFillBandSpan(
  cells: Cell[][],
  band: PreviewHeaderBand,
): { anchorCol: number; spanCols: number; regionColWidths: number[] } {
  const anchorCol = band.anchorCol ?? 0;
  const rawSpan = Math.max(1, band.spanCols ?? band.regionColWidths?.length ?? 1);
  const widths = Array.from({ length: rawSpan }, (_, i) =>
    Math.max(0, band.regionColWidths?.[i] ?? 80),
  );
  let last = -1;
  for (let r = band.from; r <= band.to; r += 1) {
    for (let local = rawSpan - 1; local >= 0; local -= 1) {
      if ((widths[local] ?? 0) <= 0) continue;
      const cell = cells[r]?.[anchorCol + local];
      if (!cell) continue;
      if (cell.merge && isMergeChild(cell.merge)) continue;
      if (cell.value || cell.binding || (cell.merge && isMergeAnchor(cell.merge))) {
        last = Math.max(last, local);
        break;
      }
    }
  }
  if (last < 0) {
    for (let local = rawSpan - 1; local >= 0; local -= 1) {
      if ((widths[local] ?? 0) > 0) {
        last = local;
        break;
      }
    }
  }
  if (last < 0) last = 0;
  return {
    anchorCol,
    spanCols: last + 1,
    regionColWidths: widths.slice(0, last + 1).map((w) => Math.max(1, w || 1)),
  };
}

function cellHasPreviewContent(cell: Cell | null | undefined): boolean {
  if (!cell) return false;
  if (cell.value || cell.binding) return true;
  if (cell.previewMedia?.imageUrl) return true;
  if (cell.previewMedia?.imageUrls && cell.previewMedia.imageUrls.length > 0) return true;
  return false;
}

/**
 * 最后有内容的行。多行合并必须算到 merge 尾行，否则预览分页截断合并区，
 * 铺满图会变成单行细条或整块丢失、也不再开第二页。
 */
export function findLastUsedRow(cells: Cell[][], merges?: MergeRegion[]): number {
  let max = -1;
  for (let r = 0; r < cells.length; r += 1) {
    const row = cells[r];
    if (!row) continue;
    for (let c = 0; c < row.length; c += 1) {
      const cell = row[c];
      if (!cell) continue;
      if (cellHasPreviewContent(cell)) {
        max = Math.max(max, r);
        if (cell.merge && !isMergeChild(cell.merge)) {
          max = Math.max(max, r + Math.max(1, cell.merge.rows || 1) - 1);
        }
      } else if (cell.merge && !isMergeChild(cell.merge)) {
        // 仅有合并锚点也要保住占位行（子格可能在下方）
        max = Math.max(max, r + Math.max(1, cell.merge.rows || 1) - 1);
      }
    }
  }
  if (merges?.length) {
    for (const m of merges) {
      if (m.r2 < 0 || m.r1 > m.r2) continue;
      const anchor = cells[m.r1]?.[m.c1];
      if (cellHasPreviewContent(anchor)) {
        max = Math.max(max, m.r2);
        continue;
      }
      let hit = false;
      for (let r = m.r1; r <= m.r2 && !hit; r += 1) {
        for (let c = m.c1; c <= m.c2; c += 1) {
          if (cellHasPreviewContent(cells[r]?.[c])) {
            hit = true;
            break;
          }
        }
      }
      if (hit) max = Math.max(max, m.r2);
    }
  }
  return max;
}

export function findLastUsedCol(cells: Cell[][], merges?: MergeRegion[]): number {
  let max = -1;
  for (const row of cells) {
    if (!row) continue;
    for (let c = 0; c < row.length; c += 1) {
      const cell = row[c];
      if (!cell) continue;
      if (cellHasPreviewContent(cell)) {
        max = Math.max(max, c);
        if (cell.merge && !isMergeChild(cell.merge)) {
          max = Math.max(max, c + Math.max(1, cell.merge.cols || 1) - 1);
        }
      } else if (cell.merge && !isMergeChild(cell.merge)) {
        max = Math.max(max, c + Math.max(1, cell.merge.cols || 1) - 1);
      }
    }
  }
  if (merges?.length) {
    for (const m of merges) {
      if (m.c2 < 0 || m.c1 > m.c2) continue;
      const anchor = cells[m.r1]?.[m.c1];
      let hit = cellHasPreviewContent(anchor);
      if (!hit) {
        for (let r = m.r1; r <= m.r2 && !hit; r += 1) {
          for (let c = m.c1; c <= m.c2; c += 1) {
            if (cellHasPreviewContent(cells[r]?.[c])) {
              hit = true;
              break;
            }
          }
        }
      }
      if (hit) max = Math.max(max, m.c2);
    }
  }
  return max;
}

/** 共用表列宽：忽略已有独立 regionColWidths 的行（子表带），避免子表多列拖垮主表 */
export function findLastUsedColOutsideFillBands(
  cells: Cell[][],
  headerBands: PreviewHeaderBand[],
  maxR: number,
): number {
  const inOwnBand = (r: number) =>
    headerBands.some((b) => Boolean(b.regionColWidths?.length) && r >= b.from && r <= b.to);
  let max = -1;
  for (let r = 0; r <= maxR; r += 1) {
    if (inOwnBand(r)) continue;
    const row = cells[r];
    if (!row) continue;
    for (let c = 0; c < row.length; c += 1) {
      const cell = row[c];
      if (!cell) continue;
      if (cellHasPreviewContent(cell)) {
        max = Math.max(max, c);
        if (cell.merge && !isMergeChild(cell.merge)) {
          max = Math.max(max, c + Math.max(1, cell.merge.cols || 1) - 1);
        }
      } else if (cell.merge && !isMergeChild(cell.merge)) {
        max = Math.max(max, c + Math.max(1, cell.merge.cols || 1) - 1);
      }
    }
  }
  return max;
}

function mergeRegionsOverlap(a: MergeRegion, b: MergeRegion): boolean {
  return !(a.r2 < b.r1 || a.r1 > b.r2 || a.c2 < b.c1 || a.c1 > b.c2);
}

/**
 * 预览合并图：旧模板可能残留相交 merges。
 * 与编辑器一致——后写入（数组更靠后）的区域优先，吸收旧的小合并。
 */
export function buildMergeMap(
  merges: MergeRegion[],
  maxR: number,
  maxC: number,
  cells?: Cell[][],
): PreviewMergeMap {
  const anchors = new Map<string, MergeRegion>();
  const children = new Set<string>();
  const add = (m: MergeRegion) => {
    if (m.r1 > maxR || m.c1 > maxC) return;
    anchors.set(`${m.r1}:${m.c1}`, m);
    for (let r = m.r1; r <= Math.min(m.r2, maxR); r += 1) {
      for (let c = m.c1; c <= Math.min(m.c2, maxC); c += 1) {
        if (r !== m.r1 || c !== m.c1) children.add(`${r}:${c}`);
      }
    }
  };

  const list = merges ?? [];
  const keptNewestFirst: MergeRegion[] = [];
  for (let i = list.length - 1; i >= 0; i -= 1) {
    const merge = list[i]!;
    if (keptNewestFirst.some((kept) => mergeRegionsOverlap(merge, kept))) continue;
    keptNewestFirst.push(merge);
  }
  for (const m of keptNewestFirst.reverse()) add(m);

  // 有正式 merges 时以它为唯一来源。历史模板可能只更新了 cells[*].merge
  // 标记而未同步 merges，继续反推会让预览凭空扩大图片 colspan，和编辑器不一致。
  // 仅在完全没有 merges 的旧模板上使用 cell.merge 兼容兜底。
  if (cells && list.length === 0) {
    for (let r = 0; r <= maxR; r += 1) {
      const row = cells[r];
      if (!row) continue;
      for (let c = 0; c <= maxC; c += 1) {
        const mk = row[c]?.merge;
        if (!mk || !isMergeAnchor(mk)) continue;
        if (anchors.has(`${r}:${c}`)) continue;
        const fromCell: MergeRegion = {
          r1: r,
          c1: c,
          r2: r + Math.max(1, mk.rows || 1) - 1,
          c2: c + Math.max(1, mk.cols || 1) - 1,
        };
        if ([...anchors.values()].some((kept) => mergeRegionsOverlap(fromCell, kept))) continue;
        add(fromCell);
      }
    }
  }
  return { anchors, children };
}

/**
 * 跨页合并呈现：把合并裁到「本页实际出现的行」。
 * - 上一页：rowspan 只覆盖本页内剩余行，避免撑出纸外半截切断
 * - 下一页：原锚点不在本页时，在本页首个落在合并区内的行生成续页锚点，
 *   否则子格全 skip 会导致右侧内容挤进 colgroup 最左列
 */
export function resolveMergeOnPage(
  r: number,
  c: number,
  mergeMap: PreviewMergeMap,
  pageRows: number[],
): {
  skip: boolean;
  rowspan: number;
  colspan: number;
  /** 内容取自原合并锚点（续页时仍显示左侧标签等） */
  anchorR: number;
  anchorC: number;
} {
  let merge: MergeRegion | undefined = mergeMap.anchors.get(`${r}:${c}`);
  if (!merge && mergeMap.children.has(`${r}:${c}`)) {
    for (const m of mergeMap.anchors.values()) {
      if (r >= m.r1 && r <= m.r2 && c >= m.c1 && c <= m.c2) {
        merge = m;
        break;
      }
    }
  }
  if (!merge) {
    return { skip: false, rowspan: 1, colspan: 1, anchorR: r, anchorC: c };
  }

  const mergeRowsOnPage = pageRows.filter((pr) => pr >= merge!.r1 && pr <= merge!.r2);
  if (!mergeRowsOnPage.length) {
    return { skip: true, rowspan: 1, colspan: 1, anchorR: merge.r1, anchorC: merge.c1 };
  }

  const localFirst = mergeRowsOnPage[0]!;
  // 非本页该合并的左上角 → 全部 skip（含横向子格、纵向续行）
  if (r !== localFirst || c !== merge.c1) {
    return { skip: true, rowspan: 1, colspan: 1, anchorR: merge.r1, anchorC: merge.c1 };
  }

  // rowspan = 从 localFirst 起、连续落在合并区内的本页行数（按本页 <tr> 顺序）
  let rowspan = 0;
  const startIdx = pageRows.indexOf(localFirst);
  for (let i = startIdx; i < pageRows.length; i += 1) {
    const pr = pageRows[i]!;
    if (pr < merge.r1 || pr > merge.r2) break;
    rowspan += 1;
  }

  return {
    skip: false,
    rowspan: Math.max(1, rowspan),
    colspan: Math.max(1, merge.c2 - merge.c1 + 1),
    anchorR: merge.r1,
    anchorC: merge.c1,
  };
}

/** 跨页铺满图：整图高度 + 本页片段起点，用于切片而不是把整图 cover 进细条 */
export function computeFillImageSlice(
  merge: MergeRegion | undefined,
  pageStartR: number,
  pageRowspan: number,
  pageRows: number[],
  rowHAt: (r: number) => number,
): { fragmentH: number; totalH: number; offsetY: number } {
  if (!merge) {
    const startIdx = pageRows.indexOf(pageStartR);
    const rr = startIdx >= 0 ? pageRows[startIdx] : pageStartR;
    const h = Math.max(20, rowHAt(rr ?? pageStartR));
    return { fragmentH: h, totalH: h, offsetY: 0 };
  }
  let totalH = 0;
  let offsetY = 0;
  for (let rr = merge.r1; rr <= merge.r2; rr += 1) {
    const h = rowHAt(rr);
    totalH += h;
    if (rr < pageStartR) offsetY += h;
  }
  let fragmentH = 0;
  const startIdx = pageRows.indexOf(pageStartR);
  for (let i = 0; i < pageRowspan; i += 1) {
    const rr = pageRows[startIdx + i];
    if (rr === undefined) break;
    fragmentH += rowHAt(rr);
  }
  return {
    fragmentH: Math.max(20, fragmentH || rowHAt(pageStartR)),
    totalH: Math.max(20, totalH),
    offsetY,
  };
}

/**
 * 本行是否为「铺满格图片」合并区的起始行。
 * 整块能放进一页时不要拆；高于一页时允许拆，由预览按切片裁切。
 */
export function findFillImageMergeBlockAt(
  r: number,
  maxC: number,
  cells: Cell[][],
  mergeMap: PreviewMergeMap,
): MergeRegion | null {
  for (let c = 0; c <= maxC; c += 1) {
    const cell = cells[r]?.[c];
    if (!cell) continue;
    const merge = mergeMap.anchors.get(`${r}:${c}`);
    if (!merge || merge.r1 !== r || merge.c1 !== c) continue;
    if (merge.r2 <= merge.r1) continue;
    if (cellUsesFillSlotImage(cell) || cell.previewMedia?.imageUrl) {
      return merge;
    }
  }
  return null;
}

/** 与预览 .preview-cell line-height:1.4、pt→px 一致，用于切片贴行框 */
export function previewLineHeightPx(fontSizePt = 12): number {
  // 不把 CSS 实际 line-height 舍入到 0.01px；长页多行累积后也必须与浏览器布局一致。
  return fontSizePt * (96 / 72) * 1.4;
}

/** CellStyle 字号按 pt 保存；未指定字号时，预览基础字号为 12 CSS px（等于 9pt）。 */
export function resolvePreviewRowLineHeightPx(fontSizesPt: Array<number | undefined>): number {
  const validSizes = fontSizesPt.filter(
    (fontSize): fontSize is number => Number.isFinite(fontSize) && Number(fontSize) > 0,
  );
  const fontSizePt = validSizes.length ? Math.max(...validSizes) : 9;
  return previewLineHeightPx(fontSizePt);
}

/**
 * A sliced table row has no cell padding, but collapsed top/bottom borders still
 * occupy part of its outer frame. Return their combined half-width contribution
 * so the text clip can be budgeted inside the actual row box.
 */
export function getCollapsedRowVerticalBorderOverheadPx(
  cells: ReadonlyArray<{ skip?: boolean; borderStyle?: string }>,
): number {
  let top = 0;
  let bottom = 0;
  for (const cell of cells) {
    if (cell.skip || !cell.borderStyle) continue;
    for (const match of cell.borderStyle.matchAll(/\bborder-(top|bottom)\s*:\s*([\d.]+)px\b/gi)) {
      const width = Number(match[2]);
      if (!Number.isFinite(width) || width <= 0) continue;
      if (match[1]?.toLowerCase() === 'top') top = Math.max(top, width);
      else bottom = Math.max(bottom, width);
    }
  }
  return (top + bottom) / 2;
}

/**
 * Derive the room available to a sliced row from the rendered page geometry.
 * The table row's frame may be taller than its text clip because collapsed
 * borders participate in table layout; measure that difference instead of
 * assuming the estimated rows above occupied exactly their declared heights.
 */
export function measurePreviewSliceBudget(input: {
  bodyBottomPx: number;
  rowTopPx: number;
  rowOuterHeightPx: number;
  clipHeightPx: number;
  scaleY?: number;
}): { outerRoomPx: number; frameOverheadPx: number; clipRoomPx: number } | null {
  const scaleY = input.scaleY ?? 1;
  if (
    !Number.isFinite(input.bodyBottomPx) ||
    !Number.isFinite(input.rowTopPx) ||
    !Number.isFinite(input.rowOuterHeightPx) ||
    !Number.isFinite(input.clipHeightPx) ||
    !Number.isFinite(scaleY) ||
    scaleY <= 0
  ) {
    return null;
  }
  const outerRoomPx = Math.max(0, (input.bodyBottomPx - input.rowTopPx) / scaleY);
  const frameOverheadPx = Math.max(0, (input.rowOuterHeightPx - input.clipHeightPx) / scaleY);
  return {
    outerRoomPx,
    frameOverheadPx,
    clipRoomPx: Math.max(0, outerRoomPx - frameOverheadPx),
  };
}

/**
 * Use the un-clipped first slice's content flow to measure the complete row.
 * A later slice only exposes its viewport height and must never become the
 * measured height of the whole row.
 */
export function resolvePreviewRowMeasuredCellHeight(input: {
  clipScrollHeightPx: number;
  shiftScrollHeightPx?: number;
  sliced: boolean;
  sliceOffsetPx: number;
  paddingTopPx?: number;
  paddingBottomPx?: number;
}): number {
  if (input.sliced) {
    if (input.sliceOffsetPx > 0.5) return 0;
    return Math.max(0, input.shiftScrollHeightPx ?? input.clipScrollHeightPx);
  }
  return Math.max(
    0,
    input.clipScrollHeightPx + (input.paddingTopPx ?? 0) + (input.paddingBottomPx ?? 0),
  );
}

/**
 * 一行高于本页剩余正文时，按剩余高度切段。
 * 第一段用 firstRoom，后续段用 nextRoom（新页去掉表头后的正文高度）。
 * 切高向下贴齐行高，避免半截字；尾段必须保留，禁止丢字。
 * 空尾页由实测行高收紧后自然消失（首片已够整行高则只返回一片）。
 */
export function sliceRowAcrossPages(
  rowHeight: number,
  firstRoom: number,
  nextRoom: number,
  linePx = previewLineHeightPx(),
  leadingInsetPx = 2,
): { heightPx: number; shiftPx: number }[] {
  if (rowHeight <= 0.5) return [];
  if (firstRoom >= rowHeight - 0.5) {
    return [{ heightPx: rowHeight, shiftPx: 0 }];
  }
  if (linePx >= 1 && firstRoom < Math.max(0, leadingInsetPx) + linePx) return [];

  const snapDown = (room: number, inset: number): number => {
    if (room <= 0) return 0;
    if (linePx < 1) return room;
    // 切片单元格自身 padding 为 0，内容层有 2px 顶内边距；首个切口须
    // 落在「顶内边距 + 完整行高」上，否则虽按行高取整仍会切过字形底部。
    const availableForLines = room - inset;
    const lines = Math.floor(availableForLines / linePx);
    if (lines <= 0) return 0;
    return inset + lines * linePx;
  };

  const slices: { heightPx: number; shiftPx: number }[] = [];
  let remain = rowHeight;
  let shift = 0;
  let room = firstRoom;
  while (remain > 0.5) {
    const rawAvail = room > 1 ? room : nextRoom;
    if (rawAvail < 1) break;
    const inset = shift <= 0.5 ? Math.max(0, leadingInsetPx) : 0;
    const available = snapDown(rawAvail, inset);
    // 当前位置连一个完整字形行框都放不下时，不制造半行切片；让调用方
    // 在排分页时先为该行换到有足够正文空间的页面。
    if (available < 1) break;

    if (remain <= available + 0.5) {
      slices.push({ heightPx: remain, shiftPx: shift });
      break;
    }

    const heightPx = Math.min(remain, available);
    slices.push({ heightPx, shiftPx: shift });
    shift += heightPx;
    remain -= heightPx;
    room = nextRoom;
  }
  return slices;
}

/** 按列宽估算换行后行高（分页与渲染必须同一套；略保守以免低估丢尾） */
export function estimateTextLines(text: string, widthPx: number, fontSizePt = 12): number {
  const raw = String(text ?? '').replace(/\r/g, '');
  if (!raw) return 1;
  const fontPx = Math.max(10, fontSizePt * (96 / 72));
  // 0.9：预留字距/padding，避免行数估少导致尾文被裁
  const charsPerLine = Math.max(1, (widthPx * 0.9) / fontPx);
  let lines = 0;
  for (const para of raw.split('\n')) {
    let units = 0;
    for (const ch of para) {
      units += /[\u4E00-\u9FFF\u3000-\u303F\uFF00-\uFFEF]/.test(ch) ? 1 : 0.62;
    }
    lines += Math.max(1, Math.ceil(units / charsPerLine));
  }
  return Math.max(1, lines);
}
