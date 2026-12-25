import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/**
 * 官网自有域名 D3：企业端「官网 → 域名」接口（契约 product/51 §3；定稿 /srv/jdy-work/SITEDOM/接口.md v1 §1）。
 * 网关 /api/v1/website/domains*（S1 WebsiteBridge 整段转发）→ site-service。回包 {code, message, data}。
 */
export type DomainStatus = 'pending_txt' | 'verified' | 'cdn_creating' | 'pending_cname' | 'cert_issuing' | 'active' | 'failed' | 'suspended' | 'removing' | 'removed' | string;
export type DomainErrorAction = 'fix_dns' | 'retry' | 'wait_platform' | 'contact' | string;

export interface DomainRecord {
  type: string;
  purpose: 'verify' | 'access' | string;
  /** 完整名 */
  host: string;
  /** 去掉主域名后的「主机记录」，根域名是 @ */
  host_record: string;
  zone: string;
  /** CNAME 在 CDN 建好以前是 null */
  value: string | null;
  /** null = 还没查过 */
  ok: boolean | null;
  seen: string[];
  note: string | null;
}

export interface SiteDomain {
  id: number;
  domain: string;
  display: string;
  is_apex: boolean;
  apex_hint: string | null;
  /** 还没改解析、现在又指着别的服务器时的提醒 */
  old_site?: { points_to: string[]; message: string } | null;
  status: DomainStatus;
  status_text: string;
  step: number;
  simulated: boolean;
  records: DomainRecord[];
  cert: { status: 'none' | 'issuing' | 'issued' | 'expiring' | 'failed' | string; expires_at: string | null; days_left: number | null };
  icp: string;
  icp_review: 'pending' | 'approved' | 'rejected' | 'not_required' | string;
  icp_review_note: string | null;
  is_primary: boolean;
  can_set_primary: boolean;
  error: { code: string; message: string; retryable: boolean; action: DomainErrorAction; /** 技术原因，只有平台端有 */ detail?: string | null } | null;
  suspend_reason?: string | null;
  dns_warning: { days: number; unbind_after_days: number; message: string } | null;
  expires_at: string | null;
  checked_at: string | null;
  created_at: string | null;
  activated_at: string | null;
}

export interface DomainList {
  enabled: boolean;
  reason: 'switch_off' | 'platform_off' | 'not_configured' | 'feature_not_in_plan' | 'quota_zero' | string | null;
  reason_text: string | null;
  simulated: boolean;
  simulated_hint: string | null;
  quota: { used: number; max: number };
  icp_required: boolean;
  icp_review_required: boolean;
  platform_url: string | null;
  items: SiteDomain[];
}

export interface ApiFailure {
  status: number;
  code: string;
  message: string;
  data: Record<string, unknown>;
}

/** axios 错误 → {status, code, message, data}；平台端也用 */
export function toApiFailure(e: unknown): ApiFailure {
  const r = (e as { response?: { status?: number; data?: { code?: unknown; message?: unknown; data?: unknown } } })?.response;
  const d = r?.data?.data;
  return {
    status: r?.status ?? 0,
    code: String(r?.data?.code ?? ''),
    message: typeof r?.data?.message === 'string' ? r.data.message : '',
    data: d && typeof d === 'object' && !Array.isArray(d) ? (d as Record<string, unknown>) : {},
  };
}

export function domainErrorMessage(e: unknown, fallback = '没有成功，请稍后再试'): string {
  const f = toApiFailure(e);
  if (f.code === 'DOMAIN_CHECK_LIMIT') return `检测太频繁了，请过 ${Number(f.data.retry_after) || 60} 秒再点`;
  if (f.message) return f.message;
  if (f.status === 401) return '登录已过期，请重新登录';
  if (f.status === 403) return '没有权限管理官网域名';
  if (f.status === 429) return '操作太频繁，请稍后再试';
  if (f.status === 0) return '网络不通，请检查网络后重试';
  return fallback;
}

async function call<T>(method: 'get' | 'post' | 'delete', path: string, body?: unknown): Promise<T> {
  const headers: Record<string, string> = { 'Content-Type': 'application/json', Accept: 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) headers.Authorization = Authorization;
  const res = await axios.request<{ data: T }>({ method, url: `${getServiceBaseURL()}/api/v1/website/domains${path}`, headers, data: method === 'get' ? undefined : (body ?? {}), timeout: 40_000 });
  return res.data.data;
}

export const fetchDomains = () => call<DomainList>('get', '');
export const addDomain = (input: { domain: string; icp: string; icp_declared: boolean }) => call<SiteDomain>('post', '', input);
export const checkDomain = (id: number) => call<SiteDomain>('post', `/${id}/check`);
export const setPrimaryDomain = (id: number) => call<DomainList>('post', `/${id}/primary`);
export const removeDomain = (id: number) => call<{ id: number; status: string }>('delete', `/${id}`);
