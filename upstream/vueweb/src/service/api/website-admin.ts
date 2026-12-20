import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/**
 * 企业官网 S5：平台后台「企业官网」+ 内容开通 + 内容安全（契约 product/28 §1 S5；交接单 product/site-handoff/S5.md）。
 *
 * 网关 /api/v1/website-admin/*（平台端，S1 WebsiteBridge 转发；守卫 need platform_admin，权限点见 Y1-权限点.md g-content）→ site-service
 *   GET  /overview                                      统计卡
 *   GET  /sites?q=&status=&page=&size=                  站点列表
 *   GET  /sites/{id}                                    站点详情（版本、近 7 天访问、留言、内容表单、内容安全、待审下线单）
 *   GET  /sites/{id}/preview?page=                      预览（text/html，iframe sandbox）
 *   POST /sites/{id}/status-changes {action, reason}    发起下线 / 恢复（L3：2FA，另一位员工复核）
 *   GET  /status-changes/changes · POST /status-changes/changes/{id}/approve|reject|withdraw   X4 同形双审
 *   GET  /sites/{id}/assist                             代客调整：客户授权（Y3 平台协助授权）与记录
 *   GET  /sites/{id}/assist/config                      代客调整：读草稿配置
 *   PUT  /sites/{id}/assist/config {config, reason, base_hash}   代客调整：保存草稿（L3：2FA + 客户有效授权）
 *   GET  /library/themes · /library/sections · /library/sections/{type} · /library/preview（html） · /library/industries · /library/industries/{code}
 *   GET  /safety/reviews?status= · /safety/reviews/{id} · POST /safety/reviews/{id}/approve|reject（L2）
 *   GET|POST /safety/words · PUT|DELETE /safety/words/{id} · GET|POST /safety/domains · DELETE /safety/domains/{id} · POST /safety/check
 *
 * 网关 /api/v1/website/*（企业端，官网管理员）→ site-service（S3 页面可直接调用下面「企业端」几个函数）
 *   GET  /content/forms · POST /content/provision · PUT /content/forms/{kind} {system_id, column_id} · GET /content/candidates
 *   GET  /safety/status                                 最近一次发布审核（含驳回原因）
 *
 * 响应一律 { data }；错误 { code, message }。L3 写请求带 X-Ops-Verify-Token（service/api/ops.ts 的 opsVerifyHeaders）。
 */

export const WEBSITE_ADMIN_BASE = '/api/v1/website-admin';
export const WEBSITE_STATUS_REVIEW_BASE = `${WEBSITE_ADMIN_BASE}/status-changes`;
export const WEBSITE_TENANT_BASE = '/api/v1/website';

export type SiteStatus = 'draft' | 'online' | 'pending_review' | 'rejected' | 'offline' | 'suspended' | string;

export interface SiteRow {
  id: number;
  company_id: number;
  company_name: string | null;
  slug: string;
  url: string | null;
  theme: string | null;
  theme_name: string | null;
  status: SiteStatus;
  status_label: string;
  offline_reason: string | null;
  built_by: string | null;
  theme_source: string | null;
  published_at: string | null;
  updated_at: string | null;
  flags: { safety_pending: boolean; safety_rejected: boolean; pending_change: boolean; admin_offline: boolean };
}

export interface SiteOverview {
  total: number;
  online: number;
  pending_review: number;
  offline: number;
  draft: number;
  pending_changes: number;
  cert_expiring: number | null;
}

export interface SiteVersionBrief {
  id: number;
  version: string | number | null;
  status: string | null;
  published_at: string | null;
  published_by: number | null;
}

export interface ContentKind {
  kind: ContentKindKey;
  title: string;
  /** 建议放在哪个区块（news_list / case_wall / disclosure / certificates / lead_form） */
  section?: string;
  bound: ContentBinding | null;
}

export type ContentKindKey = 'news' | 'cases' | 'disclosure' | 'certs' | 'leads';

export interface ContentBinding {
  system_id: number;
  column_id: number;
  definition_id: number | null;
  source: 'provisioned' | 'selected';
  name: string | null;
  /** 建议的字段映射（区块 source.map / lead_form.map 的值），选已有表单时为空 */
  field_map?: Record<string, string>;
  filter?: Array<{ field: string; op: string; value: string }>;
  sort?: { field: string; order: string } | null;
  updated_at: string | null;
}

export interface ContentState {
  kinds: ContentKind[];
  provision: { status: 'none' | 'running' | 'done' | 'partial' | 'failed'; app_id: number | null; error: string | null; updated_at: string | null };
}

export interface SafetyHit {
  kind: 'word' | 'link';
  level: 'block' | 'review';
  value: string;
  where: string;
  excerpt: string;
}

export interface SafetyReview {
  id: number;
  site_id: number;
  company_id: number;
  company_name: string | null;
  version_id: number | null;
  status: 'pending' | 'approved' | 'rejected' | 'cancelled';
  verdict?: 'review' | 'block';
  hits: SafetyHit[];
  hit_count: number;
  submitted_by: number | null;
  submitted_at: string | null;
  reviewed_by: number | null;
  reviewed_by_name: string | null;
  reviewed_at: string | null;
  reason: string | null;
  note: string | null;
  publish_result: string | null;
}

