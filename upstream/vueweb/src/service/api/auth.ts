import { authorizedHttp } from '../request/authorized-http';
import { getAuthorization } from '../request/shared';
import { getRefTicket } from '@/utils/jdy2-ref-ticket'; // jdy2-pr2: ref ticket import

/** 可登录公司项（POST /api/v1/auth/companies 响应内） */
export interface AuthCompanyItem {
  company_id: number;
  company_name: string | null;
}

/** POST /api/v1/auth/companies 成功响应 */
export interface AuthCompaniesResult {
  user_id: number;
  companies: AuthCompanyItem[];
  suspended_companies?: AuthCompanyItem[];
}

/** POST /api/v1/auth/login 成功响应 */
export interface AuthLoginResult {
  user_id: number;
  company_id: number;
  token: string;
  token_type: string;
  must_change_password?: boolean;
}

/** GET /api/v1/auth/me 成功响应 */
export interface AuthMeResult {
  user_id: number;
  company_id: number | null;
  username: string | null;
  display_name?: string | null;
  mobile: string | null;
  company_name: string | null;
  identity: string | null;
  is_owner: boolean | null;
  must_change_password?: boolean;
  wechat_bound?: boolean;
  wechat_bound_at?: string | null;
  avatar_file_id?: number | null;
}

/** POST /api/v1/auth/register 成功响应 */
export interface AuthRegisterResult {
  user_id: number;
  username: string;
  mobile: string;
}

/** POST /api/v1/auth/register 请求体 */
export interface AuthRegisterPayload {
  username: string;
  mobile: string;
  code: string;
  password: string;
}

/** 短信验证码业务场景 */
export type AuthSmsScene = 'register' | 'reset_password' | 'change_password';

/** POST /api/v1/auth/sms/send 请求体 */
export interface AuthSendSmsPayload {
  mobile: string;
  scene: AuthSmsScene;
}

/** POST /api/v1/auth/sms/send 成功响应 */
export interface AuthSendSmsResult {
  message: string;
  expires_in: number;
}

/** POST /api/v1/auth/reset-password 请求体 */
export interface AuthResetPasswordPayload {
  mobile: string;
  code: string;
  password: string;
}

/** POST /api/v1/auth/change-password 请求体（短信验证码） */
export interface AuthChangePasswordPayload {
  mobile: string;
  code: string;
  password: string;
}

/** POST /api/v1/auth/change-password 请求体（当前密码，代开户首次改密） */
export interface AuthChangePasswordByCurrentPayload {
  current_password: string;
  password: string;
}

/** POST /api/v1/auth/prelogin-session 成功响应 */
export interface AuthPreloginSessionResult {
  user_id: number;
  token: string;
  token_type: string;
}

/** POST /api/v1/auth/create-enterprise 请求体（需 Bearer） */
export interface AuthCreateEnterprisePayload {
  name: string;
  code: string;
  contact?: string;
  address?: string;
  identity_type?: string;
  plan_id?: number;
}

/** POST /api/v1/auth/create-enterprise 成功响应 */
export interface AuthCreateEnterpriseResult {
  user_id: number;
  company_id: number;
  company_name: string;
  company_code: string;
  token: string;
  token_type: string;
  provision_status: string | null;
  provision_message: string | null;
}

/**
 * 发送短信验证码（注册 / 找回密码 / 修改密码）
 * POST /api/v1/auth/sms/send
 */
export async function fetchAuthSendSms(payload: AuthSendSmsPayload): Promise<AuthSendSmsResult> {
  const res = await authorizedHttp.post<AuthSendSmsResult>('/api/v1/auth/sms/send', {
    mobile: payload.mobile.trim(),
    scene: payload.scene,
  });
  return res.data;
}

/**
 * 用户注册：用户名 + 手机号 + 验证码 + 密码
 * POST /api/v1/auth/register
 */
export async function fetchAuthRegister(payload: AuthRegisterPayload): Promise<AuthRegisterResult> {
  const res = await authorizedHttp.post<AuthRegisterResult>('/api/v1/auth/register', {
    username: payload.username.trim(),
    mobile: payload.mobile.trim(),
    code: payload.code.trim(),
    password: payload.password,
  });
  return res.data;
}

/**
 * 找回密码：手机号 + 验证码 + 新密码
 * POST /api/v1/auth/reset-password
 */
export async function fetchAuthResetPassword(payload: AuthResetPasswordPayload): Promise<void> {
  await authorizedHttp.post('/api/v1/auth/reset-password', {
    mobile: payload.mobile.trim(),
    code: payload.code.trim(),
    password: payload.password,
  });
}

