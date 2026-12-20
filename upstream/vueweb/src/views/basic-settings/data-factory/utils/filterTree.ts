/**
 * 清洗节点嵌套筛选树：归一化、校验、内存行匹配（与 PHP CleanFilterEvaluator / FilterSqlBuilder 语义对齐）。
 */
import type {
  CleanFilters,
  FilterConditionNode,
  FilterGroupNode,
  FilterTreeChild,
} from '../types/cleanNode';

function newNodeId(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID();
  }
  return `f_${Date.now()}_${Math.random().toString(36).slice(2, 11)}`;
}

/** 新建一条空条件（用于「同层级条件」或默认根） */
export function newFilterCondition(): FilterConditionNode {
  return { type: 'condition', id: newNodeId(), field: '', operator: '=', value: '' };
}

/**
 * 新建子组外壳（用于「子级条件」）：AND/OR 下带一条默认可编辑条件。
 */
export function newFilterGroupShell(): FilterGroupNode {
  return {
    type: 'group',
    id: newNodeId(),
    logic: 'AND',
    children: [newFilterCondition()],
  };
}

/** 首次打开弹窗且无配置时的默认树根 */
export function defaultFilterRoot(): CleanFilters {
  return { logic: 'AND', children: [newFilterCondition()] };
}

function normalizeLogic(v: unknown): 'AND' | 'OR' {
  return String(v ?? 'AND').toUpperCase() === 'OR' ? 'OR' : 'AND';
}

function stringifyValue(v: unknown): string {
  if (typeof v === 'string') return v;
  if (v == null) return '';
  if (typeof v === 'number' || typeof v === 'boolean') return String(v);
  try {
    return JSON.stringify(v);
  } catch {
    return String(v);
  }
}

function normalizeChildRow(row: Record<string, unknown>): FilterConditionNode {
  const field = String(row.field ?? row.column ?? '').trim();
  const operator = String(row.operator ?? row.op ?? '').trim();
  const value = stringifyValue(row.value);
  return { type: 'condition', id: newNodeId(), field, operator, value };
}

function normalizeChildrenList(raw: unknown): FilterTreeChild[] {
  if (!Array.isArray(raw)) return [];
  const out: FilterTreeChild[] = [];
  for (const item of raw) {
    if (!item || typeof item !== 'object') continue;
    const o = item as Record<string, unknown>;
    const t = String(o.type ?? '').toLowerCase();
    if (t === 'group') {
      const g: FilterGroupNode = {
        type: 'group',
        id: typeof o.id === 'string' && o.id ? String(o.id) : newNodeId(),
        logic: normalizeLogic(o.logic),
        children: normalizeChildrenList(o.children),
      };
      out.push(g);
    } else {
      out.push(normalizeChildRow(o));
    }
  }
  return out;
}

/**
 * 将接口/旧版画布中的 filters 统一为 `{ logic, children }` 树。
 * - 若存在 `children` 数组：按树解析（兼容子组）。
 * - 否则将扁平 `conditions` 迁到根 `children` 下（旧版 clean 节点）。
 */
export function normalizeFiltersInput(raw: unknown, legacy: unknown): CleanFilters {
  const src =
    raw && typeof raw === 'object' && !Array.isArray(raw) && Object.keys(raw as object).length > 0
      ? (raw as Record<string, unknown>)
      : legacy && typeof legacy === 'object' && !Array.isArray(legacy)
        ? (legacy as Record<string, unknown>)
        : {};
  if (Array.isArray(src.children)) {
    return {
      logic: normalizeLogic(src.logic),
      children: normalizeChildrenList(src.children),
    };
  }
  const logic = normalizeLogic(src.logic);
  const rawConds = src.conditions ?? src.condition_list;
  const children: FilterTreeChild[] = [];
  if (Array.isArray(rawConds)) {
    for (const row of rawConds) {
      if (!row || typeof row !== 'object') continue;
      children.push(normalizeChildRow(row as Record<string, unknown>));
    }
  }
  return { logic, children };
}

/** 运算符是否需要填写值（与发布校验一致） */
export function filterOperatorNeedsValue(op: string): boolean {
  const u = op.trim().toUpperCase();
  return u !== 'IS NULL' && u !== 'IS NOT NULL';
}

