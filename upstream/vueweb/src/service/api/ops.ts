import axios from 'axios';
import { ElMessageBox } from 'element-plus';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/**
 * 平台后台 Y1：平台员工与权限（契约 product/24 F1–F5；发布稿 product/admin-handoff/Y1-权限点.md §5 / §7）。
 * 网关 /api/v1/ops/{me|2fa|staff|roles|permissions|sod|scopes}* → ops-service（OpsBridgeController）。
 *
 *   GET  /ops/me · /ops/me/menu-perms · /ops/me/permissions
 *   POST /ops/2fa/setup | enable {code} | verify {code} → {verify_token, ttl} | disable {code}
 *   GET  /ops/staff?status=&q= · GET /ops/staff/{id} · POST /ops/staff · PUT /ops/staff/{id}
 *   POST /ops/staff/{id}/disable|enable|leave {reason} · PUT /ops/staff/{id}/scopes · POST /ops/staff/{id}/2fa-reset（L3）
 *   POST /ops/staff/{id}/roles {role_ids, note, sod_override_reason}（L3：提交变更单，另一位员工复核）
 *   GET  /ops/roles · GET /ops/roles/{id} · POST /ops/roles · PUT /ops/roles/{id} · DELETE /ops/roles/{id}（L3：都是变更单）
 *   GET  /ops/roles/changes?status= · POST /ops/roles/changes/{id}/approve|reject|withdraw（X4 同形；approve / reject 要 2FA）
 *   GET  /ops/permissions · GET /ops/sod · POST /ops/sod/check · GET /ops/scopes
 *
 * L3 写请求要带 X-Ops-Verify-Token（opsVerifyHeaders 弹 6 位码换 5 分钟凭证，只存在内存）。网关 428 OPS_STEP_UP_REQUIRED → isOpsStepUpError。
 */

export const OPS_BASE = '/api/v1/ops';
export const OPS_VERIFY_HEADER = 'X-Ops-Verify-Token';
export const OPS_ROLE_REVIEW_BASE = `${OPS_BASE}/roles`;

export type StaffStatus = 'active' | 'disabled' | 'left';

export interface OpsRoleBrief {
  id: number;
  code: string;
  name: string;
}

export interface OpsScope {
  type: 'all' | 'companies' | 'partners';
  ids: number[];
  expires_at: string | null;
}

export interface OpsMe {
  is_staff: boolean;
  active: boolean;
  staff: { id: number; user_id: number; name: string; status: StaffStatus; inactive_reason: string | null; expires_at: string | null } | null;
  roles: OpsRoleBrief[];
  perms: string[];
  scopes: Record<string, OpsScope>;
  totp_enabled: boolean;
  is_super: boolean;
  /** FD8 F2：首位超管引导（老版本 ops-service 不返回） */
  bootstrap?: { single_super: boolean; pending_super_grants: number };
}

export interface OpsStaff {
  id: number;
  linked_user_id: number;
  name: string;
  status: StaffStatus;
  active: boolean;
  inactive_reason: string | null;
  expires_at: string | null;
  note: string | null;
  roles: OpsRoleBrief[];
  is_super: boolean;
  totp_enabled: boolean;
  enrolled_via: string;
  created_at: string | null;
  pending_change_id: number | null;
  /** R18：证件登记（只回提示，不回证件号）。老版本 ops-service 不返回，页面不显示证件 */
  identity?: { registered: boolean; hint: string | null; set_at: string | null; via: string | null };
}

export interface SodConflict {
  code: string;
  name: string;
  level: 'block' | 'warn';
  left: string[];
  right: string[];
}

export interface OpsStaffDetail extends OpsStaff {
  perms: string[];
  scopes: Record<string, OpsScope>;
  sod: SodConflict[];
}

export interface OpsRole {
  id: number;
  code: string;
  name: string;
  description: string | null;
  builtin: boolean;
  locked: boolean;
  version: number;
  perm_count?: number;
  staff_count?: number;
  pending_change_id: number | null;
}

export interface OpsRoleDetail extends OpsRole {
  permissions: string[];
  staff: { id: number; name: string; status: StaffStatus }[];
  sod: SodConflict[];
}

export interface OpsPermission {
  key: string;
  name: string;
  level: number;
  menu: string | null;
  group: string;
  action: string;
}

export interface OpsPermissionTree {
  groups: { key: string; title: string; items: OpsPermission[] }[];
  total: number;
  actions: Record<string, string>;
  levels: Record<string, string>;
}

