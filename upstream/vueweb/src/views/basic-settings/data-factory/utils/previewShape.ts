/**
 * Preview shape: column keys (same as sample row object keys) + optional display labels.
 * CUBE subtable sources use field_code (field_1...) as keys; labels are Chinese names.
 * Compute/save/checkbox always use columns; UI headers/dropdowns use labels.
 */

export type PreviewColumnLabels = Record<string, string>;

export type PreviewShape = {
  columns: string[];
  rows: Array<Record<string, unknown>>;
  labels?: PreviewColumnLabels;
};

/** ASCII suffix for right-side duplicate join columns (avoid non-ASCII in source). */
export const JOIN_RIGHT_LABEL_SUFFIX = '(R)';

export function emptyPreviewShape(): PreviewShape {
  return { columns: [], rows: [], labels: {} };
}

export function displayColumnLabel(col: string, labels?: PreviewColumnLabels | null): string {
  const k = String(col ?? '').trim();
  if (!k) return '';
  const hit = labels?.[k];
  if (typeof hit === 'string' && hit.trim() !== '') return hit.trim();
  return k;
}

export function columnLabelList(columns: string[], labels?: PreviewColumnLabels | null): string[] {
  return columns.map((c) => displayColumnLabel(c, labels));
}

export function pickColumnLabels(
  columns: string[],
  ...sources: Array<PreviewColumnLabels | null | undefined>
): PreviewColumnLabels {
  const out: PreviewColumnLabels = {};
  for (const col of columns) {
    let found = '';
    for (const src of sources) {
      const v = src?.[col];
      if (typeof v === 'string' && v.trim() !== '') {
        found = v.trim();
        break;
      }
    }
    out[col] = found || col;
  }
  return out;
}

export function attachPreviewLabels(
  shape: { columns: string[]; rows: Array<Record<string, unknown>>; labels?: PreviewColumnLabels },
  ...sources: Array<PreviewColumnLabels | null | undefined>
): PreviewShape {
  return {
    columns: shape.columns,
    rows: shape.rows,
    labels: pickColumnLabels(shape.columns, ...sources, shape.labels),
  };
}

/** Join output labels; colliding right keys become xxx_right. Display names also uniquify with (R). */
export function mergeJoinPreviewLabels(
  leftCols: string[],
  rightCols: string[],
  leftLabels?: PreviewColumnLabels | null,
  rightLabels?: PreviewColumnLabels | null,
): PreviewColumnLabels {
  const out: PreviewColumnLabels = {};
  const usedDisplay = new Set<string>();
  for (const c of leftCols) {
    const lab = displayColumnLabel(c, leftLabels);
    out[c] = lab;
    if (lab) usedDisplay.add(lab);
  }
  for (const c of rightCols) {
    const alias = leftCols.includes(c) ? `${c}_right` : c;
    const base = displayColumnLabel(c, rightLabels);
    let display = alias !== c ? `${base}${JOIN_RIGHT_LABEL_SUFFIX}` : base;
    if (usedDisplay.has(display)) {
      display = nextSuffixedDisplayName(base, usedDisplay);
    }
    out[alias] = display;
    if (display) usedDisplay.add(display);
  }
  return out;
}

/** Unique display names aligned to keys (column-setting default 字段名称). */
export function uniqueDisplayNames(
  columns: string[],
  labels?: PreviewColumnLabels | null,
): string[] {
  const used = new Set<string>();
  return columns.map((col) => {
    const key = String(col ?? '').trim();
    const base = displayColumnLabel(key, labels) || key;
    if (!base) return '';
    if (!used.has(base)) {
      used.add(base);
      return base;
    }
    const name = nextSuffixedDisplayName(base, used);
    used.add(name);
    return name;
  });
}

function nextSuffixedDisplayName(base: string, used: Set<string>): string {
  let n = 2;
  let candidate = `${base}${JOIN_RIGHT_LABEL_SUFFIX}`;
  while (used.has(candidate)) {
    candidate = `${base}${JOIN_RIGHT_LABEL_SUFFIX}${n}`;
    n += 1;
  }
  return candidate;
}

export function labelsFromFieldMeta(
  columns: string[],
  fieldItems?: Array<{ field_code?: string; field_name?: string }> | null,
  layoutDisplayNames?: Record<string, string> | null,
): PreviewColumnLabels {
  const byCode: PreviewColumnLabels = {};
  for (const f of fieldItems ?? []) {
    const code = String(f.field_code ?? '').trim();
    const name = String(f.field_name ?? '').trim();
    if (code && name) byCode[code] = name;
    if (name) byCode[name] = name;
  }
  return pickColumnLabels(columns, byCode, layoutDisplayNames);
}

/** CUBE subtable preview keys such as field_1 / field_12. */
export function looksLikeTechnicalColumnKey(col: string): boolean {
  return /^field_\d+$/i.test(String(col ?? '').trim());
}

