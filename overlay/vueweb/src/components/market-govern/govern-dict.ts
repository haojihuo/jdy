/**
 * 商品处理（契约 product/61）的叫法和页面侧判断。纯函数，不引 vue，node:test 直接跑。
 * 能不能做、谁能批一律以后端返回为准，这里只管说法和提交前的提醒。
 */

export type TagTone = 'success' | 'warning' | 'danger' | 'info' | 'primary';

/** 处理单的动作 */
export const REQUEST_ACTIONS: Record<string, string> = {
  PRODUCT_RELIST: '上架',
  PRODUCT_OFF_SHELF: '下架',
  PRODUCT_PAUSE: '暂停销售',
  PRODUCT_FORCE_DELETE: '强制删除',
  PRODUCT_RESTORE: '找回',
  PRODUCT_RECALL: '召回版本',
  JOINT_TERMINATE: '终止联合组合',
  PRODUCT_FORCE_DELIST: '下架',
};

export const requestActionName = (a?: string | null) => REQUEST_ACTIONS[String(a ?? '')] ?? '处理商品';

export const REQUEST_STATUS: Record<string, { label: string; type: TagTone }> = {
  PENDING: { label: '待审批', type: 'warning' },
  EXECUTING: { label: '执行中', type: 'primary' },
  APPROVED: { label: '已批准', type: 'success' },
  EXECUTED: { label: '已执行', type: 'success' },
  FAILED: { label: '执行失败', type: 'danger' },
  REJECTED: { label: '已驳回', type: 'info' },
  WITHDRAWN: { label: '已撤回', type: 'info' },
  EXPIRED: { label: '已过期', type: 'info' },
  STALE: { label: '已失效', type: 'info' },
};

export const APPEAL_STATUS: Record<string, { label: string; type: TagTone }> = {
  OPEN: { label: '待处理', type: 'warning' },
  ACCEPTED: { label: '申诉成立', type: 'success' },
  REJECTED: { label: '申诉不成立', type: 'info' },
  WITHDRAWN: { label: '伙伴已撤回', type: 'info' },
};

export const APPEAL_KINDS: Record<string, string> = { APPEAL: '申诉', RECTIFY: '已整改' };

export const HOLD_KINDS: Record<string, string> = {
  OFF: '平台下架',
  PAUSE: '平台暂停销售',
  EMERGENCY: '平台紧急暂停',
  DELETE: '等待删除',
};

export interface ReasonOption {
  value: string;
  label: string;
  /** 这几类才能紧急处理 */
  urgent?: boolean;
}

export const REASONS: ReasonOption[] = [
  { value: 'MALWARE', label: '恶意代码或安全漏洞', urgent: true },
  { value: 'DATA_LEAK', label: '泄露数据', urgent: true },
  { value: 'ILLEGAL', label: '违法违规内容', urgent: true },
  { value: 'INFRINGE', label: '侵权或抄袭' },
  { value: 'FALSE_AD', label: '虚假宣传' },
  { value: 'PRICE', label: '价格违规' },
  { value: 'QUALITY', label: '质量问题或大量投诉' },
  { value: 'ABANDONED', label: '长期无人维护' },
  { value: 'PARTNER_ASK', label: '伙伴自己申请' },
  { value: 'OTHER', label: '其他' },
];

export const reasonName = (c?: string | null) => REASONS.find((r) => r.value === c)?.label ?? '';

export const LEVELS = [
  { value: 'NONE', label: '不算违规' },
  { value: 'GENERAL', label: '一般违规' },
  { value: 'SEVERE', label: '严重违规' },
];

/** 下架、强制删除才分违规轻重 */
export const needsLevel = (action: string) => ['PRODUCT_OFF_SHELF', 'PRODUCT_FORCE_DELETE'].includes(action);
/** 现在能选哪几档：伙伴自己申请的只能不算违规；其余（含紧急）都由经办人选 */
export const levelAllowed = (level: string, reasonCode: string) => reasonCode !== 'PARTNER_ASK' || level === 'NONE';
/** 会让「付了钱还没装」的客户装不了的动作（契约 §6.5） */
export const mayStrand = (action: string) => ['PRODUCT_FORCE_DELETE', 'PRODUCT_RECALL'].includes(action);
export interface StrandedInfo {
  companies: number;
  payCents: number;
  needPlan: boolean;
}
/** 预览里的 stranded；没有或 0 家返回 null */
export function strandedInfo(raw: unknown): StrandedInfo | null {
  const s = (raw ?? {}) as Record<string, unknown>;
  const companies = Number(s.companies) || 0;
  return companies > 0 ? { companies, payCents: Number(s.pay_cents) || 0, needPlan: Boolean(s.need_plan) } : null;
}
export const MAX_PLAN = 300;
/** 后端把「有几家付了钱还没装、会怎样」写在 will 里：拿出来单独醒目显示，其余照常列；后端没写就用通用说法 */
export function splitStranded(will: string[], s: StrandedInfo | null): { lines: string[]; note: string } {
  if (!s) return { lines: will, note: '' };
  const hit = will.find((x) => x.includes('付了钱还没装'));
  return { lines: will.filter((x) => x !== hit), note: hit ?? `有 ${s.companies} 个客户付了钱还没装${s.needPlan ? '，处理后装不了，可以申请退款' : ''}` };
}

