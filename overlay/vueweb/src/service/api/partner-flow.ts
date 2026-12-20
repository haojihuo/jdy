import { reviewButtonsOf } from './partner-flow-buttons';
import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { ElMessage } from 'element-plus';
import { handlePartnerError as sharedHandlePartnerError, partnerErrorText as sharedPartnerErrorText } from '@/components/partner/use-partner-error';
import { useAuthStore } from '@/store/modules/auth';
import { fetchWalletTypes as fetchBillingWalletTypes } from './partner-core';
import { getAuthorization } from '../request/shared';

/**
 * 合作伙伴 · 流程与门槛接口（C 包）。
 *
 * 前缀按契约 product/13-合作伙伴研发契约.md §3：
 *   企业端 /api/v1/partner/flow/**        （B 包 routes/modules/flow.php）
 *   平台端 /api/v1/partner/admin/flow/**  （网关要求平台管理员）
 *   角色 / 套餐目录属于 A 包核心：/api/v1/partner/admin/role-types、/admin/plans（只读取来做下拉）
 * 路径以 P2 §7 为准，只把前缀换掉；B 包实际路由若有出入，只改本文件。
 *
 * 为什么用裸 axios：partner-service 统一返回 {code:'OK', message, data}，service/request 的 request 按 '0000' 判成功会全当失败。
 * 这里自己拆信封：code 不是 OK 抛 PartnerFlowError（带 code / data / status）；HTTP 4xx/5xx 的回包里同样读 code。
 * 写接口一律带 Idempotency-Key（P2 §4.10）：调用方传入同一个 key 重试时后端返回首次结果。
 */

const FLOW = '/api/v1/partner/flow';
const ADMIN_FLOW = '/api/v1/partner/admin/flow';
const ADMIN_CORE = '/api/v1/partner/admin';

export class PartnerFlowError extends Error {
  code: string;

  data: unknown;

  status?: number;

  constructor(code: string, message: string, data?: unknown, status?: number) {
    super(message || code);
    this.name = 'PartnerFlowError';
    this.code = code;
    this.data = data;
    this.status = status;
  }
}

function headers(idempotencyKey?: string): Record<string, string> {
  const h: Record<string, string> = { Accept: 'application/json', 'Content-Type': 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) h.Authorization = Authorization;
  if (idempotencyKey) h['Idempotency-Key'] = idempotencyKey;
  return h;
}

function unwrap<T>(body: unknown, status?: number): T {
  if (body && typeof body === 'object' && 'code' in body) {
    const env = body as Api.PartnerFlow.Envelope<T>;
    const code = String(env.code);
    if (code !== 'OK' && code !== 'ok' && code !== '0000') {
      throw new PartnerFlowError(code, env.message || '', env.data, status);
    }
    return env.data;
  }
  return body as T;
}

/** HTTP 错误的回包里也是 {code, message, data}：转成 PartnerFlowError，页面统一按 code 出文案 */
function rethrow(e: unknown): never {
  if (axios.isAxiosError(e) && e.response?.data && typeof e.response.data === 'object' && 'code' in e.response.data) {
    const b = e.response.data as Api.PartnerFlow.Envelope<unknown>;
    throw new PartnerFlowError(String(b.code), b.message || '', b.data, e.response.status);
  }
  throw e;
}

async function get<T>(url: string, params?: Record<string, unknown>): Promise<T> {
  try {
    const res = await axios.get(`${getServiceBaseURL()}${url}`, { headers: headers(), params: clean(params) });
    return unwrap<T>(res.data, res.status);
  } catch (e) {
    return rethrow(e);
  }
}

async function send<T>(method: 'post' | 'put' | 'delete', url: string, body?: unknown, idempotencyKey?: string): Promise<T> {
  try {
    const res = await axios.request({
      method,
      url: `${getServiceBaseURL()}${url}`,
      headers: headers(idempotencyKey ?? (method === 'post' ? newIdempotencyKey() : undefined)),
      data: body ?? {},
    });
    return unwrap<T>(res.data, res.status);
  } catch (e) {
    return rethrow(e);
  }
}

function clean(params?: Record<string, unknown>) {
  if (!params) return undefined;
  const out: Record<string, unknown> = {};
  Object.entries(params).forEach(([k, v]) => {
    if (v !== undefined && v !== null && v !== '') out[k] = v;
  });
  return out;
}

export function newIdempotencyKey(): string {
  const c = (globalThis as { crypto?: Crypto }).crypto;
  if (c && typeof c.randomUUID === 'function') return c.randomUUID();
  return `pf-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 12)}`;
}

/** 列表容错：{items,total} / {list,total} / {data,total} / 直接数组 */
function normalizePage<T>(raw: unknown): Api.PartnerFlow.Page<T> {
  if (Array.isArray(raw)) return { items: raw as T[], total: raw.length };
  const r = (raw ?? {}) as Record<string, unknown>;
  const items = (r.items ?? r.list ?? r.data ?? r.records ?? []) as T[];
  const total = Number(r.total ?? (Array.isArray(items) ? items.length : 0));
  return {
    items: Array.isArray(items) ? items : [],
    total: Number.isFinite(total) ? total : 0,
    page: typeof r.page === 'number' ? r.page : undefined,
    page_size: typeof r.page_size === 'number' ? r.page_size : undefined,
  };
}

function normalizeList<T>(raw: unknown): T[] {
  return normalizePage<T>(raw).items;
}

// =====================================================================
// 错误码 → 文案：统一交给 J 包的 usePartnerError（契约 §8）。
// PartnerFlowError 带 code / data，J 的 resolvePartnerError 按「对象带 code 字段」认得它。
// 只有 STATE_CONFLICT 例外：流程接口返回的 state 是申请实例状态（P2 §4.2），不是伙伴身份状态，这里自己出文案。
// =====================================================================

export function partnerErrorText(error: unknown, fallback = '操作失败，请稍后重试'): string {
  if (error instanceof PartnerFlowError && error.code === 'STATE_CONFLICT') {
    const st = (error.data as { state?: string } | null)?.state;
    const label = st ? INSTANCE_STATUS[st as Api.PartnerFlow.InstanceStatus]?.label : '';
    if (label) return `当前状态「${label}」不允许这个操作，请刷新后再试`;
  }
  return sharedPartnerErrorText(error, fallback);
}

/** 弹窗 / toast 统一入口（ELIGIBILITY_NOT_MET 逐条门槛、DUAL_REVIEW_REQUIRED 等）；返回 true = 已弹窗 */
export function showPartnerError(error: unknown, fallback = '操作失败，请稍后重试'): boolean {
  if (error instanceof PartnerFlowError && error.code === 'STATE_CONFLICT') {
    ElMessage.error(partnerErrorText(error, fallback));
    return false;
  }
  return sharedHandlePartnerError(error, fallback);
}

// =====================================================================
// 字典
// =====================================================================

type TagType = 'primary' | 'success' | 'warning' | 'info' | 'danger';

export const PURPOSES: Record<Api.PartnerFlow.Purpose, { label: string; hint: string }> = {
  onboard: { label: '入驻', hint: '首次成为某角色' },
  add_role: { label: '加身份', hint: '已是伙伴，再加一个角色' },
  upgrade: { label: '升级', hint: '升到更高档位' },
  downgrade: { label: '降级', hint: '降到较低档位' },
  renew: { label: '续费', hint: '年费续费' },
  exit: { label: '退出', hint: '退出某个身份' },
  reactivate: { label: '恢复', hint: '暂停后恢复' },
  profile_change: { label: '资料变更', hint: '伙伴资料变更审核' },
  fragment: { label: '片段', hint: '仅供子流程引用' },
};

export const PURPOSE_OPTIONS = (Object.keys(PURPOSES) as Api.PartnerFlow.Purpose[]).map((k) => ({ value: k, label: PURPOSES[k].label }));

export const INSTANCE_STATUS: Record<Api.PartnerFlow.InstanceStatus, { label: string; type: TagType }> = {
  draft: { label: '待提交', type: 'info' },
  running: { label: '办理中', type: 'primary' },
  suspended: { label: '已挂起', type: 'warning' },
  approved: { label: '已通过', type: 'success' },
  rejected: { label: '已驳回', type: 'danger' },
  withdrawn: { label: '已撤回', type: 'info' },
  terminated: { label: '已终止', type: 'danger' },
  expired: { label: '已过期', type: 'info' },
  discarded: { label: '已放弃', type: 'info' },
};

export const RUN_STATUS: Record<Api.PartnerFlow.RunStatus, { label: string; type: TagType }> = {
  pending: { label: '未开始', type: 'info' },
  active: { label: '办理中', type: 'primary' },
  waiting: { label: '等待中', type: 'warning' },
  completed: { label: '已完成', type: 'success' },
  superseded: { label: '已退回', type: 'info' },
  skipped: { label: '已跳过', type: 'info' },
  cancelled: { label: '已取消', type: 'info' },
  timed_out: { label: '已超时', type: 'danger' },
  failed: { label: '失败', type: 'danger' },
};

export function isEndedStatus(s: string | null | undefined): boolean {
  return ['approved', 'rejected', 'withdrawn', 'terminated', 'expired', 'discarded'].includes(String(s));
}

export const ACTOR_LABEL: Record<Api.PartnerFlow.Actor, string> = { E: '企业', P: '平台', S: '系统' };

