import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';
import { PartnerApiError, toPaged } from './partner-core';

/**
 * 合作伙伴 · 委托接口（F 包前端；后端 partner-service Delegation 模块 + users-service 委托身份）。
 *
 *   /api/v1/partner/delegations/customer/**   企业侧（委托与验收）
 *   /api/v1/partner/delegations/workbench/**  伙伴侧（委托工作台）
 *   /api/v1/partner/admin/delegations/**      平台监管
 *   /api/v1/auth/delegate/{exchange,exit}     委托身份进出（网关转 users-service）
 *
 * 信封 {code, message, data}：code 不是 OK 抛 PartnerApiError（复用 J 的类，usePartnerError 统一出文案）。
 * 伙伴侧接口一律不带 company_id 参数：委托单归属由后端按当前登录企业判断（P5 §7「伙伴控台不接受 company_id」）。
 */

const CUSTOMER = '/api/v1/partner/delegations/customer';
const WORKBENCH = '/api/v1/partner/delegations/workbench';
const ADMIN = '/api/v1/partner/admin/delegations';

type Dlg = Api.PartnerDelegation.Delegation;

function headers(): Record<string, string> {
  const h: Record<string, string> = { Accept: 'application/json', 'Content-Type': 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) h.Authorization = Authorization;
  return h;
}

function unwrap<T>(body: unknown, status?: number): T {
  if (body && typeof body === 'object' && 'code' in body) {
    const env = body as { code: unknown; message?: string; data: T };
    if (env.code !== 'OK' && env.code !== 'ok' && env.code !== '0000') {
      throw new PartnerApiError(String(env.code), env.message || '', env.data, status);
    }
    return env.data;
  }
  return body as T;
}

async function get<T>(path: string, params?: object): Promise<T> {
  const res = await axios.get(`${getServiceBaseURL()}${path}`, { headers: headers(), params });
  return unwrap<T>(res.data, res.status);
}

async function send<T>(method: 'post' | 'put' | 'delete', path: string, body?: unknown): Promise<T> {
  const res =
    method === 'delete'
      ? await axios.delete(`${getServiceBaseURL()}${path}`, { headers: headers(), data: body })
      : await axios[method](`${getServiceBaseURL()}${path}`, body ?? {}, { headers: headers() });
  return unwrap<T>(res.data, res.status);
}

function arr<T>(v: unknown): T[] {
  return Array.isArray(v) ? (v as T[]) : [];
}

function num(v: unknown): number | null {
  if (v === null || v === undefined || v === '') return null;
  const n = Number(v);
  return Number.isFinite(n) ? n : null;
}

export function emptyScope(): Api.PartnerDelegation.Scope {
  return {
    systems: [],
    objects: { publish_config: false, data_factory: false, ai_tools: false, ai_studio: false },
    sensitive_fields: [],
    with_sample_data: false,
    bulk_delete_confirm: 50,
  };
}

function normalizeScope(raw: unknown): Api.PartnerDelegation.Scope {
  const r = (raw ?? {}) as Record<string, any>;
  const base = emptyScope();
  return {
    systems: arr<Record<string, any>>(r.systems).map((s) => ({
      system_id: Number(s.system_id),
      system_name: s.system_name ?? s.name ?? undefined,
      mode: (s.mode ?? 'data') as Api.PartnerDelegation.SystemMode,
      columns: arr<Record<string, any>>(s.columns).map((c) => ({
        column_id: Number(c.column_id),
        column_name: c.column_name ?? c.name ?? undefined,
        ops: arr<Api.PartnerDelegation.DataOp>(c.ops),
      })),
    })),
    objects: { ...base.objects, ...(r.objects ?? {}) },
    sensitive_fields: arr<Api.PartnerDelegation.SensitiveField>(r.sensitive_fields),
    with_sample_data: Boolean(r.with_sample_data),
    bulk_delete_confirm: num(r.bulk_delete_confirm) ?? 50,
  };
}

