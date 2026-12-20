import type { FileImportPreviewLayout } from '../types/fileImportPreviewLayout';
import { normalizePreviewLayout } from '../types/fileImportPreviewLayout';
import { applyExcelSubtableExpand } from './excelSubtableExpand';
import { stripDuplicateHeaderRowsFromPreview } from './fileImportParse';
import { inferFallbackRowspanColumns, rowGroupKey } from './previewRowSpan';

export type JoinSourcePreviewEntry = {
  columns: string[];
  rows: Array<Record<string, unknown>>;
  /** 子表展开前的原始样例行（主表模式回退用） */
  rows_before_expand?: Array<Record<string, unknown>>;
  preview_layout?: FileImportPreviewLayout | null;
};

/** 主表去重优先使用的 ID 列 */
const MAIN_ROW_DEDUPE_KEYS = ['data_id', 'id', '主表ID', 'main_id'];

/** 解析 preview API 响应为下游 JOIN/合并 使用的结构 */
export function parseDataSourcePreviewPayload(
  raw: unknown,
  normalizeRows: (
    rows: unknown,
    columns: string[],
  ) => { columns: string[]; rows: Array<Record<string, unknown>> },
): JoinSourcePreviewEntry {
  const data = raw as
    | { columns?: unknown; rows?: unknown; preview_layout?: unknown }
    | null
    | undefined;
  const columns = Array.isArray(data?.columns) ? (data!.columns as string[]) : [];
  const normalized = normalizeRows(data?.rows, columns);
  const layout = normalizePreviewLayout(data?.preview_layout);
  const rowsBeforeExpand = normalized.rows.map((r) => ({ ...r }));
  const expanded = applyExcelSubtableExpand(normalized.columns, normalized.rows, layout);
  return {
    columns: expanded.columns,
    rows: expanded.rows,
    rows_before_expand: rowsBeforeExpand,
    preview_layout: expanded.layout,
  };
}

/**
 * 子表明细列 key（优先 layout.sub_fields，兼容未展开的双层表头 layout）。
 */
export function resolveSubtableColumnLabels(
  layout: FileImportPreviewLayout | null | undefined,
  previewColumns: string[],
): string[] {
  if (!layout || previewColumns.length === 0) return [];

  if (layout.sub_fields?.length) {
    const set = new Set(previewColumns);
    return layout.sub_fields.filter((c) => set.has(c));
  }

  if (layout.header_rows.length < 2) return [];

  const rowspanSet = new Set(layout.rowspan_columns ?? []);
  const h0 = layout.header_rows[0] ?? [];
  const h1 = layout.header_rows[layout.header_rows.length - 1] ?? [];
  const keys = layout.column_keys?.length ? layout.column_keys : previewColumns;
  const previewSet = new Set(previewColumns);
  const out: string[] = [];

  for (let i = 0; i < keys.length; i++) {
    const key = String(keys[i] ?? '').trim();
    if (!key) continue;

    let colName = key;
    if (!previewSet.has(colName)) {
      const display = layout.column_display_names?.[key];
      if (display && previewSet.has(display)) colName = display;
      else continue;
    }

    if (rowspanSet.has(key) || rowspanSet.has(colName)) continue;

    const sub = String(h1[i] ?? layout.column_display_names?.[key] ?? '').trim();
    const top = String(h0[i] ?? '').trim();
    if (sub && sub !== top) {
      out.push(colName);
      continue;
    }
    if (layout.column_display_names?.[key]) {
      out.push(colName);
    }
  }

  return [...new Set(out)];
}

/** 主表列 key（layout.main_fields / rowspan_columns，或「非子表列」） */
export function resolveMainColumnLabels(
  layout: FileImportPreviewLayout | null | undefined,
  previewColumns: string[],
): string[] {
  if (!layout || previewColumns.length === 0) return [...previewColumns];

  const mainRaw = layout.main_fields?.length ? layout.main_fields : (layout.rowspan_columns ?? []);
  const colSet = new Set(previewColumns);
  const main = mainRaw.filter((c) => colSet.has(c));
  if (main.length > 0) return main;

  const subSet = new Set(resolveSubtableColumnLabels(layout, previewColumns));
  return previewColumns.filter((c) => !subSet.has(c));
}

/** 字段项上的 table_type（与检查器左侧分组一致） */
export type PreviewFieldTableTypeHint = {
  field_code: string;
  table_type?: 'main' | 'sub';
};

