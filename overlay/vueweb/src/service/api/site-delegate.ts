import axios, { type InternalAxiosRequestConfig } from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/**
 * Q3 官网代建授权（契约 product/29 J5 / J7；交接单 product/site-handoff/Q3.md）。
 *
 *   企业端（客户企业超管 / 管理员）  /api/v1/website/delegate/*      授权、续期、撤销、访问记录、确认发布、待办
 *   服务商端（伙伴中心）              /api/v1/site-delegate/*          我的代建项目、指派员工、结束授权、撤回发布申请
 *   代建编辑                          /api/v1/website-delegate/{grant}/*   → 网关解析授权后转发 site-service /api/v1/website/*
 *
 * 代建编辑复用 S3 的编辑器（views/website/editor）：S3 的 service/api/website.ts 用全局 axios 拼 `${base}/api/v1/website/…`，
 * 进入代建时 enterDelegateEditing(grantNo) 在全局 axios 上挂一个请求拦截器，只把「/api/v1/website/」「/api/v1/website?」开头的地址
 * 改写到代建前缀（website-admin / website-delegate 不动）；离开时 leaveDelegateEditing() 卸掉。权限全在服务端判，这里只是换地址。
 */

export class SiteDelegateError extends Error {
  constructor(
    public code: string,
    message: string,
    public data: unknown = null,
    public status?: number
  ) {
    super(message || code);
  }
}

function headers(): Record<string, string> {
  const h: Record<string, string> = { Accept: 'application/json', 'Content-Type': 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) h.Authorization = Authorization;
  return h;
}

function unwrap<T>(body: unknown, status?: number): T {
  if (body && typeof body === 'object' && 'code' in body) {
    const env = body as { code: unknown; message?: string; data: T };
    if (env.code !== 'OK' && env.code !== 'ok') throw new SiteDelegateError(String(env.code), env.message || '', env.data, status);
    return env.data;
  }
  return body as T;
}

/** axios 4xx/5xx → SiteDelegateError（带后端 code / message / data） */
export function toDelegateError(e: unknown): SiteDelegateError {
  if (e instanceof SiteDelegateError) return e;
  const res = (e as { response?: { status?: number; data?: { code?: string; message?: string; data?: unknown } } })?.response;
  if (res) {
    const b = res.data || {};
    return new SiteDelegateError(String(b.code || `HTTP_${res.status}`), b.message || '请求失败', b.data ?? null, res.status);
  }
  return new SiteDelegateError('NETWORK', (e as Error)?.message || '网络错误');
}

async function call<T>(method: 'get' | 'post' | 'put' | 'patch', path: string, body?: unknown, params?: object): Promise<T> {
  try {
    const url = `${getServiceBaseURL()}${path}`;
    const res =
      method === 'get'
        ? await axios.get(url, { headers: headers(), params })
        : await axios[method](url, body ?? {}, { headers: headers() });
    return unwrap<T>(res.data, res.status);
  } catch (e) {
    throw toDelegateError(e);
  }
}

// ---------------------------------------------------------------------------------------------- 类型

export interface DelegateGrant {
  id: number;
  grant_no: string;
  /** FD7（Q3.md §5.3）：partner = 服务商代建；platform_staff = 授权平台员工代客调整（S5，只改草稿） */
  grantee_type?: 'partner' | 'platform_staff';
  company_id: number;
  /** 服务商端才有 */
  company_name?: string;
  partner_subject_id: number;
  partner_name: string;
  work_order_no: string;
  work_order_title: string;
  scope: string;
  status: 'active' | 'revoked';
  effective_status: 'active' | 'expired' | 'revoked';
  allow_direct_publish: boolean;
  note: string;
  starts_at: string | null;
  expires_at: string | null;
  renew_count: number;
  revoked_at: string | null;
  revoked_side: string | null;
  revoke_reason: string | null;
  last_used_at: string | null;
  remaining_seconds: number;
  created_at: string | null;
  /** 企业端：待确认的发布申请数 */
  pending_publish?: number;
  /** 服务商端 */
  assignee_user_ids?: number[];
  site?: { id: number; slug: string; status: string } | null;
  publish_requests?: PublishRequest[];
}