/** 只有强制删除能走紧急（紧急暂停是另一个按钮） */
export const canUrgent = (action: string, reasonCode: string) =>
  action === 'PRODUCT_FORCE_DELETE' && Boolean(REASONS.find((r) => r.value === reasonCode)?.urgent);

export interface RequestDraft {
  action: string;
  reason_code: string;
  reason: string;
  level?: string;
  version_id?: number | null;
}

/** 提交前先说清楚少了什么；返回空 = 可以提交 */
export function draftProblem(d: RequestDraft): string {
  if (!d.reason_code) return '先选原因分类';
  const n = [...d.reason.trim()].length;
  if (!n) return '先写原因';
  if (d.reason_code === 'OTHER' && n < 10) return '选「其他」时，原因至少写 10 个字';
  if (d.action === 'PRODUCT_RECALL' && !d.version_id) return '先选要召回的版本';
  if (needsLevel(d.action) && !d.level) return '先选算不算违规';
  if (d.reason_code === 'PARTNER_ASK' && needsLevel(d.action) && d.level !== 'NONE') return '伙伴自己申请的，不能算违规';
  return '';
}

export const MAX_EVIDENCE = 9;
const FILE_OK = /\.(png|jpe?g|webp|gif|pdf|docx?|xlsx?|txt|zip|mp4)$/i;
export function evidenceProblem(file: { name: string; size: number }, already: number): string {
  if (already >= MAX_EVIDENCE) return `最多附 ${MAX_EVIDENCE} 个证据`;
  if (!FILE_OK.test(file.name)) return '只支持图片、PDF、Word、Excel、文本、压缩包和 MP4 视频';
  if (file.size > 50 * 1024 * 1024) return '单个文件不能超过 50MB';
  if (!file.size) return '这个文件是空的';
  return '';
}

/** 离到期还有多久（给人看的话）；过了返回「已过期」 */
export function leftText(at: string | null | undefined, now = Date.now()): string {
  if (!at) return '';
  const t = Date.parse(/[zZ]|[+-]\d\d:?\d\d$/.test(at) ? at : at.replace(' ', 'T'));
  if (!Number.isFinite(t)) return '';
  const m = Math.floor((t - now) / 60000);
  if (m <= 0) return '已过期';
  if (m < 60) return `还剩 ${m} 分钟`;
  if (m < 48 * 60) return `还剩 ${Math.floor(m / 60)} 小时`;
  return `还剩 ${Math.floor(m / 1440)} 天`;
}

/** 数量可能查不到（unknown / null），不能当成 0 */
export function countText(v: unknown, unit = ''): string {
  if (v === null || v === undefined || v === '' || Number.isNaN(Number(v))) return '没查到';
  return `${Number(v)}${unit ? ` ${unit}` : ''}`;
}

const DIFF_NAMES: Record<string, string> = {
  status: '状态',
  title: '名称',
  version: '版本',
  version_id: '版本编号',
  price_cents: '价格',
  pricing_modes: '收费方式',
  installs: '使用企业',
  orders: '订单',
  holds: '平台限制',
};

/** 后端的 diff：[{field, from|before, to|after}] 或 {field:{from,to}}，都换成一行一句 */
export function diffLines(diff: unknown, statusName: (s: string) => string = (s) => s): { field: string; from: string; to: string }[] {
  const rows: Record<string, any>[] = Array.isArray(diff)
    ? diff
    : diff && typeof diff === 'object'
      ? Object.entries(diff as Record<string, any>).map(([field, v]) => ({ field, ...(v && typeof v === 'object' && !Array.isArray(v) ? v : { to: v }) }))
      : [];
  const show = (field: string, v: unknown): string => {
    if (v === null || v === undefined || v === '') return '无';
    if (field === 'price_cents') return `¥${(Number(v) / 100).toFixed(2)}`;
    if (field === 'status') return statusName(String(v));
    if (Array.isArray(v)) return v.length ? v.map((x) => (typeof x === 'object' ? (HOLD_KINDS[x?.kind] ?? '有变化') : String(x))).join('、') : '无';
    return typeof v === 'object' ? '有变化' : String(v);
  };
  return rows
    .filter((r) => r && r.field && !['cas', 'version_id'].includes(String(r.field)))
    .map((r) => ({
      field: DIFF_NAMES[r.field] ?? String(r.label ?? r.field),
      from: show(String(r.field), r.from ?? r.before),
      to: show(String(r.field), r.to ?? r.after),
    }));
}

