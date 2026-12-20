import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';
import { PartnerApiError } from './partner-core';

/**
 * 服务商推广（PR 包；契约 product/19，方案 product/18 §3/§4）。
 *
 *   /api/v1/partner/referral/partner/**   伙伴端：我的邀请码（查看 / 换码）、推广漏斗、推荐来的客户（手机号打码）
 *   /api/v1/partner/referral/company      企业端：我的推荐服务商、申请更换（进平台双人审核）
 *   /api/v1/partner/admin/referral/**     平台端：推荐归属查询、改绑 / 解绑双人审核、异常看板、漏斗
 *
 * 和 partner-coop.ts 一样用裸 axios：partner-service 返回 {code:'OK', message, data}。错误统一转 PartnerApiError。
 */

const PARTNER = '/api/v1/partner/referral/partner';
const COMPANY = '/api/v1/partner/referral/company';
const ADMIN = '/api/v1/partner/admin/referral';

export interface ReferralCode {
  subject_id: number;
  eligible: boolean;
  code: string | null;
  url: string | null;
  status: 'ACTIVE' | 'SUSPENDED' | 'RETIRED' | null;
  created_at: string | null;
  public_base_configured: boolean;
  enabled: boolean;
  partner_name: string;
  message: string | null;
}

export interface ReferralFunnel {
  from: string;
  to: string;
  s?: string | null;
  subject_id?: number;
  clicks: number;
  tickets: number;
  registered: number;
  companies: number;
  bound: number;
  effective: number;
}

export interface ReferralCustomer {
  company_id: number;
  company_name: string;
  bound_at: string;
  contact_name: string | null;
  contact_mobile: string | null;
  status: 'ACTIVE' | 'ORPHAN';
  effective: boolean;
  s: string | null;
}

export interface Paged<T> {
  items: T[];
  total: number;
  page: number;
  page_size: number;
}

export interface CompanyReferral {
  binding: { subject_id: number; partner_name: string; bound_at: string; cooperation_id: number | null } | null;
  pending_request: { id: number; created_at: string; source: string; reason: string | null } | null;
  last_request: { status: 'EXECUTED' | 'REJECTED'; note: string | null; at: string | null } | null;
  can_request: boolean;
}

export interface BindingRow {
  id: number;
  company_id: number;
  company_name: string;
  subject_id: number;
  partner_name: string;
  status: 'ACTIVE' | 'ORPHAN' | 'UNBOUND';
  source: 'notify' | 'reconcile' | 'platform';
  bound_at: string;
  s: string | null;
  effective: boolean;
  effective_at: string | null;
  effective_basis: string | null;
  cooperation_id: number | null;
  changed_reason: string | null;
  first_reviewer_id: number | null;
  second_reviewer_id: number | null;
}

export interface BindingChange {
  id: number;
  company_id: number;
  company_name?: string;
  binding_id: number | null;
  action: 'REBIND' | 'UNBIND' | 'COMPANY_REQUEST' | 'ORPHAN';
  from_subject_id: number | null;
  from_subject_name: string | null;
  to_subject_id: number | null;
  to_subject_name: string | null;
  reason: string;
  source: 'platform' | 'company' | 'system';
  status: 'PENDING' | 'EXECUTED' | 'REJECTED';
  requested_by: number;
  first_reviewer_id: number | null;
  first_reviewed_at: string | null;
  second_reviewer_id: number | null;
  second_reviewed_at: string | null;
  review_note: string | null;
  created_at: string;
  next_step: 'first_review' | 'second_review' | null;
  can_review?: boolean;
}

export interface BindingDetail {
  company_id: number;
  company_name: string;
  binding: BindingRow | null;
  creator: { id: number; name?: string; mobile?: string | null; created_at?: string } | null;
  ticket: { issued_at: string; attached_at: string | null; consumed_at: string | null; s: string | null; code: string | null } | null;
  changes: BindingChange[];
  rejections: { ticket_id: number; subject_id: number; subject_name: string; reason: string; at: string | null }[];
}

export interface Anomaly {
  kind: 'same_ip' | 'same_device' | 'mobile_prefix' | 'inactive_ratio';
  label: string;
  subject_id: number;
  subject_name: string;
  day: string | null;
  count: number;
  idle?: number;
  ratio?: number;
  key: string | null;
  company_ids: number[];
}

function headers(): Record<string, string> {
  const h: Record<string, string> = { Accept: 'application/json', 'Content-Type': 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) h.Authorization = Authorization;
  return h;
}

function unwrap<T>(body: unknown, status?: number): T {
  if (body && typeof body === 'object' && 'code' in body) {
    const env = body as { code: string; message?: string; data: T };
    if (env.code !== 'OK' && env.code !== 'ok') {
      throw new PartnerApiError(String(env.code), env.message || '', env.data, status);
    }
    return env.data;
  }
  return body as T;
}