export interface SiteDetail {
  site: SiteRow;
  versions: SiteVersionBrief[];
  visits_7d: Array<{ date: string; pv: number }>;
  leads_7d: number | null;
  content: ContentState;
  safety: SafetyReview | null;
  pending_change: unknown | null;
}

export interface SupportGrant {
  id: number;
  grant_no: string;
  scope: string;
  effective_status: 'active' | 'expired' | 'revoked' | string;
  expires_at: string | null;
  remaining_seconds: number;
  granted_by_name: string | null;
  ticket_no: string | null;
}

export interface AssistInfo {
  require_grant: boolean;
  require_2fa: boolean;
  /** FD7：site_delegate = 客户在「官网 → 代建授权」给平台的授权（Q3 grantee_type=platform_staff） */
  grant_source: 'site_delegate' | 'off' | 'unavailable';
  grant_entry?: string;
  active_grant: SupportGrant | null;
  grants: SupportGrant[];
  history: Array<{ id: number; staff_name: string | null; reason: string; summary: string | null; created_at: string | null }>;
}

export interface ThemeMeta {
  key: string;
  name: string;
  description: string | null;
  version: string | null;
  industry: string[];
  is_default: boolean;
  dark: boolean;
  owner: string;
  price_mode: string;
  status: string;
  swatches: string[];
  customizable: string[];
}

export interface SectionMeta {
  type: string;
  title: string;
  description: string | null;
  variants: string[];
  collection: boolean;
  owner: string;
  price_mode: string;
  status: string;
  has_fixture: boolean;
  props: string[];
}

export interface SectionDetail extends SectionMeta {
  schema: Record<string, unknown>;
  fixture: Record<string, unknown> | null;
}

export interface IndustryTemplate {
  code: string;
  name: string;
  description: string | null;
  themes: string[];
  pages: Array<{ key: string; title: string; sections: string[] }>;
  raw?: Record<string, unknown>;
}

export interface SafetyWord {
  id: number;
  word: string;
  level: 'block' | 'review';
  category: string | null;
  enabled: boolean;
  created_at: string | null;
}

export interface SafetyDomain {
  id: number;
  domain: string;
  kind: 'allow' | 'deny';
  note: string | null;
  created_at: string | null;
}

function headers(extra: Record<string, string> = {}): Record<string, string> {
  const result: Record<string, string> = { 'Content-Type': 'application/json', Accept: 'application/json', ...extra };
  const Authorization = getAuthorization();
  if (Authorization) result.Authorization = Authorization;
  return result;
}

const adminUrl = (path: string) => `${getServiceBaseURL()}${WEBSITE_ADMIN_BASE}${path}`;
const tenantUrl = (path: string) => `${getServiceBaseURL()}${WEBSITE_TENANT_BASE}${path}`;
const opts = (extra: Record<string, string> = {}) => ({ headers: headers(extra), timeout: 60 * 1000 });

async function get<T>(url: string, params?: Record<string, unknown>, extra: Record<string, string> = {}): Promise<T> {
  const res = await axios.get<{ data: T }>(url, { ...opts(extra), params });
  return res.data.data;
}

async function send<T>(method: 'post' | 'put' | 'delete', url: string, body?: unknown, extra: Record<string, string> = {}): Promise<T> {
  const res = await axios.request<{ data: T }>({ method, url, data: body ?? {}, ...opts(extra) });
  return res.data?.data;
}

async function getHtml(url: string, params?: Record<string, unknown>): Promise<string> {
  const res = await axios.get<string>(url, { headers: headers({ Accept: 'text/html' }), params, responseType: 'text', timeout: 60 * 1000 });
  return typeof res.data === 'string' ? res.data : '';
}

/** 接口错误 → 一句给人看的话 */
export function websiteAdminErrorMessage(e: unknown, fallback = '操作没有成功，请稍后再试'): string {
  const r = (e as { response?: { status?: number; data?: { message?: string } } })?.response;
  if (r?.status === 403) return r.data?.message || '没有权限（仅平台员工可用）';
  if (r?.status === 409) return r.data?.message || '状态已变化，请刷新后再试';
  if (r?.status === 428) return r.data?.message || '需要二次验证';
  if (r && r.status && r.status >= 500) return r.data?.message || '服务暂时不可用，请稍后再试';
  return r?.data?.message || (e as Error)?.message || fallback;
}

// ---------------------------------------------------------------- 站点管理

export const fetchSiteOverview = () => get<SiteOverview>(adminUrl('/overview'));

export const fetchSites = (params: { q?: string; status?: string; page?: number; size?: number }) =>
  get<{ items: SiteRow[]; total: number; page: number; size: number }>(adminUrl('/sites'), params);

export const fetchSiteDetail = (id: number) => get<SiteDetail>(adminUrl(`/sites/${id}`));