/** Union output: custom keys as-is; field_N takes first branch display name. */
export function labelsForUnionOutput(
  mappings: Array<{ output_key: string; branch_fields: string[] }>,
  branchShapes: Array<Pick<PreviewShape, 'labels'> | null | undefined>,
): PreviewColumnLabels {
  const out: PreviewColumnLabels = {};
  for (const map of mappings) {
    const key = String(map.output_key ?? '').trim();
    if (!key) continue;
    if (!looksLikeTechnicalColumnKey(key)) {
      out[key] = key;
      continue;
    }
    let label = key;
    for (let i = 0; i < branchShapes.length; i++) {
      const src = String(map.branch_fields[i] ?? '').trim();
      if (!src) continue;
      const l = displayColumnLabel(src, branchShapes[i]?.labels);
      if (l) {
        label = l;
        if (l !== src) break;
      }
    }
    out[key] = label;
  }
  return out;
}

export function labelsForCleanOutput(
  outputColumns: string[],
  selectedFields: Array<{
    name: string;
    source_column: string;
    field_code: string;
    enabled?: boolean;
  }>,
  formulaNames: string[],
  upstreamLabels?: PreviewColumnLabels | null,
): PreviewColumnLabels {
  const overlay: PreviewColumnLabels = {};
  for (const f of selectedFields) {
    if (f.enabled === false) continue;
    const name = String(f.name ?? '').trim();
    if (!name) continue;
    const src = String(f.source_column || f.field_code || name).trim();
    const renamed = name !== src && name !== String(f.field_code ?? '').trim();
    overlay[name] = renamed ? name : displayColumnLabel(src, upstreamLabels);
  }
  for (const n of formulaNames) {
    const name = String(n ?? '').trim();
    if (name) overlay[name] = name;
  }
  return pickColumnLabels(outputColumns, overlay, upstreamLabels);
}

export function labelsForAggregateOutput(
  outputColumns: string[],
  groups: Array<{
    fieldName?: string;
    fieldCode?: string;
    field_name?: string;
    field_code?: string;
  }>,
  metrics: Array<{ aliasName?: string; alias_name?: string }>,
  upstreamLabels?: PreviewColumnLabels | null,
): PreviewColumnLabels {
  const overlay: PreviewColumnLabels = {};
  for (const g of groups) {
    const fieldName = String(g.fieldName ?? g.field_name ?? '').trim();
    const fieldCode = String(g.fieldCode ?? g.field_code ?? '').trim();
    if (!fieldName && !fieldCode) continue;
    const key = fieldName || fieldCode;
    const fromName = displayColumnLabel(fieldName || fieldCode, upstreamLabels);
    const fromCode = displayColumnLabel(fieldCode || fieldName, upstreamLabels);
    overlay[key] =
      fromName !== (fieldName || fieldCode)
        ? fromName
        : fromCode !== (fieldCode || fieldName)
          ? fromCode
          : key;
  }
  for (const m of metrics) {
    const alias = String(m.aliasName ?? m.alias_name ?? '').trim();
    if (alias) overlay[alias] = alias;
  }
  return pickColumnLabels(outputColumns, overlay);
}

export function mergeShapeLabelMaps(
  shapes: Array<Pick<PreviewShape, 'labels'> | null | undefined>,
): PreviewColumnLabels {
  const out: PreviewColumnLabels = {};
  for (const s of shapes) {
    if (!s?.labels) continue;
    Object.assign(out, s.labels);
  }
  return out;
}

/** DF-003 JOIN key: missing/null → not matchable. Aligns with JoinResultBuilder. */
export type DfJoinKey = { matchable: false } | { matchable: true; key: string };

/**
 * Canonical JOIN scalar. Do not use String(value) / language casts as the final rule.
 * false≡'false', true≡'true', 0≡'0'; true≠'1'; space is not trimmed.
 */
export function canonicalDfJoinScalar(value: unknown): [string, string] {
  if (typeof value === 'boolean') {
    return ['b', value ? 'true' : 'false'];
  }
  if (typeof value === 'bigint') {
    return ['n', value.toString()];
  }
  if (typeof value === 'number') {
    if (!Number.isFinite(value)) {
      return ['s', 'nan'];
    }
    if (value === 0 || Object.is(value, -0)) {
      return ['n', '0'];
    }
    if (Number.isInteger(value) && Math.abs(value) < 1e15) {
      return ['n', String(value)];
    }
    if (Math.floor(value) === value && Math.abs(value) < 1e15) {
      return ['n', String(Math.trunc(value))];
    }
    return ['n', JSON.stringify(value)];
  }
  if (value instanceof Date && !Number.isNaN(value.getTime())) {
    return ['s', value.toISOString()];
  }
  if (typeof value === 'string') {
    if (value === 'true' || value === 'false') {
      return ['b', value];
    }
    if (/^-?(0|[1-9]\d*)$/.test(value)) {
      return ['n', value];
    }
    return ['s', value];
  }
  try {
    const json = JSON.stringify(value);
    return ['s', json ?? ''];
  } catch {
    return ['s', ''];
  }
}