export interface TotpSetup {
  secret: string;
  otpauth_uri: string;
  issuer: string;
  account: string;
}

function headers(extra: Record<string, string> = {}): Record<string, string> {
  const result: Record<string, string> = { 'Content-Type': 'application/json', ...extra };
  const Authorization = getAuthorization();
  if (Authorization) result.Authorization = Authorization;
  return result;
}

async function call<T>(method: 'get' | 'post' | 'put' | 'delete', path: string, body?: unknown, extra: Record<string, string> = {}): Promise<T> {
  const res = await axios.request<{ data: T }>({
    method,
    url: `${getServiceBaseURL()}${OPS_BASE}${path}`,
    data: method === 'get' ? undefined : (body ?? {}),
    headers: headers(extra),
    timeout: 30 * 1000,
  });
  return res.data.data;
}

// ------------------------------------------------------------------ 2FA 凭证
let cached: { token: string; exp: number } | null = null;

export function clearOpsVerify() {
  cached = null;
}

/** 网关 428 OPS_STEP_UP_REQUIRED，或 ops-service / 业务模块报凭证缺失或失效 */
export function isOpsStepUpError(e: unknown): boolean {
  const r = (e as { response?: { status?: number; data?: { code?: string } } })?.response;
  return r?.status === 428 || ['OPS_STEP_UP_REQUIRED', 'OPS_2FA_REQUIRED', 'OPS_VERIFY_TOKEN_INVALID'].includes(String(r?.data?.code ?? ''));
}

export function opsErrorMessage(e: unknown, fallback = '操作失败'): string {
  const r = (e as { response?: { status?: number; data?: { code?: string; message?: string } } })?.response;
  if (r?.status === 403 && r.data?.code === 'PLATFORM_ONLY') return '该功能仅平台管理员可用';
  if (r?.status === 503 || r?.status === 502) return r?.data?.message || '平台员工与权限服务暂时不可用';
  return r?.data?.message || (e as Error)?.message || fallback;
}

/** 换 2FA 凭证（code 不给就弹框输入）；用户取消 → reject(new Error('cancelled')) */
export async function opsVerifyHeaders(code?: string): Promise<Record<string, string>> {
  if (!code && cached && cached.exp - 20_000 > Date.now()) return { [OPS_VERIFY_HEADER]: cached.token };
  let value = code;
  if (!value) {
    const r = await ElMessageBox.prompt('这一步很重要，要确认是你本人。请输入手机上「身份验证器」显示的 6 位数字，5 分钟内不用重复输入。还没开启过的话，请先到「平台管理 → 员工与角色 → 我的二次验证」扫码开启。', '二次验证', {
      inputPattern: /^\d{6}$/,
      inputErrorMessage: '请输入 6 位数字',
      confirmButtonText: '验证',
      cancelButtonText: '取消',
    }).catch(() => null);
    if (!r) throw new Error('cancelled');
    value = r.value;
  }
  try {
    const d = await call<{ verify_token: string; ttl: number }>('post', '/2fa/verify', { code: value });
    if (!d?.verify_token) throw new Error('二次验证服务没有返回凭证');
    cached = { token: d.verify_token, exp: Date.now() + Math.min(300, Number(d.ttl || 300)) * 1000 };
    return { [OPS_VERIFY_HEADER]: d.verify_token };
  } catch (e) {
    cached = null;
    const r = (e as { response?: { data?: { code?: string } } })?.response;
    if (r?.data?.code === 'OPS_2FA_NOT_ENABLED') throw new Error('你还没有开启二次验证：请先到「平台管理 → 员工与角色 → 我的二次验证」扫码开启，再回来操作');
    throw new Error(opsErrorMessage(e, '二次验证失败'));
  }
}

/** 带凭证执行一次 L3 写请求；凭证过期（428）清缓存后重弹一次 */
export async function withOpsVerify<T>(fn: (h: Record<string, string>) => Promise<T>): Promise<T> {
  try {
    return await fn(await opsVerifyHeaders());
  } catch (e) {
    if (!isOpsStepUpError(e)) throw e;
    clearOpsVerify();
    return fn(await opsVerifyHeaders());
  }
}

// ------------------------------------------------------------------ 本人
export const fetchOpsMe = () => call<OpsMe>('get', '/me');
export const fetchOpsMenuPerms = () => call<{ all: boolean; menu_keys: string[]; governed: string[] }>('get', '/me/menu-perms');
export const setupTotp = () => call<TotpSetup>('post', '/2fa/setup');
export const enableTotp = (code: string) => call<{ totp_enabled: boolean }>('post', '/2fa/enable', { code });
export async function disableTotp(code: string) {
  clearOpsVerify();
  return call<{ totp_enabled: boolean }>('post', '/2fa/disable', { code });
}

