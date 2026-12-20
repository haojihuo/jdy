/**
 * crontab 服务公共配置 + 专用请求
 *
 * crontab 是独立第三方服务，不走全局 src/service/request 的错误拦截（避免 500 页面跳转）。
 * 服务地址由环境变量 VITE_CRONTAB_API_BASE_URL 统一管理。
 * 路由规则：{baseURL}/Api.{action}
 *
 * 鉴权：复用津点云登录 Bearer（与二维码 / external-auth 同源），在本客户端统一注入，
 * 业务 Action 不要各自手写 Authorization。
 */

import axios from 'axios';
import type { AxiosRequestConfig, InternalAxiosRequestConfig } from 'axios';
import { getAuthorization } from '@/service/request/shared';
import { useAuthStore } from '@/store/modules/auth';
import { localStg } from '@/utils/storage';

/** 获取 crontab 服务 baseURL，必须在 .env 中配置 VITE_CRONTAB_API_BASE_URL */
export function getCrontabBaseURL(): string {
  const url = import.meta.env.VITE_CRONTAB_API_BASE_URL;
  if (!url || !url.trim()) {
    throw new Error('消息服务地址未配置，请联系管理员');
  }
  return url.trim().replace(/\/$/, '');
}

export const crontabAxios = axios.create({ timeout: 60000 });

/** 注入登录 Bearer；不附带 X-Company-Id / X-User-Id（远端 CORS 未放行这些头） */
function attachAuthHeaders(config: InternalAxiosRequestConfig): InternalAxiosRequestConfig {
  const headers = config.headers;
  if (!headers) return config;

  const authorization = getAuthorization();
  if (authorization && !headers.Authorization && !headers.authorization) {
    headers.Authorization = authorization;
  }

  return config;
}

crontabAxios.interceptors.request.use(attachAuthHeaders);

export interface CrontabResponse<T = unknown> {
  data: T | null;
  error: Error | null;
}

/** 企业端 company* 接口必填：当前登录企业 id（读写 company_{cid} 库） */
export function resolveCompanyCid(): string {
  const authStore = useAuthStore();
  const fromStore = authStore.userInfo.companyId;
  if (fromStore !== undefined && fromStore !== null && Number(fromStore) > 0) {
    return String(fromStore);
  }

  const fromStorage = localStg.get('companyId');
  if (fromStorage !== undefined && fromStorage !== null && String(fromStorage) !== '') {
    const parsed = Number(fromStorage);
    if (Number.isFinite(parsed) && parsed > 0) return String(parsed);
  }

  throw new Error('缺少企业 cid，请重新登录后重试');
}

function unwrapCrontabPayload<T>(raw: unknown): CrontabResponse<T> {
  if (raw && typeof raw === 'object' && !Array.isArray(raw)) {
    const obj = raw as Record<string, unknown>;
    if (obj.ok === false) {
      const message = String(obj.error || obj.message || obj.msg || '请求失败').trim();
      return { data: null, error: new Error(message || '请求失败') };
    }
    if (obj.ok === true && 'data' in obj) {
      return { data: obj.data as T, error: null };
    }
  }
  return { data: raw as T, error: null };
}

/** 供上传等直连 axios 的路径复用同一套包络解析 */
export { unwrapCrontabPayload };

/** 是否为网关/客户端超时（crontab 偶发 504，非业务逻辑错） */
export function isCrontabTimeoutError(error: unknown): boolean {
  let raw = '';
  if (error instanceof Error) raw = error.message;
  else if (typeof error === 'string') raw = error;
  const text = raw.trim().toLowerCase();
  if (!text) return false;
  return (
    text.includes('504') ||
    text.includes('超时') ||
    text.includes('timeout') ||
    text.includes('econnaborted') ||
    text.includes('network error')
  );
}

