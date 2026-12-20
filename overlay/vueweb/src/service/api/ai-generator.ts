import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';
import { handleQuotaError, notifyQuotaChanged } from './ai-quota';

/**
 * AI 系统生成器。
 *
 * 网关把 /api/v1/ai-generator/* 透传给 ai-service，只有导入相关的三个路由由网关
 * 自己执行（落库需要租户上下文）。两类路由在前端看起来一样，都走这里。
 *
 * 响应统一是 { data: ... }，所以这里一律返回 res.data.data；失败时 axios 抛错，
 * 由调用方用 resolveAiError 取出后端给的中文提示。
 */

export type AiStage =
  | 'intent'
  | 'clarify'
  | 'outline'
  | 'fields'
  | 'relations'
  | 'artifacts'
  | 'precheck'
  | 'import'
  | 'done';

export type AiSessionStatus =
  | 'active'
  | 'generating'
  | 'awaiting_confirmation'
  | 'importing'
  | 'completed'
  | 'failed'
  | 'abandoned';

/**
 * 栏目类型。
 *
 * dashboard / aggregate 不是向导里能选的类型：它们由产物阶段按生成出来的报表
 * 自动补上（一个驾驶舱 + 每张报表一个报表页），所以只出现在工作台的目录树里。
 */
export type AiColumnNodeType = 'group' | 'form' | 'flow_form' | 'dashboard' | 'aggregate';

export interface AiTokenUsage {
  prompt_tokens: number;
  completion_tokens: number;
  total_tokens: number;
  cached_tokens: number;
  calls: number;
}

export interface AiSession {
  id: number;
  title: string | null;
  intent_text: string;
  domain: string | null;
  stage: AiStage;
  stage_label: string;
  stage_index: number;
  stage_total: number;
  status: AiSessionStatus;
  is_busy: boolean;
  awaiting_confirmation: boolean;
  last_error: string | null;
  token_usage: AiTokenUsage;
  confirmed_stage_at: string | null;
  created_at: string | null;
  updated_at: string | null;
}

export interface AiSessionSummary {
  id: number;
  title: string | null;
  domain: string | null;
  stage: AiStage;
  stage_label: string;
  status: AiSessionStatus;
  total_tokens: number;
  updated_at: string | null;
}

export interface AiMessage {
  id: number;
  stage: AiStage;
  role: 'user' | 'assistant' | 'system';
  content: string;
  repair_round: number;
  created_at: string | null;
}

// ---------- 阶段 1-2 需求确认 ----------

export interface AiModule {
  key: string;
  name: string;
  description: string;
  recommended: boolean;
  needsApproval: boolean;
  needsPrint: boolean;
  selected: boolean;
}

export interface AiQuestionOption {
  key: string;
  label: string;
  recommended: boolean;
}

export interface AiQuestion {
  key: string;
  title: string;
  type: 'single' | 'multiple';
  required: boolean;
  options: AiQuestionOption[];
  /** 专家为什么问这一题。只有专家会给，向导那条流程始终是空的 */
  why?: string;
  /** 需求复核追加的追问题（工作台） */
  follow_up?: boolean;
  round?: number;
}

export interface AiClarifyView {
  domain: string | null;
  app: { name: string };
  summary: string;
  modules: AiModule[];
  questions: AiQuestion[];
  /** 答案值是选项 key；工作台里用户自己填的做法是 `custom:<文本>` */
  answers: Record<string, string[]>;
  selected_module_keys: string[];
  /** 工作台：还没答的追问题 key。非空时只显示这几道题，不再让用户重选模块 */
  follow_up_keys?: string[];
}

// ---------- 阶段 3 目录树 ----------

export interface AiColumn {
  key: string;
  name: string;
  node_type: AiColumnNodeType;
  parent_key?: string | null;
  module?: string | null;
  purpose?: string | null;
  needs_print?: boolean;
}

export interface AiOutlineView {
  app: { name: string };
  columns: AiColumn[];
  counts: {
    total: number;
    groups: number;
    forms: number;
    flow_forms: number;
    print_wanted: number;
  };
  notes: AiNote[];
}

