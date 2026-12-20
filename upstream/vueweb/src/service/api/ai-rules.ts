import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/**
 * AI 生成增强（契约 17 · AG2）：生成规则（企业 / 平台）、能力匹配表、自定义页面需求书。
 * 全部打在 ai-service 上（网关 /api/v1/ai-generator/* 原样透传到 /api/v1/ai/*）。
 */

function headers(): Record<string, string> {
  const result: Record<string, string> = { 'Content-Type': 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) result.Authorization = Authorization;
  return result;
}

function url(path: string) {
  return `${getServiceBaseURL()}/api/v1/ai-generator${path}`;
}

async function get<T>(path: string): Promise<T> {
  const res = await axios.get<{ data: T }>(url(path), { headers: headers(), timeout: 30 * 1000 });
  return res.data.data;
}

async function send<T>(method: 'post' | 'put' | 'delete', path: string, body?: unknown, timeout = 60 * 1000): Promise<T> {
  const res = await axios.request<{ data: T }>({ method, url: url(path), data: body ?? {}, headers: headers(), timeout });
  return res.data.data;
}

export function rulesErrorMessage(e: unknown, fallback = '操作失败'): string {
  const data = (e as { response?: { data?: { message?: string } } })?.response?.data;
  return data?.message || (e as Error)?.message || fallback;
}

// ---------- 生成规则 ----------

export type AiRuleType =
  | 'naming'
  | 'required_field'
  | 'field_type'
  | 'flow'
  | 'dashboard'
  | 'forbidden'
  | 'custom_page'
  | 'other';

export type AiRuleStage = 'clarify' | 'outline' | 'fields' | 'artifacts' | 'fit' | 'custom_page';

export interface AiRuleTypeInfo {
  label: string;
  desc: string;
  stages: AiRuleStage[];
  /** 参数名 → 类型提示（int / string / bool / a|b|c） */
  params: Record<string, string>;
}

export interface AiRule {
  id: number;
  scope: 'platform' | 'company';
  type: AiRuleType;
  title: string;
  content: string;
  params: Record<string, unknown>;
  /** 空 = 按类型默认的阶段 */
  stages: AiRuleStage[];
  /** 平台强制规则：企业不能关 */
  mandatory: boolean;
  enabled: boolean;
  sort: number;
  /** 有机检口径（参数齐） */
  checkable?: boolean;
  /** 企业视角：这条平台规则被本企业关掉了 */
  switched_off?: boolean;
}

export interface AiRuleInput {
  type: AiRuleType;
  title: string;
  content?: string | null;
  params?: Record<string, unknown>;
  stages?: AiRuleStage[];
  enabled?: boolean;
  sort?: number;
  /** 只对平台规则有效 */
  mandatory?: boolean;
}

export interface AiRuleTemplate {
  type: AiRuleType;
  title: string;
  content: string;
  params: Record<string, unknown>;
}

/** 「从模板添加」弹窗里的一条（契约 30 · 2.7） */
export interface AiRuleTemplateItem extends AiRuleTemplate {
  code: string;
  group: string;
  /** true = 生成后程序会检查；false = 只是提醒 AI 遵守 */
  enforced: boolean;
  /** 本企业已经加过 */
  added: boolean;
}

export interface AiRuleTemplatesView {
  groups: Array<{ key: string; label: string }>;
  items: AiRuleTemplateItem[];
}

export interface AiCompanyRulesView {
  /** 平台规则照常生效，但内容不给企业看，只有条数 */
  platform_count?: number;
  /** 能不能增删改（AI 管理员）；旧后端没有这个键，页面退回问权限接口 */
  can_manage?: boolean;
  company: AiRule[];
  types: Record<AiRuleType, AiRuleTypeInfo>;
  stages: AiRuleStage[];
  limit: number;
}

export interface AiPlatformRulesView {
  rules: AiRule[];
  types: Record<AiRuleType, AiRuleTypeInfo>;
  stages: AiRuleStage[];
  templates: AiRuleTemplate[];
  limit: number;
}

export const AI_RULE_STAGE_LABELS: Record<AiRuleStage, string> = {
  clarify: '需求澄清',
  outline: '目录',
  fields: '字段',
  artifacts: '审批 / 打印 / 看板',
  fit: '能力匹配',
  custom_page: '自定义页面需求书',
};

export function fetchCompanyRules() {
  return get<AiCompanyRulesView>('/rules');
}

export function fetchRuleTemplates() {
  return get<AiRuleTemplatesView>('/rules/templates');
}

/** 一次加多条；已经有的自动跳过 */
export function createRulesBatch(codes: string[]) {
  return send<{ created: number; skipped: number }>('post', '/rules/batch', { codes });
}

export function createCompanyRule(body: AiRuleInput) {
  return send<AiRule>('post', '/rules', body);
}

export function updateCompanyRule(id: number, body: Partial<AiRuleInput>) {
  return send<AiRule>('put', `/rules/${id}`, body);
}

export function deleteCompanyRule(id: number) {
  return send<{ deleted: boolean }>('delete', `/rules/${id}`);
}