export const CMP_LABEL: Record<Api.PartnerFlow.Cmp, string> = {
  eq: '等于',
  ne: '不等于',
  gte: '≥',
  lte: '≤',
  gt: '>',
  lt: '<',
  in: '属于',
  not_in: '不属于',
  contains: '包含',
  contains_any: '包含任一',
  true: '是',
  false: '否',
};

/** 每种取值类型可用的比较符 */
export function cmpsFor(valueType: Api.PartnerFlow.ValueType | undefined): Api.PartnerFlow.Cmp[] {
  switch (valueType) {
    case 'bool':
      return ['true', 'false'];
    case 'int':
    case 'decimal':
    case 'date':
      return ['gte', 'gt', 'eq', 'ne', 'lte', 'lt'];
    case 'enum':
      return ['eq', 'ne', 'in', 'not_in'];
    case 'string[]':
      return ['contains', 'contains_any'];
    default:
      return ['eq', 'ne', 'contains', 'in', 'not_in'];
  }
}

export const TASK_ACTION_LABEL: Record<Api.PartnerFlow.TaskAction, string> = {
  approve: '通过',
  reject: '驳回',
  return: '退回',
  transfer: '转办',
  addsign: '加签',
};

export const INTERVENE_OPS: Record<Api.PartnerFlow.InterveneOp, { label: string; dual: boolean; hint: string }> = {
  remind: { label: '催办', dual: false, hint: '给企业或审核人发提醒' },
  return_to: { label: '退回到前序节点', dual: false, hint: '不受节点配置的退回范围限制' },
  skip: { label: '跳过当前节点', dual: false, hint: '跳过缴费 / 考试节点需要第二人复核' },
  suspend: { label: '挂起', dual: false, hint: '实例挂起，计时器暂停' },
  resume: { label: '恢复', dual: false, hint: '恢复挂起的实例' },
  retry_action: { label: '重试自动动作', dual: false, hint: '自动动作失败后重试' },
  fix_data: { label: '修正数据', dual: false, hint: '修改节点已提交的数据，留前后值' },
  terminate: { label: '强制终止', dual: true, hint: '按退款策略处理已缴费用' },
  force_pass: { label: '强制通过', dual: true, hint: '直接跳到结束（通过）' },
};

