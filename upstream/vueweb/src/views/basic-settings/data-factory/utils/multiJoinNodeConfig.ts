export const MULTI_JOIN_MIN_IN = 2;
export const MULTI_JOIN_MAX_IN = 10;

export const MULTI_JOIN_FUNCS = ['sum', 'count', 'max', 'min'] as const;
export type MultiJoinAggFunc = (typeof MULTI_JOIN_FUNCS)[number];

export const MULTI_JOIN_STRATEGIES = ['full_dimension', 'inner', 'left_first'] as const;
export type MultiJoinStrategy = (typeof MULTI_JOIN_STRATEGIES)[number];

export type MultiJoinDimension = {
  id: string;
  dimension_code: string;
  dimension_name: string;
  fields: string[];
};

export type MultiJoinMeasureKind = 'source' | 'formula';

export type MultiJoinMeasure = {
  id: string;
  output_field: string;
  kind: MultiJoinMeasureKind;
  branch_index: number;
  field: string;
  aggregate: MultiJoinAggFunc;
  expression: string;
};

export type MultiJoinCompiledSource = {
  key: string;
  branch_index: number;
  field: string;
  aggregate: MultiJoinAggFunc;
};

export type MultiJoinCompiledUser = {
  output: string;
  kind: MultiJoinMeasureKind;
  evalExpr: string;
};

export type MultiJoinNorm = {
  join_strategy: MultiJoinStrategy;
  filter_empty_dims: boolean;
  dimensions: MultiJoinDimension[];
  measures: MultiJoinMeasure[];
  /** Incoming node titles, used to resolve SUM(table.field) on the backend. */
  source_labels?: string[];
};

function newId(prefix: string): string {
  return `${prefix}_${Date.now().toString(36)}_${Math.random().toString(36).slice(2, 8)}`;
}

export function emptyMultiJoinConfig(): MultiJoinNorm {
  return {
    join_strategy: 'full_dimension',
    filter_empty_dims: false,
    dimensions: [],
    measures: [],
    source_labels: [],
  };
}

function asBool(raw: unknown): boolean {
  if (raw === true || raw === 1 || raw === '1') return true;
  if (typeof raw === 'string' && raw.trim().toLowerCase() === 'true') return true;
  return false;
}

function asStrategy(raw: unknown): MultiJoinStrategy {
  const s = String(raw ?? '').trim();
  return (MULTI_JOIN_STRATEGIES as readonly string[]).includes(s)
    ? (s as MultiJoinStrategy)
    : 'full_dimension';
}

function asAgg(raw: unknown): MultiJoinAggFunc {
  const s = String(raw ?? '')
    .trim()
    .toLowerCase();
  return (MULTI_JOIN_FUNCS as readonly string[]).includes(s) ? (s as MultiJoinAggFunc) : 'sum';
}

/** Keep stored mappings when branchCount is still 0 (hydrate before edges attach). */
export function padMultiJoinBranchFields(fields: string[], branchCount: number): string[] {
  const cleaned = fields.map((x) => String(x ?? '').trim());
  if (branchCount < 1) return cleaned;
  const next = cleaned.slice(0, branchCount);
  while (next.length < branchCount) next.push('');
  return next;
}

function padFields(fields: string[], branchCount: number): string[] {
  return padMultiJoinBranchFields(fields, branchCount);
}

