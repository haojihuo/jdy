/**
 * 清洗节点：前端预览构建（与 PHP {@see CleanNodeResultBuilder} 语义对齐）。
 */
import type {
  CleanFilters,
  CleanFormulaField,
  CleanNodeConfig,
  CleanSelectedField,
} from '../types/cleanNode';
import { applyDerivedFormulaColumns } from './cleanDerivedColumns';
import { filterTreeMatches, hasEffectiveFilter, normalizeFiltersInput } from './filterTree';
import { parseNumericish } from './formulaNumericParse';
import { pinyinHeadCharLite } from './pinyinInitialLite';
import {
  FormulaReferenceError,
  type FormulaReferenceIssue,
  formulaReferenceIssuesForExpression,
  formulaReferenceIssuesForToken,
  rewriteFormulaBracketsForPersist,
} from './previewColumnTokens';

function normalizeFilters(raw: unknown, legacy: unknown): CleanFilters {
  return normalizeFiltersInput(raw, legacy);
}

/** 将任意画布 config 片段归一为清洗结构 */
export function normalizeCleanConfig(config: Record<string, unknown>): CleanNodeConfig {
  const clean = config.clean_rules ?? config.cleanRules;
  const merged =
    clean && typeof clean === 'object' && !Array.isArray(clean)
      ? { ...config, ...(clean as Record<string, unknown>) }
      : { ...config };

  const selRaw = merged.selected_fields ?? merged.selectedFields;
  const selected_fields: CleanSelectedField[] = [];
  if (Array.isArray(selRaw)) {
    for (const row of selRaw) {
      if (!row || typeof row !== 'object') continue;
      const o = row as Record<string, unknown>;
      let field_code = String(o.field_code ?? o.fieldCode ?? '').trim();
      let name = String(o.name ?? o.field_name ?? o.fieldName ?? '').trim();
      const type =
        String(o.type ?? o.field_type ?? o.fieldType ?? 'string')
          .toLowerCase()
          .trim() || 'string';
      let enabled: boolean;
      if (typeof o.enabled === 'boolean') {
        enabled = o.enabled;
      } else if (typeof o.is_enabled === 'boolean') {
        enabled = o.is_enabled;
      } else {
        enabled = true;
      }
      let source_column = String(
        o.source_column ??
          o.sourceColumn ??
          o.original_field_name ??
          o.originalFieldName ??
          o.original_name ??
          '',
      ).trim();
      if (source_column === '' && name !== '') source_column = name;
      if (field_code === '' && name !== '') field_code = name;
      if (name === '' && field_code !== '') name = field_code;
      if (field_code === '' && name === '') continue;
      const sort_order = parseOptionalSortOrder(o.sort_order ?? o.sortOrder);
      selected_fields.push({
        field_code,
        name,
        type,
        enabled,
        source_column: source_column || name,
        ...(sort_order !== undefined ? { sort_order } : {}),
      });
    }
  }

  const formRaw = merged.formula_fields ?? merged.formulaFields;
  const formula_fields: CleanFormulaField[] = [];
  if (Array.isArray(formRaw)) {
    for (const row of formRaw) {
      if (!row || typeof row !== 'object') continue;
      const o = row as Record<string, unknown>;
      const name = String(o.name ?? o.field_name ?? '').trim();
      const expression = String(o.expression ?? o.expr ?? '').trim();
      const type =
        String(o.type ?? 'string')
          .toLowerCase()
          .trim() || 'string';
      const remark = String(o.remark ?? o.note ?? '').trim();
      const defaultValue = String(o.default_value ?? o.defaultValue ?? '').trim();
      let calcKind = String(o.calc_kind ?? o.calcKind ?? 'formula')
        .toLowerCase()
        .trim();
      if (calcKind !== 'rank' && calcKind !== 'cumulative') calcKind = 'formula';
      const sourceField = String(o.source_field ?? o.sourceField ?? '').trim();
      if (name === '') continue;
      if (calcKind === 'formula' && expression === '') continue;
      if (
        (calcKind === 'rank' || calcKind === 'cumulative') &&
        sourceField === '' &&
        expression === ''
      )
        continue;
      const rowOut: CleanFormulaField = {
        name,
        type,
        expression: expression !== '' ? expression : sourceField,
        calc_kind: calcKind as CleanFormulaField['calc_kind'],
      };
      if (sourceField !== '') rowOut.source_field = sourceField;
      if (remark !== '') rowOut.remark = remark;
      if (defaultValue !== '') rowOut.default_value = defaultValue;
      else if (calcKind === 'formula' && type === 'string' && isPlainTextLiteral(expression))
        rowOut.default_value = expression;
      const sort_order = parseOptionalSortOrder(o.sort_order ?? o.sortOrder);
      if (sort_order !== undefined) rowOut.sort_order = sort_order;
      formula_fields.push(rowOut);
    }
  }

  const filters = normalizeFilters(
    merged.filters,
    merged.filter_conditions_json ?? merged.filterConditions,
  );

  return applyDefaultCleanSortOrders({ selected_fields, formula_fields, filters });
}

function parseOptionalSortOrder(raw: unknown): number | undefined {
  if (typeof raw === 'number' && Number.isFinite(raw)) return raw;
  if (typeof raw === 'string' && raw.trim() !== '') {
    const n = Number(raw);
    if (Number.isFinite(n)) return n;
  }
  return undefined;
}

export type CleanTableItem =
  | { kind: 'source'; field: CleanSelectedField; sourceIndex: number }
  | { kind: 'formula'; field: CleanFormulaField; formulaIndex: number };

/** 旧配置无 sort_order：来源列 0..n-1，公式列接在后面。 */
export function applyDefaultCleanSortOrders(norm: CleanNodeConfig): CleanNodeConfig {
  const selected_fields = norm.selected_fields.map((f, i) => ({
    ...f,
    sort_order:
      typeof f.sort_order === 'number' && Number.isFinite(f.sort_order) ? f.sort_order : i,
  }));
  const n = selected_fields.length;
  const formula_fields = norm.formula_fields.map((f, i) => ({
    ...f,
    sort_order:
      typeof f.sort_order === 'number' && Number.isFinite(f.sort_order) ? f.sort_order : n + i,
  }));
  return { ...norm, selected_fields, formula_fields };
}

export function listCleanTableItems(norm: CleanNodeConfig): CleanTableItem[] {
  const filled = applyDefaultCleanSortOrders(norm);
  const items: Array<CleanTableItem & { order: number; tie: number }> = [];
  filled.selected_fields.forEach((field, i) => {
    items.push({ kind: 'source', field, sourceIndex: i, order: field.sort_order ?? i, tie: i });
  });
  filled.formula_fields.forEach((field, i) => {
    items.push({
      kind: 'formula',
      field,
      formulaIndex: i,
      order: field.sort_order ?? filled.selected_fields.length + i,
      tie: 10_000 + i,
    });
  });
  items.sort((a, b) => a.order - b.order || a.tie - b.tie);
  return items.map(({ order: _o, tie: _t, ...it }) => it);
}

/** 输出列：启用的来源列 + 全部公式，按 sort_order。 */
export function listCleanOutputItems(norm: CleanNodeConfig): CleanTableItem[] {
  return listCleanTableItems(norm).filter((it) => it.kind === 'formula' || it.field.enabled);
}

export function nextCleanSortOrder(norm: CleanNodeConfig): number {
  let max = -1;
  for (const f of norm.selected_fields) {
    if (typeof f.sort_order === 'number' && f.sort_order > max) max = f.sort_order;
  }
  for (const f of norm.formula_fields) {
    if (typeof f.sort_order === 'number' && f.sort_order > max) max = f.sort_order;
  }
  if (max >= 0) return max + 1;
  return norm.selected_fields.length + norm.formula_fields.length;
}

export function rewriteCleanSortOrders(items: CleanTableItem[]): {
  selected_fields: CleanSelectedField[];
  formula_fields: CleanFormulaField[];
} {
  const selected_fields: CleanSelectedField[] = [];
  const formula_fields: CleanFormulaField[] = [];
  items.forEach((it, i) => {
    if (it.kind === 'source') selected_fields.push({ ...it.field, sort_order: i });
    else formula_fields.push({ ...it.field, sort_order: i });
  });
  return { selected_fields, formula_fields };
}

export function isPassthroughCleanConfig(norm: CleanNodeConfig): boolean {
  if (norm.formula_fields.length > 0) return false;
  if (hasEffectiveFilter(norm.filters)) return false;
  if (norm.selected_fields.length === 0) return true;
  for (const f of norm.selected_fields) {
    if (!f.enabled) return false;
    if (f.type !== 'string') return false;
    if (f.name !== f.source_column) return false;
  }
  return true;
}

function castValue(value: unknown, type: string): unknown {
  const t = type.toLowerCase().trim();
  if (value === null || value === undefined) return null;
  switch (t) {
    case 'int':
    case 'integer': {
      if (typeof value === 'boolean') return value ? 1 : 0;
      const n = Number(value);
      return Number.isFinite(n) ? Math.round(n) : null;
    }
    case 'decimal':
    case 'float':
    case 'double':
    case 'number':
    case 'numeric': {
      const n = Number(value);
      return Number.isFinite(n) ? n : null;
    }
    case 'bool':
    case 'boolean':
      if (typeof value === 'boolean') return value;
      if (typeof value === 'number') return value !== 0;
      return ['1', 'true', 'yes', 'y', 'on'].includes(String(value).toLowerCase().trim());
    case 'date': {
      const s = String(value).trim();
      if (!s) return null;
      const ts = Date.parse(s);
      if (!Number.isNaN(ts)) {
        const d = new Date(ts);
        return d.toISOString().slice(0, 10);
      }
      return s;
    }
    case 'datetime':
    case 'timestamp': {
      const s = String(value).trim();
      if (!s) return null;
      const ts = Date.parse(s);
      return Number.isNaN(ts) ? s : new Date(ts).toISOString().slice(0, 19).replace('T', ' ');
    }
    case 'array': {
      if (Array.isArray(value)) return value;
      const s = String(value).trim();
      if (!s) return [];
      try {
        const j = JSON.parse(s) as unknown;
        if (Array.isArray(j)) return j;
      } catch {
        /* ignore */
      }
      return s
        .split(',')
        .map((x) => x.trim())
        .filter(Boolean);
    }
    case 'json':
      if (typeof value === 'string') {
        try {
          JSON.parse(value);
          return value;
        } catch {
          return JSON.stringify(value);
        }
      }
      return JSON.stringify(value);
    default:
      if (typeof value === 'object') return JSON.stringify(value);
      return String(value);
  }
}

function rowGet(row: Record<string, unknown>, field: string): unknown {
  const f = field.trim();
  if (f === '') return null;
  if (Object.hasOwn(row, f)) return row[f];
  for (const k of Object.keys(row)) {
    if (String(k) === f) return row[k];
  }
  return null;
}

/** 无字段引用与函数调用的纯文本公式（如「应付合同付款」），按字面量求值 */
function isPlainTextLiteral(expr: string): boolean {
  const t = expr.trim();
  if (t === '') return false;
  if (t[0] === "'" || t[0] === '"') return true;
  if (/\[[^\]]+\]/.test(t)) return false;
  if (/[A-Za-z_\u4E00-\u9FFF][\w\u4E00-\u9FFF]*\s*\(/u.test(t)) return false;
  if (/^[\d.+\-*\/()\s]+$/.test(t)) return false;
  return true;
}

