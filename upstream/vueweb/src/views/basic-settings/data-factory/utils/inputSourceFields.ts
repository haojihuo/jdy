import type { FileImportPreviewLayout } from '../types/fileImportPreviewLayout';
import { columnsMetadataLooksLikeRowData } from './fileImportParse';
import { layoutHasSubtableStructure, resolveSubtableColumnLabels } from './previewSubtableJoin';

export type InspectorFieldsBuildOptions = {
  /** 与 df_data_sources.source_type 一致；mysql 扁平原表优先 /fields 元数据 */
  sourceType?: string | null;
};

/** 输入节点检查器字段项（与 /data-sources/{code}/fields 对齐） */
export type InputSourceFieldItem = {
  field_code: string;
  field_name: string;
  field_type: string;
  original_name: string;
  is_nullable: number;
  /** 主表 / 子表（Excel 子表展开后） */
  table_type?: 'main' | 'sub';
};

/** 左侧列表与右侧表头共用的列模型：rowKey = 样例行对象键，label = 展示表头名 */
export type InspectorColumnModel = {
  rowKey: string;
  label: string;
};

export function normalizeApiFieldRow(raw: unknown): InputSourceFieldItem | null {
  if (!raw || typeof raw !== 'object') return null;
  const o = raw as Record<string, unknown>;
  const field_code = String(o.field_code ?? o.fieldCode ?? '').trim();
  const field_name = String(o.field_name ?? o.fieldName ?? '').trim();
  if (!field_code && !field_name) return null;
  const tableType = String(o.table_type ?? o.tableType ?? '').trim();
  return {
    field_code: field_code || field_name,
    field_name: field_name || field_code,
    field_type: String(o.field_type ?? o.fieldType ?? 'string'),
    original_name: String(o.original_name ?? o.originalName ?? (field_name || field_code)),
    is_nullable: Number(o.is_nullable ?? o.isNullable ?? 1),
    ...(tableType === 'main' || tableType === 'sub' ? { table_type: tableType } : {}),
  };
}

/** mysql 外部库表且无主子表 layout：展示名以 df_data_source_fields 为准，不用样例行推断 */
export function isMysqlFlatTableSource(
  sourceType: string | null | undefined,
  layout: FileImportPreviewLayout | null | undefined,
  previewColumns: string[],
): boolean {
  if (String(sourceType ?? '').toLowerCase() !== 'mysql') {
    return false;
  }
  return !layoutHasSubtableStructure(layout, previewColumns);
}

/** 列名是否像样例数据（误写入 field_name / columns 时） */
export function columnNameLooksLikeSampleData(name: string): boolean {
  const s = String(name ?? '').trim();
  if (!s) return false;
  if (/^[0-9a-f]{16,}$/i.test(s)) return true;
  if (/^\d+(\.\d+)?$/.test(s)) return true;
  if (/\d{4}年\d{1,2}月\d{1,2}日/.test(s)) return true;
  return false;
}

/**
 * 单列展示名：优先 column_display_names，其次 header_rows。
 * @param columnKey 列 key（preview 列名或 layout.column_keys 项）
 */
export function resolveLabelForPreviewColumn(
  columnKey: string,
  layout: FileImportPreviewLayout | null | undefined,
  columnIndex: number,
): string {
  const key = String(columnKey ?? '').trim();
  if (!key) return '';

  const display = layout?.column_display_names?.[key];
  if (display && display.trim() && !columnNameLooksLikeSampleData(display)) {
    return display.trim();
  }

  const keys = layout?.column_keys ?? [];
  const idx = keys.includes(key) ? keys.indexOf(key) : columnIndex;
  const hRows = layout?.header_rows ?? [];
  if (hRows.length > 0) {
    const sub = String(hRows[hRows.length - 1]?.[idx] ?? '').trim();
    const top = String(hRows[0]?.[idx] ?? '').trim();
    if (sub && !columnNameLooksLikeSampleData(sub)) return sub;
    if (top && !columnNameLooksLikeSampleData(top)) return top;
  }

  return columnNameLooksLikeSampleData(key) ? '' : key;
}

/** 按 preview 列下标解析展示名（兼容 preview 列 key 与 layout.column_keys 不一致） */
export function resolveLabelForPreviewColumnAtIndex(
  previewColumnKey: string,
  layout: FileImportPreviewLayout | null | undefined,
  columnIndex: number,
): string {
  const layoutKey = layout?.column_keys?.[columnIndex];
  const candidates = [layoutKey, previewColumnKey].filter(
    (k): k is string => Boolean(k) && String(k).trim() !== '',
  );
  const seen = new Set<string>();
  for (const key of candidates) {
    if (seen.has(key)) continue;
    seen.add(key);
    const label = resolveLabelForPreviewColumn(key, layout, columnIndex);
    if (label && !columnNameLooksLikeSampleData(label)) return label;
  }
  const fallback = String(previewColumnKey ?? '').trim();
  return columnNameLooksLikeSampleData(fallback) ? fallback : fallback || layoutKey || '';
}