export interface GrantList {
  items: DelegateGrant[];
  enabled: boolean;
  max_days: number;
  default_days?: number;
  can_grant: boolean;
}

export interface Candidate {
  wo_no: string;
  title: string;
  status: string;
  partner_name?: string;
  owner_partner_id: number;
  /** 已有生效授权时的授权号 */
  active_grant_no: string | null;
}

export interface AccessLog {
  id: number;
  user_id: number;
  method: string;
  path: string;
  status: number;
  result: string | null;
  created_at: string;
}

export interface PublishRequest {
  request_no: string;
  grant_no?: string | null;
  status: 'pending' | 'approved' | 'rejected' | 'cancelled' | 'expired' | 'failed';
  site_revision?: number;
  note: string;
  reason: string | null;
  requested_by: number;
  partner_name?: string | null;
  grant_effective?: boolean;
  changed_since_request?: boolean;
  current_revision?: number | null;
  result_version: number | null;
  created_at: string;
  decided_at: string | null;
}

// ---------------------------------------------------------------------------------------------- 企业端

const T = '/api/v1/website/delegate';

export const fetchGrants = () => call<GrantList>('get', `${T}/grants`);
export const fetchCandidates = () => call<{ items: Candidate[] }>('get', `${T}/candidates`);
export const createGrant = (body: { work_order_no: string; days: number; allow_direct_publish?: boolean; note?: string }) =>
  call<{ grant: DelegateGrant }>('post', `${T}/grants`, body);
/** 授权平台员工协助调整官网（不要服务单；只改草稿、不发布；同时只有一张生效） */
export const createPlatformGrant = (body: { days: number; note?: string }) =>
  call<{ grant: DelegateGrant }>('post', `${T}/grants`, { grantee_type: 'platform_staff', ...body });
export const renewGrant = (no: string, days: number) => call<{ grant: DelegateGrant }>('post', `${T}/grants/${no}/renew`, { days });
export const updateGrant = (no: string, body: { allow_direct_publish?: boolean; note?: string }) =>
  call<{ grant: DelegateGrant }>('patch', `${T}/grants/${no}`, body);
export const revokeGrant = (no: string, reason = '') => call<{ grant: DelegateGrant }>('post', `${T}/grants/${no}/revoke`, { reason });
export const fetchGrantLogs = (no: string, page = 1, size = 20) =>
  call<{ items: AccessLog[]; total: number }>('get', `${T}/grants/${no}/logs`, undefined, { page, size });
export const fetchPublishRequests = (status = 'pending') =>
  call<{ items: PublishRequest[]; total?: number }>('get', `${T}/publish-requests`, undefined, { status });
export const approvePublish = (no: string, confirmChanged = false) =>
  call<{ request: PublishRequest }>('post', `${T}/publish-requests/${no}/approve`, { confirm_changed: confirmChanged });
export const rejectPublish = (no: string, reason: string) => call<{ request: PublishRequest }>('post', `${T}/publish-requests/${no}/reject`, { reason });
export const fetchDelegateTodo = () => call<{ pending_publish: number }>('get', `${T}/todo`);

// ---------------------------------------------------------------------------------------------- 服务商端

const P = '/api/v1/site-delegate';

export const fetchProjects = () => call<{ items: DelegateGrant[] }>('get', `${P}/projects`);
export const fetchProject = (no: string) => call<{ project: DelegateGrant }>('get', `${P}/projects/${no}`);
export const setAssignees = (no: string, userIds: number[]) => call<{ project: DelegateGrant }>('put', `${P}/projects/${no}/assignees`, { user_ids: userIds });
export const leaveProject = (no: string, reason = '') => call<{ project: DelegateGrant }>('post', `${P}/projects/${no}/leave`, { reason });
export const cancelPublishRequest = (no: string, requestNo: string) =>
  call<{ request: PublishRequest }>('post', `${P}/projects/${no}/publish-requests/${requestNo}/cancel`);

