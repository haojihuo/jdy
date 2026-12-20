/**
 * 去重节点：按选定字段组合键保留首行，删除后续重复行（与后端预览语义对齐）。
 */

export interface DedupeField {
  fieldCode: string;
  fieldName: string;
  fieldType: string;
}

export interface DedupeConfig {
  fields: DedupeField[];
}

export function readDedupeConfig(raw: Record<string, unknown> | null | undefined): DedupeConfig {
  const src = raw?.dedupe_fields ?? raw?.dedupeFields;
  const fields: DedupeField[] = [];
  if (Array.isArray(src)) {
    for (const row of src) {
      if (typeof row === 'string') {
        const code = row.trim();
        if (code) fields.push({ fieldCode: code, fieldName: code, fieldType: 'string' });
        continue;
      }
      if (!row || typeof row !== 'object') continue;
      const o = row as Record<string, unknown>;
      const code = String(o.fieldCode ?? o.field_code ?? '').trim();
      if (!code) continue;
      fields.push({
        fieldCode: code,
        fieldName: String(o.fieldName ?? o.field_name ?? code).trim() || code,
        fieldType: String(o.fieldType ?? o.field_type ?? 'string').trim() || 'string',
      });
    }
  }
  return { fields };
}

function cellValue(row: Record<string, unknown>, fieldCode: string): unknown {
  if (Object.hasOwn(row, fieldCode)) return row[fieldCode];
  return undefined;
}

function compositeKey(row: Record<string, unknown>, fieldCodes: string[]): string {
  const parts: string[] = [];
  for (const fc of fieldCodes) {
    const v = cellValue(row, fc);
    parts.push(v === null || v === undefined ? '' : String(v));
  }
  return parts.join('\u001E');
}

/**
 * @param columns 上游列顺序
 * @param rows 上游行
 */
export function applyDedupePreview(
  columns: string[],
  rows: Array<Record<string, unknown>>,
  cfg: DedupeConfig,
): { columns: string[]; rows: Array<Record<string, unknown>> } {
  const cols = [...columns];
  const codes = cfg.fields.map((f) => f.fieldCode).filter(Boolean);
  if (codes.length === 0) {
    return { columns: cols, rows: rows.map((r) => ({ ...r })) };
  }
  const seen = new Set<string>();
  const out: Array<Record<string, unknown>> = [];
  for (const row of rows) {
    const key = compositeKey(row, codes);
    if (seen.has(key)) continue;
    seen.add(key);
    out.push(row);
  }
  return { columns: cols, rows: out };
}

export function collectDedupeValidationErrors(
  cfg: DedupeConfig | null | undefined,
  upstreamColumnLabels: string[],
): string[] {
  const c = cfg ?? { fields: [] };
  if (!c.fields.length) {
    return ['须至少选择一个去重字段'];
  }
  const colSet = new Set(upstreamColumnLabels);
  for (const f of c.fields) {
    const code = String(f.fieldCode ?? '').trim();
    if (!code) {
      return ['每条去重字段须从上游列中选择'];
    }
    if (!colSet.has(code)) {
      return [`去重字段「${f.fieldName || code}」须来自上游输出列`];
    }
  }
  return [];
}