/**
 * 按勾选字段拆分主表 / 子表列。
 * 优先使用 fieldItems 上的 table_type；无标注时回退 layout 推断。
 */
export function splitSelectedMainAndSubFields(
  selectedFieldCodes: string[],
  layout: FileImportPreviewLayout | null | undefined,
  previewColumns: string[],
  fieldItems?: PreviewFieldTableTypeHint[],
): { mainFields: string[]; subFields: string[] } {
  const typeByCode = new Map<string, 'main' | 'sub'>();
  if (fieldItems?.length) {
    for (const f of fieldItems) {
      const code = String(f.field_code ?? '').trim();
      if (!code || !f.table_type) continue;
      typeByCode.set(code, f.table_type);
    }
  }

  const subKeySet = new Set(resolveSubtableColumnLabels(layout, previewColumns));
  const mainFields: string[] = [];
  const subFields: string[] = [];

  for (const code of selectedFieldCodes) {
    const fromType = typeByCode.get(code);
    if (fromType === 'sub' || (!fromType && subKeySet.has(code))) {
      subFields.push(code);
    } else {
      mainFields.push(code);
    }
  }
  return { mainFields, subFields };
}

/** 是否应对当前勾选展示子表展开行（仅当已选字段中含子表列时为 true） */
export function shouldExpandSubTableForSelection(
  selectedFieldCodes: string[],
  layout: FileImportPreviewLayout | null | undefined,
  previewColumns: string[],
  fieldItems?: PreviewFieldTableTypeHint[],
): boolean {
  const { subFields } = splitSelectedMainAndSubFields(
    selectedFieldCodes,
    layout,
    previewColumns,
    fieldItems,
  );
  return subFields.length > 0;
}

/** 已勾选字段中是否包含任意子表列 → 子表展开模式；否则主表模式 */
export function shouldUseSubtableRowJoin(
  layout: FileImportPreviewLayout | null | undefined,
  selectedColumns: string[],
  previewColumns: string[],
): boolean {
  const subLabels = resolveSubtableColumnLabels(layout, previewColumns);
  if (subLabels.length === 0) return false;
  const selected = new Set(selectedColumns);
  return subLabels.some((c) => selected.has(c));
}

/**
 * layout 是否包含主子表结构。
 * 扁平行表（无 sub_fields、无双层表头子列）返回 false，预览不做主表折叠。
 */
export function layoutHasSubtableStructure(
  layout: FileImportPreviewLayout | null | undefined,
  previewColumns: string[],
): boolean {
  if (!layout) return false;
  if ((layout.sub_fields?.length ?? 0) > 0) return true;
  if (
    layout.header_rows.length >= 2 &&
    resolveSubtableColumnLabels(layout, previewColumns).length > 0
  ) {
    return true;
  }
  return false;
}

/** 按主表 rowspan 列合并为每组首行（与输入预览 rowspan 语义一致） */
export function collapseRowsToMainTable(
  rows: Array<Record<string, unknown>>,
  columns: string[],
  layout: FileImportPreviewLayout | null | undefined,
): Array<Record<string, unknown>> {
  if (rows.length <= 1) return rows.map((r) => ({ ...r }));

  // 优先按 data_id / id 等主键去重（主表一行一条）
  for (const idKey of MAIN_ROW_DEDUPE_KEYS) {
    if (!columns.includes(idKey)) continue;
    const out: Array<Record<string, unknown>> = [];
    const seen = new Set<string>();
    for (const row of rows) {
      const id = String(row[idKey] ?? '').trim();
      if (id !== '') {
        if (seen.has(id)) continue;
        seen.add(id);
      }
      out.push({ ...row });
    }
    if (out.length < rows.length) return out;
  }

  let groupCols = (layout?.main_fields ?? layout?.rowspan_columns ?? []).filter((c) =>
    columns.includes(c),
  );
  if (groupCols.length === 0) {
    groupCols = inferFallbackRowspanColumns(rows, columns);
  }
  if (groupCols.length === 0) return rows.map((r) => ({ ...r }));

  const out: Array<Record<string, unknown>> = [];
  const seen = new Set<string>();
  for (const row of rows) {
    const key = rowGroupKey(row, groupCols);
    if (seen.has(key)) continue;
    seen.add(key);
    out.push({ ...row });
  }
  return out;
}

