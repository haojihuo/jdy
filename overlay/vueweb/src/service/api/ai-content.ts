import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { createReviewApi } from '@/components/admin-review/review-api';
import type { ReviewChange } from '@/components/admin-review/review-model';
import { getAuthorization } from '../request/shared';

/**
 * 平台后台 X4：AI 内容库（提示词库、模式库、行业专家用量）。全部打在 ai-service 的 platform-content/*
 * （网关 /api/v1/ai-generator/* 原样透传；网关守卫要求 platform_admin，ai-service 再判平台企业 + AI 管理员）。
 */
const ROOT = '/api/v1/ai-generator/platform-content';

function headers(): Record<string, string> {
  const result: Record<string, string> = { 'Content-Type': 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) result.Authorization = Authorization;
  return result;
}

async function get<T>(path: string): Promise<T> {
  const res = await axios.get<{ data: T }>(`${getServiceBaseURL()}${ROOT}${path}`, { headers: headers(), timeout: 30 * 1000 });
  return res.data.data;
}

async function send<T>(method: 'post' | 'put' | 'delete', path: string, body?: unknown, timeout = 60 * 1000): Promise<T> {
  const res = await axios.request<{ data: T }>({ method, url: `${getServiceBaseURL()}${ROOT}${path}`, data: body ?? {}, headers: headers(), timeout });
  return res.data.data;
}

export function contentErrorMessage(e: unknown, fallback = '操作失败'): string {
  const data = (e as { response?: { data?: { message?: string } } })?.response?.data;
  return data?.message || (e as Error)?.message || fallback;
}

// ---------- 提示词 ----------

export type PromptSlotKey = 'clarify' | 'clarify.expert' | 'outline' | 'outline.module' | 'fields' | 'artifacts';
export type PromptVersionStatus = 'draft' | 'active' | 'gray' | 'retired';

export interface PromptBrief {
  id: number;
  version: number;
  name: string;
  company_ids: number[] | null;
  activated_at: string | null;
}

export interface PromptSlotMeta {
  slot: PromptSlotKey;
  stage: string;
  variant: string;
  label: string;
  description: string;
  placeholders: string[];
  note: string | null;
}

export interface PromptSlotSummary extends PromptSlotMeta {
  effective: { full: PromptBrief | null; gray: PromptBrief | null };
  versions_count: number;
  pending_change: { id: number; requested_by_me: boolean; template_id: number } | null;
}

export interface PromptVersion {
  id: number;
  version: number;
  name: string;
  status: PromptVersionStatus;
  system_prompt: string;
  user_prompt_tpl: string | null;
  json_schema: Record<string, unknown> | null;
  model: string | null;
  use_reasoner: boolean;
  company_ids: number[] | null;
  note: string | null;
  created_by: number | null;
  updated_by: number | null;
  created_at: string | null;
  updated_at: string | null;
  activated_at: string | null;
  activated_by: number | null;
  pending: boolean;
  editable: boolean;
  deletable: boolean;
}

export interface PromptBuiltin {
  system: string;
  user: string;
  options: Record<string, unknown>;
  error: string | null;
}

export interface PromptSlotDetail extends PromptSlotMeta {
  builtin: PromptBuiltin;
  effective: { full: PromptBrief | null; gray: PromptBrief | null };
  versions: PromptVersion[];
  pending_change: ReviewChange | null;
}

export interface PromptVersionInput {
  name?: string;
  system_prompt?: string | null;
  user_prompt_tpl?: string | null;
  json_schema?: Record<string, unknown> | null;
  model?: string | null;
  use_reasoner?: boolean;
  note?: string | null;
  from_version?: number;
}

export interface PromptTrialInput {
  version_id?: number | null;
  vars?: Record<string, string>;
  user?: string | null;
  max_tokens?: number;
}

export interface PromptTrialResult {
  slot: string;
  version: number | null;
  model: string;
  content: string;
  truncated: boolean;
  json_ok: boolean;
  finish_reason: string | null;
  usage: { prompt_tokens: number; completion_tokens: number; total_tokens: number };
  points: number;
  ms: number;
  system_chars: number;
  user_chars: number;
}