function numberToken(f: number): string {
  if (!Number.isFinite(f)) return '0';
  const s = f.toFixed(12).replace(/\.?0+$/, '');
  return s === '' || s === '-' ? '0' : s;
}

function parseAddSub(s: string, i: { pos: number }): number {
  let v = parseMulDiv(s, i);
  while (i.pos < s.length) {
    const op = s[i.pos];
    if (op !== '+' && op !== '-') break;
    i.pos++;
    const r = parseMulDiv(s, i);
    v = op === '+' ? v + r : v - r;
  }
  return v;
}

function parseMulDiv(s: string, i: { pos: number }): number {
  let v = parseUnary(s, i);
  while (i.pos < s.length) {
    const op = s[i.pos];
    if (op !== '*' && op !== '/') break;
    i.pos++;
    const r = parseUnary(s, i);
    v = op === '*' ? v * r : r !== 0 ? v / r : 0;
  }
  return v;
}

function parseUnary(s: string, i: { pos: number }): number {
  if (i.pos < s.length && s[i.pos] === '-') {
    i.pos++;
    return -parseUnary(s, i);
  }
  if (i.pos < s.length && s[i.pos] === '+') {
    i.pos++;
    return parseUnary(s, i);
  }
  return parsePrimary(s, i);
}

function parsePrimary(s: string, i: { pos: number }): number {
  if (i.pos >= s.length) return 0;
  if (s[i.pos] === '(') {
    i.pos++;
    const v = parseAddSub(s, i);
    if (i.pos < s.length && s[i.pos] === ')') i.pos++;
    return v;
  }
  const start = i.pos;
  while (i.pos < s.length && /[0-9.]/.test(s[i.pos])) i.pos++;
  if (start === i.pos) return 0;
  return Number(s.slice(start, i.pos)) || 0;
}

function evalNumeric(expr: string, row: Record<string, unknown>): number {
  let e = expr
    .trim()
    .replace(/\[\s*([^\]]+?)\s*\]/g, (_, name: string) =>
      numberToken(toNumberish(rowGet(row, name.trim()))),
    );
  e = e.replace(/\s+/g, '');
  if (e === '' || !/^[0-9+\-*\/().]+$/.test(e)) return 0;
  const i = { pos: 0 };
  const v = parseAddSub(e, i);
  return i.pos < e.length ? 0 : v;
}

/** 数字参数：里面有函数时按完整公式算，如 INT(SUM([甲],1)/3)；没有函数的算法不变 */
function evalNumericArg(expr: string, row: Record<string, unknown>): number {
  return /[A-Za-z_]\w*\(/.test(expr.replace(/\[[^\]]*\]/g, ''))
    ? evaluateNumericExpr(expr, row)
    : evalNumeric(expr, row);
}

/** 最外层（引号、[字段]、括号里面都不算）有没有函数、有没有比较；& 不分层 */
function scanFormula(s: string): { call: boolean; compare: boolean; ampersand: boolean } {
  const found = { call: false, compare: false, ampersand: false };
  let depth = 0;
  for (let i = 0; i < s.length; i++) {
    const c = s[i];
    if (c === "'" || c === '"') {
      for (i++; i < s.length && !(s[i] === c && s[i - 1] !== '\\'); i++);
    } else if (c === '[') {
      const close = s.indexOf(']', i);
      if (close > 0) i = close;
    } else if (c === '(') {
      if (depth === 0 && i > 0 && /\w/.test(s[i - 1])) found.call = true;
      depth++;
    } else if (c === ')') depth = Math.max(0, depth - 1);
    else if (c === '&') found.ampersand = true;
    else if (depth === 0 && (c === '>' || c === '<' || c === '=')) found.compare = true;
  }
  return found;
}

/** 有函数参与的比较，如 SUM([甲],1)>3：当结果用时是「是 / 否」 */
function isCallComparison(t: string): boolean {
  if (!['>', '<', '='].some((op) => findTopLevelOp(t, op) !== null)) return false;
  const found = scanFormula(t);
  return found.call && found.compare;
}

/** 刚算过的开头那个函数，紧接着算整段时直接用，不重复算 */
let leading: { text: string; row: Record<string, unknown>; value: unknown } | null = null;

/**
 * 以函数开头、后面还接着东西的一段，如 ROUND([甲]/3,0)+1、SUM([甲],1)>3：要整段一起算，不能只算开头那个函数。
 * 开头的函数算出来是文字或日期（不是数字）时，加减乘除没有意义，仍按原来的办法处理。
 */
function continuesAfterCall(t: string, row: Record<string, unknown>): boolean {
  if (!/^[A-Za-z_]\w*\(/.test(t)) return false;
  if (isCallComparison(t)) return true;
  const follows = (ops: string) => {
    const at = findLastTopLevelBinaryChar(t, ops);
    return at !== null && at < t.length - 1;
  };
  if (!follows('+-') && !follows('*/')) return false;
  let depth = 0;
  let end = t.indexOf('(');
  for (; end < t.length; end++) {
    if (t[end] === '(') depth++;
    else if (t[end] === ')' && --depth === 0) break;
  }
  const text = t.slice(0, end + 1);
  const value = evaluateFormulaAtomic(text, row);
  if (typeof value === 'string' && value.trim() !== '' && !isNumberText(value)) return false;
  leading = { text, row, value };
  return true;
}

function isNumberText(value: string): boolean {
  const s = value.trim().replace(/,/g, '');
  return Number.isFinite(Number(s.replace(/\s*[%％]$/, '') || 'x'));
}

function balancedInner(expr: string, funcName: string): string {
  const start = expr.toUpperCase().indexOf(funcName.toUpperCase());
  if (start < 0) return '';
  const open = start + funcName.length;
  if (open >= expr.length || expr[open] !== '(') return '';
  let depth = 0;
  for (let i = open; i < expr.length; i++) {
    const c = expr[i];
    if (c === '(') depth++;
    else if (c === ')') {
      depth--;
      if (depth === 0) return expr.slice(open + 1, i);
    }
  }
  return '';
}

function splitTopLevelComma(inner: string): string[] {
  const parts: string[] = [];
  let buf = '';
  let depth = 0;
  let inQuote: string | null = null;
  for (let i = 0; i < inner.length; i++) {
    const ch = inner[i];
    if (inQuote) {
      buf += ch;
      if (ch === inQuote && (i === 0 || inner[i - 1] !== '\\')) inQuote = null;
      continue;
    }
    if ((ch === "'" || ch === '"') && (i === 0 || inner[i - 1] !== '\\')) {
      inQuote = ch;
      buf += ch;
      continue;
    }
    if (ch === '(') {
      depth++;
      buf += ch;
      continue;
    }
    if (ch === ')') {
      depth = Math.max(0, depth - 1);
      buf += ch;
      continue;
    }
    if (ch === ',' && depth === 0) {
      parts.push(buf);
      buf = '';
      continue;
    }
    buf += ch;
  }
  if (buf !== '') parts.push(buf);
  return parts;
}

function stripQuotes(t: string): string {
  const q = t[0];
  if ((q === "'" || q === '"') && t.length >= 2 && t.endsWith(q)) return t.slice(1, -1);
  return t;
}

function findTopLevelOp(s: string, op: string): number | null {
  let depth = 0;
  let inQuote: string | null = null;
  for (let i = 0; i <= s.length - op.length; i++) {
    const ch = s[i];
    if (inQuote) {
      if (ch === inQuote && (i === 0 || s[i - 1] !== '\\')) inQuote = null;
      continue;
    }
    if (ch === "'" || ch === '"') {
      inQuote = ch;
      continue;
    }
    if (ch === '(') {
      depth++;
      continue;
    }
    if (ch === ')') {
      depth = Math.max(0, depth - 1);
      continue;
    }
    if (depth === 0 && s.slice(i, i + op.length) === op) return i;
  }
  return null;
}

function looseEq(a: unknown, b: unknown): boolean {
  if (a == null && b == null) return true;
  if (a == null || b == null) return false;
  if (typeof a === 'number' && typeof b === 'number') return Math.abs(a - b) < 1e-9;
  if (typeof a === 'number' && !Number.isNaN(Number(b))) return Math.abs(a - Number(b)) < 1e-9;
  return String(a).trim() === String(b).trim();
}

function cmpNumPair(a: unknown, b: unknown): number {
  const fa = typeof a === 'number' ? a : Number(String(a).trim());
  const fb = typeof b === 'number' ? b : Number(String(b).trim());
  if (Number.isFinite(fa) && Number.isFinite(fb)) {
    if (fa < fb) return -1;
    if (fa > fb) return 1;
    return 0;
  }
  return String(a).localeCompare(String(b));
}

function operandValue(expr: string, row: Record<string, unknown>): unknown {
  const e = expr.trim();
  if (e === '') return null;
  if (/^\[[^\]]+\]$/.test(e)) return rowGet(row, e.slice(1, -1).trim());
  if (isFinite(Number(e)) && e !== '') return Number(e);
  if (e[0] === "'" || e[0] === '"') return stripQuotes(e);
  return evaluateWithArithmetic(e, row);
}

function isTruthy(v: unknown): boolean {
  if (v == null) return false;
  if (typeof v === 'boolean') return v;
  if (typeof v === 'number') return Math.abs(v) > 1e-12;
  if (typeof v === 'string') {
    const s = v.trim();
    return s !== '' && s.toLowerCase() !== 'false' && s !== '0';
  }
  return true;
}

function evalConditionOrNumeric(cond: string, row: Record<string, unknown>): boolean {
  const c = cond.trim();
  // == 必须写在单个 = 前面，否则 100==100 只会吃掉第一个 =，右边剩下 =100，算术解析成 0。
  for (const op of ['>=', '<=', '!=', '<>', '==', '=', '>', '<'] as const) {
    const pos = findTopLevelOp(c, op);
    if (pos != null) {
      const l = c.slice(0, pos).trim();
      const r = c.slice(pos + op.length).trim();
      const lv = operandValue(l, row);
      const rv = operandValue(r, row);
      let o: string = op;
      if (op === '<>') o = '!=';
      else if (op === '==') o = '=';
      switch (o) {
        case '=':
          return looseEq(lv, rv);
        case '!=':
          return !looseEq(lv, rv);
        case '>':
          return cmpNumPair(lv, rv) > 0;
        case '>=':
          return cmpNumPair(lv, rv) >= 0;
        case '<':
          return cmpNumPair(lv, rv) < 0;
        case '<=':
          return cmpNumPair(lv, rv) <= 0;
        default:
          return false;
      }
    }
  }
  return isTruthy(evaluateWithArithmetic(c, row));
}

function evalIfs(expr: string, row: Record<string, unknown>): unknown {
  const inner = balancedInner(expr, 'IFS');
  const parts = splitTopLevelComma(inner);
  if (parts.length < 2 || parts.length % 2 !== 0) return null;
  for (let i = 0; i + 1 < parts.length; i += 2) {
    if (evalConditionOrNumeric(parts[i].trim(), row)) return evalGeneric(parts[i + 1].trim(), row);
  }
  return null;
}