/**
 * 输入源节点「数据预览」专用：
 * - 未勾选任何子表字段：主表行（必要时按主表分组折叠，如 2 条）
 * - 勾选任意子表字段：展开明细行（如 12 条）
 * - 扁平行表无 sub_fields：不折叠，保持 N 行
 * - 仅当左侧已勾选子表字段时：子表展开 + 主表 fill-down
 * - 未勾选子表字段：使用展开前原始样例，不 fill-down，按主表折叠（若有主子表结构）
 */
export function buildInputSourcePreviewDisplay(
  entry: JoinSourcePreviewEntry,
  selectedFieldCodes: string[] | null | undefined,
  fieldItems?: PreviewFieldTableTypeHint[],
): { columns: string[]; rows: Array<Record<string, unknown>> } {
  const baseCols = entry.columns;
  if (baseCols.length === 0) return { columns: [], rows: [] };
  // null / undefined 是未配置，保持全选。显式 [] 是用户清空，不能回退到来源列。
  if (Array.isArray(selectedFieldCodes) && selectedFieldCodes.length === 0) {
    return { columns: [], rows: [] };
  }

  const layout = entry.preview_layout ?? null;
  const requested = Array.isArray(selectedFieldCodes)
    ? selectedFieldCodes.filter((c) => baseCols.includes(c))
    : [...baseCols];
  const selected = requested.length > 0 ? requested : [...baseCols];

  const { subFields: checkedSubFields } = splitSelectedMainAndSubFields(
    selected,
    layout,
    baseCols,
    fieldItems,
  );

  // 仅已选子表字段触发展开与主表补全；仅取消/勾选主表字段不改变行数
  const shouldExpandSubTable = checkedSubFields.length > 0;
  const hasSubtableStructure = layoutHasSubtableStructure(layout, baseCols);

  const rawRows = (entry.rows_before_expand?.length ? entry.rows_before_expand : entry.rows).map(
    (r) => ({ ...r }),
  );

  let sourceRows: Array<Record<string, unknown>>;
  let displayColumns = [...baseCols];

  if (shouldExpandSubTable && hasSubtableStructure) {
    const expanded = applyExcelSubtableExpand(baseCols, rawRows, layout);
    sourceRows = expanded.rows;
    displayColumns = expanded.columns;
  } else {
    sourceRows = rawRows;
    if (!shouldExpandSubTable && hasSubtableStructure) {
      sourceRows = collapseRowsToMainTable(sourceRows, selected, layout);
    }
  }

  const selectedInDisplay = selected.filter((c) => displayColumns.includes(c));

  let rows = sourceRows.map((row) => {
    const line: Record<string, unknown> = {};
    for (const c of selectedInDisplay) {
      line[c] = Object.hasOwn(row, c) ? row[c] : null;
    }
    return line;
  });

  rows = stripDuplicateHeaderRowsFromPreview(rows, layout, selectedInDisplay);

  return { columns: selectedInDisplay.length > 0 ? selectedInDisplay : [...selected], rows };
}

/** 输入节点下游 shape：列裁剪 + 去重表头行 + 主/子表行级策略 */
export function applyInputNodeShapeForDownstream(
  preview: JoinSourcePreviewEntry,
  selectedColumns: string[],
): { columns: string[]; rows: Array<Record<string, unknown>> } {
  const baseCols = preview.columns;
  const columns =
    selectedColumns.length > 0
      ? selectedColumns.filter((c) => preview.columns.includes(c))
      : [...preview.columns];

  let rows = preview.rows.map((row) => {
    const line: Record<string, unknown> = {};
    for (const c of columns) {
      line[c] = Object.hasOwn(row, c) ? row[c] : null;
    }
    return line;
  });

  rows = stripDuplicateHeaderRowsFromPreview(rows, preview.preview_layout, columns);

  const hasSubtableStructure = layoutHasSubtableStructure(preview.preview_layout, baseCols);
  // 仅真·主子表 Excel 在未勾选子表字段时折叠为主表行；扁平行表原样保留 N 行
  if (
    hasSubtableStructure &&
    !shouldUseSubtableRowJoin(preview.preview_layout, columns, baseCols)
  ) {
    rows = collapseRowsToMainTable(rows, columns, preview.preview_layout);
  }

  return { columns: [...columns], rows };
}
