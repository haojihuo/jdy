import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/**
 * 平台后台 X5：自定义页面配置 + 平台模板（契约 product/23 X5；方案 product/admin-plan/A4 C4、C10）。
 *
 *   page-service（网关 /api/v1/pages/admin/* 转发）
 *     GET  /overview                     模型链、限额（只读；密钥只说「已配置 / 未配置」）
 *     GET  /assist-access                页面助手开放范围；PUT 改（L2）；POST /assist-access/reset 恢复 .env 默认（L2）
 *     GET  /template-sources             平台企业里能存成模板的页面版本
 *     GET|POST /templates、GET|PATCH|DELETE /templates/{id}、POST /templates/{id}/publish|unpublish（L2）
 *     GET  /sdk                          组件库（SDK 版本、组件、方法）
 *   survey-service（网关 /api/v1/survey/admin/* 转发）
 *     GET /templates、GET|PATCH /templates/{id}、POST /templates/{id}/publish|unpublish（L2）
 *
 * 只有平台企业的超管 / 管理员能调（网关守卫 + 服务两道 403）。L2 = 请求里带 confirm: true 和原因（2–200 字）。
 */

export interface L2Confirm {
  confirm: true;
  reason: string;
}

export interface PageModelLink {
  order: number;
  id: string;
  known: boolean;
  provider: string | null;
  provider_label: string | null;
  key_configured: boolean;
  usable: boolean;
  effort: string | null;
  max_tokens: number | null;
  vision: boolean;
}

export interface PageAdminOverview {
  models: {
    chain: PageModelLink[];
    pin: string | null;
    configured: boolean;
    breaker: Record<string, number>;
    http: Record<string, number>;
    source: string;
    how: string;
  };
  assistant_limits: Record<string, number>;
  billing: {
    points_enabled: boolean;
    quota_enforce: boolean;
    min_points: number;
    ai_service_connected: boolean;
    plan_billing_connected: boolean;
    features: string[];
    meters: string[];
  };
  page_limits: Record<string, number>;
  shots: { driver: string; keep: number };
  runtime_version: string | null;
  build_driver: string;
  worker: { stale_queued_runs: number | null };
  settings_cache_seconds: number;
}

export type AssistMode = 'all' | 'plan' | 'list';

export interface AssistAccess {
  mode: AssistMode;
  company_ids: number[];
  source: 'db' | 'env';
  version: number;
  reason: string | null;
  updated_by: number | null;
  updated_at: string | null;
  invalid_stored_value: boolean;
  env_default: { mode: AssistMode; company_ids: number[] };
  modes: AssistMode[];
  cache_seconds: number;
}

export interface PageTemplateSourceRef {
  name: string;
  kind: 'form' | 'flow';
}

export interface PageTemplate {
  id: number;
  name: string;
  category: string;
  description: string | null;
  runtime_version: string | null;
  source_bytes: number;
  sources: PageTemplateSourceRef[];
  status: 'draft' | 'published' | 'offline';
  sort: number;
  use_count: number;
  source_page_id: number;
  source_version_id: number;
  published_at: string | null;
  created_at: string | null;
  updated_at: string | null;
  manifest?: Record<string, unknown>;
  source?: string;
}

export interface PageTemplateSourcePage {
  id: number;
  name: string;
  system_id: number;
  column_id: number;
  status: string;
  versions: Array<{ id: number; version_no: number; note: string | null; origin: string | null; is_published: boolean; created_at: string | null }>;
}

export interface PageSdkCatalog {
  sdk_version: string | null;
  runtime_version: string | null;
  components: Array<{ name: string; props: string; slots: string; documented: boolean }>;
  methods: Array<{ signature: string; summary: string }>;
  doc_components_missing: string[];
}

export interface SurveyPlatformTemplate {
  id: number;
  name: string;
  category: string;
  description: string | null;
  color: string;
  builtin: boolean;
  is_platform: boolean;
  question_count: number;
  use_count: number;
  published_at: string | null;
  created_at: string | null;
}

function headers(): Record<string, string> {
  const result: Record<string, string> = { 'Content-Type': 'application/json', Accept: 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) result.Authorization = Authorization;
  return result;
}

const pageUrl = (path: string) => `${getServiceBaseURL()}/api/v1/pages/admin${path}`;
const surveyUrl = (path: string) => `${getServiceBaseURL()}/api/v1/survey/admin${path}`;
const opts = () => ({ headers: headers(), timeout: 30 * 1000 });