function evalAnd(expr: string, row: Record<string, unknown>): boolean {
  const inner = balancedInner(expr, 'AND');
  const parts = splitTopLevelComma(inner);
  if (parts.length === 0) return false;
  for (const p of parts) {
    if (!evalConditionOrNumeric(p.trim(), row)) return false;
  }
  return true;
}

function evalOr(expr: string, row: Record<string, unknown>): boolean {
  const inner = balancedInner(expr, 'OR');
  const parts = splitTopLevelComma(inner);
  for (const p of parts) {
    if (evalConditionOrNumeric(p.trim(), row)) return true;
  }
  return false;
}

function evalXor(expr: string, row: Record<string, unknown>): boolean {
  const inner = balancedInner(expr, 'XOR');
  const parts = splitTopLevelComma(inner);
  let n = 0;
  for (const p of parts) {
    if (evalConditionOrNumeric(p.trim(), row)) n++;
  }
  return n % 2 === 1;
}

function evalNot(expr: string, row: Record<string, unknown>): boolean {
  const inner = balancedInner(expr, 'NOT');
  return !evalConditionOrNumeric(inner.trim(), row);
}

function isLogicEmptyValue(v: unknown): boolean {
  if (v === null || v === undefined) return true;
  if (Array.isArray(v)) return v.length === 0;
  if (typeof v === 'number') return Number.isNaN(v);
  if (typeof v === 'string') return v.trim() === '';
  return false;
}

function evalHasEmptyText(expr: string, row: Record<string, unknown>): boolean {
  const inner = balancedInner(expr, 'HASEMPTYTEXT').trim();
  if (!inner) return false;
  const v = evalGeneric(inner, row);
  let arr: unknown[] | null = null;
  if (Array.isArray(v)) arr = v;
  else if (typeof v === 'string') {
    try {
      const j = JSON.parse(v) as unknown;
      if (Array.isArray(j)) arr = j;
    } catch {
      return false;
    }
  }
  if (!arr) return false;
  return arr.some((x) => String(x ?? '').trim() === '');
}

function evalTimeCompare(expr: string, row: Record<string, unknown>): boolean {
  const parts = splitTopLevelComma(balancedInner(expr, 'TIMECOMPARE'));
  const a = parseToDate(evalStringy((parts[0] ?? '').trim(), row));
  const b = parseToDate(evalStringy((parts[1] ?? '').trim(), row));
  if (!a || !b) return false;
  return a.getTime() > b.getTime();
}

function evalNumberCompare(expr: string, row: Record<string, unknown>): boolean {
  const parts = splitTopLevelComma(balancedInner(expr, 'NUMBERCOMPARE'));
  const a = evalNumericArg((parts[0] ?? '0').trim(), row);
  const b = evalNumericArg((parts[1] ?? '0').trim(), row);
  return a > b;
}

function evalBinaryLogicCompare(
  expr: string,
  row: Record<string, unknown>,
  fn: string,
  op: 'eq' | 'ne' | 'gt' | 'ge' | 'lt',
): boolean {
  const parts = splitTopLevelComma(balancedInner(expr, fn));
  if (parts.length < 2) return false;
  const l = evalGeneric(parts[0].trim(), row);
  const r = evalGeneric(parts[1].trim(), row);
  const c = cmpNumPair(l, r);
  switch (op) {
    case 'eq':
      return looseEq(l, r);
    case 'ne':
      return !looseEq(l, r);
    case 'gt':
      return c > 0;
    case 'ge':
      return c >= 0;
    case 'lt':
      return c < 0;
    default:
      return false;
  }
}

/** IFS 须先于 IF 分支判断；AND/OR/NOT/XOR/TRUE/FALSE 与标准逻辑函数语义对齐 */
function evalLogicLeading(expr: string, row: Record<string, unknown>): unknown | null {
  const t = expr.trim();
  const up = t.toUpperCase();
  if (up.startsWith('IFS(')) return evalIfs(t, row);
  if (up.startsWith('IF(')) return evalIf(t, row);
  if (up.startsWith('HASEMPTYTEXT(')) return evalHasEmptyText(t, row);
  if (up.startsWith('NUMBERCOMPARE(')) return evalNumberCompare(t, row);
  if (up.startsWith('TIMECOMPARE(')) return evalTimeCompare(t, row);
  if (up.startsWith('ISEMPTY(')) {
    const inner = balancedInner(t, 'ISEMPTY').trim();
    return isLogicEmptyValue(evalLeadingCall(inner, row));
  }
  if (up.startsWith('ISNULL(')) {
    const inner = balancedInner(t, 'ISNULL').trim();
    const v = evalLeadingCall(inner, row);
    return v === null || v === undefined;
  }
  if (up.startsWith('GE(')) return evalBinaryLogicCompare(t, row, 'GE', 'ge');
  if (up.startsWith('GT(')) return evalBinaryLogicCompare(t, row, 'GT', 'gt');
  if (up.startsWith('LT(')) return evalBinaryLogicCompare(t, row, 'LT', 'lt');
  if (up.startsWith('NE(')) return evalBinaryLogicCompare(t, row, 'NE', 'ne');
  if (up.startsWith('EQ(')) return evalBinaryLogicCompare(t, row, 'EQ', 'eq');
  if (up.startsWith('AND(')) return evalAnd(t, row);
  if (up.startsWith('OR(')) return evalOr(t, row);
  if (up.startsWith('XOR(')) return evalXor(t, row);
  if (up.startsWith('NOT(')) return evalNot(t, row);
  if (up.startsWith('TRUE(')) return true;
  if (up.startsWith('FALSE(')) return false;
  return null;
}

/** SPLIT 结果约定为 JSON 数组字符串，供 ARRAYGET 按序号（从 1 起）取值 */
function evalSplitJson(expr: string, row: Record<string, unknown>): string {
  const inner = balancedInner(expr, 'SPLIT');
  const parts = splitTopLevelComma(inner);
  const text = evalStringy((parts[0] ?? '').trim(), row);
  const delim = evalStringy((parts[1] ?? ',').trim(), row);
  const arr = delim === '' ? [text] : text.split(delim);
  return JSON.stringify(arr);
}

function evalArrayGetCell(expr: string, row: Record<string, unknown>): string {
  const inner = balancedInner(expr, 'ARRAYGET');
  const parts = splitTopLevelComma(inner);
  const raw = evalStringy((parts[0] ?? '').trim(), row);
  const idx = Math.max(1, Math.round(evalNumericArg((parts[1] ?? '1').trim(), row)));
  try {
    const j = JSON.parse(raw) as unknown;
    if (Array.isArray(j)) {
      const i = idx - 1;
      return j[i] == null ? '' : String(j[i]);
    }
  } catch {
    /* 非 JSON 时按英文逗号拆分 */
  }
  const arr = raw.split(',');
  return (arr[idx - 1] ?? '').trim();
}

function evalMidExpr(expr: string, row: Record<string, unknown>): string {
  const inner = balancedInner(expr, 'MID');
  const parts = splitTopLevelComma(inner);
  const s = evalStringy((parts[0] ?? '').trim(), row);
  let start = Math.round(evalNumericArg((parts[1] ?? '1').trim(), row));
  const lenPart = parts[2];
  if (start > 0) start -= 1;
  if (start < 0) start = 0;
  if (lenPart === undefined) return s.slice(start);
  const len = Math.max(0, Math.round(evalNumericArg(lenPart.trim(), row)));
  return s.slice(start, start + len);
}

function evalLeftExpr(expr: string, row: Record<string, unknown>): string {
  const parts = splitTopLevelComma(balancedInner(expr, 'LEFT'));
  const s = evalStringy((parts[0] ?? '').trim(), row);
  const n = Math.max(0, Math.round(evalNumericArg((parts[1] ?? '0').trim(), row)));
  const seg = Array.from(s);
  return seg.slice(0, n).join('');
}

function evalRightExpr(expr: string, row: Record<string, unknown>): string {
  const parts = splitTopLevelComma(balancedInner(expr, 'RIGHT'));
  const s = evalStringy((parts[0] ?? '').trim(), row);
  const n = Math.max(0, Math.round(evalNumericArg((parts[1] ?? '0').trim(), row)));
  const seg = Array.from(s);
  return seg.slice(Math.max(0, seg.length - n)).join('');
}

function evalReplaceExpr(expr: string, row: Record<string, unknown>): string {
  const parts = splitTopLevelComma(balancedInner(expr, 'REPLACE'));
  const s = evalStringy((parts[0] ?? '').trim(), row);
  const start1 = Math.max(1, Math.round(evalNumericArg((parts[1] ?? '1').trim(), row)));
  const n = Math.max(0, Math.round(evalNumericArg((parts[2] ?? '0').trim(), row)));
  const newText = evalStringy((parts[3] ?? '').trim(), row);
  const seg = Array.from(s);
  const i0 = start1 - 1;
  return [...seg.slice(0, i0), ...Array.from(newText), ...seg.slice(i0 + n)].join('');
}

function evalReptExpr(expr: string, row: Record<string, unknown>): string {
  const parts = splitTopLevelComma(balancedInner(expr, 'REPT'));
  const s = evalStringy((parts[0] ?? '').trim(), row);
  let n = Math.floor(evalNumericArg((parts[1] ?? '0').trim(), row));
  n = Math.max(0, Math.min(2000, n));
  return s.repeat(n);
}

function evalRmbFormatExpr(expr: string, row: Record<string, unknown>): string {
  const n = evalNumericArg(balancedInner(expr, 'RMBFORMAT'), row);
  try {
    return new Intl.NumberFormat('zh-CN', {
      style: 'currency',
      currency: 'CNY',
      minimumFractionDigits: 2,
      maximumFractionDigits: 2,
    }).format(n);
  } catch {
    return `¥${Number.isFinite(n) ? n.toFixed(2) : '0.00'}`;
  }
}

function evalSearchExpr(expr: string, row: Record<string, unknown>): number {
  const parts = splitTopLevelComma(balancedInner(expr, 'SEARCH'));
  const find = evalStringy((parts[0] ?? '').trim(), row);
  const within = evalStringy((parts[1] ?? '').trim(), row);
  const start1 =
    parts[2] !== undefined ? Math.max(1, Math.round(evalNumericArg(parts[2].trim(), row))) : 1;
  const start0 = start1 - 1;
  const idx = within.toLowerCase().indexOf(find.toLowerCase(), start0);
  return idx < 0 ? 0 : idx + 1;
}

function evalTextFormat(expr: string, row: Record<string, unknown>): string {
  const inner = balancedInner(expr, 'TEXT');
  const parts = splitTopLevelComma(inner);
  const raw = evalStringy((parts[0] ?? '').trim(), row);
  if (parts.length < 2) return raw;
  const fmt = stripQuotes((parts[1] ?? '').trim());
  const n = Number(String(raw).replace(/,/g, '').trim());
  if (fmt === '0' || fmt === '0.') return Number.isFinite(n) ? String(Math.round(n)) : raw;
  if (fmt === '0.00' || fmt === '0.0') return Number.isFinite(n) ? n.toFixed(2) : raw;
  if (fmt.includes('%')) return Number.isFinite(n) ? `${(n * 100).toFixed(0)}%` : raw;
  return raw;
}

function evalTrimExpr(expr: string, row: Record<string, unknown>): string {
  return evalStringy(balancedInner(expr, 'TRIM').trim(), row).replace(/^\s+|\s+$/g, '');
}

