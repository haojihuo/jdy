import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';
import { PartnerApiError } from './partner-core';

/**
 * 合作伙伴「评分、标签、评价、投诉、违约账单」接口（E 包；契约 product/13 §2、§3，P4 §8.3）。
 *
 * 网关把 /api/v1/partner/** 原样转发给 partner-service：
 *   /score/**        企业端（评价、投诉）与伙伴端（/score/me/**）
 *   /admin/score/**  平台端（网关要求平台管理员）
 *
 * 为什么用裸 axios：partner-service 统一返回 {code:'OK', message, data}，而 service/request 的实例按 0000 判成功，
 * 会把每个回包都当失败。这里自己拆信封：code 不是 OK 抛 PartnerScoreApiError；HTTP 4xx/5xx 的回包也是信封，
 * 一样转成 PartnerScoreApiError，页面统一用 errorText(e) 出中文文案。
 * 不依赖 components/partner/**（J 包的共享组件，可能还没交付）。
 */

const BASE = '/api/v1/partner';

export type Band = Api.PartnerScore.Band;
export type Paged<T> = Api.PartnerScore.Paged<T>;
export type TagItem = Api.PartnerScore.TagItem;
export type Reputation = Api.PartnerScore.Reputation;
export type Review = Api.PartnerScore.Review;
export type ReviewTask = Api.PartnerScore.ReviewTask;
export type ReviewInput = Api.PartnerScore.ReviewInput;
export type TargetResolve = Api.PartnerScore.TargetResolve;
export type Complaint = Api.PartnerScore.Complaint;
export type ComplaintTarget = Api.PartnerScore.ComplaintTarget;
export type ComplaintTargets = Api.PartnerScore.ComplaintTargets;
export type ComplaintInput = Api.PartnerScore.ComplaintInput;
export type ComplaintLog = Api.PartnerScore.ComplaintLog;
export type RulingInput = Api.PartnerScore.RulingInput;
export type Penalty = Api.PartnerScore.Penalty;
export type PenaltyBill = Api.PartnerScore.PenaltyBill;
export type PenaltyBillInput = Api.PartnerScore.PenaltyBillInput;
export type Appeal = Api.PartnerScore.Appeal;
export type AppealInput = Api.PartnerScore.AppealInput;
export type ScoreView = Api.PartnerScore.ScoreView;
export type ScoreEvent = Api.PartnerScore.ScoreEvent;
export type Trend = Api.PartnerScore.Trend;
export type ModelInfo = Api.PartnerScore.ModelInfo;
export type ScoreModel = Api.PartnerScore.Model;
export type ModelConfig = Api.PartnerScore.ModelConfig;
export type EventType = Api.PartnerScore.EventType;
export type Simulation = Api.PartnerScore.Simulation;
export type PenaltyRule = Api.PartnerScore.PenaltyRule;
export type ScoreSettings = Api.PartnerScore.Settings;
export type TagDef = Api.PartnerScore.TagDef;
export type TagRule = Api.PartnerScore.TagRule;
export type TagCond = Api.PartnerScore.TagCond;
export type ScoreRow = Api.PartnerScore.ScoreRow;
export type Suggestion = Api.PartnerScore.Suggestion;
export type Relation = Api.PartnerScore.Relation;
export type IncidentWindow = Api.PartnerScore.IncidentWindow;
export type ManualEventInput = Api.PartnerScore.ManualEventInput;
export type MembershipOption = Api.PartnerScore.MembershipOption;
export type ScoreDetail = Api.PartnerScore.ScoreDetail;

/**
 * 继承 J 的 PartnerApiError：共享的 usePartnerError / handlePartnerError 认得它（弹窗类错误码统一处理）。
 */
export class PartnerScoreApiError extends PartnerApiError {
  constructor(code: string, message: string, data?: unknown, status?: number) {
    super(code, message, data, status);
    this.name = 'PartnerScoreApiError';
  }
}