export function parseMultiJoinConfig(
  cfg: Record<string, unknown> | null | undefined,
  branchCount: number,
): MultiJoinNorm {
  const src = cfg && typeof cfg === 'object' ? cfg : {};
  const rawDims = src.dimensions;
  const dimensions: MultiJoinDimension[] = [];
  if (Array.isArray(rawDims)) {
    for (const row of rawDims) {
      if (!row || typeof row !== 'object') continue;
      const o = row as Record<string, unknown>;
      const fieldsRaw = Array.isArray(o.fields) ? o.fields.map((x) => String(x ?? '')) : [];
      const name = String(o.dimension_name ?? o.dimensionName ?? o.name ?? '').trim();
      const code = String(o.dimension_code ?? o.dimensionCode ?? o.output_field ?? name).trim();
      dimensions.push({
        id: String(o.id ?? '').trim() || newId('d'),
        dimension_code: code || name,
        dimension_name: name || code,
        fields: padFields(fieldsRaw, branchCount),
      });
    }
  }
  const rawMs = src.measures;
  const measures: MultiJoinMeasure[] = [];
  if (Array.isArray(rawMs)) {
    for (const row of rawMs) {
      if (!row || typeof row !== 'object') continue;
      const o = row as Record<string, unknown>;
      const field = String(o.field ?? o.field_name ?? o.fieldName ?? '').trim();
      const expr = String(o.expression ?? '').trim();
      const out = String(
        o.output_field ?? o.outputField ?? o.output_label ?? o.name ?? field,
      ).trim();
      const bi = Number(o.branch_index ?? o.branchIndex ?? 0);
      const kindRaw = String(o.kind ?? '')
        .trim()
        .toLowerCase();
      let kind: MultiJoinMeasureKind = kindRaw === 'formula' ? 'formula' : 'source';
      if (
        kindRaw === '' &&
        expr !== '' &&
        (!field || /[+\-*/]/.test(expr) || (expr.match(/SUM|COUNT|MAX|MIN/gi) || []).length > 1)
      ) {
        kind = 'formula';
      }
      measures.push({
        id: String(o.id ?? '').trim() || newId('m'),
        output_field: out || field,
        kind,
        branch_index: Number.isInteger(bi) ? bi : 0,
        field,
        aggregate: asAgg(o.aggregate ?? o.aggregate_func),
        expression: expr,
      });
    }
  }
  const maxBi = Math.max(branchCount, 1);
  const rawLabels = src.source_labels ?? src.sourceLabels;
  const source_labels = Array.isArray(rawLabels)
    ? rawLabels.map((x) => String(x ?? '').trim())
    : [];
  return {
    join_strategy: asStrategy(src.join_strategy ?? src.joinStrategy),
    filter_empty_dims: asBool(src.filter_empty_dims ?? src.filterEmptyDims),
    dimensions: dimensions.map((d) => ({ ...d, fields: padFields(d.fields, branchCount) })),
    measures: measures.filter(
      (m) => m.kind === 'formula' || (m.branch_index >= 0 && m.branch_index < maxBi),
    ),
    source_labels,
  };
}

/**
 * 输出名取该行第一个非空来源字段；同名行追加 _2 / _3 后缀。
 * 维度不再由用户命名，故在序列化/校验/输出推导前统一派生，保证各处口径一致。
 */
export function deriveMultiJoinDimensionNames(dims: MultiJoinDimension[]): MultiJoinDimension[] {
  const used = new Set<string>();
  return dims.map((d) => {
    const base = String(d.fields.find((f) => String(f ?? '').trim() !== '') ?? '').trim();
    if (!base) return { ...d, dimension_code: '', dimension_name: '' };
    let name = base;
    for (let i = 2; used.has(name); i++) name = `${base}_${i}`;
    used.add(name);
    return { ...d, dimension_code: name, dimension_name: name };
  });
}

export function serializeMultiJoinConfig(
  norm: MultiJoinNorm,
  sourceLabels?: string[],
): Record<string, unknown> {
  const labels = (sourceLabels ?? norm.source_labels ?? []).map((x) => String(x ?? '').trim());
  return {
    join_strategy: norm.join_strategy,
    filter_empty_dims: Boolean(norm.filter_empty_dims),
    dimensions: deriveMultiJoinDimensionNames(norm.dimensions).map((d) => ({
      id: d.id,
      dimension_code: d.dimension_code,
      dimension_name: d.dimension_name,
      fields: [...d.fields],
    })),
    measures: norm.measures.map((m) => ({
      id: m.id,
      kind: m.kind,
      output_field: m.output_field,
      branch_index: m.branch_index,
      field: m.field,
      aggregate: m.aggregate,
      expression: m.expression,
    })),
    source_labels: labels,
  };
}