/** 生成过程中被纠正或丢弃的内容，不是错误，但要让用户看见 */
export interface AiNote {
  level?: 'error' | 'warning';
  code: string;
  message: string;
  path?: string | null;
}

// ---------- 阶段 4-5 字段与关联 ----------

export interface AiFormSummary {
  column_key: string;
  name: string;
  node_type: AiColumnNodeType;
  title: string;
  field_count: number;
  subfield_count: number;
  relation_count: number;
  generated: boolean;
  error: string | null;
}

export interface AiFieldsView {
  forms: AiFormSummary[];
  counts: { total: number; generated: number; failed: number };
}

/** 平台表单定义里的字段。specialSettings 各控件不同，保持宽松 */
export interface AiField {
  id: string;
  code: string;
  label: string;
  type: string;
  order: number;
  parentId: string | null;
  required?: boolean;
  specialSettings?: Record<string, unknown>;
  [key: string]: unknown;
}

export interface AiFormDocument {
  formSchema: Record<string, unknown>;
  fieldSchema: AiField[];
  runtimeState?: Record<string, unknown>;
}

export interface AiFormView {
  column_key: string;
  name: string;
  node_type: AiColumnNodeType;
  document: AiFormDocument | null;
}

export interface AiRelation {
  from_form_key: string;
  from_field_code: string;
  from_field_id: string;
  to_form_key: string;
  display_fields: string[];
  mapping_count: number;
}

export interface AiRelationsView {
  relations: AiRelation[];
  notes: AiNote[];
}

// ---------- 阶段 6 产物 ----------

export interface AiPatternOption {
  code: string;
  name: string;
  description: string;
}

export interface AiApprovalFlowSummary {
  column_key: string;
  form_name: string;
  pattern_code: string;
  params: Record<string, unknown>;
  node_count: number;
  revoke_rule: string;
  flow: { nodes: unknown[]; settings?: Record<string, unknown> };
}

export interface AiPrintTemplateSummary {
  column_key: string;
  form_name: string;
  pattern_code: string;
  name: string;
  is_default: boolean;
  params: Record<string, unknown>;
  row_count: number;
  col_count: number;
  paper: Record<string, unknown> | null;
  has_subform: boolean;
}

export interface AiArtifactsView {
  approval_flows: AiApprovalFlowSummary[];
  print_templates: AiPrintTemplateSummary[];
  notes: AiNote[];
  counts: { approval_flows: number; print_templates: number; flow_forms: number };
}

/** 键名与后端 AiPattern::KIND_* 常量一致 */
export interface AiPatternMenus {
  approval_flow: AiPatternOption[];
  print_template: AiPatternOption[];
}

export interface AiArtifactsUpdateInput {
  approval_flows: Array<{
    columnKey: string;
    patternCode: string;
    params?: Record<string, unknown>;
  }>;
  print_templates: Array<{
    columnKey: string;
    patternCode: string;
    name?: string;
    params?: Record<string, unknown>;
  }>;
  confirm?: boolean;
}

// ---------- 阶段 7 校验 ----------

export type AiPrecheckCategory = 'outline' | 'field' | 'relation' | 'approval' | 'print' | 'data_flow';

export interface AiPrecheckIssue {
  level: 'error' | 'warning';
  category: AiPrecheckCategory;
  code: string;
  message: string;
  /** 后端会把空值整个剔掉，所以这两个字段可能不存在 */
  suggestion?: string;
  /** 可点击定位：告诉前端跳到哪个阶段的哪个对象 */
  locator?: {
    stage?: AiStage;
    column_key?: string;
    field_id?: string;
    field_code?: string;
    template_index?: number;
    /** approval_flow / print_template / data_flow / dashboard：该到哪个页签改 */
    artifact_kind?: string;
    artifact_index?: number;
    [key: string]: unknown;
  } | null;
}