export function formatCents(cents: number | null | undefined): string {
  if (cents === null || cents === undefined || !Number.isFinite(Number(cents))) return '-';
  return `¥${(Number(cents) / 100).toLocaleString('zh-CN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
}

export function formatTime(t: string | null | undefined): string {
  if (!t) return '-';
  return String(t).replace('T', ' ').replace(/\.\d+Z?$/, '').replace(/Z$/, '').slice(0, 16);
}

/** 求值结果里的值显示成文字 */
export function displayValue(v: unknown): string {
  if (v === null || v === undefined || v === '') return '-';
  if (typeof v === 'boolean') return v ? '是' : '否';
  if (Array.isArray(v)) return v.join('、');
  if (typeof v === 'object') return JSON.stringify(v);
  return String(v);
}

// ---------------- 表单字段：页面用的简化结构 ⇄ 引擎的 FormSchema 子集 ----------------
// 引擎（partner-service FormSchema）存平台表单 PersistedFieldSchema 子集：
//   {id, code, type: input_text|textarea|number|date_time|date_range|radio|checkbox|select|multi_select|attachment|image_upload|divider,
//    label, required, specialSettings: {options, format: mobile|email, maxLength, ...}}；数据按 code 存。
// 设计器和企业端渲染器用 Api.PartnerFlow.FormField（field + 简化类型），在读写边界转换，库里只落引擎格式。

const TO_SERVER_TYPE: Record<Api.PartnerFlow.FieldType, string> = {
  input: 'input_text',
  textarea: 'textarea',
  number: 'number',
  money: 'number',
  date: 'date_time',
  radio: 'radio',
  checkbox: 'checkbox',
  select: 'select',
  mobile: 'input_text',
  email: 'input_text',
  region: 'input_text',
  attachment: 'attachment',
  image: 'image_upload',
  divider: 'divider',
};

function compact(o: Record<string, unknown>) {
  return Object.fromEntries(Object.entries(o).filter(([, v]) => v !== undefined && v !== null && v !== '' && !(Array.isArray(v) && !v.length)));
}

export function fieldsToServer(list: Api.PartnerFlow.FormField[] | undefined): Record<string, unknown>[] {
  return (list ?? []).map((f) => {
    const ss = compact({
      options: ['radio', 'checkbox', 'select'].includes(f.type) ? f.options ?? [] : undefined,
      format: f.type === 'mobile' || f.type === 'email' ? f.type : undefined,
      kind: f.type === 'money' || f.type === 'region' ? f.type : undefined,
      dateType: f.type === 'date' ? 'date' : undefined,
      maxLength: f.max_length,
      min: f.min,
      max: f.max,
      maxCount: f.max_count,
      help: f.help,
      prefill: f.prefill,
    });
    return compact({ id: f.field, code: f.field, type: TO_SERVER_TYPE[f.type] ?? 'input_text', label: f.label, required: Boolean(f.required), placeholder: f.placeholder, specialSettings: ss });
  });
}

export function fieldsFromServer(list: unknown): Api.PartnerFlow.FormField[] {
  if (!Array.isArray(list)) return [];
  return list.map((raw: Record<string, any>) => {
    if (typeof raw?.field === 'string') return raw as Api.PartnerFlow.FormField; // 旧格式 / 已是页面格式
    const ss = (raw?.specialSettings ?? {}) as Record<string, any>;
    let type: Api.PartnerFlow.FieldType;
    switch (raw?.type) {
      case 'input_text':
        type = ss.format === 'mobile' || ss.format === 'email' ? ss.format : ss.kind === 'region' ? 'region' : 'input';
        break;
      case 'number':
        type = ss.kind === 'money' ? 'money' : 'number';
        break;
      case 'date_time':
      case 'date_range':
        type = 'date';
        break;
      case 'multi_select':
        type = 'checkbox';
        break;
      case 'image_upload':
        type = 'image';
        break;
      case 'textarea':
      case 'radio':
      case 'checkbox':
      case 'select':
      case 'attachment':
      case 'divider':
        type = raw.type;
        break;
      default:
        type = 'input';
    }
    return {
      field: String(raw?.code ?? raw?.id ?? ''),
      label: String(raw?.label ?? ''),
      type,
      required: Boolean(raw?.required),
      placeholder: raw?.placeholder,
      help: ss.help,
      options: Array.isArray(ss.options) ? ss.options.map((o: Record<string, any>) => ({ value: String(o.value ?? o.label), label: String(o.label ?? o.value) })) : undefined,
      min: ss.min ?? null,
      max: ss.max ?? null,
      max_length: ss.maxLength ?? null,
      max_count: ss.maxCount ?? null,
      prefill: ss.prefill ?? null,
    };
  });
}

/** 文件引用的 id（引擎存 {id,name,size,type}；兼容旧的 file_id） */
export function fileIdOf(f: Api.PartnerFlow.FileRef): Api.PartnerFlow.Id {
  return (f.id ?? f.file_id) as Api.PartnerFlow.Id;
}

// =====================================================================
// 企业端（P2 §7.1）
// =====================================================================

// ---------------- B 包返回 → 页面结构 ----------------

const CORE = '/api/v1/partner';

/** B 的门槛进度项 {key,label,cmp,required,actual,passed,available,note,progress,unit,source_time,guide{text,route},guide_url} → EvalItem */
function evalItemOf(raw: Record<string, any>): Api.PartnerFlow.EvalItem {
  const unit = raw.unit ? String(raw.unit) : '';
  const fmt = (v: unknown) => (v === null || v === undefined ? v : unit && typeof v !== 'boolean' ? `${v}${unit}` : v);
  return {
    metric: raw.metric ?? raw.key,
    label: String(raw.label ?? raw.name ?? raw.key ?? ''),
    current: raw.available === false ? raw.note || '暂不可用' : fmt(raw.actual ?? raw.current),
    target: fmt(raw.required ?? raw.target),
    met: Boolean(raw.passed ?? raw.met),
    progress: raw.progress ?? null,
    source_time: raw.source_time ?? null,
    guide: raw.guide ?? (raw.guide_url ? { route: raw.guide_url } : null),
    group: raw.group ?? raw.logic,
    items: Array.isArray(raw.items) ? raw.items.map(evalItemOf) : undefined,
  };
}

export function evalResultOf(raw: unknown): Api.PartnerFlow.EvalResult | null {
  if (!raw || typeof raw !== 'object') return null;
  const r = raw as Record<string, any>;
  const items = (Array.isArray(r.items) ? r.items : []).map(evalItemOf);
  return { passed: Boolean(r.passed), evaluated_at: r.evaluated_at ?? null, items, met_count: items.filter((i: Api.PartnerFlow.EvalItem) => i.met).length, total_count: items.length };
}

/** 流程动态的中文名（partner-service Flow 的事件代码）；没收录的写「流程有更新」，不把代码给人看 */
const EVENT_TITLE: Record<string, string> = {
  started: '发起申请',
  submitted: '提交申请',
  draft_saved: '暂存资料',
  node_completed: '完成步骤',
  node_skipped: '跳过步骤',
  returned: '退回修改',
  suspended: '流程暂停',
  resumed: '流程恢复',
  ended: '流程结束',
  end_effect_failed: '开通处理失败，等待重试',
  payment_paid: '已付款',
  payment_extended: '付款期限延长',
  payment_timeout: '付款超时',
  refund_requested: '申请退款',
  reminded: '发送提醒',
  data_fixed: '平台更正资料',
  intervention_requested: '平台申请人工处理',
  intervention_rejected: '人工处理未通过',
  intervention_executed: '人工处理已执行',
  task_claimed: '领取审核',
  task_approved: '审核通过',
  task_rejected: '审核拒绝',
  task_returned: '审核退回',
  task_transferred: '转交审核',
  task_addsign: '增加审核人',
  task_released: '审核任务重新分配',
  review_escalated: '审核超时，已上报',
};

function eventTitle(type: string): string {
  return EVENT_TITLE[type] ?? (type.startsWith('review_timeout') ? '审核超时，自动处理' : '流程有更新');
}

function timelineOf(list: unknown, runs: unknown = []): Api.PartnerFlow.TimelineEvent[] {
  if (!Array.isArray(list)) return [];
  const names = new Map((Array.isArray(runs) ? runs : []).map((r: Record<string, any>) => [String(r.node_id), r.name as string | undefined]));
  return list.map((e: Record<string, any>) => ({
    id: e.id,
    event_type: String(e.type ?? e.event_type ?? ''),
    title: e.title ?? eventTitle(String(e.type ?? e.event_type ?? '')),
    actor_type: e.actor?.type ?? e.actor_type,
    actor_name: e.actor_name ?? null,
    node_name: e.node_name ?? e.payload?.node_name ?? names.get(String(e.payload?.node_id ?? '')) ?? null,
    reason: e.reason ?? null,
    comment: e.comment ?? null,
    created_at: String(e.at ?? e.created_at ?? ''),
  }));
}

function returnOf(notice: unknown): Api.PartnerFlow.ReturnInfo | null {
  if (!notice || typeof notice !== 'object') return null;
  const n = notice as Record<string, any>;
  return { reason: n.reason ?? null, by_name: n.by ?? n.by_name ?? null, at: n.at ?? null, from_node_name: n.from_node_name ?? null };
}

/** 实例摘要（B InstancePresenter::brief）→ ApplicationRow */
function briefOf(d: Record<string, any>): Api.PartnerFlow.ApplicationRow {
  return {
    ...d,
    instance_no: d.instance_no,
    purpose: d.purpose,
    role_id: d.role_type_code ?? d.role_id,
    role_name: d.role_type_name ?? d.role_name ?? d.role_type_code,
    from_tier_name: fromTierOf(d),
    tier_name: d.to_plan_name ?? d.to_plan_code ?? d.tier_name ?? null,
    status: d.status,
    current_node_name: d.current_node_name ?? d.current?.name ?? null,
    current_actor: d.current_actor ?? null,
    waiting_for: d.waiting_for ?? null,
    started_at: d.started_at ?? null,
    ended_at: d.ended_at ?? null,
    created_at: d.created_at ?? d.started_at ?? null,
  } as Api.PartnerFlow.ApplicationRow;
}

/** 节点办理页：notice → returned，暂存优先于预填 */
/** 题目选项：B 存什么就回什么，可能是 ['甲','乙']、[{key,text}]、[{value,label}]；统一成 {key,text}，key 缺省用 A/B/C… */
function examQuestionOf(q: Record<string, any>): Api.PartnerFlow.ExamQuestion {
  const opts = (Array.isArray(q.options) ? q.options : []).map((o: unknown, i: number) => {
    const k = String.fromCharCode(65 + i);
    if (typeof o === 'string' || typeof o === 'number') return { key: k, text: String(o) };
    const x = (o ?? {}) as Record<string, any>;
    return { key: String(x.key ?? x.value ?? k), text: String(x.text ?? x.label ?? x.value ?? '') };
  });
  return { ...q, id: q.id, type: q.type, stem: String(q.stem ?? ''), options: opts, score: q.score } as Api.PartnerFlow.ExamQuestion;
}

/**
 * 考试 / 培训节点（B InstancePresenter::examInfo）→ ExamState（R3 P1-1）。
 * B：{mode, paper{name,pass_score,time_limit_minutes,max_attempts}, attempts_used, last{score,passed}, open_attempt_id,
 *     training{items[{id,title,url,min_seconds,seconds,confirmed}], done}}
 * 页面：paper_name / pass_score / used_attempts / last_score / trainings[{…, done, confirmed_at}]。
 */
export function examStateOf(raw: Record<string, any> | null | undefined, cfg: Record<string, any> = {}): Api.PartnerFlow.ExamState {
  const r = raw ?? {};
  const paper = (r.paper ?? {}) as Record<string, any>;
  const training = (r.training ?? {}) as Record<string, any>;
  const items: Record<string, any>[] = Array.isArray(training.items) ? training.items : Array.isArray(r.trainings) ? r.trainings : [];
  const num = (v: unknown) => (v === null || v === undefined || v === '' ? undefined : Number(v));
  return {
    ...r,
    mode: (r.mode ?? cfg.mode ?? 'exam') as 'exam' | 'training',
    attempt_id: r.attempt_id ?? r.open_attempt_id ?? null,
    paper_name: r.paper_name ?? paper.name,
    pass_score: num(r.pass_score ?? paper.pass_score ?? cfg.pass_score),
    time_limit_minutes: num(r.time_limit_minutes ?? paper.time_limit_minutes ?? cfg.time_limit_minutes) ?? null,
    max_attempts: num(r.max_attempts ?? paper.max_attempts ?? cfg.max_attempts) ?? null,
    used_attempts: Number(r.used_attempts ?? r.attempts_used ?? 0),
    last_score: r.last_score ?? r.last?.score ?? null,
    passed: r.passed ?? r.last?.passed ?? null,
    questions: Array.isArray(r.questions) ? r.questions.map(examQuestionOf) : undefined,
    trainings: items.map((t) => {
      const done = Boolean(t.confirmed ?? t.done ?? t.confirmed_at);
      return {
        ...t,
        id: t.id,
        title: String(t.title ?? t.name ?? t.id),
        url: t.url ?? null,
        kind: t.kind,
        min_seconds: Number(t.min_seconds ?? 0),
        seconds: Number(t.seconds ?? 0),
        done,
        confirmed_at: t.confirmed_at ?? (done ? 'confirmed' : null),
      };
    }),
    confirmed: Boolean(training.done ?? r.confirmed),
  };
}

function nodePageOf(raw: Record<string, any>): Api.PartnerFlow.NodePage {
  const cfg = (raw.config ?? {}) as Record<string, any>;
  const data = raw.draft ?? raw.data ?? raw.prefill?.data ?? null;
  const type = raw.type ?? raw.node_type;
  return {
    ...raw,
    ...(type === 'exam' ? { exam: examStateOf(raw.exam, cfg) } : {}),
    run_id: raw.run_id,
    node_id: raw.node_id,
    type: raw.type ?? raw.node_type,
    name: raw.name,
    status: raw.status,
    rev: raw.rev,
    editable: Boolean(raw.editable),
    description: raw.description ?? cfg.description ?? null,
    returned: raw.returned ?? returnOf(raw.notice),
    config: cfg,
    data,
  } as Api.PartnerFlow.NodePage;
}

/** 原套餐名；入驻、续费时和目标套餐相同，给 null，页面不显示「基础 → 基础」 */
function fromTierOf(d: Record<string, any> | null | undefined): string | null {
  const from = d?.from_plan_name ?? d?.from_plan_code ?? d?.from_tier_name ?? null;
  const same = d?.from_plan_code ? d.from_plan_code === d?.to_plan_code : from === (d?.to_plan_name ?? d?.to_plan_code);
  return same ? null : from;
}

/** 缴费信息（B PaymentService::info）→ PaymentInfo */
function paymentOf(raw: Record<string, any> | null | undefined): Api.PartnerFlow.PaymentInfo {
  const r = raw ?? {};
  const cur = (r.current ?? {}) as Record<string, any>;
  const due = (Array.isArray(r.due) ? r.due : []) as { kind?: string; amount_cents?: number }[];
  const dueCents = due.reduce((s, x) => s + Number(x.amount_cents ?? 0), 0);
  const paidCents = Object.values((r.paid_by_kind ?? {}) as Record<string, number>).reduce((s, x) => s + Number(x || 0), 0);
  return {
    order_no: cur.order_no ?? null,
    fee_name: r.name,
    amount_cents: Number(cur.amount_cents ?? dueCents),
    paid_cents: paidCents,
    status: String(cur.status ?? (dueCents === 0 && paidCents > 0 ? 'PAID' : 'PENDING')),
    lines: (Array.isArray(cur.lines) ? cur.lines : due).map((l: Record<string, any>) => ({
      name: String(l.name ?? l.fee_name ?? l.kind ?? l.fee_kind ?? ''),
      amount_cents: Number(l.amount_cents ?? 0),
      wallet_type: l.wallet_type ?? l.target_wallet_type ?? null,
    })),
    expires_at: cur.expires_at ?? null,
    already_paid: !cur.order_no && dueCents === 0 && paidCents > 0,
    pay_channels: r.pay_channels,
  };
}

// ---------------- 企业端：可申请角色（A 的角色 / 套餐目录 + B 的门槛进度） ----------------

function annualCents(p: Record<string, any>): number | null {
  const prices = (Array.isArray(p.prices) ? p.prices : []) as { months: number; price_cents: number }[];
  const y = prices.find((x) => Number(x.months) === 12) ?? prices[0];
  return y ? Number(y.price_cents) : null;
}

async function eligibilityOf(role: string, plan: string | null, purpose: string) {
  try {
    return await get<Record<string, any>>(`${FLOW}/eligibility`, { role_type_code: role, plan_code: plan ?? undefined, purpose });
  } catch {
    return null;
  }
}

/**
 * 可申请角色卡片：角色 / 套餐来自 A 的 GET /partner/role-types（含 plans、held），
 * 每个（角色, 档位）的门槛进度来自 B 的 GET /partner/flow/eligibility，在途申请来自 B 的 applications。
 */
export async function fetchEligibility(query?: Api.PartnerFlow.EligibilityQuery): Promise<Api.PartnerFlow.EligibilityList> {
  const purpose = query?.purpose ?? 'onboard';
  const [rtRaw, appsRaw, meRaw] = await Promise.all([
    get<unknown>(`${CORE}/role-types`),
    // include_person=1：本人以自然人身份发起的申请也算在途（R3 P1-4）
    get<unknown>(`${FLOW}/applications`, { page_size: 100, include_person: 1 }).catch(() => null),
    get<Record<string, any>>(`${CORE}/me`).catch(() => null),
  ]);
  // 自然人主体（P1-4）：/me 的 person_subject / person_memberships 是当前登录用户本人的，与企业主体分开
  const personSubject = (meRaw?.person_subject ?? null) as { id: Api.PartnerFlow.Id; name?: string } | null;
  const personMs = (Array.isArray(meRaw?.person_memberships) ? meRaw.person_memberships : []) as Record<string, any>[];
  const ENDED_MS = ['EXITED', 'REJECTED', 'WITHDRAWN', 'TERMINATED', 'CLOSED'];
  const personHeld = (code: string) =>
    personMs.find((m) => String(m.role_type_code ?? m.role_type?.code ?? '') === code && !ENDED_MS.includes(String(m.status ?? '')));
  let types = normalizeList<Record<string, any>>(rtRaw);
  if (query?.membership_id) types = types.filter((t) => String(t.held?.membership_id ?? '') === String(query.membership_id));
  if (query?.role_id) types = types.filter((t) => String(t.code) === String(query.role_id));
  const live = normalizePage<Record<string, any>>(appsRaw).items.filter((a) => !isEndedStatus(a.status));
  const needTier = ['onboard', 'add_role', 'upgrade', 'downgrade'].includes(purpose);

  const roles = await Promise.all(
    types.map(async (t): Promise<Api.PartnerFlow.RoleCard> => {
      const held = t.held as { membership_id?: Api.PartnerFlow.Id; status?: string; plan_code?: string } | null;
      const plans = (Array.isArray(t.plans) ? t.plans : []) as Record<string, any>[];
      const tiers = needTier
        ? await Promise.all(
            plans.map(async (p): Promise<Api.PartnerFlow.TierCard> => {
              const ev = await eligibilityOf(t.code, p.code, purpose);
              const result = evalResultOf(ev);
              return {
                id: p.code,
                code: p.code,
                name: String(p.name ?? p.code),
                description: p.description ?? null,
                annual_fee_cents: annualCents(p),
                deposit_cents: p.deposit_required_cents ?? null,
                prepay_cents: p.prepay_required_cents ?? null,
                eligibility: result,
                can_apply: p.applicable !== false && (result ? result.passed || ev?.block_apply === false : true),
                blocked_reason: p.applicable === false ? '该档位暂不可申请' : null,
                current: Boolean(held && held.plan_code === p.code),
                threshold_skipped_subjects: thresholdSkippedOf(p.threshold_by_subject),
              };
            }),
          )
        : [];
      const roleEv = needTier ? null : await eligibilityOf(t.code, held?.plan_code ?? null, purpose);
      const firstEv = needTier ? null : roleEv;
      const inFlight = live.find((a) => a.role_type_code === t.code);
      const pm = personHeld(String(t.code));
      return {
        id: t.code,
        code: t.code,
        name: String(t.name ?? t.code),
        description: t.description ?? null,
        allowed_subjects: Array.isArray(t.subject_types) ? t.subject_types : [],
        open: t.self_apply !== false || Boolean(held),
        tiers,
        eligibility: evalResultOf(firstEv),
        can_apply: firstEv ? Boolean(firstEv.passed) || firstEv.block_apply === false : undefined,
        blocked_reason: t.subject_type_allowed === false ? '当前主体类型不能申请该角色' : null,
        cooldown_until: firstEv?.cooldown_until ?? null,
        in_flight: inFlight ? { instance_no: inFlight.instance_no, status: inFlight.status, purpose: inFlight.purpose } : null,
        held: Boolean(held),
        membership_id: held?.membership_id ?? null,
        current_tier_id: held?.plan_code ?? null,
        subject_type_allowed: t.subject_type_allowed !== false,
        person_held: pm ? { membership_id: pm.id, status: String(pm.status ?? ''), plan_code: pm.plan_code ?? pm.plan?.code ?? null } : null,
      };
    }),
  );
  return {
    roles,
    subject_type: (meRaw?.subject?.subject_type ?? null) as string | null,
    person_subject: personSubject,
    person_memberships: personMs.map((m) => ({
      id: m.id,
      role_type_code: String(m.role_type_code ?? m.role_type?.code ?? ''),
      role_type_name: String(m.role_type_name ?? m.role_type?.name ?? m.role_type_code ?? ''),
      plan_name: (m.plan_name ?? m.plan?.name ?? m.plan_code ?? null) as string | null,
      status: String(m.status ?? ''),
      pending_order_no: (m.pending_order_no ?? null) as string | null,
      current_flow_instance_no: (m.current_flow_instance_no ?? null) as string | null,
    })),
  };
}

/** 套餐的 threshold_by_subject：值为空的主体类型不挂门槛（种子：推广渠道对自然人） */
function thresholdSkippedOf(v: unknown): string[] {
  let map = v;
  if (typeof map === 'string') map = safeJsonOr(map);
  if (!map || typeof map !== 'object' || Array.isArray(map)) return [];
  return Object.entries(map as Record<string, unknown>)
    .filter(([, x]) => x === null || x === '' || x === false)
    .map(([k]) => k);
}

function safeJsonOr(v: string): unknown {
  try {
    return JSON.parse(v);
  } catch {
    return null;
  }
}

export function refreshEligibility() {
  return send<{ queued?: boolean; next_allowed_at?: string | null }>('post', `${FLOW}/eligibility/refresh`);
}

function sleep(ms: number) {
  return new Promise((r) => setTimeout(r, ms));
}

/** 身份对应的最近一条流程实例（A 建身份 / 变更后 B 异步建实例，稍等重试几次） */
export async function fetchInstanceByMembership(membershipId: Api.PartnerFlow.Id, tries = 5): Promise<string | null> {
  for (let i = 0; i < tries; i += 1) {
    try {
      const d = await get<Record<string, any> | null>(`${FLOW}/by-membership/${membershipId}`);
      if (d?.instance_no) return String(d.instance_no);
    } catch (e) {
      if (!(e instanceof PartnerFlowError) || e.code !== 'NOT_FOUND') throw e;
    }
    await sleep(800);
  }
  return null;
}

/**
 * 发起申请。入口按 B 交接单 §一 分流：
 *   入驻 / 加身份 → A POST /partner/memberships {role_type_code, plan_code}（A 先过门槛闸）
 *   升级 / 降级 → A POST /partner/memberships/{id}/upgrade|downgrade {to_plan_code}
 *   续费 → A POST /partner/memberships/{id}/renew {to_plan_code?}
 *   退出 → A POST /partner/memberships/{id}/exit {reason}
 *   恢复 / 资料变更 → B POST /partner/flow/applications
 * 之后用 by-membership 取 B 自动建的流程实例；没配流程时返回 instance_no=null。
 */
/**
 * 身份当前在途的流程实例号（A 的身份详情带 current_flow_instance_no，K 包）。
 * 升级 / 降级 / 退出后 B 异步建实例，稍等重试；不能用 by-membership（它返回最近一条，可能是早已通过的入驻实例 —— R3 P1-6）。
 */
export async function fetchOpenInstanceOfMembership(
  membershipId: Api.PartnerFlow.Id,
  tries = 5,
  except?: string | null,
): Promise<{ instance_no: string | null; pending_order_no: string | null }> {
  let order: string | null = null;
  for (let i = 0; i < tries; i += 1) {
    try {
      const d = await get<Record<string, any>>(`${CORE}/memberships/${membershipId}`);
      const m = (d?.membership ?? d ?? {}) as Record<string, any>;
      const no = (m.current_flow_instance_no ?? d?.current_flow_instance_no ?? null) as string | null;
      order = (m.pending_order_no ?? d?.pending_order_no ?? null) as string | null;
      if (no && no !== except) return { instance_no: no, pending_order_no: order };
    } catch (e) {
      if (!(e instanceof PartnerFlowError) || e.code !== 'NOT_FOUND') throw e;
    }
    if (i < tries - 1) await sleep(800);
  }
  return { instance_no: null, pending_order_no: order };
}

export interface CreateApplicationResult {
  instance_no: string | null;
  membership_id?: Api.PartnerFlow.Id | null;
  /** 不走流程、直接建了待付订单（续费；没配流程的升级）：页面打开收银台 */
  order_no?: string | null;
  /** 0 元续费已直接生效 */
  renewed?: boolean;
}

export async function createApplication(
  body: Api.PartnerFlow.ApplyRequest & { reason?: string },
  idempotencyKey?: string,
): Promise<CreateApplicationResult> {
  const role = String(body.role_id);
  const plan = body.tier_id === null || body.tier_id === undefined ? undefined : String(body.tier_id);
  const mid = body.membership_id ?? null;
  const M = `${CORE}/memberships`;
  switch (body.purpose) {
    case 'onboard':
    case 'add_role': {
      // 自然人申请（R3 P1-4）：带 subject_type=NATURAL_PERSON，A 按当前登录用户建个人主体；企业 / 个体户不传，由 A 按企业资料判断
      const payload: Record<string, unknown> = { role_type_code: role, plan_code: plan };
      if (body.subject_type === 'NATURAL_PERSON') {
        payload.subject_type = 'NATURAL_PERSON';
        if (body.display_name) payload.display_name = body.display_name;
      }
      const r = await send<{ membership?: { id: Api.PartnerFlow.Id } }>('post', M, payload, idempotencyKey);
      const id = r?.membership?.id ?? null;
      return { instance_no: id ? await fetchInstanceByMembership(id) : null, membership_id: id };
    }
    case 'renew': {
      // 续费：A 直接建续费单、不走流程（RENEW 流程只在到期事件里启动）。用返回的订单号打开收银台（R3 P1-6）；
      // 若该身份恰好有在途流程（例如到期事件已启动续费流程），优先打开它
      if (!mid) throw new PartnerFlowError('VALIDATION_FAILED', '缺少要办理的身份');
      const r = await send<{ order_no?: string | null; renewed?: boolean }>('post', `${M}/${mid}/renew`, plan ? { to_plan_code: plan } : {}, idempotencyKey);
      if (r?.renewed) return { instance_no: null, membership_id: mid, renewed: true };
      const open = r?.order_no ? { instance_no: null, pending_order_no: r.order_no } : await fetchOpenInstanceOfMembership(mid, 1);
      return { instance_no: open.instance_no, membership_id: mid, order_no: r?.order_no ?? open.pending_order_no };
    }
    case 'upgrade':
    case 'downgrade':
    case 'exit': {
      if (!mid) throw new PartnerFlowError('VALIDATION_FAILED', '缺少要办理的身份');
      const path = body.purpose;
      const payload = body.purpose === 'exit' ? { reason: body.reason || '企业申请退出' } : { to_plan_code: plan };
      const r = await send<{ order_no?: string | null; flow_code?: string | null }>('post', `${M}/${mid}/${path}`, payload, idempotencyKey);
      // 没配流程的换档 A 直接建差价单：不用等实例
      if (r?.order_no && !r.flow_code) return { instance_no: null, membership_id: mid, order_no: r.order_no };
      const open = await fetchOpenInstanceOfMembership(mid);
      return { instance_no: open.instance_no, membership_id: mid, order_no: open.instance_no ? null : (r?.order_no ?? open.pending_order_no) };
    }
    default: {
      const r = await send<{ instance_no: string }>(
        'post',
        `${FLOW}/applications`,
        { purpose: body.purpose, role_type_code: role, membership_id: mid, reason: body.reason, reuse_last: body.reuse_last },
        idempotencyKey,
      );
      return { instance_no: r?.instance_no ?? null, membership_id: mid };
    }
  }
}

export async function fetchApplications(params?: { status?: string; purpose?: string; tab?: string; membership_id?: Api.PartnerFlow.Id; page?: number; page_size?: number }) {
  const { tab, ...rest } = params ?? {};
  // include_person=1：本人以自然人身份的申请一起列出（R3 P1-4）
  const page = normalizePage<Record<string, any>>(await get<unknown>(`${FLOW}/applications`, { include_person: 1, ...rest }));
  let items = page.items.map(briefOf);
  // B 只支持 status 过滤：页签在前端按当前办理方筛
  if (tab === 'todo') items = items.filter((r) => !isEndedStatus(r.status) && r.current_actor === 'E');
  else if (tab === 'platform') items = items.filter((r) => !isEndedStatus(r.status) && r.current_actor !== 'E');
  else if (tab === 'ended') items = items.filter((r) => isEndedStatus(r.status));
  return { ...page, items, total: tab ? items.length : page.total };
}

export async function fetchApplication(no: string): Promise<Api.PartnerFlow.ApplicationDetail> {
  const d = await get<Record<string, any>>(`${FLOW}/applications/${encodeURIComponent(no)}`);
  const cur = d?.current ? { ...d.current, node_type: d.current.type ?? d.current.node_type } : null;
  return {
    ...briefOf(d ?? {}),
    ...d,
    role_name: d?.role_type_name ?? d?.role_name,
    tier_name: d?.to_plan_name ?? d?.to_plan_code ?? null,
    from_tier_name: fromTierOf(d),
    steps: Array.isArray(d?.steps) ? d.steps : [],
    current: cur,
    runs: d?.runs ?? [],
    events: timelineOf(d?.timeline ?? d?.events, d?.runs),
    returned: returnOf(d?.current?.notice),
    reapply_at: d?.cooldown_until ?? null,
    threshold_snapshot: evalResultOf(d?.threshold),
  } as Api.PartnerFlow.ApplicationDetail;
}

export async function fetchNodePage(no: string, runId: Api.PartnerFlow.Id) {
  return nodePageOf(await get<Record<string, any>>(`${FLOW}/applications/${encodeURIComponent(no)}/nodes/${runId}`));
}

export function saveNodeDraft(no: string, runId: Api.PartnerFlow.Id, data: Record<string, unknown>, rev?: number) {
  return send<{ rev?: number }>('put', `${FLOW}/applications/${encodeURIComponent(no)}/nodes/${runId}/draft`, { data, rev });
}

export function submitNode(no: string, runId: Api.PartnerFlow.Id, data: Record<string, unknown>, rev: number | undefined, idempotencyKey: string) {
  return send<{ instance_no?: string; status?: string }>(
    'post',
    `${FLOW}/applications/${encodeURIComponent(no)}/nodes/${runId}/submit`,
    { data, rev },
    idempotencyKey,
  );
}

export async function fetchNodePayment(no: string, runId: Api.PartnerFlow.Id) {
  return paymentOf(await get<Record<string, any>>(`${FLOW}/applications/${encodeURIComponent(no)}/nodes/${runId}/payment`));
}

export function withdrawApplication(no: string, reason: string) {
  return send<unknown>('post', `${FLOW}/applications/${encodeURIComponent(no)}/withdraw`, { reason });
}

/** 开考：有未交卷的作答就续上，否则新开一次；返回 {attempt_id, deadline_at, answers, questions[{id,type,stem,options,score}]} */
export async function startExam(no: string, runId: Api.PartnerFlow.Id): Promise<Api.PartnerFlow.ExamState> {
  const r = await send<Record<string, any>>('post', `${FLOW}/applications/${encodeURIComponent(no)}/nodes/${runId}/exam/start`);
  return {
    attempt_id: r?.attempt_id ?? null,
    deadline_at: r?.deadline_at ?? null,
    answers: (r?.answers ?? {}) as Record<string, string | string[]>,
    questions: (Array.isArray(r?.questions) ? r.questions : []).map(examQuestionOf),
  };
}

/** 作答整卷保存（PUT answers） */
export function answerExam(attemptId: Api.PartnerFlow.Id, answers: Record<string, string | string[]>) {
  return send<unknown>('put', `${FLOW}/exam-attempts/${attemptId}/answers`, { answers });
}

export function submitExam(attemptId: Api.PartnerFlow.Id, answers: Record<string, string | string[]>) {
  return send<{ score: number; passed: boolean; remaining_attempts?: number }>('post', `${FLOW}/exam-attempts/${attemptId}/submit`, { answers });
}

/** 返回 B 的 trainingState {items[{id, seconds, confirmed}], done} */
export function reportTrainingProgress(no: string, runId: Api.PartnerFlow.Id, itemId: Api.PartnerFlow.Id, seconds: number) {
  return send<{ seconds?: number; done?: boolean; items?: { id: Api.PartnerFlow.Id; seconds?: number; confirmed?: boolean }[] }>('post', `${FLOW}/applications/${encodeURIComponent(no)}/nodes/${runId}/training/progress`, {
    item_id: String(itemId),
    seconds,
  });
}

/** 返回 B 的 trainingState；最后一份确认后 node_result = 'pass'（节点已完成） */
export function confirmTraining(no: string, runId: Api.PartnerFlow.Id, itemId: Api.PartnerFlow.Id) {
  return send<{ done?: boolean; node_result?: string | null }>('post', `${FLOW}/applications/${encodeURIComponent(no)}/nodes/${runId}/training/confirm`, { item_id: String(itemId) });
}

/**
 * 上传申请附件：先传 oss-service 私有盘，再到 A 登记（POST /partner/files {oss_file_id, scope:PRIVATE, ref_type, ref_id}），
 * 之后在流程数据里存 {id: oss_file_id, name, size, type}。
 * K 包：登记时带 ref_type=flow_instance、ref_id=实例号——A 的文件代理据此给经手该实例审核任务的平台审核人授权
 * （草稿里还没提交的附件不在节点提交数据里，不带这两个字段审核人看不到）。
 */
export async function registerPartnerFile(ossFileId: Api.PartnerFlow.Id, instanceNo?: string | null) {
  const ref = instanceNo ? { ref_type: 'flow_instance', ref_id: String(instanceNo) } : {};
  await send<unknown>('post', `${CORE}/files`, { oss_file_id: Number(ossFileId), scope: 'PRIVATE', ...ref });
}

/** 打开申请附件：A 的 GET /partner/files/{id} 校验归属后直接回文件流，这里取成 blob 地址 */
export async function fetchPartnerFileUrl(fileId: Api.PartnerFlow.Id): Promise<string> {
  try {
    const res = await axios.get(`${getServiceBaseURL()}${CORE}/files/${fileId}`, { headers: headers(), responseType: 'blob' });
    return URL.createObjectURL(res.data as Blob);
  } catch (e) {
    if (axios.isAxiosError(e) && e.response?.data instanceof Blob) {
      try {
        const body = JSON.parse(await (e.response.data as Blob).text());
        throw new PartnerFlowError(String(body.code ?? 'ERROR'), body.message ?? '', body.data, e.response.status);
      } catch (inner) {
        if (inner instanceof PartnerFlowError) throw inner;
      }
    }
    return rethrow(e);
  }
}

// =====================================================================
// 平台端（P2 §7.2）
// =====================================================================

/** B 的指标 / 参数类型 → 页面取值类型。list → string[]；role / paper / training 等引用型参数按文本输入编码 */
function valueTypeOf(t: unknown): Api.PartnerFlow.ValueType {
  switch (t) {
    case 'bool':
    case 'int':
    case 'decimal':
    case 'enum':
    case 'date':
    case 'string':
    case 'string[]':
      return t;
    case 'list':
      return 'string[]';
    default:
      return 'string';
  }
}

/**
 * B 的指标目录（MetricCatalog::describe）：类型字段叫 type，参数是 {name:<参数键>, label:<显示名>, type, default, options}。
 * 页面（rule-condition）用 value_type 和 {key, name}，这里统一转（R3 P1-7）。已经是页面形状的原样保留。
 */
export function normalizeMetric(m: Record<string, any>): Api.PartnerFlow.Metric {
  const params = (Array.isArray(m.params) ? m.params : []).map((p: Record<string, any>) => {
    const key = String(p.key ?? p.name ?? '');
    return {
      ...p,
      key,
      name: String(p.key !== undefined ? (p.name ?? p.label ?? key) : (p.label ?? p.name ?? key)),
      type: valueTypeOf(p.type),
      options: Array.isArray(p.options) ? p.options : undefined,
      default: p.default === null ? undefined : p.default,
    } as Api.PartnerFlow.MetricParam;
  });
  return {
    ...m,
    key: String(m.key),
    name: String(m.name ?? m.key),
    value_type: valueTypeOf(m.value_type ?? m.type),
    params,
    default_guide: m.default_guide ?? m.guide ?? null,
  } as Api.PartnerFlow.Metric;
}

export async function fetchMetrics(): Promise<Api.PartnerFlow.Metric[]> {
  return normalizeList<Record<string, any>>(await get<unknown>(`${ADMIN_FLOW}/metrics`)).map(normalizeMetric);
}

/**
 * 修旧数据（R3 P1-7）：旧编辑器把参数写成 params["undefined"]。指标只有一个参数时还给它，否则丢掉（回落默认值）。
 * 原地修改，返回是否改动过。后端求值和保存也做了同样的兼容。
 */
export function repairConditionParams(cond: Api.PartnerFlow.Condition, metric: Api.PartnerFlow.Metric | undefined): boolean {
  if (!cond.params || !Object.prototype.hasOwnProperty.call(cond.params, 'undefined')) return false;
  const bad = cond.params.undefined;
  delete cond.params.undefined;
  const ps = metric?.params ?? [];
  if (ps.length === 1 && ps[0].key && !(ps[0].key in cond.params)) cond.params[ps[0].key] = bad;
  if (!Object.keys(cond.params).length) delete cond.params;
  return true;
}

/**
 * 门槛：B 存「门槛组 set（code, rule_tree, block_apply, reapply_cooldown_days）」+「挂载 binding（角色, 档位, 用途 → set_code）」。
 * 页面按「角色 × 档位 × 用途」编辑，这里做映射：读时按挂载找组；存时先存组（编码按挂载生成，已挂载的沿用原编码）再挂载。
 * 注意：同一个门槛组挂在多处时，在这里改会影响所有挂载点（页面保存前会提示）。
 */
interface ThresholdIndex {
  sets: Record<string, any>[];
  bindings: { role_type_code: string; plan_code?: string | null; purpose?: string | null; set_code: string; updated_at?: string }[];
}

async function thresholdIndex(): Promise<ThresholdIndex> {
  const r = await get<Partial<ThresholdIndex>>(`${ADMIN_FLOW}/thresholds`);
  return { sets: Array.isArray(r?.sets) ? r.sets : [], bindings: Array.isArray(r?.bindings) ? r.bindings : [] };
}

function thresholdOf(idx: ThresholdIndex, b: ThresholdIndex['bindings'][number]): Api.PartnerFlow.Threshold | null {
  const set = idx.sets.find((x) => x.code === b.set_code);
  if (!set) return null;
  const shared = idx.bindings.filter((x) => x.set_code === b.set_code).length;
  return {
    code: set.code,
    name: set.name,
    shared_count: shared,
    role_id: b.role_type_code,
    tier_id: b.plan_code || null,
    purpose: (b.purpose || 'onboard') as Api.PartnerFlow.Purpose,
    rule_tree: set.rule_tree ?? { logic: 'AND', items: [] },
    block_apply: Boolean(set.block_apply),
    reapply_cooldown_days: Number(set.reapply_cooldown_days ?? 0),
    guide_overrides: set.guide_overrides ?? null,
    status: set.status,
    updated_at: set.updated_at ?? null,
  };
}

export async function fetchThreshold(q: { role_id: Api.PartnerFlow.Id; tier_id?: Api.PartnerFlow.Id | null; purpose: string }) {
  const idx = await thresholdIndex();
  const b = idx.bindings.find(
    (x) => x.role_type_code === String(q.role_id) && (x.plan_code || '') === String(q.tier_id ?? '') && (x.purpose || 'onboard') === q.purpose,
  );
  return b ? thresholdOf(idx, b) : null;
}

export async function fetchThresholdList(): Promise<Api.PartnerFlow.Threshold[]> {
  const idx = await thresholdIndex();
  return idx.bindings.map((b) => thresholdOf(idx, b)).filter((x): x is Api.PartnerFlow.Threshold => x !== null);
}

function thresholdCode(t: Api.PartnerFlow.Threshold) {
  const part = (v: unknown) => String(v ?? '').toUpperCase().replace(/[^A-Z0-9]+/g, '_').replace(/^_+|_+$/g, '');
  return `TH_${part(t.role_id)}_${part(t.tier_id) || 'ALL'}_${part(t.purpose)}`.slice(0, 48);
}

export async function saveThreshold(body: Api.PartnerFlow.Threshold): Promise<Api.PartnerFlow.Threshold> {
  const code = body.code || thresholdCode(body);
  const set = await send<Record<string, any>>('post', `${ADMIN_FLOW}/thresholds`, {
    code,
    name: body.name || code,
    rule_tree: body.rule_tree,
    block_apply: body.block_apply ?? true,
    reapply_cooldown_days: body.reapply_cooldown_days ?? 0,
    guide_overrides: body.guide_overrides ?? null,
    status: body.status ?? 'ACTIVE',
  });
  await send<unknown>('put', `${ADMIN_FLOW}/threshold-bindings`, {
    role_type_code: String(body.role_id),
    plan_code: body.tier_id ? String(body.tier_id) : null,
    purpose: body.purpose,
    set_code: code,
  });
  return { ...body, code, updated_at: set?.updated_at ?? null };
}

export async function previewThreshold(companyId: Api.PartnerFlow.Id, ruleTree: Api.PartnerFlow.RuleGroup) {
  return evalResultOf(await send<unknown>('post', `${ADMIN_FLOW}/thresholds/preview`, { company_id: Number(companyId), rule_tree: ruleTree, force: true })) ?? { passed: false, items: [] };
}

export async function fetchFlows(params?: { purpose?: string; keyword?: string }): Promise<Api.PartnerFlow.FlowRow[]> {
  const list = normalizeList<Record<string, any>>(await get<unknown>(`${ADMIN_FLOW}/flows`, params));
  return list.map((f) => ({
    ...f,
    flow_code: f.flow_code ?? f.code,
    name: String(f.name ?? f.flow_code),
    purpose: f.purpose,
    latest_version: f.latest_published_version ?? f.latest_version ?? null,
    latest_published_at: f.published_at ?? f.latest_published_at ?? null,
    in_flight: f.running_instances ?? f.in_flight ?? 0,
    bindings: (Array.isArray(f.bindings) ? f.bindings : []).map((b: Record<string, any>) => ({
      role_name: b.role_name ?? b.role_type_code,
      tier_name: b.tier_name ?? (b.plan_code || null),
      purpose: b.purpose,
    })),
  }));
}

export function createFlow(body: { flow_code: string; name: string; purpose: Api.PartnerFlow.Purpose; remark?: string; copy_from?: { flow_code: string; version?: number | null } | null }) {
  return send<Api.PartnerFlow.FlowRow>('post', `${ADMIN_FLOW}/flows`, body);
}

export async function fetchFlowVersions(code: string) {
  const list = normalizeList<Record<string, any>>(await get<unknown>(`${ADMIN_FLOW}/flows/${encodeURIComponent(code)}/versions`));
  return list.map((v) => ({ ...v, in_flight: v.running_instances ?? v.in_flight ?? 0 }) as Api.PartnerFlow.VersionRow);
}

export function fetchFlowVersion(code: string, version: number) {
  return get<Api.PartnerFlow.FlowVersion>(`${ADMIN_FLOW}/flows/${encodeURIComponent(code)}/versions/${version}`);
}

/** 草稿不存在时后端返回最新发布版（status=published），页面据此显示「基于 vN 新建草稿」 */
export function fetchFlowDraft(code: string) {
  return get<Api.PartnerFlow.FlowVersion>(`${ADMIN_FLOW}/flows/${encodeURIComponent(code)}/draft`);
}

/** updated_at 是乐观锁：草稿被别人改过时 409 STALE_DRAFT */
export function saveFlowDraft(code: string, body: { name?: string; graph: Api.PartnerFlow.Graph; settings?: Api.PartnerFlow.FlowSettings; remark?: string; updated_at?: string | null }) {
  return send<Api.PartnerFlow.FlowVersion>('put', `${ADMIN_FLOW}/flows/${encodeURIComponent(code)}/draft`, body);
}

export async function validateFlow(code: string): Promise<Api.PartnerFlow.ValidateResult> {
  const r = await send<Partial<Api.PartnerFlow.ValidateResult> & { issues?: Api.PartnerFlow.Problem[]; errors?: Api.PartnerFlow.Problem[]; warnings?: Api.PartnerFlow.Problem[] }>(
    'post',
    `${ADMIN_FLOW}/flows/${encodeURIComponent(code)}/validate`,
  );
  const problems = r?.issues ?? r?.problems ?? [
    ...(r?.errors ?? []).map((p) => ({ ...p, level: 'error' as const })),
    ...(r?.warnings ?? []).map((p) => ({ ...p, level: 'warning' as const })),
  ];
  return { ok: r?.ok ?? !problems.some((p) => p.level === 'error'), problems, in_flight: r?.in_flight, current_version: r?.current_version };
}

export async function publishFlow(code: string) {
  const r = await send<{ version: number; warnings?: Api.PartnerFlow.Problem[]; in_flight?: { version: number; count: number }[] }>(
    'post',
    `${ADMIN_FLOW}/flows/${encodeURIComponent(code)}/publish`,
  );
  return { ...r, in_flight_count: (r?.in_flight ?? []).reduce((n, x) => n + Number(x.count || 0), 0) };
}

export function copyFlowVersion(code: string, version: number) {
  return send<Api.PartnerFlow.FlowVersion>('post', `${ADMIN_FLOW}/flows/${encodeURIComponent(code)}/versions/${version}/copy`);
}

export function archiveFlowVersion(code: string, version: number) {
  return send<unknown>('post', `${ADMIN_FLOW}/flows/${encodeURIComponent(code)}/versions/${version}/archive`);
}

/** 试走：B 返回 {ok, issues, path:[{id,name,type}], end} */
export async function dryRunFlow(code: string, variables: Record<string, unknown>, choices?: Record<string, string>): Promise<Api.PartnerFlow.DryRunResult> {
  const r = await send<Record<string, any>>('post', `${ADMIN_FLOW}/flows/${encodeURIComponent(code)}/dry-run`, { vars: variables, choices: choices ?? {} });
  const issues = (Array.isArray(r?.issues) ? r.issues : []) as Api.PartnerFlow.Problem[];
  const path = (Array.isArray(r?.path) ? r.path : []).map((p: Record<string, any>) => ({ node_id: String(p.node_id ?? p.id), name: p.name, port: p.port ?? null }));
  const message = r?.ok === false ? issues.filter((i) => i.level === 'error').map((i) => i.message).join('；') || '草稿校验未通过' : r?.end ? `结束于：${r.end}` : null;
  return { path, message };
}

/** 绑定：B 用 role_type_code / plan_code（空串 = 全部档位）；页面的 role_id / tier_id 就是这两个编码 */
export async function fetchBindings(): Promise<Api.PartnerFlow.Binding[]> {
  const list = normalizeList<Record<string, any>>(await get<unknown>(`${ADMIN_FLOW}/bindings`));
  return list.map((b) => ({ role_id: b.role_type_code ?? b.role_id, tier_id: b.plan_code || b.tier_id || null, purpose: b.purpose, flow_code: b.flow_code ?? null }));
}

export function saveBindings(items: Api.PartnerFlow.Binding[]) {
  return send<unknown>('put', `${ADMIN_FLOW}/bindings`, {
    items: items.map((b) => ({ role_type_code: String(b.role_id), plan_code: b.tier_id ? String(b.tier_id) : null, purpose: b.purpose, flow_code: b.flow_code || null })),
  });
}

/** 配置下拉：审核岗位 / 试卷 / 培训 / 合同模板（P2 §7.2 CRUD 的列表接口） */
export async function fetchOptions(kind: 'review-posts' | 'exam-papers' | 'trainings' | 'contract-templates'): Promise<Api.PartnerFlow.Option[]> {
  const list = normalizeList<Record<string, any>>(await get<unknown>(`${ADMIN_FLOW}/${kind}`));
  // 引擎配置里引用岗位 / 试卷 / 培训都用编码（post_code / paper_code / training_code），所以 id 取 code 优先
  return list.map((r) => ({ id: r.code ?? r.id, name: String(r.name ?? r.title ?? r.code ?? r.id), code: r.code, extra: r }));
}

/** 角色类型 + 档位（A 包核心接口），用于门槛树、绑定、筛选 */
export async function fetchRoleOptions(): Promise<Api.PartnerFlow.RoleOption[]> {
  const [rolesRaw, plansRaw] = await Promise.all([
    get<unknown>(`${ADMIN_CORE}/role-types`),
    get<unknown>(`${ADMIN_CORE}/plans`).catch(() => []),
  ]);
  const roles = normalizeList<Record<string, any>>(rolesRaw);
  const plans = normalizeList<Record<string, any>>(plansRaw);
  return roles.map((r) => {
    const own = Array.isArray(r.plans) && r.plans.length
      ? r.plans
      : plans.filter((p) => p.role_type_id === r.id || p.role_type_code === r.code || p.role_id === r.id);
    return {
      // 流程 / 门槛 / 绑定都按编码引用角色与档位，所以 id 用 code
      id: r.code ?? r.id,
      code: r.code,
      name: String(r.name ?? r.code),
      tiers: own.map((p: Record<string, any>) => ({ id: p.code ?? p.id, code: p.code, name: String(p.name ?? p.code) })),
    };
  });
}

/**
 * 钱包类型（billing H3：GET /api/v1/billing/admin/wallet-types）。partner-service 没有这条路由（R3 §2.1），
 * 原来请求 /partner/admin/wallet-types 必定失败、设计器回落种子默认值，平台新建的钱包类型选不到。拿不到时设计器仍用种子默认值。
 */
export async function fetchWalletTypes(): Promise<Api.PartnerFlow.Option[]> {
  const list = (await fetchBillingWalletTypes()) as unknown as Record<string, any>[];
  return list.map((w) => ({ id: w.code ?? w.id, code: w.code, name: String(w.name ?? w.code), extra: w }));
}

function myUserId(): string {
  try {
    return String(useAuthStore().userInfo?.userId ?? '');
  } catch {
    return '';
  }
}

/** B 的任务行（InstancePresenter::task）→ TaskRow */
function taskRowOf(t: Record<string, any>): Api.PartnerFlow.TaskRow {
  const inst = (t.instance ?? {}) as Record<string, any>;
  const me = myUserId();
  return {
    ...t,
    id: t.task_id ?? t.id,
    instance_no: inst.instance_no ?? t.instance_no,
    company_id: inst.company_id ?? t.company_id,
    company_name: t.company_name ?? inst.company?.name ?? (inst.company_id ? `企业 #${inst.company_id}` : undefined),
    role_name: inst.role_type_name ?? inst.role_type_code,
    tier_name: inst.to_plan_name ?? inst.to_plan_code ?? null,
    purpose: inst.purpose ?? t.purpose,
    flow_code: inst.flow_code,
    flow_version: inst.flow_version,
    node_id: t.node?.node_id ?? t.node_id,
    node_name: t.node?.name ?? t.node_name,
    post_name: t.assignee_type === 'post' ? t.post_name ?? '岗位池' : null,
    sign_mode: t.sign_mode,
    claimed_by: t.claimed_by ?? null,
    claimed_by_name: t.claimed_by_name ?? (t.claimed_by ? (String(t.claimed_by) === me ? '我' : `用户 #${t.claimed_by}`) : null),
    claimed_by_me: Boolean(me && t.claimed_by && String(t.claimed_by) === me),
    status: t.status,
    due_at: t.due_at ?? null,
    overdue: Boolean(t.overdue),
    created_at: t.created_at ?? null,
  } as Api.PartnerFlow.TaskRow;
}

