import { normalizeCleanConfig } from './cleanNodePreview';
import { inferFieldTypeFromPreviewRows } from './cleanUpstreamFieldSchema';

export function isColumnSettingNodeType(type: string | undefined): boolean {
  return type === 'filter' || type === 'field';
}

/** 列设置节点：按输出列名匹配 selected_fields.type（方案 A） */
export function resolveCleanSelectedFieldType(
  columnName: string,
  config: Record<string, unknown>,
): string | null {
  const norm = normalizeCleanConfig(config);
  const hit = norm.selected_fields.find(
    (f) => f.enabled && (f.name === columnName || f.field_code === columnName),
  );
  if (hit?.type) {
    const t = String(hit.type).toLowerCase().trim();
    if (t) return t;
  }
  const ff = norm.formula_fields.find((f) => String(f.name ?? '').trim() === columnName);
  if (ff?.type) {
    const t = String(ff.type).toLowerCase().trim();
    if (t) return t;
  }
  return null;
}

/**
 * 聚合左侧字段列表的 fieldType：优先列设置 config，其次样本推断（方案 B）。
 */
export function resolveAggregateFieldType(
  parentType: string | undefined,
  parentConfig: Record<string, unknown> | undefined,
  columnName: string,
  rows: Array<Record<string, unknown>>,
): string {
  if (isColumnSettingNodeType(parentType) && parentConfig) {
    const fromConfig = resolveCleanSelectedFieldType(columnName, parentConfig);
    if (fromConfig) return fromConfig;
  }
  return inferFieldTypeFromPreviewRows(columnName, rows);
}
