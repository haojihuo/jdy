import { evaluateFormula } from './cleanNodePreview';
import { buildAggregatePreview } from './aggregatePreview';
import type {
  MultiJoinAggFunc,
  MultiJoinCompiledSource,
  MultiJoinDimension,
} from './multiJoinNodeConfig';
import {
  compileMultiJoinMeasures,
  deriveMultiJoinDimensionNames,
  extractMultiJoinAggRefs,
  filterEmptyMultiJoinDimRows,
  parseMultiJoinConfig,
  resolveMultiJoinSourceIndex,
} from './multiJoinNodeConfig';
import {
  FormulaReferenceError,
  type FormulaReferenceIssue,
  formulaReferenceIssuesForExpression,
} from './previewColumnTokens';
import type { PreviewShape } from './previewShape';

export type { PreviewShape } from './previewShape';

const KEY_SEP = '\x1E';
const INTERNAL_PREFIX = '__mj_';

function cell(row: Record<string, unknown>, col: string): unknown {
  if (Object.hasOwn(row, col)) return row[col];
  const t = col.trim();
  for (const k of Object.keys(row)) {
    if (k.trim() === t) return row[k];
  }
  return null;
}

function dimOutputKey(d: MultiJoinDimension): string {
  return (d.dimension_code || d.dimension_name).trim();
}

function isNumericAgg(fn: MultiJoinAggFunc): boolean {
  return fn === 'sum' || fn === 'count' || fn === 'max' || fn === 'min';
}

function coalesceMeasure(v: unknown, fn: MultiJoinAggFunc): unknown {
  if (v === null || v === undefined || v === '') {
    return isNumericAgg(fn) ? 0 : v;
  }
  return v;
}

function tupleKey(parts: unknown[]): string {
  return parts.map((p) => JSON.stringify(p ?? '')).join(KEY_SEP);
}

function parseTuple(key: string, dimKeys: string[]): Record<string, unknown> {
  const parts = key.split(KEY_SEP);
  const row: Record<string, unknown> = {};
  dimKeys.forEach((k, i) => {
    const raw = parts[i];
    try {
      row[k] = raw === undefined ? '' : JSON.parse(raw);
    } catch {
      row[k] = raw ?? '';
    }
  });
  return row;
}

function aggregateOneBranch(
  shape: PreviewShape,
  dimensions: MultiJoinDimension[],
  sources: MultiJoinCompiledSource[],
  branchIndex: number,
): PreviewShape {
  const groups = [];
  const rename: Array<{ from: string; to: string }> = [];
  for (const d of dimensions) {
    const src = String(d.fields[branchIndex] ?? '').trim();
    const to = dimOutputKey(d);
    if (!src || !to) continue;
    groups.push({
      fieldCode: src,
      fieldName: src,
      fieldType: 'string',
      sortOrder: groups.length,
    });
    rename.push({ from: src, to });
  }
  const metrics = [];
  for (const m of sources) {
    if (m.branch_index !== branchIndex) continue;
    const field = m.field.trim();
    const out = m.key.trim();
    if (!field || !out) continue;
    metrics.push({
      fieldCode: field,
      fieldName: field,
      fieldType: 'number',
      aggregateFunc: m.aggregate,
      aliasCode: out,
      aliasName: out,
      sortOrder: metrics.length,
    });
  }
  if (groups.length === 0) {
    return { columns: [], rows: [] };
  }
  const built = buildAggregatePreview(shape, { groupFields: groups, metrics });
  const rows = built.rows.map((r) => {
    const next: Record<string, unknown> = { ...r };
    for (const { from, to } of rename) {
      if (from === to) continue;
      if (Object.hasOwn(next, from)) {
        next[to] = next[from];
        delete next[from];
      }
    }
    return next;
  });
  const columns = [...rename.map((x) => x.to), ...metrics.map((m) => m.aliasName)];
  return { columns, rows };
}

function matchOnMappedDims(
  left: Record<string, unknown>,
  right: Record<string, unknown>,
  mappedDimKeys: string[],
): boolean {
  return mappedDimKeys.every(
    (k) => JSON.stringify(cell(left, k) ?? '') === JSON.stringify(cell(right, k) ?? ''),
  );
}

function resolveSourceNames(
  cfg: Record<string, unknown> | null | undefined,
  explicit: string[],
): string[] {
  if (explicit.length > 0) return explicit;
  const raw = cfg && typeof cfg === 'object' ? (cfg.source_labels ?? cfg.sourceLabels) : null;
  if (!Array.isArray(raw)) return [];
  return raw.map((x) => String(x ?? '').trim());
}

function stripInternalKeys(row: Record<string, unknown>): Record<string, unknown> {
  const next: Record<string, unknown> = {};
  for (const [k, v] of Object.entries(row)) {
    if (k.startsWith(INTERNAL_PREFIX)) continue;
    next[k] = v;
  }
  return next;
}

