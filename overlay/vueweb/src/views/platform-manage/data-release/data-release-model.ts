/**
 * 平台端「到期与数据释放」的类型和纯函数（契约 product/67，字段以 R-A 的接口说明为准）。不引 vue，node 里可单测。
 * 查不到的一律显示「没查到」，不写成 0；日期是北京时间，时间换成北京时间显示。
 */
export const PERM_VIEW = 'ops:customer:data-release:view';
export const PERM_EDIT = 'ops:customer:data-release:edit';
export const PERM_APPROVE = 'ops:customer:data-release:approve';
export const PERM_REQUEST_VIEW = 'ops:customer:ops-request:view';
export const PERM_REQUEST_APPROVE = 'ops:customer:ops-request:approve';
export const DASH = '—';
export const UNKNOWN = '没查到';

type Rec = Record<string, unknown>;
const rec = (v: unknown): Rec => (v && typeof v === 'object' && !Array.isArray(v) ? (v as Rec) : {});
const list = (v: unknown): Rec[] => (Array.isArray(v) ? v.filter((x) => x && typeof x === 'object').map(rec) : []);
const num = (v: unknown): number | null => (typeof v === 'number' && Number.isFinite(v) ? v : null);
const str = (v: unknown): string | null => (typeof v === 'string' && v !== '' ? v : null);
const strs = (v: unknown): string[] => (Array.isArray(v) ? v.filter((x): x is string => typeof x === 'string') : []);

export type CaseAction = 'extend' | 'pause' | 'unpause' | 'restore' | 'force' | 'phone';
export const CASE_ACTIONS: { key: CaseAction; label: string }[] = [
  { key: 'restore', label: '恢复使用' },
  { key: 'extend', label: '延长' },
  { key: 'pause', label: '暂停清理' },
  { key: 'unpause', label: '取消暂停' },
  { key: 'phone', label: '登记电话' },
  { key: 'force', label: '人工放行' },
];

export interface CaseHold {
  code: string;
  label: string;
  count: number | null;
  unknown: boolean;
}
export interface CaseRow {
  id: number;
  company_id: number | null;
  company_name: string | null;
  edition: string | null;
  expired_on: string | null;
  frozen_on: string | null;
  status: string;
  next_action: string | null;
  next_on: string | null;
  days_left: number | null;
  records: number | null;
  storage_mb: number | null;
  notice: { sent: number; delivered: number; failed: number } | null;
  holds: CaseHold[];
  held: boolean;
  paused: boolean;
  paused_reason: string | null;
  manual_required: boolean;
  can: CaseAction[];
}
export interface NoticeRow {
  id: number | null;
  company_id: number | null;
  company_name: string | null;
  kind: string | null;
  day_mark: number | null;
  channel: string | null;
  status: string | null;
  error: string | null;
  at: string | null;
  content: string | null;
}
export interface CaseEvent {
  action: string;
  from: string | null;
  to: string | null;
  actor: string | null;
  at: string | null;
}
export interface CaseDetail extends CaseRow {
  events: CaseEvent[];
  notices: NoticeRow[];
}
export interface Page<T> {
  items: T[];
  total: number;
}
export interface CasePage extends Page<CaseRow> {
  summary: { buffer: number | null; kept: number | null; purge_soon: number | null; held: number | null };
}
export interface BatchRow {
  id: number;
  batch_no: string;
  kind: string;
  status: string;
  count: number | null;
  items: { case_id: number | null; company_id: number | null; company_name: string | null }[];
  created_at: string | null;
  approved_at: string | null;
  expires_at: string | null;
  can: string[];
}
export interface Runtime {
  site: string | null;
  site_ok: boolean | null;
  enabled: boolean | null;
  freeze_enabled: boolean | null;
  purge_enabled: boolean | null;
  paused: boolean | null;
  paused_reason: string | null;
  last_tick_at: string | null;
  clock_alert: string | null;
  gateway_alert: string | null;
  gates: Gate[];
  freeze_gates: Gate[];
}
export interface Gate {
  code: string;
  label: string;
  ok: boolean;
  detail: string;
}
export type RuleValue = number | boolean | string | number[];
export type RuleConfig = Record<string, RuleValue>;
export interface RuleVersion {
  version: number;
  status: string | null;
  config: RuleConfig;
  effective_from: string | null;
  reason: string | null;
}
export interface Rules {
  active: RuleVersion | null;
  defaults: RuleConfig;
  limits: Record<string, [number, number]>;
  labels: Record<string, string>;
  history: RuleVersion[];
  pending: boolean;
  auto: { allowed: boolean; good_batches: number | null; need: number | null };
}

