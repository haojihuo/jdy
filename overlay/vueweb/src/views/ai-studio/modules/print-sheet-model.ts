import type { Cell, MergeRegion, TemplateData } from '@/views/form-print/editor/types';
import {
  isMergeAnchor,
  makeDefaultPaper,
  makeDefaultPrintOptions,
} from '@/views/form-print/editor/types';
import {
  previewCellBorderCss,
  previewCellCssStyle,
} from '@/views/form-print/editor/utils/preview-cell-style';

/**
 * 打印模板「设计视图」的排版：哪些格子要出、每格多大、里面是什么。
 *
 * 从 print-sheet.vue 里拿出来，是因为蜂群看板也要用同一份结果 —— 它得先知道
 * 一份模板有哪些格子值得画，才能把它们分给几个光标；两边各算一遍迟早对不上。
 */

/** 有内容的区域之外再多留几行几列，看得出这是一张还能往外长的表，而不是被裁掉了 */
const PAD_ROWS = 2;
const PAD_COLS = 1;
const DEFAULT_COL_WIDTH = 108;
const DEFAULT_ROW_HEIGHT = 28;

export interface SheetCell {
  key: string;
  r: number;
  c: number;
  rowspan: number;
  colspan: number;
  text: string;
  /** 字段 / 系统字段 / 公式等占位，画成芯片而不是普通文字 */
  chip: '' | 'field' | 'system' | 'formula' | 'qrcode';
  image: string;
  style: Record<string, string>;
  border: string;
  inSubform: boolean;
  subformLabel: string;
  /** 这一格上有东西（字、框线、底色、明细区）：蜂群看板只画这些格子 */
  paintable: boolean;
}

export interface SheetModel {
  rows: SheetCell[][];
  colWidths: number[];
  rowHeights: number[];
  tableWidth: number;
}

/** 后端造的 TemplateData 可能少几个可选块，预览组件对这些是硬依赖 */
export function normalizeTemplateData(raw: Record<string, unknown>): TemplateData {
  const source = raw as Partial<TemplateData>;
  return {
    ...source,
    cells: Array.isArray(source.cells) ? source.cells : [],
    rowHeights: Array.isArray(source.rowHeights) ? source.rowHeights : [],
    colWidths: Array.isArray(source.colWidths) ? source.colWidths : [],
    merges: Array.isArray(source.merges) ? source.merges : [],
    printOptions: { ...makeDefaultPrintOptions(), ...(source.printOptions ?? {}) },
    paper: { ...makeDefaultPaper(), ...(source.paper ?? {}) },
  };
}

function cellHasContent(cell: Cell | undefined): boolean {
  if (!cell) return false;
  if (cell.value || cell.binding) return true;
  return Boolean(cell.merge && isMergeAnchor(cell.merge));
}

/** 合并区：优先用 merges 数组，没有就从格子上的 merge 标记还原 */
function mergesOf(data: TemplateData): MergeRegion[] {
  if (Array.isArray(data.merges) && data.merges.length) return data.merges;
  const out: MergeRegion[] = [];
  data.cells.forEach((row, r) => {
    row.forEach((cell, c) => {
      if (cell?.merge && isMergeAnchor(cell.merge)) {
        out.push({ r1: r, c1: c, r2: r + cell.merge.rows - 1, c2: c + cell.merge.cols - 1 });
      }
    });
  });
  return out;
}

function describe(cell: Cell): Pick<SheetCell, 'text' | 'chip' | 'image'> {
  const b = cell.binding;
  if (!b) return { text: cell.value ?? '', chip: '', image: '' };
  switch (b.type) {
    case 'field':
      return { text: b.fieldLabel || b.fieldCode, chip: 'field', image: '' };
    case 'system':
      return { text: b.label || b.systemKey, chip: 'system', image: '' };
    case 'formula':
      return { text: `= ${b.expression}`, chip: 'formula', image: '' };
    case 'qrcode':
      return {
        text: b.qrConfigName || b.label || b.fieldLabel || '二维码',
        chip: 'qrcode',
        image: '',
      };
    case 'static_image':
      return { text: '', chip: '', image: b.dataUrl };
    default:
      return { text: cell.value ?? '', chip: '', image: '' };
  }
}