export function collectMultiJoinFormulaReferenceErrors(
  cfg: Record<string, unknown> | null | undefined,
  branchColumns: string[][],
  sourceNames: string[],
  nodeName: string,
  nodeId: string,
): FormulaReferenceIssue[] {
  const branchCount = Math.max(branchColumns.length, 2);
  const parsed = parseMultiJoinConfig(cfg, branchCount);
  const names = resolveSourceNames(cfg, sourceNames);
  const compiled = compileMultiJoinMeasures(parsed.measures, names);
  const dimKeys = deriveMultiJoinDimensionNames(parsed.dimensions)
    .map(dimOutputKey)
    .filter((key, index, arr) => key !== '' && arr.indexOf(key) === index);
  const issues: FormulaReferenceIssue[] = [];
  for (const measure of parsed.measures) {
    if (measure.kind !== 'formula') continue;
    for (const ref of extractMultiJoinAggRefs(measure.expression)) {
      const branch = resolveMultiJoinSourceIndex(ref.table, names);
      const columns = branch >= 0 ? (branchColumns[branch] ?? []) : [];
      if (branch < 0 || !columns.includes(ref.field)) {
        issues.push(
          ...formulaReferenceIssuesForExpression(
            `[${branch < 0 ? `${ref.table}.${ref.field}` : ref.field}]`,
            [],
            {},
            nodeName,
            nodeId,
            measure.output_field,
          ),
        );
      }
    }
  }
  const available = [...dimKeys, ...compiled.sources.map((source) => source.key)];
  for (const user of compiled.users) {
    if (user.kind === 'formula') {
      const before = issues.length;
      issues.push(
        ...formulaReferenceIssuesForExpression(
          user.evalExpr,
          available,
          {},
          nodeName,
          nodeId,
          user.output,
        ),
      );
      if (user.output && issues.length === before) available.push(user.output);
      continue;
    }
    if (user.output) available.push(user.output);
  }
  return issues;
}

export function buildMultiJoinPreview(
  branchShapes: PreviewShape[],
  cfg: Record<string, unknown> | null | undefined,
  _branchTypes: Array<Record<string, string>> = [],
  sourceNames: string[] = [],
  nodeName = '',
  nodeId = '',
): PreviewShape {
  const branchCount = branchShapes.length;
  if (branchCount < 2) return { columns: [], rows: [] };
  const parsed = parseMultiJoinConfig(cfg, branchCount);
  const dimensions = deriveMultiJoinDimensionNames(parsed.dimensions);
  const names = resolveSourceNames(cfg, sourceNames);
  const compiled = compileMultiJoinMeasures(parsed.measures, names);
  const dimKeys = dimensions
    .map(dimOutputKey)
    .filter((k, i, arr) => k !== '' && arr.indexOf(k) === i);
  if (dimKeys.length === 0) return { columns: [], rows: [] };
  const referenceErrors = collectMultiJoinFormulaReferenceErrors(
    cfg,
    branchShapes.map((shape) => shape.columns),
    names,
    nodeName,
    nodeId,
  );
  if (referenceErrors.length > 0) {
    throw new FormulaReferenceError(referenceErrors[0]!.message, referenceErrors);
  }

  const aggs = branchShapes.map((s, i) => aggregateOneBranch(s, dimensions, compiled.sources, i));
  const mappedDimsPerBranch = dimensions.reduce<string[][]>((acc, d) => {
    const key = dimOutputKey(d);
    d.fields.forEach((f, i) => {
      if (!acc[i]) acc[i] = [];
      if (key && String(f).trim() !== '') acc[i].push(key);
    });
    return acc;
  }, []);

  const keySet = new Set<string>();
  const takeKeysFrom = (rows: Array<Record<string, unknown>>) => {
    for (const r of rows) {
      keySet.add(tupleKey(dimKeys.map((k) => cell(r, k) ?? '')));
    }
  };

  if (parsed.join_strategy === 'left_first') {
    takeKeysFrom(aggs[0]?.rows ?? []);
  } else if (parsed.join_strategy === 'inner') {
    const sets = aggs.map(
      (a) => new Set(a.rows.map((r) => tupleKey(dimKeys.map((k) => cell(r, k) ?? '')))),
    );
    const first = sets[0] ?? new Set<string>();
    for (const k of first) {
      if (sets.every((s) => s.has(k))) keySet.add(k);
    }
  } else {
    for (const a of aggs) takeKeysFrom(a.rows);
  }

  const aggByKey = new Map(compiled.sources.map((s) => [s.key, s]));
  const userOuts = compiled.users
    .map((u) => u.output)
    .filter((k, i, arr) => k && arr.indexOf(k) === i);
  const columns = [...dimKeys, ...userOuts];
  const rows: Array<Record<string, unknown>> = [];
  for (const k of keySet) {
    const base = parseTuple(k, dimKeys);
    for (const src of compiled.sources) {
      const mapped = mappedDimsPerBranch[src.branch_index] ?? [];
      const hits = (aggs[src.branch_index]?.rows ?? []).filter((r) =>
        mapped.length ? matchOnMappedDims(base, r, mapped) : false,
      );
      const hit = hits[0];
      base[src.key] = coalesceMeasure(hit ? cell(hit, src.key) : null, src.aggregate);
    }
    for (const u of compiled.users) {
      if (u.kind !== 'formula') {
        const src = aggByKey.get(u.evalExpr);
        base[u.output] = coalesceMeasure(cell(base, u.evalExpr), src?.aggregate ?? 'sum');
        continue;
      }
      try {
        base[u.output] = evaluateFormula(u.evalExpr, base, { resultType: 'decimal' });
      } catch {
        base[u.output] = 0;
      }
    }
    rows.push(stripInternalKeys(base));
  }
  const kept = parsed.filter_empty_dims ? filterEmptyMultiJoinDimRows(dimKeys, rows) : rows;
  return { columns, rows: kept };
}
