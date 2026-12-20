/**
 * 通用双审组件（平台后台第二波 E2 / X4）的类型与纯函数。不引 vue / element-plus，node 里可单测（review-model.test.ts）。
 * 后端同形接口与字段定义见 product/admin-handoff/X4-双审组件.md。
 */

export type ReviewStatus = 'pending' | 'approved' | 'rejected' | 'withdrawn';
export type ReviewDiffKind = 'value' | 'text' | 'json' | 'list';
export type ReviewAction = 'approve' | 'reject' | 'withdraw';
export type ReviewListStatus = 'pending' | 'history' | 'all';

export interface ReviewDiffItem {
  key: string;
  label: string;
  kind?: ReviewDiffKind;
  before: unknown;
  after: unknown;
}

export interface ReviewActions {
  approve: boolean;
  reject: boolean;
  withdraw: boolean;
}

export interface ReviewSubject {
  type: string;
  id: string | number;
  label?: string | null;
}

export interface ReviewChange {
  id: number | string;
  status: ReviewStatus;
  title: string;
  summary: string | null;
  effect: string | null;
  subject: ReviewSubject | null;
  note: string | null;
  requested_by: number | null;
  requested_by_name: string | null;
  requested_at: string | null;
  requested_by_me: boolean;
  reviewed_by: number | null;
  reviewed_by_name: string | null;
  reviewed_at: string | null;
  review_note: string | null;
  diff: ReviewDiffItem[];
  actions: ReviewActions;
  meta: Record<string, unknown>;
}

export interface ReviewListResult {
  items: ReviewChange[];
  pending_count: number;
}

export interface ReviewApi {
  /** 请求 base（不带 /changes），用作组件缓存键 / 调试 */
  readonly base: string;
  list(status?: ReviewListStatus, limit?: number, subjectId?: string | number | null): Promise<ReviewListResult>;
  approve(id: number | string, note?: string): Promise<ReviewChange>;
  reject(id: number | string, reason: string): Promise<ReviewChange>;
  withdraw(id: number | string, reason?: string): Promise<ReviewChange>;
}

const STATUSES: ReviewStatus[] = ['pending', 'approved', 'rejected', 'withdrawn'];

function str(v: unknown): string | null {
  if (v === null || v === undefined) return null;
  const s = String(v);
  return s === '' ? null : s;
}

function num(v: unknown): number | null {
  const n = typeof v === 'number' ? v : typeof v === 'string' && v.trim() !== '' ? Number(v) : Number.NaN;
  return Number.isFinite(n) ? n : null;
}

/** 状态统一小写；兼容 billing CR 的 PENDING / APPROVED / REJECTED，以及 cancelled / withdraw 写法 */
export function normalizeStatus(v: unknown): ReviewStatus {
  const s = String(v ?? '').trim().toLowerCase();
  if ((STATUSES as string[]).includes(s)) return s as ReviewStatus;
  if (s === 'withdraw' || s === 'cancelled' || s === 'canceled' || s === 'revoked') return 'withdrawn';
  if (s === 'approve' || s === 'done' || s === 'applied') return 'approved';
  if (s === 'reject') return 'rejected';
  return 'pending';
}

/** 能做什么：后端给了 actions 就以它为准，但「自己提交的不能复核 / 不能拒绝、别人的不能撤回」前端始终兜底 */
export function reviewActions(c: Pick<ReviewChange, 'status' | 'requested_by_me'> & { actions?: Partial<ReviewActions> | null }): ReviewActions {
  const pending = c.status === 'pending';
  const derived: ReviewActions = {
    approve: pending && !c.requested_by_me,
    reject: pending && !c.requested_by_me,
    withdraw: pending && c.requested_by_me,
  };
  const given = c.actions;
  if (!given) return derived;
  return {
    approve: derived.approve && given.approve !== false,
    reject: derived.reject && given.reject !== false,
    withdraw: derived.withdraw && given.withdraw !== false,
  };
}

function normalizeDiff(raw: unknown): ReviewDiffItem[] {
  if (!Array.isArray(raw)) return [];
  return raw
    .filter((d): d is Record<string, unknown> => Boolean(d) && typeof d === 'object')
    .map((d, i) => {
      const kind = typeof d.kind === 'string' && ['value', 'text', 'json', 'list'].includes(d.kind) ? (d.kind as ReviewDiffKind) : undefined;
      const key = str(d.key) ?? str(d.field) ?? `item-${i}`;
      return { key, label: str(d.label) ?? key, kind, before: d.before ?? null, after: d.after ?? null };
    });
}

