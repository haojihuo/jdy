import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { type ReviewApi, createReviewApi } from '@/components/admin-review';
import { getAuthorization } from '../request/shared';

/**
 * Y3 只读代查看接口（契约 product/24 Y3；网关 Jdy2SupportViewController，交接单 product/admin-handoff/Y3.md）。
 *   平台端 /api/v1/platform/customer-center/support/*   发起（2FA）/ 复核（2FA、另一位员工）/ 进入（2FA）/ 会话
 *   企业端 /api/v1/tenant/support-grants*                企业超管：授权（≤ 4 小时、只读）/ 撤销 / 访问记录
 * 2FA：请求头 X-Ops-Verify-Token（Y1-权限点.md §5）。有 Y1 的 service/api/ops.ts 时用它的 opsVerifyHeaders()（共用 5 分钟凭证缓存）；
 * 没有时（Y1 未合入）这里自己弹 6 位码输入框调 POST /api/v1/ops/2fa/verify。
 */

export const SUPPORT_PLATFORM_BASE = '/api/v1/platform/customer-center/support';
export const SUPPORT_TENANT_BASE = '/api/v1/tenant/support-grants';

export interface SupportGrant {
  id: number;
  grant_no: string;
  company_id: number;
  granted_by: number;
  granted_by_name: string | null;
  scope: string;
  minutes: number;
  ticket_no: string | null;
  note: string | null;
  status: string;
  effective_status: 'active' | 'expired' | 'revoked';
  created_at: string | null;
  expires_at: string | null;
  remaining_seconds: number;
  revoked_at: string | null;
  revoke_reason: string | null;
  sessions?: SupportTenantSession[];
  requests?: SupportTenantRequest[];
}

export interface SupportTenantSession {
  id: number;
  session_no: string;
  staff_display: string;
  issued_at: string | null;
  expires_at: string | null;
  ended_at: string | null;
  end_reason: string | null;
  end_reason_text: string | null;
  live: boolean;
}

export interface SupportTenantRequest {
  id: number;
  request_no: string;
  staff_display: string;
  reason: string;
  minutes: number;
  status: string;
  requested_at: string | null;
  reviewed_at: string | null;
}

export interface SupportOverview {
  active: SupportGrant | null;
  items: SupportGrant[];
  limits: { min_minutes: number; max_minutes: number };
}

export interface SupportAccessRow {
  at: string | null;
  staff: string;
  session_id: number | null;
  session_no: string | null;
  action: string | null;
  method: string | null;
  route: string | null;
  status: number | null;
  result: string | null;
  error_code: string | null;
}

export interface SupportPlatformSession {
  session_id: number;
  session_no: string;
  request_id: number;
  grant_id: number;
  company_id: number;
  company_name?: string | null;
  staff_user_id: number;
  staff_name: string | null;
  acting_user_id: number;
  issued_at: string | null;
  expires_at: string | null;
  remaining_seconds: number;
  ended_at: string | null;
  end_reason: string | null;
  live: boolean;
}

export interface SupportEnterCode {
  code: string;
  expires_in: number;
  session: SupportPlatformSession;
}

export class SupportApiError extends Error {
  code: string;
  status: number;
  constructor(message: string, code: string, status: number) {
    super(message);
    this.code = code;
    this.status = status;
  }
}

function headers(extra: Record<string, string> = {}): Record<string, string> {
  const h: Record<string, string> = { Accept: 'application/json', ...extra };
  const Authorization = getAuthorization();
  if (Authorization) h.Authorization = Authorization;
  return h;
}

async function call<T>(method: 'get' | 'post', url: string, body?: unknown, extra: Record<string, string> = {}): Promise<T> {
  try {
    const res = await axios.request({ method, url: `${getServiceBaseURL()}${url}`, data: method === 'post' ? (body ?? {}) : undefined, headers: headers(extra), timeout: 30_000 });
    const env = res.data as { code?: string; message?: string; data?: T };
    if (env && typeof env === 'object' && 'code' in env && env.code !== 'OK') throw new SupportApiError(env.message || '请求失败', String(env.code), res.status);
    return (env?.data ?? null) as T;
  } catch (e) {
    if (e instanceof SupportApiError) throw e;
    const r = (e as { response?: { status?: number; data?: { code?: string; message?: string } } }).response;
    throw new SupportApiError(r?.data?.message || '网络或服务异常', String(r?.data?.code || 'NETWORK'), Number(r?.status || 0));
  }
}

// ---------------------------------------------------------------- 2FA

const opsModules = import.meta.glob('./ops.ts');

let cached: { token: string; until: number } | null = null;