function rethrow(e: unknown): never {
  if (axios.isAxiosError(e) && e.response?.data && typeof e.response.data === 'object' && 'code' in e.response.data) {
    const d = e.response.data as { code: string; message?: string; data?: unknown };
    throw new PartnerApiError(String(d.code), d.message || '', d.data, e.response.status);
  }
  throw e;
}

async function get<T>(path: string, params?: object): Promise<T> {
  try {
    const res = await axios.get(`${getServiceBaseURL()}${path}`, { headers: headers(), params });
    return unwrap<T>(res.data, res.status);
  } catch (e) {
    if (e instanceof PartnerApiError) throw e;
    return rethrow(e);
  }
}

async function post<T>(path: string, body?: unknown): Promise<T> {
  try {
    const res = await axios.post(`${getServiceBaseURL()}${path}`, body ?? {}, { headers: headers() });
    return unwrap<T>(res.data, res.status);
  } catch (e) {
    if (e instanceof PartnerApiError) throw e;
    return rethrow(e);
  }
}

// ---------------------------------------------------------------- 字典
export const BINDING_STATUS: Record<string, { label: string; type: 'success' | 'warning' | 'info' | 'danger' }> = {
  ACTIVE: { label: '归属中', type: 'success' },
  ORPHAN: { label: '服务商已退出', type: 'warning' },
  UNBOUND: { label: '已解除', type: 'info' },
};

export const BINDING_SOURCE: Record<string, string> = { notify: '注册时绑定', reconcile: '对账补绑', platform: '平台改绑' };

export const CHANGE_ACTION: Record<string, string> = { REBIND: '改绑', UNBIND: '解绑', COMPANY_REQUEST: '企业申请更换', ORPHAN: '服务商退出' };

export const CHANGE_STATUS: Record<string, { label: string; type: 'success' | 'warning' | 'info' | 'danger' }> = {
  PENDING: { label: '待审核', type: 'warning' },
  EXECUTED: { label: '已执行', type: 'success' },
  REJECTED: { label: '已驳回', type: 'info' },
};

export function fmtTime(v?: string | null): string {
  if (!v) return '—';
  return String(v).replace('T', ' ').slice(0, 16);
}

// ---------------------------------------------------------------- 伙伴端
export const fetchReferralCode = () => get<ReferralCode>(`${PARTNER}/code`);
export const rotateReferralCode = () => post<ReferralCode>(`${PARTNER}/code/rotate`);
export const fetchReferralFunnel = (params: { from?: string; to?: string; s?: string }) => get<ReferralFunnel>(`${PARTNER}/funnel`, params);
export const fetchReferralCustomers = (params: { page?: number; page_size?: number }) =>
  get<Paged<ReferralCustomer>>(`${PARTNER}/customers`, params);

// ---------------------------------------------------------------- 企业端
export const fetchCompanyReferral = () => get<CompanyReferral>(COMPANY);
export const requestReferralChange = (reason: string) => post<BindingChange>(`${COMPANY}/change-request`, { reason });

// ---------------------------------------------------------------- 平台端
export const fetchAdminBindings = (params: { company_id?: number | string; subject_id?: number | string; partner_keyword?: string; status?: string; page?: number; page_size?: number }) =>
  get<Paged<BindingRow>>(`${ADMIN}/bindings`, params);
export const fetchAdminBinding = (companyId: number) => get<BindingDetail>(`${ADMIN}/bindings/${companyId}`);
export const fetchAdminChanges = (params: { status?: string; company_id?: number | string; page?: number; page_size?: number }) =>
  get<Paged<BindingChange> & { me: number }>(`${ADMIN}/changes`, params);
export const createAdminChange = (body: { company_id: number; action: 'REBIND' | 'UNBIND'; to_subject_id?: number | null; reason: string }) =>
  post<BindingChange>(`${ADMIN}/changes`, body);
export const approveAdminChange = (id: number, body: { note?: string; action?: 'REBIND' | 'UNBIND'; to_subject_id?: number | null }) =>
  post<BindingChange & { stage?: string }>(`${ADMIN}/changes/${id}/approve`, body);
export const rejectAdminChange = (id: number, note?: string) => post<BindingChange>(`${ADMIN}/changes/${id}/reject`, { note });
export const fetchAdminAnomalies = (days = 7) => get<{ days: number; items: Anomaly[] }>(`${ADMIN}/anomalies`, { days });
export const fetchAdminFunnel = (params: { subject_id: number; from?: string; to?: string; s?: string }) => get<ReferralFunnel>(`${ADMIN}/funnel`, params);
export const searchReferralSubjects = (keyword: string) => get<{ subject_id: number; name: string }[]>(`${ADMIN}/subjects`, { keyword });

/** 平台同学看邀请码短链用（伙伴端组件也用）：拼出带渠道的短链 */
export function withChannel(url: string, s?: string): string {
  const ch = (s || '').trim().toLowerCase();
  if (!ch || !/^[a-z0-9]{1,16}$/.test(ch)) return url;
  return `${url}${url.includes('?') ? '&' : '?'}s=${ch}`;
}