/** 后端返回的一张单子 → 组件用的形状（缺省字段补齐，状态小写，actions 推导） */
export function normalizeChange(raw: unknown): ReviewChange {
  const r = (raw && typeof raw === 'object' ? raw : {}) as Record<string, unknown>;
  const status = normalizeStatus(r.status);
  const subjectRaw = r.subject && typeof r.subject === 'object' ? (r.subject as Record<string, unknown>) : null;
  const base = {
    id: (typeof r.id === 'number' || typeof r.id === 'string' ? r.id : 0) as number | string,
    status,
    title: str(r.title) ?? `变更单 #${String(r.id ?? '?')}`,
    summary: str(r.summary),
    effect: str(r.effect),
    subject: subjectRaw ? { type: String(subjectRaw.type ?? ''), id: (subjectRaw.id as string | number) ?? '', label: str(subjectRaw.label) } : null,
    note: str(r.note),
    requested_by: num(r.requested_by),
    requested_by_name: str(r.requested_by_name),
    requested_at: str(r.requested_at) ?? str(r.created_at),
    requested_by_me: r.requested_by_me === true,
    reviewed_by: num(r.reviewed_by),
    reviewed_by_name: str(r.reviewed_by_name),
    reviewed_at: str(r.reviewed_at),
    review_note: str(r.review_note),
    diff: normalizeDiff(r.diff),
    meta: r.meta && typeof r.meta === 'object' ? (r.meta as Record<string, unknown>) : {},
  };
  const actions = reviewActions({ ...base, actions: (r.actions as Partial<ReviewActions> | null | undefined) ?? null });
  return { ...base, actions };
}

/** GET {base}/changes 的返回：{items, pending_count}，也兼容直接返回数组 */
export function normalizeList(raw: unknown): ReviewListResult {
  const r = raw as { items?: unknown; pending_count?: unknown } | unknown[] | null;
  const list = Array.isArray(r) ? r : Array.isArray(r?.items) ? r.items : [];
  const items = list.map(normalizeChange);
  const given = !Array.isArray(r) ? num(r?.pending_count) : null;
  return { items, pending_count: given ?? items.filter(i => i.status === 'pending').length };
}

/** 没写 kind 时按值猜 */
export function diffKind(item: ReviewDiffItem): ReviewDiffKind {
  if (item.kind) return item.kind;
  const vals = [item.before, item.after].filter(v => v !== null && v !== undefined);
  if (vals.some(v => Array.isArray(v))) return 'list';
  if (vals.some(v => typeof v === 'object')) return 'json';
  if (vals.some(v => typeof v === 'string' && (v.includes('\n') || v.length > 80))) return 'text';
  return 'value';
}

export function formatValue(v: unknown): string {
  if (v === null || v === undefined || v === '') return '（空）';
  if (typeof v === 'boolean') return v ? '是' : '否';
  if (typeof v === 'object') return JSON.stringify(v);
  return String(v);
}

/** text / json 项转成逐行比较的文本 */
export function toText(v: unknown, kind: ReviewDiffKind): string {
  if (v === null || v === undefined) return '';
  if (kind === 'json') {
    if (typeof v === 'string') {
      try {
        return JSON.stringify(JSON.parse(v), null, 2);
      } catch {
        return v;
      }
    }
    return JSON.stringify(v, null, 2);
  }
  return typeof v === 'string' ? v : JSON.stringify(v, null, 2);
}

export interface DiffLine {
  type: 'same' | 'add' | 'del';
  text: string;
}

/** LCS 表上限（行数乘积）：超过就退化成「去掉公共头尾后整段删 + 整段加」，避免几万行的提示词把页面卡死 */
const LCS_CELL_LIMIT = 2_000_000;