function need(raw: unknown): Rec {
  const r = rec(raw);
  if (!Array.isArray(r.items)) throw new Error('接口返回的内容不完整，请重新加载');
  return r;
}

export function normalizeCase(raw: unknown): CaseRow {
  const r = rec(raw);
  const ed = rec(r.edition_from);
  const no = r.notice && typeof r.notice === 'object' ? rec(r.notice) : null;
  return {
    id: num(r.id) ?? 0,
    company_id: num(r.company_id),
    company_name: str(r.company_name),
    edition: str(ed.name) ?? str(ed.code),
    expired_on: str(r.expired_on),
    frozen_on: str(r.frozen_on),
    status: str(r.status) ?? '',
    next_action: str(r.next_action),
    next_on: str(r.next_on),
    days_left: num(r.days_left),
    records: num(r.records),
    storage_mb: num(r.storage_mb),
    notice: no ? { sent: num(no.sent) ?? 0, delivered: num(no.delivered) ?? 0, failed: num(no.failed) ?? 0 } : null,
    holds: list(r.holds).map((h) => ({ code: String(h.code ?? ''), label: str(h.label) ?? String(h.code ?? '未知原因'), count: num(h.count), unknown: h.unknown === true })),
    held: r.held === true,
    paused: r.paused === true,
    paused_reason: str(r.paused_reason),
    manual_required: r.manual_required === true,
    can: strs(r.can).filter((k): k is CaseAction => CASE_ACTIONS.some((a) => a.key === k)),
  };
}
export function normalizeNotice(raw: unknown): NoticeRow {
  const r = rec(raw);
  return { id: num(r.id), company_id: num(r.company_id), company_name: str(r.company_name), kind: str(r.kind), day_mark: num(r.day_mark), channel: str(r.channel), status: str(r.status), error: str(r.error), at: str(r.at), content: str(r.content) };
}
export function normalizeDetail(raw: unknown): CaseDetail {
  const r = rec(raw);
  if (num(r.id) === null) throw new Error('接口返回的内容不完整，请重新加载');
  return {
    ...normalizeCase(r),
    events: list(r.events).map((e) => ({ action: String(e.action ?? ''), from: str(e.from_status), to: str(e.to_status), actor: str(e.actor) ?? (num(e.actor) === null ? null : `员工 ${e.actor}`), at: str(e.at) })),
    notices: list(r.notices).map(normalizeNotice),
  };
}
export function normalizeCases(raw: unknown): CasePage {
  const r = need(raw);
  const s = rec(r.summary);
  const items = list(r.items).map(normalizeCase);
  return { items, total: num(r.total) ?? items.length, summary: { buffer: num(s.buffer), kept: num(s.kept), purge_soon: num(s.purge_soon), held: num(s.held) } };
}
export function normalizeNotices(raw: unknown): Page<NoticeRow> {
  const r = need(raw);
  const items = list(r.items).map(normalizeNotice);
  return { items, total: num(r.total) ?? items.length };
}
export function normalizeBatches(raw: unknown): Page<BatchRow> {
  const r = need(raw);
  const items = list(r.items).map((b) => ({
    id: num(b.id) ?? 0,
    batch_no: str(b.batch_no) ?? `#${b.id ?? '?'}`,
    kind: str(b.kind) ?? '',
    status: str(b.status) ?? '',
    count: num(b.count),
    items: list(b.items).map((c) => ({ case_id: num(c.case_id), company_id: num(c.company_id), company_name: str(c.company_name) })),
    created_at: str(b.created_at),
    approved_at: str(b.approved_at),
    expires_at: str(b.expires_at),
    can: strs(b.can),
  }));
  return { items, total: num(r.total) ?? items.length };
}
const bool = (v: unknown): boolean | null => (typeof v === 'boolean' ? v : null);
const normalizeGates = (raw: unknown): Gate[] => list(raw).map((g) => ({ code: String(g.code ?? ''), label: str(g.label) ?? String(g.code ?? ''), ok: g.ok === true, detail: str(g.detail) ?? '' }));
export function normalizeRuntime(raw: unknown): Runtime {
  const r = rec(raw);
  return {
    site: str(r.site),
    site_ok: bool(r.site_ok),
    enabled: bool(r.enabled),
    freeze_enabled: bool(r.freeze_enabled),
    purge_enabled: bool(r.purge_enabled),
    paused: bool(r.paused),
    paused_reason: str(r.paused_reason),
    last_tick_at: str(r.last_tick_at),
    clock_alert: str(r.clock_alert),
    gateway_alert: str(r.gateway_alert),
    gates: normalizeGates(r.gates),
    freeze_gates: normalizeGates(r.freeze_gates),
  };
}