/** scope：页面 mine / post（岗位池）/ all → B 的 mine / claimable / all */
export async function fetchTasks(query: Api.PartnerFlow.TaskQuery) {
  const scope = query.scope === 'post' ? 'claimable' : query.scope ?? 'mine';
  const [raw, mine, pool] = await Promise.all([
    get<unknown>(`${ADMIN_FLOW}/tasks`, { ...query, scope }),
    get<unknown>(`${ADMIN_FLOW}/tasks`, { scope: 'mine', page_size: 1 }).catch(() => null),
    get<unknown>(`${ADMIN_FLOW}/tasks`, { scope: 'claimable', page_size: 1 }).catch(() => null),
  ]);
  const page = normalizePage<Record<string, any>>(raw);
  const counts: Api.PartnerFlow.TaskCounts = { mine: normalizePage(mine).total, post: normalizePage(pool).total };
  return { ...page, items: page.items.map(taskRowOf), counts };
}

export function claimTask(id: Api.PartnerFlow.Id) {
  return send<unknown>('post', `${ADMIN_FLOW}/tasks/${id}/claim`);
}

export function releaseTask(id: Api.PartnerFlow.Id) {
  return send<unknown>('post', `${ADMIN_FLOW}/tasks/${id}/release`);
}

export function actTask(id: Api.PartnerFlow.Id, body: Api.PartnerFlow.TaskActionRequest, idempotencyKey: string) {
  return send<unknown>('post', `${ADMIN_FLOW}/tasks/${id}/actions`, body, idempotencyKey);
}