/** 代建下提交发布（POST /publish）：没有直接发布权时服务端回 403 SITE_DELEGATE_PUBLISH_PENDING + data.request */
export async function delegatePublish(no: string, note = ''): Promise<{ pending: boolean; request?: PublishRequest }> {
  try {
    await call('post', `/api/v1/website-delegate/${no}/publish`, { note });
    return { pending: false };
  } catch (e) {
    const err = toDelegateError(e);
    if (err.code === 'SITE_DELEGATE_PUBLISH_PENDING') {
      return { pending: true, request: (err.data as { request?: PublishRequest } | null)?.request };
    }
    throw err;
  }
}

// ---------------------------------------------------------------------------------------------- 代建编辑：地址改写

const GRANT_RE = /^SD[0-9A-Z]{8,30}$/;
let interceptorId: number | null = null;
let activeGrant: string | null = null;

/** 只认 `…/api/v1/website/…` 与 `…/api/v1/website?…`、`…/api/v1/website`（不碰 website-admin / website-delegate） */
export function rewriteWebsiteUrl(url: string, grantNo: string): string {
  return url.replace(/\/api\/v1\/website(?=\/|\?|$)/, `/api/v1/website-delegate/${grantNo}`);
}

export function enterDelegateEditing(grantNo: string): void {
  if (!GRANT_RE.test(grantNo)) throw new SiteDelegateError('SITE_DELEGATE_NOT_FOUND', '授权号不对');
  leaveDelegateEditing();
  activeGrant = grantNo;
  interceptorId = axios.interceptors.request.use((cfg: InternalAxiosRequestConfig) => {
    if (activeGrant && typeof cfg.url === 'string') cfg.url = rewriteWebsiteUrl(cfg.url, activeGrant);
    return cfg;
  });
}

export function leaveDelegateEditing(): void {
  if (interceptorId !== null) axios.interceptors.request.eject(interceptorId);
  interceptorId = null;
  activeGrant = null;
}

export function currentDelegateGrant(): string | null {
  return activeGrant;
}

// ---------------------------------------------------------------------------------------------- 文案

export const DELEGATE_ERROR_TEXT: Record<string, string> = {
  SITE_DELEGATE_DISABLED: '官网代建暂未开放',
  SITE_DELEGATE_INACTIVE: '代建授权已过期或已被企业撤销',
  SITE_DELEGATE_INVALID: '代建授权无效',
  SITE_DELEGATE_NOT_ASSIGNED: '这个代建项目没有分配给你，请找本企业管理员指派',
  SITE_DELEGATE_SCOPE: '代建只能编辑官网，这个操作不在授权范围内',
  SITE_DELEGATE_SOURCE_FORBIDDEN: '数据来源只能由企业自己在官网「内容」里选择，代建不能新接或更换',
  SITE_DELEGATE_PUBLISH_NEEDS_CONFIRM: '回滚 / 发布需要企业确认',
  SITE_DELEGATE_PARTNER_INVALID: '服务商状态异常，代建暂停',
  SITE_DELEGATE_PARTNER_UNAVAILABLE: '暂时无法核验服务商状态，请稍后再试',
  SITE_DELEGATE_MARKET_UNAVAILABLE: '暂时无法读取服务单，请稍后再试',
  SITE_DELEGATE_DRAFT_CHANGED: '服务商在申请之后又改过草稿',
  SITE_DELEGATE_EXISTS: '这个服务商已有生效中的授权',
  SITE_DELEGATE_TOO_MANY: '生效中的代建授权已达上限',
  SITE_DELEGATE_NO_ORDER: '只能授权给本企业购买过的官网建设服务单',
  SITE_DELEGATE_PARTNER_ADMIN_ONLY: '只有服务商企业的管理员能操作',
  SITE_DELEGATE_IN_DELEGATION: '委托会话中不能进入官网代建',
};

export function delegateErrorText(e: unknown): string {
  const err = toDelegateError(e);
  return DELEGATE_ERROR_TEXT[err.code] || err.message || err.code;
}

export const STATUS_TEXT: Record<string, string> = {
  active: '生效中',
  expired: '已过期',
  revoked: '已撤销',
  pending: '待确认',
  approved: '已发布',
  rejected: '已驳回',
  cancelled: '已撤回',
  failed: '发布失败',
};