// ---------------------------------------------------------------- 规则

export interface RuleField {
  key: string;
  label: string;
  type: 'number' | 'days' | 'switch' | 'approval';
  unit?: string;
}
export const RULE_CARDS: { title: string; note?: string; fields: RuleField[] }[] = [
  {
    title: '平台套餐',
    fields: [
      { key: 'plan.buffer_days', label: '到期后缓冲', type: 'number', unit: '天' },
      { key: 'plan.keep_days', label: '停用后数据保留', type: 'number', unit: '天' },
      { key: 'plan.remind_before', label: '到期前几天提醒', type: 'days' },
      { key: 'plan.allow_stay_free', label: '允许改用免费版', type: 'switch' },
    ],
  },
  {
    title: '市场订阅应用',
    note: '到期后宽限 7 天、只读 30 天是固定的，这里不能改。',
    fields: [
      { key: 'market.retention_days', label: '停用后保留', type: 'number', unit: '天' },
      { key: 'market.trash_days', label: '删除后留底', type: 'number', unit: '天' },
    ],
  },
  { title: '附加项', note: '到期只停用功能，不单独删数据。', fields: [] },
  {
    title: '提醒',
    fields: [
      { key: 'notice.buffer_every_days', label: '缓冲期每隔几天提醒', type: 'number', unit: '天' },
      { key: 'notice.buffer_daily_last', label: '最后几天改成每天提醒', type: 'number', unit: '天' },
      { key: 'notice.purge_before', label: '清除前几天提醒', type: 'days' },
    ],
  },
  {
    title: '分批和审批',
    fields: [
      { key: 'batch.freeze_max', label: '一批最多停用', type: 'number', unit: '家' },
      { key: 'batch.purge_max', label: '一批最多清除', type: 'number', unit: '家' },
      { key: 'batch.approval', label: '清除名单怎么批', type: 'approval' },
      { key: 'hold.max_days', label: '被挡住多久转人工处理', type: 'number', unit: '天' },
    ],
  },
];
const FIELDS = RULE_CARDS.flatMap((c) => c.fields);

function normalizeConfig(raw: unknown): RuleConfig {
  const out: RuleConfig = {};
  for (const [k, v] of Object.entries(rec(raw))) {
    if (typeof v === 'number' || typeof v === 'boolean' || typeof v === 'string') out[k] = v;
    else if (Array.isArray(v) && v.every((x) => typeof x === 'number')) out[k] = v as number[];
  }
  return out;
}
function normalizeVersion(raw: unknown): RuleVersion | null {
  const r = rec(raw);
  const version = num(r.version);
  return version === null ? null : { version, status: str(r.status), config: normalizeConfig(r.config), effective_from: str(r.effective_from), reason: str(r.reason) };
}
export function normalizeRules(raw: unknown): Rules {
  const r = rec(raw);
  const defaults = normalizeConfig(r.defaults);
  if (!Object.keys(defaults).length) throw new Error('接口返回的内容不完整，请重新加载');
  const limits: Rules['limits'] = {};
  for (const [k, v] of Object.entries(rec(r.limits))) if (Array.isArray(v) && num(v[0]) !== null && num(v[1]) !== null) limits[k] = [v[0] as number, v[1] as number];
  const auto = rec(r.auto);
  return {
    active: normalizeVersion(r.active),
    defaults,
    limits,
    labels: Object.fromEntries(Object.entries(rec(r.labels)).filter((e): e is [string, string] => typeof e[1] === 'string')),
    history: list(r.history).map(normalizeVersion).filter((v): v is RuleVersion => v !== null),
    pending: Boolean(r.pending),
    auto: { allowed: auto.allowed === true, good_batches: num(auto.good_batches), need: num(auto.need) },
  };
}