/** 解析字段所属表类型（主表 / 子表） */
export function resolveFieldTableType(
  fieldKey: string,
  layout: FileImportPreviewLayout | null | undefined,
  previewColumns: string[] = [],
): 'main' | 'sub' | undefined {
  const key = String(fieldKey ?? '').trim();
  if (!key || !layout) return undefined;
  if (layout.main_fields?.includes(key)) return 'main';
  if (layout.sub_fields?.includes(key)) return 'sub';
  if (layout.rowspan_columns?.includes(key)) return 'main';
  const subLabels = resolveSubtableColumnLabels(layout, previewColumns);
  if (subLabels.includes(key)) return 'sub';
  return undefined;
}

/**
 * 构建检查器统一列模型：rowKey 与 preview 样例行键一致，label 与右侧表头一致。
 */
export function buildInspectorColumnModel(
  previewColumns: string[],
  previewRows: Array<Record<string, unknown>>,
  layout: FileImportPreviewLayout | null | undefined,
  options?: InspectorFieldsBuildOptions,
): InspectorColumnModel[] {
  if (previewColumns.length === 0) return [];

  const labels = resolveInspectorColumnLabels(previewColumns, previewRows, layout, options);

  return previewColumns.map((rowKey, i) => {
    const key = String(rowKey ?? '').trim();
    const fromLabels = String(labels[i] ?? '').trim();
    const label =
      fromLabels && !columnNameLooksLikeSampleData(fromLabels)
        ? fromLabels
        : resolveLabelForPreviewColumnAtIndex(key, layout, i) || key;
    return { rowKey: key, label };
  });
}

/** 从 preview_layout 解析与数据列对齐的展示列名 */
export function columnLabelsFromLayout(
  layout: FileImportPreviewLayout | null | undefined,
  previewColumns: string[] = [],
): string[] {
  if (!layout?.header_rows?.length) return [];

  const keys = layout.column_keys?.length ? layout.column_keys : previewColumns;
  if (keys.length > 0) {
    return keys.map((key, i) => resolveLabelForPreviewColumn(key, layout, i));
  }

  const subHeader = layout.header_rows[layout.header_rows.length - 1] ?? [];
  return subHeader.map((x) => String(x ?? '').trim()).filter((x) => x || x === '0');
}

/** 样例行是否像「表头误入数据区」（值与列 key 相同） */
function isProbableHeaderLabelRow(row: Record<string, unknown>, columns: string[]): boolean {
  let diff = 0;
  let labelLike = 0;
  let checked = 0;
  for (const col of columns) {
    const v = String(row[col] ?? '').trim();
    if (!v) continue;
    checked++;
    if (v !== col) diff++;
    const likeLabel =
      /[\u4E00-\u9FA5a-zA-Z_]/.test(v) &&
      v.length <= 64 &&
      !/^[0-9a-f]{20,}$/i.test(v) &&
      !/^\d+(\.\d+)?$/.test(v);
    if (likeLabel && v !== col) labelLike++;
  }
  return checked >= 2 && diff >= Math.max(2, Math.ceil(checked * 0.5)) && labelLike >= 2;
}

/**
 * 无 preview_layout 的旧普通表：元数据列名误为首行样例值时，从样例前几行找回真实表头文案。
 */
export function inferHeaderLabelsWithoutLayout(
  previewColumns: string[],
  previewRows: Array<Record<string, unknown>>,
): string[] | null {
  if (!previewColumns.length || !previewRows.length) return null;

  const first = previewRows[0];
  if (!first || !columnsMetadataLooksLikeRowData(previewColumns, first)) {
    return null;
  }

  for (let i = 0; i < Math.min(3, previewRows.length); i++) {
    const row = previewRows[i];
    if (!row || !isProbableHeaderLabelRow(row, previewColumns)) continue;
    return previewColumns.map((col) => {
      const v = String(row[col] ?? '').trim();
      return v && v !== col ? v : col;
    });
  }

  return null;
}

/**
 * 检查器左侧列表与右侧表头共用的展示列名（与 previewColumns 下标对齐）。
 */