export const fetchSitePreviewHtml = (id: number, page = 'home') => getHtml(adminUrl(`/sites/${id}/preview`), { page });

export const submitSiteStatusChange = (id: number, body: { action: 'offline' | 'restore'; reason: string }, verify: Record<string, string>) =>
  send<unknown>('post', adminUrl(`/sites/${id}/status-changes`), body, verify);

export const fetchAssistInfo = (id: number) => get<AssistInfo>(adminUrl(`/sites/${id}/assist`));

/** 读整份草稿：平台身份 + 2FA（FD7；verify = opsVerifyHeaders()） */
export const fetchAssistConfig = (id: number, verify: Record<string, string> = {}) =>
  get<{ config: Record<string, unknown>; base_hash: string; source: string }>(adminUrl(`/sites/${id}/assist/config`), undefined, verify);

export const saveAssistConfig = (
  id: number,
  body: { config: Record<string, unknown>; reason: string; base_hash: string },
  verify: Record<string, string>,
) => send<{ saved: boolean; base_hash: string; errors?: unknown[] }>('put', adminUrl(`/sites/${id}/assist/config`), body, verify);

// ---------------------------------------------------------------- 主题库 / 区块库 / 起稿模板（只读）

export const fetchThemes = async () => (await get<{ items: ThemeMeta[] }>(adminUrl('/library/themes'))).items;
export const fetchSections = async () => (await get<{ items: SectionMeta[] }>(adminUrl('/library/sections'))).items;
export const fetchSectionDetail = (type: string) => get<SectionDetail>(adminUrl(`/library/sections/${encodeURIComponent(type)}`));
export const fetchSectionPreviewHtml = (params: { section: string; variant: string; theme: string }) => getHtml(adminUrl('/library/preview'), params);
export const fetchIndustries = async () => (await get<{ items: IndustryTemplate[] }>(adminUrl('/library/industries'))).items;
export const fetchIndustry = (code: string) => get<IndustryTemplate>(adminUrl(`/library/industries/${encodeURIComponent(code)}`));

// ---------------------------------------------------------------- 内容安全

export const fetchSafetyReviews = (status: 'pending' | 'history' | 'all' = 'pending') =>
  get<{ items: SafetyReview[]; pending_count: number }>(adminUrl('/safety/reviews'), { status });
export const fetchSafetyReview = (id: number) => get<SafetyReview>(adminUrl(`/safety/reviews/${id}`));
export const approveSafetyReview = (id: number, note?: string) => send<SafetyReview>('post', adminUrl(`/safety/reviews/${id}/approve`), { note });
export const rejectSafetyReview = (id: number, reason: string) => send<SafetyReview>('post', adminUrl(`/safety/reviews/${id}/reject`), { reason });

export const fetchSafetyWords = (params: { q?: string; level?: string } = {}) => get<{ items: SafetyWord[] }>(adminUrl('/safety/words'), params);
export const addSafetyWords = (body: { words: string; level: 'block' | 'review'; category?: string }) =>
  send<{ added: number; skipped: number }>('post', adminUrl('/safety/words'), body);
export const updateSafetyWord = (id: number, body: { level?: 'block' | 'review'; enabled?: boolean; category?: string | null }) =>
  send<SafetyWord>('put', adminUrl(`/safety/words/${id}`), body);
export const deleteSafetyWord = (id: number) => send<unknown>('delete', adminUrl(`/safety/words/${id}`));

export const fetchSafetyDomains = () => get<{ items: SafetyDomain[]; mode: string }>(adminUrl('/safety/domains'));
export const addSafetyDomain = (body: { domain: string; kind: 'allow' | 'deny'; note?: string }) => send<SafetyDomain>('post', adminUrl('/safety/domains'), body);
export const deleteSafetyDomain = (id: number) => send<unknown>('delete', adminUrl(`/safety/domains/${id}`));

export const checkSafetyText = (text: string) => send<{ hits: SafetyHit[]; verdict: 'pass' | 'review' | 'block' }>('post', adminUrl('/safety/check'), { text });

// ---------------------------------------------------------------- 企业端：内容开通（5 张表单）与发布审核状态

export const fetchContentForms = () => get<ContentState>(tenantUrl('/content/forms'));
export const provisionContentForms = () => send<ContentState>('post', tenantUrl('/content/provision'));
export const bindContentForm = (kind: ContentKindKey, body: { system_id: number; column_id: number }) =>
  send<ContentState>('put', tenantUrl(`/content/forms/${kind}`), body);
export const fetchContentCandidates = async () =>
  (await get<{ items: Array<{ system_id: number; system_name: string; columns: Array<{ column_id: number; name: string }> }> }>(tenantUrl('/content/candidates'))).items;
export const fetchSafetyStatus = () =>
  get<{ status: 'none' | 'pending' | 'approved' | 'rejected'; reason: string | null; hit_count: number; hits: SafetyHit[]; reviewed_at: string | null; submitted_at: string | null }>(
    tenantUrl('/review'),
  );
