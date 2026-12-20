import axios from 'axios';
import type * as XLSXNS from 'xlsx';
import type { FileImportPreviewLayout, PreviewHeaderMerge } from '../types/fileImportPreviewLayout';
import { applyExcelSubtableExpand } from './excelSubtableExpand';

type WorkSheet = XLSXNS.WorkSheet;
type Range = XLSXNS.Range;

export type { FileImportPreviewLayout };

export type FileImportPreviewRow = Record<string, string | number | boolean | null>;

export interface FileImportPreviewResult {
  columns: string[];
  rows: FileImportPreviewRow[];
  /** 子表展开 / fill-down 前的原始样例行（写入 sample_rows_json） */
  rowsBeforeExpand?: FileImportPreviewRow[];
  totalRows: number;
  previewLayout?: FileImportPreviewLayout | null;
}

const MAX_COLUMN_NAME_BYTES = 128;

/** 列名按 UTF-8 字节截断，避免后端 max:128 校验失败 */
export function truncateColumnNameToMaxBytes(
  name: string,
  maxBytes = MAX_COLUMN_NAME_BYTES,
): string {
  const enc = new TextEncoder();
  if (enc.encode(name).length <= maxBytes) return name;
  let lo = 0;
  let hi = name.length;
  while (lo < hi) {
    const mid = Math.ceil((lo + hi) / 2);
    if (enc.encode(name.slice(0, mid)).length <= maxBytes) lo = mid;
    else hi = mid - 1;
  }
  return name.slice(0, lo);
}

/** 空表头占位为 column_N，避免多列同名 "-" */
export function normalizeHeaderCell(value: unknown, index: number): string {
  const s = String(value ?? '').trim();
  const base = s || `column_${index + 1}`;
  return truncateColumnNameToMaxBytes(base);
}

/** 重复列名追加 _2、_3…，保证对象 key 与提交 payload 唯一 */
export function dedupeColumnNames(rawNames: string[]): string[] {
  const counts = new Map<string, number>();
  return rawNames.map((name, idx) => {
    const base = truncateColumnNameToMaxBytes(String(name ?? '').trim() || `column_${idx + 1}`);
    const key = base.toLowerCase();
    const prev = counts.get(key) ?? 0;
    counts.set(key, prev + 1);
    if (prev === 0) return base;
    return `${base}_${prev + 1}`;
  });
}

function isBlankCell(v: unknown): boolean {
  return v === null || v === undefined || String(v).trim() === '';
}

/** 将 sheet 读为二维矩阵，并按 !merges 用左上角值填充合并区域 */
export function sheetToFilledMatrix(sheet: WorkSheet, XLSX: typeof import('xlsx')): unknown[][] {
  const ref = sheet['!ref'];
  if (!ref) return [];
  const range = XLSX.utils.decode_range(ref);
  const matrix: unknown[][] = [];
  for (let r = range.s.r; r <= range.e.r; r++) {
    const row: unknown[] = [];
    for (let c = range.s.c; c <= range.e.c; c++) {
      const cellRef = XLSX.utils.encode_cell({ r, c });
      const cell = sheet[cellRef] as { v?: unknown; w?: string } | undefined;
      if (!cell) {
        row.push('');
        continue;
      }
      if (cell.w != null && String(cell.w).trim() !== '') row.push(cell.w);
      else if (cell.v !== null && cell.v !== undefined) row.push(cell.v);
      else row.push('');
    }
    matrix.push(row);
  }
  return fillMergedCellsInMatrix(matrix, sheet['!merges'], range.s.r, range.s.c);
}

/** 合并单元格：用主格（左上角）值填充区域内空白格 */
export function fillMergedCellsInMatrix(
  matrix: unknown[][],
  merges: Range[] | undefined,
  rangeStartRow: number,
  rangeStartCol: number,
): unknown[][] {
  if (!merges?.length) return matrix;
  const out = matrix.map((row) => [...row]);
  for (const merge of merges) {
    const sr = merge.s.r - rangeStartRow;
    const sc = merge.s.c - rangeStartCol;
    const er = merge.e.r - rangeStartRow;
    const ec = merge.e.c - rangeStartCol;
    if (sr < 0 || sc < 0 || sr >= out.length) continue;

    let master: unknown = out[sr]?.[sc];
    if (isBlankCell(master)) {
      outer: for (let r = sr; r <= er; r++) {
        for (let c = sc; c <= ec; c++) {
          const v = out[r]?.[c];
          if (!isBlankCell(v)) {
            master = v;
            break outer;
          }
        }
      }
    }
    if (isBlankCell(master)) continue;

    for (let r = sr; r <= er; r++) {
      if (!out[r]) out[r] = [];
      for (let c = sc; c <= ec; c++) {
        if (isBlankCell(out[r][c])) out[r][c] = master;
      }
    }
  }
  return out;
}