function evalUuidExpr(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID();
  }
  return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
    const r = (Math.random() * 16) | 0;
    const v = c === 'x' ? r : (r & 0x3) | 0x8;
    return v.toString(16);
  });
}

function evalValueExpr(expr: string, row: Record<string, unknown>): number {
  const inner = balancedInner(expr, 'VALUE');
  const s = evalStringy(inner.trim(), row).replace(/,/g, '').trim();
  const n = Number(s);
  return Number.isFinite(n) ? n : 0;
}

// --- 日期函数（与 PHP CleanFormulaEvaluator 对齐；TIMESTAMP/DAYBEGIN/DAYEND 为 Unix 秒）---

function pad2(n: number): string {
  return String(n).padStart(2, '0');
}

function formatYmd(d: Date): string {
  return `${d.getFullYear()}-${pad2(d.getMonth() + 1)}-${pad2(d.getDate())}`;
}

function formatYmdHms(d: Date): string {
  return `${formatYmd(d)} ${pad2(d.getHours())}:${pad2(d.getMinutes())}:${pad2(d.getSeconds())}`;
}

/**
 * 只有日期的文字（2026-03-15）按 0 时区认；在西半球会落到前一天，这时改取当地零点。
 * 中国等东半球时区的结果不变。
 */
function dateFromText(text: string): Date | null {
  const ts = Date.parse(text);
  if (Number.isNaN(ts)) return null;
  const d = new Date(ts);
  const m = /^(\d{4})-(\d{2})(?:-(\d{2}))?$/.exec(text);
  if (m && d.getDate() !== Number(m[3] ?? 1)) {
    return new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3] ?? 1));
  }
  return d;
}