const PERM_NAMES: Record<string, string> = {
  'ops:market:product:delete': '平台自己的商品删除/找回',
  'ops:market:dispose:create': '伙伴商品发起处理',
  'ops:market:dispose:approve': '伙伴商品处理单批准',
  'ops:market:appeal:edit': '伙伴申诉处理',
};
/** 网关 403 会带上缺的权限点（几个里有一个就行时用 | 连着） */
export function permText(perm: unknown): string {
  const names = String(perm ?? '')
    .split('|')
    .map((k) => PERM_NAMES[k.trim()])
    .filter(Boolean);
  return `你没有${names.length ? names.map((n) => `『${n}』`).join('或') : '做这件事的'}权限，请平台超级管理员在『员工与角色』里加上`;
}

/** 资料不对时后端逐条给原因（data.errors）：全部列出来，不只说第一条 */
export function errorLines(errors: unknown): string[] {
  if (!errors || typeof errors !== 'object') return [];
  return [...new Set(Object.values(errors as Record<string, unknown>).flat().filter((x): x is string => typeof x === 'string' && Boolean(x.trim())))];
}

/** 后端没给中文说明时用（契约 §11） */
export const GOVERN_CODES: Record<string, string> = {
  OFF_SHELF_FIRST: '商品还在卖或暂停销售，请先下架再删除',
  PARTNER_PRODUCT_READONLY: '伙伴的商品只能由伙伴自己改，可以给伙伴发通知',
  NEED_DUAL_REVIEW: '这是伙伴的商品，请发起申请，由另一位同事批准',
  REQUEST_EXISTS: '这个商品已有一张待审批的单，请先处理它',
  REQUEST_CLOSED: '这张单已经处理过了',
  REQUEST_EXPIRED: '这张单已过期，请重新发起',
  REQUEST_STALE: '发起之后商品有变化，这张单已失效，请重新发起',
  CHANGES_NEED_ACK: '发起之后商品有变化，请看过再批准',
  DUAL_REVIEW_REQUIRED: '不能批准自己发起的单，请换一位同事',
  SALE_HOLD: '平台已限制这个商品销售，不能上架',
  PRODUCT_DELETED: '商品已删除',
  PRODUCT_BUSY: '商品正在打包或签名，请稍后再试',
  CONFIRM_TITLE: '请输入完整的商品名称',
  EMERGENCY_USED: '7 天内已紧急暂停过，请走双人审批',
  APPEAL_EXPIRED: '申诉时间已过',
  APPEAL_EXISTS: '已有申诉在处理',
  APPEAL_CONFLICT: '这件事是你发起或批准的，请换一位同事处理',
  OPS_FORBIDDEN: '你没有做这件事的权限',
  REVIEW_REQUIRED: '这一步要走审核，请点「提交审核」，由另一位平台人员通过',
  OPS_UNAVAILABLE: '权限服务暂时连不上，为了安全先不让操作，请稍后再试',
};

/** 这几种说明列表已经过时，要重新读 */
export const NEED_RELOAD = ['OFF_SHELF_FIRST', 'REQUEST_CLOSED', 'REQUEST_EXPIRED', 'REQUEST_STALE', 'REQUEST_EXISTS', 'PRODUCT_DELETED', 'APPEAL_EXISTS', 'APPEAL_EXPIRED'];

/** 待我处理的总数：只加这个页面里看得到的几栏；读不到的不算 */
export function todoTotal(s: Record<string, unknown> | null | undefined): number {
  return ['product_requests', 'appeals', 'other_dual', 'due_deletes'].reduce((n, k) => n + Math.max(0, Number(s?.[k]) || 0), 0);
}

/** 批准、驳回、撤回之后的一句话 */
export function decisionToast(kind: 'approve' | 'reject' | 'withdraw', title: string, notified: boolean): string {
  if (kind === 'approve') return notified ? `已批准，并通知伙伴：${title}` : `已批准：${title}`;
  return kind === 'reject' ? `已驳回：${title}` : `已撤回：${title}`;
}