const AGG_TOKEN_RE = /\[?\s*(SUM|COUNT|MAX|MIN)\s*\(\s*([^()[\]]+?)\.([^()[\]]+?)\s*\)\s*\]?/gi;

export type MultiJoinAggRef = {
  agg: MultiJoinAggFunc;
  table: string;
  field: string;
  raw: string;
};

export function extractMultiJoinAggRefs(expression: string): MultiJoinAggRef[] {
  const out: MultiJoinAggRef[] = [];
  const re = new RegExp(AGG_TOKEN_RE.source, 'gi');
  let m: RegExpExecArray | null;
  while ((m = re.exec(String(expression ?? ''))) !== null) {
    const agg = asAgg(m[1]);
    const table = String(m[2] ?? '').trim();
    const field = String(m[3] ?? '').trim();
    if (!table || !field) continue;
    out.push({ agg, table, field, raw: m[0] });
  }
  return out;
}

export function resolveMultiJoinSourceIndex(table: string, sourceNames: string[]): number {
  const t = table.trim().toLowerCase();
  if (!t) return -1;
  const exact = sourceNames.findIndex((n) => String(n).trim() === table.trim());
  if (exact >= 0) return exact;
  return sourceNames.findIndex((n) => String(n).trim().toLowerCase() === t);
}

function internalAggKey(agg: MultiJoinAggFunc, branch: number, field: string): string {
  return `__mj_${branch}_${agg}_${field}`;
}

/**
 * Flatten user measures into per-branch aggregations + optional row formulas.
 * sourceNames[i] is the incoming node title used in SUM(table.field) tokens.
 */
export function compileMultiJoinMeasures(
  measures: MultiJoinMeasure[],
  sourceNames: string[],
): { sources: MultiJoinCompiledSource[]; users: MultiJoinCompiledUser[] } {
  const sourceMap = new Map<string, MultiJoinCompiledSource>();
  const users: MultiJoinCompiledUser[] = [];
  const priorOut = new Set<string>();

  const ensureSource = (
    agg: MultiJoinAggFunc,
    branch: number,
    field: string,
    key: string,
  ): string => {
    const id = `${agg}\0${branch}\0${field}`;
    const hit = sourceMap.get(id);
    if (hit) return hit.key;
    sourceMap.set(id, { key, branch_index: branch, field, aggregate: agg });
    return key;
  };

  for (const m of measures) {
    const output = String(m.output_field ?? '').trim();
    if (!output) continue;
    if (m.kind !== 'formula') {
      const field = String(m.field ?? '').trim();
      if (!field) continue;
      const key = internalAggKey(m.aggregate || 'sum', m.branch_index, field);
      ensureSource(m.aggregate || 'sum', m.branch_index, field, key);
      users.push({ output, kind: 'source', evalExpr: key });
      priorOut.add(output);
      continue;
    }
    const expr = String(m.expression ?? '').trim();
    const refs = extractMultiJoinAggRefs(expr);
    let rewritten = expr;
    for (const ref of refs) {
      const bi = resolveMultiJoinSourceIndex(ref.table, sourceNames);
      if (bi < 0) continue;
      const key = internalAggKey(ref.agg, bi, ref.field);
      ensureSource(ref.agg, bi, ref.field, key);
      const wrapped = `[${key}]`;
      rewritten = rewritten.split(ref.raw).join(wrapped);
    }
    users.push({ output, kind: 'formula', evalExpr: rewritten });
    priorOut.add(output);
  }
  return { sources: [...sourceMap.values()], users };
}

/** Rebuild an editor string when a source measure was saved without expression. */
export function measureExpressionForEditor(m: MultiJoinMeasure, sourceNames: string[]): string {
  const expr = String(m.expression ?? '').trim();
  if (expr) return expr;
  const field = String(m.field ?? '').trim();
  if (!field) return '';
  const table = String(sourceNames[m.branch_index] ?? '').trim();
  if (!table) return '';
  const agg = String(m.aggregate || 'sum').toUpperCase();
  return `[${agg}(${table}.${field})]`;
}