/**
 * 修改密码（已登录）：手机号 + 验证码 + 新密码
 * POST /api/v1/auth/change-password
 */
export async function fetchAuthChangePassword(payload: AuthChangePasswordPayload): Promise<void> {
  await authorizedHttp.post('/api/v1/auth/change-password', {
    mobile: payload.mobile.trim(),
    code: payload.code.trim(),
    password: payload.password,
  });
}

/**
 * 修改密码（已登录，校验当前密码）：代开户默认密码首次改密
 * POST /api/v1/auth/change-password
 */
export async function fetchAuthChangePasswordByCurrent(
  payload: AuthChangePasswordByCurrentPayload,
): Promise<void> {
  await authorizedHttp.post('/api/v1/auth/change-password', {
    current_password: payload.current_password,
    password: payload.password,
  });
}

export const AUTH_CLIENT_PC = 'pc';

/**
 * 无公司用户建企前会话：签发 company_id=null 的 Bearer Token。
 * POST /api/v1/auth/prelogin-session
 *
 * @param account API 字段名为 username，推荐传手机号
 */
export async function fetchAuthPreloginSession(
  account: string,
  password: string,
): Promise<AuthPreloginSessionResult> {
  const res = await authorizedHttp.post<AuthPreloginSessionResult>(
    '/api/v1/auth/prelogin-session',
    {
      username: account.trim(),
      password,
      client: AUTH_CLIENT_PC,
    },
  );
  return res.data;
}

/**
 * 创建企业：company-service 主数据 + user_companies 绑定 + 租户建库（需 Bearer）
 * POST /api/v1/auth/create-enterprise
 */
export async function fetchAuthCreateEnterprise(
  payload: AuthCreateEnterprisePayload,
): Promise<AuthCreateEnterpriseResult> {
  const res = await authorizedHttp.post<AuthCreateEnterpriseResult>(
    '/api/v1/auth/create-enterprise',
    {
      name: payload.name.trim(),
      code: payload.code.trim(),
      contact: payload.contact?.trim() || undefined,
      address: payload.address?.trim() || undefined,
      identity_type: payload.identity_type?.trim() || undefined,
      plan_id: payload.plan_id,
      ref_ticket: getRefTicket() || undefined, // jdy2-pr2: create enterprise ref ticket
    },
  );
  return res.data;
}

/**
 * 根据企业名称生成唯一 code（前端兜底，后端仍校验唯一性）
 */
export function generateEnterpriseCode(name: string): string {
  const slug = name
    .trim()
    .replace(/[^\u4E00-\u9FA5a-zA-Z0-9]+/g, '_')
    .replace(/^_+|_+$/g, '')
    .slice(0, 32);
  const base = slug || 'corp';
  return `${base}_${Date.now().toString(36)}`.slice(0, 64);
}

/**
 * 校验账号密码，返回可登录公司列表
 * POST /api/v1/auth/companies
 *
 * @param account API 字段名为 username，须为手机号
 */
export async function fetchAuthCompanies(
  account: string,
  password: string,
): Promise<AuthCompaniesResult> {
  const res = await authorizedHttp.post<AuthCompaniesResult>('/api/v1/auth/companies', {
    username: account.trim(),
    password,
  });
  return res.data;
}

/**
 * 选定 company_id 登录，返回 Bearer Token
 * POST /api/v1/auth/login
 *
 * @param account API 字段名为 username，须为手机号
 */
export async function fetchAuthLogin(
  account: string,
  password: string,
  companyId: number,
): Promise<AuthLoginResult> {
  const res = await authorizedHttp.post<AuthLoginResult>('/api/v1/auth/login', {
    username: account.trim(),
    password,
    company_id: companyId,
    client: AUTH_CLIENT_PC,
  });
  return res.data;
}

/**
 * 当前登录信息（需 Bearer Token）
 * GET /api/v1/auth/me
 */
export async function fetchAuthMe(): Promise<AuthMeResult> {
  const res = await authorizedHttp.get<AuthMeResult>('/api/v1/auth/me');
  return res.data;
}

/** POST /api/v1/auth/wechat/bind */
export interface AuthWechatBindResult {
  user_id: number;
  wechat_bound: boolean;
  wechat_bound_at: string | null;
}

export type WechatBindChannel = 'oa' | 'open_platform';

/** GET /api/v1/auth/wechat/bind/status */
export interface AuthWechatBindStatusResult {
  wechat_bound: boolean;
  wechat_bound_at: string | null;
  open_platform: {
    app_id_configured: boolean;
    secret_configured: boolean;
    app_id: string | null;
  };
  redirect_path: string;
}