export interface BatchActResult {
  done: number;
  failed: { id: Api.PartnerFlow.Id; code?: string; message: string }[];
}

/**
 * 批量通过 / 驳回。B 返回逐条结果 [{task_id, ok, code?, message?}]（R3 P1-8）；也兼容 {done, failed[]} 形状。
 * 请求里没有对应结果的任务按失败计（不能当成功）。
 */
export async function batchActTasks(ids: Api.PartnerFlow.Id[], action: 'approve' | 'reject', comment: string, idempotencyKey: string): Promise<BatchActResult> {
  const raw = await send<unknown>('post', `${ADMIN_FLOW}/tasks/batch-actions`, { task_ids: ids.map(Number), action, comment }, idempotencyKey);
  const obj = (raw ?? {}) as Record<string, any>;
  const list: Record<string, any>[] = Array.isArray(raw) ? raw : Array.isArray(obj.items) ? obj.items : Array.isArray(obj.results) ? obj.results : [];
  if (!list.length && Array.isArray(obj.failed)) {
    return { done: Number(obj.done ?? ids.length - obj.failed.length), failed: obj.failed };
  }
  const seen = new Set<number>();
  const failed: BatchActResult['failed'] = [];
  let done = 0;
  for (const it of list) {
    const id = Number(it.task_id ?? it.id);
    seen.add(id);
    if (it.ok === false || it.error) failed.push({ id, code: it.code, message: String(it.message ?? it.error ?? '处理失败') });
    else done++;
  }
  ids.map(Number).filter((id) => !seen.has(id)).forEach((id) => failed.push({ id, message: '没有返回结果，请刷新后核对' }));
  return { done, failed };
}

