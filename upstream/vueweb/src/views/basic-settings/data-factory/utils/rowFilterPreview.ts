/**
 * 筛选节点：在内存中对预览行应用条件（与后端预览语义对齐，列键为预览 key）。
 * 条件里的 fieldCode / fieldName 可能是中文展示名或 field_code，求值前须 remap。
 */

import { FILTER_OPERATORS } from '../components/data-factory/filter/filterOperators';
import { remapPreviewColumnToken } from './previewColumnTokens';
import { type PreviewColumnLabels, displayColumnLabel } from './previewShape';

export interface RowFilterCondition {
  fieldCode: string;
  fieldName: string;
  fieldType: string;
  operator: string;
  value: unknown;
}

export interface RowFilterConfig {
  logic: 'AND' | 'OR';
  conditions: RowFilterCondition[];
}

function parseListValue(raw: unknown): string[] {
  if (Array.isArray(raw)) return raw.map((x) => String(x).trim()).filter(Boolean);
  if (typeof raw === 'string') {
    return raw
      .split(/[,，;；]/)
      .map((s) => s.trim())
      .filter(Boolean);
  }
  return [];
}

function cellValue(
  row: Record<string, unknown>,
  fieldCode: string,
  fieldName?: string,
  columns?: string[],
  labels?: PreviewColumnLabels | null,
): unknown {
  const cols = columns ?? Object.keys(row);
  const tokens = [fieldCode, fieldName ?? ''].map((x) => String(x).trim()).filter(Boolean);
  for (const token of tokens) {
    if (Object.hasOwn(row, token)) return row[token];
    const mapped = remapPreviewColumnToken(token, cols, labels);
    if (mapped && Object.hasOwn(row, mapped)) return row[mapped];
  }
  return undefined;
}

/** 把筛选条件字段对到当前上游预览列 key；对不上则原样返回 */
export function resolveRowFilterFieldKey(
  token: string,
  columns: string[],
  labels?: PreviewColumnLabels | null,
): string {
  return remapPreviewColumnToken(token, columns, labels);
}

export function remapRowFilterConditions(
  conditions: RowFilterCondition[],
  columns: string[],
  labels?: PreviewColumnLabels | null,
): RowFilterCondition[] {
  if (!columns.length) return conditions.map((c) => ({ ...c }));
  return conditions.map((c) => {
    const fromCode = resolveRowFilterFieldKey(c.fieldCode, columns, labels);
    const fromName = resolveRowFilterFieldKey(c.fieldName, columns, labels);
    const key = columns.includes(fromCode) ? fromCode : fromName;
    if (!columns.includes(key)) return { ...c };
    return {
      ...c,
      fieldCode: key,
      fieldName: displayColumnLabel(key, labels) || c.fieldName || key,
    };
  });
}

function rowFilterFieldAllowed(
  code: string,
  display: string,
  columns: string[],
  labels?: PreviewColumnLabels | null,
): boolean {
  if (columns.length === 0) return true;
  const mappedCode = resolveRowFilterFieldKey(code, columns, labels);
  if (columns.includes(mappedCode)) return true;
  if (display) {
    const mappedName = resolveRowFilterFieldKey(display, columns, labels);
    if (columns.includes(mappedName)) return true;
  }
  return false;
}

function isNullish(v: unknown): boolean {
  return v === null || v === undefined || v === '';
}

/** Empty for 为空 / 不为空: null, missing, blank or whitespace-only string. 0 is not empty. */
function cellIsEmpty(v: unknown): boolean {
  if (v === null || v === undefined) return true;
  if (typeof v === 'string' && v.trim() === '') return true;
  return false;
}

function compareNum(a: number, b: number): number {
  if (a < b) return -1;
  if (a > b) return 1;
  return 0;
}

function toNumber(v: unknown): number | null {
  if (typeof v === 'number' && !Number.isNaN(v)) return v;
  if (typeof v === 'string' && v.trim() !== '') {
    const n = Number(v);
    return Number.isFinite(n) ? n : null;
  }
  return null;
}

const NUMERIC_FIELD_TYPES = new Set([
  'number',
  'numeric',
  'int',
  'integer',
  'bigint',
  'decimal',
  'float',
  'double',
]);

const RANGE_OPERATORS = new Set(['>', '>=', '<', '<=']);