/** 解析为本地日历时刻；纯数字：>=1e12 视为毫秒，>=1e9 视为秒 */
function parseToDate(raw: string): Date | null {
  const s = String(raw ?? '').trim();
  if (!s) return null;
  // 支持 Excel 常见「1995/3/20」斜杠日期（与 PHP strtotime 行为对齐）
  if (/^\d{4}\/\d{1,2}\/\d{1,2}/.test(s)) {
    const d = dateFromText(s.replace(/\//g, '-'));
    if (d) return d;
  }
  if (/^-?\d+(\.\d+)?$/.test(s)) {
    const n = Number(s);
    if (!Number.isFinite(n)) return null;
    const a = Math.abs(n);
    if (a >= 1e12) return new Date(Math.round(n));
    if (a >= 1e9 && a < 1e12) return new Date(Math.round(n * 1000));
    return null;
  }
  const normalized = s.includes('T') ? s : s.replace(/^(\d{4}-\d{2}-\d{2})\s+/, '$1T');
  return dateFromText(normalized);
}

// --- EDATE / DATEDIF：只算年月日，和时区无关；与服务端 CellFormula 逐条对应 ---

/** 日期看不懂、月数不是数字这类输入问题。结果一律留空，不得 0；原因交给填表页提示 */
class FormulaInputError extends Error {}

let inputIssues: string[] | null = null;

/** 运行 run，期间公式遇到的输入问题逐条返回（去重） */
export function collectFormulaInputIssues(run: () => void): string[] {
  const outer = inputIssues;
  const issues: string[] = [];
  inputIssues = issues;
  try {
    run();
  } finally {
    inputIssues = outer;
  }
  return [...new Set(issues)];
}

function blankOnInputError<T>(run: () => T): T | '' {
  try {
    return run();
  } catch (error) {
    if (!(error instanceof FormulaInputError)) throw error;
    inputIssues?.push(error.message);
    return '';
  }
}

interface CalendarDate {
  y: number;
  m: number;
  d: number;
  /** HH:mm:ss；输入只有日期时为空 */
  time: string;
}

const CALENDAR_TEXT =
  /^(\d{4})[-/](\d{1,2})[-/](\d{1,2})(?:[T\s]+(\d{1,2}):(\d{1,2})(?::(\d{1,2})(?:\.\d+)?)?)?$/;
const ZONED_TEXT =
  /^\d{4}-\d{2}-\d{2}T(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d(?:\.\d{1,9})?)?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/;

function daysInMonth(y: number, m: number): number {
  return new Date(Date.UTC(y, m, 0)).getUTCDate();
}

/** 空返回 null，看不懂抛 FormulaInputError */
function readCalendarDate(expr: string, row: Record<string, unknown>): CalendarDate | null {
  const s = evalStringy(expr.trim(), row).trim();
  if (!s) return null;
  const bad = new FormulaInputError(`日期「${s.slice(0, 30)}」不对`);
  const m = CALENDAR_TEXT.exec(s);
  if (m) {
    const [y, mo, d] = [Number(m[1]), Number(m[2]), Number(m[3])];
    const [h, i, sec] = [Number(m[4] ?? 0), Number(m[5] ?? 0), Number(m[6] ?? 0)];
    if (y < 1000 || mo < 1 || mo > 12 || d < 1 || d > daysInMonth(y, mo)) throw bad;
    if (h > 23 || i > 59 || sec > 59) throw bad;
    const time = m[4] === undefined ? '' : `${pad2(h)}:${pad2(i)}:${pad2(sec)}`;
    return { y, m: mo, d, time };
  }
  if (ZONED_TEXT.test(s)) {
    if (Number(s.slice(8, 10)) > daysInMonth(Number(s.slice(0, 4)), Number(s.slice(5, 7))))
      throw bad;
  } else if (!/^-?\d+(\.\d+)?$/.test(s)) {
    throw bad;
  }
  const at = parseToDate(s);
  if (!at || !(at.getFullYear() >= 1000 && at.getFullYear() <= 9999)) throw bad;
  return {
    y: at.getFullYear(),
    m: at.getMonth() + 1,
    d: at.getDate(),
    time: `${pad2(at.getHours())}:${pad2(at.getMinutes())}:${pad2(at.getSeconds())}`,
  };
}

/**
 * 月数。没填返回 null，不是数字抛 FormulaInputError。
 * 乘除有一项没填就算没填；加减里没填的当 0，都没填才算没填；IF / IFS 只看选中的那一支。
 */
function evalAmount(expr: string, row: Record<string, unknown>): number | null {
  const t = stripOuterParentheses(expr.trim());
  if (!t) return null;
  const add = findLastTopLevelBinaryChar(t, '+-');
  if (add !== null && t.slice(0, add).trim() && t.slice(add + 1).trim()) {
    const l = evalAmount(t.slice(0, add), row);
    const r = evalAmount(t.slice(add + 1), row);
    if (l === null && r === null) return null;
    return t[add] === '+' ? (l ?? 0) + (r ?? 0) : (l ?? 0) - (r ?? 0);
  }
  if ((t[0] === '-' || t[0] === '+') && t.length > 1) {
    const v = evalAmount(t.slice(1), row);
    return v !== null && t[0] === '-' ? -v : v;
  }
  const mul = findLastTopLevelBinaryChar(t, '*/');
  if (mul !== null && t.slice(0, mul).trim() && t.slice(mul + 1).trim()) {
    const l = evalAmount(t.slice(0, mul), row);
    const r = evalAmount(t.slice(mul + 1), row);
    if (l === null || r === null) return null;
    if (t[mul] === '*') return l * r;
    if (r === 0) throw new FormulaInputError('除数是 0');
    return l / r;
  }
  const up = t.toUpperCase();
  if (up.startsWith('IFS(')) {
    const parts = splitTopLevelComma(balancedInner(t, 'IFS'));
    for (let i = 0; i + 1 < parts.length; i += 2) {
      if (evalConditionOrNumeric(parts[i].trim(), row)) return evalAmount(parts[i + 1], row);
    }
    return null;
  }
  if (up.startsWith('IF(')) {
    const parts = splitTopLevelComma(balancedInner(t, 'IF'));
    return evalAmount(
      (evalConditionOrNumeric((parts[0] ?? '').trim(), row) ? parts[1] : parts[2]) ?? '',
      row,
    );
  }
  const v = evalGeneric(t, row);
  if (isLogicEmptyValue(v)) return null;
  const s = String(v).replace(/,/g, '').trim();
  const n = typeof v === 'number' ? v : Number(s);
  if (!Number.isFinite(n) || (typeof v !== 'number' && !/^[+-]?(\d+(\.\d*)?|\.\d+)$/.test(s))) {
    throw new FormulaInputError(`「${String(v).slice(0, 30)}」不是数字`);
  }
  return n;
}

/** EDATE(日期, 月数)：往后推几个月，目标月没有这一天就取最后一天 */
function evalEdateExpr(expr: string, row: Record<string, unknown>): string {
  return blankOnInputError(() => {
    const parts = splitTopLevelComma(balancedInner(expr, 'EDATE'));
    const from = readCalendarDate(parts[0] ?? '', row);
    const amount = evalAmount(parts[1] ?? '', row);
    if (!from || amount === null) return '';
    // 12*[年数] 这类乘法可能差一点点，先补回来再向零取整
    const months = amount < 0 ? Math.ceil(amount - 1e-9) : Math.floor(amount + 1e-9);
    const total = from.y * 12 + from.m - 1 + months;
    const y = Math.floor(total / 12);
    if (!(y >= 1000 && y <= 9999)) throw new FormulaInputError('推算结果超出范围');
    const m = total - y * 12 + 1;
    const date = `${y}-${pad2(m)}-${pad2(Math.min(from.d, daysInMonth(y, m)))}`;
    return from.time ? `${date} ${from.time}` : date;
  });
}

/** 从 a 到 b 满几个月，和 EDATE 同一套月底规则；b 早于 a 得负数 */
function fullMonths(a: CalendarDate, b: CalendarDate): number {
  const key = (x: CalendarDate) => x.y * 10000 + x.m * 100 + x.d;
  if (key(a) > key(b)) return -fullMonths(b, a);
  const n = (b.y - a.y) * 12 + b.m - a.m;
  return b.d < Math.min(a.d, daysInMonth(b.y, b.m)) ? n - 1 : n;
}

/** DATEDIF(开始, 结束, "D" | "M" | "Y")：相差几天、满几个月、满几年，只看日期 */
function evalDatedifExpr(expr: string, row: Record<string, unknown>): number | '' {
  return blankOnInputError(() => {
    const parts = splitTopLevelComma(balancedInner(expr, 'DATEDIF'));
    const unit = evalStringy((parts[2] ?? '').trim(), row)
      .trim()
      .toUpperCase();
    if (unit !== 'D' && unit !== 'M' && unit !== 'Y') {
      throw new FormulaInputError('DATEDIF 的单位要写 "D"、"M" 或 "Y"');
    }
    const a = readCalendarDate(parts[0] ?? '', row);
    const b = readCalendarDate(parts[1] ?? '', row);
    if (!a || !b) return '';
    if (unit === 'D') {
      return Math.round((Date.UTC(b.y, b.m - 1, b.d) - Date.UTC(a.y, a.m - 1, a.d)) / 86400000);
    }
    const months = fullMonths(a, b);
    // || 0：-0 要当 0
    return (unit === 'Y' ? Math.trunc(months / 12) : months) || 0;
  });
}

function calendarDiffDays(a: Date, b: Date): number {
  const ua = Date.UTC(a.getFullYear(), a.getMonth(), a.getDate());
  const ub = Date.UTC(b.getFullYear(), b.getMonth(), b.getDate());
  return Math.round((ua - ub) / 86400000);
}

function capDay360(d: number): number {
  return d === 31 ? 30 : d;
}

/** Excel DAYS360（US NASD，双参；与欧洲 30E 差异见 Excel 文档） */
function excelDays360US(d1: Date, d2: Date): number {
  const y1 = d1.getFullYear();
  const m1 = d1.getMonth() + 1;
  let day1 = d1.getDate();
  const y2 = d2.getFullYear();
  const m2 = d2.getMonth() + 1;
  let day2 = d2.getDate();
  day1 = capDay360(day1);
  if (day2 === 31) {
    if (day1 === 30 || day1 === 31) day2 = 30;
  } else {
    day2 = capDay360(day2);
  }
  return (y2 - y1) * 360 + (m2 - m1) * 30 + (day2 - day1);
}

function isoWeekNumber(d: Date): number {
  const t = new Date(d.getFullYear(), d.getMonth(), d.getDate());
  const dayNr = (t.getDay() + 6) % 7;
  t.setDate(t.getDate() - dayNr + 3);
  const firstThursday = t.getTime();
  t.setMonth(0, 1);
  if (t.getDay() !== 4) {
    t.setMonth(0, 1 + ((4 - t.getDay() + 7) % 7));
  }
  return 1 + Math.ceil((firstThursday - t.getTime()) / 604800000);
}

/** 简化周序号：含 1 月 1 日的那一周为第 1 周，每周从周日起 */
function simpleWeekNumber(d: Date): number {
  const jan1 = new Date(d.getFullYear(), 0, 1);
  const diff = calendarDiffDays(d, jan1);
  const janDow = jan1.getDay();
  return Math.floor((diff + janDow) / 7) + 1;
}

function dateKeyLocal(d: Date): number {
  return d.getFullYear() * 10000 + (d.getMonth() + 1) * 100 + d.getDate();
}

function parseHolidaySet(third: string, row: Record<string, unknown>): Set<number> {
  const s = evalStringy(third.trim(), row).trim();
  const set = new Set<number>();
  if (!s) return set;
  try {
    const j = JSON.parse(s) as unknown;
    if (Array.isArray(j)) {
      for (const x of j) {
        const dd = parseToDate(String(x ?? ''));
        if (dd) set.add(dateKeyLocal(dd));
      }
      return set;
    }
  } catch {
    /* ignore */
  }
  for (const part of s.split(/[,;|]/)) {
    const dd = parseToDate(part.trim());
    if (dd) set.add(dateKeyLocal(dd));
  }
  return set;
}

function isWeekend(d: Date): boolean {
  const w = d.getDay();
  return w === 0 || w === 6;
}

function isWorkdayDate(d: Date, holidays: Set<number>): boolean {
  return !isWeekend(d) && !holidays.has(dateKeyLocal(d));
}

function addCalendarDays(d: Date, delta: number): Date {
  const x = new Date(
    d.getFullYear(),
    d.getMonth(),
    d.getDate() + delta,
    d.getHours(),
    d.getMinutes(),
    d.getSeconds(),
    d.getMilliseconds(),
  );
  return x;
}

function evalNetworkDaysExpr(expr: string, row: Record<string, unknown>): number {
  const parts = splitTopLevelComma(balancedInner(expr, 'NETWORKDAYS'));
  const d1 = parseToDate(evalStringy((parts[0] ?? '').trim(), row));
  const d2 = parseToDate(evalStringy((parts[1] ?? '').trim(), row));
  if (!d1 || !d2) return 0;
  const holidays = parts[2] !== undefined ? parseHolidaySet(parts[2], row) : new Set<number>();
  const loD = new Date(d1.getFullYear(), d1.getMonth(), d1.getDate());
  const hiD = new Date(d2.getFullYear(), d2.getMonth(), d2.getDate());
  const [lo, hi] = loD <= hiD ? [loD, hiD] : [hiD, loD];
  let n = 0;
  for (let cur = new Date(lo); cur <= hi; cur = addCalendarDays(cur, 1)) {
    if (isWorkdayDate(cur, holidays)) n++;
  }
  return n;
}

function evalWorkdayExpr(expr: string, row: Record<string, unknown>): string {
  const parts = splitTopLevelComma(balancedInner(expr, 'WORKDAY'));
  const start = parseToDate(evalStringy((parts[0] ?? '').trim(), row));
  const num = Math.round(evalNumericArg((parts[1] ?? '0').trim(), row));
  if (!start) return '';
  const holidays = parts[2] !== undefined ? parseHolidaySet(parts[2], row) : new Set<number>();
  let cur = new Date(
    start.getFullYear(),
    start.getMonth(),
    start.getDate(),
    start.getHours(),
    start.getMinutes(),
    start.getSeconds(),
  );
  let remain = Math.abs(num);
  const step = num >= 0 ? 1 : -1;
  if (remain === 0) return formatYmdHms(cur);
  while (remain > 0) {
    cur = addCalendarDays(cur, step);
    if (isWorkdayDate(new Date(cur.getFullYear(), cur.getMonth(), cur.getDate()), holidays))
      remain--;
  }
  return formatYmdHms(cur);
}

function cascadeIntervalDays(expr: string, row: Record<string, unknown>, fn: string): number {
  const inner = balancedInner(expr, fn);
  const parts = splitTopLevelComma(inner);
  let d1: Date | null = null;
  let d2: Date | null = null;
  if (parts.length >= 2) {
    d1 = parseToDate(evalStringy(parts[0].trim(), row));
    d2 = parseToDate(evalStringy(parts[1].trim(), row));
  } else if (parts.length === 1) {
    const raw = evalStringy(parts[0].trim(), row).trim();
    try {
      const o = JSON.parse(raw) as Record<string, unknown>;
      const s0 = o.start ?? o.startDate ?? o.begin ?? o.Start;
      const e0 = o.end ?? o.endDate ?? o.finish ?? o.End;
      d1 = parseToDate(String(s0 ?? ''));
      d2 = parseToDate(String(e0 ?? ''));
    } catch {
      /* ignore */
    }
  }
  if (!d1 || !d2) return 0;
  return Math.abs(calendarDiffDays(d1, d2));
}

/**
 * 时间差函数（TIMEH/TIMEM/TIMES/TIMED）：参数通常为两个日期时间相减。
 * 取括号内表达式，按顶层减号拆分为前后两个日期，返回「前减后」按指定单位换算的整数差值。
 * 不足一个单位时向零取整：2.5 小时为 2，-2.5 小时为 -2，正反方向互为相反数。
 * 若无法解析为两个日期，则退化为按数值求值（视为已是目标单位的计数），同样向零取整。
 */
function truncTimeUnit(n: number): number {
  const truncated = Math.trunc(n);
  // -0.5 分钟截成 -0，展示和保存都应是 0。
  return truncated === 0 ? 0 : truncated;
}

function evalTimeDiffUnit(
  expr: string,
  row: Record<string, unknown>,
  fn: string,
  unitMs: number,
): number {
  const inner = balancedInner(expr, fn).trim();
  const idx = findLastTopLevelBinaryChar(inner, '-');
  if (idx != null) {
    const d1 = parseToDate(evalStringy(inner.slice(0, idx).trim(), row));
    const d2 = parseToDate(evalStringy(inner.slice(idx + 1).trim(), row));
    if (d1 && d2) return truncTimeUnit((d1.getTime() - d2.getTime()) / unitMs);
  }
  const n = evalNumeric(inner, row);
  return Number.isFinite(n) ? truncTimeUnit(n) : 0;
}

/**
 * 日期时间函数。返回 null 表示非此类调用。
 */
function tryEvalDate(expr: string, row: Record<string, unknown>): unknown | null {
  const t = expr.trim();
  const up = t.toUpperCase();
  if (up.startsWith('CASCADEDATEINTERVALV2('))
    return cascadeIntervalDays(t, row, 'CASCADEDATEINTERVALV2');
  if (up.startsWith('CASCADEDATEINTERVAL('))
    return cascadeIntervalDays(t, row, 'CASCADEDATEINTERVAL');
  if (up.startsWith('DATE_FORMAT(')) {
    const inner = balancedInner(t, 'DATE_FORMAT');
    const parts = splitTopLevelComma(inner);
    const raw = evalStringy((parts[0] ?? '').trim(), row);
    const fmt = stripQuotes((parts[1] ?? '').trim());
    const d = parseToDate(raw);
    if (!d) return '';
    const map: Record<string, string> = {
      '%Y': 'Y',
      '%m': 'm',
      '%d': 'd',
      '%H': 'H',
      '%i': 'M',
      '%s': 'S',
    };
    let phpFmt = fmt;
    for (const [k, v] of Object.entries(map)) phpFmt = phpFmt.split(k).join(v);
    return phpFmt
      .replace(/Y/g, () => String(d.getFullYear()))
      .replace(/m/g, () => pad2(d.getMonth() + 1))
      .replace(/d/g, () => pad2(d.getDate()))
      .replace(/H/g, () => pad2(d.getHours()))
      .replace(/M/g, () => pad2(d.getMinutes()))
      .replace(/S/g, () => pad2(d.getSeconds()));
  }
  if (up.startsWith('EDATE(')) return evalEdateExpr(t, row);
  if (up.startsWith('DATEDIF(')) return evalDatedifExpr(t, row);
  if (up.startsWith('DATEDELTA(')) {
    const parts = splitTopLevelComma(balancedInner(t, 'DATEDELTA'));
    const d = parseToDate(evalStringy((parts[0] ?? '').trim(), row));
    if (!d) return '';
    const delta = Math.round(evalNumericArg((parts[1] ?? '0').trim(), row));
    const nd = new Date(d.getTime() + delta * 86400000);
    // 有夏令时的时区按 24 小时加会差出一天，这时按日历加
    const byDay = addCalendarDays(d, delta);
    return formatYmdHms(formatYmd(nd) === formatYmd(byDay) ? nd : byDay);
  }
  if (up.startsWith('DAYBEGIN(')) {
    const d = parseToDate(evalStringy(balancedInner(t, 'DAYBEGIN').trim(), row));
    if (!d) return 0;
    const z = new Date(d.getFullYear(), d.getMonth(), d.getDate(), 0, 0, 0, 0);
    return Math.floor(z.getTime() / 1000);
  }
  if (up.startsWith('DAYEND(')) {
    const d = parseToDate(evalStringy(balancedInner(t, 'DAYEND').trim(), row));
    if (!d) return 0;
    const z = new Date(d.getFullYear(), d.getMonth(), d.getDate(), 23, 59, 59, 0);
    return Math.floor(z.getTime() / 1000);
  }
  if (up.startsWith('DAYS360(')) {
    const parts = splitTopLevelComma(balancedInner(t, 'DAYS360'));
    const a = parseToDate(evalStringy((parts[0] ?? '').trim(), row));
    const b = parseToDate(evalStringy((parts[1] ?? '').trim(), row));
    if (!a || !b) return 0;
    return excelDays360US(a, b);
  }
  if (up.startsWith('NETWORKDAYS(')) return evalNetworkDaysExpr(t, row);
  if (up.startsWith('ISOWEEKNUM(')) {
    const d = parseToDate(evalStringy(balancedInner(t, 'ISOWEEKNUM').trim(), row));
    return d ? isoWeekNumber(d) : 0;
  }
  if (up.startsWith('YEARBEGIN(')) {
    const d = parseToDate(evalStringy(balancedInner(t, 'YEARBEGIN').trim(), row));
    return d ? `${d.getFullYear()}-01-01` : '';
  }
  if (up.startsWith('YEAREND(')) {
    const d = parseToDate(evalStringy(balancedInner(t, 'YEAREND').trim(), row));
    return d ? `${d.getFullYear()}-12-31` : '';
  }
  if (up.startsWith('TIMESTAMP(')) {
    const d = parseToDate(evalStringy(balancedInner(t, 'TIMESTAMP').trim(), row));
    if (!d) return 0;
    return Math.floor(d.getTime() / 1000);
  }
  if (up.startsWith('TIMED(')) return evalTimeDiffUnit(t, row, 'TIMED', 86400000);
  if (up.startsWith('TIMEH(')) return evalTimeDiffUnit(t, row, 'TIMEH', 3600000);
  if (up.startsWith('TIMEM(')) return evalTimeDiffUnit(t, row, 'TIMEM', 60000);
  if (up.startsWith('TIMES(')) return evalTimeDiffUnit(t, row, 'TIMES', 1000);
  if (up.startsWith('SYSTIME(') || up.startsWith('NOW(') || up.startsWith('TODAY(')) {
    const fn = up.startsWith('SYSTIME(') ? 'SYSTIME' : up.startsWith('TODAY(') ? 'TODAY' : 'NOW';
    balancedInner(t, fn);
    return formatYmdHms(new Date());
  }
  if (up.startsWith('WORKDAY(')) return evalWorkdayExpr(t, row);
  if (up.startsWith('WEEKNUM(')) {
    const d = parseToDate(evalStringy(balancedInner(t, 'WEEKNUM').trim(), row));
    return d ? simpleWeekNumber(d) : 0;
  }
  if (up.startsWith('MINUTE(')) {
    const d = parseToDate(evalStringy(balancedInner(t, 'MINUTE').trim(), row));
    return d ? d.getMinutes() : 0;
  }
  if (up.startsWith('SECOND(')) {
    const d = parseToDate(evalStringy(balancedInner(t, 'SECOND').trim(), row));
    return d ? d.getSeconds() : 0;
  }
  if (up.startsWith('DATE(')) {
    const inner = balancedInner(t, 'DATE').trim();
    const d = parseToDate(evalStringy(inner, row));
    return d ? formatYmd(d) : '';
  }
  if (up.startsWith('DAYS(')) {
    const parts = splitTopLevelComma(balancedInner(t, 'DAYS'));
    const a = parseToDate(evalStringy((parts[0] ?? '').trim(), row));
    const b = parseToDate(evalStringy((parts[1] ?? '').trim(), row));
    if (!a || !b) return 0;
    return calendarDiffDays(a, b);
  }
  if (up.startsWith('TIME(')) {
    const parts = splitTopLevelComma(balancedInner(t, 'TIME'));
    const h = Math.floor(evalNumericArg((parts[0] ?? '0').trim(), row));
    const m = Math.floor(evalNumericArg((parts[1] ?? '0').trim(), row));
    const s = Math.floor(evalNumericArg((parts[2] ?? '0').trim(), row));
    const sec = h * 3600 + m * 60 + s;
    return sec / 86400;
  }
  if (up.startsWith('HOUR(')) {
    const d = parseToDate(evalStringy(balancedInner(t, 'HOUR').trim(), row));
    return d ? d.getHours() : 0;
  }
  if (up.startsWith('MONTH(')) return extractDatePart(balancedInner(t, 'MONTH'), row, 'Month');
  if (up.startsWith('YEAR(')) return extractDatePart(balancedInner(t, 'YEAR'), row, 'FullYear');
  if (up.startsWith('DAY(')) return extractDatePart(balancedInner(t, 'DAY'), row, 'Date');
  return null;
}

/**
 * 标准文本函数（与公式目录、PHP CleanFormulaEvaluator 对齐）。
 * 返回 null 表示非此类函数，交由其它分支处理。
 */
function tryEvalText(expr: string, row: Record<string, unknown>): unknown | null {
  const t = expr.trim();
  const up = t.toUpperCase();
  if (up.startsWith('CONCATENATE(')) {
    const inner = balancedInner(t, 'CONCATENATE');
    return splitTopLevelComma(inner)
      .map((p) => evalStringy(p.trim(), row))
      .join('');
  }
  if (up.startsWith('ARRAYGET(')) return evalArrayGetCell(t, row);
  if (up.startsWith('PINYINHEADCHAR('))
    return pinyinHeadCharLite(evalStringy(balancedInner(t, 'PINYINHEADCHAR').trim(), row));
  if (up.startsWith('REPLACE(')) return evalReplaceExpr(t, row);
  if (up.startsWith('REPT(')) return evalReptExpr(t, row);
  if (up.startsWith('RMBFORMAT(')) return evalRmbFormatExpr(t, row);
  if (up.startsWith('SEARCH(')) return evalSearchExpr(t, row);
  if (up.startsWith('SPLIT(')) return evalSplitJson(t, row);
  if (up.startsWith('MID(')) return evalMidExpr(t, row);
  if (up.startsWith('LEFT(')) return evalLeftExpr(t, row);
  if (up.startsWith('RIGHT(')) return evalRightExpr(t, row);
  if (up.startsWith('TEXT(')) return evalTextFormat(t, row);
  if (up.startsWith('TRIM(')) return evalTrimExpr(t, row);
  if (up.startsWith('UUID(')) return evalUuidExpr();
  if (up.startsWith('UPPER('))
    return evalStringy(balancedInner(t, 'UPPER').trim(), row).toUpperCase();
  if (up.startsWith('LOWER('))
    return evalStringy(balancedInner(t, 'LOWER').trim(), row).toLowerCase();
  if (up.startsWith('LENGTH(') || up.startsWith('LEN(')) {
    const fn = up.startsWith('LENGTH(') ? 'LENGTH' : 'LEN';
    const s = evalStringy(balancedInner(t, fn).trim(), row);
    return Array.from(s).length;
  }
  if (up.startsWith('VALUE(')) return evalValueExpr(t, row);
  return null;
}

function evalStringy(expr: string, row: Record<string, unknown>): string {
  const t = expr.trim();
  if (!t) return '';
  if (continuesAfterCall(t, row)) return String(evaluateWithArithmetic(t, row));
  const up = t.toUpperCase();
  if (up.startsWith('CONCAT(')) {
    const inner = balancedInner(t, 'CONCAT');
    return splitTopLevelComma(inner)
      .map((p) => evalStringy(p.trim(), row))
      .join('');
  }
  {
    const lg = evalLogicLeading(t, row);
    if (lg !== null) {
      if (typeof lg === 'boolean') return lg ? 'true' : 'false';
      return String(lg);
    }
  }
  {
    const tx = tryEvalText(t, row);
    if (tx !== null) {
      if (typeof tx === 'boolean') return tx ? 'true' : 'false';
      return String(tx);
    }
  }
  {
    const dt = tryEvalDate(t, row);
    if (dt !== null) {
      if (typeof dt === 'boolean') return dt ? 'true' : 'false';
      return String(dt);
    }
  }
  {
    const mv = evalMathVariadicCall(t, row);
    if (mv !== null) return String(mv);
  }
  if (t[0] === "'" || t[0] === '"') return stripQuotes(t);
  if (up.startsWith('SUBSTRING(')) {
    return evalSubstringExpr(t, row);
  }
  if (/^\[[^\]]+\]$/.test(t)) {
    const v = rowGet(row, t.slice(1, -1).trim());
    return v == null ? '' : String(v);
  }
  if (isFinite(Number(t)) && t.trim() !== '') return String(t);
  return String(evaluateWithArithmetic(t, row));
}

function evalRound(expr: string, row: Record<string, unknown>): number {
  const inner = balancedInner(expr, 'ROUND');
  const parts = splitTopLevelComma(inner);
  const operand = (parts[0] ?? '0').trim();
  const ref = /^\[([^\]]+)\]$/.exec(stripOuterParentheses(operand));
  // 直接引用保留原值精度，避免算术解析器的 12 位格式化提前舍入。
  const x = ref ? toNumberish(rowGet(row, ref[1].trim())) : evaluateNumericExpr(operand, row);
  const n =
    parts[1] !== undefined
      ? Math.max(0, Math.min(20, Math.round(evaluateNumericExpr(parts[1].trim(), row))))
      : 0;
  if (!Number.isFinite(n)) return NaN;
  if (!Number.isFinite(x) || n === 0 || x === 0) return Math.round(x);

  // 用十进制系数判断半值，避免 1.005 * 100 变成 100.49999999999999。
  const [mantissa, exponent = '0'] = Math.abs(x).toString().split('e');
  const [integer, fraction = ''] = mantissa.split('.');
  const discardedPlaces = fraction.length - Number(exponent) - n;
  if (discardedPlaces <= 0) return x;

  const coefficient = BigInt(integer + fraction);
  const divisor = 10n ** BigInt(discardedPlaces);
  const twiceRemainder = (coefficient % divisor) * 2n;
  // 沿用 Math.round 的半值方向：正负半值都向正无穷舍入。
  const increase = twiceRemainder > divisor || (twiceRemainder === divisor && x > 0);
  const rounded = coefficient / divisor + (increase ? 1n : 0n);
  return Number(`${x < 0 ? '-' : ''}${rounded}e-${n}`);
}

