import type {
  AggregateFunc,
  AggregateGroupField,
  AggregateMetricField,
} from '../types/flowAggregate';
import { AGGREGATE_FUNCS } from '../types/flowAggregate';
import {
  formatGroupFieldValue,
  isDateTimeFieldType,
  normalizeDateTimeGroupMode,
} from './aggregateDateGroupMode';

function cell(row: Record<string, unknown>, fieldName: string, fieldCode: string): unknown {
  const keys = [fieldName, fieldCode].map((k) => String(k ?? '').trim()).filter(Boolean);
  for (const k of keys) {
    if (Object.hasOwn(row, k)) return row[k];
  }
  for (const rk of Object.keys(row)) {
    if (String(rk).trim() === String(fieldName).trim()) return row[rk];
  }
  return null;
}

function groupBucketPart(row: Record<string, unknown>, g: AggregateGroupField): unknown {
  const raw = cell(row, g.fieldName, g.fieldCode);
  const mode = normalizeDateTimeGroupMode(g.selectedGroupMode, g.fieldType);
  if (mode && isDateTimeFieldType(g.fieldType)) {
    return formatGroupFieldValue(raw, mode) ?? raw;
  }
  return raw;
}

function bucketKey(row: Record<string, unknown>, groups: AggregateGroupField[]): string {
  return groups.map((g) => JSON.stringify(groupBucketPart(row, g))).join('\x1E');
}

function aggCount(rows: Record<string, unknown>[], m: AggregateMetricField): number {
  let n = 0;
  for (const r of rows) {
    if (cell(r, m.fieldName, m.fieldCode) !== null) n++;
  }
  return n;
}

function aggCountDistinct(rows: Record<string, unknown>[], m: AggregateMetricField): number {
  const s = new Set<string>();
  for (const r of rows) {
    const v = cell(r, m.fieldName, m.fieldCode);
    if (v === null || v === undefined) continue;
    s.add(String(v));
  }
  return s.size;
}

function aggSum(rows: Record<string, unknown>[], m: AggregateMetricField): number {
  let t = 0;
  for (const r of rows) {
    const v = cell(r, m.fieldName, m.fieldCode);
    if (typeof v === 'number' && !Number.isNaN(v)) t += v;
    else if (typeof v === 'string' && v.trim() !== '' && !Number.isNaN(Number(v))) t += Number(v);
  }
  return t;
}

function aggAvg(rows: Record<string, unknown>[], m: AggregateMetricField): number | null {
  const nums: number[] = [];
  for (const r of rows) {
    const v = cell(r, m.fieldName, m.fieldCode);
    if (typeof v === 'number' && !Number.isNaN(v)) nums.push(v);
    else if (typeof v === 'string' && v.trim() !== '' && !Number.isNaN(Number(v)))
      nums.push(Number(v));
  }
  if (!nums.length) return null;
  return nums.reduce((a, b) => a + b, 0) / nums.length;
}

function aggNumericValues(rows: Record<string, unknown>[], m: AggregateMetricField): number[] {
  const nums: number[] = [];
  for (const r of rows) {
    const v = cell(r, m.fieldName, m.fieldCode);
    if (typeof v === 'number' && !Number.isNaN(v)) nums.push(v);
    else if (typeof v === 'string' && v.trim() !== '' && !Number.isNaN(Number(v)))
      nums.push(Number(v));
  }
  return nums;
}

function aggVarSamp(rows: Record<string, unknown>[], m: AggregateMetricField): number | null {
  const xs = aggNumericValues(rows, m);
  const n = xs.length;
  if (n < 2) return null;
  const mean = xs.reduce((a, b) => a + b, 0) / n;
  let s = 0;
  for (const x of xs) {
    const d = x - mean;
    s += d * d;
  }
  return s / (n - 1);
}

function aggStddevSamp(rows: Record<string, unknown>[], m: AggregateMetricField): number | null {
  const v = aggVarSamp(rows, m);
  return v === null ? null : Math.sqrt(v);
}

function aggMedian(rows: Record<string, unknown>[], m: AggregateMetricField): number | null {
  const xs = aggNumericValues(rows, m).sort((a, b) => a - b);
  const n = xs.length;
  if (n === 0) return null;
  if (n % 2 === 1) return xs[Math.floor(n / 2)];
  return (xs[n / 2 - 1] + xs[n / 2]) / 2;
}

function cmp(a: unknown, b: unknown): number {
  if (typeof a === 'number' && typeof b === 'number') return a - b;
  return String(a ?? '').localeCompare(String(b ?? ''));
}

function aggMax(rows: Record<string, unknown>[], m: AggregateMetricField): unknown {
  let best: unknown = null;
  for (const r of rows) {
    const v = cell(r, m.fieldName, m.fieldCode);
    if (v === null || v === undefined) continue;
    if (best === null || cmp(v, best) > 0) best = v;
  }
  return best;
}

function aggMin(rows: Record<string, unknown>[], m: AggregateMetricField): unknown {
  let best: unknown = null;
  for (const r of rows) {
    const v = cell(r, m.fieldName, m.fieldCode);
    if (v === null || v === undefined) continue;
    if (best === null || cmp(v, best) < 0) best = v;
  }
  return best;
}

