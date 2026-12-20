/**
 * 打印模块 HTTP：复用主仓带 Bearer 的 authorizedHttp，不再自建 axios。
 */
import type { AxiosInstance } from 'axios';
import { authorizedHttp } from '@/service/request/authorized-http';

export function getHttpClient(): AxiosInstance {
  return authorizedHttp;
}

/** 兼容旧调用；主仓实例无需重建 */
export function resetHttpClient(): void {
  // no-op
}

export function apiErrorMessage(e: unknown): string {
  if (!e || typeof e !== 'object') return '请求失败';
  const err = e as {
    response?: { status?: number; data?: { message?: string } | string; config?: { url?: string } };
    message?: string;
    code?: string;
  };
  const status = err.response?.status;
  const data = err.response?.data;
  let msg = '';
  if (typeof data === 'string' && data.trim()) msg = data.trim();
  else if (
    data &&
    typeof data === 'object' &&
    typeof data.message === 'string' &&
    data.message.trim()
  ) {
    msg = data.message.trim();
  } else if (typeof err.message === 'string' && err.message.trim()) {
    msg = err.message.trim();
  }
  if (status === 404) {
    return msg && !/^request failed$/i.test(msg) ? `资源不存在(404)：${msg}` : '资源不存在(404)';
  }
  if (status === 401) return msg || '未登录或登录已过期(401)';
  if (status) return msg ? `${msg}（HTTP ${status}）` : `请求失败（HTTP ${status}）`;
  return msg || '请求失败';
}