/** Excel 风格 MOD：符号与除数一致，避免 JS % 在负数上与表格不一致 */
function excelMod(n: number, d: number): number {
  if (!Number.isFinite(n) || !Number.isFinite(d) || d === 0) return 0;
  return n - d * Math.floor(n / d);
}

function evalNumericVarargs(inner: string, row: Record<string, unknown>): number[] {
  if (!inner.trim()) return [];
  return splitTopLevelComma(inner).map((p) => evaluateNumericExpr(p.trim(), row));
}

function isCountableForCount(v: unknown): boolean {
  if (typeof v === 'number') return Number.isFinite(v);
  const s = String(v ?? '').trim();
  if (s === '') return false;
  return Number.isFinite(Number(s));
}

/** COUNTIF / SUMIF 条件：支持 ">=60"、">0"、"=文本" 等；无运算符则按等于比较 */
function criteriaMatch(
  cell: unknown,
  criteriaDisplay: string,
  row: Record<string, unknown>,
): boolean {
  const c = criteriaDisplay.trim();
  if (c === '') return false;
  const ops = ['>=', '<=', '<>', '!=', '=', '>', '<'] as const;
  for (const op of ops) {
    if (c.startsWith(op)) {
      const rhsRaw = c.slice(op.length).trim();
      const rv = operandValue(rhsRaw, row);
      const o = op === '<>' ? '!=' : op;
      switch (o) {
        case '=':
          return looseEq(cell, rv);
        case '!=':
          return !looseEq(cell, rv);
        case '>':
          return cmpNumPair(cell, rv) > 0;
        case '>=':
          return cmpNumPair(cell, rv) >= 0;
        case '<':
          return cmpNumPair(cell, rv) < 0;
        case '<=':
          return cmpNumPair(cell, rv) <= 0;
        default:
          return false;
      }
    }
  }
  return looseEq(cell, operandValue(c, row));
}

