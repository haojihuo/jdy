import axios, { type AxiosRequestConfig } from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/**
 * FD8 修复 F2：账号与组织的两条新接口（网关 /api/v1/org/* 原样透传到 company-service）。
 *  - POST  /api/v1/org/members/{iamUserId}/reset-password  管理员把成员密码重置为初始密码（对方下次登录须改密；G3 2026-12-19）
 *  - PATCH /api/v1/org/me/display-name                     本人修改自己在当前企业里的姓名
 * 错误统一抛 Error（message 取后端中文 message），带 response 便于调用方按 code 区分。
 */

export interface ResetPasswordResult {
  /** 平台初始密码（和新员工开户一样，默认 123456）；对方下次登录必须先改密 */
  initial_password: string;
  must_change_password: boolean;
  display_name: string;
  tokens_revoked: number;
}

async function send<T>(config: AxiosRequestConfig): Promise<T> {
  const headers: Record<string, string> = { 'Content-Type': 'application/json', Accept: 'application/json' };
  const auth = getAuthorization();
  if (auth) headers.Authorization = auth;
  const res = await axios.request<T>({ ...config, headers, validateStatus: () => true });
  if (res.status >= 400) {
    const body = res.data as { message?: string; code?: string } | undefined;
    const error = new Error(body?.message || `请求失败（HTTP ${res.status}）`) as Error & { code?: string; status?: number };
    error.code = body?.code;
    error.status = res.status;
    throw error;
  }
  return res.data;
}

export function resetMemberPassword(iamUserId: number): Promise<ResetPasswordResult> {
  return send<ResetPasswordResult>({
    method: 'POST',
    url: `${getServiceBaseURL()}/api/v1/org/members/${encodeURIComponent(String(iamUserId))}/reset-password`,
    data: {},
  });
}

export function updateMyDisplayName(displayName: string): Promise<{ display_name: string }> {
  return send<{ display_name: string }>({
    method: 'PATCH',
    url: `${getServiceBaseURL()}/api/v1/org/me/display-name`,
    data: { display_name: displayName },
  });
}