export async function fetchInstances(params: Record<string, unknown>) {
  return normalizePage<Api.PartnerFlow.ApplicationRow & { company_name?: string }>(await get<unknown>(`${ADMIN_FLOW}/instances`, params));
}

/**
 * 平台查看实例（B detail(platform)：brief + steps + current(含完整配置) + timeline + runs + tasks + interventions）。
 * 「我能办的任务」从 tasks 里挑：我已认领 > 指派给我 > 岗位池未认领。
 */
export { reviewButtonsOf };

export async function fetchInstance(no: string): Promise<Api.PartnerFlow.InstanceDetail> {
  const d = await get<Record<string, any>>(`${ADMIN_FLOW}/instances/${encodeURIComponent(no)}`);
  const me = myUserId();
  const cur = d?.current ? ({ ...d.current, node_type: d.current.type ?? d.current.node_type } as Record<string, any>) : null;
  const cfg = (cur?.config ?? {}) as Record<string, any>;
  const rawTasks = ((cur?.tasks ?? d?.tasks ?? []) as Record<string, any>[]).filter((t) => !cur || !t.node_run_id || String(t.node_run_id) === String(cur.run_id));
  const pending = rawTasks.filter((t) => t.status === 'pending');
  const mineTask =
    pending.find((t) => me && String(t.claimed_by ?? '') === me) ??
    pending.find((t) => me && t.assignee_type === 'user' && String(t.assignee_id) === me) ??
    pending.find((t) => t.assignee_type === 'post' && !t.claimed_by) ??
    null;
  const task = mineTask
    ? {
        ...taskRowOf({ ...mineTask, task_id: mineTask.id, instance: d, node: cur ? { node_id: cur.node_id, name: cur.name } : null }),
        review_fields: fieldsFromServer(cfg.fields),
        opinion_required: Boolean(cfg.opinion_required),
        buttons: reviewButtonsOf(cfg.buttons),
        return_scope: cfg.return_scope,
      }
    : null;
  const runs = ((d?.runs ?? []) as Record<string, any>[]).map(
    (r): Record<string, any> => ({
      ...r,
      node_type: r.type ?? r.node_type,
      config: cur && String(r.run_id) === String(cur.run_id) ? cfg : (r.config ?? null),
    }),
  );
  // 退回候选：走过的企业 / 平台节点（引擎再按 return_scope 校验）
  const seen = new Set<string>();
  const returnTargets = runs
    .filter((r) => ['completed', 'superseded'].includes(String(r.status)) && ['E', 'P'].includes(String(r.actor)) && r.node_id !== cur?.node_id)
    .filter((r) => !seen.has(r.node_id) && seen.add(r.node_id))
    .map((r) => ({ node_id: String(r.node_id), name: String(r.name ?? r.node_id), actor: r.actor }));
  return {
    ...d,
    instance_no: d?.instance_no,
    status: d?.status,
    purpose: d?.purpose,
    company: d?.company ?? (d?.company_id ? { id: d.company_id, name: `企业 #${d.company_id}` } : null),
    role_name: d?.role_type_name ?? d?.role_type_code,
    tier_name: d?.to_plan_name ?? d?.to_plan_code ?? null,
    from_tier_name: fromTierOf(d),
    threshold_snapshot: evalResultOf(d?.threshold),
    runs,
    events: timelineOf(d?.timeline, d?.runs),
    current: cur,
    task,
    return_targets: returnTargets,
  } as Api.PartnerFlow.InstanceDetail;
}

