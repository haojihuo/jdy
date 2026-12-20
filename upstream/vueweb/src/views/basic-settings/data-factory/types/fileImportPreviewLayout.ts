/** 表头区域单元格合并（0-based 行列） */
export interface PreviewHeaderMerge {
  row: number;
  col: number;
  rowspan: number;
  colspan: number;
}

/** 文件导入数据源预览布局（仅展示层，不影响扁平行数据） */
export interface FileImportPreviewLayout {
  /** 1~2 行展示表头文本（与 columns 列序对齐前的原始表头行） */
  header_rows: string[][];
  /** 表头 merge 信息 */
  header_merges: PreviewHeaderMerge[];
  /** 数据区需纵向合并的列（field_name / column key） */
  rowspan_columns: string[];
  /** 列 key → 展示名（如 缴纳比例明细_2 → 参保项目） */
  column_display_names?: Record<string, string>;
  /** 与 sample_rows 对齐的最终列 key 顺序 */
  column_keys: string[];
  /** 主表字段（合并单元格 / fill-down 列） */
  main_fields?: string[];
  /** 子表明细字段 */
  sub_fields?: string[];
  /** 是否已在导入时完成子表展开与 fill-down */
  expanded?: boolean;
}

export function normalizePreviewLayout(raw: unknown): FileImportPreviewLayout | null {
  if (!raw || typeof raw !== 'object') return null;
  const o = raw as Record<string, unknown>;
  const headerRowsRaw = o.header_rows ?? o.headerRows;
  if (!Array.isArray(headerRowsRaw) || headerRowsRaw.length === 0) return null;

  const header_rows: string[][] = [];
  for (const row of headerRowsRaw) {
    if (!Array.isArray(row)) continue;
    header_rows.push(row.map((c) => String(c ?? '').trim()));
  }
  if (header_rows.length === 0) return null;

  const columnKeysRaw = o.column_keys ?? o.columnKeys;
  const column_keys: string[] = Array.isArray(columnKeysRaw)
    ? columnKeysRaw.map((c) => String(c ?? '').trim()).filter(Boolean)
    : [];

  const header_merges: PreviewHeaderMerge[] = [];
  const mergesRaw = o.header_merges ?? o.headerMerges;
  if (Array.isArray(mergesRaw)) {
    for (const m of mergesRaw) {
      if (!m || typeof m !== 'object') continue;
      const mm = m as Record<string, unknown>;
      header_merges.push({
        row: Number(mm.row ?? 0),
        col: Number(mm.col ?? 0),
        rowspan: Math.max(1, Number(mm.rowspan ?? 1)),
        colspan: Math.max(1, Number(mm.colspan ?? 1)),
      });
    }
  }

  const rowspanRaw = o.rowspan_columns ?? o.rowspanColumns;
  const rowspan_columns: string[] = Array.isArray(rowspanRaw)
    ? rowspanRaw.map((c) => String(c ?? '').trim()).filter(Boolean)
    : [];

  let column_display_names: Record<string, string> | undefined;
  const displayRaw = o.column_display_names ?? o.columnDisplayNames;
  if (displayRaw && typeof displayRaw === 'object' && !Array.isArray(displayRaw)) {
    column_display_names = {};
    for (const [k, v] of Object.entries(displayRaw as Record<string, unknown>)) {
      const key = String(k).trim();
      const label = String(v ?? '').trim();
      if (key && label) column_display_names[key] = label;
    }
    if (Object.keys(column_display_names).length === 0) column_display_names = undefined;
  }

  const mainFieldsRaw = o.main_fields ?? o.mainFields;
  const main_fields: string[] = Array.isArray(mainFieldsRaw)
    ? mainFieldsRaw.map((c) => String(c ?? '').trim()).filter(Boolean)
    : [];

  const subFieldsRaw = o.sub_fields ?? o.subFields;
  const sub_fields: string[] = Array.isArray(subFieldsRaw)
    ? subFieldsRaw.map((c) => String(c ?? '').trim()).filter(Boolean)
    : [];

  const expanded = o.expanded === true || o.expanded === 1;

  return {
    header_rows,
    header_merges,
    rowspan_columns,
    column_display_names,
    column_keys,
    main_fields: main_fields.length ? main_fields : undefined,
    sub_fields: sub_fields.length ? sub_fields : undefined,
    expanded: expanded || undefined,
  };
}