export function resolveInspectorColumnLabels(
  previewColumns: string[],
  previewRows: Array<Record<string, unknown>>,
  layout: FileImportPreviewLayout | null | undefined,
  options?: InspectorFieldsBuildOptions,
): string[] {
  if (previewColumns.length === 0) return [];

  if (isMysqlFlatTableSource(options?.sourceType, layout, previewColumns)) {
    return previewColumns.map((c) => String(c ?? '').trim()).filter(Boolean);
  }

  const columnsLookDirty =
    previewColumns.some(columnNameLooksLikeSampleData) ||
    (previewRows[0] != null && columnsMetadataLooksLikeRowData(previewColumns, previewRows[0]));

  if (layout) {
    const labels = previewColumns.map((col, i) =>
      resolveLabelForPreviewColumnAtIndex(col, layout, i),
    );
    const credible = labels.filter((l) => l && !columnNameLooksLikeSampleData(l));
    if (
      !columnsLookDirty ||
      credible.length >= Math.max(2, Math.ceil(previewColumns.length * 0.3))
    ) {
      return labels;
    }
  }

  const fromLayout = columnLabelsFromLayout(layout, previewColumns);
  if (fromLayout.length > 0 && fromLayout.some((x) => x && !columnNameLooksLikeSampleData(x))) {
    if (fromLayout.length === previewColumns.length) return fromLayout;
  }

  const inferred = inferHeaderLabelsWithoutLayout(previewColumns, previewRows);
  if (inferred?.length) return inferred;

  const first = previewRows[0];
  if (first && columnsMetadataLooksLikeRowData(previewColumns, first)) {
    const h0 = layout?.header_rows?.[0] ?? [];
    const alt = h0.map((x) => String(x ?? '').trim()).filter(Boolean);
    if (alt.length >= previewColumns.length && alt.some((x) => !columnNameLooksLikeSampleData(x))) {
      return alt.slice(0, previewColumns.length);
    }
  }

  return previewColumns.map((c) => String(c ?? '').trim()).filter(Boolean);
}

function attachMetaToColumnModel(
  model: InspectorColumnModel[],
  apiFields: InputSourceFieldItem[],
  layout?: FileImportPreviewLayout | null,
  previewColumns: string[] = [],
  options?: InspectorFieldsBuildOptions,
): InputSourceFieldItem[] {
  const preferRegisteredNames = isMysqlFlatTableSource(options?.sourceType, layout, previewColumns);
  const byCode = new Map(apiFields.map((f) => [f.field_code, f]));
  const byName = new Map(apiFields.map((f) => [f.field_name, f]));

  return model.map(({ rowKey, label }, idx) => {
    const meta =
      byCode.get(rowKey) ??
      byName.get(label) ??
      byName.get(rowKey) ??
      apiFields[idx] ??
      apiFields.find((f) => f.field_code === rowKey || f.field_name === label);

    const table_type =
      resolveFieldTableType(rowKey, layout, previewColumns) ??
      (meta?.table_type as 'main' | 'sub' | undefined);

    const displayName = preferRegisteredNames && meta?.field_name ? meta.field_name : label;

    return {
      field_code: rowKey,
      field_name: displayName,
      field_type: meta?.field_type ?? 'string',
      original_name: meta?.original_name ?? meta?.field_code ?? displayName,
      is_nullable: meta?.is_nullable ?? 1,
      ...(table_type ? { table_type } : {}),
    };
  });
}

/**
 * 合并 fields 元数据与 preview；field_code = 样例行键，field_name = 统一解析的表头名。
 */
export function buildInputFieldsForInspector(
  apiFields: unknown[],
  previewColumns: string[],
  previewRows: Array<Record<string, unknown>>,
  layout?: FileImportPreviewLayout | null,
  options?: InspectorFieldsBuildOptions,
): InputSourceFieldItem[] {
  const parsed = apiFields
    .map(normalizeApiFieldRow)
    .filter((x): x is InputSourceFieldItem => x !== null);

  const model = buildInspectorColumnModel(previewColumns, previewRows, layout, options);
  if (model.length === 0) return parsed;

  return attachMetaToColumnModel(model, parsed, layout, previewColumns, options);
}

/** 根据当前 preview 刷新检查器字段列表（与右侧表头同源） */
export function buildInspectorFieldListFromPreviewColumns(
  previewColumns: string[],
  previewRows: Array<Record<string, unknown>>,
  metaFields: InputSourceFieldItem[],
  layout?: FileImportPreviewLayout | null,
  options?: InspectorFieldsBuildOptions,
): InputSourceFieldItem[] {
  const model = buildInspectorColumnModel(previewColumns, previewRows, layout, options);
  if (model.length === 0) {
    return previewColumns.length > 0
      ? previewColumns.map((col) => ({
          field_code: col,
          field_name: col,
          field_type: 'string',
          original_name: col,
          is_nullable: 1,
        }))
      : metaFields;
  }

  return attachMetaToColumnModel(model, metaFields, layout, previewColumns, options);
}

/** 按 rowKey 取展示名（供预览表 column-labels） */
export function labelsForPreviewRowKeys(
  rowKeys: string[],
  model: InspectorColumnModel[],
): string[] {
  const byKey = new Map(model.map((m) => [m.rowKey, m.label]));
  return rowKeys.map((k) => byKey.get(k) ?? k);
}