/** 单条条件是否填写完整（用于「是否存在有效筛选」） */
export function isFilterConditionComplete(c: FilterConditionNode): boolean {
  const field = c.field.trim();
  const op = c.operator.trim();
  if (field === '' || op === '') return false;
  if (filterOperatorNeedsValue(op) && String(c.value).trim() === '') return false;
  return true;
}

function walkHasEffective(children: FilterTreeChild[]): boolean {
  for (const ch of children) {
    if (ch.type === 'group') {
      if (walkHasEffective(ch.children)) return true;
    } else if (isFilterConditionComplete(ch)) {
      return true;
    }
  }
  return false;
}

/** 是否存在至少一条「可生效」的完整条件（用于透传判断） */
export function hasEffectiveFilter(filters: CleanFilters): boolean {
  return walkHasEffective(filters.children);
}

function isConditionPartial(c: FilterConditionNode): boolean {
  const f = c.field.trim();
  const op = c.operator.trim();
  const v = String(c.value).trim();
  if (f === '' && op === '' && v === '') return false;
  if (f === '' && (op !== '' || v !== '')) return true;
  if (op === '' && f !== '') return true;
  if (filterOperatorNeedsValue(c.operator) && f !== '' && op !== '' && v === '') return true;
  return false;
}

function walkTouched(children: FilterTreeChild[]): boolean {
  for (const ch of children) {
    if (ch.type === 'group') {
      if (ch.children.length > 0 && walkTouched(ch.children)) return true;
    } else {
      const f = ch.field.trim();
      const op = ch.operator.trim();
      const v = String(ch.value).trim();
      if (f !== '' || op !== '' || v !== '') return true;
    }
  }
  return false;
}

function walkValidateStructure(children: FilterTreeChild[], errs: string[]): void {
  for (const ch of children) {
    if (ch.type === 'group') {
      if (ch.children.length === 0) errs.push('筛选条件组不能为空');
      else walkValidateStructure(ch.children, errs);
    } else if (isConditionPartial(ch)) {
      errs.push('筛选条件存在未填写项');
    }
  }
}

/**
 * 弹窗「确认」或发布前校验：结构完整 + 若已编辑则至少一条有效条件。
 */
export function collectFilterTreeValidationErrors(filters: CleanFilters): string[] {
  const errs: string[] = [];
  walkValidateStructure(filters.children, errs);
  const dedup = [...new Set(errs)];
  const touched = walkTouched(filters.children);
  const effective = hasEffectiveFilter(filters);
  if (touched && !effective && dedup.length === 0) {
    dedup.push('须至少配置一条有效筛选条件');
  }
  return dedup;
}

/** 对已填完整的条件检查运算符是否在白名单内（用于发布前校验） */
export function collectInvalidFilterOperators(
  filters: CleanFilters,
  allowed: Set<string>,
): string | null {
  const walk = (children: FilterTreeChild[]): string | null => {
    for (const ch of children) {
      if (ch.type === 'group') {
        const r = walk(ch.children);
        if (r) return r;
      } else {
        if (!isFilterConditionComplete(ch)) continue;
        const op = ch.operator.trim().toUpperCase();
        if (!allowed.has(op)) return '存在无效筛选运算符';
      }
    }
    return null;
  };
  return walk(filters.children);
}

/** 发布/画布校验允许的筛选运算符（大写键） */
export const FILTER_PUBLISH_ALLOWED_OPS = new Set([
  '=',
  '!=',
  '<>',
  '>',
  '>=',
  '<',
  '<=',
  'LIKE',
  'LEFT_LIKE',
  'RIGHT_LIKE',
  'IN',
  'NOT IN',
  'IS NULL',
  'IS NOT NULL',
  'NOT LIKE',
]);

// —— 以下为内存行匹配（与 PHP CleanFilterEvaluator 对齐）——

function rowGet(row: Record<string, unknown>, field: string): unknown {
  const f = field.trim();
  if (f === '') return null;
  if (Object.hasOwn(row, f)) return row[f];
  for (const k of Object.keys(row)) {
    if (String(k) === f) return row[k];
  }
  return null;
}