function headers(): Record<string, string> {
  const h: Record<string, string> = { Accept: 'application/json', 'Content-Type': 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) h.Authorization = Authorization;
  return h;
}

function isEnvelope(body: unknown): body is Api.PartnerScore.Envelope<unknown> {
  return Boolean(body && typeof body === 'object' && 'code' in (body as Record<string, unknown>));
}

function unwrap<T>(body: unknown, status?: number): T {
  if (isEnvelope(body)) {
    if (body.code !== 'OK' && body.code !== 'ok') {
      throw new PartnerScoreApiError(String(body.code), body.message || '', body.data, status);
    }
    return body.data as T;
  }
  return body as T;
}

/** HTTP 错误的回包同样是信封（402/403/409/412/422…），转成业务错误，页面才能按 code 出文案 */
function rethrow(e: unknown): never {
  if (axios.isAxiosError(e) && e.response && isEnvelope(e.response.data)) {
    const b = e.response.data;
    throw new PartnerScoreApiError(String(b.code), b.message || '', b.data, e.response.status);
  }
  throw e;
}

function clean(params?: Record<string, unknown>) {
  if (!params) return undefined;
  const out: Record<string, unknown> = {};
  Object.entries(params).forEach(([k, v]) => {
    if (v !== undefined && v !== null && v !== '') out[k] = v;
  });
  return out;
}

async function get<T>(path: string, params?: Record<string, unknown>): Promise<T> {
  try {
    const res = await axios.get(`${getServiceBaseURL()}${BASE}${path}`, { headers: headers(), params: clean(params) });
    return unwrap<T>(res.data, res.status);
  } catch (e) {
    if (e instanceof PartnerScoreApiError) throw e;
    return rethrow(e);
  }
}

async function send<T>(method: 'post' | 'put' | 'delete', path: string, body?: unknown, params?: Record<string, unknown>): Promise<T> {
  try {
    const res = await axios.request({
      method,
      url: `${getServiceBaseURL()}${BASE}${path}`,
      headers: headers(),
      data: body ?? {},
      params: clean(params),
    });
    return unwrap<T>(res.data, res.status);
  } catch (e) {
    if (e instanceof PartnerScoreApiError) throw e;
    return rethrow(e);
  }
}

/** 列表容错：{items,total} / 直接数组 */
function paged<T>(raw: unknown): Paged<T> {
  if (Array.isArray(raw)) return { items: raw as T[], total: raw.length, page: 1, per_page: raw.length };
  const r = (raw ?? {}) as Record<string, unknown>;
  const items = (r.items ?? r.list ?? []) as T[];
  return {
    items: Array.isArray(items) ? items : [],
    total: Number(r.total ?? (Array.isArray(items) ? items.length : 0)) || 0,
    page: Number(r.page ?? 1) || 1,
    per_page: Number(r.per_page ?? 20) || 20,
  };
}

function list<T>(raw: unknown): T[] {
  if (Array.isArray(raw)) return raw as T[];
  const r = (raw ?? {}) as Record<string, unknown>;
  return Array.isArray(r.items) ? (r.items as T[]) : [];
}

// ---------------- 错误文案 ----------------

const CODE_TEXT: Record<string, string> = {
  PARTNER_NOT_FOUND: '当前企业不是合作伙伴，或伙伴身份不存在',
  CAPABILITY_DENIED: '当前身份没有这项能力，或已被限制',
  STAFF_FORBIDDEN: '你在企业内的权限不够（需要超管、伙伴事务管理员或对应负责人）',
  PLATFORM_ONLY: '只有平台管理员可以操作',
  PARTNER_QUOTA_EXCEEDED: '伙伴权益额度已用完',
  STATE_CONFLICT: '当前状态不允许这个操作，请刷新后重试',
  ELIGIBILITY_NOT_MET: '不满足条件',
  DUPLICATE: '已经提交过了，不能重复提交',
  VALIDATION_FAILED: '填写的内容有误',
  DUAL_REVIEW_REQUIRED: '发起人与复核人不能是同一人，请换一位管理员复核',
  FEATURE_DISABLED: '该功能暂未开放',
  UPSTREAM_UNAVAILABLE: '依赖的服务暂时不可用，请稍后再试',
  NOT_ELIGIBLE: '暂不满足评价条件（需要有真实服务记录，且在 30 天评价期内）',
  RELATION_REQUIRED: '只有与该服务商有合作或委托关系的企业才能投诉',
  REVIEW_WINDOW_CLOSED: '已超过可评价 / 可修改的期限',
  APPEAL_WINDOW_CLOSED: '已超过申诉期限',
  ALREADY_APPEALED: '同一对象只能申诉一次',
  NOT_FOUND: '记录不存在或无权查看',
};

