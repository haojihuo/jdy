/**
 * jdy2 overlay 新增文件（SL 包）：短信验证码登录 / 短信找回密码接口（网关 Jdy2SmsAuthController → users-service）。
 * 都是公开接口；错误体 {code, message, errors}，常见 code：
 *   SMS_FEATURE_DISABLED(403) 功能没开 · SMS_CHANNEL_UNAVAILABLE(503) 短信服务未开通 ·
 *   SMS_TOO_FREQUENT / SMS_DAILY_LIMIT / SMS_IP_LIMIT / SMS_VERIFY_TOO_MANY(429，带 retry_after) ·
 *   SMS_CODE_INVALID(422) · SMS_CODE_ATTEMPTS_EXCEEDED(429) · SMS_LOGIN_TICKET_INVALID(422)
 */
import { authorizedHttp } from '../request/authorized-http';
import type { AuthCompanyItem, AuthLoginResult } from './auth';

export type Jdy2SmsScene = 'login' | 'reset_password';

export interface Jdy2SmsOptions {
  sms_login: boolean;
  sms_reset_password: boolean;
  channel_ready: boolean;
  code_length: number;
  resend_seconds: number;
}

export interface Jdy2SmsCodeResult {
  message: string;
  expires_in: number;
  resend_in: number;
  code_length: number;
}

export interface Jdy2SmsCompaniesResult {
  user_id: number;
  companies: AuthCompanyItem[];
  suspended_companies?: AuthCompanyItem[];
  sms_login_ticket: string;
  ticket_expires_in: number;
}

const CLOSED_OPTIONS: Jdy2SmsOptions = {
  sms_login: false,
  sms_reset_password: false,
  channel_ready: false,
  code_length: 6,
  resend_seconds: 60,
};

let optionsPromise: Promise<Jdy2SmsOptions> | null = null;

/** GET /api/v1/auth/sms/options：两个开关由服务器配置（users-service JDY2_SMS_LOGIN / JDY2_SMS_RESET_PASSWORD）。取不到按全关处理 */
export function fetchJdy2SmsOptions(force = false): Promise<Jdy2SmsOptions> {
  if (!optionsPromise || force) {
    optionsPromise = authorizedHttp
      .get<Partial<Jdy2SmsOptions>>('/api/v1/auth/sms/options')
      .then((res) => ({ ...CLOSED_OPTIONS, ...(res.data || {}) }))
      .catch(() => {
        optionsPromise = null;
        return { ...CLOSED_OPTIONS };
      });
  }
  return optionsPromise;
}

/** POST /api/v1/auth/sms/code：无论号码是否注册，成功时都只回「如该手机号已注册，将收到短信验证码」 */
export async function fetchJdy2SmsCode(mobile: string, scene: Jdy2SmsScene): Promise<Jdy2SmsCodeResult> {
  const res = await authorizedHttp.post<Jdy2SmsCodeResult>('/api/v1/auth/sms/code', {
    mobile: mobile.trim(),
    scene,
  });
  return res.data;
}

/** POST /api/v1/auth/sms/companies：验证码换可登录企业 + 一次性票据 */
export async function fetchJdy2SmsCompanies(mobile: string, code: string): Promise<Jdy2SmsCompaniesResult> {
  const res = await authorizedHttp.post<Jdy2SmsCompaniesResult>('/api/v1/auth/sms/companies', {
    mobile: mobile.trim(),
    code: code.trim(),
  });
  return res.data;
}

/** POST /api/v1/auth/sms/login：票据 + 企业 → token（client 固定 pc） */
export async function fetchJdy2SmsLogin(ticket: string, companyId: number): Promise<AuthLoginResult> {
  const res = await authorizedHttp.post<AuthLoginResult>('/api/v1/auth/sms/login', {
    sms_login_ticket: ticket,
    company_id: companyId,
    client: 'pc',
  });
  return res.data;
}

/** POST /api/v1/auth/sms/reset-password：成功后该账号所有登录会话失效 */
export async function fetchJdy2SmsResetPassword(payload: {
  mobile: string;
  code: string;
  password: string;
}): Promise<void> {
  await authorizedHttp.post('/api/v1/auth/sms/reset-password', {
    mobile: payload.mobile.trim(),
    code: payload.code.trim(),
    password: payload.password,
  });
}

/** 从接口错误里取要显示的文字：短信通道未配置统一显示「短信服务未开通」 */
export function jdy2SmsErrorMessage(error: unknown, fallback = '请求失败'): string {
  const err = error as {
    response?: { data?: { code?: string; message?: string; errors?: Record<string, string[]> } };
    message?: string;
  };
  const data = err?.response?.data;
  if (data?.code === 'SMS_CHANNEL_UNAVAILABLE') return '短信服务未开通';
  if (data?.errors) {
    const first = Object.values(data.errors).flat()[0];
    if (first) return first;
  }
  if (data?.message) return data.message;
  return err?.message || fallback;
}

export function jdy2SmsErrorCode(error: unknown): string {
  return (error as { response?: { data?: { code?: string } } })?.response?.data?.code ?? '';
}