export interface AiPrecheckView {
  ran: boolean;
  passed: boolean;
  issues: AiPrecheckIssue[];
  summary: {
    errors: number;
    warnings: number;
    by_category: Record<string, { errors: number; warnings: number }>;
  };
  stats: Record<string, number>;
}

// ---------- 阶段 8 导入 ----------

export interface AiImportStep {
  key: 'app' | 'columns' | 'definitions' | 'prints' | 'flows';
  label: string;
  total: number;
  done: number;
  skipped: number;
  status: 'pending' | 'running' | 'done' | 'skipped' | 'failed';
}

export interface AiImportError {
  step: string;
  object_key: string;
  message: string;
  http_status: number;
  remote_code: string | null;
}

export interface AiImportRun {
  id: number;
  status: 'pending' | 'running' | 'failed' | 'succeeded' | 'partially_succeeded' | 'rolled_back';
  resumable: boolean;
  finished: boolean;
  attempt: number;
  system_app_id: number | null;
  total: number;
  done: number;
  percent: number;
  current_step: string | null;
  steps: AiImportStep[];
  errors: AiImportError[];
  started_at: string | null;
  finished_at: string | null;
}

export interface AiImportStatus {
  session: AiSession;
  run: AiImportRun | null;
}

// ---------- 请求基建 ----------

function aiHeaders(): Record<string, string> {
  const headers: Record<string, string> = { 'Content-Type': 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) headers.Authorization = Authorization;
  return headers;
}

function aiUrl(path: string) {
  return `${getServiceBaseURL()}/api/v1/ai-generator${path}`;
}

async function get<T>(path: string, params?: Record<string, unknown>): Promise<T> {
  const res = await axios.get<{ data: T }>(aiUrl(path), { headers: aiHeaders(), params });
  return res.data.data;
}

/**
 * 写请求统一过一遍额度：409 AI_QUOTA_EXCEEDED / 403 AI_NOT_IN_PLAN 弹「去套餐中心」后原样抛出，
 * 调用方照常 catch → toast（resolveAiError 给出的就是后端那句话）；成功的写请求大多会消耗额度，广播让徽章刷新。
 */
async function post<T>(path: string, body?: Record<string, unknown>): Promise<T> {
  try {
    const res = await axios.post<{ data: T }>(aiUrl(path), body ?? {}, { headers: aiHeaders() });
    notifyQuotaChanged();
    return res.data.data;
  } catch (error) {
    handleQuotaError(error);
    throw error;
  }
}

async function put<T>(path: string, body: Record<string, unknown>): Promise<T> {
  try {
    const res = await axios.put<{ data: T }>(aiUrl(path), body, { headers: aiHeaders() });
    return res.data.data;
  } catch (error) {
    handleQuotaError(error);
    throw error;
  }
}

/**
 * 从失败的请求里取出给用户看的那句话。
 *
 * 后端的业务拒绝（阶段不对、校验没过、模型输出不合法）都带 message，
 * 直接用它比「请求失败」有用得多。
 */
export function resolveAiError(error: unknown, fallback = '操作失败，请稍后重试'): string {
  if (axios.isAxiosError(error)) {
    const data = error.response?.data as
      | { message?: string; errors?: Record<string, string[]> }
      | undefined;
    const firstValidation = data?.errors ? Object.values(data.errors)[0]?.[0] : undefined;
    if (!error.response) return '网络不通，请检查网络后再试';
    // 「Server Error」「Request failed with status code 500」这类英文不能直接给用户看
    const text = data?.message || firstValidation || '';
    return /\p{Script=Han}/u.test(text) ? text : fallback;
  }
  if (error instanceof Error && error.message) return error.message;
  return fallback;
}

// ---------- 会话 ----------

export function fetchAiSessions(params?: { status?: string; per_page?: number }) {
  return get<AiSessionSummary[]>('/sessions', params);
}

export function createAiSession(intentText: string) {
  return post<AiSession>('/sessions', { intent_text: intentText });
}

export function fetchAiSession(sessionId: number) {
  return get<AiSession & { latest_blueprint: unknown }>(`/sessions/${sessionId}`);
}