function evalSum(inner: string, row: Record<string, unknown>): number {
  return evalNumericVarargs(inner, row).reduce((a, b) => a + b, 0);
}

function evalAverage(inner: string, row: Record<string, unknown>): number {
  const xs = evalNumericVarargs(inner, row);
  if (xs.length === 0) return 0;
  return xs.reduce((a, b) => a + b, 0) / xs.length;
}

function evalProduct(inner: string, row: Record<string, unknown>): number {
  const xs = evalNumericVarargs(inner, row);
  if (xs.length === 0) return 0;
  return xs.reduce((a, b) => a * b, 1);
}

function evalMaxMin(inner: string, row: Record<string, unknown>, pickMax: boolean): number {
  const xs = evalNumericVarargs(inner, row).filter((x) => Number.isFinite(x));
  if (xs.length === 0) return 0;
  return pickMax ? Math.max(...xs) : Math.min(...xs);
}

function evalCount(inner: string, row: Record<string, unknown>): number {
  let n = 0;
  for (const p of splitTopLevelComma(inner)) {
    if (isCountableForCount(operandValue(p.trim(), row))) n++;
  }
  return n;
}

function evalCountIf(expr: string, row: Record<string, unknown>): number {
  const inner = balancedInner(expr, 'COUNTIF');
  const parts = splitTopLevelComma(inner);
  if (parts.length < 2) return 0;
  const cell = operandValue((parts[0] ?? '').trim(), row);
  const crit = evalStringy((parts[1] ?? '').trim(), row);
  return criteriaMatch(cell, crit, row) ? 1 : 0;
}

function evalSumIf(expr: string, row: Record<string, unknown>): number {
  const inner = balancedInner(expr, 'SUMIF');
  const parts = splitTopLevelComma(inner);
  if (parts.length < 3) return 0;
  const testVal = operandValue((parts[0] ?? '').trim(), row);
  const crit = evalStringy((parts[1] ?? '').trim(), row);
  if (!criteriaMatch(testVal, crit, row)) return 0;
  return evaluateNumericExpr((parts[2] ?? '0').trim(), row);
}

function evalLargeSmall(inner: string, row: Record<string, unknown>, largest: boolean): number {
  const parts = splitTopLevelComma(inner);
  if (parts.length < 2) return 0;
  const k = Math.max(1, Math.round(evaluateNumericExpr(parts[parts.length - 1].trim(), row)));
  const vals = parts
    .slice(0, -1)
    .map((p) => evaluateNumericExpr(p.trim(), row))
    .filter((x) => Number.isFinite(x));
  if (k < 1 || k > vals.length) return 0;
  const sorted = [...vals].sort((a, b) => (largest ? b - a : a - b));
  return sorted[k - 1] ?? 0;
}

/** CEILING：单参数等价于向上取整；双参数为按 significance 向上取整（与 Excel 常见用法一致，仅处理 significance>0） */
function evalCeiling(expr: string, row: Record<string, unknown>): number {
  const inner = balancedInner(expr, 'CEILING');
  const parts = splitTopLevelComma(inner);
  const x = evalNumericArg((parts[0] ?? '0').trim(), row);
  if (parts.length < 2) return Math.ceil(x);
  const sig = evalNumericArg((parts[1] ?? '1').trim(), row);
  if (!Number.isFinite(sig) || sig === 0) return Math.ceil(x);
  const m = Math.abs(sig);
  const ax = Math.abs(x);
  const rounded = Math.ceil(ax / m) * m;
  return x < 0 ? -rounded : rounded;
}

function evalFixed(expr: string, row: Record<string, unknown>): string {
  const inner = balancedInner(expr, 'FIXED');
  const parts = splitTopLevelComma(inner);
  const x = evalNumericArg((parts[0] ?? '0').trim(), row);
  const dec = Math.max(0, Math.min(20, Math.round(evalNumericArg((parts[1] ?? '2').trim(), row))));
  if (!Number.isFinite(x)) return Number(0).toFixed(dec);
  return x.toFixed(dec);
}

function evalLog(expr: string, row: Record<string, unknown>): number {
  const inner = balancedInner(expr, 'LOG');
  const parts = splitTopLevelComma(inner);
  const x = evalNumericArg((parts[0] ?? '0').trim(), row);
  if (x <= 0 || !Number.isFinite(x)) return 0;
  if (parts.length < 2) return Math.log10(x);
  const base = evalNumericArg((parts[1] ?? '10').trim(), row);
  if (base <= 0 || base === 1 || !Number.isFinite(base)) return 0;
  return Math.log(x) / Math.log(base);
}

function evalMathVariadicCall(expr: string, row: Record<string, unknown>): unknown | null {
  const t = expr.trim();
  const up = t.toUpperCase();
  if (up.startsWith('SUMIF(')) return evalSumIf(t, row);
  if (up.startsWith('COUNTIF(')) return evalCountIf(t, row);
  if (up.startsWith('SUM(')) return evalSum(balancedInner(t, 'SUM'), row);
  if (up.startsWith('AVERAGE(')) return evalAverage(balancedInner(t, 'AVERAGE'), row);
  if (up.startsWith('PRODUCT(')) return evalProduct(balancedInner(t, 'PRODUCT'), row);
  if (up.startsWith('MAX(')) return evalMaxMin(balancedInner(t, 'MAX'), row, true);
  if (up.startsWith('MIN(') && !up.startsWith('MINUTE('))
    return evalMaxMin(balancedInner(t, 'MIN'), row, false);
  if (up.startsWith('COUNT(')) return evalCount(balancedInner(t, 'COUNT'), row);
  if (up.startsWith('MOD(')) {
    const parts = splitTopLevelComma(balancedInner(t, 'MOD'));
    return excelMod(
      evalNumericArg((parts[0] ?? '0').trim(), row),
      evalNumericArg((parts[1] ?? '1').trim(), row),
    );
  }
  if (up.startsWith('POWER(')) {
    const parts = splitTopLevelComma(balancedInner(t, 'POWER'));
    return evalNumericArg((parts[0] ?? '0').trim(), row) ** evalNumericArg((parts[1] ?? '1').trim(), row);
  }
  if (up.startsWith('SQRT(')) {
    const x = evalNumericArg(balancedInner(t, 'SQRT'), row);
    return x < 0 || !Number.isFinite(x) ? 0 : Math.sqrt(x);
  }
  if (up.startsWith('LOG(')) return evalLog(t, row);
  if (up.startsWith('INT(')) return Math.floor(evalNumericArg(balancedInner(t, 'INT'), row));
  if (up.startsWith('CEILING(')) return evalCeiling(t, row);
  if (up.startsWith('LARGE(')) return evalLargeSmall(balancedInner(t, 'LARGE'), row, true);
  if (up.startsWith('SMALL(')) return evalLargeSmall(balancedInner(t, 'SMALL'), row, false);
  if (up.startsWith('RAND(')) return Math.random();
  if (up.startsWith('RADIANS('))
    return (evalNumericArg(balancedInner(t, 'RADIANS'), row) * Math.PI) / 180;
  if (up.startsWith('COS(')) return Math.cos(evalNumericArg(balancedInner(t, 'COS'), row));
  if (up.startsWith('SIN(')) return Math.sin(evalNumericArg(balancedInner(t, 'SIN'), row));
  if (up.startsWith('COT(')) {
    const x = evalNumericArg(balancedInner(t, 'COT'), row);
    const tan = Math.tan(x);
    return !Number.isFinite(tan) || tan === 0 ? 0 : 1 / tan;
  }
  if (up.startsWith('FIXED(')) return evalFixed(t, row);
  return null;
}

function evalGeneric(expr: string, row: Record<string, unknown>): unknown {
  const t = expr.trim();
  return continuesAfterCall(t, row) ? evaluateWithArithmetic(t, row) : evalLeadingCall(t, row);
}

/** 只看开头那个函数。ISEMPTY / ISNULL 判断的是它有没有值，后面接的加减乘除不参与 */
function evalLeadingCall(t: string, row: Record<string, unknown>): unknown {
  if (!t) return null;
  const up = t.toUpperCase();
  if (up.startsWith('CONCAT(')) return evalStringy(t, row);
  if (up.startsWith('ROUND(')) return evalRound(t, row);
  {
    const lg = evalLogicLeading(t, row);
    if (lg !== null) return lg;
  }
  {
    const tx = tryEvalText(t, row);
    if (tx !== null) return tx;
  }
  {
    const dt = tryEvalDate(t, row);
    if (dt !== null) return dt;
  }
  const mv = evalMathVariadicCall(t, row);
  if (mv !== null) return mv;
  if (t[0] === "'" || t[0] === '"') return stripQuotes(t);
  if (/^\[[^\]]+\]$/.test(t)) return rowGet(row, t.slice(1, -1).trim());
  if (/\[[^\]]+\]/.test(t) || /^[\d.+\-*\/()\s]+$/.test(t)) return evaluateWithArithmetic(t, row);
  return evalStringy(t, row);
}

function evalIf(expr: string, row: Record<string, unknown>): unknown {
  const inner = balancedInner(expr, 'IF');
  const parts = splitTopLevelComma(inner);
  if (parts.length < 3) return null;
  const ok = evalConditionOrNumeric(parts[0].trim(), row);
  return ok ? evalGeneric(parts[1].trim(), row) : evalGeneric(parts[2].trim(), row);
}

function extractDatePart(
  inner: string,
  row: Record<string, unknown>,
  part: 'FullYear' | 'Month' | 'Date',
): number | null {
  const raw = evalStringy(inner.trim(), row);
  const d = parseToDate(raw);
  if (!d) return null;
  if (part === 'FullYear') return d.getFullYear();
  if (part === 'Month') return d.getMonth() + 1;
  return d.getDate();
}

/** 去掉外层成对括号，便于识别顶层 + - * /（与 PHP CleanFormulaEvaluator 一致） */
function stripOuterParentheses(s: string): string {
  let t = s.trim();
  while (t.length > 0 && t[0] === '(' && isWholeStringBalancedParens(t)) {
    t = t.slice(1, -1).trim();
  }
  return t;
}

function isWholeStringBalancedParens(s: string): boolean {
  if (!s.startsWith('(')) return false;
  let depth = 0;
  for (let i = 0; i < s.length; i++) {
    const c = s[i];
    if (c === '(') depth++;
    else if (c === ')') {
      depth--;
      if (depth === 0) return i === s.length - 1;
    }
  }
  return false;
}

function isBinaryMinusAt(s: string, i: number): boolean {
  if (s[i] !== '-') return false;
  let j = i - 1;
  while (j >= 0 && /\s/.test(s[j])) j--;
  if (j < 0) return false;
  const prev = s[j];
  return !'(,+-*/'.includes(prev);
}

function isBinaryPlusAt(s: string, i: number): boolean {
  if (s[i] !== '+') return false;
  let j = i - 1;
  while (j >= 0 && /\s/.test(s[j])) j--;
  if (j < 0) return false;
  const prev = s[j];
  return !'(,+-*/'.includes(prev);
}