export function measureFromDialogDraft(
  name: string,
  expression: string,
  sourceNames: string[],
  existingId?: string,
): MultiJoinMeasure {
  const output = name.trim();
  const expr = expression.trim();
  const refs = extractMultiJoinAggRefs(expr);
  const onlyOne = refs.length === 1 && /^\[?\s*(SUM|COUNT|MAX|MIN)\s*\([^)]+\)\s*\]?$/i.test(expr);
  const bi = refs[0] ? resolveMultiJoinSourceIndex(refs[0].table, sourceNames) : 0;
  if (onlyOne && refs[0] && bi >= 0) {
    return {
      id: existingId || newId('m'),
      output_field: output,
      kind: 'source',
      branch_index: bi,
      field: refs[0].field,
      aggregate: refs[0].agg,
      expression: expr,
    };
  }
  return {
    id: existingId || newId('m'),
    output_field: output,
    kind: 'formula',
    branch_index: 0,
    field: '',
    aggregate: 'sum',
    expression: expr,
  };
}

/** Field type treated as numeric (SUM candidate). Date/text/json are excluded. */
export function isMultiJoinNumericFieldType(rawType: string): boolean {
  const t = String(rawType ?? '')
    .trim()
    .toLowerCase();
  if (!t) return false;
  if (t.includes('date') || t.includes('time') || t.includes('array') || t.includes('json'))
    return false;
  return (
    t.includes('int') ||
    t.includes('num') ||
    t.includes('decimal') ||
    t.includes('float') ||
    t.includes('double') ||
    t === 'number' ||
    t.includes('money')
  );
}

function looksNumericValue(v: unknown): boolean | null {
  if (v === null || v === undefined) return null;
  if (typeof v === 'number') return Number.isFinite(v);
  if (typeof v === 'boolean') return false;
  const s = String(v).trim();
  if (s === '') return null;
  return /^-?\d+(\.\d+)?$/.test(s);
}

function columnLooksNumeric(
  col: string,
  type: string,
  rows: Array<Record<string, unknown>> | undefined,
): boolean {
  if (isMultiJoinNumericFieldType(type)) return true;
  const t = String(type ?? '')
    .trim()
    .toLowerCase();
  if (t.includes('date') || t.includes('time') || t.includes('array') || t.includes('json'))
    return false;
  if (!rows?.length) return false;
  let sawNum = false;
  const limit = Math.min(rows.length, 40);
  for (let i = 0; i < limit; i++) {
    const hit = looksNumericValue(rows[i]?.[col]);
    if (hit === false) return false;
    if (hit === true) sawNum = true;
  }
  return sawNum;
}

function uniqueOutputName(base: string, used: Set<string>): string {
  let name = base;
  for (let i = 2; used.has(name); i++) name = `${base}_${i}`;
  used.add(name);
  return name;
}

/**
 * Keep explicit measures, then SUM remaining numeric columns that are not dimension mappings.
 * Output names reuse the source field; collisions get _2 / _3.
 */
export function deriveAutoMultiJoinMeasures(
  norm: MultiJoinNorm,
  branchColumns: string[][],
  branchTypes: Array<Record<string, string>> = [],
  branchRows: Array<Array<Record<string, unknown>>> = [],
): MultiJoinMeasure[] {
  const dims = deriveMultiJoinDimensionNames(norm.dimensions);
  const used = new Set<string>();
  for (const d of dims) {
    const k = (d.dimension_code || d.dimension_name).trim();
    if (k) used.add(k);
  }
  const kept: MultiJoinMeasure[] = [];
  const covered = new Set<string>();
  for (const m of norm.measures) {
    const field = String(m.field ?? '').trim();
    const out = String(m.output_field || m.field).trim();
    if (!field || !out) continue;
    kept.push({ ...m, field, output_field: out });
    used.add(out);
    covered.add(`${m.branch_index}\0${field}`);
  }
  const n = branchColumns.length;
  for (let bi = 0; bi < n; bi++) {
    const dimFields = new Set(dims.map((d) => String(d.fields[bi] ?? '').trim()).filter(Boolean));
    if (dimFields.size === 0) continue;
    const cols = branchColumns[bi] ?? [];
    const types = branchTypes[bi] ?? {};
    const rows = branchRows[bi];
    cols.forEach((col, ci) => {
      const field = String(col ?? '').trim();
      if (!field || dimFields.has(field)) return;
      if (covered.has(`${bi}\0${field}`)) return;
      if (!columnLooksNumeric(field, types[field] ?? '', rows)) return;
      const output = uniqueOutputName(field, used);
      covered.add(`${bi}\0${field}`);
      kept.push({
        id: `a_${bi}_${ci}`,
        output_field: output,
        kind: 'source',
        branch_index: bi,
        field,
        aggregate: 'sum',
        expression: '',
      });
    });
  }
  return kept;
}

