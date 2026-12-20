import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';
import { PartnerApiError } from './partner-core';

/**
 * 服务商体系 V2 · N1 合作等级（契约 product/20 §1、V4、V6；后端 partner-service Core 模块 TierController / TierAdminController）。
 *
 *   GET  /api/v1/partner/tier-catalog                    四个等级的门槛、默认分成比例、权益（入驻页「免费申请」）
 *   GET  /api/v1/partner/tier                            当前伙伴的等级概要（伙伴中心概览）
 *   GET  /api/v1/partner/admin/tiers                     平台：等级配置 + 权益字典 + 待审的比例修改
 *   PUT  /api/v1/partner/admin/tiers/{code}              平台：改门槛 / 名称 / 权益（立即生效）；改分成比例走双人审核（202）
 *   GET  /api/v1/partner/admin/tiers/versions            平台：配置版本快照
 *   GET  /api/v1/partner/admin/tier-partners             平台：伙伴等级列表
 *   GET  /api/v1/partner/admin/tier-partners/{id}        平台：单个伙伴的等级概要与时间线
 *   POST /api/v1/partner/admin/tier-partners/{id}/assign 平台：手工指定等级（双人审核，原因必填）
 *   POST /api/v1/partner/admin/tier-partners/{id}/evaluate 平台：立即复核
 *   GET  /api/v1/partner/admin/tier-requests             平台：等级相关审核单（审批用 partner-core 的 approveAdminReview / rejectAdminReview）
 * 都回 {code:'OK', message, data}；错误转 PartnerApiError，页面用 handlePartnerError 出提示。
 */

const BASE = '/api/v1/partner';

export type TierCode = 'BASIC' | 'GROWTH' | 'CORE' | 'STRATEGIC' | string;

export interface Tier {
  code: TierCode;
  name: string;
  rank: number;
  plan_code: string;
  min_effective_clients: number;
  first_rate_bp: number;
  renew_rate_bp: number;
  app_rate_bp: number;
  description: string | null;
  version: number;
  updated_at?: string | null;
  entitlements?: Record<string, number | string>;
}

export interface EntitlementDef {
  key: string;
  name: string;
  type: string;
  unit: string | null;
  group: string;
  group_name: string;
  enum_options: Array<string | { value: string; label: string }> | null;
}

export interface TierCatalogData {
  tiers: Tier[];
  entitlement_defs: EntitlementDef[];
  window_months: number;
  downgrade_grace_days: number;
}

export interface TierHistory {
  action: string;
  from_code: string | null;
  to_code: string | null;
  effective_at: string | null;
  effective_clients: number;
  reason: string | null;
  requested_by: number | null;
  reviewed_by: number | null;
  created_at: string | null;
}

export interface TierSummary {
  subject_id?: number;
  is_partner: boolean;
  tier: Tier | null;
  effective_clients?: number;
  window_months?: number;
  floor_tier_code?: string | null;
  auto_tier_code?: string | null;
  next?: { code: string; name: string; min_effective_clients: number; gap: number } | null;
  pending_downgrade?: { to_code: string; to_name: string; notified_at: string | null; effective_at: string | null } | null;
  evaluated_at?: string | null;
  reviewed_at?: string | null;
  downgrade_grace_days?: number;
  tiers: Tier[];
  entitlement_defs?: EntitlementDef[];
  history?: TierHistory[];
}

export interface TierAdminRequest {
  id: number;
  action: 'TIER_ASSIGN' | 'TIER_CONFIG' | string;
  target_type: string;
  target_id: string;
  status: string;
  reason: string | null;
  requested_by: number;
  reviewed_by: number | null;
  payload: Record<string, any>;
  result: Record<string, any> | null;
  review_note: string | null;
  created_at: string | null;
  reviewed_at: string | null;
}

export interface TierAdminIndex extends TierCatalogData {
  pending: TierAdminRequest[];
  counts: Record<string, number>;
  commission_rules_route: string;
}

export interface TierVersion {
  tier_code: string;
  version: number;
  snapshot: Record<string, any>;
  effective_from: string;
  changed_by: number | null;
  admin_request_id: number | null;
  reason: string | null;
  created_at?: string | null;
}

export interface TierPartnerRow {
  subject_id: number;
  display_name: string;
  company_id: number | null;
  subject_type: string;
  subject_status: string;
  membership_id: number;
  status: string;
  activated_at: string | null;
  tier_code: string | null;
  tier_name: string | null;
  auto_tier_code: string | null;
  floor_tier_code: string | null;
  effective_clients: number;
  evaluated_at: string | null;
  pending_tier_code: string | null;
  pending_effective_at: string | null;
  pending_request_id: number | null;
}

export interface TierPartnerDetail extends TierSummary {
  subject: { id: number; display_name: string; company_id: number | null; status: string };
  requests: TierAdminRequest[];
}

export type TierChanges = Partial<Pick<Tier, 'name' | 'description' | 'min_effective_clients' | 'first_rate_bp' | 'renew_rate_bp' | 'app_rate_bp'>> & {
  entitlements?: Record<string, number | string>;
};

