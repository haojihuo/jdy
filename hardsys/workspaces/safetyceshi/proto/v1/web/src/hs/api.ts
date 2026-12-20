/**
 * API 客户端（ai-locked）。相对路径 `api/...`：页面在 /hs/{slug}/ 下，请求自然落在 /hs/{slug}/api/...，
 * 网关 auth_request 校会话 cookie、签身份头，沙箱里 base-kit 验签。
 *  - 统一错误：{code, message}；401 通知父页重新入场。
 *  - 写请求自动带 Idempotency-Key（可用 opts.idempotencyKey 指定；传 false 关闭）。
 */
import axios, { AxiosError, type AxiosRequestConfig } from 'axios';
import { ElMessage } from 'element-plus';
import { bridge } from './bridge';
import { isProto, protoDepts, protoMe, protoUsers } from './proto';

export interface HsError {
  code: string;
  message: string;
  status: number;
  detail?: Record<string, unknown>;
}

export interface Page<T> {
  items: T[];
  total: number;
  page: number;
  page_size: number;
}

export interface RequestOpts extends AxiosRequestConfig {
  /** 自动弹错误提示，默认 true */
  toast?: boolean;
  /** 幂等键：默认写操作自动生成；false 不带 */
  idempotencyKey?: string | false;
}

const base = (() => {
  // 以当前文档所在目录为根：/hs/safety/ → /hs/safety/
  const p = window.location.pathname;
  return p.endsWith('/') ? p : p.slice(0, p.lastIndexOf('/') + 1);
})();

export const http = axios.create({
  baseURL: base,
  timeout: 30_000,
  headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
  withCredentials: true,
});

export function newIdempotencyKey(): string {
  if (typeof crypto !== 'undefined' && 'randomUUID' in crypto) return crypto.randomUUID();
  return `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 12)}`;
}

function toHsError(e: unknown): HsError {
  const ax = e as AxiosError<{ code?: string; message?: string; [k: string]: unknown }>;
  if (ax?.isAxiosError) {
    const status = ax.response?.status ?? 0;
    const data = ax.response?.data;
    if (status === 0) return { code: 'HS_NETWORK', message: '网络不通或请求超时', status };
    return {
      code: data?.code ?? `HS_HTTP_${status}`,
      message: data?.message ?? `请求失败（${status}）`,
      status,
      detail: data as Record<string, unknown>,
    };
  }
  return { code: 'HS_UNKNOWN', message: (e as Error)?.message ?? '未知错误', status: 0 };
}

async function request<T>(cfg: RequestOpts): Promise<T> {
  const { toast = true, idempotencyKey, ...axiosCfg } = cfg;
  const method = (axiosCfg.method ?? 'get').toLowerCase();
  if (['post', 'put', 'patch', 'delete'].includes(method) && idempotencyKey !== false) {
    axiosCfg.headers = { ...(axiosCfg.headers ?? {}), 'Idempotency-Key': idempotencyKey ?? newIdempotencyKey() };
  }
  try {
    const res = await http.request<T>(axiosCfg);
    return res.data;
  } catch (e) {
    const err = toHsError(e);
    if (err.status === 401) {
      bridge.sessionExpired();
      if (!bridge.inIframe) ElMessage.error('登录已过期，请从津点云平台重新进入');
    } else if (toast) {
      ElMessage({ type: err.status === 409 ? 'warning' : 'error', message: err.message, grouping: true });
    }
    throw err;
  }
}

export const api = {
  get: <T>(url: string, params?: Record<string, unknown>, opts: RequestOpts = {}) =>
    request<T>({ ...opts, method: 'get', url, params }),
  post: <T>(url: string, data?: unknown, opts: RequestOpts = {}) => request<T>({ ...opts, method: 'post', url, data }),
  put: <T>(url: string, data?: unknown, opts: RequestOpts = {}) => request<T>({ ...opts, method: 'put', url, data }),
  delete: <T>(url: string, opts: RequestOpts = {}) => request<T>({ ...opts, method: 'delete', url }),
};

/** 当前身份 / 权限（/api/me 的返回） */
export interface Me {
  user: { user_id: number; company_id: number; name: string; level: 'super_admin' | 'admin' | 'employee'; dept_ids: number[]; primary_dept_id: number | null };
  permissions: Record<string, 'self' | 'dept' | 'all'>;
  system: { name: string; slug: string; base_path: string };
  menus: Array<{ key: string; title: string; path: string; icon?: string; permission?: string }>;
}

export interface PlatformUser {
  user_id: number;
  display_name: string;
  level: string;
  primary_dept_id: number | null;
  primary_department_name?: string;
  dept_ids: number[];
}

export interface DeptNode {
  id: number;
  name: string;
  children?: DeptNode[];
}

export const platform = {
  me: () => (isProto ? Promise.resolve(protoMe()) : api.get<Me>('api/me', undefined, { toast: false })),
  users: (q: { keyword?: string; dept_id?: number; ids?: number[]; limit?: number }) =>
    isProto
      ? Promise.resolve({ items: protoUsers(q) })
      : api.get<{ items: PlatformUser[] }>('api/platform/users', { ...q, ids: q.ids?.join(',') }),
  depts: () => (isProto ? Promise.resolve({ items: protoDepts() }) : api.get<{ items: DeptNode[] }>('api/platform/depts')),
};