export interface PromptEffective {
  source: 'library' | 'builtin';
  version: number | null;
  template_id: number | null;
  gray_hit: boolean;
}

const enc = (slot: string) => encodeURIComponent(slot);

export const fetchPromptSlots = () => get<{ slots: PromptSlotSummary[] }>('/prompts').then(r => r.slots);
export const fetchPromptSlot = (slot: string) => get<PromptSlotDetail>(`/prompts/${enc(slot)}`);
export const fetchPromptEffective = (slot: string, companyId: number) =>
  get<PromptEffective>(`/prompts/${enc(slot)}/effective?company_id=${companyId}`);
export const createPromptVersion = (slot: string, body: PromptVersionInput) =>
  send<{ version: PromptVersion }>('post', `/prompts/${enc(slot)}/versions`, body).then(r => r.version);
export const updatePromptVersion = (slot: string, id: number, body: PromptVersionInput) =>
  send<{ version: PromptVersion }>('put', `/prompts/${enc(slot)}/versions/${id}`, body).then(r => r.version);
export const deletePromptVersion = (slot: string, id: number) => send<{ deleted: boolean }>('delete', `/prompts/${enc(slot)}/versions/${id}`);
/** 提交「设为生效」双审单；companyIds 为 null = 全量 */
export const publishPromptVersion = (slot: string, id: number, companyIds: number[] | null, note: string) =>
  send<ReviewChange>('post', `/prompts/${enc(slot)}/versions/${id}/publish`, { company_ids: companyIds, note });
export const tryRunPrompt = (slot: string, body: PromptTrialInput) =>
  send<PromptTrialResult>('post', `/prompts/${enc(slot)}/try-run`, body, 5 * 60 * 1000);
export const rollbackPrompt = (slot: string, scope: 'all' | 'gray', reason: string) =>
  send<PromptSlotDetail & { deactivated_versions: number[] }>('post', `/prompts/${enc(slot)}/rollback`, { scope, reason });

/** 通用双审组件用的同形接口 */
export const promptReviewApi = createReviewApi(`${ROOT}/prompts`);

// ---------- 模式库 ----------

export type PatternKind = 'approval_flow' | 'print_template';

export interface AiPatternItem {
  id: number | null;
  kind: PatternKind;
  code: string;
  name: string;
  category: string | null;
  description: string | null;
  skeleton_json: Record<string, unknown>;
  param_schema: Record<string, unknown> | null;
  keywords: string[];
  sort_order: number | null;
  is_active: boolean;
  builtin: boolean;
  in_db: boolean;
  differs_from_builtin: boolean;
  updated_at: string | null;
}

export interface AiPatternListing {
  kinds: Partial<Record<PatternKind, AiPatternItem[]>>;
  vocab: {
    approval_flow: { step_types: string[]; approvers: string[]; strategies: string[]; revoke_rules: string[]; operators: string[] };
    print_template: { block_types: string[] };
  };
}

export interface AiPatternInput {
  kind?: PatternKind;
  code?: string;
  name?: string;
  category?: string | null;
  description?: string | null;
  /** 对象或 JSON 文本 */
  skeleton_json?: Record<string, unknown> | string;
  param_schema?: Record<string, unknown> | string | null;
  keywords?: string[] | string;
  sort_order?: number;
  is_active?: boolean;
}

export const fetchPatterns = (kind?: PatternKind) => get<AiPatternListing>(`/patterns${kind ? `?kind=${kind}` : ''}`);
export const validatePattern = (body: AiPatternInput) => send<{ ok: boolean; errors: string[] }>('post', '/patterns/validate', body);
export const createPattern = (body: AiPatternInput, reason: string) => send<AiPatternItem>('post', '/patterns', { ...body, reason });
export const updatePattern = (id: number, body: AiPatternInput, reason: string) => send<AiPatternItem>('put', `/patterns/${id}`, { ...body, reason });
export const deletePattern = (id: number, reason: string) => send<{ deleted: boolean }>('delete', `/patterns/${id}`, { reason });
export const resetPatternBuiltin = (id: number, reason: string) => send<AiPatternItem>('post', `/patterns/${id}/reset-builtin`, { reason });

// ---------- 行业专家用量 ----------

