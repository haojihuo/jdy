import axios from 'axios';
import { ElMessageBox } from 'element-plus';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';
import { isOpsStepUpError, withOpsVerify } from './ops';
import { type SiteDomain, toApiFailure } from './website-domain';

/**
 * 官网自有域名 D3：平台端「CDN 与域名」接口（契约 product/51 §3；定稿 接口.md v1.4 §2）。
 * 网关 /api/v1/website-admin/cdn/*，只有平台企业的超级管理员能用（普通管理员 403 CDN_SUPER_ADMIN_ONLY）。
 * 密钥只写：GET 只回「已填写」和 ID 末 4 位。网关要求二次验证（428）时弹框输 6 位码后重试一次。
 */
export interface CdnSettings {
  switch: boolean;
  enabled: boolean;
  driver: string;
  driver_options: { value: string; label: string }[];
  simulated: boolean;
  revision: number;
  api_host: string;
  credentials: {
    filled: boolean;
    source: string | null;
    access_key_id_tail: string | null;
    secret_filled: boolean;
    expires_on: string | null;
    days_left: number | null;
    env_override: boolean;
  };
  source_ip_hint: { ips: string[]; source: string; private: boolean; text: string };
  key_advice: string[];
  region: string;
  cluster_id: string;
  billing_method: string;
  billing_source_id: string;
  site_mode: 'shared' | 'per_company' | string;
  origin: { scheme: string; host: string; port: number };
  host_mode: string;
  require_icp_review: boolean;
  icp_review_locked: boolean;
  plan_limits: { default: number; plans: Record<string, number> };
  extra_blocked_domains: string[];
  /** 平台自己的主域名；后端还没更新时没有这几项 */
  platform_zone?: string;
  official_company?: { id: number; name: string } | null;
  reserved_domains?: string[];
  /** 平台正在用的，只给看，不能去掉 */
  reserved_fixed?: string[];
  security: { cc_enabled: boolean; waf_template_id: string };
  cache: { html_ttl: number; asset_ttl: number };
  traffic: { quota_gb: number; cycle_start: string | null };
  le_email: string;
  extra_egress_ips: string[];
  origin_auth: { mode: 'header_ip' | 'ip_only' | string; text: string; header_supported: boolean | null; warning: string | null };
  ready: boolean;
  missing: string[];
  updated_at: string | null;
}

export type CdnSettingsPatch = Partial<
  Pick<CdnSettings, 'enabled' | 'driver' | 'region' | 'cluster_id' | 'billing_method' | 'billing_source_id' | 'site_mode' | 'origin' | 'require_icp_review' | 'plan_limits' | 'extra_blocked_domains' | 'security' | 'cache' | 'traffic' | 'le_email' | 'extra_egress_ips' | 'official_company' | 'reserved_domains'>
> & { access_key_id?: string; access_key_secret?: string; key_expires_on?: string; clear_credentials?: boolean; confirm_driver_switch?: boolean };

export interface CdnTestResult {
  ok: boolean;
  simulated: boolean;
  checked_at: string | null;
  steps: { key: string; label?: string; ok: boolean; message?: string | null }[];
  clusters: { id: string; name: string }[];
  /** kind 是 CDN 原样返回的，只用来显示；保存用 billing_method */
  packages: { id: string; name: string; kind: string; billing_method?: 'package' | 'traffic_package'; cluster_ids: string[]; expires_at: string | null; status: string }[];
  pricing: { id: string; cluster_id: string; name: string }[];
  waf_templates: { id: string; name: string }[];
  error: { code: string; message: string } | null;
  /** 官网机的回源端口通不通，和密钥是两件事；ok=null 是没测 */
  origin?: { ok: boolean | null; code: string | null; message: string | null } | null;
}

export interface AdminDomain extends SiteDomain {
  company_id: number;
  site_id: number;
  site_slug: string | null;
  site_name: string | null;
  suspended_by: string | null;
  attempts: number;
  next_run_at: string | null;
  whitelist: { submitted_at: string | null; status: string | null } | null;
  traffic_30d_bytes: number | null;
}

export interface AdminDomainPage {
  items: AdminDomain[];
  total: number;
  page: number;
  per_page: number;
  counts: { pending_review: number; active: number; failed: number; suspended: number };
}

export interface CdnUsage {
  simulated: boolean;
  quota: { bytes: number; used_bytes: number; percent: number; level: 'ok' | 'warn' | 'critical' | string; cycle_start: string | null; source: string };
  purge: { used_this_cycle: number; limit: number };
  companies: { company_id: number; site_name: string | null; bytes: number; requests: number; domains: { domain: string; bytes: number; requests: number }[] }[];
  other: { bytes: number; requests: number };
  days: { day: string; bytes: number; requests: number }[];
  notes: string[];
  collected_at: string | null;
}

export interface CdnEvent {
  id: number;
  at: string;
  company_id: number | null;
  domain: string | null;
  action: string;
  from: string | null;
  to: string | null;
  actor: { type: string; user_id: number | null } | null;
  message: string | null;
  error_code: string | null;
}

