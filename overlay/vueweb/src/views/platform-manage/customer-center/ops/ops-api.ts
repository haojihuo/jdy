import axios from 'axios';
import { ElMessageBox } from 'element-plus';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '@/service/request/shared';
import { type ReviewApi, type ReviewChange, createReviewApi, normalizeChange } from '@/components/admin-review';
import { CUSTOMER_CENTER_BASE, unwrapEnvelope } from '@/service/api/customer-center';
import type { OpsActionKey, OpsContext } from './ops-model';

/**
 * 客户中心「运维」页签的接口（Y2；custops app/Ops，路径按 Y1-权限点.md §4.3 预登记，网关 ANY customer-center/* 转发）：
 *   GET  /api/v1/platform/customer-center/ops-requests/customers/{id}/context
 *   POST /api/v1/platform/customer-center/ops-requests/{action}                   发起 {company_id, params, reason, verify_token}
 *   GET  /api/v1/platform/customer-center/ops-requests/changes?subject_id=        X4 同形（AdminReviewPanel）
 *   POST /api/v1/platform/customer-center/ops-requests/changes/{id}/approve|reject|withdraw|retry
 *   POST /api/v1/ops/2fa/verify {code}                                            Y1：换 5 分钟 2FA 凭证
 *
 * 写请求只有一个出口 opsSend()，路径必须在 OPS_WRITE_PATHS 白名单里（customer-center.test.ts 守护）。
 * 全部 9 个动作都是 L3：发起和复核都带 2FA 凭证（头 X-Ops-Verify-Token 给网关 ops.perm，体 verify_token 给 custops 自己核验）。
 * Y1 的 `@/service/api/ops`（opsVerifyHeaders）上线后可把 opsVerifyToken() 换成它，形状一致。
 */

export const OPS_BASE = `${CUSTOMER_CENTER_BASE}/ops-requests`;

export const OPS_WRITE_PATHS = [
  /^\/api\/v1\/platform\/customer-center\/ops-requests\/(suspend|resume|freeze|unfreeze|extend|gift|change-edition|revoke-partner|reset-admin)$/,
  /^\/api\/v1\/platform\/customer-center\/ops-requests\/changes\/\d+\/(approve|reject|withdraw|retry)$/,
  /^\/api\/v1\/ops\/2fa\/verify$/,
] as const;

function headers(extra: Record<string, string> = {}): Record<string, string> {
  const h: Record<string, string> = { Accept: 'application/json', 'Content-Type': 'application/json', ...extra };
  const Authorization = getAuthorization();
  if (Authorization) h.Authorization = Authorization;
  return h;
}

async function opsSend<T>(path: string, body: object, extra: Record<string, string> = {}): Promise<T> {
  if (!OPS_WRITE_PATHS.some((re) => re.test(path))) throw new Error(`customer-center ops: 不允许的写操作 ${path}`);
  const { data } = await axios.request({ method: 'post', url: `${getServiceBaseURL()}${path}`, headers: headers(extra), data: body, timeout: 60 * 1000 });
  return unwrapEnvelope<T>(data);
}

export async function fetchOpsContext(companyId: number): Promise<OpsContext> {
  const { data } = await axios.get(`${getServiceBaseURL()}${OPS_BASE}/customers/${companyId}/context`, { headers: headers() });
  return unwrapEnvelope<OpsContext>(data);
}

// ---------------- 2FA 凭证（F4；Y1-权限点.md §5） ----------------

let cached: { token: string; until: number } | null = null;

/** 错误码（后端 {code}） */
export function opsErrorCode(e: unknown): string | null {
  const c = (e as { response?: { data?: { code?: unknown } }; code?: unknown })?.response?.data?.code ?? (e as { code?: unknown })?.code;
  return typeof c === 'string' ? c : null;
}

/** 428 / OPS_STEP_UP_REQUIRED：凭证没带、过期或不是本人的 */
export function isStepUpError(e: unknown): boolean {
  return (e as { response?: { status?: number } })?.response?.status === 428 || opsErrorCode(e) === 'OPS_STEP_UP_REQUIRED';
}

export function clearOpsVerifyToken(): void {
  cached = null;
}

/** 有未过期的凭证就复用；否则弹框输 6 位动态码换一个。用户取消 → reject(Error('cancel')) */
export async function opsVerifyToken(): Promise<string> {
  if (cached && cached.until > Date.now()) return cached.token;
  const { value } = await ElMessageBox.prompt('这是 L3 敏感操作，请输入二次验证（TOTP）6 位动态码。', '二次验证', {
    confirmButtonText: '验证',
    cancelButtonText: '取消',
    inputPattern: /^\d{6}$/,
    inputErrorMessage: '请输入 6 位数字',
    closeOnClickModal: false,
  });
  try {
    const r = await opsSend<{ verify_token: string; ttl?: number }>('/api/v1/ops/2fa/verify', { code: value });
    const ttl = Math.max(30, Number(r.ttl ?? 300) - 15);
    cached = { token: r.verify_token, until: Date.now() + ttl * 1000 };
    return r.verify_token;
  } catch (e) {
    const code = opsErrorCode(e);
    if (code === 'OPS_2FA_NOT_ENABLED') throw new Error('你还没有开启二次验证：请先到「系统设置 → 员工与角色 → 我的二次验证」开启，再发起 / 复核 L3 操作');
    if (code === 'OPS_2FA_LOCKED') throw new Error('动态码错误次数过多，已锁定 15 分钟');
    const status = (e as { response?: { status?: number } })?.response?.status;
    if (status === 404) throw new Error('二次验证服务还没上线（ops-service），暂时不能发起 / 复核 L3 运维动作');
    throw e;
  }
}

/** 带 2FA 凭证发一次；428 时清缓存、重新验证、再试一次 */
async function withStepUp<T>(path: string, body: Record<string, unknown>): Promise<T> {
  const once = async () => {
    const token = await opsVerifyToken();
    return opsSend<T>(path, { ...body, verify_token: token }, { 'X-Ops-Verify-Token': token });
  };
  try {
    return await once();
  } catch (e) {
    if (!isStepUpError(e)) throw e;
    clearOpsVerifyToken();
    return once();
  }
}

export function submitOpsRequest(action: OpsActionKey, companyId: number, params: Record<string, unknown>, reason: string): Promise<ReviewChange> {
  return withStepUp<unknown>(`${OPS_BASE}/${action}`, { company_id: companyId, params, reason }).then(normalizeChange);
}

export function retryOpsRequest(id: number): Promise<ReviewChange> {
  return withStepUp<unknown>(`${OPS_BASE}/changes/${id}/retry`, {}).then(normalizeChange);
}

/**
 * X4 双审组件用的 ReviewApi：列表照常；approve 带 2FA 凭证（L3），reject / withdraw 不需要。
 */
export function createOpsReviewApi(): ReviewApi {
  return createReviewApi(OPS_BASE, {
    request: async (method, url, body) => {
      if (method === 'get') {
        const { data } = await axios.get(`${getServiceBaseURL()}${url}`, { headers: headers() });
        return unwrapEnvelope<unknown>(data);
      }
      const b = (body ?? {}) as Record<string, unknown>;
      if (/\/changes\/\d+\/approve$/.test(url)) return withStepUp<unknown>(url, b);
      return opsSend<unknown>(url, b);
    },
  });
}