export interface ExpertUsageRow {
  id: number;
  code: string;
  name: string;
  status: string;
  current_pack_version: number | null;
  sessions: number;
  companies: number;
  last_used_at: string | null;
  by_version: { version: number | null; sessions: number; companies: number }[];
}

export const fetchExpertUsage = (days = 90) => get<{ days: number; experts: ExpertUsageRow[] }>(`/experts/usage?days=${days}`);

// ---------- 平台后台 Y4（契约 24；A4 C7）：AI 额度与限流（sys-ai-quota） ----------

export type AiSettingGroup = 'quota' | 'reserve' | 'rate' | 'sse' | 'session';

export interface AiSettingItem {
  key: string;
  group: AiSettingGroup;
  label: string;
  help: string;
  env: string;
  type: 'int' | 'float';
  min: number;
  max: number;
  /** true：0 表示「不限」，非 0 时才按上下限校验 */
  allow_zero: boolean;
  unit: string | null;
  /** env 默认值（config/deepseek.php 读出的） */
  default: number | null;
  /** 平台库里的值；null = 没改，用 env */
  value: number | null;
  effective: number | null;
  overridden: boolean;
  /** 库里有行但值不合法（已被忽略，按 env 生效） */
  invalid_row: boolean;
  updated_at: string | null;
  updated_by: number | null;
  updated_by_name: string | null;
  reason: string | null;
}

export interface AiSettingsListing {
  groups: { key: AiSettingGroup; label: string }[];
  items: AiSettingItem[];
  readonly: { key: string; label: string; env: string; help: string; value: boolean }[];
  cache_ttl: number;
  level: string;
}

export interface AiSettingDiff {
  key: string;
  label: string;
  kind: string;
  before: number;
  after: number;
  before_source: 'env' | 'db';
  after_source: 'env' | 'db';
}

/** values：设置项 → 新值；null = 恢复 env 默认 */
export type AiSettingChanges = Record<string, number | null>;

export const fetchAiSettings = () => get<AiSettingsListing>('/settings');
/** 只校验并返回改动对比，不写库（确认弹窗用） */
export const previewAiSettings = (values: AiSettingChanges) =>
  send<{ dry_run: true; diff: AiSettingDiff[] }>('put', '/settings', { values, dry_run: true });
/** L2：原因必填 + confirm */
export const saveAiSettings = (values: AiSettingChanges, reason: string) =>
  send<AiSettingsListing & { diff: AiSettingDiff[] }>('put', '/settings', { values, reason, confirm: true });

// ---------- 平台后台 Y4（契约 24；A4 C8）：小工具模板库 + 自动绑定规则（sys-ai-tools） ----------

export type AiToolTemplateStatus = 'active' | 'retired';

export interface AiToolTemplateSummary {
  key: string;
  name: string;
  description: string;
  icon: string;
  category: string;
  level: string;
  scenes: string[];
  order: number;
  mode: string;
  needs_ocr: boolean;
  inputs: number;
  outputs: number;
  origin: 'builtin' | 'platform';
  is_builtin: boolean;
  /** true = 内容跟随代码里的内置 JSON（未改版） */
  follow_builtin: boolean;
  in_db: boolean;
  status: AiToolTemplateStatus;
  /** 企业「从模板创建」列表里能看到 */
  listed: boolean;
  /** 上架但内容不合法（企业看不到） */
  invalid: boolean;
  version: number;
  updated_at: string | null;
  /** 依赖的能力没配置时的提示（企业暂不能创建） */
  unavailable: string | null;
  usage: { tools: number; companies: number };
  bind_rules: number;
}

export interface AiToolTemplateVersionRow {
  id: number;
  version: number;
  action: 'seed' | 'create' | 'revise' | 'retire' | 'restore' | 'reset_builtin' | string;
  reason: string | null;
  created_by: number | null;
  created_by_name: string | null;
  created_at: string | null;
  definition_sha1: string;
}

export interface AiToolTemplateDetail extends AiToolTemplateSummary {
  definition: Record<string, unknown> | null;
  builtin: Record<string, unknown> | null;
  versions: AiToolTemplateVersionRow[];
}

