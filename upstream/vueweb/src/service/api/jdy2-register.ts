/**
 * jdy2 overlay 新增文件（PR2 包，服务商推广）：注册与推广落地信息。
 *
 *   GET  /api/v1/auth/sms/options                    → 多了 sms_register、register_mode（closed | invite_only | open，网关为准）
 *   POST /api/v1/auth/sms/code {mobile, scene:'register', ref_ticket?}
 *   POST /api/v1/auth/sms/register {mobile, code, password, username?, ref_ticket?} → 201 {user_id, username, mobile}
 *   GET  /api/v1/partner-public/referral/landing?t=  → {code:'OK', data:{state, partner:{display_name,…}, register_open, …}}（partner-service 公开口，不经网关）
 *
 * 常见错误 code：REGISTER_CLOSED(403 即将开放) · REGISTER_INVITE_ONLY(403 仅限邀请) · REGISTER_INVITE_INVALID(403 邀请失效) ·
 *   REGISTER_INVITE_UNAVAILABLE(503) · SMS_FEATURE_DISABLED(403) · SMS_CHANNEL_UNAVAILABLE(503) · SMS_CODE_INVALID(422) ·
 *   AUTH_MOBILE_REGISTERED(422 已注册，去登录) · AUTH_USERNAME_TAKEN(422) · AUTH_USERNAME_INVALID(422 用户名不能是手机号)
 */
import { authorizedHttp } from '../request/authorized-http';
import { getRefTicket } from '@/utils/jdy2-ref-ticket';
import type { AuthRegisterResult } from './auth';

export type Jdy2RegisterMode = 'closed' | 'invite_only' | 'open';

export interface Jdy2RegisterOptions {
  sms_register: boolean;
  register_mode: Jdy2RegisterMode;
  channel_ready: boolean;
  resend_seconds: number;
}

export interface Jdy2ReferralLanding {
  state: string;
  register_open?: boolean;
  partner?: { display_name?: string; logo_url?: string | null; slogan?: string | null } | null;
}

function withTicket<T extends Record<string, unknown>>(body: T): T & { ref_ticket?: string } {
  const t = getRefTicket();
  return t ? { ...body, ref_ticket: t } : body;
}

/** 注册是否开放；取不到按关处理 */
export async function fetchJdy2RegisterOptions(): Promise<Jdy2RegisterOptions> {
  try {
    const res = await authorizedHttp.get<Partial<Jdy2RegisterOptions>>('/api/v1/auth/sms/options');
    const d = res.data || {};
    const mode = d.register_mode === 'invite_only' || d.register_mode === 'open' ? d.register_mode : 'closed';
    return {
      sms_register: Boolean(d.sms_register),
      register_mode: mode,
      channel_ready: Boolean(d.channel_ready),
      resend_seconds: Number(d.resend_seconds) > 0 ? Number(d.resend_seconds) : 60,
    };
  } catch {
    return { sms_register: false, register_mode: 'closed', channel_ready: false, resend_seconds: 60 };
  }
}

export async function fetchJdy2RegisterCode(mobile: string): Promise<{ message: string; resend_in?: number }> {
  const res = await authorizedHttp.post<{ message: string; resend_in?: number }>(
    '/api/v1/auth/sms/code',
    withTicket({ mobile: mobile.trim(), scene: 'register' }),
  );
  return res.data;
}

export async function fetchJdy2Register(payload: {
  username?: string;
  mobile: string;
  code: string;
  password: string;
}): Promise<AuthRegisterResult> {
  const username = payload.username?.trim();
  const res = await authorizedHttp.post<AuthRegisterResult>(
    '/api/v1/auth/sms/register',
    withTicket({
      ...(username ? { username } : {}),
      mobile: payload.mobile.trim(),
      code: payload.code.trim(),
      password: payload.password,
    }),
  );
  return res.data;
}

/** 落地页信息（拿「由 XX 邀请」的名字）；没有票据 / 取不到返回 null */
export async function fetchJdy2ReferralLanding(ticket: string | null): Promise<Jdy2ReferralLanding | null> {
  if (!ticket) return null;
  try {
    const r = await window.fetch(`/api/v1/partner-public/referral/landing?t=${encodeURIComponent(ticket)}`, {
      headers: { Accept: 'application/json' },
      credentials: 'same-origin',
    });
    if (!r.ok) return null;
    const body = (await r.json()) as { code?: string; data?: Jdy2ReferralLanding };
    return body && body.code === 'OK' && body.data ? body.data : null;
  } catch {
    return null;
  }
}