export function normalizeDelegation(raw: Record<string, any>): Dlg {
  return {
    id: Number(raw.id),
    no: String(raw.no ?? raw.delegation_no ?? raw.id ?? ''),
    status: (raw.status ?? 'DRAFT') as Api.PartnerDelegation.Status,
    flags: arr<string>(raw.flags),
    types: arr<Api.PartnerDelegation.Kind>(raw.types),
    customer_company_id: Number(raw.customer_company_id ?? 0),
    customer_name: raw.customer_name ?? null,
    partner_subject_id: Number(raw.partner_subject_id ?? raw.partner_id ?? 0),
    partner_name: raw.partner_name ?? null,
    membership_id: num(raw.membership_id),
    template_code: raw.template_code ?? null,
    scope: normalizeScope(raw.scope ?? raw.scope_json),
    accept_by: raw.accept_by ?? null,
    first_enter_by: raw.first_enter_by ?? null,
    deliver_by: raw.deliver_by ?? null,
    access_expires_at: raw.access_expires_at ?? null,
    ai_payer: (String(raw.ai_payer ?? 'PARTNER').toUpperCase() === 'CUSTOMER' ? 'CUSTOMER' : 'PARTNER'),
    ai_cap_points: num(raw.ai_cap_points),
    max_staff: num(raw.max_staff),
    reviewer_user_ids: arr<number>(raw.reviewer_user_ids).map(Number),
    requirement_md: String(raw.requirement_md ?? ''),
    attachment_file_ids: arr<number>(raw.attachment_file_ids).map(Number),
    milestones: arr<Api.PartnerDelegation.Milestone>(raw.milestones),
    sandbox_company_id: num(raw.sandbox_company_id),
    sandbox_state: raw.sandbox_state ?? null,
    round: Number(raw.round ?? 0),
    created_at: raw.created_at ?? null,
    accepted_at: raw.accepted_at ?? null,
    first_entered_at: raw.first_entered_at ?? null,
    submitted_at: raw.submitted_at ?? null,
    published_at: raw.published_at ?? null,
    completed_at: raw.completed_at ?? null,
    closed_at: raw.closed_at ?? null,
    terminated_reason: raw.terminated_reason ?? null,
    paused_by: raw.paused_by ?? null,
    allowed_actions: arr<string>(raw.allowed_actions),
    submissions: Array.isArray(raw.submissions) ? arr<Record<string, any>>(raw.submissions).map(normalizeSubmission) : undefined,
    sent_at: raw.sent_at ?? null,
    terminated_at: raw.terminated_at ?? null,
    terminated_by: raw.terminated_by ?? null,
    terminate_requested_at: raw.terminate_requested_at ?? null,
    terminate_request_reason: raw.terminate_request_reason ?? null,
    access_sync_error: raw.access_sync_error ?? null,
    terminate_deferred: Boolean(raw.terminate_deferred),
    publishing: raw.publishing ?? null,
    pending_review: raw.pending_review ?? null,
    staff: Array.isArray(raw.staff) ? arr<Api.PartnerDelegation.Staff>(raw.staff) : undefined,
    sessions: Array.isArray(raw.sessions) ? arr<Api.PartnerDelegation.Session>(raw.sessions) : undefined,
    publishes: Array.isArray(raw.publishes) ? arr<Api.PartnerDelegation.PublishRecord>(raw.publishes) : undefined,
    force_terminate_check: raw.force_terminate_check ?? null,
  };
}

/** 审核意见：后端已统一成 comment + comment_items；旧数据 comments 可能是字符串或对象，这里兜底 */
export function normalizeSubmission(raw: Record<string, any>): Api.PartnerDelegation.Submission {
  const legacy = raw.comments;
  let comment: string | null = typeof raw.comment === 'string' && raw.comment ? raw.comment : null;
  let items: Record<string, string> = raw.comment_items && typeof raw.comment_items === 'object' && !Array.isArray(raw.comment_items) ? raw.comment_items : {};
  if (comment === null && typeof legacy === 'string' && legacy) comment = legacy;
  if (legacy && typeof legacy === 'object' && !Array.isArray(legacy)) {
    if (comment === null && typeof legacy.comment === 'string' && legacy.comment) comment = legacy.comment;
    if (!Object.keys(items).length) {
      const src = legacy.items && typeof legacy.items === 'object' ? legacy.items : 'comment' in legacy ? {} : legacy;
      items = Object.fromEntries(Object.entries(src as Record<string, unknown>).filter(([, v]) => typeof v === 'string' && v)) as Record<string, string>;
    }
  }
  return {
    ...(raw as Api.PartnerDelegation.Submission),
    id: Number(raw.id),
    round: Number(raw.round ?? 0),
    status: String(raw.status ?? ''),
    comment,
    comment_items: items,
    data_summary: raw.data_summary ?? null,
  };
}

/** 委托 / 沙箱开关（不过功能闸）：关着时页面显示「暂未开放」而不是报错 */
export async function fetchDelegationFeatures(): Promise<Api.PartnerDelegation.FeatureFlags> {
  try {
    const r = (await get<Record<string, any>>('/api/v1/partner/delegations/features')) ?? {};
    return { delegation_enabled: Boolean(r.delegation_enabled), sandbox_enabled: Boolean(r.sandbox_enabled) };
  } catch (e) {
    // 旧版本后端没有这个接口：当作开着，由各接口自己报 FEATURE_DISABLED
    if (isFeatureDisabled(e)) return { delegation_enabled: false, sandbox_enabled: false };
    return { delegation_enabled: true, sandbox_enabled: true };
  }
}