/** 列表/详情类错误：偏产品向，少堆技术原文 */
export function formatCrontabUserFacingError(error: unknown, fallback: string): string {
  let raw = '';
  if (error instanceof Error) raw = error.message;
  else if (typeof error === 'string') raw = error;
  const text = raw.trim();
  if (!text) return fallback;
  if (isCrontabTimeoutError(text)) {
    return '消息服务响应较慢，请稍后重试';
  }
  if (text.includes('401') || text.toLowerCase().includes('authorization')) {
    return '登录已失效，请重新登录后再试';
  }
  if (text.includes('cid') || text.includes('企业')) {
    return '请确认已登录企业账号后重试';
  }
  return fallback;
}

/**
 * 企业端 crontab 请求：自动注入请求体 `cid`，并解析 `{ ok, data, error }` 包络。
 */
export async function companyCrontabRequest<T = unknown>(
  config: AxiosRequestConfig,
): Promise<CrontabResponse<T>> {
  let cid: string;
  try {
    cid = resolveCompanyCid();
  } catch (err) {
    return { data: null, error: err instanceof Error ? err : new Error(String(err)) };
  }

  // 调用方已显式传 cid（如平台跨企业）时保留，勿用登录态企业覆盖
  const incoming =
    config.data && typeof config.data === 'object' && !Array.isArray(config.data)
      ? { ...(config.data as Record<string, unknown>) }
      : {};
  const explicitCid = String(incoming.cid ?? '').trim();
  const payload = {
    ...incoming,
    cid: explicitCid && explicitCid !== '0' ? explicitCid : cid,
  };

  const res = await crontabRequest<T>({
    ...config,
    method: config.method ?? 'post',
    data: payload,
    headers: {
      'Content-Type': 'application/json',
      ...config.headers,
    },
  });
  return res;
}

/** 企业列表等易超时读接口：注入 cid + 超时短重试 */
export async function companyCrontabRequestWithRetry<T = unknown>(
  config: AxiosRequestConfig,
  options?: { retries?: number; delayMs?: number },
): Promise<CrontabResponse<T>> {
  let cid: string;
  try {
    cid = resolveCompanyCid();
  } catch (err) {
    return { data: null, error: err instanceof Error ? err : new Error(String(err)) };
  }

  const incoming =
    config.data && typeof config.data === 'object' && !Array.isArray(config.data)
      ? { ...(config.data as Record<string, unknown>) }
      : {};
  const explicitCid = String(incoming.cid ?? '').trim();
  const payload = {
    ...incoming,
    cid: explicitCid && explicitCid !== '0' ? explicitCid : cid,
  };

  return crontabRequestWithRetry<T>(
    {
      ...config,
      method: config.method ?? 'post',
      data: payload,
      headers: {
        'Content-Type': 'application/json',
        ...config.headers,
      },
    },
    options,
  );
}

/**
 * 解析 crontab 写操作返回值（add/update/delete）。
 * 远端常见：1 / "1" 表示成功，或直接返回新建任务 id（数字或数字字符串）。
 */
// eslint-disable-next-line complexity -- 兼容多种 crontab 返回结构
export function isCrontabMutationSuccess(data: unknown): boolean {
  if (data === null || data === undefined || data === false || data === 0 || data === '0') {
    return false;
  }
  if (data === true || data === 1 || data === '1') return true;
  if (typeof data === 'number' && Number.isFinite(data) && data > 0) return true;

  if (typeof data === 'string') {
    const trimmed = data.trim();
    if (!trimmed || trimmed === '0') return false;
    return /^\d+$/.test(trimmed);
  }

  if (typeof data === 'object') {
    const obj = data as Record<string, unknown>;
    if (obj.ok === true || obj.success === true || obj.code === 0 || obj.code === '0') return true;
    const id = obj.id ?? obj.taskId ?? obj.task_id;
    if (id !== undefined && id !== null && String(id) !== '0' && String(id) !== '') {
      return true;
    }
    if (obj.data !== undefined) return isCrontabMutationSuccess(obj.data);
  }

  return false;
}

export function getCrontabMutationFailureMessage(data: unknown, fallback: string): string {
  if (typeof data === 'string') {
    const trimmed = data.trim();
    if (trimmed && trimmed !== '0' && !/^\d+$/.test(trimmed)) return trimmed;
  }
  if (data && typeof data === 'object') {
    const obj = data as Record<string, unknown>;
    const msg = String(obj.message || obj.msg || obj.error || '').trim();
    if (msg) return msg;
  }
  return fallback;
}