/** 干预：B 收 {op, reason, params}；页面的 target_node_id / run_id / data 放进 params */
export function interveneInstance(no: string, body: Api.PartnerFlow.InterveneRequest, idempotencyKey: string) {
  const { op, reason, ...params } = body;
  return send<Api.PartnerFlow.InterveneResult>('post', `${ADMIN_FLOW}/instances/${encodeURIComponent(no)}/intervene`, { op, reason, params }, idempotencyKey);
}

export async function fetchInterventions(params?: { status?: string }) {
  const list = normalizePage<Record<string, any>>(await get<unknown>(`${ADMIN_FLOW}/interventions`, { status: 'PENDING', ...(params ?? {}) })).items;
  const me = myUserId();
  return list.map((v) => ({
    ...v,
    id: v.id,
    instance_no: v.instance_no,
    company_name: v.company_name ?? (v.company_id ? `企业 #${v.company_id}` : undefined),
    op: v.op,
    reason: v.reason,
    requested_by: v.requested_by,
    requested_by_name: v.requested_by_name ?? `用户 #${v.requested_by}`,
    requested_by_me: Boolean(me && String(v.requested_by) === me),
    status: String(v.status ?? '').toLowerCase(),
    created_at: v.created_at ?? null,
  })) as Api.PartnerFlow.Intervention[];
}

export function decideIntervention(id: Api.PartnerFlow.Id, decision: 'approve' | 'reject', comment: string) {
  return send<unknown>('post', `${ADMIN_FLOW}/interventions/${id}/${decision}`, { comment });
}

/** 转办 / 加签的候选人：各审核岗位成员（B 的 review-posts 带 members[{user_id,user_name}]） */
export async function fetchReviewers(): Promise<Api.PartnerFlow.PlatformUser[]> {
  const posts = normalizeList<Record<string, any>>(await get<unknown>(`${ADMIN_FLOW}/review-posts`));
  const map = new Map<string, Api.PartnerFlow.PlatformUser>();
  posts.forEach((p) =>
    (Array.isArray(p.members) ? p.members : []).forEach((m: Record<string, any>) => {
      const id = m.user_id ?? m.id;
      if (id !== undefined && !map.has(String(id))) map.set(String(id), { id, name: String(m.user_name ?? m.name ?? `用户 #${id}`) });
    }),
  );
  return [...map.values()];
}