/** 接口报 FEATURE_DISABLED（委托或沙箱开关关着） */
export function isFeatureDisabled(e: unknown): boolean {
  if (e instanceof PartnerApiError) return e.code === 'FEATURE_DISABLED';
  // HTTP 4xx 时 axios 直接抛 AxiosError，信封在 response.data 里
  const body = (e as { response?: { data?: { code?: unknown } } } | null)?.response?.data;
  return Boolean(body && body.code === 'FEATURE_DISABLED');
}

function pagedDelegations(data: unknown) {
  const p = toPaged<Record<string, any>>(data);
  return { items: p.items.map(normalizeDelegation), total: p.total };
}

export interface DelegationListQuery {
  tab?: 'active' | 'review' | 'done' | 'all' | 'pending';
  status?: string;
  keyword?: string;
  page?: number;
  page_size?: number;
}

// ---------------- 企业侧 ----------------

export async function fetchDelegationTemplates(): Promise<Api.PartnerDelegation.Template[]> {
  return arr<Api.PartnerDelegation.Template>(await get(`${CUSTOMER}/templates`));
}

export async function fetchDelegablePartners(): Promise<Api.PartnerDelegation.PartnerOption[]> {
  return arr<Record<string, any>>(await get(`${CUSTOMER}/partners`)).map((p) => ({
    partner_subject_id: Number(p.partner_subject_id ?? p.id),
    name: String(p.name ?? ''),
    membership_id: num(p.membership_id),
    role_type_code: p.role_type_code ?? null,
    role_type_name: p.role_type_name ?? null,
    capabilities: arr<string>(p.capabilities),
  }));
}

export async function fetchCustomerDelegations(query: DelegationListQuery) {
  return pagedDelegations(await get(CUSTOMER, query));
}

export async function fetchCustomerDelegation(id: number): Promise<Dlg> {
  return normalizeDelegation(await get<Record<string, any>>(`${CUSTOMER}/${id}`));
}

export async function createDelegationDraft(input: Api.PartnerDelegation.DraftInput): Promise<Dlg> {
  return normalizeDelegation(await send<Record<string, any>>('post', CUSTOMER, input));
}

export async function updateDelegationDraft(id: number, input: Api.PartnerDelegation.DraftInput): Promise<Dlg> {
  return normalizeDelegation(await send<Record<string, any>>('put', `${CUSTOMER}/${id}`, input));
}

export type CustomerAction =
  | 'send'
  | 'cancel'
  | 'pause'
  | 'resume'
  | 'terminate'
  | 'extend'
  | 'go-live'
  | 'rollback'
  | 'accept'
  | 'retry-prepare';

export async function customerDelegationAction(id: number, action: CustomerAction, body?: Record<string, unknown>) {
  return send<Record<string, any> | null>('post', `${CUSTOMER}/${id}/${action}`, body);
}

export function updateDelegationAiPayer(id: number, aiPayer: Api.PartnerDelegation.AiPayer, capPoints: number | null) {
  return send('put', `${CUSTOMER}/${id}/ai-payer`, { ai_payer: aiPayer, ai_cap_points: capPoints });
}

export async function fetchDelegationTimeline(id: number, side: 'customer' | 'workbench' | 'admin' = 'customer') {
  return arr<Api.PartnerDelegation.TimelineItem>(await get(`${sideBase(side)}/${id}/timeline`));
}

export async function fetchDelegationStaff(id: number) {
  return arr<Api.PartnerDelegation.Staff>(await get(`${CUSTOMER}/${id}/staff`));
}

export async function fetchDelegationSessions(id: number) {
  return arr<Api.PartnerDelegation.Session>(await get(`${CUSTOMER}/${id}/sessions`));
}

export async function fetchDelegationAuditLogs(
  id: number,
  params: { user_id?: number; from?: string; to?: string; page?: number; page_size?: number },
  side: 'customer' | 'admin' = 'customer',
) {
  return toPaged<Api.PartnerDelegation.AuditLog>(await get(`${sideBase(side)}/${id}/audit-logs`, params));
}

/** 企业自己的操作日志导出（CSV，允许）。用带 token 的请求取 blob，不把 token 拼进 URL */
export async function downloadDelegationAuditCsv(id: number): Promise<Blob> {
  const res = await axios.get(`${getServiceBaseURL()}${CUSTOMER}/${id}/audit-logs/export`, {
    headers: headers(),
    responseType: 'blob',
  });
  return res.data as Blob;
}