function cellStr(v: unknown): string {
  if (isBlankCell(v)) return '';
  return String(v).trim();
}

/** 单元格文案是否像样例数据（非表头） */
function cellLooksLikeSampleDataValue(value: string): boolean {
  const s = String(value ?? '').trim();
  if (!s) return false;
  if (/^[0-9a-f]{16,}$/i.test(s)) return true;
  if (/^\d+(\.\d+)?$/.test(s)) return true;
  if (/\d{4}年\d{1,2}月\d{1,2}日/.test(s)) return true;
  if (/^\d{4}[-/]\d{1,2}[-/]\d{1,2}/.test(s)) return true;
  if (/^1\d{10}$/.test(s)) return true;
  if (/^[A-Za-z][A-Za-z0-9_-]{3,}$/.test(s) && /\d/.test(s)) return true;
  if (
    /^[\u4E00-\u9FA5]{1,4}(老师|教授|同学|先生|女士|医生|经理|主任|总监|组长|队长|班长|师傅)$/.test(
      s,
    )
  )
    return true;
  if (/[一二三四五六七八九十]/.test(s) && /[年级班]/.test(s)) return true;
  if (
    /^(正常|异常|在读|休学|毕业|退学|肄业|在职|离职|退休|待岗|启用|停用|禁用|有效|无效|过期|通过|拒绝|驳回|待审|已审|审核中|待处理|已处理|处理中|进行中|已完成|未完成|已取消|已关闭|是|否|男|女|已婚|未婚|合格|不合格|及格|优秀|良好|中等|差)$/.test(
      s,
    )
  )
    return true;
  return false;
}

/** 单元格文案是否像表头标签 */
function cellLooksLikeHeaderLabel(value: string): boolean {
  const s = String(value ?? '').trim();
  if (!s) return false;
  if (cellLooksLikeSampleDataValue(s)) return false;
  // 纯字母数字编号更像数据
  if (/^[A-Z0-9_-]{4,}$/i.test(s) && /\d/.test(s)) return false;
  return /[\u4E00-\u9FA5a-zA-Z_]/.test(s) && s.length <= 64;
}

/**
 * 判断 Excel 第 2 行是否为子表头（非首行数据误入）。
 * 方案 A：第二行若多列为样例数据特征，则不算子表头。
 */
function detectSubHeaderRow(h0: string[], h1: string[]): boolean {
  let detailLabels = 0;
  let dataLikeInH1 = 0;
  let labelLikeInH1 = 0;
  let nonEmptyH1 = 0;

  for (let i = 0; i < Math.max(h0.length, h1.length); i++) {
    const a = h0[i] ?? '';
    const b = h1[i] ?? '';
    if (!b) continue;
    nonEmptyH1++;
    if (cellLooksLikeSampleDataValue(b)) dataLikeInH1++;
    if (cellLooksLikeHeaderLabel(b)) labelLikeInH1++;
    if (b && b !== a && cellLooksLikeHeaderLabel(b)) detailLabels++;
  }

  if (nonEmptyH1 >= 2 && dataLikeInH1 >= Math.max(2, Math.ceil(nonEmptyH1 * 0.4))) {
    return false;
  }

  // 第一行整体像表头、第二行整体像数据 → 非子表头
  let labelLikeH0 = 0;
  let nonEmptyH0 = 0;
  for (const a of h0) {
    const s = String(a ?? '').trim();
    if (!s) continue;
    nonEmptyH0++;
    if (cellLooksLikeHeaderLabel(s)) labelLikeH0++;
  }
  if (
    nonEmptyH0 >= 2 &&
    labelLikeH0 >= Math.max(2, Math.ceil(nonEmptyH0 * 0.5)) &&
    dataLikeInH1 >= Math.max(1, Math.ceil(nonEmptyH1 * 0.3))
  ) {
    return false;
  }

  const HEADER_DESCRIPTOR_RE =
    /(姓名|名称|名字|编号|序号|编码|代码|日期|时间|状态|备注|类型|类别|地址|描述|说明|电话|手机|邮箱|金额|价格|单价|数量|年龄|性别|部门|岗位|职位|职务|标签|分类|等级|级别|合计|总计|总额|比例|方式|来源|原因|结果)/;
  let h0Descriptors = 0;
  let h1Descriptors = 0;
  for (const a of h0) {
    if (a && HEADER_DESCRIPTOR_RE.test(a)) h0Descriptors++;
  }
  for (const b of h1) {
    if (b && HEADER_DESCRIPTOR_RE.test(b)) h1Descriptors++;
  }
  if (h0Descriptors >= 2 && h0Descriptors >= Math.ceil(nonEmptyH0 * 0.3) && h1Descriptors === 0) {
    return false;
  }

  return detailLabels >= 2 && labelLikeInH1 >= 2;
}