/** 合并区的锚点格，和被合并区盖住、不该出 td 的格子 */
function coverageOf(merges: MergeRegion[]) {
  const anchors = new Map<string, MergeRegion>();
  const covered = new Set<string>();
  for (const m of merges) {
    anchors.set(`${m.r1}:${m.c1}`, m);
    for (let r = m.r1; r <= m.r2; r += 1) {
      for (let c = m.c1; c <= m.c2; c += 1) {
        if (r !== m.r1 || c !== m.c1) covered.add(`${r}:${c}`);
      }
    }
  }
  return { anchors, covered };
}

/** 要画出几行几列：有内容的区域，外加留白 */
function extentOf(data: TemplateData, merges: MergeRegion[]): { rows: number; cols: number } {
  let maxR = -1;
  let maxC = -1;
  data.cells.forEach((row, r) => {
    row.forEach((cell, c) => {
      if (cellHasContent(cell)) {
        maxR = Math.max(maxR, r);
        maxC = Math.max(maxC, c);
      }
    });
  });
  for (const m of merges) {
    maxR = Math.max(maxR, m.r2);
    maxC = Math.max(maxC, m.c2);
  }
  for (const region of data.subformRegions ?? []) {
    maxR = Math.max(maxR, region.anchorRow + region.spanRows - 1);
    maxC = Math.max(maxC, region.anchorCol + region.spanCols - 1);
  }

  const totalRows = data.cells.length;
  const totalCols = data.colWidths?.length ?? 0;
  return {
    rows: Math.min(Math.max(maxR + 1 + PAD_ROWS, 6), Math.max(totalRows, maxR + 1)),
    cols: Math.min(Math.max(maxC + 1 + PAD_COLS, 4), Math.max(totalCols, maxC + 1)),
  };
}

/** 这一格落在哪个明细区里；不在就回 null */
function subformAt(data: TemplateData, r: number, c: number): string | null {
  for (const region of data.subformRegions ?? []) {
    if (
      r >= region.anchorRow &&
      r < region.anchorRow + region.spanRows &&
      c >= region.anchorCol &&
      c < region.anchorCol + region.spanCols
    ) {
      return region.tables?.map((t) => t.subformLabel).join('、') || '明细表';
    }
  }
  return null;
}

export function buildSheetModel(data: TemplateData): SheetModel {
  const merges = mergesOf(data);
  const { anchors, covered } = coverageOf(merges);
  const extent = extentOf(data, merges);

  const colWidths = Array.from(
    { length: extent.cols },
    (_, c) => data.colWidths?.[c] ?? DEFAULT_COL_WIDTH,
  );
  const rowHeights = Array.from(
    { length: extent.rows },
    (_, r) => data.rowHeights?.[r] ?? DEFAULT_ROW_HEIGHT,
  );

  const buildCell = (r: number, c: number): SheetCell => {
    const key = `${r}:${c}`;
    const cell: Cell = data.cells[r]?.[c] ?? { value: '', style: {}, merge: null, binding: null };
    const style = cell.style ?? {};
    const merge = anchors.get(key);
    const sub = subformAt(data, r, c);
    const content = describe(cell);
    const border = previewCellBorderCss(style);
    const marks = [content.text, content.image, border, style.fill, merge, sub !== null];

    return {
      key,
      r,
      c,
      rowspan: merge ? Math.min(merge.r2, extent.rows - 1) - merge.r1 + 1 : 1,
      colspan: merge ? Math.min(merge.c2, extent.cols - 1) - merge.c1 + 1 : 1,
      ...content,
      style: previewCellCssStyle(style),
      border,
      inSubform: sub !== null,
      subformLabel: sub ?? '',
      paintable: marks.some(Boolean),
    };
  };

  const rows: SheetCell[][] = [];
  for (let r = 0; r < extent.rows; r += 1) {
    const row: SheetCell[] = [];
    for (let c = 0; c < extent.cols; c += 1) {
      // 被合并区盖住的格子不出 td，锚点格的 rowspan/colspan 会顶上来
      if (!covered.has(`${r}:${c}`)) row.push(buildCell(r, c));
    }
    rows.push(row);
  }

  return {
    rows,
    colWidths,
    rowHeights,
    tableWidth: colWidths.reduce((a, b) => a + b, 0) + 36,
  };
}

/** 值得画的格子，按从上到下、从左到右的阅读顺序 */
export function paintableCells(model: SheetModel): SheetCell[] {
  return model.rows.flatMap((row) => row.filter((cell) => cell.paintable));
}