/** Blank and unparseable text are not numeric. Hex and binary literals are rejected so this matches PHP is_numeric. */
export function isNumericCompareValue(value: unknown): boolean {
  if (typeof value === 'number') return Number.isFinite(value);
  if (typeof value !== 'string') return false;
  const trimmed = value.trim();
  if (trimmed === '' || /^[-+]?0[xXoObB]/.test(trimmed)) return false;
  return toNumber(trimmed) !== null;
}

function numericCompareMessage(fieldLabel: string, operator: string): string {
  const opLabel = FILTER_OPERATORS.find((item) => item.value === operator)?.label ?? operator;
  return `筛选字段「${fieldLabel}」的「${opLabel}」比较值须为数值`;
}

function effectiveFilterFieldType(stored: string, catalog: string): string {
  const normalized = stored.trim().toLowerCase();
  if (normalized !== '' && normalized !== 'string') return normalized;
  const hinted = catalog.trim().toLowerCase();
  return hinted !== '' ? hinted : normalized;
}

/** Gregorian YYYY-MM-DD only. Does not use Date.parse and does not roll invalid days forward. */
function strictCalendarDate(v: unknown): string | null {
  const parsed = parseWallClock(v);
  if (parsed.state !== 'ok' || parsed.wall.kind !== 'date') return null;
  return parsed.wall.text;
}

type WallKind = 'date' | 'datetime';

type WallClock = {
  kind: WallKind;
  /** Zero-padded YYYYMMDDHHMMSS. Equal length, so string order is chronological. */
  key: string;
  y: number;
  m: number;
  d: number;
  text: string;
};

type WallParse = { state: 'ok'; wall: WallClock } | { state: 'invalid' } | { state: 'other' };

function isCalendarFieldType(fieldType: string): boolean {
  const t = fieldType.trim().toLowerCase();
  return t === 'date' || t === 'datetime';
}