/**
 * 从 addmessage / addcompanymessage 返回值取出新建任务 id。
 * 远端常见：直接返回数字 id，或 `{ id }` / `{ data: id }`；纯布尔成功则无法取 id。
 */
// eslint-disable-next-line complexity -- 兼容多种 crontab 返回结构
export function extractCrontabCreatedId(data: unknown): string | null {
  if (data === null || data === undefined || data === false || data === true) return null;
  if (data === 0 || data === '0') return null;

  if (typeof data === 'number' && Number.isFinite(data) && data > 0) {
    return String(Math.trunc(data));
  }

  if (typeof data === 'string') {
    const trimmed = data.trim();
    if (!trimmed || trimmed === '0') return null;
    if (/^\d+$/.test(trimmed)) return trimmed;
    // 偶发返回带引号/空白的数字 id
    const quoted = trimmed.match(/^["']?(\d+)["']?$/);
    if (quoted?.[1] && quoted[1] !== '0') return quoted[1];
    // 兼容 UUID / 非纯数字字符串任务 id（排除常见成功文案）
    if (!/^(true|false|null|undefined|success|ok|成功)$/i.test(trimmed) && trimmed.length >= 8) {
      return trimmed.replace(/^["']|["']$/g, '');
    }
    return null;
  }

  if (typeof data === 'object') {
    const obj = data as Record<string, unknown>;
    const id =
      obj.id ??
      obj.taskId ??
      obj.task_id ??
      obj.messageId ??
      obj.message_id ??
      obj.insertId ??
      obj.insert_id;
    if (id !== undefined && id !== null) {
      const nested = extractCrontabCreatedId(id);
      if (nested) return nested;
    }
    if (obj.data !== undefined) return extractCrontabCreatedId(obj.data);
    if (obj.result !== undefined) return extractCrontabCreatedId(obj.result);
  }

  return null;
}

/**
 * crontab 服务专用请求，错误只返回不跳转。
 * 返回 { data, error } 结构，与全局 request 使用方式一致。
 */
export async function crontabRequest<T = unknown>(
  config: AxiosRequestConfig,
): Promise<CrontabResponse<T>> {
  try {
    const response = await crontabAxios(config);
    return unwrapCrontabPayload<T>(response.data);
  } catch (err) {
    if (axios.isAxiosError(err)) {
      const status = err.response?.status;
      if (status === 504 || err.code === 'ECONNABORTED') {
        return {
          data: null,
          error: new Error('消息服务响应超时，请稍后重试'),
        };
      }
      const body = err.response?.data;
      const message =
        (body && typeof body === 'object'
          ? (body as { error?: string; message?: string; msg?: string }).error ||
            (body as { message?: string }).message ||
            (body as { msg?: string }).msg
          : undefined) || err.message;
      return { data: null, error: new Error(String(message)) };
    }
    return { data: null, error: new Error(String(err)) };
  }
}

/**
 * 列表类读接口：超时/504 自动短重试（crontab 偶发慢，不等于业务失败）。
 */
export async function crontabRequestWithRetry<T = unknown>(
  config: AxiosRequestConfig,
  options?: { retries?: number; delayMs?: number },
): Promise<CrontabResponse<T>> {
  const retries = Math.max(0, options?.retries ?? 1);
  const delayMs = Math.max(200, options?.delayMs ?? 700);
  let last = await crontabRequest<T>(config);
  // 超时后串行退避再请求，不能 Promise.all
  /* eslint-disable no-await-in-loop -- 有意串行退避重试 */
  for (let attempt = 0; attempt < retries; attempt += 1) {
    if (!last.error || !isCrontabTimeoutError(last.error)) return last;
    await new Promise<void>((resolve) => {
      window.setTimeout(resolve, delayMs * (attempt + 1));
    });
    last = await crontabRequest<T>(config);
  }
  /* eslint-enable no-await-in-loop */
  return last;
}