/** 表头行是否整体像样例数据（用于折叠错误的 header_rows[1]） */
export function headerRowLooksLikeSampleData(row: string[]): boolean {
  let dataLike = 0;
  let nonEmpty = 0;
  for (const cell of row) {
    const s = String(cell ?? '').trim();
    if (!s) continue;
    nonEmpty++;
    if (cellLooksLikeSampleDataValue(s)) dataLike++;
  }
  return nonEmpty >= 2 && dataLike >= Math.max(2, Math.ceil(nonEmpty * 0.4));
}

/**
 * 预览用表头行：若双层 header 的第二行实为样例数据，仅保留第一行（方案 B）。
 */
export function effectivePreviewHeaderRows(
  layout: FileImportPreviewLayout | null | undefined,
): string[][] {
  if (!layout?.header_rows?.length) return [];
  if (layout.header_rows.length === 1) return layout.header_rows;

  const last = layout.header_rows[layout.header_rows.length - 1] ?? [];
  if (headerRowLooksLikeSampleData(last)) {
    return [layout.header_rows[0] ?? []];
  }

  return layout.header_rows;
}

function buildHeaderMerges(
  merges: Range[] | undefined,
  rangeStartRow: number,
  rangeStartCol: number,
  headerRowCount: number,
  colCount: number,
): PreviewHeaderMerge[] {
  const out: PreviewHeaderMerge[] = [];
  for (const m of merges ?? []) {
    const sr = m.s.r - rangeStartRow;
    let sc = m.s.c - rangeStartCol;
    let er = m.e.r - rangeStartRow;
    let ec = m.e.c - rangeStartCol;
    if (sr < 0 || sr >= headerRowCount) continue;
    if (sc >= colCount) continue;
    if (ec >= colCount) ec = colCount - 1;
    if (sc < 0) sc = 0;
    if (er < sr) continue;
    if (er >= headerRowCount) er = headerRowCount - 1;
    const rowspan = er - sr + 1;
    const colspan = ec - sc + 1;
    if (rowspan < 1 || colspan < 1) continue;
    out.push({ row: sr, col: sc, rowspan, colspan });
  }
  return out;
}

/** 横向重复的一级标题（合并填充后多列同值 + 下行子表头不同）→ 合成 colspan */
function inferHorizontalHeaderMerges(
  h0: string[],
  h1: string[],
  headerRowCount: number,
): PreviewHeaderMerge[] {
  if (headerRowCount < 2) return [];
  const out: PreviewHeaderMerge[] = [];
  let i = 0;
  while (i < h0.length) {
    const label = h0[i];
    if (!label) {
      i++;
      continue;
    }
    let j = i + 1;
    while (j < h0.length && h0[j] === label) j++;
    const span = j - i;
    if (span > 1) {
      const subLabels = h1.slice(i, j).filter((x) => x && x !== label);
      if (subLabels.length >= 2) {
        out.push({ row: 0, col: i, rowspan: 1, colspan: span });
      }
    }
    i = j;
  }
  return out;
}

/** 一级表头占两行（纵向合并） */
function inferVerticalHeaderMerges(
  h0: string[],
  h1: string[],
  headerRowCount: number,
): PreviewHeaderMerge[] {
  if (headerRowCount < 2) return [];
  const out: PreviewHeaderMerge[] = [];
  for (let i = 0; i < h0.length; i++) {
    if (!h0[i]) continue;
    const sub = h1[i] ?? '';
    if (!sub || sub === h0[i]) {
      out.push({ row: 0, col: i, rowspan: 2, colspan: 1 });
    }
  }
  return out;
}