export const currentConfig = (r: Rules): RuleConfig => ({ ...r.defaults, ...r.active?.config });
export const fieldLabel = (key: string, labels: Record<string, string> = {}) => labels[key] ?? FIELDS.find((f) => f.key === key)?.label ?? key;

/** 「30、15，7」这样的输入 → 从大到小、去重；有不认识的内容返回 null */
export function parseDays(text: string): number[] | null {
  const parts = text.split(/[\s,，、]+/).filter(Boolean);
  if (!parts.length || parts.some((p) => !/^\d{1,3}$/.test(p) || Number(p) < 1 || Number(p) > 365)) return null;
  return [...new Set(parts.map(Number))].sort((a, b) => b - a);
}
export function valueText(key: string, v: RuleValue | undefined | null): string {
  if (v === undefined || v === null) return UNKNOWN;
  if (Array.isArray(v)) return v.length ? `${v.join('、')} 天` : '不提醒';
  if (typeof v === 'boolean') return v ? '允许' : '不允许';
  if (key === 'batch.approval') return v === 'auto' ? '到时间自动执行' : '每批由人批准';
  const unit = FIELDS.find((f) => f.key === key)?.unit;
  return unit ? `${v} ${unit}` : String(v);
}
/** 只提交真正改了的键；第一次启用（没有生效的规则）时全部提交 */
export function changedConfig(r: Rules, form: RuleConfig): RuleConfig {
  const now = currentConfig(r);
  const out: RuleConfig = {};
  for (const f of FIELDS) {
    if (!(f.key in r.defaults) || form[f.key] === undefined) continue;
    if (!r.active || JSON.stringify(form[f.key]) !== JSON.stringify(now[f.key])) out[f.key] = form[f.key];
  }
  return out;
}
export function configError(r: Rules, form: RuleConfig): string | null {
  for (const f of FIELDS) {
    if (!(f.key in r.defaults)) continue;
    const v = form[f.key];
    if (f.type === 'number') {
      const lim = r.limits[f.key];
      if (typeof v !== 'number' || !Number.isInteger(v)) return `「${fieldLabel(f.key, r.labels)}」要填整数`;
      if (lim && (v < lim[0] || v > lim[1])) return `「${fieldLabel(f.key, r.labels)}」只能填 ${lim[0]} 到 ${lim[1]}`;
    }
    if (f.type === 'days' && !Array.isArray(v)) return `「${fieldLabel(f.key, r.labels)}」请填 1 到 365 的天数，用顿号隔开`;
    if (f.type === 'approval' && v === 'auto' && !r.auto.allowed && currentConfig(r)[f.key] !== 'auto') return '还不能改成自动执行';
  }
  return null;
}
export interface RulePreview {
  diff: { key: string; label: string; before: RuleValue | null; after: RuleValue | null }[];
  later: number | null;
  unchanged: number | null;
  items: { company_name: string; before: string; after: string }[];
  note: string | null;
}
export function normalizePreview(raw: unknown): RulePreview {
  const r = rec(raw);
  if (!Array.isArray(r.diff)) throw new Error('影响预览没有算出来，请重试');
  return {
    diff: list(r.diff).map((d) => ({ key: String(d.key ?? ''), label: str(d.label) ?? fieldLabel(String(d.key ?? '')), before: (d.before ?? null) as RuleValue | null, after: (d.after ?? null) as RuleValue | null })),
    later: num(r.later),
    unchanged: num(r.unchanged),
    items: list(r.items).map((i) => ({ company_name: str(i.company_name) ?? `企业 ${i.company_id ?? '?'}`, before: str(i.before) ?? DASH, after: str(i.after) ?? DASH })),
    note: str(r.note),
  };
}

// ---------------------------------------------------------------- 文字