// ------------------------------------------------------------------ 员工
/** R18：平台超管当面核对证件后登记（提交变更单，另一位登记过证件的超管复核；只存摘要） */
export const submitStaffIdentity = (
  id: number,
  body: { id_type: 'id_card' | 'passport' | 'hk_mo_tw' | 'other'; id_number: string; note?: string },
  verify: Record<string, string>,
) => call<unknown>('post', `/staff/${id}/identity`, body, verify);

export const fetchStaffList = (params: { status?: StaffStatus | ''; q?: string } = {}) => {
  const q = new URLSearchParams();
  if (params.status) q.set('status', params.status);
  if (params.q) q.set('q', params.q);
  const s = q.toString();
  /** review_strict：双审严格模式开着时，没登记证件的员工不能审核（老版本不返回 = 没开） */
  return call<{ items: OpsStaff[]; total: number; review_strict?: boolean }>('get', `/staff${s ? `?${s}` : ''}`);
};
export const fetchStaff = (id: number) => call<OpsStaffDetail>('get', `/staff/${id}`);
export const createStaff = (body: { linked_user_id: number; name: string; note?: string | null; expires_at?: string | null }) =>
  call<OpsStaff>('post', '/staff', body);
export const updateStaff = (id: number, body: { name?: string; note?: string | null; expires_at?: string | null }) =>
  call<OpsStaff>('put', `/staff/${id}`, body);
export const setStaffStatus = (id: number, action: 'disable' | 'enable' | 'leave', reason?: string) =>
  call<OpsStaff>('post', `/staff/${id}/${action}`, { reason: reason || undefined });
export const updateStaffScopes = (
  id: number,
  scopes: { module: string; type: string; ids?: number[]; expires_at?: string | null }[],
  reason?: string,
) => call<{ scopes: Record<string, OpsScope> }>('put', `/staff/${id}/scopes`, { scopes, reason });
export const resetStaffTotp = (id: number, verify: Record<string, string>) => call<{ totp_enabled: boolean }>('post', `/staff/${id}/2fa-reset`, {}, verify);
export const submitStaffRoles = (
  id: number,
  body: { role_ids: number[]; note?: string; sod_override_reason?: string },
  verify: Record<string, string>,
) => call<unknown>('post', `/staff/${id}/roles`, body, verify);

// ------------------------------------------------------------------ 角色（新建 / 修改 / 删除都是变更单）
export const fetchRoles = () => call<{ items: OpsRole[]; perm_total: number }>('get', '/roles');
export const fetchRole = (id: number) => call<OpsRoleDetail>('get', `/roles/${id}`);
export const submitRoleCreate = (
  body: { name: string; code?: string; description?: string; permissions: string[]; note?: string },
  verify: Record<string, string>,
) => call<unknown>('post', '/roles', body, verify);
export const submitRoleUpdate = (
  id: number,
  body: { name?: string; description?: string; permissions?: string[]; note?: string },
  verify: Record<string, string>,
) => call<unknown>('put', `/roles/${id}`, body, verify);
export const submitRoleDelete = (id: number, note: string, verify: Record<string, string>) => call<unknown>('delete', `/roles/${id}`, { note }, verify);

// ------------------------------------------------------------------ 字典
export const fetchPermissionTree = () => call<OpsPermissionTree>('get', '/permissions');
export const fetchSodRules = () => call<{ items: SodConflict[] }>('get', '/sod');
export const checkSod = (body: { role_ids?: number[]; permissions?: string[]; staff_id?: number }) =>
  call<{ conflicts: SodConflict[]; blocked: boolean }>('post', '/sod/check', body);

/** 双审组件（components/admin-review）的请求函数：approve / reject 带 2FA 凭证头（过期自动重弹一次） */
export function opsReviewRequest() {
  return async (method: 'get' | 'post', path: string, body?: unknown): Promise<unknown> => {
    const send = async (extra: Record<string, string>) => {
      const res = await axios.request<{ data?: unknown }>({
        method,
        url: `${getServiceBaseURL()}${path}`,
        data: method === 'post' ? (body ?? {}) : undefined,
        headers: headers(extra),
        timeout: 30 * 1000,
      });
      return res.data?.data;
    };
    if (method === 'post' && /\/(approve|reject)$/.test(path)) return withOpsVerify(send);
    return send({});
  };
}