export function errorText(e: unknown, fallback = '操作失败'): string {
  if (e instanceof PartnerScoreApiError) {
    const base = CODE_TEXT[e.code];
    const data = (e.data ?? {}) as Record<string, unknown>;
    if (e.code === 'VALIDATION_FAILED' && data.errors && typeof data.errors === 'object') {
      const msgs = Object.values(data.errors as Record<string, unknown>)
        .flatMap((v) => (Array.isArray(v) ? v : [v]))
        .map(String)
        .filter(Boolean);
      if (msgs.length) return msgs.join('；');
    }
    if (e.code === 'STATE_CONFLICT' && data.state) {
      return `${base}（当前状态：${statusText(String(data.state))}）`;
    }
    if (e.code === 'CAPABILITY_DENIED' && Array.isArray(data.flags) && data.flags.length) {
      return `${base}：${(data.flags as string[]).map((f) => FLAGS[f] ?? f).join('、')}`;
    }
    if (base) return base;
    // 服务端带中文 message 时采用（不把英文堆栈给用户）
    if (e.message && /[一-龥]/.test(e.message)) return e.message;
    return `${fallback}（${e.code}）`;
  }
  if (axios.isAxiosError(e)) {
    const s = e.response?.status;
    if (!e.response) return '网络异常，请检查网络后重试';
    if (s === 401) return '登录已过期，请重新登录';
    if (s === 403) return '没有权限';
    if (s === 404) return '接口或记录不存在（合作伙伴服务可能尚未部署）';
    if (s && s >= 500) return '服务暂时不可用，请稍后再试';
  }
  if (e instanceof Error && /[一-龥]/.test(e.message)) return e.message;
  console.error(e);
  return fallback;
}

export function isCode(e: unknown, code: string) {
  return e instanceof PartnerScoreApiError && e.code === code;
}

// ---------------- 标签 / 字典 ----------------

export const BANDS: Record<Band, { label: string; type: 'success' | 'primary' | 'info' | 'warning' | 'danger'; color: string }> = {
  S: { label: 'S 档', type: 'success', color: '#16a34a' },
  A: { label: 'A 档', type: 'primary', color: '#2563eb' },
  B: { label: 'B 档', type: 'info', color: '#64748b' },
  C: { label: 'C 档', type: 'warning', color: '#d97706' },
  D: { label: 'D 档', type: 'danger', color: '#dc2626' },
};

export const COMPLAINT_TYPES: Record<Api.PartnerScore.ComplaintType, string> = {
  SLOW_RESPONSE: '响应慢 / 失联',
  DELIVERY_OVERDUE: '交付逾期',
  QUALITY: '质量不达标 / 与约定不符',
  ATTITUDE: '服务态度',
  OVERCHARGE: '乱收费 / 擅自加价',
  DIVERSION: '私下导流 / 飞单',
  DATA_ABUSE: '泄露或滥用客户数据、越权访问',
  FALSE_CLAIM: '虚假宣传 / 虚假资质',
  OTHER: '其他',
};

export const SEVERITY: Record<Api.PartnerScore.Severity, { label: string; type: 'info' | 'warning' | 'danger' }> = {
  MINOR: { label: '轻微', type: 'info' },
  GENERAL: { label: '一般', type: 'warning' },
  SEVERE: { label: '严重', type: 'danger' },
};