export const STATUS_TEXT: Record<string, string> = { BUFFER: '缓冲中', KEPT: '已冻结', PURGING: '清除中', PURGED: '已清除', RECOVERED: '已恢复' };
export const statusText = (s: string | null) => (s ? (STATUS_TEXT[s] ?? '状态未知') : DASH);
export const nextText = (a: string | null) => (a ? ({ FREEZE: '停用', PURGE: '清除数据', EXPIRE: '到期' }[a] ?? '不认识的步骤') : DASH);
export function leftText(r: Pick<CaseRow, 'days_left' | 'next_action' | 'paused'>): string {
  if (!r.next_action) return DASH;
  if (r.paused) return '已暂停';
  if (r.days_left === null) return UNKNOWN;
  return r.days_left > 0 ? `${r.days_left} 天` : '已到日';
}
export function recordsText(v: number | null): string {
  if (v === null) return `数据量${UNKNOWN}`;
  return v >= 10000 ? `${Number((v / 10000).toFixed(1))} 万条` : `${v} 条`;
}
export function sizeText(mb: number | null): string {
  if (mb === null) return `大小${UNKNOWN}`;
  return mb >= 1024 ? `${Number((mb / 1024).toFixed(1))} GB` : `${Number(mb.toFixed(1))} MB`;
}
export const dataText = (r: Pick<CaseRow, 'records' | 'storage_mb'>) => `${recordsText(r.records)} / ${sizeText(r.storage_mb)}`;
export function noticeSummary(n: CaseRow['notice']): { text: string; bad: boolean } {
  if (!n) return { text: UNKNOWN, bad: true };
  if (!n.sent) return { text: '还没发过', bad: false };
  // 短信只知道发出、不知道收到，所以不写「送达」；联系上 = 电话打通，或对方管理员打开过停用说明
  return { text: `${n.delivered ? '已联系上' : '没联系上'}（发出 ${n.sent}${n.failed ? `，失败 ${n.failed}` : ''}）`, bad: n.delivered === 0 };
}
export function holdText(h: CaseHold): string {
  if (h.unknown) return h.label.includes(UNKNOWN) ? h.label : `${h.label}：${UNKNOWN}`;
  return h.count ? `${h.label}（${h.count}）` : h.label;
}
export const companyText = (r: { company_id: number | null; company_name: string | null }) => `${r.company_name ?? '（没有名称）'} #${r.company_id ?? '?'}`;
export const channelText = (c: string | null) => (c ? ({ INBOX: '站内信', SITE: '站内信', MESSAGE: '站内信', SMS: '短信', PHONE: '电话', BANNER: '页面横幅' }[c] ?? c) : DASH);
export const noticeKindText = (k: string | null) => (k ? ({ UPCOMING: '快到期', BUFFER: '缓冲期提醒', FREEZE: '停用提醒', FROZEN: '已停用', PURGE: '清除提醒', PURGED: '已清除' }[k] ?? k) : DASH);
export function noticeStatus(s: string | null): { text: string; type: 'success' | 'danger' | 'info' | 'warning' } {
  if (s === 'DELIVERED' || s === 'REACHED') return { text: '已联系上', type: 'success' };
  if (s === 'SENT') return { text: '已发出', type: 'info' };
  if (s === 'PENDING' || s === 'QUEUED') return { text: '等发送', type: 'info' };
  if (s === 'FAILED') return { text: '失败', type: 'danger' };
  return { text: '状态未知', type: 'warning' };
}
export const batchKindText = (k: string) => ({ PURGE: '清除数据', FREEZE: '停用' })[k] ?? '不认识的批次';
export const batchStatusText = (s: string) => ({ DRAFT: '等提交', SUBMITTED: '等批准', PENDING: '等批准', APPROVED: '已批准', RUNNING: '执行中', DONE: '已完成', FAILED: '有失败', EXPIRED: '已过期', CANCELLED: '已取消', REJECTED: '已拒绝' })[s] ?? '状态未知';
export const eventText = (a: string) => ({ OPENED: '开始缓冲', CREATED: '开始缓冲', FROZEN: '停用', RECOVERED: '恢复', EXTENDED: '延长', PAUSED: '暂停清理', UNPAUSED: '取消暂停', PURGING: '开始清除', PURGED: '清除完成', PHONE_NOTICE: '登记电话', FORCED: '人工放行' })[a] ?? a;

/** 任何时区的时间都换成北京时间显示 */
export function timeText(v: string | null): string {
  if (!v) return DASH;
  if (/^\d{4}-\d{2}-\d{2}$/.test(v)) return v;
  if (!/(Z|[+-]\d{2}:?\d{2})$/.test(v)) return v.replace('T', ' ').slice(0, 16);
  const t = Date.parse(v);
  return Number.isNaN(t) ? DASH : new Date(t + 8 * 3600 * 1000).toISOString().replace('T', ' ').slice(0, 16);
}
export function reasonError(text: string): string | null {
  const t = text.trim();
  if (t.length < 4) return '请写明原因，至少 4 个字';
  return t.length > 500 ? '原因不超过 500 字' : null;
}

