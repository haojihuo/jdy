/**
 * 输入节点输出字段：按 select_field_codes 从数据源预览中裁剪列与行（供下游继承）。
 */

export type PreviewShape = { columns: string[]; rows: Array<Record<string, unknown>> };

export type InputFieldMeta = {
  field_code?: string;
  field_name?: string;
  fieldCode?: string;
  name?: string;
  code?: string;
};

/** 将节点 config 中已选 field_code 解析为预览列名（field_name） */
export function resolveInputVisibleColumnNames(
  config: Record<string, unknown> | undefined,
  allColumns: string[],
  fieldsMeta: InputFieldMeta[] | undefined,
): string[] {
  const raw = config?.select_field_codes ?? config?.selectFieldCodes;
  if (!Array.isArray(raw)) {
    return [...allColumns];
  }
  if (raw.length === 0) {
    return [];
  }
  const codeSet = new Set(raw.map((x) => String(x)));
  if (fieldsMeta && fieldsMeta.length > 0) {
    const nameSet = new Set<string>();
    for (const f of fieldsMeta) {
      const fc = String(f.field_code ?? f.fieldCode ?? f.code ?? '');
      const fn = String(f.field_name ?? f.name ?? '');
      if (codeSet.has(fc) && fn && allColumns.includes(fn)) {
        nameSet.add(fn);
      }
    }
    if (nameSet.size > 0) {
      return allColumns.filter((c) => nameSet.has(c));
    }
  }
  const direct = allColumns.filter((c) => codeSet.has(c));
  if (direct.length > 0) {
    return direct;
  }
  return [...allColumns];
}

export function filterPreviewShapeByColumns(
  shape: PreviewShape,
  visibleColumns: string[],
): PreviewShape {
  if (visibleColumns.length === 0) {
    return { columns: [], rows: [] };
  }
  const set = new Set(visibleColumns);
  const columns = shape.columns.filter((c) => set.has(c));
  const rows = shape.rows.map((row) => {
    const line: Record<string, unknown> = {};
    for (const c of columns) line[c] = row[c] ?? null;
    return line;
  });
  return { columns, rows };
}

export function applyInputNodeOutputVisibility(
  config: Record<string, unknown> | undefined,
  shape: PreviewShape,
  fieldsMeta: InputFieldMeta[] | undefined,
): PreviewShape {
  const visibleNames = resolveInputVisibleColumnNames(config, shape.columns, fieldsMeta);
  return filterPreviewShapeByColumns(shape, visibleNames);
}

/** 输入节点 select_field_codes 指纹，用于上游变化检测 */
export function inputSelectFieldCodesFingerprint(
  config: Record<string, unknown> | undefined,
): string {
  const raw = config?.select_field_codes ?? config?.selectFieldCodes;
  if (!Array.isArray(raw)) return '__all__';
  return raw.map(String).join(',');
}