function mergeHeaderMerges(...groups: PreviewHeaderMerge[][]): PreviewHeaderMerge[] {
  const seen = new Set<string>();
  const out: PreviewHeaderMerge[] = [];
  for (const group of groups) {
    for (const m of group) {
      const key = `${m.row}:${m.col}:${m.rowspan}:${m.colspan}`;
      if (seen.has(key)) continue;
      seen.add(key);
      out.push(m);
    }
  }
  return out;
}

/** 非锚点格清空，避免一级标题重复展示 */
function collapseHeaderRowByMerges(row: string[], merges: PreviewHeaderMerge[]): string[] {
  const out = [...row];
  for (const m of merges) {
    for (let r = m.row; r < m.row + m.rowspan; r++) {
      for (let c = m.col + 1; c < m.col + m.colspan; c++) {
        if (c < out.length) out[c] = '';
      }
    }
  }
  return out;
}

function detectRowspanColumnsFromMerges(
  merges: Range[] | undefined,
  columnKeys: string[],
  rangeStartRow: number,
  rangeStartCol: number,
  headerRowCount: number,
): string[] {
  const colIdx = new Set<number>();
  for (const m of merges ?? []) {
    const sr = m.s.r - rangeStartRow;
    const sc = m.s.c - rangeStartCol;
    const er = m.e.r - rangeStartRow;
    const ec = m.e.c - rangeStartCol;
    if (sc < 0 || sc >= columnKeys.length) continue;
    if (sc !== ec) continue;
    if (sr === 0 && er >= headerRowCount - 1 && headerRowCount >= 2) {
      colIdx.add(sc);
    }
    if (sr >= headerRowCount && er > sr) {
      colIdx.add(sc);
    }
  }
  return [...colIdx]
    .sort((a, b) => a - b)
    .map((i) => columnKeys[i])
    .filter(Boolean);
}

/** 修正已存储 layout 的表头展示（兼容旧数据未写入 merge 或 h0 重复填充） */
export function repairPreviewLayoutDisplay(
  layout: FileImportPreviewLayout,
): FileImportPreviewLayout {
  const headerRowCount = layout.header_rows.length;
  if (headerRowCount < 2) return layout;

  const h0 = layout.header_rows[0] ?? [];
  const h1 = layout.header_rows[1] ?? [];

  const header_merges = mergeHeaderMerges(
    layout.header_merges,
    inferHorizontalHeaderMerges(h0, h1, headerRowCount),
    inferVerticalHeaderMerges(h0, h1, headerRowCount),
  );

  const displayH1 = [...h1];
  for (const m of header_merges) {
    if (m.rowspan >= 2) {
      for (let c = m.col; c < m.col + m.colspan; c++) {
        if (c < displayH1.length) displayH1[c] = '';
      }
    }
  }

  return {
    ...layout,
    header_rows: [collapseHeaderRowByMerges(h0, header_merges), displayH1],
    header_merges,
  };
}

/** 元数据列名是否误为首行样例值（如长 hex、与首格相同等） */
export function columnsMetadataLooksLikeRowData(
  columns: string[],
  firstRow: Record<string, unknown>,
): boolean {
  if (columns.length < 2) return false;

  let same = 0;
  let nonEmpty = 0;
  for (const col of columns) {
    const key = String(col ?? '').trim();
    if (!key) continue;
    const cell = String(firstRow[key] ?? '').trim();
    if (!cell) continue;
    nonEmpty++;
    if (cell === key) same++;
  }
  if (nonEmpty >= 2 && same >= Math.max(2, Math.ceil(nonEmpty * 0.6))) {
    return true;
  }

  let dataLikeHeaders = 0;
  for (const col of columns) {
    const c = String(col ?? '').trim();
    if (!c) continue;
    if (/^[0-9a-f]{16,}$/i.test(c)) dataLikeHeaders++;
    else if (/_\d+$/.test(c)) {
      const base = c.replace(/_\d+$/, '');
      if (columns.some((x) => x !== c && String(x).replace(/_\d+$/, '') === base)) {
        dataLikeHeaders++;
      }
    }
  }

  return dataLikeHeaders >= 2;
}

/**
 * 检测 Excel 子表/合并单元格展示布局（仅预览用，不改变扁平行数据）。
 */
