import type { CleanFormulaField } from '../types/cleanNode';
import type { FieldSchema } from '../types/fieldSchema';
import { type PreviewShape, displayColumnLabel } from './previewShape';

function slugifyCode(label: string): string {
  const s = label
    .trim()
    .toLowerCase()
    .replace(/[^a-z0-9_]+/g, '_')
    .replace(/^_+|_+$/g, '');
  return s || 'field';
}

/** 从样本值推断字段类型（用于类型标签展示、聚合分组等） */
export function inferFieldTypeFromPreviewRows(
  column: string,
  rows: Array<Record<string, unknown>>,
): string {
  const vals = rows
    .map((r) => r[column])
    .filter((v) => v !== null && v !== undefined && String(v).trim() !== '');
  if (vals.length === 0) return 'string';

  const sample = vals.slice(0, 80);
  let intLike = 0;
  let decLike = 0;
  let boolLike = 0;
  let dateOnly = 0;
  let dateTime = 0;

  for (const v of sample) {
    if (typeof v === 'boolean') {
      boolLike++;
      continue;
    }
    if (typeof v === 'number') {
      if (Number.isInteger(v)) intLike++;
      else decLike++;
      continue;
    }
    const s = String(v).trim();
    // 勿将业务编码「0」「1」误判为布尔；仅识别明确布尔字面量
    if (/^(true|false|yes|no)$/i.test(s)) boolLike++;
    else if (/^-?\d+$/.test(s)) intLike++;
    else if (/^-?\d+\.\d+$/.test(s)) decLike++;
    else {
      const ts = Date.parse(s);
      if (!Number.isNaN(ts)) {
        if (/^\d{4}-\d{2}-\d{2}$/.test(s) || /^\d{4}\/\d{2}\/\d{2}$/.test(s)) dateOnly++;
        else dateTime++;
      }
    }
  }

  const n = sample.length;
  if (boolLike >= n * 0.8) return 'boolean';
  if (intLike >= n * 0.8) return 'integer';
  if (intLike + decLike >= n * 0.8) return 'decimal';
  if (dateTime >= n * 0.4) return 'datetime';
  if (dateOnly >= n * 0.4) return 'date';

  return 'string';
}

/**
 * 将上游预览形状转为变量列表（列名 + 推断类型）。
 */
export function buildFieldSchemasFromPreview(shape: {
  columns: string[];
  rows: Array<Record<string, unknown>>;
  labels?: PreviewShape['labels'];
}): FieldSchema[] {
  const { columns, rows, labels } = shape;
  const sample = rows.slice(0, 100);
  return columns.map((name) => {
    const label = displayColumnLabel(name, labels);
    return {
      field_code: slugifyCode(name),
      name,
      ...(label !== name ? { label } : {}),
      type: inferFieldTypeFromPreviewRows(name, sample),
      source: 'upstream' as const,
      is_formula: false,
    };
  });
}

/**
 * 将本节点已添加的公式字段转为变量池项（排在 upstream 之后）。
 * @param excludeFromIndex 编辑模式下：仅包含该下标之前的公式，避免引用自身或尚未保存的后续公式
 */
export function buildFieldSchemasFromFormulaFields(
  formulaFields: CleanFormulaField[],
  excludeFromIndex?: number | null,
): FieldSchema[] {
  const current =
    excludeFromIndex != null && excludeFromIndex >= 0 ? formulaFields[excludeFromIndex] : undefined;
  const beforeOrder = current?.sort_order;
  const out: FieldSchema[] = [];
  const seen = new Set<string>();

  for (let i = 0; i < formulaFields.length; i++) {
    if (excludeFromIndex != null && i === excludeFromIndex) continue;
    const f = formulaFields[i]!;
    if (typeof beforeOrder === 'number') {
      const o = f.sort_order;
      if (typeof o === 'number' && o >= beforeOrder) continue;
    } else if (excludeFromIndex != null && i >= excludeFromIndex) {
      continue;
    }
    const name = String(f.name ?? '').trim();
    if (!name || seen.has(name)) continue;
    seen.add(name);
    out.push({
      field_code: slugifyCode(name),
      name,
      type:
        String(f.type ?? 'decimal')
          .toLowerCase()
          .trim() || 'decimal',
      source: 'formula',
      is_formula: true,
    });
  }
  return out;
}

/** 上游输出 + 本节点已添加公式字段（保持顺序：upstream → formulas） */
export function mergeUpstreamAndFormulaFieldSchemas(
  upstream: FieldSchema[],
  formulaFields: CleanFormulaField[],
  excludeFormulaFromIndex?: number | null,
): FieldSchema[] {
  const formulas = buildFieldSchemasFromFormulaFields(formulaFields, excludeFormulaFromIndex);
  const upstreamNames = new Set(upstream.map((f) => f.name));
  const dedupedFormulas = formulas.filter((f) => !upstreamNames.has(f.name));
  return [...upstream, ...dedupedFormulas];
}