/** 接口错误 → 一句给人看的话 */
export function pageAdminErrorMessage(e: unknown, fallback = '操作没有成功，请稍后再试'): string {
  const r = (e as { response?: { status?: number; data?: { message?: string } } })?.response;
  if (r?.status === 403) return r.data?.message || '该功能仅平台管理员可用';
  if (r?.status === 409) return r.data?.message || '刚才有人改过，请刷新后再试';
  if (r && r.status && r.status >= 500) return r.data?.message || '服务暂时不可用，请稍后再试';
  return r?.data?.message || fallback;
}

// ---------------------------------------------------------------- 自定义页面配置

export async function fetchPageAdminOverview() {
  return (await axios.get<PageAdminOverview>(pageUrl('/overview'), opts())).data;
}

export async function fetchAssistAccess() {
  return (await axios.get<AssistAccess>(pageUrl('/assist-access'), opts())).data;
}

export async function saveAssistAccess(input: { mode: AssistMode; company_ids: number[]; version: number } & L2Confirm) {
  return (await axios.put<AssistAccess>(pageUrl('/assist-access'), input, opts())).data;
}

export async function resetAssistAccess(input: { version: number } & L2Confirm) {
  return (await axios.post<AssistAccess>(pageUrl('/assist-access/reset'), input, opts())).data;
}

// ---------------------------------------------------------------- 页面示例模板

export async function fetchPageTemplateSources() {
  return (await axios.get<{ items: PageTemplateSourcePage[] }>(pageUrl('/template-sources'), opts())).data.items;
}

export async function fetchPageTemplates() {
  return (await axios.get<{ items: PageTemplate[] }>(pageUrl('/templates'), opts())).data.items;
}

export async function fetchPageTemplate(id: number) {
  return (await axios.get<PageTemplate>(pageUrl(`/templates/${id}`), opts())).data;
}

export async function createPageTemplate(input: {
  page_id: number;
  version_id?: number | null;
  name: string;
  category?: string;
  description?: string;
  sort?: number;
}) {
  return (await axios.post<PageTemplate>(pageUrl('/templates'), input, opts())).data;
}

export async function updatePageTemplate(id: number, input: { name?: string; category?: string; description?: string | null; sort?: number }) {
  return (await axios.patch<PageTemplate>(pageUrl(`/templates/${id}`), input, opts())).data;
}

export async function setPageTemplatePublished(id: number, publish: boolean, confirm: L2Confirm) {
  return (await axios.post<PageTemplate>(pageUrl(`/templates/${id}/${publish ? 'publish' : 'unpublish'}`), confirm, opts())).data;
}

export async function deletePageTemplate(id: number) {
  await axios.delete(pageUrl(`/templates/${id}`), opts());
}

export async function fetchPageSdkCatalog() {
  return (await axios.get<PageSdkCatalog>(pageUrl('/sdk'), opts())).data;
}

// ---------------------------------------------------------------- 问卷平台模板

export async function fetchSurveyPlatformTemplates() {
  return (await axios.get<{ data: SurveyPlatformTemplate[] }>(surveyUrl('/templates'), opts())).data.data;
}

export async function updateSurveyPlatformTemplate(id: number, input: { name?: string; category?: string; description?: string | null }) {
  return (await axios.patch<{ data: SurveyPlatformTemplate }>(surveyUrl(`/templates/${id}`), input, opts())).data.data;
}

export async function setSurveyTemplatePlatform(id: number, publish: boolean, confirm: L2Confirm) {
  const path = `/templates/${id}/${publish ? 'publish' : 'unpublish'}`;
  return (await axios.post<{ data: SurveyPlatformTemplate }>(surveyUrl(path), confirm, opts())).data.data;
}

// ---------------------------------------------------------------- 企业端「从平台模板创建」（工作台用）

export interface TenantPageTemplate {
  id: number;
  name: string;
  category: string;
  description: string | null;
  sources: PageTemplateSourceRef[];
  source_bytes: number;
  published_at: string | null;
  manifest?: Record<string, unknown>;
  source?: string;
}

export async function fetchTenantPageTemplates() {
  const res = await axios.get<{ items: TenantPageTemplate[] }>(`${getServiceBaseURL()}/api/v1/pages/templates`, opts());
  return res.data.items;
}

/**
 * 把模板存成页面的新一版。成功回这一版；模板的数据源在本企业用不了时抛错，
 * 错误的 response.data 里有 code = PAGE_TEMPLATE_NEEDS_SOURCES 和 template（带 manifest、source），调用方放进编辑区。
 */
export async function applyPageTemplate(pageId: number, templateId: number) {
  const res = await axios.post(`${getServiceBaseURL()}/api/v1/pages/${pageId}/from-template`, { template_id: templateId }, {
    headers: headers(),
    timeout: 60 * 1000,
  });
  return res.data as { id: number; version_no: number };
}