export function abandonAiSession(sessionId: number) {
  return axios.delete(aiUrl(`/sessions/${sessionId}`), { headers: aiHeaders() });
}

export function fetchAiMessages(sessionId: number, params?: { stage?: AiStage; role?: string }) {
  return get<AiMessage[]>(`/sessions/${sessionId}/messages`, params);
}

/** 确认当前阶段，推进到下一阶段 */
export function confirmAiStage(sessionId: number) {
  return post<AiSession>(`/sessions/${sessionId}/confirm`);
}

// ---------- 阶段 1-2 ----------

export function fetchAiClarify(sessionId: number) {
  return get<{ session: AiSession; clarify: AiClarifyView }>(`/sessions/${sessionId}/clarify`);
}

export function generateAiClarify(sessionId: number, supplement?: string) {
  return post<{ session: AiSession; version: number; clarify: AiClarifyView }>(
    `/sessions/${sessionId}/clarify`,
    supplement ? { supplement } : {},
  );
}

export function submitAiClarifyAnswers(
  sessionId: number,
  input: { selected_module_keys: string[]; answers?: Record<string, string[]>; confirm?: boolean },
) {
  return post<{ session: AiSession; version: number; clarify: AiClarifyView }>(
    `/sessions/${sessionId}/clarify/answers`,
    input as unknown as Record<string, unknown>,
  );
}

// ---------- 阶段 3 ----------

export function fetchAiOutline(sessionId: number) {
  return get<{ session: AiSession; outline: AiOutlineView }>(`/sessions/${sessionId}/outline`);
}

export function generateAiOutline(sessionId: number) {
  return post<{ session: AiSession; version: number; outline: AiOutlineView }>(
    `/sessions/${sessionId}/outline`,
  );
}

export function updateAiOutline(
  sessionId: number,
  input: { columns: AiColumn[]; app_name?: string; confirm?: boolean },
) {
  return put<{ session: AiSession; version: number; outline: AiOutlineView }>(
    `/sessions/${sessionId}/outline`,
    input as unknown as Record<string, unknown>,
  );
}

// ---------- 阶段 4-5 ----------

export function fetchAiFields(sessionId: number) {
  return get<{ session: AiSession; fields: AiFieldsView }>(`/sessions/${sessionId}/fields`);
}

/** columnKeys 为空表示全部重新生成；传子集用于只重跑失败的那几张表单 */
export function generateAiFields(sessionId: number, columnKeys?: string[]) {
  return post<{ session: AiSession; version: number; fields: AiFieldsView }>(
    `/sessions/${sessionId}/fields`,
    columnKeys?.length ? { column_keys: columnKeys } : {},
  );
}

export function fetchAiForm(sessionId: number, columnKey: string) {
  return get<AiFormView>(`/sessions/${sessionId}/fields/${encodeURIComponent(columnKey)}`);
}

export function updateAiForm(
  sessionId: number,
  columnKey: string,
  input: { fields: AiField[]; title?: string; confirm?: boolean },
) {
  return put<{ session: AiSession; version: number; form: AiFormView }>(
    `/sessions/${sessionId}/fields/${encodeURIComponent(columnKey)}`,
    input as unknown as Record<string, unknown>,
  );
}

export function confirmAiFields(sessionId: number) {
  return post<AiSession>(`/sessions/${sessionId}/fields/confirm`);
}

/** 解析跨表单关联。不调模型，是一道纯查表的活 */
export function resolveAiRelations(sessionId: number) {
  return post<{ session: AiSession; version: number; relations: AiRelationsView }>(
    `/sessions/${sessionId}/relations`,
  );
}

// ---------- 阶段 6 ----------

export function fetchAiArtifacts(sessionId: number) {
  return get<{ session: AiSession; artifacts: AiArtifactsView; patterns: AiPatternMenus }>(
    `/sessions/${sessionId}/artifacts`,
  );
}

export function generateAiArtifacts(sessionId: number) {
  return post<{ session: AiSession; version: number; artifacts: AiArtifactsView }>(
    `/sessions/${sessionId}/artifacts`,
  );
}