export function detectPreviewLayout(
  matrix: unknown[][],
  merges: Range[] | undefined,
  columnKeys: string[],
  rangeStartRow: number,
  rangeStartCol: number,
  hasHeader: boolean,
): FileImportPreviewLayout | null {
  if (!hasHeader || matrix.length < 1 || columnKeys.length === 0) return null;

  const colCount = columnKeys.length;
  const h0 = Array.from({ length: colCount }, (_, i) => cellStr((matrix[0] ?? [])[i]));
  const h1 = Array.from({ length: colCount }, (_, i) => cellStr((matrix[1] ?? [])[i]));
  const hasSubHeader = matrix.length >= 2 && detectSubHeaderRow(h0, h1);
  const headerRowCount = hasSubHeader ? 2 : 1;

  const header_merges = mergeHeaderMerges(
    buildHeaderMerges(merges, rangeStartRow, rangeStartCol, headerRowCount, colCount),
    hasSubHeader ? inferHorizontalHeaderMerges(h0, h1, headerRowCount) : [],
    hasSubHeader ? inferVerticalHeaderMerges(h0, h1, headerRowCount) : [],
  );

  const displayH0 = collapseHeaderRowByMerges(h0, header_merges);
  const displayH1 = [...h1];
  if (hasSubHeader) {
    for (const m of header_merges) {
      if (m.rowspan >= 2) {
        for (let c = m.col; c < m.col + m.colspan; c++) {
          if (c < displayH1.length) displayH1[c] = '';
        }
      }
    }
  }

  let rowspan_columns = detectRowspanColumnsFromMerges(
    merges,
    columnKeys,
    rangeStartRow,
    rangeStartCol,
    headerRowCount,
  );

  if (rowspan_columns.length === 0 && hasSubHeader) {
    rowspan_columns = columnKeys.slice(0, Math.min(3, columnKeys.length));
  }

  const column_display_names: Record<string, string> = {};
  if (hasSubHeader) {
    for (let i = 0; i < colCount; i++) {
      if (h1[i] && h1[i] !== h0[i]) column_display_names[columnKeys[i]] = h1[i];
    }
  } else {
    for (let i = 0; i < colCount; i++) {
      const label = displayH0[i] || columnKeys[i];
      if (label) column_display_names[columnKeys[i]] = label;
    }
  }

  const sub_fields = hasSubHeader
    ? columnKeys.filter((key, i) => {
        if (rowspan_columns.includes(key)) return false;
        const sub = h1[i] ?? '';
        const top = h0[i] ?? '';
        return sub !== '' && sub !== top;
      })
    : [];

  return {
    header_rows: hasSubHeader ? [displayH0, displayH1] : [displayH0],
    header_merges,
    rowspan_columns,
    main_fields: rowspan_columns.length ? [...rowspan_columns] : undefined,
    sub_fields: sub_fields.length ? sub_fields : undefined,
    column_display_names: Object.keys(column_display_names).length
      ? column_display_names
      : undefined,
    column_keys: [...columnKeys],
  };
}

/** 读取 sheet 范围起点（用于 merge 坐标换算） */
export function sheetRangeStart(
  sheet: WorkSheet,
  XLSX: typeof import('xlsx'),
): { row: number; col: number } {
  const ref = sheet['!ref'];
  if (!ref) return { row: 0, col: 0 };
  const range = XLSX.utils.decode_range(ref);
  return { row: range.s.r, col: range.s.c };
}

export function buildPreviewFromMatrix(
  matrix: unknown[][],
  hasHeader: boolean,
): FileImportPreviewResult {
  if (!matrix.length) throw new Error('文件内容为空');

  let headerSourceRow = 0;
  let bodyStartRow = 0;

  if (hasHeader) {
    const h0 = matrix[0] ?? [];
    const h1 = matrix.length >= 2 ? (matrix[1] ?? []) : [];
    const width = Math.max(h0.length, h1.length, 1);
    const h0Str = Array.from({ length: width }, (_, i) => cellStr(h0[i]));
    const h1Str = Array.from({ length: width }, (_, i) => cellStr(h1[i]));
    const hasSubHeader = matrix.length >= 2 && detectSubHeaderRow(h0Str, h1Str);
    if (hasSubHeader) {
      headerSourceRow = 1;
      bodyStartRow = 2;
    } else {
      headerSourceRow = 0;
      bodyStartRow = 1;
    }
  }

  const headerRow = hasHeader ? (matrix[headerSourceRow] ?? []) : [];
  const body = hasHeader ? matrix.slice(bodyStartRow) : matrix;
  const colCount = Math.max(
    headerRow.length,
    ...body.map((row) => (Array.isArray(row) ? row.length : 0)),
    1,
  );

  const rawHeaders = Array.from({ length: colCount }, (_, idx) => {
    if (!hasHeader) return `column_${idx + 1}`;
    return normalizeHeaderCell(headerRow[idx], idx);
  });
  const columns = dedupeColumnNames(rawHeaders);

  const rows: FileImportPreviewRow[] = body.map((row) => {
    const arr = Array.isArray(row) ? row : [];
    const item: FileImportPreviewRow = {};
    columns.forEach((col, idx) => {
      const v = arr[idx];
      item[col] = (v as string | number | boolean | null | undefined) ?? '';
    });
    return item;
  });

  return {
    columns,
    rows,
    totalRows: rows.length,
  };
}

