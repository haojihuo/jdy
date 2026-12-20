import type { FileImportPreviewLayout } from '../types/fileImportPreviewLayout';
import { resolveSubtableColumnLabels } from './previewSubtableJoin';

/** Excel 解析字段元信息 */
export type ExcelParsedField = {
  fieldKey: string;
  fieldName: string;
  tableType: 'main' | 'sub';
  type: 'string' | 'number' | 'date' | 'datetime' | 'boolean';
};

/** Excel 子表展开后的扁平结果 */
export type ExcelParsedResult = {
  fields: ExcelParsedField[];
  rows: Array<Record<string, unknown>>;
  mainFields: string[];
  subFields: string[];
};

/** 单元格是否为空（null / undefined / 空白字符串） */
export function isBlankCellValue(value: unknown): boolean {
  return value === null || value === undefined || String(value).trim() === '';
}

/**
 * 主表字段向下填充：空白单元格继承上一行同列非空值（合并单元格语义）。
 */
export function fillDownMainFields(
  rows: Array<Record<string, unknown>>,
  mainFields: string[],
): Array<Record<string, unknown>> {
  if (mainFields.length === 0) return rows.map((r) => ({ ...r }));

  const lastValues: Record<string, unknown> = {};

  return rows.map((row) => {
    const out = { ...row };
    for (const field of mainFields) {
      if (!isBlankCellValue(out[field])) {
        lastValues[field] = out[field];
      } else if (Object.hasOwn(lastValues, field)) {
        out[field] = lastValues[field] ?? null;
      }
    }
    return out;
  });
}

/**
 * 从 preview_layout 解析主表 / 子表字段列表。
 * 主表：rowspan_columns 或 main_fields；子表：sub_fields 或双层表头推断。
 */
export function resolveMainAndSubFields(
  columns: string[],
  layout: FileImportPreviewLayout | null | undefined,
): { mainFields: string[]; subFields: string[] } {
  const colSet = new Set(columns);

  const mainRaw = layout?.main_fields?.length
    ? layout.main_fields
    : (layout?.rowspan_columns ?? []);
  const mainFields = mainRaw.filter((c) => colSet.has(c));

  let subFields = (layout?.sub_fields ?? []).filter(
    (c) => colSet.has(c) && !mainFields.includes(c),
  );
  if (subFields.length === 0 && layout) {
    subFields = resolveSubtableColumnLabels(layout, columns).filter((c) => !mainFields.includes(c));
  }

  // 若仅有子表列、主表列未标注：子表列之前的连续列视为主表列
  if (mainFields.length === 0 && subFields.length > 0) {
    const subSet = new Set(subFields);
    for (const c of columns) {
      if (subSet.has(c)) break;
      mainFields.push(c);
    }
  }

  // 子表列 = 全部列减去主表列（兜底）
  if (subFields.length === 0 && mainFields.length > 0) {
    const mainSet = new Set(mainFields);
    subFields = columns.filter((c) => !mainSet.has(c));
  }

  return { mainFields, subFields };
}

/** 列顺序：主表字段在前，其余居中，子表字段在后 */
export function orderColumnsMainFirst(
  columns: string[],
  mainFields: string[],
  subFields: string[],
): string[] {
  const mainSet = new Set(mainFields);
  const subSet = new Set(subFields);
  const main = mainFields.filter((c) => columns.includes(c));
  const sub = subFields.filter((c) => columns.includes(c) && !mainSet.has(c));
  const middle = columns.filter((c) => !mainSet.has(c) && !subSet.has(c));
  return [...main, ...middle, ...sub];
}

/**
 * 过滤无效明细行：存在子表字段时，仅保留至少一个子表列有值的行。
 * 纯主表占位行（子表全空）在展开后丢弃。
 */
export function filterExpandedDetailRows(
  rows: Array<Record<string, unknown>>,
  subFields: string[],
): Array<Record<string, unknown>> {
  if (subFields.length === 0) return rows;
  return rows.filter((row) => subFields.some((f) => !isBlankCellValue(row[f])));
}