export interface EgressIps {
  ips: string[];
  extra: string[];
  simulated: boolean;
  updated_at: string | null;
  stale: boolean;
  error: string | null;
}

const BASE = '/api/v1/website-admin/cdn';

async function call<T>(method: 'get' | 'post' | 'put' | 'delete', path: string, body?: unknown, params?: Record<string, unknown>): Promise<T> {
  const run = async (extra: Record<string, string> = {}): Promise<T> => {
    const headers: Record<string, string> = { 'Content-Type': 'application/json', Accept: 'application/json', ...extra };
    const Authorization = getAuthorization();
    if (Authorization) headers.Authorization = Authorization;
    const clean = params && Object.fromEntries(Object.entries(params).filter(([, v]) => v !== '' && v !== undefined && v !== null));
    const res = await axios.request<{ data: T }>({ method, url: `${getServiceBaseURL()}${BASE}${path}`, headers, params: clean, data: method === 'get' ? undefined : (body ?? {}), timeout: 90_000 });
    return res.data.data;
  };
  try {
    return await run();
  } catch (e) {
    if (method === 'get' || !isOpsStepUpError(e)) throw e;
    // 还没开启二次验证：不弹输码框，告诉去哪开
    if (toApiFailure(e).data.totp_enabled === false) return askEnableTotp();
    try {
      return await withOpsVerify(run);
    } catch (x) {
      if (/没有开启二次验证/.test((x as Error)?.message || '')) return askEnableTotp();
      throw x;
    }
  }
}

/** 新标签页打开，这一页填了一半的密钥不会丢 */
async function askEnableTotp(): Promise<never> {
  const go = await ElMessageBox.confirm('这一步要先确认是你本人，但你还没有开启二次验证。请到「平台管理 → 员工与角色 → 我的二次验证」，用手机验证器扫码开启，再回到这一页重新点一次。这里填的内容会留着。', '先开启二次验证', {
    type: 'warning',
    confirmButtonText: '去开启（新标签页）',
    cancelButtonText: '以后再说',
  }).catch(() => null);
  if (go) window.open(`${import.meta.env.BASE_URL}platform-manage/sys-staff`, '_blank', 'noopener');
  throw new Error('cancelled');
}

export const isCancelled = (e: unknown): boolean => (e as Error)?.message === 'cancelled';
export const isCdnForbidden = (e: unknown): boolean => toApiFailure(e).status === 403;

export function cdnErrorMessage(e: unknown, fallback = '没有成功，请稍后再试'): string {
  const f = toApiFailure(e);
  if (f.code === 'CDN_SETTINGS_INVALID' && Array.isArray(f.data.errors)) {
    const list = (f.data.errors as { message?: string }[]).map((x) => x.message).filter(Boolean);
    if (list.length) return list.join('；');
  }
  if (f.code === 'CDN_SETTINGS_CONFLICT') return '配置刚被别人改过，已为你重新读取，请核对后再改';
  if (f.message) return f.message;
  if (f.status === 403) return '只有平台超级管理员能操作';
  if (f.status === 429) return '操作太频繁，请过一分钟再试';
  if (f.status === 0) return (e as Error)?.message && !/network|timeout/i.test((e as Error).message) ? (e as Error).message : '网络不通或超时，请稍后重试';
  return fallback;
}

export const fetchCdnSettings = () => call<CdnSettings>('get', '/settings');
export const saveCdnSettings = (revision: number, patch: CdnSettingsPatch) => call<CdnSettings>('put', '/settings', { ...patch, revision });
export const testCdn = () => call<CdnTestResult>('post', '/test');
export const retryOriginAuth = () => call<CdnSettings>('post', '/origin-auth/retry');
export const rotateOriginKey = () => call<{ rotating: number }>('post', '/rotate-origin-key');
export const fetchEgressIps = () => call<EgressIps>('get', '/egress-ips');
export const fetchCdnUsage = (days = 30) => call<CdnUsage>('get', '/usage', undefined, { days });
export const fetchCdnEvents = (p: { page?: number; domain_id?: number; company_id?: number; type?: string }) => call<{ items: CdnEvent[]; total: number; page: number; per_page: number }>('get', '/events', undefined, p);
export const fetchAdminDomains = (p: { page?: number; per_page?: number; company_id?: number; status?: string; icp_review?: string; q?: string }) => call<AdminDomainPage>('get', '/domains', undefined, p);
export const reviewDomain = (id: number, approved: boolean, note: string) => call<AdminDomain>('post', `/domains/${id}/approve`, approved ? { note } : { approved: false, note });
export const suspendDomain = (id: number, reason: string) => call<AdminDomain>('post', `/domains/${id}/suspend`, { reason });
export const resumeDomain = (id: number) => call<AdminDomain>('post', `/domains/${id}/resume`);
export const recheckDomain = (id: number) => call<AdminDomain>('post', `/domains/${id}/recheck`);
export const unbindDomain = (id: number) => call<{ id: number; status: string }>('delete', `/domains/${id}`);
export const submitWhitelist = (id: number) => call<AdminDomain>('post', `/domains/${id}/whitelist`, { confirm: true });