/** Drop rows where any dimension cell is empty. */
export function filterEmptyMultiJoinDimRows(
  dimKeys: string[],
  rows: Array<Record<string, unknown>>,
): Array<Record<string, unknown>> {
  if (dimKeys.length === 0) return rows;
  return rows.filter((r) =>
    dimKeys.every((k) => {
      const v = r[k];
      if (v === null || v === undefined) return false;
      return String(v).trim() !== '';
    }),
  );
}

export function addMultiJoinDimension(norm: MultiJoinNorm, branchCount: number): MultiJoinNorm {
  const n = Math.max(0, branchCount);
  return {
    ...norm,
    dimensions: [
      ...norm.dimensions,
      {
        id: newId('d'),
        dimension_code: '',
        dimension_name: '',
        fields: Array.from({ length: n }, () => ''),
      },
    ],
  };
}

export function addMultiJoinMeasure(norm: MultiJoinNorm, branchIndex = 0): MultiJoinNorm {
  return {
    ...norm,
    measures: [
      ...norm.measures,
      {
        id: newId('m'),
        output_field: '',
        kind: 'source',
        branch_index: branchIndex,
        field: '',
        aggregate: 'sum',
        expression: '',
      },
    ],
  };
}

export function derivedMultiJoinOutputFields(
  norm: MultiJoinNorm,
): Array<{ field: string; label: string }> {
  const out: Array<{ field: string; label: string }> = [];
  const seen = new Set<string>();
  for (const d of deriveMultiJoinDimensionNames(norm.dimensions)) {
    const field = (d.dimension_code || d.dimension_name).trim();
    const label = (d.dimension_name || d.dimension_code).trim();
    if (!field || seen.has(field)) continue;
    seen.add(field);
    out.push({ field, label: label || field });
  }
  for (const m of norm.measures) {
    const field = (m.output_field || m.field).trim();
    if (!field || seen.has(field)) continue;
    seen.add(field);
    out.push({ field, label: field });
  }
  return out;
}

/**
 * 校验结果为「错误码|参数」形式，由页面 formatMultiJoinMessage 渲染为中文；
 * 与后端 MultiJoinNodeConfigNormalizer::validate 的码表保持一致。
 */