/**
 * 数据变更账本：后端每页最多 200 条，这里逐页取全（上限 maxPages 页，防止超大委托把页面拖死）。
 * truncated=true 表示还有没取完的（页面提示「只显示前 N 条」，整单回滚不受影响——回滚由后端按账本全量做）。
 */
export async function fetchDelegationDataChanges(id: number, params?: { batch_id?: string }, maxPages = 10) {
  const items: Api.PartnerDelegation.DataChange[] = [];
  let total = 0;
  for (let page = 1; page <= maxPages; page += 1) {
    const p = toPaged<Api.PartnerDelegation.DataChange>(await get(`${CUSTOMER}/${id}/data-changes`, { ...params, page, page_size: 200 }));
    items.push(...p.items);
    total = p.total;
    if (!p.items.length || items.length >= total) break;
  }
  return Object.assign(items, { total, truncated: items.length < total });
}

export async function rollbackDelegationDataChanges(
  id: number,
  body: { ids?: number[]; batch_id?: string; all?: boolean },
): Promise<Api.PartnerDelegation.RollbackResult> {
  const r = (await send<Record<string, any>>('post', `${CUSTOMER}/${id}/data-changes/rollback`, body)) ?? {};
  return { ok: Number(r.ok ?? 0), skipped: arr(r.skipped), failed: arr(r.failed) };
}

export async function fetchDelegationSubmissions(id: number) {
  return arr<Record<string, any>>(await get(`${CUSTOMER}/${id}/submissions`)).map(normalizeSubmission);
}

/** 审核结论（数据维护委托在详情抽屉里直接审；搭建类走差异审核页）。comment = 总体意见，comments = 逐对象意见 */
export function reviewDelegationSubmission(
  id: number,
  submissionId: number,
  verdict: 'approve' | 'reject',
  body: { comment?: string; comments?: Record<string, string> },
) {
  return send<Record<string, any> | null>('post', `${CUSTOMER}/${id}/submissions/${submissionId}/${verdict}`, body);
}

export async function fetchPublishPrecheck(id: number): Promise<Api.PartnerDelegation.Precheck> {
  const r = (await get<Record<string, any>>(`${CUSTOMER}/${id}/publish/precheck`)) ?? {};
  return { ok: Boolean(r.ok), quota_issues: arr(r.quota_issues), conflicts: arr(r.conflicts), blocking_lint: arr(r.blocking_lint) };
}

export function publishDelegation(id: number, options: { hidden_fields_mode?: string; gray_release?: boolean }) {
  return send('post', `${CUSTOMER}/${id}/publish`, { options });
}

export async function previewEnterDelegation(id: number): Promise<Api.PartnerDelegation.EnterCode> {
  return send<Api.PartnerDelegation.EnterCode>('post', `${CUSTOMER}/${id}/preview/enter`);
}

// ---------------- 伙伴侧 ----------------

export async function fetchWorkbenchDelegations(query: DelegationListQuery) {
  return pagedDelegations(await get(WORKBENCH, query));
}

export async function fetchWorkbenchDelegation(id: number): Promise<Dlg> {
  // 详情里带 submissions（含驳回意见），normalizeDelegation 会保留
  return normalizeDelegation(await get<Record<string, any>>(`${WORKBENCH}/${id}`));
}

export async function fetchStaffCandidates(): Promise<Api.PartnerDelegation.StaffCandidate[]> {
  return arr<Record<string, any>>(await get(`${WORKBENCH}/staff-candidates`)).map((c) => ({
    user_id: Number(c.user_id),
    name: String(c.name ?? c.display_name ?? c.user_id),
    mobile_tail: c.mobile_tail ?? null,
    roles: arr<string>(c.roles),
    busy_count: num(c.busy_count) ?? undefined,
  }));
}

export async function fetchWorkbenchStaff(id: number) {
  return arr<Api.PartnerDelegation.Staff>(await get(`${WORKBENCH}/${id}/staff`));
}

export function acceptDelegation(
  id: number,
  body: { membership_id: number | null; staff: { user_id: number; role: Api.PartnerDelegation.StaffRole }[]; ai_payer_confirmed: boolean },
) {
  return send('post', `${WORKBENCH}/${id}/accept`, body);
}

export function declineDelegation(id: number, reason: string) {
  return send('post', `${WORKBENCH}/${id}/decline`, { reason });
}

export function saveDelegationStaff(id: number, staff: { user_id: number; role: Api.PartnerDelegation.StaffRole }[]) {
  return send('put', `${WORKBENCH}/${id}/staff`, { staff });
}