export function updateAiArtifacts(sessionId: number, input: AiArtifactsUpdateInput) {
  return put<{ session: AiSession; version: number; artifacts: AiArtifactsView }>(
    `/sessions/${sessionId}/artifacts`,
    input as unknown as Record<string, unknown>,
  );
}

export function confirmAiArtifacts(sessionId: number) {
  return post<AiSession>(`/sessions/${sessionId}/artifacts/confirm`);
}

/** 单份打印模板的完整 TemplateData，预览时才拉 */
export function fetchAiPrintTemplate(sessionId: number, index: number) {
  return get<{ name: string; data: Record<string, unknown> }>(
    `/sessions/${sessionId}/artifacts/print/${index}`,
  );
}

// ---------- 阶段 7 ----------

export function fetchAiPrecheck(sessionId: number) {
  return get<{ session: AiSession; precheck: AiPrecheckView }>(`/sessions/${sessionId}/precheck`);
}

export function runAiPrecheck(sessionId: number) {
  return post<{ session: AiSession; version: number; precheck: AiPrecheckView }>(
    `/sessions/${sessionId}/precheck`,
  );
}

export function confirmAiPrecheck(sessionId: number) {
  return post<AiSession>(`/sessions/${sessionId}/precheck/confirm`);
}

// ---------- 阶段 8 ----------

/**
 * 开始（或续传）导入。
 *
 * 这个请求由网关同步执行整趟落库，一个十来张表单的系统要几十秒，
 * 所以单独放宽超时；期间的进度通过轮询 fetchAiImportStatus 拿。
 */
export function startAiImport(sessionId: number, options?: { skip_flows?: boolean }) {
  return axios
    .post<{
      data: { run: AiImportRun; session: AiSession };
    }>(aiUrl(`/sessions/${sessionId}/import`), options ?? {}, {
      headers: aiHeaders(),
      timeout: 10 * 60 * 1000,
    })
    .then((res) => res.data.data);
}

export function fetchAiImportStatus(sessionId: number) {
  return get<AiImportStatus>(`/sessions/${sessionId}/import`);
}

/** 放弃：逆序补偿删除已经建出来的对象 */
export function abandonAiImport(sessionId: number) {
  return axios
    .post<{
      data: { run: AiImportRun; session: AiSession };
    }>(
      aiUrl(`/sessions/${sessionId}/import/abandon`),
      {},
      { headers: aiHeaders(), timeout: 5 * 60 * 1000 },
    )
    .then((res) => res.data.data);
}

export interface AiFieldTypeMeta {
  type: string;
  label: string;
  span: number;
  group: string;
  supports_options: boolean;
  data_bearing: boolean;
}

export interface AiStageMeta {
  value: AiStage;
  label: string;
  index: number;
  requires_confirmation: boolean;
}

/**
 * 元数据：阶段清单 + 字段类型词表 + DeepSeek 是否已配置。
 *
 * 字段类型从服务端取，而不是前端再抄一份 22 个类型的清单 ——
 * 抄一份就一定会和后端的白名单慢慢走偏。
 */
export interface AiGeneratorMeta {
  deepseek_configured: boolean;
  stages: AiStageMeta[];
  field_types: AiFieldTypeMeta[];
}

export function fetchAiGeneratorMeta() {
  return get<AiGeneratorMeta>('/meta');
}

let metaCache: Promise<AiGeneratorMeta> | null = null;

/**
 * 元数据在一次会话里不会变，缓存住。
 *
 * 失败时清掉缓存，否则一次网络抖动会让这一页此后再也拿不到字段类型词表。
 */
export function fetchAiGeneratorMetaCached() {
  if (!metaCache) {
    metaCache = fetchAiGeneratorMeta().catch((error) => {
      metaCache = null;
      throw error;
    });
  }

  return metaCache;
}

export function fetchAiFieldTypesCached() {
  return fetchAiGeneratorMetaCached().then((meta) => meta.field_types);
}