export function collectMultiJoinConfigErrors(
  norm: MultiJoinNorm,
  incoming: number,
  branchColumns: string[][],
  sourceNames: string[] = [],
): string[] {
  const errors: string[] = [];
  if (incoming < MULTI_JOIN_MIN_IN) {
    errors.push(`MJ_MIN_IN|${MULTI_JOIN_MIN_IN}`);
  }
  if (incoming > MULTI_JOIN_MAX_IN) {
    errors.push(`MJ_MAX_IN|${MULTI_JOIN_MAX_IN}`);
  }
  if (incoming < MULTI_JOIN_MIN_IN) return errors;

  const dimKeys: string[] = [];
  for (const d of deriveMultiJoinDimensionNames(norm.dimensions)) {
    const code = (d.dimension_code || d.dimension_name).trim();
    const mapped = d.fields.filter((x) => String(x).trim() !== '').length;
    if (!code) {
      if (mapped > 0) errors.push('MJ_DIM_NO_NAME');
      continue;
    }
    if (dimKeys.includes(code)) {
      errors.push(`MJ_DIM_DUP|${code}`);
      continue;
    }
    dimKeys.push(code);
    if (mapped < 1) errors.push(`MJ_DIM_NO_FIELD|${d.dimension_name || code}`);
    d.fields.forEach((f, i) => {
      const t = String(f).trim();
      if (!t) return;
      const cols = branchColumns[i] ?? [];
      if (cols.length > 0 && !cols.includes(t)) {
        errors.push(`MJ_DIM_UNKNOWN_FIELD|${d.dimension_name || code}|${i + 1}`);
      }
    });
  }
  if (dimKeys.length < 1) {
    errors.push('MJ_NEED_DIM');
  }

  const measureKeys: string[] = [];
  for (let mi = 0; mi < norm.measures.length; mi++) {
    const m = norm.measures[mi]!;
    const out = (m.output_field || m.field).trim();
    if (!out) {
      errors.push('MJ_MEASURE_NO_OUT');
      continue;
    }
    if (dimKeys.includes(out) || measureKeys.includes(out)) {
      errors.push(`MJ_OUT_DUP|${out}`);
      continue;
    }
    measureKeys.push(out);
    if (m.kind === 'formula') {
      const expr = String(m.expression ?? '').trim();
      if (!expr) {
        errors.push('MJ_MEASURE_NO_EXPR');
        continue;
      }
      const refs = extractMultiJoinAggRefs(expr);
      if (refs.length === 0 && !/\[[^\]]+\]/.test(expr)) {
        errors.push(`MJ_MEASURE_BAD_EXPR|${out}`);
        continue;
      }
      for (const ref of refs) {
        const bi = resolveMultiJoinSourceIndex(ref.table, sourceNames);
        if (sourceNames.length > 0 && bi < 0) {
          errors.push(`MJ_MEASURE_BAD_TABLE|${ref.table}`);
          continue;
        }
        if (bi >= 0) {
          const cols = branchColumns[bi] ?? [];
          if (cols.length > 0 && !cols.includes(ref.field)) {
            errors.push(`MJ_MEASURE_FIELD_MISSING|${out}`);
          }
          const mappedOnBranch = norm.dimensions.some(
            (d) => String(d.fields[bi] ?? '').trim() !== '',
          );
          if (!mappedOnBranch) errors.push(`MJ_MEASURE_NO_DIM|${out}`);
        }
      }
      continue;
    }
    const field = String(m.field ?? '').trim();
    if (!field) {
      errors.push('MJ_MEASURE_NO_FIELD');
      continue;
    }
    if (m.branch_index < 0 || m.branch_index >= incoming) {
      errors.push(`MJ_MEASURE_BAD_BRANCH|${out}`);
      continue;
    }
    const cols = branchColumns[m.branch_index] ?? [];
    if (cols.length > 0 && !cols.includes(field)) {
      errors.push(`MJ_MEASURE_FIELD_MISSING|${out}`);
    }
    const mappedOnBranch = norm.dimensions.some(
      (d) => String(d.fields[m.branch_index] ?? '').trim() !== '',
    );
    if (!mappedOnBranch) {
      errors.push(`MJ_MEASURE_NO_DIM|${out}`);
    }
  }
  return errors;
}

export function isMultiJoinClientConfigValid(
  cfg: Record<string, unknown> | null | undefined,
  incoming: number,
): boolean {
  const norm = parseMultiJoinConfig(cfg, incoming);
  return collectMultiJoinConfigErrors(norm, incoming, [], norm.source_labels ?? []).length === 0;
}

export function multiJoinWarnings(norm: MultiJoinNorm, incoming: number): string[] {
  const warns: string[] = [];
  for (const d of deriveMultiJoinDimensionNames(norm.dimensions)) {
    const code = (d.dimension_code || d.dimension_name).trim();
    if (!code) continue;
    for (let i = 0; i < incoming; i++) {
      if (!String(d.fields[i] ?? '').trim()) {
        warns.push(`MJ_WARN_DIM_EMPTY|${d.dimension_name || code}|${i + 1}`);
      }
    }
  }
  return warns;
}