export const COMPLAINT_STATUS: Record<Api.PartnerScore.ComplaintStatus, { label: string; type: 'info' | 'primary' | 'warning' | 'success' | 'danger' }> = {
  SUBMITTED: { label: '待受理', type: 'info' },
  ACCEPTED: { label: '已受理', type: 'primary' },
  NOT_ACCEPTED: { label: '不予受理', type: 'info' },
  DEFENDING: { label: '伙伴申辩中', type: 'warning' },
  MEDIATING: { label: '调解中', type: 'warning' },
  RULED: { label: '已裁定（申诉期）', type: 'primary' },
  APPEALING: { label: '申诉复核中', type: 'warning' },
  CLOSED: { label: '已结案', type: 'success' },
  WITHDRAWN: { label: '已撤诉', type: 'info' },
};

export const RULINGS: Record<Api.PartnerScore.Ruling, { label: string; type: 'danger' | 'warning' | 'success' | 'info' }> = {
  UPHELD: { label: '成立', type: 'danger' },
  PARTIAL: { label: '部分成立', type: 'warning' },
  REJECTED: { label: '不成立', type: 'success' },
  SETTLED: { label: '已和解', type: 'info' },
};

export const RULE_MODES: Record<Api.PartnerScore.RuleMode, { label: string; desc: string }> = {
  AUTO: { label: '自动执行', desc: '条件满足即调用生命周期执行' },
  CONFIRM: { label: '运营确认', desc: '生成运营待办，确认后执行' },
  NOTIFY_ONLY: { label: '只提醒', desc: '只通知伙伴和运营，不执行' },
};

/** 契约 Z14 限制标记 */
export const FLAGS: Record<string, string> = {
  PLATFORM_FROZEN: '平台冻结',
  DEPOSIT_SHORTFALL: '保证金不足',
  QUALIFICATION_EXPIRED: '资质过期',
  PENALTY_APPEALING: '处罚申诉中',
  ARREARS: '欠费',
  OUTREACH_BLOCKED: '限制主动联系 / 公海',
  EXPELLED: '清退（不得再入驻）',
};

export const SCORE_EVENT_STATUS: Record<Api.PartnerScore.ScoreEventStatus, { label: string; type: 'success' | 'warning' | 'info' | 'primary' }> = {
  ACTIVE: { label: '生效中', type: 'primary' },
  APPEALING: { label: '申诉中', type: 'warning' },
  REVOKED: { label: '已撤销', type: 'info' },
  PENDING_APPROVAL: { label: '待复核', type: 'warning' },
};

export const BILL_STATUS: Record<Api.PartnerScore.PenaltyBillStatus, { label: string; type: 'info' | 'warning' | 'primary' | 'success' | 'danger' }> = {
  PENDING_REVIEW: { label: '待复核', type: 'warning' },
  REJECTED: { label: '复核驳回', type: 'info' },
  FROZEN: { label: '申诉期（已冻结）', type: 'primary' },
  APPEALING: { label: '申诉中', type: 'warning' },
  EXECUTED: { label: '已扣款', type: 'danger' },
  CANCEL_PENDING: { label: '撤销待复核', type: 'warning' },
  CANCELLED: { label: '已撤销', type: 'success' },
  REVERSED: { label: '已撤销退回', type: 'success' },
};

export const APPEAL_TARGETS: Record<Api.PartnerScore.AppealTarget, string> = {
  SCORE_EVENT: '扣分事件',
  PENALTY: '处罚单',
  PENALTY_BILL: '违约账单',
  REVIEW: '评价',
  TAG: '标签',
};

export const APPEAL_STATUS: Record<Api.PartnerScore.AppealStatus, { label: string; type: 'warning' | 'success' | 'info' }> = {
  PENDING: { label: '待复核', type: 'warning' },
  UPHELD: { label: '申诉成立', type: 'success' },
  REJECTED: { label: '申诉驳回', type: 'info' },
};