/** 按行 diff（LCS）。先剥掉公共头尾，再对中间段做 LCS */
export function lineDiff(before: string, after: string): DiffLine[] {
  const a = before === '' ? [] : before.split('\n');
  const b = after === '' ? [] : after.split('\n');
  let start = 0;
  while (start < a.length && start < b.length && a[start] === b[start]) start += 1;
  let endA = a.length;
  let endB = b.length;
  while (endA > start && endB > start && a[endA - 1] === b[endB - 1]) {
    endA -= 1;
    endB -= 1;
  }
  const head: DiffLine[] = a.slice(0, start).map(text => ({ type: 'same', text }));
  const tail: DiffLine[] = a.slice(endA).map(text => ({ type: 'same', text }));
  const midA = a.slice(start, endA);
  const midB = b.slice(start, endB);
  const n = midA.length;
  const m = midB.length;

  if (n * m > LCS_CELL_LIMIT) {
    return [...head, ...midA.map(text => ({ type: 'del' as const, text })), ...midB.map(text => ({ type: 'add' as const, text })), ...tail];
  }

  // dp[i][j] = midA[i:] 与 midB[j:] 的 LCS 长度
  const dp: Uint32Array[] = Array.from({ length: n + 1 }, () => new Uint32Array(m + 1));
  for (let i = n - 1; i >= 0; i -= 1) {
    for (let j = m - 1; j >= 0; j -= 1) {
      dp[i][j] = midA[i] === midB[j] ? dp[i + 1][j + 1] + 1 : Math.max(dp[i + 1][j], dp[i][j + 1]);
    }
  }
  const mid: DiffLine[] = [];
  let i = 0;
  let j = 0;
  while (i < n && j < m) {
    if (midA[i] === midB[j]) {
      mid.push({ type: 'same', text: midA[i] });
      i += 1;
      j += 1;
    } else if (dp[i + 1][j] >= dp[i][j + 1]) {
      mid.push({ type: 'del', text: midA[i] });
      i += 1;
    } else {
      mid.push({ type: 'add', text: midB[j] });
      j += 1;
    }
  }
  while (i < n) {
    mid.push({ type: 'del', text: midA[i] });
    i += 1;
  }
  while (j < m) {
    mid.push({ type: 'add', text: midB[j] });
    j += 1;
  }
  return [...head, ...mid, ...tail];
}

export type CollapsedLine = DiffLine | { type: 'skip'; count: number };

/** 未变的长段折叠成「… 省略 N 行未变 …」，改动前后各留 context 行 */
export function collapseSame(lines: DiffLine[], context = 3): CollapsedLine[] {
  const keep = new Array<boolean>(lines.length).fill(false);
  lines.forEach((l, idx) => {
    if (l.type !== 'same') {
      for (let k = Math.max(0, idx - context); k <= Math.min(lines.length - 1, idx + context); k += 1) keep[k] = true;
    }
  });
  const out: CollapsedLine[] = [];
  let skipped = 0;
  lines.forEach((l, idx) => {
    if (keep[idx]) {
      if (skipped > 0) out.push({ type: 'skip', count: skipped });
      skipped = 0;
      out.push(l);
    } else {
      skipped += 1;
    }
  });
  if (skipped > 0) out.push({ type: 'skip', count: skipped });
  return out;
}

export function diffStats(lines: DiffLine[]): { added: number; removed: number } {
  return {
    added: lines.filter(l => l.type === 'add').length,
    removed: lines.filter(l => l.type === 'del').length,
  };
}

/** 数组项的增删（按值的字符串形式比较） */
export function listDiff(before: unknown, after: unknown): { added: string[]; removed: string[]; kept: string[] } {
  const a = (Array.isArray(before) ? before : []).map(v => formatValue(v));
  const b = (Array.isArray(after) ? after : []).map(v => formatValue(v));
  return {
    added: b.filter(v => !a.includes(v)),
    removed: a.filter(v => !b.includes(v)),
    kept: b.filter(v => a.includes(v)),
  };
}

export function statusMeta(s: ReviewStatus): { label: string; type: 'warning' | 'success' | 'danger' | 'info' } {
  switch (s) {
    case 'pending':
      return { label: '待复核', type: 'warning' };
    case 'approved':
      return { label: '已通过', type: 'success' };
    case 'rejected':
      return { label: '已拒绝', type: 'danger' };
    default:
      return { label: '已撤回', type: 'info' };
  }
}

export function requesterLabel(c: Pick<ReviewChange, 'requested_by_me' | 'requested_by_name' | 'requested_by'>): string {
  if (c.requested_by_me) return '我';
  return c.requested_by_name ?? (c.requested_by !== null ? `用户 #${c.requested_by}` : '未知');
}

export function reviewerLabel(c: Pick<ReviewChange, 'reviewed_by_name' | 'reviewed_by'>): string {
  return c.reviewed_by_name ?? (c.reviewed_by !== null ? `用户 #${c.reviewed_by}` : '—');
}

export function formatTime(iso: string | null): string {
  if (!iso) return '—';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return iso;
  const p = (n: number) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())} ${p(d.getHours())}:${p(d.getMinutes())}`;
}

/** 后端错误体 {code, message} → 给人看的一句话 */
export function reviewErrorMessage(e: unknown, fallback = '操作失败'): string {
  const data = (e as { response?: { data?: { message?: unknown; code?: unknown } } })?.response?.data;
  if (data && typeof data.message === 'string' && data.message.trim() !== '') return data.message;
  const msg = (e as Error)?.message;
  return typeof msg === 'string' && msg !== '' ? msg : fallback;
}

/** 后端错误码（没有返回 null） */
export function reviewErrorCode(e: unknown): string | null {
  const code = (e as { response?: { data?: { code?: unknown } } })?.response?.data?.code;
  return typeof code === 'string' ? code : null;
}