function daysInMonth(year: number, month: number): number | null {
  if (month < 1 || month > 12) return null;
  const leap = (year % 4 === 0 && year % 100 !== 0) || year % 400 === 0;
  const dim = [0, 31, leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
  return dim[month] ?? null;
}

/**
 * Strict wall-clock parse. No Date.parse and no timezone conversion.
 * A trailing zone, T separator, or any other shape stays "other" and keeps string comparison.
 * A shaped value with an impossible day or clock is "invalid".
 */
function parseWallClock(v: unknown): WallParse {
  if (typeof v !== 'string') return { state: 'other' };
  const t = v.trim();
  const date = /^(\d{4})-(\d{2})-(\d{2})$/.exec(t);
  if (date) {
    const y = Number(date[1]);
    const m = Number(date[2]);
    const d = Number(date[3]);
    const dim = daysInMonth(y, m);
    if (dim === null || d < 1 || d > dim) return { state: 'invalid' };
    return {
      state: 'ok',
      wall: { kind: 'date', y, m, d, key: `${date[1]}${date[2]}${date[3]}000000`, text: t },
    };
  }
  const stamped = /^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/.exec(t);
  if (!stamped) return { state: 'other' };
  const y = Number(stamped[1]);
  const m = Number(stamped[2]);
  const d = Number(stamped[3]);
  const hh = Number(stamped[4]);
  const mm = Number(stamped[5]);
  const ss = Number(stamped[6]);
  const dim = daysInMonth(y, m);
  if (dim === null || d < 1 || d > dim || hh > 23 || mm > 59 || ss > 59)
    return { state: 'invalid' };
  return {
    state: 'ok',
    wall: {
      kind: 'datetime',
      y,
      m,
      d,
      key: `${stamped[1]}${stamped[2]}${stamped[3]}${stamped[4]}${stamped[5]}${stamped[6]}`,
      text: t,
    },
  };
}

function calendarEqual(left: unknown, right: unknown): boolean | null {
  const a = parseWallClock(left);
  const b = parseWallClock(right);
  if (a.state !== 'ok' || b.state !== 'ok') return null;
  if (a.wall.kind === 'datetime' && b.wall.kind === 'date') {
    return a.wall.y === b.wall.y && a.wall.m === b.wall.m && a.wall.d === b.wall.d;
  }
  if (a.wall.kind === b.wall.kind) return a.wall.key === b.wall.key;
  return null;
}

function compareCalendar(left: unknown, right: unknown, op: '>' | '>=' | '<' | '<='): boolean {
  const a = parseWallClock(left);
  const b = parseWallClock(right);
  if (a.state !== 'ok' || b.state !== 'ok') return false;
  const r = a.wall.key < b.wall.key ? -1 : a.wall.key > b.wall.key ? 1 : 0;
  if (op === '>') return r > 0;
  if (op === '>=') return r >= 0;
  if (op === '<') return r < 0;
  return r <= 0;
}

function compareRange(left: unknown, right: unknown, op: '>' | '>=' | '<' | '<='): boolean {
  const na = toNumber(left);
  const nb = toNumber(right);
  let r: number | null = null;
  if (na !== null && nb !== null) {
    r = compareNum(na, nb);
  } else {
    const da = strictCalendarDate(left);
    const db = strictCalendarDate(right);
    if (da !== null && db !== null) {
      r = da < db ? -1 : da > db ? 1 : 0;
    }
  }
  if (r === null) return false;
  if (op === '>') return r > 0;
  if (op === '>=') return r >= 0;
  if (op === '<') return r < 0;
  return r <= 0;
}

function matchOne(
  row: Record<string, unknown>,
  c: RowFilterCondition,
  columns?: string[],
  labels?: PreviewColumnLabels | null,
): boolean {
  const v = cellValue(row, c.fieldCode, c.fieldName, columns, labels);
  const op = String(c.operator || '').trim();
  const rhs = c.value;
  const calendar = isCalendarFieldType(c.fieldType);

  if (calendar && (op === '=' || op === '!=')) {
    const leftWall = parseWallClock(v);
    const rightWall = parseWallClock(rhs);
    if (leftWall.state === 'invalid' || rightWall.state === 'invalid') {
      if (op === '=') return false;
    } else {
      const eq = calendarEqual(v, rhs);
      if (eq !== null) return op === '=' ? eq : !eq;
    }
  }
  if (calendar && (op === '>' || op === '>=' || op === '<' || op === '<=')) {
    return compareCalendar(v, rhs, op);
  }

  switch (op) {
    case 'IS NULL':
      return cellIsEmpty(v);
    case 'IS NOT NULL':
      return !cellIsEmpty(v);
    case '=':
      return String(v ?? '') === String(rhs ?? '');
    case '!=':
      return String(v ?? '') !== String(rhs ?? '');
    case '>':
      return compareRange(v, rhs, '>');
    case '>=':
      return compareRange(v, rhs, '>=');
    case '<':
      return compareRange(v, rhs, '<');
    case '<=':
      return compareRange(v, rhs, '<=');
    case 'LIKE': {
      const s = String(v ?? '').toLowerCase();
      const sub = String(rhs ?? '').toLowerCase();
      return sub !== '' && s.includes(sub);
    }
    case 'NOT LIKE': {
      const s = String(v ?? '').toLowerCase();
      const sub = String(rhs ?? '').toLowerCase();
      return sub === '' || !s.includes(sub);
    }
    case 'IN': {
      const list = parseListValue(rhs);
      if (list.length === 0) return false;
      const set = new Set(list.map((x) => x.toLowerCase()));
      return set.has(String(v ?? '').toLowerCase());
    }
    case 'NOT IN': {
      const list = parseListValue(rhs);
      if (list.length === 0) return true;
      const set = new Set(list.map((x) => x.toLowerCase()));
      return !set.has(String(v ?? '').toLowerCase());
    }
    default:
      return true;
  }
}

/** 若配置无效或无条件，原样返回上游形状 */
export function applyRowFilterPreview(
  columns: string[],
  rows: Array<Record<string, unknown>>,
  cfg: RowFilterConfig | null | undefined,
  labels?: PreviewColumnLabels | null,
): { columns: string[]; rows: Array<Record<string, unknown>> } {
  if (!cfg || !Array.isArray(cfg.conditions) || cfg.conditions.length === 0) {
    return { columns: [...columns], rows: rows.map((r) => ({ ...r })) };
  }
  const logic = cfg.logic === 'OR' ? 'OR' : 'AND';
  const conds = remapRowFilterConditions(
    cfg.conditions.filter((c) => c.fieldCode && String(c.fieldCode).trim() !== ''),
    columns,
    labels,
  );
  if (conds.length === 0) {
    return { columns: [...columns], rows: rows.map((r) => ({ ...r })) };
  }

  const filtered = rows.filter((row) => {
    const results = conds.map((c) => {
      if (!c.operator) return true;
      if (c.operator !== 'IS NULL' && c.operator !== 'IS NOT NULL') {
        if (c.value === null || c.value === undefined) {
          return false;
        }
        if (c.operator === 'IN' && parseListValue(c.value).length === 0) {
          return false;
        }
        if (
          (c.operator === '=' ||
            c.operator === '!=' ||
            c.operator === 'LIKE' ||
            c.operator === 'NOT LIKE') &&
          isNullish(c.value)
        ) {
          return false;
        }
        if (
          (c.operator === '>' ||
            c.operator === '>=' ||
            c.operator === '<' ||
            c.operator === '<=') &&
          isNullish(c.value)
        ) {
          return false;
        }
      }
      return matchOne(row, c, columns, labels);
    });
    return logic === 'OR' ? results.some(Boolean) : results.every(Boolean);
  });

  return { columns: [...columns], rows: filtered };
}

/** 从节点 config 读取筛选配置（兼容 camelCase） */
export function readRowFilterConfig(raw: Record<string, unknown> | undefined): RowFilterConfig {
  const o = raw ?? {};
  const logic = (o.row_filter_logic === 'OR' || o.rowFilterLogic === 'OR' ? 'OR' : 'AND') as
    | 'AND'
    | 'OR';
  const arr = (o.row_filter_conditions ?? o.rowFilterConditions) as unknown;
  const conditions: RowFilterCondition[] = Array.isArray(arr)
    ? arr
        .map((x) => x as Record<string, unknown>)
        .map((x) => ({
          fieldCode: String(x.fieldCode ?? x.field_code ?? '').trim(),
          fieldName: String(x.fieldName ?? x.field_name ?? '').trim(),
          fieldType: String(x.fieldType ?? x.field_type ?? 'string').trim(),
          operator: String(x.operator ?? '=').trim(),
          value: x.value,
        }))
        .filter((c) => c.fieldCode !== '')
    : [];
  return { logic, conditions };
}

/** 发布/画布校验：返回人类可读错误列表（空表示通过） */
export function collectRowFilterValidationErrors(
  cfg: RowFilterConfig | null | undefined,
  upstreamColumns: string[],
  labels?: PreviewColumnLabels | null,
  catalogFieldType?: (fieldCode: string, fieldName: string) => string,
): string[] {
  const errs: string[] = [];
  const c = cfg ?? { logic: 'AND', conditions: [] };
  if (!c.conditions.length) {
    errs.push('须至少配置一条筛选条件');
    return errs;
  }
  const allowedOps = new Set<string>(FILTER_OPERATORS.map((x) => x.value));
  for (const row of c.conditions) {
    const code = String(row.fieldCode ?? '').trim();
    if (!code) {
      errs.push('每条条件须选择字段');
      break;
    }
    const display = String(row.fieldName ?? '').trim();
    if (!rowFilterFieldAllowed(code, display, upstreamColumns, labels)) {
      errs.push(`筛选字段「${row.fieldName || code}」须来自上游输出列`);
      break;
    }
    const op = String(row.operator ?? '').trim();
    if (!op || !allowedOps.has(op)) {
      errs.push('存在无效或未填写的运算符');
      break;
    }
    if (op === 'IS NULL' || op === 'IS NOT NULL') continue;
    if (op === 'IN') {
      if (parseListValue(row.value).length === 0) {
        errs.push('「属于」须填写至少一个取值（逗号分隔）');
        break;
      }
      continue;
    }
    if (op === 'NOT IN' && parseListValue(row.value).length === 0) continue;
    if (row.value === null || row.value === undefined || String(row.value).trim() === '') {
      errs.push(`条件「${row.fieldName || code}」须填写比较值`);
      break;
    }
    if (RANGE_OPERATORS.has(op)) {
      const catalog = catalogFieldType?.(code, display) ?? '';
      const fieldType = effectiveFilterFieldType(String(row.fieldType ?? ''), catalog);
      if (NUMERIC_FIELD_TYPES.has(fieldType) && !isNumericCompareValue(row.value)) {
        errs.push(numericCompareMessage(display || code, op));
        break;
      }
    }
  }
  return errs;
}