export const SUGGESTION_STATUS: Record<Api.PartnerScore.SuggestionStatus, { label: string; type: 'warning' | 'success' | 'info' | 'primary' }> = {
  OPEN: { label: '待确认', type: 'warning' },
  CONFIRMED: { label: '等第二人确认', type: 'primary' },
  EXECUTED: { label: '已执行', type: 'success' },
  DISMISSED: { label: '已忽略', type: 'info' },
  SHADOW: { label: '影子期（未执行）', type: 'info' },
  NOTIFIED: { label: '已提醒', type: 'info' },
};

/** 处罚单：来源、限制措施、状态（接口给的是英文代码，页面一律显示中文） */
export const PENALTY_SOURCE: Record<string, string> = { COMPLAINT: '投诉', VIOLATION: '违规', RISK: '风控' };
export const PENALTY_ACTION: Record<string, string> = { NONE: '无', RESTRICT: '限制（停公海、主动联系）', FREEZE: '冻结', EXPEL_REVIEW: '进入清退评审' };
export const PENALTY_ORDER_STATUS: Record<string, string> = { PENDING_FINAL: '申诉期', FINAL: '已生效', REVOKED: '已撤销' };

export const RELATION_VERDICT: Record<Api.PartnerScore.RelationVerdict, { label: string; type: 'danger' | 'warning' | 'success' | 'info' }> = {
  AUTO: { label: '强关联（自动判定）', type: 'danger' },
  SUSPECT: { label: '疑似关联', type: 'warning' },
  CONFIRMED: { label: '已确认关联', type: 'danger' },
  CLEARED: { label: '已排除', type: 'success' },
};

export const TRIGGER_TYPES: Record<NonNullable<Api.PartnerScore.Review['trigger_type']>, string> = {
  DELEGATION: '委托验收',
  COOP_END: '合作结束',
  COOP_PERIODIC: '周期评价',
};

export const REVIEW_STATUS: Record<Api.PartnerScore.Review['status'], { label: string; type: 'success' | 'info' | 'warning' }> = {
  PUBLISHED: { label: '已发布', type: 'success' },
  HIDDEN: { label: '已隐藏', type: 'info' },
  APPEALING: { label: '申诉中', type: 'warning' },
};

export const VISIBILITY: Record<TagItem['visibility'], string> = {
  PUBLIC: '公开',
  PARTNER: '仅伙伴与平台',
  INTERNAL: '仅平台',
};

export const DIM_STAR_LABELS: Record<keyof Api.PartnerScore.DimStars, string> = {
  professional: '专业度',
  response: '响应速度',
  quality: '交付质量',
  communication: '沟通',
};

export const REVIEW_TAGS_POSITIVE = ['上手快', '懂业务', '响应快'];
export const REVIEW_TAGS_NEGATIVE = ['拖延', '推诿', '乱加价'];

export function statusText(s: string): string {
  return (
    (COMPLAINT_STATUS as Record<string, { label: string }>)[s]?.label ??
    (BILL_STATUS as Record<string, { label: string }>)[s]?.label ??
    (SCORE_EVENT_STATUS as Record<string, { label: string }>)[s]?.label ??
    s
  );
}

export function formatCents(c: number | null | undefined): string {
  const n = Number(c ?? 0) / 100;
  return `¥${n.toLocaleString('zh-CN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
}

export function formatTime(s: string | null | undefined): string {
  if (!s) return '-';
  const d = new Date(s);
  if (Number.isNaN(d.getTime())) return s;
  const p = (n: number) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())} ${p(d.getHours())}:${p(d.getMinutes())}`;
}

export function formatDate(s: string | null | undefined): string {
  // 匿名评价的时间后端只给到日（YYYY-MM-DD），直接显示，避免按 UTC 解析后跨时区错一天
  if (s && /^\d{4}-\d{2}-\d{2}$/.test(s)) return s;
  return s ? formatTime(s).slice(0, 10) : '-';
}

