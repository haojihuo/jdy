/**
 * 「已删除系统留底」页的类型与纯函数（契约 product/60 §3.2）。不引 vue / axios，node 里可单测。
 * 后端缺字段时宁可显示「—」「未统计」，不猜数、不显示 0。
 */

export const PERM_EDIT = 'ops:customer:system-trash:edit';
export const PERM_REQUEST_VIEW = 'ops:customer:ops-request:view';
export const PERM_REQUEST_APPROVE = 'ops:customer:ops-request:approve';

export const TRASH_ACTIONS = ['recover-system', 'extend-system-trash'] as const;
export type TrashAction = (typeof TRASH_ACTIONS)[number];

export const ACTION_LABEL: Record<TrashAction, string> = { 'recover-system': '找回', 'extend-system-trash': '延长保留' };

export const DASH = '—';

export interface PendingRequest {
  id: number | string | null;
  action: string;
  status: string;
  requested_by_name: string | null;
  requested_at: string | null;
}

export interface TrashRow {
  trash_id: number | null;
  company_id: number | null;
  company_name: string | null;
  company_code: string | null;
  system_id: number | null;
  name: string | null;
  deleted_by: number | null;
  deleted_by_name: string | null;
  deleted_at: string | null;
  expires_at: string | null;
  days_left: number | null;
  column_count: number | null;
  form_count: number | null;
  record_count: number | null;
  file_count: number | null;
  file_bytes: number | null;
  status: string;
  pending_request: PendingRequest | null;
}

export interface TrashPage {
  items: TrashRow[];
  total: number;
  /** null = 后端没说 */
  purge_enabled: boolean | null;
  months: number | null;
}

export interface TrashSettings {
  months: number | null;
  reason: string | null;
  updated_at: string | null;
}

export type TrashSort = 'expires_at' | '-expires_at' | 'deleted_at' | '-deleted_at';

export interface TrashFilters {
  company: string;
  name: string;
  deleted_by: string;
  deleted_range: [string, string] | null;
  days_left_min: number | null;
  days_left_max: number | null;
  status: string;
}

export type TrashQuery = Record<string, string | number>;

export interface StatusMeta {
  text: string;
  type: 'success' | 'warning' | 'danger' | 'info' | 'primary';
}

export const STATUS_OPTIONS: { value: string; label: string }[] = [
  { value: 'KEPT', label: '留底中' },
  { value: 'RECOVERING', label: '找回审批中' },
  { value: 'RECOVERED', label: '已找回' },
  { value: 'PURGING', label: '清理中' },
  { value: 'PURGED', label: '已清理' },
];

const obj = (v: unknown): Record<string, unknown> | null => (v && typeof v === 'object' && !Array.isArray(v) ? (v as Record<string, unknown>) : null);

function str(v: unknown): string | null {
  if (typeof v !== 'string' && typeof v !== 'number') return null;
  const s = String(v).trim();
  return s === '' ? null : s;
}

function num(v: unknown): number | null {
  if (typeof v !== 'number' && (typeof v !== 'string' || v.trim() === '')) return null;
  const n = Number(v);
  return Number.isFinite(n) ? n : null;
}

export function normalizeRow(raw: unknown): TrashRow {
  const r = obj(raw) ?? {};
  const p = obj(r.pending_request);
  return {
    trash_id: num(r.trash_id),
    company_id: num(r.company_id),
    company_name: str(r.company_name),
    company_code: str(r.company_code),
    system_id: num(r.system_id),
    name: str(r.name),
    deleted_by: num(r.deleted_by),
    deleted_by_name: str(r.deleted_by_name),
    deleted_at: str(r.deleted_at),
    expires_at: str(r.expires_at),
    days_left: num(r.days_left),
    column_count: num(r.column_count),
    form_count: num(r.form_count),
    record_count: num(r.record_count),
    file_count: num(r.file_count),
    file_bytes: num(r.file_bytes),
    status: (str(r.status) ?? '').toUpperCase(),
    pending_request: p
      ? {
          id: num(p.id) ?? str(p.id),
          action: str(p.action) ?? '',
          status: str(p.status) ?? '',
          requested_by_name: str(p.requested_by_name),
          requested_at: str(p.requested_at),
        }
      : null,
  };
}

/** 没有 items 数组说明返回不对：抛错走「加载失败」，不能当成「没有数据」 */
export function normalizeTrashPage(raw: unknown): TrashPage {
  const r = obj(raw);
  if (!r || !Array.isArray(r.items)) throw new Error('留底列表返回的内容不完整，请稍后重试');
  return {
    items: r.items.map(normalizeRow),
    total: num(r.total) ?? r.items.length,
    purge_enabled: typeof r.purge_enabled === 'boolean' ? r.purge_enabled : null,
    months: num(r.months),
  };
}

export function normalizeSettings(raw: unknown): TrashSettings {
  const r = obj(raw) ?? {};
  return { months: num(r.months), reason: str(r.reason), updated_at: str(r.updated_at) };
}

export function emptyFilters(): TrashFilters {
  return { company: '', name: '', deleted_by: '', deleted_range: null, days_left_min: null, days_left_max: null, status: '' };
}

/** 筛选条件本身写错了（不发请求） */
export function filterError(f: TrashFilters): string | null {
  if (f.days_left_min !== null && f.days_left_max !== null && f.days_left_min > f.days_left_max) return '剩余天数：前面的数不能比后面的大';
  return null;
}