/** 人工放行只能放行这两种原因，而且要真的挡着 */
const FORCE_CODES = ['APPROVAL_RUNNING', 'ORDER_PENDING'];
export const forceHolds = (r: CaseRow): CaseHold[] => r.holds.filter((h) => FORCE_CODES.includes(h.code));

/** 409 RELEASE_GATES → 一句话加没满足的几条；别的错误返回 null */
export function gatesError(e: unknown): string | null {
  const d = rec(rec(rec(e).response).data);
  if (d.code !== 'RELEASE_GATES') return null;
  const miss = (Array.isArray(rec(d.data).missing) ? (rec(d.data).missing as unknown[]) : [])
    .map((m) => (typeof m === 'string' ? m : [str(rec(m).label) ?? str(rec(m).code), str(rec(m).detail)].filter(Boolean).join('：')))
    .filter(Boolean);
  return `${str(d.message) ?? '前提没满足，现在不能批准'}${miss.length ? `（${miss.join('；')}）` : ''}`;
}

export interface CaseFilters {
  status: string;
  held: boolean;
  edition: string;
  days_max: number | null;
  company_id: string;
}
export const emptyFilters = (): CaseFilters => ({ status: '', held: false, edition: '', days_max: null, company_id: '' });
export function caseQuery(f: CaseFilters, page: number, per: number): Record<string, string | number> {
  const q: Record<string, string | number> = { page, per_page: per };
  if (f.status) q.status = f.status;
  if (f.held) q.held = 1;
  if (f.edition) q.edition = f.edition;
  if (f.days_max !== null) q.days_max = f.days_max;
  if (f.company_id.trim()) q.company_id = f.company_id.trim();
  return q;
}
export const filterError = (f: CaseFilters) => (f.company_id.trim() && !/^\d{1,10}$/.test(f.company_id.trim()) ? '企业编号只能是数字' : null);

/** 导出清单：防止表格软件把内容当公式执行 */
export function toCsv(rows: CaseRow[]): string {
  const cell = (v: unknown) => {
    let s = String(v ?? '');
    if (/^[=+\-@\t\r]/.test(s)) s = `'${s}`;
    return `"${s.replace(/"/g, '""')}"`;
  };
  const head = ['企业编号', '企业名称', '原版本', '到期日', '阶段', '下一步', '下一步日期', '还剩', '记录数', '占用 MB', '通知', '挡住原因', '已暂停'];
  const body = rows.map((r) => [r.company_id, r.company_name, r.edition, r.expired_on, statusText(r.status), nextText(r.next_action), r.next_on, leftText(r), r.records ?? UNKNOWN, r.storage_mb ?? UNKNOWN, noticeSummary(r.notice).text, r.holds.map(holdText).join('；'), r.paused ? '是' : '否']);
  return `\uFEFF${[head, ...body].map((l) => l.map(cell).join(',')).join('\r\n')}`;
}

/** 单家动作弹窗的说明；写清影响哪家、多少数据 */
export function actionTip(a: CaseAction, r: CaseRow): string {
  const who = `${companyText(r)}，${dataText(r)}`;
  const two = '提交后要另一位员工批准才会执行。';
  switch (a) {
    case 'extend':
      return `${who}。现在 ${r.next_on ?? '（没查到日期）'} ${nextText(r.next_action)}，延长后往后推，不能往前改。${two}`;
    case 'pause':
      return `${who}。暂停后不会停用、也不会清除，直到取消暂停。${two}`;
    case 'unpause':
      return `${who}。取消暂停后继续按日期${nextText(r.next_action)}（${r.next_on ?? '没查到日期'}）。${two}`;
    case 'restore':
      return `${who}。批准后企业可以重新使用，数据不清除。${two}`;
    case 'force':
      return `${who}。人工放行后，系统会继续${nextText(r.next_action)}。只能放行「在办审批」和「没付款的订单」这两种原因，请先和客户确认。${two}`;
    default:
      return `${who}。请填写电话打通了没有。登记后马上生效，作为清除前是否通知到客户的依据。`;
  }
}
