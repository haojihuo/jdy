import type { Answers, Ending, ExamResult, FillPayload, Others, UploadedFile } from './types';
import { deviceId } from './storage';

/**
 * 两套入口：
 *   公开：/api/v1/survey-public/{code}            （网关不鉴权，透传到 survey-service）
 *   登录：/api/v1/survey/fill/{code}  + Bearer    （网关鉴权后带租户头）
 * 平台登录：/api/v1/auth/companies → /api/v1/auth/login
 */
const BASE = '';
const TOKEN_KEY = 'survey:token';

export class ApiError extends Error {
  status: number;
  code: string;
  errors: Record<string, string[]> | null;

  constructor(status: number, message: string, code = '', errors: Record<string, string[]> | null = null) {
    super(message);
    this.status = status;
    this.code = code;
    this.errors = errors;
  }
}

export function getToken(): string | null {
  return localStorage.getItem(TOKEN_KEY);
}
export function setToken(t: string | null) {
  if (t) localStorage.setItem(TOKEN_KEY, t);
  else localStorage.removeItem(TOKEN_KEY);
}

async function request<T>(method: string, url: string, body?: unknown, opts: { auth?: boolean; form?: FormData } = {}): Promise<T> {
  const headers: Record<string, string> = { Accept: 'application/json', 'X-Device-Id': deviceId() };
  if (opts.auth) {
    const t = getToken();
    if (t) headers.Authorization = `Bearer ${t}`;
  }
  let payload: BodyInit | undefined;
  if (opts.form) payload = opts.form;
  else if (body !== undefined) {
    headers['Content-Type'] = 'application/json';
    payload = JSON.stringify(body);
  }
  let res: Response;
  try {
    res = await fetch(BASE + url, { method, headers, body: payload });
  } catch {
    throw new ApiError(0, '网络连接失败，请检查网络后重试');
  }
  let data: any = null;
  const text = await res.text();
  try {
    data = text ? JSON.parse(text) : null;
  } catch {
    data = null;
  }
  if (!res.ok) {
    const msg = data?.message || data?.msg || (res.status === 429 ? '操作过于频繁，请稍后再试' : `请求失败（${res.status}）`);
    throw new ApiError(res.status, msg, data?.code ?? '', data?.errors ?? null);
  }
  // 网关包装的接口可能是 {code, data} 结构，这里统一取 data
  return (data && typeof data === 'object' && 'data' in data ? data.data : data) as T;
}

function fillBase(code: string, authed: boolean) {
  return authed ? `/api/v1/survey/fill/${encodeURIComponent(code)}` : `/api/v1/survey-public/${encodeURIComponent(code)}`;
}

export function fetchFill(code: string, authed: boolean) {
  return request<FillPayload>('GET', `${fillBase(code, authed)}?device_id=${deviceId()}`, undefined, { auth: authed });
}

/**
 * 领开考令牌（点「开始答题」时调）。考试的开考时间和用时以服务端为准，交卷时把 token 带回去；
 * 非考试问卷返回 token=null。同一个人重复领拿到的是第一次的开考时间，刷新页面不会把计时清零。
 */
export function startAttempt(code: string, authed: boolean) {
  return request<{ token: string | null; started_at: string | null; deadline: string | null; server_now: string }>(
    'POST',
    `${fillBase(code, authed)}/attempt`,
    { device_id: deviceId() },
    { auth: authed },
  );
}

export function submitFill(
  code: string,
  authed: boolean,
  payload: { answers: Answers; others: Others; duration_sec: number; started_at: string | null; timeout?: boolean; attempt_token?: string | null },
) {
  return request<{ id: number; submitted_at: string; ending: Ending; exam: ExamResult | null; timed_out: boolean }>(
    'POST',
    `${fillBase(code, authed)}/responses`,
    { ...payload, device_id: deviceId() },
    { auth: authed },
  );
}

export function uploadFile(code: string, authed: boolean, questionId: string, file: File) {
  const form = new FormData();
  form.append('question_id', questionId);
  form.append('file', file, file.name);
  return request<UploadedFile>('POST', `${fillBase(code, authed)}/files`, undefined, { auth: authed, form });
}

// ---------- 平台登录 ----------

export interface CompanyChoice {
  company_id: number;
  company_name: string;
}

export async function authCompanies(username: string, password: string) {
  return request<{ user_id: number; companies: CompanyChoice[]; suspended_companies?: CompanyChoice[] }>('POST', '/api/v1/auth/companies', {
    username,
    password,
  });
}

export async function authLogin(username: string, password: string, companyId: number) {
  const r = await request<{ token: string; user_id: number; company_id: number }>('POST', '/api/v1/auth/login', {
    username,
    password,
    company_id: companyId,
    client: 'pc',
  });
  setToken(r.token);
  return r;
}