/** 筛选 → 请求参数，空的不带 */
export function buildQuery(f: TrashFilters, page: number, perPage: number, sort: TrashSort): TrashQuery {
  const q: TrashQuery = { page, per_page: perPage, sort };
  const text = { company: f.company, name: f.name, deleted_by: f.deleted_by, status: f.status };
  for (const [k, v] of Object.entries(text)) if (v && v.trim()) q[k] = v.trim();
  if (f.deleted_range?.[0]) q.deleted_from = f.deleted_range[0];
  if (f.deleted_range?.[1]) q.deleted_to = f.deleted_range[1];
  if (typeof f.days_left_min === 'number') q.days_left_min = f.days_left_min;
  if (typeof f.days_left_max === 'number') q.days_left_max = f.days_left_max;
  return q;
}

export function hasFilters(f: TrashFilters): boolean {
  return Object.keys(buildQuery(f, 1, 1, 'expires_at')).length > 3;
}

export function statusMeta(row: Pick<TrashRow, 'status' | 'pending_request'>): StatusMeta {
  if (row.status === 'KEPT') {
    return row.pending_request?.action === 'recover-system' ? { text: '找回审批中', type: 'warning' } : { text: '留底中', type: 'primary' };
  }
  if (row.status === 'RECOVERED') return { text: '已找回', type: 'success' };
  if (row.status === 'PURGING') return { text: '清理中', type: 'danger' };
  if (row.status === 'PURGED') return { text: '已清理', type: 'info' };
  return { text: '状态未知', type: 'info' };
}

/** 能不能对这一行发起找回 / 延长：只有「留底中」、没有在走的审批、编号齐全 */
export function canRequest(row: TrashRow): boolean {
  return row.status === 'KEPT' && row.pending_request === null && row.trash_id !== null && row.company_id !== null;
}

/** 审批走到哪了（一行小字）；没有在走的返回 null */
export function pendingText(row: TrashRow): string | null {
  const p = row.pending_request;
  if (!p) return null;
  const what = ACTION_LABEL[p.action as TrashAction] ?? '审批';
  const step = p.status === 'executing' ? '已通过，正在执行' : '等另一位员工复核';
  return `${what}：${step}`;
}

export function daysLeft(row: Pick<TrashRow, 'status' | 'days_left'>): { text: string; urgent: boolean } | null {
  if (row.status !== 'KEPT' && row.status !== 'PURGING') return null;
  const d = row.days_left;
  if (d === null) return null;
  if (d < 0) return { text: `已过期 ${-d} 天`, urgent: true };
  if (d === 0) return { text: '今天到期', urgent: true };
  return { text: `还剩 ${d} 天`, urgent: d <= 30 };
}

export function count(v: number | null): string {
  return v === null ? DASH : v.toLocaleString('zh-CN');
}

export function bytes(v: number): string {
  if (v < 1024) return `${v} B`;
  const units = ['KB', 'MB', 'GB', 'TB'];
  let n = v / 1024;
  let i = 0;
  while (n >= 1024 && i < units.length - 1) {
    n /= 1024;
    i++;
  }
  return `${n >= 100 ? Math.round(n) : Number(n.toFixed(1))} ${units[i]}`;
}

/** 附件服务当时没统计到时是 null，不能显示成 0 */
export function filesText(row: Pick<TrashRow, 'file_count' | 'file_bytes'>): string {
  if (row.file_count === null && row.file_bytes === null) return '未统计';
  const n = row.file_count === null ? '个数未统计' : `${count(row.file_count)} 个`;
  return `${n} · ${row.file_bytes === null ? '占用未统计' : bytes(row.file_bytes)}`;
}

/** 统一显示北京时间：带时区的换算过来（company-service 可能按 UTC 输出），不带时区的当作已经是北京时间 */
export function timeText(v: string | null): string {
  if (!v) return DASH;
  const t = /(Z|[+-]\d{2}:?\d{2})$/.test(v) && v.length > 10 ? Date.parse(v) : Number.NaN;
  const text = Number.isNaN(t) ? v : new Date(t + 8 * 3600 * 1000).toISOString();
  return text.replace('T', ' ').slice(0, 16);
}

/** 顶部说明：开没开自动清理只看后端返回，不写死 */
export function bannerText(months: number | null, purge: boolean | null): { text: string; type: 'info' | 'warning' } {
  const keep = months === null ? '客户删除系统后，会先留底一段时间。' : `客户删除系统后留底 ${months} 个月。`;
  if (purge === false) return { text: `${keep}到期清理目前没有打开，到期了也不会自动删除。`, type: 'info' };
  if (purge === true) return { text: `${keep}到期清理已经打开，到期后会自动清掉，清掉就找不回来了。`, type: 'warning' };
  return { text: `${keep}没查到到期清理有没有打开，快到期的请先延长保留。`, type: 'warning' };
}

export function reasonError(reason: string): string | null {
  const n = reason.trim().length;
  if (n === 0) return '请写明原因';
  if (n < 4) return '原因至少写 4 个字';
  if (n > 500) return '原因不能超过 500 字';
  return null;
}

export function monthsError(v: number | null | undefined, max: number): string | null {
  return typeof v === 'number' && Number.isInteger(v) && v >= 1 && v <= max ? null : `请填 1 到 ${max} 之间的整数`;
}

interface ChangeLike {
  meta?: unknown;
}

const metaOf = (c: ChangeLike): Record<string, unknown> => obj(c.meta) ?? {};

export function isTrashChange(c: ChangeLike, trashId: number | null): boolean {
  const m = metaOf(c);
  if (!(TRASH_ACTIONS as readonly string[]).includes(String(m.action))) return false;
  return trashId === null || num(obj(m.params)?.trash_id) === trashId;
}

/** 复核通过了、但真正执行时没成功：双审组件的记录里只写「已通过」，要单独提醒 */
export function execFailure(c: ChangeLike): { reason: string; retryable: boolean } | null {
  const m = metaOf(c);
  if (m.raw_status !== 'failed') return null;
  return { reason: str(m.exec_status) ?? '执行失败', retryable: m.retryable === true };
}
