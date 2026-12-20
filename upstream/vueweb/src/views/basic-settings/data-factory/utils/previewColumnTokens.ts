import { type PreviewColumnLabels, displayColumnLabel } from './previewShape';

export type PreviewColumnTokenOpt = {
  code: string;
  name: string;
  fieldCode?: string;
};

/**
 * Map a saved field token (preview key, field_code, or display name) onto the
 * current preview column key. Unmatched tokens are returned as-is.
 */
export function remapPreviewColumnToken(
  token: string,
  columns: string[],
  labels?: PreviewColumnLabels | null,
  opts?: PreviewColumnTokenOpt[],
): string {
  const t = String(token ?? '').trim();
  if (!t) return '';
  if (columns.includes(t)) return t;
  const byLabel = columns.find((c) => displayColumnLabel(c, labels) === t);
  if (byLabel) return byLabel;
  const hit = opts?.find((o) => {
    const code = String(o.code ?? '').trim();
    const name = String(o.name ?? '').trim();
    const fieldCode = String(o.fieldCode ?? '').trim();
    return code === t || name === t || fieldCode === t;
  });
  const hitCode = String(hit?.code ?? '').trim();
  if (hitCode && columns.includes(hitCode)) return hitCode;
  return t;
}

/** Remap a list of saved tokens onto current column keys; drop unmatched; keep order. */
export function remapPreviewColumnTokens(
  tokens: string[],
  columns: string[],
  labels?: PreviewColumnLabels | null,
  opts?: PreviewColumnTokenOpt[],
): string[] {
  const seen = new Set<string>();
  const out: string[] = [];
  for (const raw of tokens) {
    const mapped = remapPreviewColumnToken(raw, columns, labels, opts);
    if (!mapped || !columns.includes(mapped) || seen.has(mapped)) continue;
    seen.add(mapped);
    out.push(mapped);
  }
  return out;
}

/**
 * Restore visible-column checkboxes.
 * - missing / non-array: default all (local UI only)
 * - []: user chose none
 * - nonempty: remap onto current keys; never fall back to all
 */
export function hydrateVisiblePreviewColumns(
  saved: unknown,
  columns: string[],
  labels?: PreviewColumnLabels | null,
  opts?: PreviewColumnTokenOpt[],
): string[] {
  if (!columns.length) return [];
  if (!Array.isArray(saved)) return [...columns];
  if (saved.length === 0) return [];
  return remapPreviewColumnTokens(
    saved.map((x) => String(x)),
    columns,
    labels,
    opts,
  );
}

export type OutputVisibleNormalizeStatus = 'unchanged' | 'explicit_empty' | 'kept' | 'none_matched';

export type OutputVisibleNormalizeResult = {
  status: OutputVisibleNormalizeStatus;
  columns: string[];
};

/** 与发布校验同一句，避免保存、发布、执行对零列各说各话。 */
export const OUTPUT_VISIBLE_NONE_MATCHED_MESSAGE =
  '输出字段无法从上游推导，请检查输入/关联/合并/分组/清洗/筛选与输出可见列';

/**
 * 保存用。非数组保持未配置；显式 [] 保持空选择；非空列表复用预览求交。
 * 非空列表一个都对不上时是 none_matched，不能写成 [] 再当成全选。
 */
export function normalizeOutputVisibleFieldsForSave(
  saved: unknown,
  columns: string[],
  labels?: PreviewColumnLabels | null,
  opts?: PreviewColumnTokenOpt[],
): OutputVisibleNormalizeResult {
  if (!Array.isArray(saved)) {
    return { status: 'unchanged', columns: [] };
  }
  if (saved.length === 0) {
    return { status: 'explicit_empty', columns: [] };
  }
  const kept = hydrateVisiblePreviewColumns(saved, columns, labels, opts);
  if (kept.length === 0) {
    return { status: 'none_matched', columns: [] };
  }
  return { status: 'kept', columns: kept };
}

const FORMULA_BRACKET_RE = /\[[^\]]+\]/g;

function unwrapFormulaBracket(token: string): string {
  const t = String(token ?? '').trim();
  if (t.startsWith('[') && t.endsWith(']') && t.length >= 2) {
    return t.slice(1, -1).trim();
  }
  return t;
}

function wrapFormulaBracket(inner: string): string {
  return `[${inner}]`;
}

/**
 * Map a formula `[...]` inner value onto a persist preview key.
 * Known keys stay keys. A display label maps only when it uniquely matches one key.
 * Duplicate labels are left unchanged (FORMULA-DUPLICATE-LABEL-RISK) — never first-match.
 */
export function persistFormulaBracketInner(
  inner: string,
  tokenLabels?: Record<string, string> | null,
): string {
  const t = String(inner ?? '').trim();
  if (!t) return t;
  const labels = tokenLabels ?? {};
  if (Object.hasOwn(labels, t)) return t;
  const hits: string[] = [];
  for (const [key, label] of Object.entries(labels)) {
    if (label === t) hits.push(key);
  }
  if (hits.length === 1) return hits[0]!;
  return t;
}

/** Visible chip text for a persist key or typed inner value. */
export function displayFormulaBracketInner(
  inner: string,
  tokenLabels?: Record<string, string> | null,
): string {
  const persistInner = persistFormulaBracketInner(inner, tokenLabels);
  const label = tokenLabels?.[persistInner];
  if (typeof label === 'string' && label.trim() !== '') return label.trim();
  return persistInner;
}