/** 从右向左找 depth==0 处的运算符（左结合的 + -、* /） */
function findLastTopLevelBinaryChar(s: string, ops: string): number | null {
  let depth = 0;
  let inQuote: "'" | '"' | null = null;
  for (let i = s.length - 1; i >= 0; i--) {
    const ch = s[i];
    if (inQuote !== null) {
      if (ch === inQuote && (i === 0 || s[i - 1] !== '\\')) inQuote = null;
      continue;
    }
    if (ch === "'" || ch === '"') {
      inQuote = ch;
      continue;
    }
    // 从右向左：`)` 表示进入更内层，`(` 表示从内层退出
    if (ch === ')') depth++;
    else if (ch === '(') depth = Math.max(0, depth - 1);
    else if (depth === 0 && ops.includes(ch)) {
      if (ch === '-' && !isBinaryMinusAt(s, i)) continue;
      if (ch === '+' && !isBinaryPlusAt(s, i)) continue;
      return i;
    }
  }
  return null;
}

function toNumberish(v: unknown): number {
  return parseNumericish(v);
}

/**
 * 顶层算术分解：修复「整句以 YEAR( 开头时只算第一个 YEAR、丢弃 - YEAR(...)」的问题，
 * 使 YEAR(NOW()) - YEAR([出生日期]) 等与 PHP 预览一致。
 */
function evaluateWithArithmetic(expr: string, row: Record<string, unknown>): unknown {
  expr = stripOuterParentheses(expr.trim());
  if (!expr) return null;
  const t = expr.trim();
  if (isCallComparison(t)) return evalConditionOrNumeric(t, row);
  if (t.startsWith('-') && t.length > 1 && findLastTopLevelBinaryChar(t, '+-') === null) {
    return -toNumberish(evaluateWithArithmetic(t.slice(1).trim(), row));
  }
  if (t.startsWith('+') && findLastTopLevelBinaryChar(t, '+-') === null) {
    return evaluateWithArithmetic(t.slice(1).trim(), row);
  }
  let idx = findLastTopLevelBinaryChar(expr, '+-');
  if (idx != null) {
    const lhs = expr.slice(0, idx).trim();
    const rhs = expr.slice(idx + 1).trim();
    const op = expr[idx];
    if (lhs && rhs) {
      const lv = evaluateWithArithmetic(lhs, row);
      const rv = evaluateWithArithmetic(rhs, row);
      return op === '+' ? toNumberish(lv) + toNumberish(rv) : toNumberish(lv) - toNumberish(rv);
    }
  }
  idx = findLastTopLevelBinaryChar(expr, '*/');
  if (idx != null) {
    const lhs = expr.slice(0, idx).trim();
    const rhs = expr.slice(idx + 1).trim();
    const op = expr[idx];
    if (lhs && rhs) {
      const lv = toNumberish(evaluateWithArithmetic(lhs, row));
      const rv = toNumberish(evaluateWithArithmetic(rhs, row));
      return op === '*' ? lv * rv : rv === 0 ? 0 : lv / rv;
    }
  }
  return evaluateFormulaAtomic(expr, row);
}

function evaluateNumericExpr(e: string, row: Record<string, unknown>): number {
  return toNumberish(evaluateWithArithmetic(e.trim(), row));
}

/** 原子段：单函数、CONCAT、IF 族等（不再在整句上误匹配 YEAR( 开头） */
function evaluateFormulaAtomic(expr: string, row: Record<string, unknown>): unknown {
  const known = leading;
  leading = null;
  if (known && known.text === expr && known.row === row) return known.value;
  const up = expr.toUpperCase();
  if (up.startsWith('CONCAT(')) return evalStringy(expr, row);
  {
    const lg = evalLogicLeading(expr, row);
    if (lg !== null) return lg;
  }
  if (up.startsWith('ROUND(')) return evalRound(expr, row);
  {
    const tx = tryEvalText(expr, row);
    if (tx !== null) return tx;
  }
  {
    const dt = tryEvalDate(expr, row);
    if (dt !== null) return dt;
  }
  {
    const mv = evalMathVariadicCall(expr, row);
    if (mv !== null) return mv;
  }
  if (up.startsWith('ABS(')) return Math.abs(evaluateNumericExpr(balancedInner(expr, 'ABS'), row));
  if (up.startsWith('CEIL('))
    return Math.ceil(evaluateNumericExpr(balancedInner(expr, 'CEIL'), row));
  if (up.startsWith('FLOOR('))
    return Math.floor(evaluateNumericExpr(balancedInner(expr, 'FLOOR'), row));
  if (up.startsWith('SUBSTRING(')) return evalSubstringExpr(expr, row);
  return evalNumeric(expr, row);
}

export function evaluateFormula(
  expression: string,
  row: Record<string, unknown>,
  opts?: { resultType?: string },
): unknown {
  const expr = expression.trim();
  if (!expr) return null;
  const rt = (opts?.resultType ?? '').toLowerCase();
  if ((rt === 'string' || rt === 'text') && isPlainTextLiteral(expr)) {
    if (expr[0] === "'" || expr[0] === '"') return stripQuotes(expr);
    return expr;
  }
  if (expr.includes('&') && !isPlainTextLiteral(expr) && scanFormula(expr).ampersand) {
    inputIssues?.push('公式里不支持用 & 连接文字，请改用 CONCAT。');
    return '';
  }
  return evaluateWithArithmetic(expr, row);
}

function evalSubstringExpr(expr: string, row: Record<string, unknown>): string {
  const inner = balancedInner(expr, 'SUBSTRING');
  const parts = splitTopLevelComma(inner);
  const s = evalStringy((parts[0] ?? '').trim(), row);
  let start = Math.round(evaluateNumericExpr((parts[1] ?? '1').trim(), row));
  const lenPart = parts[2];
  if (start > 0) start -= 1;
  if (start < 0) start = 0;
  if (lenPart === undefined) return s.slice(start);
  const len = Math.max(0, Math.round(evaluateNumericExpr(lenPart.trim(), row)));
  return s.slice(start, start + len);
}

function pickCell(row: Record<string, unknown>, sourceColumn: string, fieldCode: string): unknown {
  const keys = [sourceColumn, fieldCode].map((k) => k.trim()).filter(Boolean);
  for (const k of keys) {
    if (Object.hasOwn(row, k)) return row[k];
  }
  for (const k of keys) {
    for (const rk of Object.keys(row)) {
      if (String(rk).trim() === k) return row[rk];
    }
  }
  return null;
}

/** 与 PHP CleanFormulaReferenceValidator::collectForCleanConfig 同一顺序。 */
export function collectCleanFormulaReferenceErrors(
  norm: CleanNodeConfig,
  upstreamKeys: string[],
  labels: Record<string, string>,
  nodeName: string,
  nodeId: string,
): FormulaReferenceIssue[] {
  const items = listCleanOutputItems(norm);
  const available = upstreamKeys.map((key) => key.trim()).filter(Boolean);
  const rankKeys = [...available];
  for (const item of items) {
    const name = item.field.name.trim();
    if (!name) continue;
    if (item.kind === 'source') {
      rankKeys.push(name);
      continue;
    }
    const kind = item.field.calc_kind ?? 'formula';
    if (kind !== 'rank' && kind !== 'cumulative') rankKeys.push(name);
  }
  const errors: FormulaReferenceIssue[] = [];
  for (const item of items) {
    if (item.kind === 'source') {
      const name = item.field.name.trim();
      if (name) available.push(name);
      continue;
    }
    const formulaName = item.field.name.trim();
    const kind = item.field.calc_kind ?? 'formula';
    const before = errors.length;
    if (kind === 'rank' || kind === 'cumulative') {
      const src = (item.field.source_field ?? item.field.expression ?? '').trim();
      if (src) {
        errors.push(
          ...formulaReferenceIssuesForToken(src, rankKeys, labels, nodeName, nodeId, formulaName),
        );
      }
    } else {
      errors.push(
        ...formulaReferenceIssuesForExpression(
          item.field.expression,
          available,
          labels,
          nodeName,
          nodeId,
          formulaName,
        ),
      );
    }
    if (formulaName && errors.length === before) available.push(formulaName);
  }
  return errors;
}

/**
 * 根据上游预览形状与节点 config 生成清洗后的列与行。
 */
export function buildCleanPreviewShape(
  upstreamColumns: string[],
  upstreamRows: Array<Record<string, unknown>>,
  rawConfig: Record<string, unknown>,
  labels: Record<string, string> = {},
): { columns: string[]; rows: Array<Record<string, unknown>> } {
  const norm = normalizeCleanConfig(rawConfig);
  const referenceErrors = collectCleanFormulaReferenceErrors(norm, upstreamColumns, labels, '', '');
  if (referenceErrors.length > 0) {
    throw new FormulaReferenceError(referenceErrors[0]!.message, referenceErrors);
  }
  if (isPassthroughCleanConfig(norm)) {
    return { columns: upstreamColumns, rows: upstreamRows };
  }

  const enabledSelected = norm.selected_fields.filter((f) => f.enabled);
  const hasFormulas = norm.formula_fields.length > 0;
  const filterOnly = enabledSelected.length === 0 && !hasFormulas;
  const outputItems = listCleanOutputItems(norm);

  const outCols = filterOnly ? [...upstreamColumns] : outputItems.map((it) => it.field.name);

  const outRows: Array<Record<string, unknown>> = [];
  for (const row of upstreamRows) {
    if (!filterTreeMatches(row, norm.filters)) continue;
    if (filterOnly) {
      const line: Record<string, unknown> = {};
      for (const c of upstreamColumns) line[c] = row[c] ?? null;
      outRows.push(line);
      continue;
    }
    const line: Record<string, unknown> = {};
    for (const it of outputItems) {
      if (it.kind === 'source') {
        const f = it.field;
        const rawVal = pickCell(row, f.source_column, f.field_code);
        line[f.name] = castValue(rawVal, f.type);
        continue;
      }
      const ff = it.field;
      const kind = ff.calc_kind ?? 'formula';
      if (kind === 'rank' || kind === 'cumulative') {
        continue;
      }
      const formulaCtx: Record<string, unknown> = { ...row, ...line };
      const expression = rewriteFormulaBracketsForPersist(ff.expression, labels);
      let ev = evaluateFormula(expression, formulaCtx, { resultType: ff.type });
      if (
        ev === null ||
        ev === undefined ||
        (typeof ev === 'string' && ev === '' && ff.default_value)
      ) {
        const dv = ff.default_value?.trim();
        if (dv) ev = dv;
      }
      line[ff.name] = castValue(ev, ff.type);
    }
    outRows.push(line);
  }

  applyDerivedFormulaColumns(outRows, norm.formula_fields);

  return { columns: outCols, rows: outRows };
}

/** @deprecated 请使用 columnSettingOutput.defaultCleanConfigFromUpstreamShape */
export function defaultCleanConfigFromUpstream(columns: string[]): CleanNodeConfig {
  const selected_fields: CleanSelectedField[] = columns.map((col, i) => ({
    field_code: slugifyFieldCode(col),
    name: col,
    type: 'string',
    enabled: true,
    source_column: col,
    sort_order: i,
  }));
  return {
    selected_fields,
    formula_fields: [],
    filters: { logic: 'AND', children: [] },
  };
}

export function slugifyFieldCode(label: string): string {
  const s = label
    .trim()
    .toLowerCase()
    .replace(/[^a-z0-9_]+/g, '_')
    .replace(/^_+|_+$/g, '');
  return s || 'field';
}