/** 拿 2FA 凭证头（优先 Y1 的 opsVerifyHeaders；没有就自己弹框）。用户取消 → reject */
export async function supportVerifyHeaders(force = false): Promise<Record<string, string>> {
  const loader = Object.values(opsModules)[0];
  if (loader) {
    const mod = (await loader()) as { opsVerifyHeaders?: (opts?: unknown) => Promise<Record<string, string>> };
    if (typeof mod.opsVerifyHeaders === 'function') return mod.opsVerifyHeaders();
  }
  if (!force && cached && cached.until > Date.now() + 10_000) return { 'X-Ops-Verify-Token': cached.token };
  const { ElMessageBox } = await import('element-plus');
  const { value } = await ElMessageBox.prompt('代查看是敏感操作，请输入身份验证器上的 6 位动态码（5 分钟内有效）', '二次验证', {
    confirmButtonText: '验证',
    cancelButtonText: '取消',
    inputPattern: /^\d{6}$/,
    inputErrorMessage: '请输入 6 位数字',
  });
  const r = await call<{ verify_token: string; ttl?: number }>('post', '/api/v1/ops/2fa/verify', { code: String(value) });
  cached = { token: r.verify_token, until: Date.now() + (Number(r.ttl) || 300) * 1000 };
  return { 'X-Ops-Verify-Token': r.verify_token };
}

export function isStepUpError(e: unknown): boolean {
  return e instanceof SupportApiError && (e.code === 'OPS_STEP_UP_REQUIRED' || e.status === 428);
}

/** 要 2FA 的调用：先拿凭证；428 时清缓存重试一次 */
async function withStepUp<T>(fn: (h: Record<string, string>) => Promise<T>): Promise<T> {
  try {
    return await fn(await supportVerifyHeaders());
  } catch (e) {
    if (!isStepUpError(e)) throw e;
    cached = null;
    return fn(await supportVerifyHeaders(true));
  }
}

// ---------------------------------------------------------------- 平台端

export function fetchCompanyGrants(companyId: number) {
  return call<{ items: SupportGrant[] }>('get', `${SUPPORT_PLATFORM_BASE}/grants?company_id=${encodeURIComponent(String(companyId))}`);
}

export function submitSupportRequest(body: { company_id: number; grant_id: number; reason: string; minutes: number }) {
  return withStepUp(h => call<{ id: number }>('post', `${SUPPORT_PLATFORM_BASE}/requests`, body, h));
}

export function enterSupportRequest(requestId: number) {
  return withStepUp(h => call<SupportEnterCode>('post', `${SUPPORT_PLATFORM_BASE}/requests/${requestId}/enter`, {}, h));
}

export function endSupportSessionById(sessionId: number) {
  return call<SupportPlatformSession>('post', `${SUPPORT_PLATFORM_BASE}/sessions/${sessionId}/end`, {});
}

export function fetchSupportSessions(scope: 'mine' | 'live' | 'all' = 'mine') {
  return call<{ items: SupportPlatformSession[] }>('get', `${SUPPORT_PLATFORM_BASE}/sessions?scope=${scope}`);
}

/** X4 双审组件用：复核（approve / reject）带 2FA 头（Y1 表 stepup always） */
export function supportReviewApi(): ReviewApi {
  return createReviewApi(SUPPORT_PLATFORM_BASE, {
    request: async (method, url, body) => {
      if (method === 'post' && /\/(approve|reject)$/.test(url)) {
        return withStepUp(h => call<unknown>('post', url, body, h));
      }
      return call<unknown>(method, url, body);
    },
  });
}

// ---------------------------------------------------------------- 企业端

export function fetchTenantOverview() {
  return call<SupportOverview>('get', SUPPORT_TENANT_BASE);
}

export function createTenantGrant(body: { minutes: number; ticket_no?: string; note?: string }) {
  return call<SupportGrant>('post', SUPPORT_TENANT_BASE, body);
}

export function revokeTenantGrant(id: number, reason?: string) {
  return call<{ grant: SupportGrant; ended_sessions: number[] }>('post', `${SUPPORT_TENANT_BASE}/${id}/revoke`, reason ? { reason } : {});
}

export function fetchTenantAccessLog(params: { page?: number; per_page?: number; session_id?: number | null } = {}) {
  const q = new URLSearchParams({ page: String(params.page ?? 1), per_page: String(params.per_page ?? 20) });
  if (params.session_id) q.set('session_id', String(params.session_id));
  return call<{ items: SupportAccessRow[]; page: number; per_page: number; total: number }>('get', `${SUPPORT_TENANT_BASE}/access-log?${q.toString()}`);
}
