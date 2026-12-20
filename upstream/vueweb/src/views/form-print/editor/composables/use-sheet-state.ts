import { reactive } from 'vue';
import {
  type ActiveCell,
  type Cell,
  type CellBinding,
  type CellStyle,
  type FillWidthBand,
  type LooseSideLabelEntry,
  type MergeRegion,
  type PageHeaderFooter,
  type PaperSettings,
  type PrintOptions,
  type ReferenceBackground,
  SHEET_DEFAULTS,
  type SelectionRange,
  type SubformRegionV2,
  type TemplateData,
  keyOf,
  makeCell,
  makeDefaultPaper,
  makeDefaultPrintOptions,
} from '../types';
import { getPrintableContentSizePx } from '../utils/paper-size';
import { lookupSubformRows } from '../utils/print-instance-lookup';
import {
  inferLooseSideLabelsFromSheet,
  shiftLooseSideLabelsForRows,
  shiftLooseSideLabelsInRowBand,
} from '../utils/row-band-layout';
import { alignRowsForRectangularMerge } from '../utils/sheet-merge-geometry';
import { softMigrateFieldImageConfig } from '../utils/image-fill-slot';
import {
  cloneTemplateForHistory,
  cloneTemplateKeepingImageRefs,
} from '../utils/history-image-stash';
import { ensureSingleRowFillBand, removeFillWidthBandsForRows } from '../utils/sheet-fill-width';

/** 插入图 / 字段图（本地判断，避免引入会拖到 .vue 的模块） */
function isPrintImageCell(cell: Cell | null | undefined): boolean {
  if (!cell?.binding) return false;
  if (cell.binding.type === 'static_image') return true;
  if (cell.binding.type !== 'field') return false;
  const ft = String(cell.binding.fieldType || '').toLowerCase();
  if (
    ft === 'image_upload' ||
    ft === 'signature_pad' ||
    ft === 'image' ||
    ft === 'photo' ||
    ft === 'picture'
  ) {
    return true;
  }
  const code = (cell.binding.fieldCode || '').toLowerCase();
  return (
    code.includes('image') ||
    code.includes('photo') ||
    code.includes('picture') ||
    code.includes('signature')
  );
}

/** 自动调整测宽用的样例数据（真实单据或预览演示实例） */
export interface AutoFitSampleData {
  root_values?: Record<string, unknown>;
  subform_values?: Record<string, Record<string, unknown>[]>;
}

export interface SheetState {
  cells: Cell[][];
  rowHeights: number[];
  colWidths: number[];
  merges: MergeRegion[];
  printOptions: PrintOptions;
  paper: PaperSettings;
  referenceBackground: ReferenceBackground | null;
  repeatRows: number[];
  pageHeader: PageHeaderFooter | null;
  pageFooter: PageHeaderFooter | null;
  subformRegions: SubformRegionV2[];
  fillWidthBands: FillWidthBand[];
  looseSideLabels: LooseSideLabelEntry[];
  selection: SelectionRange;
  active: ActiveCell;
  editing: { r: number; c: number; original: string } | null;
}

function createEmptyGrid(): Cell[][] {
  return Array.from({ length: SHEET_DEFAULTS.rows }, () =>
    Array.from({ length: SHEET_DEFAULTS.cols }, makeCell),
  );
}