export function formulaBracketChip(
  innerOrBracket: string,
  tokenLabels?: Record<string, string> | null,
): { persistToken: string; displayText: string } {
  const inner = unwrapFormulaBracket(innerOrBracket);
  const persistInner = persistFormulaBracketInner(inner, tokenLabels);
  const displayInner = displayFormulaBracketInner(persistInner, tokenLabels);
  return {
    persistToken: wrapFormulaBracket(persistInner),
    displayText: wrapFormulaBracket(displayInner),
  };
}

/** Rewrite `[label]` → `[previewKey]` when the label is unique. Duplicate labels stay as-is. */
export function rewriteFormulaBracketsForPersist(
  expression: string,
  tokenLabels?: Record<string, string> | null,
): string {
  return String(expression ?? '').replace(FORMULA_BRACKET_RE, (m) => {
    return wrapFormulaBracket(persistFormulaBracketInner(unwrapFormulaBracket(m), tokenLabels));
  });
}

/** Rewrite persist keys to display labels for the formula editor / copy clipboard. */
export function rewriteFormulaBracketsForDisplay(
  expression: string,
  tokenLabels?: Record<string, string> | null,
): string {
  return String(expression ?? '').replace(FORMULA_BRACKET_RE, (m) => {
    return wrapFormulaBracket(displayFormulaBracketInner(unwrapFormulaBracket(m), tokenLabels));
  });
}

export type FormulaBracketClass =
  | { ok: true; key: string }
  | { ok: false; reason: 'missing' | 'ambiguous' };

/** Same rule as PHP CleanFormulaReferenceValidator::classify. Exact key wins; a label must map to one key. */
export function classifyFormulaBracket(
  inner: string,
  keys: string[],
  labels: Record<string, string> = {},
): FormulaBracketClass {
  const token = String(inner ?? '').trim();
  const keySet = new Set(keys.map((key) => String(key).trim()).filter(Boolean));
  if (token && keySet.has(token)) return { ok: true, key: token };
  const hits: string[] = [];
  for (const [key, label] of Object.entries(labels)) {
    const trimmed = key.trim();
    if (!trimmed || !keySet.has(trimmed)) continue;
    if (String(label).trim() === token) hits.push(trimmed);
  }
  const unique = [...new Set(hits)];
  if (unique.length === 1) return { ok: true, key: unique[0]! };
  if (unique.length > 1) return { ok: false, reason: 'ambiguous' };
  return { ok: false, reason: 'missing' };
}

export function extractFormulaBracketInners(expression: string): string[] {
  const out: string[] = [];
  const re = new RegExp(FORMULA_BRACKET_RE.source, 'g');
  let match: RegExpExecArray | null;
  while ((match = re.exec(String(expression ?? ''))) !== null) {
    const inner = match[0].slice(1, -1).trim();
    if (inner) out.push(inner);
  }
  return out;
}

export type FormulaReferenceIssue = {
  nodeId: string;
  nodeName: string;
  formulaField: string;
  invalidField: string;
  message: string;
};

export class FormulaReferenceError extends Error {
  readonly errors: FormulaReferenceIssue[];

  constructor(message: string, errors: FormulaReferenceIssue[] = []) {
    super(message);
    this.name = 'FormulaReferenceError';
    this.errors = errors;
  }
}

function formulaReferenceIssue(
  nodeName: string,
  nodeId: string,
  formulaField: string,
  invalidField: string,
  reason: 'missing' | 'ambiguous',
): FormulaReferenceIssue {
  const why =
    reason === 'ambiguous'
      ? '该名称在当前节点匹配到多个字段，不能按名称引用。'
      : '该字段不存在于当前节点可访问的上游字段集合中。请检查字段是否已删除、重命名或未被选择。';
  const message = `数据工厂公式引用错误：\n\n节点：${nodeName}\n公式字段：${formulaField}\n无效字段：${invalidField}\n\n${why}`;
  return { nodeId, nodeName, formulaField, invalidField, message };
}

export function formulaReferenceIssuesForExpression(
  expression: string,
  keys: string[],
  labels: Record<string, string>,
  nodeName: string,
  nodeId: string,
  formulaField: string,
): FormulaReferenceIssue[] {
  const issues: FormulaReferenceIssue[] = [];
  for (const inner of extractFormulaBracketInners(expression)) {
    const classified = classifyFormulaBracket(inner, keys, labels);
    if (classified.ok) continue;
    issues.push(formulaReferenceIssue(nodeName, nodeId, formulaField, inner, classified.reason));
  }
  return issues;
}

export function formulaReferenceIssuesForToken(
  token: string,
  keys: string[],
  labels: Record<string, string>,
  nodeName: string,
  nodeId: string,
  formulaField: string,
): FormulaReferenceIssue[] {
  const brackets = extractFormulaBracketInners(token);
  if (brackets.length > 0) {
    return formulaReferenceIssuesForExpression(token, keys, labels, nodeName, nodeId, formulaField);
  }
  const classified = classifyFormulaBracket(token, keys, labels);
  if (classified.ok) return [];
  return [formulaReferenceIssue(nodeName, nodeId, formulaField, token.trim(), classified.reason)];
}