export function encodeDfJoinRowKeyFromValues(values: unknown[]): DfJoinKey {
  const parts: Array<[string, string]> = [];
  for (const v of values) {
    if (v === null || v === undefined) {
      return { matchable: false };
    }
    parts.push(canonicalDfJoinScalar(v));
  }
  return { matchable: true, key: JSON.stringify(parts) };
}

function defaultJoinCell(row: Record<string, unknown>, field: string): unknown {
  if (Object.hasOwn(row, field)) return row[field];
  return undefined;
}

/**
 * In-memory equal-join used by canvas preview; must match JoinResultBuilder row results.
 */
export function buildDfJoinPreview(params: {
  leftCols: string[];
  leftRows: Array<Record<string, unknown>>;
  rightCols: string[];
  rightRows: Array<Record<string, unknown>>;
  joinType: 'inner' | 'left' | 'right' | 'full';
  conds: Array<{ leftField: string; rightField: string }>;
  getCell?: (row: Record<string, unknown>, field: string, side: 'left' | 'right') => unknown;
  getDisplayCell?: (row: Record<string, unknown>, col: string, side: 'left' | 'right') => unknown;
}): { columns: string[]; rows: Array<Record<string, unknown>> } {
  const joinType = ['inner', 'left', 'right', 'full'].includes(params.joinType)
    ? params.joinType
    : 'inner';
  const conds = params.conds.filter(
    (c) => String(c.leftField ?? '').trim() !== '' && String(c.rightField ?? '').trim() !== '',
  );
  if (conds.length === 0) {
    return { columns: [], rows: [] };
  }
  const leftCols = params.leftCols.map((c) => String(c));
  const rightCols = params.rightCols.map((c) => String(c));
  if (!leftCols.length && !rightCols.length) {
    return { columns: [], rows: [] };
  }
  const rightRenameMap = new Map<string, string>();
  for (const c of rightCols) {
    rightRenameMap.set(c, leftCols.includes(c) ? `${c}_right` : c);
  }
  const columns = [...leftCols, ...rightCols.map((c) => rightRenameMap.get(c) ?? c)];
  if (params.leftRows.length === 0 && params.rightRows.length === 0) {
    return { columns, rows: [] };
  }
  const getCell = params.getCell ?? ((row, field) => defaultJoinCell(row, field));
  const getDisplayCell =
    params.getDisplayCell ?? ((row, col) => (Object.hasOwn(row, col) ? row[col] : null));
  const makeKey = (row: Record<string, unknown>, side: 'left' | 'right'): DfJoinKey =>
    encodeDfJoinRowKeyFromValues(
      conds.map((c) => getCell(row, side === 'left' ? c.leftField : c.rightField, side)),
    );
  const rightIndex = new Map<string, Array<{ row: Record<string, unknown>; idx: number }>>();
  params.rightRows.forEach((r, idx) => {
    const k = makeKey(r, 'right');
    if (!k.matchable) return;
    const arr = rightIndex.get(k.key) ?? [];
    arr.push({ row: r, idx });
    rightIndex.set(k.key, arr);
  });
  const buildRow = (l?: Record<string, unknown>, r?: Record<string, unknown>) => {
    const out: Record<string, unknown> = {};
    for (const c of leftCols) {
      out[c] = l ? getDisplayCell(l, c, 'left') : null;
    }
    for (const c of rightCols) {
      const alias = rightRenameMap.get(c) ?? c;
      out[alias] = r ? getDisplayCell(r, c, 'right') : null;
    }
    return out;
  };
  const rows: Array<Record<string, unknown>> = [];
  const matchedRight = new Set<number>();
  for (const l of params.leftRows) {
    const k = makeKey(l, 'left');
    if (!k.matchable) {
      if (joinType === 'left' || joinType === 'full') rows.push(buildRow(l, undefined));
      continue;
    }
    const matches = rightIndex.get(k.key) ?? [];
    if (matches.length > 0) {
      for (const m of matches) {
        rows.push(buildRow(l, m.row));
        matchedRight.add(m.idx);
      }
    } else if (joinType === 'left' || joinType === 'full') {
      rows.push(buildRow(l, undefined));
    }
  }
  if (joinType === 'right' || joinType === 'full') {
    params.rightRows.forEach((r, idx) => {
      if (!matchedRight.has(idx)) rows.push(buildRow(undefined, r));
    });
  }
  return { columns, rows };
}