/** 构建字段元信息列表（供导入抽屉 / 检查器展示） */
export function buildExcelParsedFields(
  columns: string[],
  mainFields: string[],
  subFields: string[],
  layout: FileImportPreviewLayout | null | undefined,
): ExcelParsedField[] {
  const mainSet = new Set(mainFields);
  const subSet = new Set(subFields);

  return columns.map((fieldKey) => {
    const idx = layout?.column_keys?.indexOf(fieldKey) ?? -1;
    let display = layout?.column_display_names?.[fieldKey]?.trim() ?? '';
    if (!display && idx >= 0 && layout?.header_rows?.length) {
      const hRows = layout.header_rows;
      display =
        String(hRows[hRows.length - 1]?.[idx] ?? '').trim() || String(hRows[0]?.[idx] ?? '').trim();
    }
    if (!display) display = fieldKey;

    let tableType: 'main' | 'sub' = 'main';
    if (subSet.has(fieldKey)) tableType = 'sub';
    else if (mainSet.has(fieldKey)) tableType = 'main';

    return {
      fieldKey,
      fieldName: display,
      tableType,
      type: 'string',
    };
  });
}

/** 为扁平预览更新 layout：单层表头、标记已展开 */
export function buildFlatPreviewLayout(
  layout: FileImportPreviewLayout | null,
  orderedColumns: string[],
  mainFields: string[],
  subFields: string[],
): FileImportPreviewLayout | null {
  if (!layout) return null;

  const headerLabels = orderedColumns.map((key) => {
    const fromDisplay = layout.column_display_names?.[key];
    if (fromDisplay?.trim()) return fromDisplay.trim();
    const idx = layout.column_keys?.indexOf(key) ?? -1;
    if (idx >= 0) {
      const hRows = layout.header_rows ?? [];
      const sub = String(hRows[hRows.length - 1]?.[idx] ?? '').trim();
      const top = String(hRows[0]?.[idx] ?? '').trim();
      if (sub) return sub;
      if (top) return top;
    }
    return key;
  });

  const column_display_names: Record<string, string> = {};
  orderedColumns.forEach((key, i) => {
    const label = headerLabels[i];
    if (label) column_display_names[key] = label;
  });

  return {
    ...layout,
    header_rows: [headerLabels],
    header_merges: [],
    column_keys: [...orderedColumns],
    rowspan_columns: [...mainFields],
    main_fields: [...mainFields],
    sub_fields: [...subFields],
    column_display_names,
    expanded: true,
  };
}

/**
 * Excel 子表展开入口：主表 fill-down → 过滤空明细 → 列重排 → 更新 layout。
 * 无主子表结构时原样返回。
 */
export type ExcelSubtableExpandOutput = ExcelParsedResult & {
  columns: string[];
  layout: FileImportPreviewLayout | null;
};

export function applyExcelSubtableExpand(
  columns: string[],
  rows: Array<Record<string, unknown>>,
  layout: FileImportPreviewLayout | null | undefined,
): ExcelSubtableExpandOutput {
  const { mainFields, subFields } = resolveMainAndSubFields(columns, layout);

  const hasSubtableStructure = mainFields.length > 0 && subFields.length > 0;
  if (!hasSubtableStructure) {
    return {
      columns: [...columns],
      rows: rows.map((r) => ({ ...r })),
      fields: buildExcelParsedFields(columns, mainFields, subFields, layout),
      mainFields,
      subFields,
      layout: layout ?? null,
    };
  }

  let expandedRows = fillDownMainFields(rows, mainFields);
  expandedRows = filterExpandedDetailRows(expandedRows, subFields);
  const orderedColumns = orderColumnsMainFirst(columns, mainFields, subFields);

  expandedRows = expandedRows.map((row) => {
    const line: Record<string, unknown> = {};
    for (const c of orderedColumns) {
      line[c] = Object.hasOwn(row, c) ? row[c] : null;
    }
    return line;
  });

  const flatLayout = buildFlatPreviewLayout(layout ?? null, orderedColumns, mainFields, subFields);

  return {
    columns: orderedColumns,
    rows: expandedRows,
    fields: buildExcelParsedFields(orderedColumns, mainFields, subFields, flatLayout),
    mainFields,
    subFields,
    layout: flatLayout,
  };
}