/** SLA 倒计时文案：剩余 / 已超时 */
export function slaText(due: string | null | undefined): { text: string; type: 'success' | 'warning' | 'danger' | 'info' } {
  if (!due) return { text: '-', type: 'info' };
  const ms = new Date(due).getTime() - Date.now();
  if (Number.isNaN(ms)) return { text: due, type: 'info' };
  const h = Math.floor(Math.abs(ms) / 3_600_000);
  const text = h >= 24 ? `${Math.floor(h / 24)} 天 ${h % 24} 小时` : `${h} 小时`;
  if (ms < 0) return { text: `已超时 ${text}`, type: 'danger' };
  return { text: `剩余 ${text}`, type: h < 24 ? 'warning' : 'success' };
}

/** 文本框里一行一个文件 id / 链接 → 数组 */
export function splitLines(s: string): string[] {
  return s
    .split(/[\n,，]/)
    .map((x) => x.trim())
    .filter(Boolean);
}

// ---------------- 企业端 ----------------

export const fetchReputation = (subjectId: number) => get<Reputation>(`/score/reputation/${subjectId}`);
export const fetchPartnerReviews = async (subjectId: number, page = 1) =>
  paged<Review>(await get(`/score/partners/${subjectId}/reviews`, { page }));
export const fetchReviewTasks = async () => list<ReviewTask>(await get('/score/review-tasks'));
export const resolveTarget = (target: string) => get<TargetResolve>('/score/targets/resolve', { target });
export const createReview = (input: ReviewInput) => send<Review>('post', '/score/reviews', input);
export const updateReview = (id: number, input: Partial<ReviewInput>) => send<Review>('put', `/score/reviews/${id}`, input);
export const appendReview = (id: number, content: string) => send<Review>('post', `/score/reviews/${id}/append`, { content });
export const fetchMyReviews = async (page = 1) => paged<Review>(await get('/score/my-reviews', { page }));
export const fetchComplaintTargets = async (): Promise<ComplaintTargets> => {
  const r = await get<Partial<ComplaintTargets> | null>('/score/complaint-targets');
  return { items: r?.items ?? [], empty_reason: r?.empty_reason ?? null };
};
export const createComplaint = (input: ComplaintInput) => send<Complaint>('post', '/score/complaints', input);
export const fetchMyComplaints = async (params: { page?: number; status?: string }) =>
  paged<Complaint>(await get('/score/complaints', params));
export const fetchMyComplaint = (no: string) => get<Complaint>(`/score/complaints/${encodeURIComponent(no)}`);
export const supplementComplaint = (no: string, content: string, evidence: string[]) =>
  send<Complaint>('post', `/score/complaints/${encodeURIComponent(no)}/supplement`, { content, evidence });
export const withdrawComplaint = (no: string, reason: string) =>
  send<Complaint>('post', `/score/complaints/${encodeURIComponent(no)}/withdraw`, { reason });
export const acceptMediation = (no: string) => send<Complaint>('post', `/score/complaints/${encodeURIComponent(no)}/mediation-accept`);

// ---------------- 伙伴端 ----------------

export const fetchMyMemberships = async () => list<MembershipOption>(await get('/score/me/memberships'));
export const fetchMyScore = (membershipId?: number | null) => get<ScoreView>('/score/me/score', { membership_id: membershipId });
export const fetchMyTrend = (membershipId?: number | null, days = 90) =>
  get<Trend>('/score/me/trend', { membership_id: membershipId, days });
export const fetchMyEvents = async (membershipId?: number | null, status?: string) =>
  list<ScoreEvent>(await get('/score/me/events', { membership_id: membershipId, status }));
export const fetchMyModel = (membershipId?: number | null) => get<ModelInfo>('/score/me/model', { membership_id: membershipId });
export const fetchMyTags = (membershipId?: number | null) =>
  get<{ tags: TagItem[]; next_tags: ScoreView['next_tags'] }>('/score/me/tags', { membership_id: membershipId });