export async function enterDelegation(id: number, target: Api.PartnerDelegation.Target): Promise<Api.PartnerDelegation.EnterCode> {
  return send<Api.PartnerDelegation.EnterCode>('post', `${WORKBENCH}/${id}/enter`, { target });
}

export function saveDelegationProgress(id: number, milestones: Api.PartnerDelegation.Milestone[]) {
  return send('put', `${WORKBENCH}/${id}/progress`, { milestones });
}

export function submitDelegation(id: number, note: string) {
  return send('post', `${WORKBENCH}/${id}/submit`, { note });
}

export function withdrawDelegation(id: number) {
  return send('post', `${WORKBENCH}/${id}/withdraw`);
}

export function requestTerminateDelegation(id: number, reason: string) {
  return send('post', `${WORKBENCH}/${id}/request-terminate`, { reason });
}

// ---------------- 平台 ----------------

export async function fetchAdminDelegations(
  query: DelegationListQuery & { company_id?: number; partner_subject_id?: number; attention?: Api.PartnerDelegation.AttentionKind },
) {
  return pagedDelegations(await get(ADMIN, query));
}

export async function fetchAdminDelegation(id: number): Promise<Dlg> {
  return normalizeDelegation(await get<Record<string, any>>(`${ADMIN}/${id}`));
}

export function adminDelegationAction(id: number, action: 'pause' | 'resume' | 'terminate', reason: string) {
  return send('post', `${ADMIN}/${id}/${action}`, action === 'resume' ? {} : { reason });
}

/** W4：监管页顶部数字（各状态数量 + 需要关注的几类） */
export async function fetchAdminDelegationSummary(): Promise<Api.PartnerDelegation.AdminSummary> {
  const r = (await get<Record<string, any>>(`${ADMIN}/summary`)) ?? {};
  return {
    by_status: r.by_status ?? {},
    attention: { publishing_stuck: 0, sync_error: 0, terminate_deferred: 0, publish_abandoned: 0, pending_review: 0, ...(r.attention ?? {}) },
    open: Number(r.open ?? 0),
    publishing_stuck_minutes: Number(r.publishing_stuck_minutes ?? 120),
  };
}

/** W4（F §5 第 24 条）：卡在发布中的单子能不能终止 */
export async function fetchForceTerminateCheck(id: number): Promise<Api.PartnerDelegation.ForceTerminateCheck> {
  return get<Api.PartnerDelegation.ForceTerminateCheck>(`${ADMIN}/${id}/force-terminate`);
}

/** 发起「终止卡住的发布」（双人：需另一位平台管理员复核） */
export async function requestForceTerminate(id: number, reason: string) {
  return send<{ review: Api.PartnerDelegation.AdminReview; check: Api.PartnerDelegation.ForceTerminateCheck }>('post', `${ADMIN}/${id}/force-terminate`, { reason });
}

/** 复核双人审核单（Core 的 /admin/reviews，发起人本人复核会被拒 DUAL_REVIEW_REQUIRED） */
export async function decideAdminReview(reviewId: number, verdict: 'approve' | 'reject', note?: string) {
  return send<{ status?: string; result?: Record<string, any> | null; review: Api.PartnerDelegation.AdminReview }>(
    'post',
    `/api/v1/partner/admin/reviews/${reviewId}/${verdict}`,
    { note: note || undefined },
  );
}

export async function fetchAdminDesignLocks(): Promise<Api.PartnerDelegation.DesignLock[]> {
  return arr<Api.PartnerDelegation.DesignLock>(toPaged(await get(`${ADMIN}/design-locks`)).items);
}

export function forceUnlockDesignLock(lockId: number, reason: string) {
  return send('post', `${ADMIN}/design-locks/${lockId}/force-unlock`, { reason });
}

// ---------------- 委托身份进出 ----------------

/** 用伙伴本人的登录态（此时本标签页还不是委托模式）把一次性码换成委托 token */
export async function exchangeDelegateCode(code: string): Promise<Api.PartnerDelegation.ExchangeResult> {
  return send<Api.PartnerDelegation.ExchangeResult>('post', '/api/v1/auth/delegate/exchange', { code });
}

/** 退出委托：吊销当前委托 token（失败也没关系，token 最长 8 小时 / 空闲 30 分钟自然失效） */
export function exitDelegateSession() {
  return send('post', '/api/v1/auth/delegate/exit');
}

function sideBase(side: 'customer' | 'workbench' | 'admin'): string {
  if (side === 'workbench') return WORKBENCH;
  if (side === 'admin') return ADMIN;
  return CUSTOMER;
}