function reduceMetric(rows: Record<string, unknown>[], m: AggregateMetricField): unknown {
  const fn = m.aggregateFunc as AggregateFunc;
  switch (fn) {
    case 'sum':
      return aggSum(rows, m);
    case 'avg':
      return aggAvg(rows, m);
    case 'max':
      return aggMax(rows, m);
    case 'min':
      return aggMin(rows, m);
    case 'count_distinct':
      return aggCountDistinct(rows, m);
    case 'var_samp':
      return aggVarSamp(rows, m);
    case 'stddev_samp':
      return aggStddevSamp(rows, m);
    case 'median':
      return aggMedian(rows, m);
    default:
      return aggCount(rows, m);
  }
}

function normalizeGroups(raw: unknown): AggregateGroupField[] {
  if (!Array.isArray(raw)) return [];
  const out: AggregateGroupField[] = [];
  raw.forEach((row, i) => {
    if (!row || typeof row !== 'object') return;
    const o = row as Record<string, unknown>;
    const fieldCode = String(o.fieldCode ?? o.field_code ?? '').trim();
    const fieldName = String(o.fieldName ?? o.field_name ?? '').trim();
    if (!fieldCode && !fieldName) return;
    const originNodeId =
      typeof o.originNodeId === 'string' && o.originNodeId.trim() !== ''
        ? o.originNodeId.trim()
        : undefined;
    const originFieldCode =
      typeof o.originFieldCode === 'string' && o.originFieldCode.trim() !== ''
        ? o.originFieldCode.trim()
        : undefined;
    const fieldType = String(o.fieldType ?? o.field_type ?? 'string');
    const selectedGroupMode = normalizeDateTimeGroupMode(
      o.selectedGroupMode ?? o.group_mode ?? o.groupMode,
      fieldType,
    );
    out.push({
      fieldCode: fieldCode || fieldName,
      fieldName: fieldName || fieldCode,
      fieldType,
      sortOrder: typeof o.sortOrder === 'number' ? o.sortOrder : Number(o.sort_order ?? i),
      ...(originNodeId ? { originNodeId } : {}),
      ...(originFieldCode ? { originFieldCode } : {}),
      ...(selectedGroupMode ? { selectedGroupMode } : {}),
    });
  });
  return out.sort((a, b) => a.sortOrder - b.sortOrder);
}

function normalizeMetrics(raw: unknown): AggregateMetricField[] {
  if (!Array.isArray(raw)) return [];
  const out: AggregateMetricField[] = [];
  raw.forEach((row, i) => {
    if (!row || typeof row !== 'object') return;
    const o = row as Record<string, unknown>;
    const fieldCode = String(o.fieldCode ?? o.field_code ?? '').trim();
    const fieldName = String(o.fieldName ?? o.field_name ?? '').trim();
    if (!fieldCode && !fieldName) return;
    const rawFn = String(o.aggregateFunc ?? o.aggregate_func ?? 'count').trim();
    const aggregateFunc: AggregateFunc = (AGGREGATE_FUNCS as readonly string[]).includes(rawFn)
      ? (rawFn as AggregateFunc)
      : 'count';
    const aliasCode = String(o.aliasCode ?? o.alias_code ?? `m_${i}`).trim();
    const aliasName = String(o.aliasName ?? o.alias_name ?? aliasCode).trim();
    const originNodeId =
      typeof o.originNodeId === 'string' && o.originNodeId.trim() !== ''
        ? o.originNodeId.trim()
        : undefined;
    const originFieldCode =
      typeof o.originFieldCode === 'string' && o.originFieldCode.trim() !== ''
        ? o.originFieldCode.trim()
        : undefined;
    out.push({
      fieldCode: fieldCode || fieldName,
      fieldName: fieldName || fieldCode,
      fieldType: String(o.fieldType ?? o.field_type ?? 'string'),
      aggregateFunc,
      aliasCode: aliasCode || `m_${i}`,
      aliasName: aliasName || aliasCode,
      sortOrder: typeof o.sortOrder === 'number' ? o.sortOrder : Number(o.sort_order ?? i),
      ...(originNodeId ? { originNodeId } : {}),
      ...(originFieldCode ? { originFieldCode } : {}),
    });
  });
  return out.sort((a, b) => a.sortOrder - b.sortOrder);
}

/**
 * 与后端 {@see AggregateResultBuilder} 对齐的浏览器端聚合预览。
 */
export function buildAggregatePreview(
  upstream: { columns: string[]; rows: Array<Record<string, unknown>> },
  cfg: Record<string, unknown>,
): { columns: string[]; rows: Array<Record<string, unknown>> } {
  const groups = normalizeGroups(cfg.groupFields ?? cfg.group_fields);
  const metrics = normalizeMetrics(cfg.metrics ?? cfg.aggregate_fields);
  if (groups.length === 0 && metrics.length === 0) {
    return { columns: [], rows: [] };
  }

  const buckets = new Map<string, Record<string, unknown>[]>();
  for (const row of upstream.rows) {
    const k = bucketKey(row, groups);
    const arr = buckets.get(k) ?? [];
    arr.push(row);
    buckets.set(k, arr);
  }

  const columns: string[] = [];
  for (const g of groups) columns.push(g.fieldName);
  for (const m of metrics) columns.push(m.aliasName);

  const rows: Array<Record<string, unknown>> = [];
  for (const bucketRows of buckets.values()) {
    const line: Record<string, unknown> = {};
    const first = bucketRows[0] ?? {};
    for (const g of groups) {
      line[g.fieldName] = groupBucketPart(first, g);
    }
    for (const m of metrics) {
      line[m.aliasName] = reduceMetric(bucketRows, m);
    }
    rows.push(line);
  }

  return { columns, rows };
}