export const fetchReceivedReviews = async (page = 1) => paged<Review>(await get('/score/me/reviews', { page }));
export const replyReview = (id: number, content: string) => send<Review>('post', `/score/me/reviews/${id}/reply`, { content });
export const fetchReceivedComplaints = async (page = 1) => paged<Complaint>(await get('/score/me/complaints', { page }));
export const fetchReceivedComplaint = (no: string) => get<Complaint>(`/score/me/complaints/${encodeURIComponent(no)}`);
export const submitDefense = (no: string, content: string, evidence: string[]) =>
  send<Complaint>('post', `/score/me/complaints/${encodeURIComponent(no)}/defense`, { content, evidence });
export const fetchMyPenalties = async () => {
  const r = (await get<{ penalties?: Penalty[]; bills?: PenaltyBill[] }>('/score/me/penalties')) ?? {};
  return { penalties: r.penalties ?? [], bills: r.bills ?? [] };
};
export const createAppeal = (input: AppealInput) => send<Appeal>('post', '/score/me/appeals', input);
export const fetchMyAppeals = async () => list<Appeal>(await get('/score/me/appeals'));

// ---------------- 平台端 ----------------

const A = '/admin/score';

export const fetchSettings = () => get<ScoreSettings>(`${A}/settings`);
export const saveSettings = (s: Partial<ScoreSettings> & { reason: string }) => send<ScoreSettings | { status: 'PENDING_REVIEW' }>('put', `${A}/settings`, s);

export const fetchModels = async (roleTypeCode?: string) => list<ScoreModel>(await get(`${A}/models`, { role_type_code: roleTypeCode }));
export const copyModel = (id: number) => send<ScoreModel>('post', `${A}/models/${id}/copy`);
export const saveModel = (id: number, body: { config: ModelConfig; event_types: EventType[] }) =>
  send<ScoreModel>('put', `${A}/models/${id}`, body);
export const simulateModel = (id: number) => send<Simulation>('post', `${A}/models/${id}/simulate`);
export const publishModel = (id: number, body: { effective_at?: string | null; immediate?: boolean }) =>
  send<ScoreModel>('post', `${A}/models/${id}/publish`, body);
export const approveModel = (id: number) => send<ScoreModel>('post', `${A}/models/${id}/approve`);

export const fetchPenaltyRules = async () => list<PenaltyRule>(await get(`${A}/penalty-rules`));
export const savePenaltyRule = (code: string, rule: Partial<PenaltyRule> & { reason: string }) =>
  send<PenaltyRule | { status: 'PENDING_REVIEW' }>('put', `${A}/penalty-rules/${encodeURIComponent(code)}`, rule);

export const fetchTagDefs = async () => list<TagDef>(await get(`${A}/tag-defs`));
export const createTagDef = (def: TagDef) => send<TagDef>('post', `${A}/tag-defs`, def);
export const updateTagDef = (code: string, def: Partial<TagDef>) => send<TagDef>('put', `${A}/tag-defs/${encodeURIComponent(code)}`, def);
export const fetchPartnerTags = async (subjectId: number) => list<TagItem>(await get(`${A}/partners/${subjectId}/tags`));
export const grantPartnerTag = (
  subjectId: number,
  body: { membership_id?: number | null; tag_code: string; expires_at: string; reason: string },
) => send<TagItem>('post', `${A}/partners/${subjectId}/tags`, body);
export const revokePartnerTag = (subjectId: number, id: number, reason: string) =>
  send<null>('delete', `${A}/partners/${subjectId}/tags/${id}`, undefined, { reason });

export const fetchScores = async (params: { band?: string; keyword?: string; page?: number; per_page?: number }) =>
  paged<ScoreRow>(await get(`${A}/scores`, params));