/**
 * Excel 完整解析：矩阵 → 列/行 → 子表 layout → 主表 fill-down 与子表扁平行展开。
 * 普通单行表头仅取第一行作表头；真·双行表头时取第二行作列 key。
 */
export function buildExcelImportPreview(
  matrix: unknown[][],
  hasHeader: boolean,
  merges: Range[] | undefined,
  rangeStartRow: number,
  rangeStartCol: number,
): FileImportPreviewResult {
  const base = buildPreviewFromMatrix(matrix, hasHeader);
  if (!hasHeader) {
    return { ...base, previewLayout: null };
  }

  let layout = detectPreviewLayout(
    matrix,
    merges,
    base.columns,
    rangeStartRow,
    rangeStartCol,
    hasHeader,
  );

  const expanded = applyExcelSubtableExpand(base.columns, base.rows, layout);
  layout = expanded.layout;

  return {
    columns: expanded.columns,
    rows: expanded.rows as FileImportPreviewRow[],
    rowsBeforeExpand: base.rows as FileImportPreviewRow[],
    totalRows: expanded.rows.length,
    previewLayout: layout,
  };
}

/**
 * 剔除误入数据区的表头行（双层表头 Excel 旧解析仅 skip 第一行时会产生；仅影响预览展示）。
 */
export function stripDuplicateHeaderRowsFromPreview(
  rows: Array<Record<string, unknown>>,
  layout: FileImportPreviewLayout | null | undefined,
  columns: string[],
): Array<Record<string, unknown>> {
  if (!rows.length || !layout?.header_rows?.length) return rows;

  const subHeaderRow =
    layout.header_rows.length >= 2
      ? layout.header_rows[layout.header_rows.length - 1]
      : layout.header_rows[0];
  const keys = layout.column_keys?.length ? layout.column_keys : columns;

  const isHeaderLikeRow = (row: Record<string, unknown>): boolean => {
    let compared = 0;
    let matched = 0;
    for (let i = 0; i < keys.length; i++) {
      const key = keys[i];
      if (!key) continue;
      const label = String(subHeaderRow[i] ?? layout.column_display_names?.[key] ?? key).trim();
      if (!label) continue;
      compared++;
      const cell = String(row[key] ?? '').trim();
      if (cell === label) matched++;
    }
    return compared >= 2 && matched >= Math.max(2, compared - 1);
  };

  let start = 0;
  while (start < rows.length && start < 2 && isHeaderLikeRow(rows[start]!)) {
    start++;
  }
  return start > 0 ? rows.slice(start) : rows;
}

/** 解析 API / 其它接口 422 等错误，拼接 message + errors 详情 */
export function formatApiErrorMessage(e: unknown, fallback = '请求失败'): string {
  if (axios.isAxiosError(e)) {
    const data = e.response?.data as
      | { message?: string; errors?: Record<string, string[] | string> }
      | undefined;
    const parts: string[] = [];
    if (typeof data?.message === 'string' && data.message.trim()) {
      parts.push(data.message.trim());
    }
    if (data?.errors && typeof data.errors === 'object') {
      const seen = new Set(parts);
      for (const [field, val] of Object.entries(data.errors)) {
        const msgs = Array.isArray(val) ? val : [String(val)];
        for (const m of msgs) {
          const text = String(m).trim();
          if (!text || seen.has(text)) continue;
          seen.add(text);
          parts.push(`${field}: ${text}`);
        }
      }
    }
    if (parts.length) return parts.join('；');
    if (e.message) return e.message;
  }
  if (e instanceof Error && e.message) return e.message;
  return fallback;
}