export interface AiToolTemplateInput {
  key?: string;
  name?: string;
  description?: string;
  icon?: string;
  category?: string;
  level?: string;
  scenes?: string[];
  sort_order?: number;
  definition?: Record<string, unknown>;
  note?: string;
}

export const fetchToolTemplates = () => get<{ items: AiToolTemplateSummary[]; categories: string[] }>('/tool-templates');
export const fetchToolTemplate = (key: string) => get<AiToolTemplateDetail>(`/tool-templates/${enc(key)}`);
export const validateToolTemplate = (definition: unknown) =>
  send<{ ok: boolean; errors: string[] }>('post', '/tool-templates/validate', { definition });
export const createToolTemplate = (body: AiToolTemplateInput, reason: string) =>
  send<AiToolTemplateDetail>('post', '/tool-templates', { ...body, reason, confirm: true });
export const reviseToolTemplate = (key: string, body: AiToolTemplateInput, reason: string) =>
  send<AiToolTemplateDetail>('put', `/tool-templates/${enc(key)}`, { ...body, reason, confirm: true });
export const retireToolTemplate = (key: string, reason: string) =>
  send<AiToolTemplateDetail>('post', `/tool-templates/${enc(key)}/retire`, { reason, confirm: true });
export const restoreToolTemplate = (key: string, reason: string) =>
  send<AiToolTemplateDetail>('post', `/tool-templates/${enc(key)}/restore`, { reason, confirm: true });
export const resetToolTemplateBuiltin = (key: string, reason: string) =>
  send<AiToolTemplateDetail>('post', `/tool-templates/${enc(key)}/reset-builtin`, { reason, confirm: true });

export interface AiToolBindRuleRow {
  id: number;
  keywords: string[];
  template_key: string;
  template_name: string | null;
  template_available: boolean;
  template_issue: string | null;
  /** null = 默认图片字段 */
  field_types: string[] | null;
  priority: number;
  is_active: boolean;
  note: string | null;
  updated_at: string | null;
}

export interface AiToolBindRuleListing {
  /** constant = 表里没有规则，正在用代码内置规则 */
  source: 'db' | 'constant';
  items: AiToolBindRuleRow[];
  constant_rules: { keywords: string[]; template: string }[];
  default_field_types: string[];
  templates: { key: string; name: string }[];
}

export interface AiToolBindRuleInput {
  keywords: string[] | string;
  template_key: string;
  field_types?: string[] | string | null;
  priority?: number;
  is_active?: boolean;
  note?: string | null;
}

export interface AiToolBindRuleHit {
  rule_id: number | null;
  priority: number | null;
  keyword: string;
  template_key: string;
  field_types: string[];
}

export interface AiToolBindPreview {
  form_name: string;
  source: 'db' | 'constant';
  matched: AiToolBindRuleHit | null;
  tool: { template_key: string; name: string; will_bind: boolean; skip_reason: string | null; host_field: string } | null;
  /** 也命中、但被前面规则挡住的 */
  shadowed: AiToolBindRuleHit[];
}

export const fetchToolBindRules = () => get<AiToolBindRuleListing>('/bind-rules');
export const previewToolBindRule = (formName: string) => send<AiToolBindPreview>('post', '/bind-rules/preview', { form_name: formName });
export const createToolBindRule = (body: AiToolBindRuleInput, reason: string) =>
  send<AiToolBindRuleRow>('post', '/bind-rules', { ...body, reason, confirm: true });
export const updateToolBindRule = (id: number, body: Partial<AiToolBindRuleInput>, reason: string) =>
  send<AiToolBindRuleRow>('put', `/bind-rules/${id}`, { ...body, reason, confirm: true });
export const deleteToolBindRule = (id: number, reason: string) =>
  send<{ deleted: boolean; remaining: number }>('delete', `/bind-rules/${id}`, { reason, confirm: true });

/** 422 时后端放在 data.errors 里的逐项错误（设置项：键 → 错误；模板 / 规则：错误列表） */
export function contentErrorDetails(e: unknown): Record<string, string> | string[] | null {
  const errors = (e as { response?: { data?: { data?: { errors?: unknown } } } })?.response?.data?.data?.errors;
  if (Array.isArray(errors)) return errors.map(String);
  if (errors && typeof errors === 'object') return errors as Record<string, string>;
  return null;
}