export const fetchScoreDetail = (membershipId: number) => get<ScoreDetail>(`${A}/scores/${membershipId}`);
export const recompute = (membershipId?: number | null) => send<unknown>('post', `${A}/recompute`, { membership_id: membershipId ?? undefined });
export const createManualEvent = (input: ManualEventInput) => send<ScoreEvent>('post', `${A}/score-events`, input);
export const approveManualEvent = (id: number) => send<ScoreEvent>('post', `${A}/score-events/${id}/approve`);
export const revokeScoreEvent = (id: number, reason: string) => send<ScoreEvent>('post', `${A}/score-events/${id}/revoke`, { reason });

export const fetchAdminComplaints = async (params: { status?: string; escalated?: number; page?: number; per_page?: number }) =>
  paged<Complaint>(await get(`${A}/complaints`, params));
export const fetchAdminComplaint = (no: string) => get<Complaint>(`${A}/complaints/${encodeURIComponent(no)}`);
export const createAdminComplaint = (input: {
  subject_id: number;
  membership_id?: number | null;
  type: Api.PartnerScore.ComplaintType;
  content: string;
  relation_type?: string | null;
  relation_ref?: string | null;
  client_company_id?: number | null;
  evidence?: string[];
}) => send<Complaint>('post', `${A}/complaints`, input);
export type ComplaintAction = 'accept' | 'reject' | 'request-defense' | 'mediate' | 'rule' | 'close';
export const complaintAction = (no: string, action: ComplaintAction, body?: Record<string, unknown>) =>
  send<Complaint>('post', `${A}/complaints/${encodeURIComponent(no)}/${action}`, body);

export const fetchAppeals = async (params: { status?: string; page?: number; per_page?: number }) =>
  paged<Appeal>(await get(`${A}/appeals`, params));
export const decideAppeal = (no: string, result: 'UPHELD' | 'REJECTED', note: string) =>
  send<Appeal>('post', `${A}/appeals/${encodeURIComponent(no)}/decide`, { result, note });

export const fetchAdminReviews = async (params: { status?: string; subject_id?: number; page?: number; per_page?: number }) =>
  paged<Review>(await get(`${A}/reviews`, params));
export const hideReview = (id: number, reason: string) => send<Review>('post', `${A}/reviews/${id}/hide`, { reason });
export const restoreReview = (id: number) => send<Review>('post', `${A}/reviews/${id}/restore`);

export const fetchSuggestions = async (params: { status?: string; page?: number; per_page?: number }) =>
  paged<Suggestion>(await get(`${A}/suggestions`, params));
export const handleSuggestion = (id: number, action: 'confirm' | 'dismiss', note: string) =>
  send<Suggestion>('post', `${A}/suggestions/${id}/${action}`, { note });

export const fetchRelations = async (params: { verdict?: string; page?: number; per_page?: number }) =>
  paged<Relation>(await get(`${A}/relations`, params));
export const handleRelation = (id: number, action: 'confirm' | 'clear', note: string) =>
  send<Relation>('post', `${A}/relations/${id}/${action}`, { note });

export const fetchIncidentWindows = async () => list<IncidentWindow>(await get(`${A}/incident-windows`));
export const createIncidentWindow = (body: { start_at: string; end_at: string; scope?: string | null; reason: string }) =>
  send<IncidentWindow>('post', `${A}/incident-windows`, body);

export const fetchPenaltyBills = async (params: { status?: string; subject_id?: number; page?: number; per_page?: number }) =>
  paged<PenaltyBill>(await get(`${A}/penalty-bills`, params));
export const createPenaltyBill = (input: PenaltyBillInput) => send<PenaltyBill>('post', `${A}/penalty-bills`, input);
/** reverse：已执行账单发起执行后撤销（建平台双人单 PENALTY_REVERSE，在「审核单」里由另一人复核） */
export type BillAction = 'approve' | 'reject' | 'cancel' | 'cancel-approve' | 'cancel-reject' | 'reverse';
export const penaltyBillAction = (no: string, action: BillAction, body: { note?: string; reason?: string }) =>
  send<PenaltyBill>('post', `${A}/penalty-bills/${encodeURIComponent(no)}/${action}`, body);