function cmpEq(cell: unknown, valRaw: string): boolean {
  if (cell == null && valRaw.trim().toUpperCase() === 'NULL') return true;
  if (cell == null) return valRaw.trim() === '';
  if (typeof cell === 'number' && valRaw.trim() !== '' && !Number.isNaN(Number(valRaw))) {
    return Math.abs(cell - Number(valRaw)) < 1e-9;
  }
  return String(cell).trim() === valRaw.trim();
}

function cmpNum(cell: unknown, valRaw: string): number {
  const a = typeof cell === 'number' ? cell : Number(String(cell).trim());
  const b = Number(valRaw.trim());
  if (Number.isFinite(a) && Number.isFinite(b)) {
    if (a < b) return -1;
    if (a > b) return 1;
    return 0;
  }
  return String(cell).localeCompare(valRaw);
}

function sqlLike(cell: unknown, pattern: string): boolean {
  const s = cell == null ? '' : String(cell);
  let esc = '';
  for (let i = 0; i < pattern.length; i++) {
    const ch = pattern[i]!;
    if (ch === '\\' && i + 1 < pattern.length) {
      esc += pattern[i + 1]!.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
      i++;
      continue;
    }
    if (ch === '%') {
      esc += '.*';
      continue;
    }
    if (ch === '_') {
      esc += '.';
      continue;
    }
    esc += ch.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
  }
  try {
    return new RegExp(`^${esc}$`, 'ui').test(s);
  } catch {
    return false;
  }
}

function likeMode(cell: unknown, valRaw: string, mode: 'contains' | 'left' | 'right'): boolean {
  const raw = valRaw.trim();
  const pat = mode === 'contains' ? `%${raw}%` : mode === 'left' ? `%${raw}` : `${raw}%`;
  return sqlLike(cell, pat);
}

function inList(cell: unknown, valRaw: string): boolean {
  let parts: string[] = [];
  try {
    const j = JSON.parse(valRaw) as unknown;
    if (Array.isArray(j)) parts = j.map((x) => String(x).trim());
  } catch {
    parts = valRaw
      .split(/\s*,\s*/)
      .map((x) => x.trim())
      .filter(Boolean);
  }
  for (const p of parts) {
    if (cmpEq(cell, p)) return true;
  }
  return false;
}

function evalOneCondition(row: Record<string, unknown>, c: FilterConditionNode): boolean {
  const field = c.field.trim();
  const op = c.operator.trim().toUpperCase();
  const valRaw = String(c.value ?? '');
  if (field === '' || op === '') return true;
  const cell = rowGet(row, field);
  switch (op) {
    case '=':
    case '==':
      return cmpEq(cell, valRaw);
    case '!=':
    case '<>':
      return !cmpEq(cell, valRaw);
    case '>':
      return cmpNum(cell, valRaw) > 0;
    case '>=':
      return cmpNum(cell, valRaw) >= 0;
    case '<':
      return cmpNum(cell, valRaw) < 0;
    case '<=':
      return cmpNum(cell, valRaw) <= 0;
    case 'LIKE':
      return likeMode(cell, valRaw, 'contains');
    case 'LEFT_LIKE':
      return likeMode(cell, valRaw, 'left');
    case 'RIGHT_LIKE':
      return likeMode(cell, valRaw, 'right');
    case 'NOT LIKE':
      return !sqlLike(cell, valRaw);
    case 'IN':
      return inList(cell, valRaw);
    case 'NOT IN':
      return !inList(cell, valRaw);
    case 'IS NULL':
      return cell == null;
    case 'IS NOT NULL':
      return cell != null;
    default:
      return true;
  }
}

function evalChildren(
  row: Record<string, unknown>,
  logic: 'AND' | 'OR',
  children: FilterTreeChild[],
): boolean {
  if (children.length === 0) return true;
  const results = children.map((ch) => {
    if (ch.type === 'group') {
      return evalChildren(row, ch.logic, ch.children);
    }
    return evalOneCondition(row, ch);
  });
  return logic === 'OR' ? results.some(Boolean) : results.every(Boolean);
}

/** 判断一行是否通过整棵筛选树 */
export function filterTreeMatches(row: Record<string, unknown>, filters: CleanFilters): boolean {
  return evalChildren(row, filters.logic, filters.children);
}