export async function fetchWechatBindStatus(): Promise<AuthWechatBindStatusResult> {
  const res = await authorizedHttp.get<AuthWechatBindStatusResult>(
    '/api/v1/auth/wechat/bind/status',
  );
  return res.data;
}

export async function bindWechatByOAuthCode(
  code: string,
  channel: WechatBindChannel = 'open_platform',
): Promise<AuthWechatBindResult> {
  const res = await authorizedHttp.post<AuthWechatBindResult>('/api/v1/auth/wechat/bind', {
    code,
    channel,
  });
  return res.data;
}

/** POST /api/v1/auth/wechat/unbind */
export async function unbindWechat(): Promise<AuthWechatBindResult> {
  const res = await authorizedHttp.post<AuthWechatBindResult>('/api/v1/auth/wechat/unbind');
  return res.data;
}

/** POST /api/v1/auth/wechat/member-bind-ticket 成功响应 */
export interface AuthWechatMemberBindTicketResult {
  bind_ticket: string;
  expires_in: number;
  channel: WechatBindChannel;
  target_user_id: number;
  target_display_name: string;
  target_mobile_masked: string;
  oauth_state: string;
  redirect_path: string;
}

/** POST /api/v1/auth/wechat/member-bind-confirm 成功响应 */
export interface AuthWechatMemberBindConfirmResult extends AuthWechatBindResult {
  bind_source: 'admin_delegate';
  operator_user_id: number;
}

/**
 * 管理员为成员创建微信代绑 ticket
 * POST /api/v1/auth/wechat/member-bind-ticket
 */
export async function createMemberWechatBindTicket(
  targetUserId: number,
  channel: WechatBindChannel = 'open_platform',
): Promise<AuthWechatMemberBindTicketResult> {
  const res = await authorizedHttp.post<AuthWechatMemberBindTicketResult>(
    '/api/v1/auth/wechat/member-bind-ticket',
    {
      target_user_id: targetUserId,
      channel,
    },
  );
  return res.data;
}

/**
 * 管理员确认成员微信代绑
 * POST /api/v1/auth/wechat/member-bind-confirm
 */
export async function confirmMemberWechatBind(
  bindTicket: string,
  code: string,
  channel: WechatBindChannel = 'open_platform',
): Promise<AuthWechatMemberBindConfirmResult> {
  const res = await authorizedHttp.post<AuthWechatMemberBindConfirmResult>(
    '/api/v1/auth/wechat/member-bind-confirm',
    {
      bind_ticket: bindTicket,
      code,
      channel,
    },
  );
  return res.data;
}

/** POST /api/v1/auth/wechat/companies */
export interface AuthWechatCompaniesResult extends AuthCompaniesResult {
  wechat_login_ticket: string;
  expires_in: number;
}

/**
 * 微信扫码登录第一步：code 换取公司列表与短期 ticket
 * POST /api/v1/auth/wechat/companies
 */
export async function fetchAuthWechatCompanies(
  code: string,
  channel: WechatBindChannel = 'open_platform',
): Promise<AuthWechatCompaniesResult> {
  const res = await authorizedHttp.post<AuthWechatCompaniesResult>(
    '/api/v1/auth/wechat/companies',
    {
      code,
      channel,
    },
  );
  return res.data;
}

/**
 * 微信扫码登录第二步：ticket + company_id 签发 Token
 * POST /api/v1/auth/wechat/login
 */
export async function fetchAuthWechatLogin(
  wechatLoginTicket: string,
  companyId: number,
): Promise<AuthLoginResult> {
  const res = await authorizedHttp.post<AuthLoginResult>('/api/v1/auth/wechat/login', {
    wechat_login_ticket: wechatLoginTicket,
    company_id: companyId,
    client: AUTH_CLIENT_PC,
  });
  return res.data;
}

/** POST /api/v1/auth/logout */
export async function fetchAuthLogout(): Promise<void> {
  if (!getAuthorization()) return;
  await authorizedHttp.post('/api/v1/auth/logout');
}

/** @deprecated 模板遗留，请使用 fetchAuthLogin */
export function fetchLogin(userName: string, password: string) {
  return fetchAuthLogin(userName, password, 1);
}

/** @deprecated 模板遗留 */
export function fetchGetUserInfo() {
  return Promise.resolve({ data: null, error: new Error('not implemented') });
}

/** @deprecated 模板遗留 */
export function fetchRefreshToken(_refreshToken: string) {
  return Promise.resolve({ data: null, error: new Error('not implemented') });
}

/** @deprecated 模板遗留 */
export function fetchCustomBackendError(code: string, msg: string) {
  return Promise.resolve({ data: null, error: new Error(`${code}: ${msg}`) });
}