function headers(): Record<string, string> {
  const h: Record<string, string> = { Accept: 'application/json', 'Content-Type': 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) h.Authorization = Authorization;
  return h;
}

async function call<T>(method: 'get' | 'post' | 'put', path: string, payload?: object): Promise<T> {
  try {
    const url = `${getServiceBaseURL()}${BASE}${path}`;
    const res =
      method === 'get'
        ? await axios.get(url, { headers: headers(), params: payload })
        : await axios[method](url, payload ?? {}, { headers: headers() });
    const body = res.data as { code?: string; message?: string; data?: T };
    if (body && typeof body === 'object' && 'code' in body && body.code !== 'OK' && body.code !== 'ok') {
      throw new PartnerApiError(String(body.code), body.message || '', body.data, res.status);
    }
    return (body && typeof body === 'object' && 'code' in body ? body.data : body) as T;
  } catch (e) {
    if (e instanceof PartnerApiError) throw e;
    if (axios.isAxiosError(e) && e.response?.data && typeof e.response.data === 'object' && 'code' in e.response.data) {
      const d = e.response.data as { code: string; message?: string; data?: unknown };
      throw new PartnerApiError(String(d.code), d.message || '', d.data, e.response.status);
    }
    throw e;
  }
}

// ---------------------------------------------------------------- 展示工具
export const TIER_TAG: Record<string, 'info' | 'success' | 'warning' | 'danger' | 'primary'> = {
  BASIC: 'info',
  GROWTH: 'success',
  CORE: 'warning',
  STRATEGIC: 'danger',
};

export const TIER_ACTIONS: Record<string, string> = {
  INIT: '成为合作伙伴',
  PROMOTE: '晋级',
  DOWNGRADE_NOTICE: '降级通知',
  DOWNGRADE_CANCEL: '取消降级',
  DOWNGRADE: '降级',
  MANUAL_SET: '平台指定',
  MANUAL_CLEAR: '取消保底',
  EXIT: '退出',
};

/** 万分比 → 百分比文本：1500 → 15% */
export function rateText(bp: number | null | undefined): string {
  const v = Number(bp ?? 0) / 100;
  return `${Number.isInteger(v) ? v : v.toFixed(2)}%`;
}

export function entitlementText(def: EntitlementDef | undefined, v: number | string | undefined): string {
  if (v === undefined || v === null || v === '') return '—';
  if (def?.type === 'BOOL') return Number(v) ? '有' : '无';
  if (def?.type === 'ENUM') {
    const opt = (def.enum_options ?? []).find((o) => (typeof o === 'string' ? o : o.value) === v);
    if (opt && typeof opt !== 'string') return opt.label;
    return ({ NORMAL: '标准', DEDICATED: '专属' } as Record<string, string>)[String(v)] ?? String(v);
  }
  return `${v}${def?.unit ?? ''}`;
}

// ---------------------------------------------------------------- 伙伴端
export const fetchTierCatalog = () => call<TierCatalogData>('get', '/tier-catalog');
export const fetchMyTier = () => call<TierSummary>('get', '/tier');

// ---------------------------------------------------------------- 平台端
export const fetchAdminTiers = () => call<TierAdminIndex>('get', '/admin/tiers');
export const updateAdminTier = (code: string, changes: TierChanges, reason?: string) =>
  call<{ status: 'APPLIED' | 'PENDING_REVIEW'; tier?: Tier; admin_request_id?: number }>('put', `/admin/tiers/${encodeURIComponent(code)}`, {
    ...changes,
    reason: reason || undefined,
  });
export const fetchAdminTierVersions = (code?: string) => call<{ items: TierVersion[] }>('get', '/admin/tiers/versions', code ? { code } : {});
export const fetchTierPartners = (params: {
  keyword?: string;
  tier_code?: string;
  pending_only?: 0 | 1;
  manual_only?: 0 | 1;
  page?: number;
  per_page?: number;
}) => {
  const p: Record<string, unknown> = {};
  Object.entries(params).forEach(([k, v]) => {
    if (v !== '' && v !== undefined && v !== null && v !== 0) p[k] = v;
  });
  return call<{ total: number; page: number; per_page: number; items: TierPartnerRow[]; tiers: Tier[] }>('get', '/admin/tier-partners', p);
};
export const fetchTierPartner = (subjectId: number) => call<TierPartnerDetail>('get', `/admin/tier-partners/${subjectId}`);
export const assignTier = (subjectId: number, tierCode: string, reason: string) =>
  call<{ status: 'PENDING_REVIEW'; admin_request_id: number; review: TierAdminRequest }>('post', `/admin/tier-partners/${subjectId}/assign`, {
    tier_code: tierCode,
    reason,
  });
export const evaluateTier = (subjectId: number) =>
  call<{ result: Record<string, any>; summary: TierSummary }>('post', `/admin/tier-partners/${subjectId}/evaluate`);
export const fetchTierRequests = (status?: string) =>
  call<{ items: TierAdminRequest[]; review_post: Record<string, any> | null }>('get', '/admin/tier-requests', status ? { status } : {});
