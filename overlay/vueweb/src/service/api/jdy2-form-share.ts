/**
 * jdy2 overlay 新增文件（G5，缺口第 7 项）：表单分享链接。
 *  - 管理（要登录）：axios 带登录令牌（同 jdy2-form-history.ts 的写法），错误里取后端中文提示。
 *  - 匿名填写：用不带令牌、不带登录拦截器的 axios，失败时不会被跳回登录页。
 */
import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

export interface FormShareItem {
  id: number;
  token: string;
  system_id: number;
  column_id: number;
  form_title: string;
  created_by: number;
  expires_at: string | null;
  enabled: boolean;
  max_submissions: number | null;
  submit_count: number;
  /** active / disabled / expired / full */
  status: string;
  created_at: string | null;
}

function authHeaders(): Record<string, string> {
  const headers: Record<string, string> = { Accept: 'application/json', 'Content-Type': 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) headers.Authorization = Authorization;
  return headers;
}

/** 管理接口出错时取后端的中文提示 */
export function formShareErrorMessage(error: unknown, fallback: string): string {
  if (axios.isAxiosError(error)) {
    const data = error.response?.data as { message?: unknown } | undefined;
    if (typeof data?.message === 'string' && data.message.trim()) return data.message;
  }
  return fallback;
}

function adminUrl(path: string): string {
  return `${getServiceBaseURL()}/api/v1${path}`;
}

export async function fetchFormShares(systemId: number, columnId: number): Promise<FormShareItem[]> {
  const res = await axios.get<{ items: FormShareItem[] }>(adminUrl(`/system-apps/${systemId}/columns/${columnId}/form-shares`), {
    headers: authHeaders(),
  });
  return Array.isArray(res.data?.items) ? res.data.items : [];
}

export async function createFormShare(
  systemId: number,
  columnId: number,
  body: { expires_in_days?: number | null; max_submissions?: number | null },
): Promise<FormShareItem> {
  const res = await axios.post<FormShareItem>(adminUrl(`/system-apps/${systemId}/columns/${columnId}/form-shares`), body, {
    headers: authHeaders(),
  });
  return res.data;
}

export async function setFormShareEnabled(id: number, enabled: boolean): Promise<FormShareItem> {
  const res = await axios.patch<FormShareItem>(adminUrl(`/form-shares/${id}`), { enabled }, { headers: authHeaders() });
  return res.data;
}

export async function deleteFormShare(id: number): Promise<void> {
  await axios.delete(adminUrl(`/form-shares/${id}`), { headers: authHeaders() });
}

export function buildFormShareUrl(token: string): string {
  return `${location.origin}/share/form/${token}`;
}

export interface PublicFormShare {
  title: string;
  schema: { formSchema: Record<string, unknown>; fieldSchema: Array<Record<string, unknown>> };
  expires_at: string | null;
  remaining: number | null;
}

/** 匿名接口的错误：带后端给的提示和代码（SHARE_DISABLED / SHARE_EXPIRED / SHARE_RATE_LIMITED ...） */
export class PublicShareError extends Error {
  constructor(
    message: string,
    public code: string,
    public status: number,
  ) {
    super(message);
  }
}

function publicError(error: unknown, fallback: string): PublicShareError {
  if (axios.isAxiosError(error)) {
    const data = error.response?.data as { message?: unknown; code?: unknown } | undefined;
    const msg = typeof data?.message === 'string' && data.message.trim() ? data.message : fallback;
    return new PublicShareError(msg, typeof data?.code === 'string' ? data.code : '', error.response?.status ?? 0);
  }
  return new PublicShareError(fallback, '', 0);
}

function publicUrl(token: string, tail = ''): string {
  return `${getServiceBaseURL()}/api/v1/public/form-share/${encodeURIComponent(token)}${tail}`;
}

export async function fetchPublicFormShare(token: string): Promise<PublicFormShare> {
  try {
    const res = await axios.get<PublicFormShare>(publicUrl(token), { headers: { Accept: 'application/json' } });
    return res.data;
  } catch (error) {
    throw publicError(error, '链接打不开，请稍后重试');
  }
}

export async function submitPublicFormShare(
  token: string,
  body: { root_values: Record<string, unknown>; subform_values: Record<string, unknown> },
): Promise<void> {
  try {
    await axios.post(publicUrl(token, '/submit'), body, {
      headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
    });
  } catch (error) {
    throw publicError(error, '提交失败，请稍后重试');
  }
}