export function useSheetState(_systemId?: number, _columnId?: number) {
  const state = reactive<SheetState>({
    cells: createEmptyGrid(),
    rowHeights: Array.from({ length: SHEET_DEFAULTS.rows }, () => SHEET_DEFAULTS.defaultRowHeight),
    colWidths: Array.from({ length: SHEET_DEFAULTS.cols }, () => SHEET_DEFAULTS.defaultColWidth),
    merges: [],
    printOptions: makeDefaultPrintOptions(),
    paper: makeDefaultPaper(),
    referenceBackground: null,
    repeatRows: [],
    pageHeader: null,
    pageFooter: null,
    subformRegions: [],
    fillWidthBands: [],
    looseSideLabels: [],
    selection: { r1: 0, c1: 0, r2: 0, c2: 0 },
    active: { r: 0, c: 0 },
    editing: null,
  });

  function cellAt(r: number, c: number): Cell | null {
    return state.cells[r]?.[c] ?? null;
  }

  function setCellValue(
    r: number,
    c: number,
    value: string,
    binding: CellBinding | null = null,
  ): void {
    const row = state.cells[r];
    const prev = row?.[c];
    if (!row || !prev) return;
    // 替换格子对象，避免仅改字段时偶发不触发格子文案重绘
    row[c] = {
      value,
      style: prev.style,
      merge: prev.merge,
      binding,
    };
  }

  function setCellStyle(r: number, c: number, patch: Partial<CellStyle>): void {
    const cell = cellAt(r, c);
    if (!cell) return;
    cell.style = { ...cell.style, ...patch };
  }

  function getMergeAt(r: number, c: number): MergeRegion | null {
    return state.merges.find((m) => r >= m.r1 && r <= m.r2 && c >= m.c1 && c <= m.c2) ?? null;
  }

  function mergeRegionsOverlap(a: MergeRegion, b: MergeRegion): boolean {
    return !(a.r2 < b.r1 || a.r1 > b.r2 || a.c2 < b.c1 || a.c1 > b.c2);
  }

  /**
   * 兼容旧版二次合并留下的交叉数据：后写入的合并区优先。
   * 新的大合并通常追加在数组末尾，因此会吸收旧的小合并，而不是保存时直接失败。
   */
  function removeOverlappingMergesKeepNewest(): boolean {
    const keptNewestFirst: MergeRegion[] = [];
    let changed = false;
    for (let i = state.merges.length - 1; i >= 0; i -= 1) {
      const merge = state.merges[i]!;
      if (keptNewestFirst.some((kept) => mergeRegionsOverlap(merge, kept))) {
        changed = true;
        continue;
      }
      keptNewestFirst.push(merge);
    }
    if (changed) state.merges = keptNewestFirst.reverse();
    return changed;
  }

  function normalizeCell(
    r: number,
    c: number,
  ): { r: number; c: number; merge: MergeRegion | null } {
    const merge = getMergeAt(r, c);
    return merge ? { r: merge.r1, c: merge.c1, merge } : { r, c, merge: null };
  }

  function expandSelectionForMerges(sel: SelectionRange): SelectionRange {
    const s = {
      r1: Math.min(sel.r1, sel.r2),
      c1: Math.min(sel.c1, sel.c2),
      r2: Math.max(sel.r1, sel.r2),
      c2: Math.max(sel.c1, sel.c2),
    };
    // 列头/行头整列(行)选中时，不因合并单元格扩张选区（与 Excel 一致）
    const isColHeaderSel = s.r1 === 0 && s.r2 === SHEET_DEFAULTS.rows - 1;
    const isRowHeaderSel = s.c1 === 0 && s.c2 === SHEET_DEFAULTS.cols - 1;
    if (isColHeaderSel || isRowHeaderSel) {
      return s;
    }
    let changed = true;
    while (changed) {
      changed = false;
      for (const m of state.merges) {
        const touches = !(m.r2 < s.r1 || m.r1 > s.r2 || m.c2 < s.c1 || m.c1 > s.c2);
        const contains = m.r1 >= s.r1 && m.r2 <= s.r2 && m.c1 >= s.c1 && m.c2 <= s.c2;
        if (touches && !contains) {
          s.r1 = Math.min(s.r1, m.r1);
          s.c1 = Math.min(s.c1, m.c1);
          s.r2 = Math.max(s.r2, m.r2);
          s.c2 = Math.max(s.c2, m.c2);
          changed = true;
        }
      }
    }
    return s;
  }

  function normalizedSelection(): SelectionRange {
    return expandSelectionForMerges(state.selection);
  }

  function sumRange(arr: number[], start: number, end: number): number {
    let n = 0;
    for (let i = start; i <= end; i += 1) n += arr[i] ?? 0;
    return n;
  }

  function xOf(c: number): number {
    let x = 0;
    for (let i = 0; i < c; i += 1) x += state.colWidths[i] ?? 0;
    return x;
  }

  function yOf(r: number): number {
    let y = 0;
    for (let i = 0; i < r; i += 1) y += state.rowHeights[i] ?? 0;
    return y;
  }

  function totalWidth(): number {
    return state.colWidths.reduce((a, b) => a + b, 0);
  }

  function totalHeight(): number {
    return state.rowHeights.reduce((a, b) => a + b, 0);
  }

  function rebuildMergeMarkers(): void {
    for (let r = 0; r < SHEET_DEFAULTS.rows; r += 1) {
      for (let c = 0; c < SHEET_DEFAULTS.cols; c += 1) {
        const cell = cellAt(r, c);
        if (cell) cell.merge = null;
      }
    }
    state.merges = state.merges.filter(
      (m) => m.r1 >= 0 && m.c1 >= 0 && m.r2 < SHEET_DEFAULTS.rows && m.c2 < SHEET_DEFAULTS.cols,
    );
    for (const m of state.merges) {
      for (let r = m.r1; r <= m.r2; r += 1) {
        for (let c = m.c1; c <= m.c2; c += 1) {
          const cell = cellAt(r, c);
          if (!cell) continue;
          cell.merge =
            r === m.r1 && c === m.c1
              ? { rows: m.r2 - m.r1 + 1, cols: m.c2 - m.c1 + 1 }
              : { parent: keyOf(m.r1, m.c1) };
        }
      }
    }
  }

  /** 拆开覆盖 (r,c) 的合并；默认保留各格内容（拖入字段时用，避免整行蓝选） */
  function unmergeAt(r: number, c: number, clearContent = false): boolean {
    const existing = getMergeAt(r, c);
    if (!existing) return false;
    if (existing.r1 === existing.r2 && existing.c1 === existing.c2) return false;
    state.merges = state.merges.filter((m) => m !== existing);
    for (let rr = existing.r1; rr <= existing.r2; rr += 1) {
      for (let cc = existing.c1; cc <= existing.c2; cc += 1) {
        const cell = cellAt(rr, cc);
        if (!cell) continue;
        cell.merge = null;
        if (clearContent) {
          cell.value = '';
          cell.binding = null;
        }
      }
    }
    return true;
  }

  function toggleMerge(): string {
    if (removeOverlappingMergesKeepNewest()) rebuildMergeMarkers();
    const s = normalizedSelection();
    const existing = state.merges.find(
      (m) => m.r1 === s.r1 && m.c1 === s.c1 && m.r2 === s.r2 && m.c2 === s.c2,
    );

    // 选区恰好就是一个合并区时才执行取消合并。
    // 选区比旧合并区更大时，旧区应被下面的新合并吸收，不能只拆旧区。
    if (existing) {
      state.merges = state.merges.filter((m) => m !== existing);
      for (let r = existing.r1; r <= existing.r2; r += 1) {
        for (let c = existing.c1; c <= existing.c2; c += 1) {
          const cell = cellAt(r, c);
          if (cell) cell.merge = null;
        }
      }
      return 'unmerged';
    }

    if (s.r1 === s.r2 && s.c1 === s.c2) return 'single';

    const geometryResult = alignRowsForRectangularMerge(state, s, {
      xOfSharedCol: xOf,
      fastSumSharedCols: (c1, c2) => sumRange(state.colWidths, c1, c2),
    });
    if (geometryResult === 'conflict-side-label') return 'geometry-conflict-side-label';
    if (geometryResult === 'conflict-no-fill-band') return 'geometry-conflict-no-fill-band';
    if (geometryResult === 'conflict-cannot-scale') return 'geometry-conflict-cannot-scale';
    if (geometryResult === 'conflict-verify-failed') return 'geometry-conflict-verify-failed';
    if (geometryResult !== 'unchanged' && geometryResult !== 'aligned') {
      return 'geometry-conflict';
    }

    const intersectingMerges = state.merges.filter((m) => mergeRegionsOverlap(m, s));
    const topLeft = cellAt(s.r1, s.c1);
    const activeMerge = getMergeAt(state.active.r, state.active.c);
    const sourceCandidates = [
      topLeft,
      activeMerge ? cellAt(activeMerge.r1, activeMerge.c1) : null,
      ...intersectingMerges.map((m) => cellAt(m.r1, m.c1)),
    ].filter((cell): cell is Cell => Boolean(cell));
    const source =
      sourceCandidates.find((cell) => Boolean(cell.binding) || Boolean(cell.value)) ??
      topLeft ??
      sourceCandidates[0] ??
      null;
    const value = source?.value ?? '';
    const binding = source?.binding ?? null;
    const sourceStyle = source?.style ? { ...source.style } : {};
    // 合并前收集外框边：合并后只保留外轮廓，中间不再有分隔线
    let edgeTop = false;
    let edgeBottom = false;
    let edgeLeft = false;
    let edgeRight = false;
    let edgeWidth: number | undefined;
    for (let r = s.r1; r <= s.r2; r += 1) {
      for (let c = s.c1; c <= s.c2; c += 1) {
        const cell = cellAt(r, c);
        if (!cell?.style.border) continue;
        const owner = state.merges.find((m) => r >= m.r1 && r <= m.r2 && c >= m.c1 && c <= m.c2);
        if (owner && (r !== owner.r1 || c !== owner.c1)) continue;
        const b = cell.style.border;
        const visualR1 = owner?.r1 ?? r;
        const visualR2 = owner?.r2 ?? r;
        const visualC1 = owner?.c1 ?? c;
        const visualC2 = owner?.c2 ?? c;
        if (visualR1 === s.r1 && b.top) edgeTop = true;
        if (visualR2 === s.r2 && b.bottom) edgeBottom = true;
        if (visualC1 === s.c1 && b.left) edgeLeft = true;
        if (visualC2 === s.c2 && b.right) edgeRight = true;
        if (cell.style.borderWidth) edgeWidth = Math.max(edgeWidth ?? 0, cell.style.borderWidth);
      }
    }

    // 二次/多次合并：旧合并区由新矩形整体替换，禁止留下相交的 merges。
    state.merges = state.merges.filter((m) => !mergeRegionsOverlap(m, s));
    state.merges.push({ r1: s.r1, c1: s.c1, r2: s.r2, c2: s.c2 });
    for (let r = s.r1; r <= s.r2; r += 1) {
      for (let c = s.c1; c <= s.c2; c += 1) {
        const cell = cellAt(r, c);
        if (!cell) continue;
        if (r === s.r1 && c === s.c1) {
          cell.merge = { rows: s.r2 - s.r1 + 1, cols: s.c2 - s.c1 + 1 };
        } else {
          cell.value = '';
          cell.binding = null;
          cell.merge = { parent: keyOf(s.r1, s.c1) };
          // 子格清掉边框，避免数据层仍像「多格」
          cell.style = { ...cell.style, border: {}, borderWidth: undefined };
        }
      }
    }
    const anchor = cellAt(s.r1, s.c1);
    if (anchor) {
      anchor.value = value;
      anchor.binding = binding;
      // 锚点原来的边可能位于新合并区内部（最常见是首行 bottom）。
      // 无论外框是否存在都重写，只保留整个选区的四周，不能把内部边带进合并格。
      anchor.style = {
        ...sourceStyle,
        border: { top: edgeTop, bottom: edgeBottom, left: edgeLeft, right: edgeRight },
        borderWidth: edgeTop || edgeBottom || edgeLeft || edgeRight ? edgeWidth : undefined,
      };
    }
    return 'merged';
  }

  function insertRows(at: number, count = 1): void {
    const safeAt = Math.max(0, Math.min(SHEET_DEFAULTS.rows - 1, Math.floor(at)));
    const safeCount = Math.max(0, Math.min(SHEET_DEFAULTS.rows - safeAt, Math.floor(count)));
    if (safeCount <= 0) return;
    for (let i = 0; i < safeCount; i += 1) {
      state.cells.splice(safeAt, 0, Array.from({ length: SHEET_DEFAULTS.cols }, makeCell));
      state.cells.length = SHEET_DEFAULTS.rows;
      state.rowHeights.splice(safeAt, 0, SHEET_DEFAULTS.defaultRowHeight);
      state.rowHeights.length = SHEET_DEFAULTS.rows;
    }
    for (const m of state.merges) {
      if (m.r1 >= safeAt) {
        m.r1 += safeCount;
        m.r2 += safeCount;
      } else if (m.r2 >= safeAt) {
        m.r2 += safeCount;
      }
    }
    // 固定网格插入行后，末端被挤出的部分裁到最后一行，避免仍有可见单元格的合并区被丢弃。
    state.merges = state.merges
      .filter((m) => m.r1 < SHEET_DEFAULTS.rows)
      .map((m) => ({ ...m, r2: Math.min(m.r2, SHEET_DEFAULTS.rows - 1) }))
      .filter((m) => m.r2 >= m.r1);
    state.repeatRows = state.repeatRows.map((r) => (r >= safeAt ? r + safeCount : r));
    for (const b of state.fillWidthBands) {
      if (b.r1 >= safeAt) {
        b.r1 += safeCount;
        b.r2 += safeCount;
      } else if (b.r2 >= safeAt) {
        b.r2 += safeCount;
      }
    }
    for (const sr of state.subformRegions) {
      const end = sr.anchorRow + sr.spanRows;
      if (sr.anchorRow >= safeAt) {
        sr.anchorRow += safeCount;
      } else if (end > safeAt) {
        const local = safeAt - sr.anchorRow;
        sr.spanRows += safeCount;
        if (Array.isArray(sr.cells)) {
          const cols = sr.cells[0]?.length ?? sr.spanCols;
          for (let i = 0; i < safeCount; i += 1) {
            sr.cells.splice(local, 0, Array.from({ length: cols }, makeCell));
          }
        }
        if (Array.isArray(sr.rowHeights)) {
          for (let i = 0; i < safeCount; i += 1) {
            sr.rowHeights.splice(local, 0, SHEET_DEFAULTS.defaultRowHeight);
          }
        }
      }
    }
    shiftLooseSideLabelsForRows(state.looseSideLabels, safeAt, safeCount);
    rebuildMergeMarkers();
  }

  function deleteRows(at: number, count = 1): void {
    const safeAt = Math.max(0, Math.min(SHEET_DEFAULTS.rows - 1, Math.floor(at)));
    const safeCount = Math.max(0, Math.min(SHEET_DEFAULTS.rows - safeAt, Math.floor(count)));
    if (safeCount <= 0) return;
    const delEnd = safeAt + safeCount;
    state.cells.splice(safeAt, safeCount);
    while (state.cells.length < SHEET_DEFAULTS.rows) {
      state.cells.push(Array.from({ length: SHEET_DEFAULTS.cols }, makeCell));
    }
    state.rowHeights.splice(safeAt, safeCount);
    while (state.rowHeights.length < SHEET_DEFAULTS.rows) {
      state.rowHeights.push(SHEET_DEFAULTS.defaultRowHeight);
    }
    state.merges = state.merges
      .map((m) => {
        if (m.r2 < safeAt) return m;
        if (m.r1 >= delEnd) return { ...m, r1: m.r1 - safeCount, r2: m.r2 - safeCount };
        if (m.r1 >= safeAt && m.r2 < delEnd) return null;
        if (m.r1 < safeAt && m.r2 >= delEnd) return { ...m, r2: m.r2 - safeCount };
        if (m.r1 < safeAt) return { ...m, r2: safeAt - 1 };
        return { ...m, r1: safeAt, r2: m.r2 - safeCount };
      })
      .filter((m): m is MergeRegion => m !== null && m.r2 >= m.r1 && m.c2 >= m.c1);
    state.repeatRows = state.repeatRows
      .filter((r) => r < safeAt || r >= delEnd)
      .map((r) => (r >= delEnd ? r - safeCount : r));
    state.fillWidthBands = state.fillWidthBands
      .map((b) => {
        if (b.r2 < safeAt) return b;
        if (b.r1 >= delEnd) return { ...b, r1: b.r1 - safeCount, r2: b.r2 - safeCount };
        if (b.r1 >= safeAt && b.r2 < delEnd) return null;
        if (b.r1 < safeAt && b.r2 >= delEnd) return { ...b, r2: b.r2 - safeCount };
        if (b.r1 < safeAt) return { ...b, r2: safeAt - 1 };
        return { ...b, r1: safeAt, r2: b.r2 - safeCount };
      })
      .filter((b): b is FillWidthBand => b !== null && b.r2 >= b.r1);

    const keepRegions: SubformRegionV2[] = [];
    for (const sr of state.subformRegions) {
      const end = sr.anchorRow + sr.spanRows;
      if (end <= safeAt) {
        keepRegions.push(sr);
        continue;
      }
      if (sr.anchorRow >= delEnd) {
        sr.anchorRow -= safeCount;
        keepRegions.push(sr);
        continue;
      }
      if (sr.anchorRow >= safeAt && end <= delEnd) continue;
      const overlapStart = Math.max(sr.anchorRow, safeAt);
      const overlapEnd = Math.min(end, delEnd);
      const removed = Math.max(0, overlapEnd - overlapStart);
      const localCut = Math.max(0, safeAt - sr.anchorRow);
      if (Array.isArray(sr.cells)) sr.cells.splice(localCut, removed);
      if (Array.isArray(sr.rowHeights)) sr.rowHeights.splice(localCut, removed);
      if (sr.anchorRow >= safeAt) sr.anchorRow = safeAt;
      sr.spanRows = Math.max(1, sr.spanRows - removed);
      keepRegions.push(sr);
    }
    state.subformRegions = keepRegions;
    shiftLooseSideLabelsForRows(state.looseSideLabels, safeAt, -safeCount);
    rebuildMergeMarkers();
  }

  function insertCols(at: number, count = 1): void {
    const safeAt = Math.max(0, Math.min(SHEET_DEFAULTS.cols - 1, Math.floor(at)));
    const safeCount = Math.max(0, Math.min(SHEET_DEFAULTS.cols - safeAt, Math.floor(count)));
    if (safeCount <= 0) return;
    for (const row of state.cells) {
      for (let i = 0; i < safeCount; i += 1) row.splice(safeAt, 0, makeCell());
      row.length = SHEET_DEFAULTS.cols;
    }
    for (let i = 0; i < safeCount; i += 1)
      state.colWidths.splice(safeAt, 0, SHEET_DEFAULTS.defaultColWidth);
    state.colWidths.length = SHEET_DEFAULTS.cols;
    for (const m of state.merges) {
      if (m.c1 >= safeAt) {
        m.c1 += safeCount;
        m.c2 += safeCount;
      } else if (m.c2 >= safeAt) {
        m.c2 += safeCount;
      }
    }
    // 固定网格插入列后，末端被挤出的部分裁到最后一列，保留剩余矩形。
    state.merges = state.merges
      .filter((m) => m.c1 < SHEET_DEFAULTS.cols)
      .map((m) => ({ ...m, c2: Math.min(m.c2, SHEET_DEFAULTS.cols - 1) }))
      .filter((m) => m.c2 >= m.c1);
    for (const b of state.fillWidthBands) {
      if (b.c1 >= safeAt) {
        b.c1 += safeCount;
        b.c2 += safeCount;
      } else if (b.c2 >= safeAt) {
        const local = safeAt - b.c1;
        for (let i = 0; i < safeCount; i += 1) {
          b.colWidths.splice(local, 0, SHEET_DEFAULTS.defaultColWidth);
        }
        b.c2 += safeCount;
      }
    }
    for (const sr of state.subformRegions) {
      const end = sr.anchorCol + sr.spanCols;
      if (sr.anchorCol >= safeAt) {
        sr.anchorCol += safeCount;
      } else if (end > safeAt) {
        const local = safeAt - sr.anchorCol;
        sr.spanCols += safeCount;
        if (Array.isArray(sr.cells)) {
          for (const row of sr.cells) {
            for (let i = 0; i < safeCount; i += 1) row.splice(local, 0, makeCell());
          }
        }
        if (Array.isArray(sr.colWidths)) {
          for (let i = 0; i < safeCount; i += 1) {
            sr.colWidths.splice(local, 0, SHEET_DEFAULTS.defaultColWidth);
          }
        }
      }
    }
    rebuildMergeMarkers();
  }

  function copyCellContent(src: Cell): Cell {
    const dst = makeCell();
    dst.value = src.value;
    if (src.binding) dst.binding = { ...src.binding } as CellBinding;
    if (src.style && Object.keys(src.style).length) {
      const s = src.style;
      dst.style = { ...s, border: s.border ? { ...s.border } : undefined };
    }
    return dst;
  }

  /**
   * 在 r1..r2 行带、atCol 处插入单元格：仅该行带内右侧格右移（不是整列插入）。
   * 用于「栏」及「插入单元格→右移」。
   */
  function insertCellsLeftInRowBand(r1: number, r2: number, atCol: number): boolean {
    const maxR = SHEET_DEFAULTS.rows - 1;
    const maxC = SHEET_DEFAULTS.cols - 1;
    const bandR1 = Math.max(0, Math.min(maxR, Math.floor(r1)));
    const bandR2 = Math.max(bandR1, Math.min(maxR, Math.floor(r2)));
    const at = Math.max(0, Math.min(maxC, Math.floor(atCol)));
    if (at >= maxC) return false;

    for (let r = bandR1; r <= bandR2; r += 1) {
      const row = state.cells[r];
      if (!row) continue;
      for (let c = maxC; c > at; c -= 1) {
        row[c] = copyCellContent(row[c - 1]!);
      }
      row[at] = makeCell();
    }

    for (const m of state.merges) {
      if (m.r1 < bandR1 || m.r2 > bandR2) continue;
      if (m.c1 >= at) {
        m.c1 += 1;
        m.c2 += 1;
      } else if (m.c2 >= at) {
        m.c2 += 1;
      }
    }

    const nextBands: import('../types').FillWidthBand[] = [];
    for (const b of state.fillWidthBands) {
      if (b.r2 < bandR1 || b.r1 > bandR2) {
        nextBands.push(b);
        continue;
      }
      if (b.r1 < bandR1) {
        nextBands.push({
          ...b,
          id: `${b.id}_pre_${bandR1}`,
          r2: bandR1 - 1,
          colWidths: [...b.colWidths],
        });
      }
      if (b.r2 > bandR2) {
        nextBands.push({
          ...b,
          id: `${b.id}_post_${bandR2}`,
          r1: bandR2 + 1,
          colWidths: [...b.colWidths],
        });
      }
      const mid: import('../types').FillWidthBand = {
        ...b,
        id: `${b.id}_mid_${bandR1}_${bandR2}`,
        r1: Math.max(b.r1, bandR1),
        r2: Math.min(b.r2, bandR2),
        c1: b.c1,
        c2: b.c2,
        colWidths: [...b.colWidths],
      };
      if (at <= mid.c1) {
        mid.c1 += 1;
        mid.c2 += 1;
      } else if (at <= mid.c2) {
        mid.colWidths.splice(at - mid.c1, 0, SHEET_DEFAULTS.defaultColWidth);
        mid.c2 += 1;
      }
      nextBands.push(mid);
    }
    state.fillWidthBands = nextBands;

    shiftLooseSideLabelsInRowBand(state.looseSideLabels, bandR1, bandR2, at, 1);

    for (const sr of state.subformRegions) {
      const regR2 = sr.anchorRow + sr.spanRows - 1;
      if (regR2 < bandR1 || sr.anchorRow > bandR2) continue;
      // 行带插入：不整体平移 anchorCol（避免上方/下方未插入行错位）；仅在本行带内扩展列
      if (at >= sr.anchorCol && at < sr.anchorCol + sr.spanCols) {
        const local = at - sr.anchorCol;
        sr.spanCols += 1;
        if (Array.isArray(sr.cells)) {
          const ri1 = Math.max(0, bandR1 - sr.anchorRow);
          const ri2 = Math.min(sr.cells.length - 1, bandR2 - sr.anchorRow);
          for (let ri = ri1; ri <= ri2; ri += 1) {
            sr.cells[ri]?.splice(local, 0, makeCell());
          }
        }
        if (Array.isArray(sr.colWidths)) {
          sr.colWidths.splice(local, 0, SHEET_DEFAULTS.defaultColWidth);
        }
      }
    }

    rebuildMergeMarkers();
    return true;
  }

  /**
   * 在 c1..c2 列带、atRow 处插入单元格：仅该列带内下方格下移（不是整行插入）。
   */
  function insertCellsUpInColBand(c1: number, c2: number, atRow: number): boolean {
    const maxR = SHEET_DEFAULTS.rows - 1;
    const maxC = SHEET_DEFAULTS.cols - 1;
    const bandC1 = Math.max(0, Math.min(maxC, Math.floor(c1)));
    const bandC2 = Math.max(bandC1, Math.min(maxC, Math.floor(c2)));
    const at = Math.max(0, Math.min(maxR, Math.floor(atRow)));
    if (at >= maxR) return false;

    for (let c = bandC1; c <= bandC2; c += 1) {
      for (let r = maxR; r > at; r -= 1) {
        state.cells[r]![c] = copyCellContent(state.cells[r - 1]![c]!);
      }
      state.cells[at]![c] = makeCell();
    }

    for (const m of state.merges) {
      if (m.c1 < bandC1 || m.c2 > bandC2) continue;
      if (m.r1 >= at) {
        m.r1 += 1;
        m.r2 += 1;
      } else if (m.r2 >= at) {
        m.r2 += 1;
      }
    }

    for (const b of state.fillWidthBands) {
      if (b.c2 < bandC1 || b.c1 > bandC2) continue;
      if (at <= b.r1) {
        b.r1 += 1;
        b.r2 += 1;
      } else if (at <= b.r2) {
        b.r2 += 1;
      }
    }

    for (const sr of state.subformRegions) {
      const regC2 = sr.anchorCol + sr.spanCols - 1;
      if (regC2 < bandC1 || sr.anchorCol > bandC2) continue;
      if (at <= sr.anchorRow) {
        sr.anchorRow += 1;
      } else if (at < sr.anchorRow + sr.spanRows) {
        const local = at - sr.anchorRow;
        sr.spanRows += 1;
        const cols = sr.cells[0]?.length ?? sr.spanCols;
        if (Array.isArray(sr.cells)) {
          sr.cells.splice(local, 0, Array.from({ length: cols }, makeCell));
        }
        if (Array.isArray(sr.rowHeights)) {
          sr.rowHeights.splice(local, 0, SHEET_DEFAULTS.defaultRowHeight);
        }
      }
    }

    rebuildMergeMarkers();
    return true;
  }

  /** 删除 r1..r2 行带 atCol 格，该行带内右侧格左移（不是整列删除） */
  function deleteCellsLeftInRowBand(r1: number, r2: number, atCol: number): boolean {
    const maxR = SHEET_DEFAULTS.rows - 1;
    const maxC = SHEET_DEFAULTS.cols - 1;
    const bandR1 = Math.max(0, Math.min(maxR, Math.floor(r1)));
    const bandR2 = Math.max(bandR1, Math.min(maxR, Math.floor(r2)));
    const at = Math.max(0, Math.min(maxC, Math.floor(atCol)));

    for (let r = bandR1; r <= bandR2; r += 1) {
      const row = state.cells[r];
      if (!row) continue;
      for (let c = at; c < maxC; c += 1) {
        row[c] = copyCellContent(row[c + 1]!);
      }
      row[maxC] = makeCell();
    }

    for (const m of state.merges) {
      if (m.r1 < bandR1 || m.r2 > bandR2) continue;
      if (m.c1 > at) {
        m.c1 -= 1;
        m.c2 -= 1;
      } else if (m.c2 >= at) {
        m.c2 -= 1;
      }
    }

    state.merges = state.merges.filter(
      (m) => !(m.r1 >= bandR1 && m.r2 <= bandR2 && m.c1 === m.c2 && m.c1 === at),
    );

    for (const b of state.fillWidthBands) {
      if (b.r2 < bandR1 || b.r1 > bandR2) continue;
      if (at < b.c1) {
        b.c1 -= 1;
        b.c2 -= 1;
      } else if (at <= b.c2) {
        b.colWidths.splice(at - b.c1, 1);
        b.c2 -= 1;
      }
    }

    shiftLooseSideLabelsInRowBand(state.looseSideLabels, bandR1, bandR2, at, -1);

    for (const sr of state.subformRegions) {
      const regR2 = sr.anchorRow + sr.spanRows - 1;
      if (regR2 < bandR1 || sr.anchorRow > bandR2) continue;
      if (at < sr.anchorCol) {
        sr.anchorCol -= 1;
      } else if (at < sr.anchorCol + sr.spanCols) {
        const local = at - sr.anchorCol;
        sr.spanCols -= 1;
        if (Array.isArray(sr.cells)) {
          for (const row of sr.cells) row.splice(local, 1);
        }
        if (Array.isArray(sr.colWidths)) {
          sr.colWidths.splice(local, 1);
        }
      }
    }

    rebuildMergeMarkers();
    return true;
  }

  /** 删除 c1..c2 列带 atRow 格，该列带内下方格上移（不是整行删除） */
  function deleteCellsUpInColBand(c1: number, c2: number, atRow: number): boolean {
    const maxR = SHEET_DEFAULTS.rows - 1;
    const maxC = SHEET_DEFAULTS.cols - 1;
    const bandC1 = Math.max(0, Math.min(maxC, Math.floor(c1)));
    const bandC2 = Math.max(bandC1, Math.min(maxC, Math.floor(c2)));
    const at = Math.max(0, Math.min(maxR, Math.floor(atRow)));

    for (let c = bandC1; c <= bandC2; c += 1) {
      for (let r = at; r < maxR; r += 1) {
        state.cells[r]![c] = copyCellContent(state.cells[r + 1]![c]!);
      }
      state.cells[maxR]![c] = makeCell();
    }

    for (const m of state.merges) {
      if (m.c1 < bandC1 || m.c2 > bandC2) continue;
      if (m.r1 > at) {
        m.r1 -= 1;
        m.r2 -= 1;
      } else if (m.r2 >= at) {
        m.r2 -= 1;
      }
    }

    state.merges = state.merges.filter(
      (m) => !(m.c1 >= bandC1 && m.c2 <= bandC2 && m.r1 === m.r2 && m.r1 === at),
    );

    for (const b of state.fillWidthBands) {
      if (b.c2 < bandC1 || b.c1 > bandC2) continue;
      if (at < b.r1) {
        b.r1 -= 1;
        b.r2 -= 1;
      } else if (at <= b.r2) {
        b.r2 -= 1;
      }
    }

    for (const sr of state.subformRegions) {
      const regC2 = sr.anchorCol + sr.spanCols - 1;
      if (regC2 < bandC1 || sr.anchorCol > bandC2) continue;
      if (at < sr.anchorRow) {
        sr.anchorRow -= 1;
      } else if (at < sr.anchorRow + sr.spanRows) {
        const local = at - sr.anchorRow;
        sr.spanRows -= 1;
        if (Array.isArray(sr.cells)) sr.cells.splice(local, 1);
        if (Array.isArray(sr.rowHeights)) sr.rowHeights.splice(local, 1);
      }
    }

    rebuildMergeMarkers();
    return true;
  }

  /** 把主表上已移动的格子写回重叠的子表模板，避免区域数据和格子分叉 */
  function syncSubformCellsFromGrid(r1: number, r2: number, c1: number, c2: number): void {
    for (const sr of state.subformRegions) {
      const regR2 = sr.anchorRow + sr.spanRows - 1;
      const regC2 = sr.anchorCol + sr.spanCols - 1;
      if (regR2 < r1 || sr.anchorRow > r2 || regC2 < c1 || sr.anchorCol > c2) continue;
      if (!Array.isArray(sr.cells)) continue;
      const rowFrom = Math.max(r1, sr.anchorRow);
      const rowTo = Math.min(r2, regR2);
      const colFrom = Math.max(c1, sr.anchorCol);
      const colTo = Math.min(c2, regC2);
      for (let r = rowFrom; r <= rowTo; r += 1) {
        for (let c = colFrom; c <= colTo; c += 1) {
          const src = state.cells[r]?.[c];
          const dst = sr.cells[r - sr.anchorRow]?.[c - sr.anchorCol];
          if (!src || !dst) continue;
          const copied = copyCellContent(src);
          dst.value = copied.value;
          dst.binding = copied.binding ?? null;
          dst.style = copied.style;
        }
      }
    }
  }

  /**
   * 插入单元格并左移：选区及左侧内容向左让位，选区变空，右侧不动。
   * 单格 B24 → 原内容进入 A24，B24 为空。
   */
  function insertCellsShiftLeft(r1: number, r2: number, c1: number, c2: number): boolean {
    const maxR = SHEET_DEFAULTS.rows - 1;
    const maxC = SHEET_DEFAULTS.cols - 1;
    const bandR1 = Math.max(0, Math.min(maxR, Math.floor(r1)));
    const bandR2 = Math.max(bandR1, Math.min(maxR, Math.floor(r2)));
    const bandC1 = Math.max(0, Math.min(maxC, Math.floor(c1)));
    const bandC2 = Math.max(bandC1, Math.min(maxC, Math.floor(c2)));
    if (bandC1 <= 0) return false;
    const n = bandC2 - bandC1 + 1;

    for (let r = bandR1; r <= bandR2; r += 1) {
      const row = state.cells[r];
      if (!row) continue;
      for (let c = 0; c < bandC1; c += 1) {
        row[c] = copyCellContent(row[c + n]!);
      }
      for (let c = bandC1; c <= bandC2; c += 1) row[c] = makeCell();
    }
    syncSubformCellsFromGrid(bandR1, bandR2, 0, bandC2);
    return true;
  }

  /**
   * 插入单元格并上移：选区及上方内容向上让位，选区变空，下方不动。
   * 单格 B24 → 原内容进入 B23，B24 为空。
   */
  function insertCellsShiftUp(c1: number, c2: number, r1: number, r2: number): boolean {
    const maxR = SHEET_DEFAULTS.rows - 1;
    const maxC = SHEET_DEFAULTS.cols - 1;
    const bandC1 = Math.max(0, Math.min(maxC, Math.floor(c1)));
    const bandC2 = Math.max(bandC1, Math.min(maxC, Math.floor(c2)));
    const bandR1 = Math.max(0, Math.min(maxR, Math.floor(r1)));
    const bandR2 = Math.max(bandR1, Math.min(maxR, Math.floor(r2)));
    if (bandR1 <= 0) return false;
    const n = bandR2 - bandR1 + 1;

    for (let c = bandC1; c <= bandC2; c += 1) {
      for (let r = 0; r < bandR1; r += 1) {
        state.cells[r]![c] = copyCellContent(state.cells[r + n]![c]!);
      }
      for (let r = bandR1; r <= bandR2; r += 1) state.cells[r]![c] = makeCell();
    }
    syncSubformCellsFromGrid(0, bandR2, bandC1, bandC2);
    return true;
  }

  /**
   * 删除选区，由左侧格子右移补位，右侧不动。
   * 单格 B24 → A24 进入 B24，A24 为空。
   */
  function deleteCellsShiftRight(r1: number, r2: number, c1: number, c2: number): boolean {
    const maxR = SHEET_DEFAULTS.rows - 1;
    const maxC = SHEET_DEFAULTS.cols - 1;
    const bandR1 = Math.max(0, Math.min(maxR, Math.floor(r1)));
    const bandR2 = Math.max(bandR1, Math.min(maxR, Math.floor(r2)));
    const bandC1 = Math.max(0, Math.min(maxC, Math.floor(c1)));
    const bandC2 = Math.max(bandC1, Math.min(maxC, Math.floor(c2)));
    if (bandC1 <= 0) return false;
    const n = bandC2 - bandC1 + 1;

    for (let r = bandR1; r <= bandR2; r += 1) {
      const row = state.cells[r];
      if (!row) continue;
      for (let c = bandC2; c >= n; c -= 1) {
        row[c] = copyCellContent(row[c - n]!);
      }
      for (let c = 0; c < n; c += 1) row[c] = makeCell();
    }
    syncSubformCellsFromGrid(bandR1, bandR2, 0, bandC2);
    return true;
  }

  /**
   * 删除选区，由上方格子下移补位，下方不动。
   * 单格 B24 → B23 进入 B24，B23 为空。
   */
  function deleteCellsShiftDown(c1: number, c2: number, r1: number, r2: number): boolean {
    const maxR = SHEET_DEFAULTS.rows - 1;
    const maxC = SHEET_DEFAULTS.cols - 1;
    const bandC1 = Math.max(0, Math.min(maxC, Math.floor(c1)));
    const bandC2 = Math.max(bandC1, Math.min(maxC, Math.floor(c2)));
    const bandR1 = Math.max(0, Math.min(maxR, Math.floor(r1)));
    const bandR2 = Math.max(bandR1, Math.min(maxR, Math.floor(r2)));
    if (bandR1 <= 0) return false;
    const n = bandR2 - bandR1 + 1;

    for (let c = bandC1; c <= bandC2; c += 1) {
      for (let r = bandR2; r >= n; r -= 1) {
        state.cells[r]![c] = copyCellContent(state.cells[r - n]![c]!);
      }
      for (let r = 0; r < n; r += 1) state.cells[r]![c] = makeCell();
    }
    syncSubformCellsFromGrid(0, bandR2, bandC1, bandC2);
    return true;
  }

  function deleteCols(at: number, count = 1, opts?: { preserveSubformFields?: boolean }): void {
    const safeAt = Math.max(0, Math.min(SHEET_DEFAULTS.cols - 1, Math.floor(at)));
    const safeCount = Math.max(0, Math.min(SHEET_DEFAULTS.cols - safeAt, Math.floor(count)));
    if (safeCount <= 0) return;
    const delEnd = safeAt + safeCount;
    const preserveRows = new Set<number>();
    if (opts?.preserveSubformFields) {
      for (const sr of state.subformRegions) {
        const end = sr.anchorCol + sr.spanCols;
        if (end <= safeAt || sr.anchorCol >= delEnd) continue;
        for (let r = sr.anchorRow; r < sr.anchorRow + sr.spanRows; r += 1) preserveRows.add(r);
      }
    }
    const rowHitsPreserved = (r1: number, r2: number) => {
      for (let r = r1; r <= r2; r += 1) if (preserveRows.has(r)) return true;
      return false;
    };
    for (let r = 0; r < state.cells.length; r += 1) {
      if (preserveRows.has(r)) continue;
      const row = state.cells[r];
      if (!row) continue;
      row.splice(safeAt, safeCount);
      while (row.length < SHEET_DEFAULTS.cols) row.push(makeCell());
    }
    state.colWidths.splice(safeAt, safeCount);
    while (state.colWidths.length < SHEET_DEFAULTS.cols) {
      state.colWidths.push(SHEET_DEFAULTS.defaultColWidth);
    }
    state.merges = state.merges
      .map((m) => {
        if (rowHitsPreserved(m.r1, m.r2)) return m;
        if (m.c2 < safeAt) return m;
        if (m.c1 >= delEnd) return { ...m, c1: m.c1 - safeCount, c2: m.c2 - safeCount };
        if (m.c1 >= safeAt && m.c2 < delEnd) return null;
        if (m.c1 < safeAt && m.c2 >= delEnd) return { ...m, c2: m.c2 - safeCount };
        if (m.c1 < safeAt) return { ...m, c2: safeAt - 1 };
        return { ...m, c1: safeAt, c2: m.c2 - safeCount };
      })
      .filter((m): m is MergeRegion => m !== null && m.c2 >= m.c1);
    state.fillWidthBands = state.fillWidthBands
      .map((b) => {
        if (rowHitsPreserved(b.r1, b.r2)) return b;
        if (b.c2 < safeAt) return b;
        if (b.c1 >= delEnd) return { ...b, c1: b.c1 - safeCount, c2: b.c2 - safeCount };
        if (b.c1 >= safeAt && b.c2 < delEnd) return null;
        if (b.c1 < safeAt && b.c2 >= delEnd) {
          b.colWidths.splice(safeAt - b.c1, safeCount);
          return { ...b, c2: b.c2 - safeCount };
        }
        if (b.c1 < safeAt) {
          b.colWidths.splice(safeAt - b.c1, b.c2 - safeAt + 1);
          return { ...b, c2: safeAt - 1 };
        }
        b.colWidths.splice(0, delEnd - b.c1);
        return { ...b, c1: safeAt, c2: b.c2 - safeCount };
      })
      .filter(
        (b): b is FillWidthBand =>
          b !== null && b.c2 >= b.c1 && b.colWidths.length === b.c2 - b.c1 + 1,
      );

    const keepRegions: SubformRegionV2[] = [];
    for (const sr of state.subformRegions) {
      const end = sr.anchorCol + sr.spanCols;
      if (end <= safeAt) {
        keepRegions.push(sr);
        continue;
      }
      if (sr.anchorCol >= delEnd) {
        sr.anchorCol -= safeCount;
        keepRegions.push(sr);
        continue;
      }
      if (opts?.preserveSubformFields) {
        keepRegions.push(sr);
        continue;
      }
      if (sr.anchorCol >= safeAt && end <= delEnd) continue;
      const overlapStart = Math.max(sr.anchorCol, safeAt);
      const overlapEnd = Math.min(end, delEnd);
      const removed = Math.max(0, overlapEnd - overlapStart);
      const localCut = Math.max(0, safeAt - sr.anchorCol);
      if (Array.isArray(sr.cells)) {
        for (const row of sr.cells) row.splice(localCut, removed);
      }
      if (Array.isArray(sr.colWidths)) sr.colWidths.splice(localCut, removed);
      if (sr.anchorCol >= safeAt) sr.anchorCol = safeAt;
      sr.spanCols = Math.max(1, sr.spanCols - removed);
      keepRegions.push(sr);
    }
    state.subformRegions = keepRegions;
    rebuildMergeMarkers();
  }

  /**
   * 整列搬家：单元格 / 列宽 / 合并 / 铺满带 / 子表锚点一起动。
   * insertBefore = 落点「插到该列之前」（搬动前坐标系）；落在自身区间内则 noop。
   */
  function moveCols(from: number, count: number, insertBefore: number): boolean {
    const cols = SHEET_DEFAULTS.cols;
    const safeFrom = Math.max(0, Math.min(cols - 1, Math.floor(from)));
    const safeCount = Math.max(0, Math.min(cols - safeFrom, Math.floor(count)));
    if (safeCount <= 0) return false;
    const dest = Math.max(0, Math.min(cols, Math.floor(insertBefore)));
    if (dest >= safeFrom && dest <= safeFrom + safeCount) return false;

    const blockEnd = safeFrom + safeCount;
    for (const m of state.merges) {
      const fullyIn = m.c1 >= safeFrom && m.c2 < blockEnd;
      const fullyOut = m.c2 < safeFrom || m.c1 >= blockEnd;
      if (!fullyIn && !fullyOut) return false;
    }
    for (const sr of state.subformRegions) {
      const a = sr.anchorCol;
      const b = sr.anchorCol + sr.spanCols;
      const fullyIn = a >= safeFrom && b <= blockEnd;
      const fullyOut = b <= safeFrom || a >= blockEnd;
      if (!fullyIn && !fullyOut) return false;
    }

    const mapIndex = (i: number): number => {
      if (i >= safeFrom && i < safeFrom + safeCount) {
        const insertAt = dest > safeFrom ? dest - safeCount : dest;
        return insertAt + (i - safeFrom);
      }
      let ni = i;
      if (i >= safeFrom + safeCount) ni -= safeCount;
      const insertAt = dest > safeFrom ? dest - safeCount : dest;
      if (ni >= insertAt) ni += safeCount;
      return ni;
    };

    for (const row of state.cells) {
      const taken = row.splice(safeFrom, safeCount);
      const insertAt = dest > safeFrom ? dest - safeCount : dest;
      row.splice(insertAt, 0, ...taken);
      row.length = cols;
    }

    {
      const taken = state.colWidths.splice(safeFrom, safeCount);
      const insertAt = dest > safeFrom ? dest - safeCount : dest;
      state.colWidths.splice(insertAt, 0, ...taken);
      state.colWidths.length = cols;
    }

    state.merges = state.merges.map((m) => {
      const c1 = mapIndex(m.c1);
      const c2 = mapIndex(m.c2);
      return { ...m, c1: Math.min(c1, c2), c2: Math.max(c1, c2) };
    });

    state.fillWidthBands = state.fillWidthBands.map((b) => {
      const c1 = mapIndex(b.c1);
      const c2 = mapIndex(b.c2);
      const nc1 = Math.min(c1, c2);
      const nc2 = Math.max(c1, c2);
      const span = nc2 - nc1 + 1;
      const nextWidths = Array.from(
        { length: span },
        (_, i) => state.colWidths[nc1 + i] ?? SHEET_DEFAULTS.defaultColWidth,
      );
      return { ...b, c1: nc1, c2: nc2, colWidths: nextWidths };
    });

    for (const sr of state.subformRegions) {
      const oldEnd = sr.anchorCol + sr.spanCols - 1;
      const nc1 = mapIndex(sr.anchorCol);
      const nc2 = mapIndex(oldEnd);
      sr.anchorCol = Math.min(nc1, nc2);
      sr.spanCols = Math.max(1, Math.abs(nc2 - nc1) + 1);
      if (Array.isArray(sr.colWidths) && sr.colWidths.length !== sr.spanCols) {
        sr.colWidths = Array.from(
          { length: sr.spanCols },
          (_, i) => state.colWidths[sr.anchorCol + i] ?? SHEET_DEFAULTS.defaultColWidth,
        );
      }
    }

    rebuildMergeMarkers();
    return true;
  }

  /**
   * 整行搬家：单元格 / 行高 / 合并 / 铺满带 / 重复表头行 / 子表锚点一起动。
   */
  function moveRows(from: number, count: number, insertBefore: number): boolean {
    const rows = SHEET_DEFAULTS.rows;
    const safeFrom = Math.max(0, Math.min(rows - 1, Math.floor(from)));
    const safeCount = Math.max(0, Math.min(rows - safeFrom, Math.floor(count)));
    if (safeCount <= 0) return false;
    const dest = Math.max(0, Math.min(rows, Math.floor(insertBefore)));
    if (dest >= safeFrom && dest <= safeFrom + safeCount) return false;

    const blockEnd = safeFrom + safeCount;
    for (const m of state.merges) {
      const fullyIn = m.r1 >= safeFrom && m.r2 < blockEnd;
      const fullyOut = m.r2 < safeFrom || m.r1 >= blockEnd;
      if (!fullyIn && !fullyOut) return false;
    }
    for (const sr of state.subformRegions) {
      const a = sr.anchorRow;
      const b = sr.anchorRow + sr.spanRows;
      const fullyIn = a >= safeFrom && b <= blockEnd;
      const fullyOut = b <= safeFrom || a >= blockEnd;
      if (!fullyIn && !fullyOut) return false;
    }

    const mapIndex = (i: number): number => {
      if (i >= safeFrom && i < safeFrom + safeCount) {
        const insertAt = dest > safeFrom ? dest - safeCount : dest;
        return insertAt + (i - safeFrom);
      }
      let ni = i;
      if (i >= safeFrom + safeCount) ni -= safeCount;
      const insertAt = dest > safeFrom ? dest - safeCount : dest;
      if (ni >= insertAt) ni += safeCount;
      return ni;
    };

    {
      const taken = state.cells.splice(safeFrom, safeCount);
      const insertAt = dest > safeFrom ? dest - safeCount : dest;
      state.cells.splice(insertAt, 0, ...taken);
      state.cells.length = rows;
    }
    {
      const taken = state.rowHeights.splice(safeFrom, safeCount);
      const insertAt = dest > safeFrom ? dest - safeCount : dest;
      state.rowHeights.splice(insertAt, 0, ...taken);
      state.rowHeights.length = rows;
    }

    state.merges = state.merges.map((m) => {
      const r1 = mapIndex(m.r1);
      const r2 = mapIndex(m.r2);
      return { ...m, r1: Math.min(r1, r2), r2: Math.max(r1, r2) };
    });

    state.repeatRows = state.repeatRows.map((r) => mapIndex(r));

    state.fillWidthBands = state.fillWidthBands.map((b) => {
      const r1 = mapIndex(b.r1);
      const r2 = mapIndex(b.r2);
      return { ...b, r1: Math.min(r1, r2), r2: Math.max(r1, r2) };
    });

    for (const sr of state.subformRegions) {
      const oldEnd = sr.anchorRow + sr.spanRows - 1;
      const nr1 = mapIndex(sr.anchorRow);
      const nr2 = mapIndex(oldEnd);
      sr.anchorRow = Math.min(nr1, nr2);
      sr.spanRows = Math.max(1, Math.abs(nr2 - nr1) + 1);
      if (Array.isArray(sr.rowHeights) && sr.rowHeights.length !== sr.spanRows) {
        sr.rowHeights = Array.from(
          { length: sr.spanRows },
          (_, i) => state.rowHeights[sr.anchorRow + i] ?? SHEET_DEFAULTS.defaultRowHeight,
        );
      }
    }

    rebuildMergeMarkers();
    return true;
  }

  function extractRegion(r1: number, c1: number, r2: number, c2: number) {
    const regionCells: Array<
      Array<{
        value: string;
        style: CellStyle;
        merge: Cell['merge'];
        binding: Cell['binding'];
      } | null>
    > = [];
    for (let r = r1; r <= r2; r += 1) {
      const row: (typeof regionCells)[number] = [];
      for (let c = c1; c <= c2; c += 1) {
        const cell = cellAt(r, c);
        row.push(
          cell
            ? {
                value: cell.value,
                style: { ...cell.style },
                merge: cell.merge,
                binding: cell.binding,
              }
            : null,
        );
      }
      regionCells.push(row);
    }
    return {
      rows: r2 - r1 + 1,
      cols: c2 - c1 + 1,
      colWidths: state.colWidths.slice(c1, c2 + 1),
      rowHeights: state.rowHeights.slice(r1, r2 + 1),
      cells: regionCells,
    };
  }

  function findSubformRegionAt(r: number, c: number): SubformRegionV2 | null {
    return (
      state.subformRegions.find(
        (sr) =>
          r >= sr.anchorRow &&
          r < sr.anchorRow + sr.spanRows &&
          c >= sr.anchorCol &&
          c < sr.anchorCol + sr.spanCols,
      ) ?? null
    );
  }

  function mergeStylePatch(cell: Cell, patch: Partial<CellStyle>): void {
    const next: CellStyle = { ...cell.style, ...patch };
    if (patch.fill === '') delete next.fill;
    if ('borderWidth' in patch && patch.borderWidth === undefined) delete next.borderWidth;
    cell.style = next;
  }

  /**
   * 区域写样式：子表必须同时写 region.cells（预览扩行读这里）并镜像主表，
   * 否则编辑器有样式、打印预览仍是旧样式。
   */
  function applyRegionStyles(
    r1: number,
    c1: number,
    styles: (Partial<CellStyle> | null)[][],
    suggestedColWidths?: number[],
    suggestedRowHeights?: number[],
  ): void {
    for (let ri = 0; ri < styles.length; ri += 1) {
      for (let ci = 0; ci < (styles[ri]?.length ?? 0); ci += 1) {
        const patch = styles[ri][ci];
        if (!patch) continue;
        const gr = r1 + ri;
        const gc = c1 + ci;
        const region = findSubformRegionAt(gr, gc);
        if (region) {
          const subR = gr - region.anchorRow;
          const subC = gc - region.anchorCol;
          const subCell = region.cells[subR]?.[subC];
          if (!subCell) continue;
          if (subCell.merge && 'parent' in subCell.merge) continue;
          mergeStylePatch(subCell, patch);
          const mainCell = cellAt(gr, gc);
          if (mainCell) mainCell.style = { ...subCell.style };
          continue;
        }
        const cell = cellAt(gr, gc);
        if (!cell) continue;
        mergeStylePatch(cell, patch);
      }
    }
    if (suggestedColWidths) {
      suggestedColWidths.forEach((w, i) => {
        if (c1 + i < state.colWidths.length) state.colWidths[c1 + i] = w;
      });
    }
    if (suggestedRowHeights) {
      suggestedRowHeights.forEach((h, i) => {
        if (r1 + i < state.rowHeights.length) state.rowHeights[r1 + i] = h;
      });
    }
  }

  function cloneData(): TemplateData {
    if (removeOverlappingMergesKeepNewest()) rebuildMergeMarkers();
    return cloneTemplateKeepingImageRefs({
      cells: state.cells,
      rowHeights: state.rowHeights,
      colWidths: state.colWidths,
      merges: state.merges,
      printOptions: state.printOptions,
      paper: state.paper,
      referenceBackground: state.referenceBackground,
      repeatRows: state.repeatRows,
      pageHeader: state.pageHeader ?? undefined,
      pageFooter: state.pageFooter ?? undefined,
      subformRegions: state.subformRegions,
      fillWidthBands: state.fillWidthBands,
      looseSideLabels: state.looseSideLabels,
    });
  }

  /** 撤销栈专用：不拷贝插入图/底图的 dataURL 字节，避免一点字段就卡死 */
  function cloneDataForHistory(): TemplateData {
    if (removeOverlappingMergesKeepNewest()) rebuildMergeMarkers();
    return cloneTemplateForHistory({
      cells: state.cells,
      rowHeights: state.rowHeights,
      colWidths: state.colWidths,
      merges: state.merges,
      printOptions: state.printOptions,
      paper: state.paper,
      referenceBackground: state.referenceBackground,
      repeatRows: state.repeatRows,
      pageHeader: state.pageHeader ?? undefined,
      pageFooter: state.pageFooter ?? undefined,
      subformRegions: state.subformRegions,
      fillWidthBands: state.fillWidthBands,
      looseSideLabels: state.looseSideLabels,
    });
  }

  function restoreData(data: TemplateData): void {
    const rows = SHEET_DEFAULTS.rows;
    const cols = SHEET_DEFAULTS.cols;

    const cells = data.cells ?? [];
    while (cells.length < rows) cells.push(Array.from({ length: cols }, makeCell));
    for (const row of cells) {
      while (row.length < cols) row.push(makeCell());
    }
    state.cells = cells;

    // 插入图：旧 fill 拉伸、旧 contain 留白 → cover 铺满。
    // 字段图：旧 contain+200 与格子脱节 → 同步迁成铺满 cover。
    const normalizeImageFit = (cell: Cell | null | undefined) => {
      if (!cell?.binding) return;
      if (cell.binding.type === 'static_image') {
        const cfg = cell.binding.imageConfig;
        if (!cfg) return;
        if (cfg.objectFit === 'fill' || cfg.objectFit === 'contain') cfg.objectFit = 'cover';
        if (!cfg.objectPosition) cfg.objectPosition = '50% 50%';
        return;
      }
      if (cell.binding.type === 'field' && (isPrintImageCell(cell) || cell.binding.imageConfig)) {
        cell.binding.imageConfig = softMigrateFieldImageConfig(cell.binding.imageConfig);
      }
    };
    for (const row of state.cells) {
      for (const cell of row) normalizeImageFit(cell);
    }

    const rh = data.rowHeights ?? [];
    while (rh.length < rows) rh.push(SHEET_DEFAULTS.defaultRowHeight);
    state.rowHeights = rh;

    const cw = data.colWidths ?? [];
    while (cw.length < cols) cw.push(SHEET_DEFAULTS.defaultColWidth);
    state.colWidths = cw;

    state.merges = data.merges ?? [];
    removeOverlappingMergesKeepNewest();
    state.printOptions = { ...makeDefaultPrintOptions(), ...(data.printOptions ?? {}) };

    const rawPaper = data.paper as any;
    const basePaper = { ...makeDefaultPaper(), ...(rawPaper ?? {}) };
    if (rawPaper && 'marginMm' in rawPaper && !rawPaper.margins) {
      const v = rawPaper.marginMm as number;
      basePaper.margins = { top: v, bottom: v, left: v, right: v };
    }
    delete (basePaper as any).marginMm;
    state.paper = basePaper;
    state.referenceBackground = data.referenceBackground ?? null;
    state.repeatRows = data.repeatRows ?? [];
    state.pageHeader = data.pageHeader ?? null;
    state.pageFooter = data.pageFooter ?? null;
    state.subformRegions = data.subformRegions ?? [];
    state.fillWidthBands = data.fillWidthBands ?? [];
    state.looseSideLabels = inferLooseSideLabelsFromSheet({
      cells: state.cells,
      merges: state.merges,
      subformRegions: state.subformRegions,
      looseSideLabels: data.looseSideLabels ?? [],
    });
    // 子表独立列宽保留（铺满纸张靠 region.colWidths + fillPaperWidth）
    for (const region of state.subformRegions) {
      if (!Array.isArray(region.colWidths)) region.colWidths = [];
      if (region.colWidths.length && region.colWidths.length !== region.spanCols) {
        region.colWidths = Array.from(
          { length: region.spanCols },
          (_, i) =>
            region.colWidths![i] ||
            state.colWidths[region.anchorCol + i] ||
            SHEET_DEFAULTS.defaultColWidth,
        );
      }
      for (const row of region.cells ?? []) {
        for (const cell of row) normalizeImageFit(cell);
      }
    }
    // 兼容已经保存的旧模板：旧版允许跨行合并保留不同的行内列宽，
    // 会造成选框是整块、内容和图片却只按首行宽度渲染。载入时就地修成外接矩形。
    for (const merge of state.merges) {
      alignRowsForRectangularMerge(state, merge, {
        xOfSharedCol: xOf,
        fastSumSharedCols: (c1, c2) => sumRange(state.colWidths, c1, c2),
      });
    }
    // 快照里的 cell.merge 可能与 merges 不一致（尤其撤销/重做），统一重建
    rebuildMergeMarkers();
    // 字段占位若被写成默认黑/正文灰，清掉字色，编辑器里恢复蓝色
    const defaultDarks = new Set([
      '#000',
      '#000000',
      'black',
      '#303133',
      '#374151',
      '#334155',
      '#1f2937',
      '#606266',
      '#646c7a',
    ]);
    for (const row of state.cells) {
      if (!row) continue;
      for (const cell of row) {
        if (!cell?.style?.color) continue;
        const isFieldPlaceholder =
          cell.binding?.type === 'field' ||
          cell.binding?.type === 'system' ||
          /^\{\{.+\}\}$/.test(cell.value || '');
        if (!isFieldPlaceholder) continue;
        const raw = String(cell.style.color).trim().toLowerCase().replace(/\s+/g, '');
        if (defaultDarks.has(raw) || raw === 'rgb(0,0,0)') {
          delete cell.style.color;
        }
      }
    }
  }

  function resetToEmpty(): void {
    state.cells = createEmptyGrid();
    state.rowHeights = Array.from(
      { length: SHEET_DEFAULTS.rows },
      () => SHEET_DEFAULTS.defaultRowHeight,
    );
    state.colWidths = Array.from(
      { length: SHEET_DEFAULTS.cols },
      () => SHEET_DEFAULTS.defaultColWidth,
    );
    state.merges = [];
    state.printOptions = makeDefaultPrintOptions();
    state.paper = makeDefaultPaper();
    state.referenceBackground = null;
    state.repeatRows = [];
    state.pageHeader = null;
    state.pageFooter = null;
    state.subformRegions = [];
    state.fillWidthBands = [];
    state.looseSideLabels = [];
    state.selection = { r1: 0, c1: 0, r2: 0, c2: 0 };
    state.active = { r: 0, c: 0 };
    state.editing = null;
  }

  // ---------- Auto-fit column width ----------
  const measureCanvas = document.createElement('canvas');
  const measureCtx = measureCanvas.getContext('2d')!;

  function heuristicSampleByFieldType(fieldType?: string): string {
    const t = (fieldType || '').toLowerCase();
    if (t.includes('date')) return '2026-08-01';
    if (t.includes('time')) return '2026-08-01 18:30';
    if (t.includes('number') || t.includes('money') || t.includes('amount')) return '999,999.00';
    if (t.includes('member') || t.includes('user')) return '张三丰';
    if (t.includes('dept')) return '采购部';
    if (t.includes('phone') || t.includes('mobile')) return '13800138000';
    if (t.includes('select') || t.includes('radio')) return '选项名称';
    if (t.includes('textarea') || t.includes('rich')) return '备注说明';
    if (t.includes('serial')) return 'PO-20260801';
    if (t.includes('image') || t.includes('photo') || t.includes('picture')) return '【图片】';
    if (t.includes('attach') || t.includes('file')) return '附件名.pdf';
    if (t.includes('sign')) return '【签名】';
    return '示例内容';
  }

  function stringifySample(val: unknown): string {
    if (val === null || val === undefined || val === '') return '';
    if (typeof val === 'string' || typeof val === 'number' || typeof val === 'boolean') {
      const s = String(val);
      return s.length > 36 ? `${s.slice(0, 36)}…` : s;
    }
    if (Array.isArray(val)) {
      const s = val
        .map((v) => stringifySample(v))
        .filter(Boolean)
        .join('、');
      return s.length > 36 ? `${s.slice(0, 36)}…` : s;
    }
    if (typeof val === 'object') {
      const obj = val as Record<string, unknown>;
      const name = String(obj.name ?? obj.display_name ?? '').trim();
      if (name) return name.length > 36 ? `${name.slice(0, 36)}…` : name;
    }
    try {
      const s = JSON.stringify(val);
      return s.length > 36 ? `${s.slice(0, 36)}…` : s;
    } catch {
      return '';
    }
  }

  /** 收集测宽候选：标签 + 样例数据最长值 + 类型启发式 */
  function collectFitTexts(cell: Cell, sample?: AutoFitSampleData | null): string[] {
    const texts: string[] = [];
    const b = cell.binding;
    if (b?.type === 'field') {
      // 字段图片不参与按内容估宽，避免把列宽撑变形
      if (isPrintImageCell(cell)) return [];
      const label = (b.fieldLabel || b.fieldCode || '').trim();
      if (label) texts.push(label);
      const code = b.fieldCode;
      const sfId = b.subformFieldId;
      if (sfId && sample?.subform_values) {
        // 只取当前子表行；无数据时用类型启发式，禁止跨子表拿别的明细测宽
        const rows = lookupSubformRows(sample.subform_values, sfId);
        let longest = '';
        const limit = Math.min(rows.length, 40);
        for (let i = 0; i < limit; i += 1) {
          const row = rows[i];
          if (!row) continue;
          const raw = row[code] ?? (label ? row[label] : undefined);
          const s = stringifySample(raw);
          if (s.length > longest.length) longest = s;
        }
        if (longest) texts.push(longest);
        else texts.push(heuristicSampleByFieldType(b.fieldType));
      } else if (sample?.root_values) {
        const raw =
          (code && Object.hasOwn(sample.root_values, code)
            ? sample.root_values[code]
            : undefined) ??
          (label && Object.hasOwn(sample.root_values, label)
            ? sample.root_values[label]
            : undefined);
        const s = stringifySample(raw);
        if (s) texts.push(s);
        else texts.push(heuristicSampleByFieldType(b.fieldType));
      } else {
        texts.push(heuristicSampleByFieldType(b.fieldType));
      }
      return texts.length ? texts : ['字段'];
    }
    if (b?.type === 'system') {
      texts.push((b.label || b.systemKey || '系统').trim());
      return texts;
    }
    if (b?.type === 'qrcode') {
      const label = String(b.label || b.fieldLabel || b.qrConfigName || '二维码').trim();
      return [label.replace(/^\{|\}$/g, '') || '二维码'];
    }
    // 静态图不参与「按内容估宽」：否则会按像素/占位把列撑变形
    if (b?.type === 'static_image') return [];
    const raw = (cell.value || '').trim();
    if (!raw) return [];
    const stripped = raw
      .replace(/\{\{([^{}]+)\}\}/g, (_, inner: string) => {
        const part = String(inner).split('.').pop() || inner;
        return part.trim();
      })
      .replace(/\$\{([a-zA-Z0-9_]+)\}/g, '$1');
    texts.push(stripped.length > 36 ? `${stripped.slice(0, 36)}…` : stripped);
    return texts;
  }

  function measureTextWidthPx(text: string, cell: Cell): number {
    if (!text) return 0;
    const s = cell.style;
    const fontSize = s.fontSize ?? 12;
    const fontFamily = s.fontFamily ?? 'Microsoft YaHei';
    const fontWeight = s.bold ? '700' : '400';
    const fontStyle = s.italic ? 'italic' : 'normal';
    measureCtx.font = `${fontStyle} ${fontWeight} ${fontSize}pt "${fontFamily}", sans-serif`;
    return measureCtx.measureText(text).width;
  }

  function measureCellTextWidth(cell: Cell | null, sample?: AutoFitSampleData | null): number {
    if (!cell) return 0;
    let max = 0;
    for (const t of collectFitTexts(cell, sample)) {
      max = Math.max(max, measureTextWidthPx(t, cell));
    }
    return max;
  }

  /** 子表列是否有自己的文字/绑定（合并多出来的空格不算） */
  function regionLocalColHasOwnContent(region: SubformRegionV2, localC: number): boolean {
    const rows = region.cells ?? [];
    for (let localR = 0; localR < rows.length; localR += 1) {
      const cell = rows[localR]?.[localC];
      if (!cell) continue;
      if (cell.merge && 'parent' in cell.merge) continue;
      if (isPrintImageCell(cell)) continue;
      if (cell.binding) return true;
      if (String(cell.value || '').trim()) return true;
    }
    return false;
  }

  /**
   * 子表带按内容估宽：写入 region.colWidths（估宽 ≠ 铺满；超出红线才收拢）。
   * 快捷子表右侧常有合并带出的空列，不能按主表列宽/最小宽撑开，否则编辑器多一块蓝、预览多表头。
   */
  function autoFitRegionColWidths(
    region: SubformRegionV2,
    sample?: AutoFitSampleData | null,
  ): void {
    const PAD = 16;
    const MIN_W = 56;
    const MAX_W = 360;
    const ideals = new Array(region.spanCols).fill(0) as number[];

    const bump = (localC: number, w: number) => {
      if (localC < 0 || localC >= region.spanCols) return;
      ideals[localC] = Math.max(ideals[localC] ?? 0, w);
    };

    for (let localR = 0; localR < region.spanRows; localR += 1) {
      const row = region.cells[localR];
      if (!row) continue;
      for (let localC = 0; localC < region.spanCols; localC += 1) {
        const cell = row[localC];
        if (!cell) continue;
        if (cell.merge && 'parent' in cell.merge) continue;
        const textW = measureCellTextWidth(cell, sample);
        if (textW <= 0) continue;
        const span = cell.merge && 'cols' in cell.merge ? Math.max(1, cell.merge.cols || 1) : 1;
        const total = Math.ceil(textW + PAD);
        const targets: number[] = [];
        for (let i = 0; i < span; i += 1) {
          const next = localC + i;
          if (i === 0 || regionLocalColHasOwnContent(region, next)) targets.push(next);
        }
        const n = Math.max(1, targets.length);
        const capTotal = Math.min(total, MAX_W * n);
        if (n <= 1) {
          bump(targets[0] ?? localC, Math.max(MIN_W, Math.min(MAX_W, capTotal)));
          continue;
        }
        const base = Math.floor(capTotal / n);
        let rem = capTotal - base * n;
        for (const targetCol of targets) {
          const w = Math.max(MIN_W, base + (rem > 0 ? 1 : 0));
          if (rem > 0) rem -= 1;
          bump(targetCol, Math.min(MAX_W, w));
        }
      }
    }

    if (!ideals.some((width) => width > 0)) return;

    if (!Array.isArray(region.colWidths)) region.colWidths = [];
    const prevWidths = region.colWidths.slice();
    region.colWidths.length = region.spanCols;
    for (let i = 0; i < region.spanCols; i += 1) {
      if (ideals[i]! > 0) {
        region.colWidths[i] = ideals[i]!;
        continue;
      }
      if (regionLocalColHasOwnContent(region, i)) {
        region.colWidths[i] = prevWidths[i] || state.colWidths[region.anchorCol + i] || MIN_W;
        continue;
      }
      region.colWidths[i] = 0;
    }
    region.fillPaperWidth = false;

    const pageW = getPrintableContentSizePx(state.paper).width;
    const left = xOf(region.anchorCol);
    const target = Math.round(pageW - left);
    const positiveIdx = region.colWidths
      .map((width, i) => (width > 0 ? i : -1))
      .filter((i) => i >= 0);
    const total = positiveIdx.reduce((sum, i) => sum + (region.colWidths[i] || 0), 0);
    if (positiveIdx.length && target >= positiveIdx.length && total > target + 0.5) {
      const sum = total;
      let allocated = 0;
      for (let k = 0; k < positiveIdx.length; k += 1) {
        const i = positiveIdx[k]!;
        if (k === positiveIdx.length - 1) {
          region.colWidths[i] = Math.max(40, Math.round(target - allocated));
        } else {
          const next = Math.max(40, Math.round(((region.colWidths[i] || 40) / sum) * target));
          region.colWidths[i] = next;
          allocated += next;
        }
      }
    }
  }

  /**
   * 主表按内容估宽：只改共用 colWidths + 相交的 fillWidthBands。
   * 不覆盖任何子表的 region.colWidths，也不清除用户设置的换行或行高。
   */
  function autoFitColWidth(
    cols: number[],
    sample?: AutoFitSampleData | null,
    rows?: { r1: number; r2: number },
  ): void {
    const PAD = 16;
    const MIN_W = 56;
    const MAX_W = 360;
    const ideals = new Map<number, number>();
    const bump = (col: number, w: number) => {
      ideals.set(col, Math.max(ideals.get(col) ?? 0, w));
    };

    const inAnyRegion = (r: number, c: number) =>
      state.subformRegions.some(
        (sr) =>
          r >= sr.anchorRow &&
          r < sr.anchorRow + sr.spanRows &&
          c >= sr.anchorCol &&
          c < sr.anchorCol + sr.spanCols,
      );
    const inAnyFillWidthBand = (r: number, c: number) =>
      state.fillWidthBands.some(
        (band) => r >= band.r1 && r <= band.r2 && c >= band.c1 && c <= band.c2,
      );

    const colSet = new Set(cols);
    for (const c of cols) {
      for (let r = rows?.r1 ?? 0; r <= (rows?.r2 ?? SHEET_DEFAULTS.rows - 1); r += 1) {
        if (inAnyRegion(r, c) || inAnyFillWidthBand(r, c)) continue;
        const cell = cellAt(r, c);
        if (!cell?.merge || !('cols' in cell.merge)) continue;
        const span = Math.max(1, cell.merge.cols || 1);
        for (let i = 0; i < span; i += 1) colSet.add(c + i);
      }
    }

    for (const c of colSet) {
      for (let r = rows?.r1 ?? 0; r <= (rows?.r2 ?? SHEET_DEFAULTS.rows - 1); r += 1) {
        if (inAnyRegion(r, c) || inAnyFillWidthBand(r, c)) continue;
        const cell = cellAt(r, c);
        if (!cell) continue;
        if (cell.merge && 'parent' in cell.merge) continue;
        const textW = measureCellTextWidth(cell, sample);
        if (textW <= 0) continue;
        const span = cell.merge && 'cols' in cell.merge ? Math.max(1, cell.merge.cols || 1) : 1;
        const total = Math.ceil(textW + PAD);
        if (span <= 1) {
          bump(c, Math.max(MIN_W, Math.min(MAX_W, total)));
          continue;
        }
        const capTotal = Math.min(total, MAX_W * span);
        const base = Math.floor(capTotal / span);
        let rem = capTotal - base * span;
        for (let i = 0; i < span; i += 1) {
          const w = Math.max(MIN_W, base + (rem > 0 ? 1 : 0));
          if (rem > 0) rem -= 1;
          bump(c + i, Math.min(MAX_W, w));
        }
      }
    }

    if (ideals.size === 0) {
      return;
    }

    for (const [col, w] of ideals) {
      state.colWidths[col] = w;
    }

    // 只收拢「本次测过的主表列」。区间内未测到的空列先收回默认宽，避免铺满后的肥空列拖着估宽一起被压扁。
    const fittedCols = [...ideals.keys()].sort((a, b) => a - b);
    const pageW = getPrintableContentSizePx(state.paper).width;
    if (pageW > 0 && fittedCols.length) {
      const cFirst = fittedCols[0]!;
      const cLast = fittedCols[fittedCols.length - 1]!;
      const fallbackW = SHEET_DEFAULTS.defaultColWidth;
      for (let c = cFirst; c <= cLast; c += 1) {
        if (!ideals.has(c)) {
          state.colWidths[c] = Math.min(state.colWidths[c] ?? fallbackW, fallbackW);
        }
      }
      const left = xOf(cFirst);
      let sumGaps = 0;
      for (let c = cFirst; c <= cLast; c += 1) {
        if (!ideals.has(c)) sumGaps += state.colWidths[c] ?? 0;
      }
      let sumFitted = 0;
      for (const c of fittedCols) sumFitted += state.colWidths[c] ?? 0;
      const target = Math.round(pageW - left);
      const targetFitted = target - sumGaps;
      if (targetFitted >= fittedCols.length && sumFitted > targetFitted + 0.5) {
        let allocated = 0;
        for (let i = 0; i < fittedCols.length; i += 1) {
          const c = fittedCols[i]!;
          if (i === fittedCols.length - 1) {
            state.colWidths[c] = Math.max(40, Math.round(targetFitted - allocated));
          } else {
            const next = Math.max(
              40,
              Math.round(((state.colWidths[c] ?? 40) / sumFitted) * targetFitted),
            );
            state.colWidths[c] = next;
            allocated += next;
          }
        }
      }
    }

    // 行内铺宽带的列宽与主表共用列是两个独立布局；主表估宽不读取也不清理这些局部配置。
  }

  /** 局部铺宽带有自己的列宽；选中它时按该行内容估宽，不回退共用列宽。 */
  function autoFitBandColWidths(band: FillWidthBand, sample?: AutoFitSampleData | null): void {
    const PAD = 16;
    const MIN_W = 56;
    const MAX_W = 360;
    const count = band.c2 - band.c1 + 1;
    if (count <= 0) return;
    const ideals = new Array(count).fill(0) as number[];

    for (let r = band.r1; r <= band.r2; r += 1) {
      for (let c = band.c1; c <= band.c2; c += 1) {
        if (
          state.subformRegions.some(
            (region) =>
              r >= region.anchorRow &&
              r < region.anchorRow + region.spanRows &&
              c >= region.anchorCol &&
              c < region.anchorCol + region.spanCols,
          )
        ) {
          continue;
        }
        const cell = cellAt(r, c);
        if (!cell || (cell.merge && 'parent' in cell.merge)) continue;
        const textW = measureCellTextWidth(cell, sample);
        if (textW <= 0) continue;
        const span = Math.min(
          cell.merge && 'cols' in cell.merge ? Math.max(1, cell.merge.cols || 1) : 1,
          band.c2 - c + 1,
        );
        const total = Math.min(Math.ceil(textW + PAD), MAX_W * span);
        const base = Math.floor(total / span);
        let rem = total - base * span;
        for (let i = 0; i < span; i += 1) {
          const local = c - band.c1 + i;
          const width = Math.max(MIN_W, Math.min(MAX_W, base + (rem > 0 ? 1 : 0)));
          ideals[local] = Math.max(ideals[local] ?? 0, width);
          if (rem > 0) rem -= 1;
        }
      }
    }

    if (!ideals.some((width) => width > 0)) return;
    const widths = ideals.map((ideal, i) => {
      return ideal > 0 ? ideal : band.colWidths[i] || state.colWidths[band.c1 + i] || MIN_W;
    });
    const pageW = getPrintableContentSizePx(state.paper).width;
    const target = Math.round(pageW - xOf(band.c1));
    const total = widths.reduce((sum, width) => sum + width, 0);
    if (target >= count && total > target + 0.5) {
      let allocated = 0;
      for (let i = 0; i < count; i += 1) {
        if (i === count - 1) {
          widths[i] = Math.max(40, Math.round(target - allocated));
        } else {
          const next = Math.max(40, Math.round((widths[i]! / total) * target));
          widths[i] = next;
          allocated += next;
        }
      }
    }
    band.colWidths = widths;
  }

  /** 按当前选区估宽；全选同时覆盖主表、整表子表和散落字段局部宽度带。 */
  function autoFitSelectionColWidths(sample?: AutoFitSampleData | null): void {
    const selected = normalizedSelection();
    const inRegion = (r: number, c: number) =>
      state.subformRegions.some(
        (region) =>
          r >= region.anchorRow &&
          r < region.anchorRow + region.spanRows &&
          c >= region.anchorCol &&
          c < region.anchorCol + region.spanCols,
      );
    const inBand = (r: number, c: number) =>
      state.fillWidthBands.some(
        (band) => r >= band.r1 && r <= band.r2 && c >= band.c1 && c <= band.c2,
      );
    const mainCols = new Set<number>();
    for (let r = selected.r1; r <= selected.r2; r += 1) {
      for (let c = selected.c1; c <= selected.c2; c += 1) {
        if (inRegion(r, c) || inBand(r, c)) continue;
        const cell = cellAt(r, c);
        if (!cell || (cell.merge && 'parent' in cell.merge)) continue;
        if (measureCellTextWidth(cell, sample) > 0) mainCols.add(c);
      }
    }
    if (mainCols.size)
      autoFitColWidth(
        [...mainCols].sort((a, b) => a - b),
        sample,
        selected,
      );

    for (const region of state.subformRegions) {
      if (
        region.anchorRow > selected.r2 ||
        region.anchorRow + region.spanRows - 1 < selected.r1 ||
        region.anchorCol > selected.c2 ||
        region.anchorCol + region.spanCols - 1 < selected.c1
      ) {
        continue;
      }
      autoFitRegionColWidths(region, sample);
    }
    for (const band of state.fillWidthBands) {
      if (
        band.r1 > selected.r2 ||
        band.r2 < selected.r1 ||
        band.c1 > selected.c2 ||
        band.c2 < selected.c1
      ) {
        continue;
      }
      autoFitBandColWidths(band, sample);
    }
  }

  /** 有内容/绑定/合并的最右列（含） */
  function findLastUsedCol(): number {
    let max = -1;
    for (const row of state.cells) {
      if (!row) continue;
      for (let c = row.length - 1; c >= 0; c -= 1) {
        const cell = row[c];
        if (!cell) continue;
        if (cell.value || cell.binding || (cell.merge && !('parent' in cell.merge))) {
          if (c > max) max = c;
          break;
        }
      }
    }
    return max;
  }

  function sumColRange(from: number, to: number): number {
    let s = 0;
    for (let i = from; i <= to; i += 1) s += state.colWidths[i] ?? 0;
    return s;
  }

  /**
   * 把「已用列」0..lastUsed 对齐到当前纸张可打印宽度（与编辑器红线一致）。
   * - mode=fill：可放大铺满 / 缩小防裁切（自动调整用）
   * - mode=shrink：仅当总宽超出页宽时缩小，不强制铺满（改页边距时保留用户列宽）
   */
  function fitColWidthsToPaper(opts?: { mode?: 'fill' | 'shrink' } | number[]): void {
    // 兼容旧调用 fitColWidthsToPaper(preferCols)
    const mode: 'fill' | 'shrink' = !opts || Array.isArray(opts) ? 'fill' : (opts.mode ?? 'fill');

    const pageW = getPrintableContentSizePx(state.paper).width;
    if (pageW <= 0) return;

    const lastCol = Math.max(findLastUsedCol(), 0);
    const indices = Array.from({ length: lastCol + 1 }, (_, i) => i);
    const total = sumColRange(0, lastCol);
    if (total <= 0 || indices.length === 0) return;
    if (Math.abs(total - pageW) <= 1) return;
    // 只收拢：未超出则不动，保留用户拖出来的列宽 / 右侧留白
    if (mode === 'shrink' && total <= pageW) return;

    const floor = 40;
    const scale = pageW / total;
    let allocated = 0;
    for (let i = 0; i < indices.length; i += 1) {
      const idx = indices[i]!;
      if (i === indices.length - 1) {
        state.colWidths[idx] = Math.max(floor, Math.round(pageW - allocated));
      } else {
        const next = Math.max(floor, Math.round((state.colWidths[idx] ?? floor) * scale));
        state.colWidths[idx] = next;
        allocated += next;
      }
    }

    // 子表独立列宽：只在超出红线时收拢；铺满带在 fill 模式下对齐红线。不写回共用列。
    // 左缘按子表锚列（不再按侧栏视觉左缘），避免「栏」把贴红线目标宽算偏。
    for (const region of state.subformRegions) {
      if (!Array.isArray(region.colWidths) || region.colWidths.length !== region.spanCols) continue;
      const left = xOf(region.anchorCol);
      const target = Math.round(pageW - left);
      const sum = region.colWidths.reduce((a, b) => a + (b || 0), 0);
      if (target < region.spanCols) continue;
      const shouldFill = mode === 'fill' && region.fillPaperWidth && Math.abs(sum - target) > 0.5;
      const shouldShrink = sum > target + 0.5;
      if (!shouldFill && !shouldShrink) continue;
      const raw = region.colWidths.map((w) => Math.max(1, w || 1));
      const tot = raw.reduce((a, b) => a + b, 0);
      if (tot <= 0) continue;
      let acc = 0;
      for (let i = 0; i < raw.length; i += 1) {
        if (i === raw.length - 1) {
          region.colWidths[i] = Math.max(1, Math.round(target - acc));
        } else {
          const next = Math.max(1, Math.round((raw[i]! / tot) * target));
          region.colWidths[i] = next;
          acc += next;
        }
      }
    }
  }

  /** 仅防止超出红线，不铺满 */
  function constrainColWidthsToPaper(_preferCols?: number[]): void {
    fitColWidthsToPaper({ mode: 'shrink' });
  }

  /**
   * 铺满/估宽认定「有内容」：文本、非图片字段绑定、合并锚点。
   * 静态图 / 字段图片均不算——避免铺满纸宽把图格拉到红线、拆坏合并。
   */
  function cellCountsForLayoutFit(cell: Cell | null | undefined): boolean {
    if (!cell) return false;
    if (cell.merge && 'parent' in cell.merge) return false;
    if (isPrintImageCell(cell)) return false;
    return Boolean(cell.value || cell.binding || (cell.merge && 'cols' in cell.merge));
  }

  /**
   * 铺满时认定「有内容」的最左列（与最右列对称）。
   */
  function findFirstMeaningfulColInRows(rows: number[], fromC: number, toC: number): number {
    let min = Number.POSITIVE_INFINITY;
    for (const r of rows) {
      const row = state.cells[r];
      if (!row) continue;
      for (let c = fromC; c <= Math.min(toC, row.length - 1); c += 1) {
        const cell = row[c];
        if (!cellCountsForLayoutFit(cell)) continue;
        let start = c;
        if (cell!.merge && 'cols' in cell!.merge) {
          start = c;
        } else {
          const m = getMergeAt(r, c);
          if (m) start = m.c1;
        }
        if (start < min) min = start;
        break;
      }
    }
    return Number.isFinite(min) ? min : -1;
  }

  /**
   * 铺满时认定「有内容」的最右列。
   * 仅算 value / 非静态图 binding / 合并锚点——不算只有边框的空格（子表拖入常带满表框线，
   * 若把空框也算进去会把右侧空白列一起拉宽，预览出现大片空列）。
   */
  function findLastMeaningfulColInRows(rows: number[], fromC: number, toC: number): number {
    let max = -1;
    for (const r of rows) {
      const row = state.cells[r];
      if (!row) continue;
      for (let c = Math.min(toC, row.length - 1); c >= fromC; c -= 1) {
        const cell = row[c];
        if (!cellCountsForLayoutFit(cell)) continue;
        let end = c;
        if (cell!.merge && 'cols' in cell!.merge) {
          end = c + Math.max(1, cell!.merge.cols || 1) - 1;
        } else {
          const m = getMergeAt(r, c);
          if (m) end = m.c2;
        }
        if (end > max) max = end;
        break;
      }
    }
    return max;
  }

  /** 子表样板格：与主表同样规则，找铺满应保留到的本地列下标 */
  function findLastMeaningfulLocalColInRegion(region: SubformRegionV2): number {
    let max = -1;
    const rows = region.cells ?? [];
    for (const row of rows) {
      if (!row?.length) continue;
      for (let local = row.length - 1; local >= 0; local -= 1) {
        const cell = row[local];
        if (!cellCountsForLayoutFit(cell) && !regionLocalColHasOwnContent(region, local)) continue;
        let end = local;
        if (cell!.merge && 'cols' in cell!.merge) {
          const span = Math.max(1, cell!.merge.cols || 1);
          for (let i = 1; i < span; i += 1) {
            if (regionLocalColHasOwnContent(region, local + i)) end = local + i;
          }
        }
        if (end > max) max = end;
        break;
      }
    }
    if (max < 0) {
      // 样板尚无绑定：退回整表选区语义，避免把子表收成 0 列
      const rr: number[] = [];
      for (let r = region.anchorRow; r < region.anchorRow + region.spanRows; r += 1) rr.push(r);
      const sheetMax = findLastMeaningfulColInRows(
        rr,
        region.anchorCol,
        region.anchorCol + region.spanCols - 1,
      );
      if (sheetMax >= region.anchorCol) return sheetMax - region.anchorCol;
    }
    return max;
  }

  /** 铺满列范围扩到选中行上相交的合并区，避免合并格仍含整表列宽而画出红线 */
  function expandColsForMergesInRows(
    rows: number[],
    fromC: number,
    toC: number,
  ): { c1: number; c2: number } {
    let c1 = fromC;
    let c2 = toC;
    let changed = true;
    while (changed) {
      changed = false;
      for (const m of state.merges) {
        if (m.c2 < c1 || m.c1 > c2) continue;
        if (!rows.some((r) => r >= m.r1 && r <= m.r2)) continue;
        // 图片合并区不参与铺满扩列，否则会把图格拉到红线并拆坏合并
        if (isPrintImageCell(cellAt(m.r1, m.c1))) continue;
        if (m.c1 < c1) {
          c1 = m.c1;
          changed = true;
        }
        if (m.c2 > c2) {
          c2 = m.c2;
          changed = true;
        }
      }
    }
    return { c1, c2 };
  }

  /** 该行是否有可铺满的内容（空行 / 纯图片行不参与） */
  function rowHasMeaningfulContent(r: number): boolean {
    const row = state.cells[r];
    if (!row) return false;
    return row.some((cell) => cellCountsForLayoutFit(cell));
  }

  /**
   * 表格快捷子表之外、直接落在主网格中的散落子表字段行。
   * 这类行应按实际字段列比例铺满，不能把末字段与后续空列合并成一个超宽格。
   */
  function rowHasOnlyLooseSubformFields(r: number): boolean {
    const meaningfulCells = (state.cells[r] ?? []).filter((cell) => cellCountsForLayoutFit(cell));
    return (
      meaningfulCells.length > 0 &&
      meaningfulCells.every(
        (cell) => cell?.binding?.type === 'field' && Boolean(cell.binding.subformFieldId),
      )
    );
  }

  /** 行内是否碰到插入图/字段图（含合并子格）——有图的行不进铺满带，避免列宽和上下行错开叠在一起 */
  function rowTouchesPrintImage(r: number): boolean {
    const row = state.cells[r];
    if (!row) return false;
    for (let c = 0; c < row.length; c += 1) {
      const cell = row[c];
      if (!cell) continue;
      if (cell.merge && 'parent' in cell.merge) {
        const m = getMergeAt(r, c);
        if (m && isPrintImageCell(cellAt(m.r1, m.c1))) return true;
        continue;
      }
      if (isPrintImageCell(cell)) return true;
    }
    return false;
  }

  function rowCoveredBySubform(r: number): boolean {
    return state.subformRegions.some((sr) => r >= sr.anchorRow && r < sr.anchorRow + sr.spanRows);
  }

  /** 铺满块内的行：主表有内容 / 含图 / 落在子表带内 */
  function isFitLayoutBlockRow(r: number): boolean {
    if (rowCoveredBySubform(r)) return true;
    if (rowHasMeaningfulContent(r)) return true;
    if (rowTouchesPrintImage(r)) return true;
    return false;
  }

  function isFitEmptyGapRow(r: number): boolean {
    return !isFitLayoutBlockRow(r);
  }

  /**
   * 工具栏贴红线（expandToContent）：以选区为种子，经空行间隙并入连续主表内容块与紧邻子表。
   * 使「只选主表一行」也能带上相关子表，整表一次贴红线。
   */
  function expandFitContentRowRange(seedR1: number, seedR2: number): { r1: number; r2: number } {
    let top = Math.min(seedR1, seedR2);
    let bottom = Math.max(seedR1, seedR2);
    const maxR = SHEET_DEFAULTS.rows - 1;

    const coverRegionAt = (r: number) => {
      for (const sr of state.subformRegions) {
        const rr1 = sr.anchorRow;
        const rr2 = sr.anchorRow + sr.spanRows - 1;
        if (r >= rr1 && r <= rr2) {
          top = Math.min(top, rr1);
          bottom = Math.max(bottom, rr2);
        }
      }
    };

    let guard = 0;
    let changed = true;
    while (changed && guard < SHEET_DEFAULTS.rows + 4) {
      changed = false;
      guard += 1;
      coverRegionAt(top);
      coverRegionAt(bottom);

      let probe = top - 1;
      while (probe >= 0 && isFitEmptyGapRow(probe)) probe -= 1;
      if (probe >= 0 && isFitLayoutBlockRow(probe)) {
        top = probe;
        coverRegionAt(probe);
        while (top > 0 && isFitLayoutBlockRow(top - 1)) {
          top -= 1;
          coverRegionAt(top);
        }
        changed = true;
      }

      probe = bottom + 1;
      while (probe <= maxR && isFitEmptyGapRow(probe)) probe += 1;
      if (probe <= maxR && isFitLayoutBlockRow(probe)) {
        bottom = probe;
        coverRegionAt(probe);
        while (bottom < maxR && isFitLayoutBlockRow(bottom + 1)) {
          bottom += 1;
          coverRegionAt(bottom);
        }
        changed = true;
      }

      for (const sr of state.subformRegions) {
        const rr1 = sr.anchorRow;
        const rr2 = sr.anchorRow + sr.spanRows - 1;
        if (rr2 < top - 1 || rr1 > bottom + 1) continue;
        if (rr1 >= top && rr2 <= bottom) continue;
        // 与当前块相交，或仅隔空行紧邻
        let adjacent = rr2 >= top - 1 && rr1 <= bottom + 1;
        if (rr2 < top) {
          adjacent = true;
          for (let r = rr2 + 1; r < top; r += 1) {
            if (!isFitEmptyGapRow(r)) {
              adjacent = false;
              break;
            }
          }
        } else if (rr1 > bottom) {
          adjacent = true;
          for (let r = bottom + 1; r < rr1; r += 1) {
            if (!isFitEmptyGapRow(r)) {
              adjacent = false;
              break;
            }
          }
        }
        if (!adjacent && !(rr1 <= bottom && rr2 >= top)) continue;
        const nextTop = Math.min(top, rr1);
        const nextBottom = Math.max(bottom, rr2);
        if (nextTop !== top || nextBottom !== bottom) {
          top = nextTop;
          bottom = nextBottom;
          changed = true;
        }
      }
    }

    return { r1: top, r2: bottom };
  }

  /** 选区内是否只有图片（插入图 / 字段图），无可铺满的文本字段 */
  function selectionIsImageOnly(r1: number, r2: number, c1: number, c2: number): boolean {
    let sawImage = false;
    for (let r = r1; r <= r2; r += 1) {
      const row = state.cells[r];
      if (!row) continue;
      for (let c = c1; c <= c2; c += 1) {
        const cell = row[c];
        if (!cell || (cell.merge && 'parent' in cell.merge)) continue;
        if (isPrintImageCell(cell)) {
          sawImage = true;
          continue;
        }
        if (cell.value || cell.binding || (cell.merge && 'cols' in cell.merge)) return false;
      }
    }
    return sawImage;
  }

  /** 贴红线末格拉伸：文字/绑定（空白字符、空合并锚点、图片不算「挡住吸收」的文本内容） */
  function cellHasStretchContent(cell: Cell | null | undefined): boolean {
    if (!cell) return false;
    if (cell.merge && 'parent' in cell.merge) return false;
    if (isPrintImageCell(cell)) return false;
    if (cell.binding) return true;
    if (typeof cell.value === 'string') return cell.value.trim().length > 0;
    return Boolean(cell.value);
  }

  /**
   * 可贴红线的拉伸锚点：仅文字/绑定字段。
   * 图片不参与末格拉伸，避免整表贴红线时把装饰图/下方图一并拉宽。
   */
  function cellIsStretchAnchor(cell: Cell | null | undefined): boolean {
    if (!cell) return false;
    if (cell.merge && 'parent' in cell.merge) return false;
    if (isPrintImageCell(cell)) return false;
    return cellHasStretchContent(cell);
  }

  /**
   * 本行带内最后一个「有内容」列右缘（含该内容所在合并的 c2）。
   * 与 findLastMeaningful 不同：忽略空合并锚点，避免把右侧空合并当成末内容去拉伸。
   */
  function findLastStretchContentColInRow(r: number, fromC: number, toC: number): number {
    const row = state.cells[r];
    if (!row) return -1;
    for (let c = Math.min(toC, row.length - 1); c >= fromC; c -= 1) {
      const cell = row[c];
      if (!cell) continue;
      if (cell.merge && 'parent' in cell.merge) {
        const m = getMergeAt(r, c);
        if (!m) continue;
        if (!cellIsStretchAnchor(cellAt(m.r1, m.c1))) continue;
        return m.c2;
      }
      if (!cellIsStretchAnchor(cell)) continue;
      if (cell.merge && 'cols' in cell.merge) {
        return c + Math.max(1, cell.merge.cols || 1) - 1;
      }
      const m = getMergeAt(r, c);
      return m ? m.c2 : c;
    }
    return -1;
  }

  /** 合并区内是否有可拉伸内容 / 图片（空结构合并可拆掉以让位） */
  function mergeBlocksStretchAbsorb(m: MergeRegion): boolean {
    for (let rr = m.r1; rr <= m.r2; rr += 1) {
      for (let cc = m.c1; cc <= m.c2; cc += 1) {
        const cell = cellAt(rr, cc);
        if (!cell || (cell.merge && 'parent' in cell.merge)) continue;
        if (isPrintImageCell(cell)) return true;
        if (cellHasStretchContent(cell)) return true;
      }
    }
    return false;
  }

  /**
   * 铺满后：若本行末内容格右侧到带末列都是空格，则合并到末列，
   * 让字段格贴红线（8/28 效果）。
   *
   * 关键点：真实表单右侧常是「标签|值」横向合并，findLastMeaningful 落在合并右缘（子格），
   * 旧逻辑对 parent 子格直接 return，表格右边框停在内容列、红线前空一截。
   * 正确做法：取覆盖末列的合并锚点，整块向右扩到 bandC2（多行合并同步扩）。
   *
   * 续修：拉伸锚点只跟「有值/绑定」走（忽略右侧空合并）；空白字符可吸收；
   * 挡住吸收的空结构合并（如右侧竖向空签字列）先拆掉再并入。
   * @returns 是否实际改了合并
   */
  function stretchRowTrailingEmptyIntoLastContent(
    r: number,
    bandC1: number,
    bandC2: number,
  ): boolean {
    const last = findLastStretchContentColInRow(r, bandC1, bandC2);
    if (last < 0 || last >= bandC2) return false;

    const cover = getMergeAt(r, last);
    const stretchFrom = cover ? cover.c1 : last;
    const stretchR1 = cover ? cover.r1 : r;
    const stretchR2 = cover ? cover.r2 : r;
    if (cover && cover.c2 >= bandC2) return false;

    const anchor = cellAt(stretchR1, stretchFrom);
    if (!anchor || (anchor.merge && 'parent' in anchor.merge)) return false;
    if (!cellIsStretchAnchor(anchor)) return false;

    // 右侧空列在合并涉及的每一行都必须可吸收（多行合并同步扩宽）
    for (let rr = stretchR1; rr <= stretchR2; rr += 1) {
      const row = state.cells[rr];
      if (!row) return false;
      for (let c = last + 1; c <= bandC2; c += 1) {
        if (!row[c]) row[c] = makeCell();
        const cell = row[c]!;
        // 右侧另有图片格时绝不向右合并（锚点自身是图片时除外：只吸收空列）
        if (isPrintImageCell(cell)) return false;
        if (cellHasStretchContent(cell)) return false;
        // 纯空白占位可吸收
        if (typeof cell.value === 'string' && cell.value.trim() === '') cell.value = '';

        let m = getMergeAt(rr, c);
        if (m && (m.r1 < stretchR1 || m.r2 > stretchR2 || m.c1 <= last || m.c2 > bandC2)) {
          // 空结构合并（竖向空列/右侧空合并）挡住吸收：拆掉后再并入内容格
          if (mergeBlocksStretchAbsorb(m)) return false;
          unmergeAt(m.r1, m.c1, false);
          m = getMergeAt(rr, c);
          if (m && (m.r1 < stretchR1 || m.r2 > stretchR2 || m.c1 <= last || m.c2 > bandC2)) {
            return false;
          }
        }
      }
    }

    if (
      cover &&
      cover.r1 === stretchR1 &&
      cover.r2 === stretchR2 &&
      cover.c1 === stretchFrom &&
      cover.c2 === bandC2
    ) {
      return false;
    }

    const next = { r1: stretchR1, c1: stretchFrom, r2: stretchR2, c2: bandC2 };
    state.merges = state.merges.filter((m) => !mergeRegionsOverlap(m, next));
    state.merges.push(next);

    const parentKey = keyOf(stretchR1, stretchFrom);
    const cols = bandC2 - stretchFrom + 1;
    const rows = stretchR2 - stretchR1 + 1;
    for (let rr = stretchR1; rr <= stretchR2; rr += 1) {
      const row = state.cells[rr];
      if (!row) continue;
      for (let c = stretchFrom; c <= bandC2; c += 1) {
        if (!row[c]) row[c] = makeCell();
        const cell = row[c]!;
        if (rr === stretchR1 && c === stretchFrom) {
          cell.merge = { rows, cols };
        } else {
          cell.merge = { parent: parentKey };
          cell.value = '';
          cell.binding = null;
        }
      }
    }
    return true;
  }

  /**
   * 选区铺满纸宽（按产品确认）：
   * 1. 只动选中范围；全选时只铺有内容的行/子表，空行不铺
   * 2. 主表：写回共用 colWidths（列头与正文强制同竖线，bug 更少）+ 各行末格右侧空格合并贴红线
   * 3. 子表：有主表共用列时，region 跟共用列同步（同一套竖线，行右缘随整表贴红线）；
   *    仅纯子表选区时才独立 scale region 贴红线。绝不把子表宽写回共用列。
   * 4. expandToContent（工具栏「选中行贴红线」）：扩到连续主表块+紧邻子表，一次整表贴齐
   * 5. 含图行不参与列并集、也不做末格拉伸（图片保持用户合并范围）
   * 6. 主表整次只 scale 写一次共用列；先写共用列再同步/贴子表
   */
  function fitSelectionToPaperWidth(
    range?: { c1: number; c2: number; r1?: number; r2?: number },
    options?: { expandToContent?: boolean },
  ): {
    ok: boolean;
    reason?: string;
    c1: number;
    c2: number;
    regionCount: number;
    bandCount: number;
  } {
    const sel = range ?? normalizedSelection();
    let c1 = Math.min(sel.c1, sel.c2);
    let c2 = Math.max(sel.c1, sel.c2);
    let r1 = Math.min(sel.r1 ?? state.active.r, sel.r2 ?? state.active.r);
    let r2 = Math.max(sel.r1 ?? state.active.r, sel.r2 ?? state.active.r);
    const maxCol = Math.max(0, state.colWidths.length - 1);

    if (selectionIsImageOnly(r1, r2, Math.min(c1, c2), Math.max(c1, c2))) {
      return {
        ok: false,
        reason: 'image-only',
        c1,
        c2,
        regionCount: 0,
        bandCount: 0,
      };
    }

    if (options?.expandToContent) {
      const rowExpanded = expandFitContentRowRange(r1, r2);
      r1 = rowExpanded.r1;
      r2 = rowExpanded.r2;
      const rowsInRange: number[] = [];
      for (let r = r1; r <= r2; r += 1) rowsInRange.push(r);
      let fc = findFirstMeaningfulColInRows(rowsInRange, 0, maxCol);
      let lc = findLastMeaningfulColInRows(rowsInRange, 0, maxCol);
      for (const sr of state.subformRegions) {
        const rr1 = sr.anchorRow;
        const rr2 = sr.anchorRow + sr.spanRows - 1;
        if (rr2 < r1 || rr1 > r2) continue;
        if (fc < 0 || sr.anchorCol < fc) fc = sr.anchorCol;
        const lastLocal = findLastMeaningfulLocalColInRegion(sr);
        const end =
          lastLocal >= 0 ? sr.anchorCol + lastLocal : sr.anchorCol + Math.max(1, sr.spanCols) - 1;
        if (lc < 0 || end > lc) lc = end;
      }
      if (fc < 0 || lc < 0) {
        fc = Math.min(c1, c2);
        lc = Math.max(c1, c2);
      }
      const expanded = expandColsForMergesInRows(rowsInRange, fc, lc);
      c1 = expanded.c1;
      c2 = expanded.c2;
    }

    const pageW = getPrintableContentSizePx(state.paper).width;
    if (pageW <= 0)
      return { ok: false, reason: '无法读取纸张宽度', c1, c2, regionCount: 0, bandCount: 0 };

    const scaleWidthsToTarget = (widths: number[], target: number): boolean => {
      const n = widths.length;
      if (n <= 0 || target < n) return false;
      const raw = widths.map((w) => Math.max(1, w || 1));
      const total = raw.reduce((a, b) => a + b, 0);
      if (total <= 0) return false;
      if (Math.abs(total - target) <= 0) {
        for (let i = 0; i < n; i += 1) widths[i] = raw[i]!;
        return true;
      }
      let allocated = 0;
      for (let i = 0; i < n - 1; i += 1) {
        const next = Math.max(1, Math.round((raw[i]! / total) * target));
        widths[i] = next;
        allocated += next;
      }
      if (allocated > target - 1) {
        const base = Math.floor(target / n);
        const rem = target - base * n;
        for (let i = 0; i < n; i += 1) widths[i] = base + (i < rem ? 1 : 0);
        return true;
      }
      widths[n - 1] = target - allocated;
      return true;
    };

    // 行相交即纳入（expand 后子表已在 r1..r2）；列相交放宽，避免只选主表列时漏子表
    const hitRegions = state.subformRegions.filter((sr) => {
      const rr1 = sr.anchorRow;
      const rr2 = sr.anchorRow + sr.spanRows - 1;
      return r1 <= rr2 && r2 >= rr1;
    });

    // 主表/散落字段：只对有内容且不含图的选中行估列，写回共用列宽（先于子表，便于 xOf(anchor)）
    const covered = new Set<number>();
    for (const sr of hitRegions) {
      for (let r = sr.anchorRow; r < sr.anchorRow + sr.spanRows; r += 1) {
        if (r >= r1 && r <= r2) covered.add(r);
      }
    }
    const mainRows: number[] = [];
    for (let r = r1; r <= r2; r += 1) {
      if (covered.has(r)) continue;
      if (!rowHasMeaningfulContent(r)) continue;
      // 含图行不参与列并集（避免竖线与上下行错开）；末格贴红线在 stretch 阶段单独处理
      if (rowTouchesPrintImage(r)) continue;
      mainRows.push(r);
    }

    const looseSubformRows = new Set(mainRows.filter(rowHasOnlyLooseSubformFields));
    const rowBandAt = (r: number) =>
      state.fillWidthBands.find((band) => r >= band.r1 && r <= band.r2) ?? null;
    const rowColWidthAt = (r: number, c: number): number => {
      const band = rowBandAt(r);
      if (band && c >= band.c1 && c <= band.c2) {
        return band.colWidths[c - band.c1] ?? state.colWidths[c] ?? SHEET_DEFAULTS.defaultColWidth;
      }
      return state.colWidths[c] ?? SHEET_DEFAULTS.defaultColWidth;
    };
    const rowXOf = (r: number, c: number): number => {
      const band = rowBandAt(r);
      if (!band || c < band.c1) return xOf(c);
      let left = xOf(band.c1);
      for (let col = band.c1; col < Math.min(c, band.c2 + 1); col += 1) {
        left += rowColWidthAt(r, col);
      }
      if (c > band.c2) {
        for (let col = band.c2 + 1; col < c; col += 1) {
          left += state.colWidths[col] ?? SHEET_DEFAULTS.defaultColWidth;
        }
      }
      return left;
    };
    // 在主表共用列调整前快照散落子表行的实际有效宽度，防止混合选区回退到公共列宽。
    const looseSubformRowPlans = [...looseSubformRows].map((r) => {
      let rowC1 = findFirstMeaningfulColInRows([r], 0, maxCol);
      let rowC2 = findLastMeaningfulColInRows([r], 0, maxCol);
      const rowExpanded = expandColsForMergesInRows([r], rowC1, rowC2);
      rowC1 = rowExpanded.c1;
      rowC2 = rowExpanded.c2;
      const widths: number[] = [];
      for (let col = rowC1; col <= rowC2; col += 1) widths.push(rowColWidthAt(r, col));
      return { r, c1: rowC1, c2: rowC2, widths };
    });

    // bandCount：主表是否成功写回共用列（兼容原返回字段名；共用列模型下整次铺满只写一次）
    let bandCount = 0;
    let bandChanged = false;
    /** 主表内容表框是否仍短于红线前空带（用于拒绝虚假 already） */
    let mainBorderShortOfRedLine = false;
    if (mainRows.length > 0) {
      const rowsThatNeedTrailingStretch = mainRows.filter((r) => !looseSubformRows.has(r));
      const looseSubformOnlySelection = rowsThatNeedTrailingStretch.length === 0;
      // 含图行会从 mainRows 剔除，旧逻辑按「连续 run」分段各写一遍共用列 → 后段覆盖前段且 xOf 被污染。
      // 共用列只能有一套竖线：所有可铺满主表行做一次列并集、只 scale 写一次。
      // 子表列并入并集，保证整表右缘贴红线后 region 同步共用列不打架。
      let unionC1 = findFirstMeaningfulColInRows(mainRows, 0, maxCol);
      let unionC2 = findLastMeaningfulColInRows(mainRows, 0, maxCol);
      if (unionC1 < 0 || unionC2 < 0) {
        unionC1 = Math.min(c1, c2);
        unionC2 = Math.max(c1, c2);
      }
      for (const sr of hitRegions) {
        unionC1 = Math.min(unionC1, sr.anchorCol);
        const lastLocal = findLastMeaningfulLocalColInRegion(sr);
        const regionEnd =
          lastLocal >= 0 ? sr.anchorCol + lastLocal : sr.anchorCol + Math.max(1, sr.spanCols) - 1;
        unionC2 = Math.max(unionC2, regionEnd);
      }
      const expanded = expandColsForMergesInRows(mainRows, unionC1, unionC2);
      unionC1 = expanded.c1;
      unionC2 = expanded.c2;

      // 普通主表可吸收右侧空列以维持整行边框到红线；散落子表字段则只缩放真实字段列，
      // 否则会把末字段与大量空列合并成一个超宽格，破坏各字段均分和换行高度。
      if (!looseSubformOnlySelection) {
        while (unionC2 < maxCol) {
          const nextLeft = xOf(unionC2 + 1);
          if (nextLeft >= Math.round(pageW) - 0.5) break;
          // 越过子表带右侧主表格也算进贴线范围
          unionC2 += 1;
        }
      }

      if (looseSubformOnlySelection && hitRegions.length === 0) {
        const rowPlans = looseSubformRowPlans.map((plan) => ({
          ...plan,
          widths: [...plan.widths],
          target: Math.round(pageW - rowXOf(plan.r, plan.c1)),
        }));
        if (rowPlans.some((plan) => plan.target < plan.widths.length)) {
          return {
            ok: false,
            reason: '选区已超出可打印宽度，请从更靠左的列开始选择',
            c1,
            c2,
            regionCount: 0,
            bandCount: 0,
          };
        }

        for (const plan of rowPlans) {
          bandCount += 1;
          const total = plan.widths.reduce((sum, width) => sum + Math.max(1, width || 1), 0);
          if (Math.abs(total - plan.target) <= 0.5) continue;
          if (!scaleWidthsToTarget(plan.widths, plan.target)) continue;
          const fittedTotal = plan.widths.reduce((sum, width) => sum + (width || 0), 0);
          if (fittedTotal !== plan.target && plan.widths.length) {
            plan.widths[plan.widths.length - 1] = Math.max(
              1,
              (plan.widths[plan.widths.length - 1] || 1) - (fittedTotal - plan.target),
            );
          }
          const band = ensureSingleRowFillBand(state, plan.r, plan.c1, plan.c2);
          band.fillPaperWidth = true;
          for (let col = plan.c1; col <= plan.c2; col += 1) {
            band.colWidths[col - band.c1] = plan.widths[col - plan.c1]!;
          }
          bandChanged = true;
        }
      } else {
        const left = xOf(unionC1);
        const target = Math.round(pageW - left);
        const colCount = unionC2 - unionC1 + 1;
        if (target < colCount) {
          return {
            ok: false,
            reason: '选区已超出可打印宽度，请从更靠左的列开始选择',
            c1,
            c2,
            regionCount: 0,
            bandCount: 0,
          };
        }
        {
          const widths: number[] = [];
          for (let c = unionC1; c <= unionC2; c += 1) {
            widths.push(state.colWidths[c] ?? SHEET_DEFAULTS.defaultColWidth);
          }
          const before = widths.join(',');
          if (scaleWidthsToTarget(widths, target)) {
            const sum = widths.reduce((acc, w) => acc + (w || 0), 0);
            if (sum !== target && widths.length) {
              widths[widths.length - 1] = Math.max(
                1,
                (widths[widths.length - 1] || 1) - (sum - target),
              );
            }
            const colWidthsBeforeFit = [...state.colWidths];
            const fillWidthBandsBeforeFit = state.fillWidthBands.map((band) => ({
              ...band,
              colWidths: [...band.colWidths],
            }));
            for (let i = 0; i < widths.length; i += 1) {
              state.colWidths[unionC1 + i] = widths[i]!;
            }
            bandCount = 1;
            if (widths.join(',') !== before) bandChanged = true;

            // 主表共用列变化只清选区内的主表/图片局部带；散落子表自己的行带保留。
            const rowsToClearBands = Array.from({ length: r2 - r1 + 1 }, (_, i) => r1 + i).filter(
              (r) => !looseSubformRows.has(r),
            );
            const removedBands = removeFillWidthBandsForRows(
              state.fillWidthBands,
              rowsToClearBands,
              unionC1,
              unionC2,
            );
            state.fillWidthBands = removedBands.bands;
            if (removedBands.changed) bandChanged = true;

            if (looseSubformRowPlans.length) {
              const localPlans = looseSubformRowPlans.map((plan) => ({
                ...plan,
                widths: [...plan.widths],
                target: Math.round(pageW - rowXOf(plan.r, plan.c1)),
              }));
              if (localPlans.some((plan) => plan.target < plan.widths.length)) {
                state.colWidths = colWidthsBeforeFit;
                state.fillWidthBands = fillWidthBandsBeforeFit;
                return {
                  ok: false,
                  reason: '散落子表超出可打印宽度，请调整其起始列或主表布局后重试',
                  c1,
                  c2,
                  regionCount: 0,
                  bandCount: 0,
                };
              }
              for (const plan of localPlans) {
                const total = plan.widths.reduce((sum, width) => sum + Math.max(1, width || 1), 0);
                if (Math.abs(total - plan.target) <= 0.5) continue;
                if (!scaleWidthsToTarget(plan.widths, plan.target)) continue;
                const fittedTotal = plan.widths.reduce((sum, width) => sum + (width || 0), 0);
                if (fittedTotal !== plan.target && plan.widths.length) {
                  plan.widths[plan.widths.length - 1] = Math.max(
                    1,
                    (plan.widths[plan.widths.length - 1] || 1) - (fittedTotal - plan.target),
                  );
                }
                const rowBand = ensureSingleRowFillBand(state, plan.r, plan.c1, plan.c2);
                rowBand.fillPaperWidth = true;
                for (let col = plan.c1; col <= plan.c2; col += 1) {
                  rowBand.colWidths[col - rowBand.c1] = plan.widths[col - plan.c1]!;
                }
                bandChanged = true;
              }
              bandCount += looseSubformRowPlans.length;
            }

            // 拉伸前先对齐 merge 标记，避免父/子格标记过期导致误判「已贴满」
            rebuildMergeMarkers();
            const stretchRowsInBand = (): boolean => {
              let changed = false;
              for (const r of rowsThatNeedTrailingStretch) {
                if (stretchRowTrailingEmptyIntoLastContent(r, unionC1, unionC2)) changed = true;
              }
              return changed;
            };
            if (stretchRowsInBand()) bandChanged = true;
            rebuildMergeMarkers();

            const rowBorderStillShort = (r: number): boolean => {
              const last = findLastStretchContentColInRow(r, unionC1, unionC2);
              if (last < 0 || last >= unionC2) return false;
              for (let c = last + 1; c <= unionC2; c += 1) {
                const cell = cellAt(r, c);
                if (isPrintImageCell(cell) || cellHasStretchContent(cell)) return false;
                const m = getMergeAt(r, c);
                if (m && mergeBlocksStretchAbsorb(m)) return false;
              }
              return true;
            };
            const rowsForBorderCheck = (): number[] => [...rowsThatNeedTrailingStretch];

            // 列宽已到红线但表框仍短、且右侧可吸收：不可回报 already（用户会以为成功）
            if (rowsForBorderCheck().some(rowBorderStillShort)) {
              if (stretchRowsInBand()) bandChanged = true;
              rebuildMergeMarkers();
            }

            mainBorderShortOfRedLine = rowsForBorderCheck().some(rowBorderStillShort);
          }
        }
      }
    }

    let regionChanged = false;
    let regionSkippedNoSpace = 0;
    // 子表：只把「有内容的列」拉到红线（内容/确认人/备注），右侧空列宽置 0，不扩蓝框 span。
    // 有主表时也不再把空 trailing 并进 span 后整段拷贝共用列（否则空列吃宽、内容列仍短）。
    const syncRegionToShared = bandCount > 0;

    /** 子表内容区左缘：按锚列（侧栏「栏」已下线，不再按侧栏视觉左缘纠偏） */
    const regionContentLeftPx = (region: SubformRegionV2): number => xOf(region.anchorCol);

    const scaleRegionMeaningfulColsToPaper = (region: SubformRegionV2): boolean => {
      const lastLocal = findLastMeaningfulLocalColInRegion(region);
      const fitCount =
        lastLocal >= 0 ? Math.min(region.spanCols, lastLocal + 1) : Math.max(1, region.spanCols);
      const left = regionContentLeftPx(region);
      const target = Math.round(pageW - left);
      if (target < fitCount) return false;
      if (!Array.isArray(region.colWidths) || region.colWidths.length < region.spanCols) {
        region.colWidths = [];
        for (let i = 0; i < region.spanCols; i += 1) {
          region.colWidths.push(
            state.colWidths[region.anchorCol + i] ?? SHEET_DEFAULTS.defaultColWidth,
          );
        }
      }
      const widths: number[] = [];
      for (let i = 0; i < fitCount; i += 1) {
        widths.push(
          region.colWidths[i] ||
            state.colWidths[region.anchorCol + i] ||
            SHEET_DEFAULTS.defaultColWidth,
        );
      }
      if (!scaleWidthsToTarget(widths, target)) return false;
      const sum = widths.reduce((acc, w) => acc + (w || 0), 0);
      if (sum !== target && widths.length) {
        widths[widths.length - 1] = Math.max(1, (widths[widths.length - 1] || 1) - (sum - target));
      }
      for (let i = 0; i < fitCount; i += 1) region.colWidths![i] = widths[i]!;
      for (let i = fitCount; i < region.spanCols; i += 1) region.colWidths![i] = 0;
      return true;
    };

    for (const region of hitRegions) {
      if (!Array.isArray(region.colWidths) || region.colWidths.length !== region.spanCols) {
        region.colWidths = [];
        for (let i = 0; i < region.spanCols; i += 1) {
          region.colWidths.push(
            state.colWidths[region.anchorCol + i] ?? SHEET_DEFAULTS.defaultColWidth,
          );
        }
      }
      const before = region.colWidths.join(',');
      const beforeFill = region.fillPaperWidth === true;

      if (!scaleRegionMeaningfulColsToPaper(region)) {
        regionSkippedNoSpace += 1;
        continue;
      }
      // 有主表：跟主表竖线语义对齐，预览勿再单独 fill；纯子表：标记 fill 便于预览拉满
      region.fillPaperWidth = !syncRegionToShared;
      if (region.colWidths!.join(',') !== before || beforeFill !== region.fillPaperWidth) {
        regionChanged = true;
      }
    }

    if (!hitRegions.length && bandCount === 0) {
      if (regionSkippedNoSpace > 0) {
        return {
          ok: false,
          reason: '选区已超出可打印宽度，请从更靠左的列开始选择',
          c1,
          c2,
          regionCount: 0,
          bandCount: 0,
        };
      }
      return { ok: false, reason: '请先选中有内容的单元格', c1, c2, regionCount: 0, bandCount: 0 };
    }

    const regionAlready =
      hitRegions.length > 0 &&
      !regionChanged &&
      hitRegions.every((sr) => {
        const lastLocal = findLastMeaningfulLocalColInRegion(sr);
        const fitCount =
          lastLocal >= 0 ? Math.min(sr.spanCols, lastLocal + 1) : Math.max(1, sr.spanCols);
        const left = regionContentLeftPx(sr);
        const target = Math.round(pageW - left);
        if (target < 1) return true;
        let sum = 0;
        for (let i = 0; i < fitCount; i += 1) sum += sr.colWidths?.[i] || 0;
        if (Math.abs(sum - target) > 1) return false;
        for (let i = fitCount; i < sr.spanCols; i += 1) {
          if ((sr.colWidths?.[i] || 0) > 0) return false;
        }
        if (syncRegionToShared) return sr.fillPaperWidth !== true;
        return sr.fillPaperWidth === true;
      });
    const bandAlready = bandCount > 0 && !bandChanged && !mainBorderShortOfRedLine;

    if (mainBorderShortOfRedLine && bandCount > 0) {
      return {
        ok: false,
        reason: '表格右边框未能贴到红线，请检查右侧是否有挡住的内容或合并',
        c1,
        c2,
        regionCount: hitRegions.length,
        bandCount,
      };
    }

    if (
      (hitRegions.length === 0 || regionAlready) &&
      (bandCount === 0 || bandAlready) &&
      (regionAlready || bandAlready)
    ) {
      return {
        ok: true,
        reason: 'already',
        c1,
        c2,
        regionCount: hitRegions.length,
        bandCount,
      };
    }

    return {
      ok: true,
      c1,
      c2,
      regionCount: hitRegions.length,
      bandCount,
    };
  }

  function autoFitRowHeight(rows: number[], sample?: AutoFitSampleData | null): void {
    const MIN_H = 22;
    const MAX_H = 200;
    const PAD = 10;

    for (const r of rows) {
      let maxH = MIN_H;
      for (let c = 0; c < SHEET_DEFAULTS.cols; c += 1) {
        const cell = cellAt(r, c);
        if (!cell) continue;
        if (cell.merge && 'parent' in cell.merge) continue;
        const fontSize = cell.style.fontSize ?? 10.5;
        const lineH = Math.ceil(fontSize * 1.6) + PAD;
        if (cell.style.wrap) {
          const span = cell.merge && 'cols' in cell.merge ? Math.max(1, cell.merge.cols || 1) : 1;
          let colW = 0;
          for (let i = 0; i < span; i += 1) colW += state.colWidths[c + i] ?? 80;
          const textW = measureCellTextWidth(cell, sample);
          const lines = Math.max(1, Math.ceil(textW / Math.max(colW - 8, 20)));
          maxH = Math.max(maxH, lines * lineH);
        } else {
          maxH = Math.max(maxH, lineH);
        }
      }
      state.rowHeights[r] = Math.max(MIN_H, Math.min(MAX_H, maxH));
    }
    // 同步子表带模板行高，预览扩行读 region.rowHeights
    for (const region of state.subformRegions) {
      if (!Array.isArray(region.rowHeights)) region.rowHeights = [];
      region.rowHeights.length = region.spanRows;
      for (let i = 0; i < region.spanRows; i += 1) {
        region.rowHeights[i] =
          state.rowHeights[region.anchorRow + i] ?? SHEET_DEFAULTS.defaultRowHeight;
      }
    }
  }

  return {
    state,
    cellAt,
    setCellValue,
    setCellStyle,
    getMergeAt,
    normalizeCell,
    expandSelectionForMerges,
    normalizedSelection,
    sumRange,
    xOf,
    yOf,
    totalWidth,
    totalHeight,
    rebuildMergeMarkers,
    toggleMerge,
    unmergeAt,
    insertRows,
    deleteRows,
    insertCols,
    insertCellsLeftInRowBand,
    insertCellsUpInColBand,
    insertCellsShiftLeft,
    insertCellsShiftUp,
    deleteCellsLeftInRowBand,
    deleteCellsUpInColBand,
    deleteCellsShiftRight,
    deleteCellsShiftDown,
    deleteCols,
    moveCols,
    moveRows,
    extractRegion,
    applyRegionStyles,
    cloneData,
    cloneDataForHistory,
    restoreData,
    resetToEmpty,
    autoFitColWidth,
    autoFitRegionColWidths,
    autoFitSelectionColWidths,
    autoFitRowHeight,
    constrainColWidthsToPaper,
    fitColWidthsToPaper,
    fitSelectionToPaperWidth,
  };
}