export function fetchPlatformRules() {
  return get<AiPlatformRulesView>('/platform-rules');
}

export function createPlatformRule(body: AiRuleInput) {
  return send<AiRule>('post', '/platform-rules', body);
}

export function updatePlatformRule(id: number, body: Partial<AiRuleInput>) {
  return send<AiRule>('put', `/platform-rules/${id}`, body);
}

export function deletePlatformRule(id: number) {
  return send<{ deleted: boolean }>('delete', `/platform-rules/${id}`);
}

// ---------- 能力匹配 ----------

export type AiFitSolution =
  | 'form'
  | 'flow_form'
  | 'dashboard'
  | 'aggregate'
  | 'print'
  | 'data_factory'
  | 'builtin'
  | 'custom_page'
  | 'unsupported';

export type AiCustomPageStatus = 'spec_pending' | 'spec_ready' | 'generating' | 'ready' | 'failed' | 'not_enabled';

export interface AiCustomPageSpec {
  title?: string;
  goal?: string;
  audience?: string;
  data_sources?: Array<{ form_key?: string; form_name?: string; data_flow?: string; fields?: Array<{ code: string; label: string }>; usage?: string; filters?: string }>;
  layout?: string[];
  interactions?: string[];
  permissions?: string;
  acceptance?: string[];
}

export interface AiCustomPage {
  id: number;
  point_key: string;
  name: string;
  parent_key: string | null;
  status: AiCustomPageStatus;
  spec: AiCustomPageSpec | null;
  spec_text: string | null;
  system_app_id: number | null;
  column_id: number | null;
  page_id: number | null;
  run_id: number | null;
  attempts: number;
  error: string | null;
  updated_at: string | null;
}

export interface AiFitItem {
  point_key: string;
  point: string;
  solution: AiFitSolution;
  solution_label: string;
  targets: string[];
  reason: string;
  /** 0~1 */
  confidence: number;
  page?: { name: string; parent_key: string | null };
  overridden?: boolean;
  original_solution?: AiFitSolution;
  override_reason?: string | null;
  custom_page: AiCustomPage | null;
}

export interface AiFitView {
  enabled: boolean;
  /** null = 还没跑过 */
  status: 'pending' | 'done' | 'failed' | null;
  summary: string | null;
  error: string | null;
  runs: number;
  items: AiFitItem[];
  solutions: Array<{ value: AiFitSolution; label: string }>;
  counts: { total: number; standard: number; custom_page: number; unsupported: number };
}

export function fetchCapabilityFit(sessionId: number) {
  return get<AiFitView>(`/sessions/${sessionId}/capability-fit`);
}

/** 重新判一遍（调模型）：网关按 generate 路径给长超时 */
export function generateCapabilityFit(sessionId: number) {
  return send<AiFitView>('post', `/sessions/${sessionId}/capability-fit/generate`, {}, 300 * 1000);
}

export function overrideFitItem(
  sessionId: number,
  pointKey: string,
  body: { solution: AiFitSolution; reason?: string | null; page_name?: string | null },
) {
  return send<AiFitView>('put', `/sessions/${sessionId}/capability-fit/${encodeURIComponent(pointKey)}`, body);
}

// ---------- 自定义页面 ----------

export interface AiCustomPagesView {
  items: AiCustomPage[];
  /** 没有自定义页面时是 null（不去问 page-service） */
  page_ai: { enabled: boolean; reason: string | null } | null;
  published: boolean;
}

export const AI_CUSTOM_PAGE_STATUS: Record<AiCustomPageStatus, { label: string; type: 'info' | 'success' | 'warning' | 'danger' | 'primary' }> = {
  spec_pending: { label: '需求书待写', type: 'info' },
  spec_ready: { label: '需求书已写好，发布时生成', type: 'primary' },
  generating: { label: '页面 AI 生成中', type: 'warning' },
  ready: { label: '已生成', type: 'success' },
  failed: { label: '待生成', type: 'danger' },
  not_enabled: { label: '未开通页面 AI', type: 'info' },
};

export function fetchCustomPages(sessionId: number) {
  return get<AiCustomPagesView>(`/sessions/${sessionId}/custom-pages`);
}

export function updateCustomPageSpec(sessionId: number, pageId: number, body: { spec_text: string; name?: string | null }) {
  return send<AiCustomPage>('put', `/sessions/${sessionId}/custom-pages/${pageId}`, body);
}

/** 让 AI 重写需求书（调模型） */
export function regenerateCustomPageSpec(sessionId: number, pageId: number) {
  return send<AiCustomPage>('post', `/sessions/${sessionId}/custom-pages/${pageId}/generate-spec`, {}, 300 * 1000);
}

/** 系统已发布后：重新交给页面 AI 生成（失败重试 / 开通后补做） */
export function publishCustomPage(sessionId: number, pageId: number) {
  return send<AiCustomPage>('post', `/sessions/${sessionId}/custom-pages/${pageId}/publish`, {}, 300 * 1000);
}
