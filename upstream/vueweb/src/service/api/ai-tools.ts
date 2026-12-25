import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';
import { type ExtMeta, extName, syncExtFromMeta } from '@/utils/ext-name';

/**
 * AI 小工具（ai-service /tools*，网关 /api/v1/ai-generator 透传）。
 *
 * 工具 = 入参 + 出参 + 处理逻辑，企业自己搭或从内置模板复制；挂到表单字段上（specialSettings.aiBindings）运行。
 * 使用面（填表时点「识别」）任何登录成员可调；搭建面需要 AI 工作台 editor 以上。
 */

export type AiParamType =
  | 'text'
  | 'long_text'
  | 'number'
  | 'date'
  | 'datetime'
  | 'boolean'
  | 'enum'
  | 'multi_enum'
  | 'image'
  | 'images'
  | 'file'
  | 'files'
  | 'table'
  | 'record'
  | 'member'
  | 'department'
  | 'json';

export interface AiParamSpec {
  key: string;
  label: string;
  type: AiParamType;
  required?: boolean;
  description?: string;
  enum?: string[];
  item?: AiParamSpec[];
  default?: unknown;
  /**
   * 判断类出参（业务方案 §4.3 L3/L4）：定级、定性、是否合格。
   * enum / multi_enum / boolean 后端强制为 true；文本类出参创建者可手动标。对照卡默认不勾、不允许直接写入。
   */
  judgement?: boolean;
  /** 仅前端：动态出参时记住来源字段 */
  target_field_id?: string;
}

/** 出参是否判断类：以后端标记为准，没有标记时按类型兜底（旧版本定义） */
export function isJudgementParam(spec: Pick<AiParamSpec, 'type' | 'judgement'>): boolean {
  return spec.judgement === true || spec.type === 'enum' || spec.type === 'multi_enum' || spec.type === 'boolean';
}

/** hazard = 隐患识别：调专用的隐患识别服务，输入输出固定 */
export type AiToolMode = 'prompt' | 'ocr' | 'workflow' | 'hazard';
export type AiModelTier = 'auto' | 'fast' | 'thinking' | 'vision';

// ---------- 工作流（logic.mode = workflow） ----------

export type AiWfNodeType = 'start' | 'llm' | 'ocr' | 'knowledge' | 'condition' | 'transform' | 'end';

/** 值从哪来：上游变量「节点id.变量名」、固定值、今天 ± N 天 */
export type AiWfOperand = string | { const: unknown } | { today: number };

export type AiWfCompareOp = 'eq' | 'ne' | 'gt' | 'gte' | 'lt' | 'lte' | 'contains' | 'not_contains' | 'in' | 'not_in' | 'empty' | 'not_empty';

export interface AiWfCondition {
  left: AiWfOperand | null;
  op: AiWfCompareOp;
  right?: AiWfOperand | null;
}

export interface AiWfGroup {
  match: 'all' | 'any';
  conditions: AiWfCondition[];
}

export interface AiWfBranch extends AiWfGroup {
  id: string;
  name: string;
}

export type AiWfAssignOp = 'value' | 'text' | 'math' | 'date_add' | 'date_diff' | 'count' | 'pick' | 'coalesce' | 'case';

/** 变量处理节点里的一个变量；各算法用到的字段不同，没用到的不存 */
export interface AiWfAssign {
  key: string;
  label: string;
  op: AiWfAssignOp;
  type?: 'text' | 'long_text' | 'number' | 'date' | 'datetime' | 'boolean' | null;
  value?: AiWfOperand | null;
  template?: string;
  left?: AiWfOperand | null;
  operator?: '+' | '-' | '*' | '/';
  right?: AiWfOperand | null;
  digits?: number | null;
  date?: AiWfOperand | null;
  days?: AiWfOperand | null;
  from?: AiWfOperand | null;
  to?: AiWfOperand | null;
  list?: AiWfOperand | null;
  index?: number;
  field?: string | null;
  values?: (AiWfOperand | null)[];
  cases?: (AiWfGroup & { then: AiWfOperand | null })[];
  else?: AiWfOperand | null;
}

/** 大模型节点的配置：就是一份单步处理的 logic，外加「参考资料来自哪些知识检索节点」 */
export interface AiWfLlmConfig {
  system?: string;
  template?: string;
  examples?: { inputs: Record<string, unknown>; outputs: Record<string, unknown> }[];
  knowledge?: { name: string; text: string }[];
  model_tier?: AiModelTier;
  temperature?: number | null;
  knowledge_refs?: number[];
  knowledge_from?: string[];
}

export interface AiWfNode {
  id: string;
  type: AiWfNodeType;
  name: string;
  pos: [number, number];
  /** llm：从上游取哪些变量、在任务说明里叫什么 */
  inputs?: { key: string; from: string; label?: string }[];
  /** llm：AiWfLlmConfig；ocr：{ ocr_template, image }；knowledge：{ knowledge_refs } */
  config?: AiWfLlmConfig & { ocr_template?: string; image?: string };
  /** llm：自己定义的输出项；end：工具的每个输出 → 按顺序排的来源（取第一个有值的） */
  outputs?: AiParamSpec[] | Record<string, (AiWfOperand | null)[]>;
  branches?: AiWfBranch[];
  assigns?: AiWfAssign[];
}

export interface AiWfEdge {
  from: string;
  to: string;
  /** 只有从条件判断节点出来的线才有：分支 id 或 else */
  port?: string;
}

export interface AiWorkflow {
  nodes: AiWfNode[];
  edges: AiWfEdge[];
}

/** 工作流一次运行里一个节点的执行记录 */
export interface AiToolRunStep {
  seq: number;
  node_id: string;
  node_type: AiWfNodeType;
  node_name: string;
  status: 'running' | 'succeeded' | 'failed' | 'skipped';
  model: string | null;
  points: number;
  duration_ms: number;
  /** 这一步用到的输入（名称 → 截断后的文字） */
  inputs: Record<string, string>;
  /**
   * llm / ocr / transform：values（变量名 → 值）；llm 另有 confidence / evidence / notes / warnings；
   * transform 另有 explain（变量名 → 怎么算的）；condition：branch / branch_name / explain[]；knowledge：names[]
   */
  outputs: {
    values?: Record<string, unknown>;
    confidence?: Record<string, number>;
    evidence?: Record<string, string>;
    explain?: Record<string, string> | { branch: string; matched: boolean; why: string }[];
    notes?: string;
    warnings?: string[];
    branch?: string;
    branch_name?: string;
    names?: string[];
  };
  error: string | null;
}

export interface AiToolLogic {
  mode: AiToolMode;
  /** mode = workflow 时只有这一项有用 */
  workflow?: AiWorkflow;
  system?: string;
  template?: string;
  examples?: { inputs: Record<string, unknown>; outputs: Record<string, unknown> }[];
  knowledge?: { name: string; text: string }[];
  model_tier?: AiModelTier;
  temperature?: number | null;
  ocr_template?: string | null;
  /** 引用的企业专家库 id（运行时按企业隔离取已编译知识；最多 5 个） */
  knowledge_refs?: number[];
}

export interface AiToolDefinition {
  inputs: AiParamSpec[];
  outputs: AiParamSpec[];
  logic: AiToolLogic;
  dynamic_outputs?: boolean;
  /** 涉及姓名、证件号等个人信息：运行前要求企业已授权「个人信息处理」 */
  personal_data?: boolean;
}

export type AiToolStatus = 'draft' | 'published' | 'disabled';
export type AiToolVisibility = 'private' | 'company' | 'platform';
export type AiToolCategory = 'recognize' | 'extract' | 'classify' | 'generate' | 'check' | 'custom';

export const AI_TOOL_CATEGORY_LABELS: Record<AiToolCategory, string> = {
  recognize: '识别',
  extract: '提取',
  classify: '分类判断',
  generate: '生成',
  check: '检查',
  custom: '其它',
};

export interface AiToolStats {
  runs: number;
  succeeded: number;
  success_rate: number | null;
  accept_rate: number | null;
  points: number;
  avg_ms: number | null;
}

export interface AiTool {
  id: number;
  key: string;
  name: string;
  description: string;
  icon: string;
  category: AiToolCategory;
  visibility: AiToolVisibility;
  status: AiToolStatus;
  version: number;
  source: 'builtin' | 'custom' | 'market' | 'ai' | 'form';
  source_key: string | null;
  created_by: number | null;
  updated_by: number | null;
  created_at: string | null;
  updated_at: string | null;
  /** 已发布版本的定义；未发布为 null */
  definition: AiToolDefinition | null;
  inputs: AiParamSpec[];
  outputs: AiParamSpec[];
  dynamic_outputs: boolean;
  mode: AiToolMode;
  /** 已发布版本含判断类出参：挂载时默认锁定版本（业务方案 §7.4） */
  has_judgement?: boolean;
  personal_data?: boolean;
  /** 搭建面才有 */
  draft?: AiToolDefinition;
  draft_dirty?: boolean;
  /** 详情 / 保存 / 发布的返回里才有 */
  stats?: AiToolStats;
  /** 列表（搭建面）带的正式运行次数 */
  run_count?: number;
  /** 总开关开着才有：当前草稿试成功过没有。ok = false 时发布会被后台拦（never 从没试过 / changed 试过又改了） */
  trial?: { required: boolean; ok: boolean; reason: 'never' | 'changed' | null } | null;
  /** 列表带的使用情况；哪一项没有数据就是 null，页面写「暂时没有」，不估 */
  usage?: {
    forms: number | null;
    steps: number | null;
    month_runs: number | null;
    month_ok: number | null;
  } | null;
}

export interface AiToolTemplate {
  key: string;
  name: string;
  description: string;
  icon: string;
  category: AiToolCategory;
  level: string;
  scenes: string[];
  inputs: Pick<AiParamSpec, 'key' | 'label' | 'type' | 'required'>[];
  outputs: Pick<AiParamSpec, 'key' | 'label' | 'type'>[];
  dynamic_outputs: boolean;
  mode: AiToolMode;
  needs_ocr: boolean;
}

export interface AiToolsMeta {
  param_types: { value: AiParamType; label: string; output_ok: boolean }[];
  categories: AiToolCategory[];
  model_tiers: AiModelTier[];
  ocr_templates: { key: string; label: string; outputs: { key: string; label: string; type: AiParamType }[] }[];
  ocr_available: boolean;
  vision_available: boolean;
  ocr_points: number;
  /** 隐患识别服务配了没有、一次识别记几个点 */
  hazard_available?: boolean;
  hazard_points?: number;
  /** 工作流处理方式：节点种类、条件 / 变量处理支持的算法、上限 */
  workflow?: {
    node_types: { value: AiWfNodeType; label: string }[];
    compare_ops: { value: AiWfCompareOp; label: string; unary: boolean }[];
    assign_ops: { value: AiWfAssignOp; label: string }[];
    assign_types: string[];
    limits: { nodes: number; llm: number; branches: number; assigns: number; sources: number; seconds: number };
    async: boolean;
  };
  can_build?: boolean;
  /** 列表接口附带：企业外部 AI 授权状态（任何成员可见） */
  consent?: AiConsentState;
  can_grant_consent?: boolean;
  /** 搭建面：按来源（builtin / custom / ai / form）看工具数与采纳率 */
  source_stats?: Record<string, { tools: number; runs: number; accept_rate: number | null }>;
  /** 扩展中心的开关和叫法；旧后台没有，按关着处理 */
  ext?: ExtMeta;
}

/** 企业外部 AI 五项授权（业务方案 §7.2） */
export interface AiConsentState {
  company_id: number;
  exists: boolean;
  default_allow: boolean;
  allow_external_ai: boolean;
  allow_images: boolean;
  allow_files: boolean;
  allow_personal_data: boolean;
  providers: string[];
  terms_acknowledged: boolean;
  granted_by: number | null;
  granted_at: string | null;
  updated_by: number | null;
  updated_at: string | null;
}

export interface AiConsentMeta {
  can_grant: boolean;
  providers: { key: string; label: string }[];
  terms: string[];
  labels: Record<string, string>;
  current_providers: string[];
}

/** 识别结果每一项的检查结论（总开关开着、证照识别才有）；没有就照旧看 confidence */
export type AiToolCheckLevel = 'ok' | 'unknown' | 'review' | 'missing';

export interface AiToolCheck {
  level: AiToolCheckLevel;
  text: string;
}

export interface AiToolRunResult {
  run_id: number;
  tool_id: number;
  tool_version: number;
  outputs: Record<string, unknown>;
  /** 服务没给把握度的是 null */
  confidence: Record<string, number | null>;
  checks?: Record<string, AiToolCheck>;
  /** 出参 key → 原文依据 / 引用的资料名 */
  evidence?: Record<string, string>;
  /** 本次喂给模型的企业参考资料（来源追溯） */
  sources?: { name: string; source: string }[];
  warnings: string[];
  notes: string;
  model: string;
  points: number;
  duration_ms: number;
  repair_rounds: number;
  /** 出参 key → 是否判断类（由工具定义决定） */
  judgement?: Record<string, boolean>;
  /** 含判断类出参：整次结果必须经对照卡，「直接写入」失效（服务端口径） */
  must_confirm?: boolean;
  /** 工作流：出参 key → 这个值出自哪个节点、怎么来的（llm 模型 / ocr 证照识别 / rule 规则 / input 填表人 / knowledge 资料） */
  origins?: Record<string, { node: string; name: string; kind: 'llm' | 'ocr' | 'rule' | 'input' | 'knowledge' }>;
  /** 工作流：每个节点的执行记录；单步处理没有 */
  steps?: AiToolRunStep[];
}

/** 工作流运行中的进度（轮询到的运行记录） */
export interface AiToolRunProgress {
  run_id: number;
  status: AiToolRun['status'];
  steps: AiToolRunStep[];
  steps_total: number;
}

export interface AiToolRunOptions {
  /** 工作流是异步跑的：每轮询到一次就回调一次，用来画「第几步 / 共几步」 */
  onProgress?: (progress: AiToolRunProgress) => void;
}

/** 从表单反推时送给后端的字段（ParamSpec 形态 + 目标字段 id） */
export interface AiFormFieldHint {
  key: string;
  label: string;
  type: AiParamType;
  enum?: string[];
  description?: string;
  item?: AiFormFieldHint[];
  target_field_id?: string;
}

/** AI 生成 / 对话修改 小工具定义的返回（不落库，前端拿去填搭建器） */
export interface AiToolDraftResult {
  tool: { name: string; description: string; icon: string; category: AiToolCategory };
  definition: AiToolDefinition;
  summary: string;
  /** 模型第一版没通过校验、回灌修了一次 */
  repaired: boolean;
  model: string;
  /** refine 才有：相对修改前定义的人话变更清单 */
  changes?: string[];
  /** 从表单反推才有：原样回传，用来在发布后自动生成绑定 */
  form_fields?: AiFormFieldHint[];
}

export interface AiToolRun {
  id: number;
  tool_id: number;
  tool_version: number;
  kind: 'test' | 'run' | 'batch';
  /** queued：工作流已受理、等后台接手 */
  status: 'queued' | 'running' | 'succeeded' | 'failed';
  user_id: number | null;
  context: Record<string, unknown> | null;
  inputs_digest: string | null;
  outputs: { outputs?: Record<string, unknown>; confidence?: Record<string, number>; warnings?: string[]; notes?: string; node_test?: string } | null;
  accepted: boolean | null;
  model: string | null;
  points: number;
  duration_ms: number;
  error: string | null;
  error_code?: string | null;
  mode?: AiToolMode;
  steps_total?: number;
  created_at: string | null;
  /** 只有查单条（GET /runs/{id}）才带：工作流的步骤；跑完后的完整结果 */
  steps?: AiToolRunStep[];
  result?: AiToolRunResult;
}

export interface AiToolVersionMeta {
  version: number;
  note: string | null;
  published_by: number | null;
  published_at: string | null;
}

export interface AiToolResolved {
  tool_id: number;
  available: boolean;
  reason: 'not_found' | 'not_visible' | 'disabled' | 'not_published' | 'version_missing' | null;
  tool: AiTool | null;
  version: number | null;
  current_version?: number;
  definition: AiToolDefinition | null;
  /** 每次大约几点，显示在按钮旁边 */
  price?: { points: number | null; text: string } | null;
}

export interface AiToolErrorBody {
  code: string;
  message: string;
  retryable?: boolean;
  errors?: string[];
  reason?: string;
  /** TOOL_CONSENT_REQUIRED：缺哪几项授权（EXT_CONSENT_REQUIRED 带名称） */
  missing?: (string | { key: string; label: string })[];
  provider?: string;
  /** 工作流里几个节点要用到的外部服务 */
  providers?: string[];
  /** TOOL_JUDGEMENT_UNCONFIRMED */
  blocked_keys?: string[];
}

/** 是不是「企业未授权外部 AI」这种要找超管的错误 */
export function isConsentError(error: unknown): boolean {
  const code = resolveToolError(error)?.code;
  return code === 'TOOL_CONSENT_REQUIRED' || code === 'EXT_CONSENT_REQUIRED';
}

/** 没用当前内容试成功过，后台不让发布 */
export function isTrialError(error: unknown): boolean {
  const code = resolveToolError(error)?.code;
  return code === 'EXT_TRIAL_REQUIRED' || code === 'EXT_TRIAL_STALE';
}

/** 照片本身的问题（没字、不是这种证照）：请用户重拍，重试同一张没有用 */
export function isPhotoError(error: unknown): boolean {
  return resolveToolError(error)?.reason === 'photo';
}

// ---------- 传输 ----------

function url(path: string): string {
  return `${getServiceBaseURL()}/api/v1/ai-generator/tools${path}`;
}

function headers(): Record<string, string> {
  const result: Record<string, string> = { 'Content-Type': 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) result.Authorization = Authorization;
  return result;
}

async function get<T>(path: string, params?: Record<string, unknown>): Promise<{ data: T; meta?: AiToolsMeta & Record<string, unknown> }> {
  const res = await axios.get<{ data: T; meta?: AiToolsMeta & Record<string, unknown> }>(url(path), { headers: headers(), params });
  return res.data;
}

async function post<T>(path: string, body: object = {}): Promise<{ data: T; meta?: Record<string, unknown>; definition_errors?: string[] }> {
  const res = await axios.post<{ data: T; meta?: Record<string, unknown>; definition_errors?: string[] }>(url(path), body, {
    headers: headers(),
  });
  return res.data;
}

async function put<T>(path: string, body: object): Promise<{ data: T; definition_errors?: string[] }> {
  const res = await axios.put<{ data: T; definition_errors?: string[] }>(url(path), body, { headers: headers() });
  return res.data;
}

/** 工作流异步运行失败：接口本身是成功的，失败原因在运行记录里，这里包成和接口报错一样的形状 */
export class AiToolRunError extends Error {
  constructor(
    public readonly body: AiToolErrorBody,
    public readonly steps: AiToolRunStep[] = [],
  ) {
    super(body.message);
    this.name = 'AiToolRunError';
  }
}

/** axios 错误 / 异步运行失败 → 工具错误体；不是则 null */
export function resolveToolError(error: unknown): AiToolErrorBody | null {
  if (error instanceof AiToolRunError) return error.body;
  const body = axios.isAxiosError(error) ? error.response?.data : null;
  if (!body || typeof body !== 'object' || typeof (body as { code?: unknown }).code !== 'string') return null;
  return body as AiToolErrorBody;
}

/** 平台没配识别服务密钥时，服务端原话里带配置项名称：给用户换成一句人话（G4） */
function friendlyUnavailable(code: string, message: string): string | null {
  if (code === 'TOOL_OCR_UNAVAILABLE' || message.includes('证照识别服务未配置')) return '管理员未开通证照识别服务，暂时用不了，请联系平台管理员。';
  if (code === 'TOOL_HAZARD_UNAVAILABLE' || message.includes('隐患识别服务未配置')) return '管理员未开通隐患识别服务，暂时用不了，请联系平台管理员。';
  return null;
}

export function toolErrorMessage(error: unknown, fallback = `${extName.full}调用失败`): string {
  const body = resolveToolError(error);
  const friendly = body ? friendlyUnavailable(String(body.code || ''), String(body.message || '')) : null;
  if (friendly) return friendly;
  if (body) return body.errors?.length ? `${body.message}（${body.errors.length} 项）` : body.message;
  if (error instanceof Error && error.message) return error.message;
  return fallback;
}

// ---------- 搭建面 ----------

export async function fetchAiToolTemplates() {
  const res = await get<AiToolTemplate[]>('/templates');
  syncExtFromMeta(res.meta);
  return { templates: res.data, meta: res.meta as AiToolsMeta };
}

export async function fetchAiTools(params: { include_drafts?: boolean; status?: AiToolStatus; category?: string; q?: string } = {}) {
  const res = await get<AiTool[]>('', { ...params, include_drafts: params.include_drafts ? 1 : undefined });
  syncExtFromMeta(res.meta);
  return { tools: res.data, meta: res.meta as AiToolsMeta };
}

export async function fetchAiTool(id: number) {
  return (await get<AiTool>(`/${id}`)).data;
}

export async function createAiTool(body: {
  name: string;
  description?: string;
  icon?: string;
  category?: AiToolCategory;
  visibility?: AiToolVisibility;
  template_key?: string;
  definition?: AiToolDefinition;
  publish?: boolean;
  /** AI 生成（ai）/ 从表单反推（form）—— 采纳率按来源分开看 */
  source?: 'custom' | 'ai' | 'form';
}) {
  const res = await post<AiTool>('', body);
  return { tool: res.data, definitionErrors: res.definition_errors ?? [] };
}

export async function updateAiTool(
  id: number,
  body: Partial<Pick<AiTool, 'name' | 'description' | 'icon' | 'category' | 'visibility'>> & { definition?: AiToolDefinition },
) {
  const res = await put<AiTool>(`/${id}`, body);
  return { tool: res.data, definitionErrors: res.definition_errors ?? [] };
}

export async function deleteAiTool(id: number) {
  await axios.delete(url(`/${id}`), { headers: headers() });
}

export async function publishAiTool(id: number, note?: string) {
  return (await post<AiTool>(`/${id}/publish`, { note })).data;
}

/** 试跑完由人说「都对 / 有不对的」。都对才算试成功，之后才能发布 */
export async function confirmAiToolTrial(id: number, runId: number, body: { ok: boolean; wrong_keys?: string[] }) {
  await post<unknown>(`/${id}/trials/${runId}/confirm`, body);
}

export async function setAiToolStatus(id: number, status: 'published' | 'disabled') {
  return (await post<AiTool>(`/${id}/status`, { status })).data;
}

export async function fetchAiToolVersions(id: number) {
  return (await get<AiToolVersionMeta[]>(`/${id}/versions`)).data;
}

export async function fetchAiToolVersion(id: number, version: number) {
  return (await get<AiToolVersionMeta & { definition: AiToolDefinition }>(`/${id}/versions/${version}`)).data;
}

export async function restoreAiToolVersion(id: number, version: number) {
  return (await post<AiTool>(`/${id}/versions/${version}/restore`)).data;
}

/** 一句话（可带样例图）→ 一份可直接保存的定义；带 form_fields 即「从表单反推」（出参严格等于这些字段） */
export async function draftAiTool(body: {
  brief: string;
  sample_images?: string[];
  name?: string;
  category?: AiToolCategory;
  inputs_hint?: string;
  outputs_hint?: string;
  form_fields?: AiFormFieldHint[];
  input_kind?: 'image' | 'text' | 'both';
  form_name?: string;
}) {
  return (await post<AiToolDraftResult>('/draft', body)).data;
}

// ---------- 外部 AI 授权 ----------

export async function fetchAiConsent() {
  const res = await get<AiConsentState>('/consent');
  return { consent: res.data, meta: res.meta as unknown as AiConsentMeta };
}

export async function saveAiConsent(body: {
  allow_external_ai: boolean;
  allow_images?: boolean;
  allow_files?: boolean;
  allow_personal_data?: boolean;
  providers?: string[];
  terms_acknowledged?: boolean;
}) {
  const res = await axios.put<{ data: AiConsentState; meta: AiConsentMeta }>(url('/consent'), body, { headers: headers() });
  return { consent: res.data.data, meta: res.data.meta };
}

/** 对话式增量修改：definition 不传用库里草稿；前端有未保存改动要带上 */
export async function refineAiTool(id: number, instruction: string, definition?: AiToolDefinition) {
  return (await post<AiToolDraftResult>(`/${id}/refine`, { instruction, definition })).data;
}

// ---------- 运行（同步 / 异步统一成「等到结果再返回」） ----------

type RunAccepted = { run_id: number; async: true; status: AiToolRun['status']; steps_total: number };

function isAccepted(data: AiToolRunResult | RunAccepted): data is RunAccepted {
  return (data as RunAccepted).async === true;
}

const POLL_FIRST_MS = 600;
const POLL_MAX_MS = 1500;
/** 后端 10 分钟没结果会把运行记录标成失败；这里多等一会儿，网络断了也不会无限转 */
const POLL_LIMIT_MS = 12 * 60 * 1000;

function sleep(ms: number): Promise<void> {
  return new Promise((resolve) => {
    window.setTimeout(resolve, ms);
  });
}

export async function fetchAiToolRun(runId: number) {
  return (await get<AiToolRun>(`/runs/${runId}`)).data;
}

/**
 * 单步处理的工具接口直接返回结果；工作流方式接口先回 202 + run_id，这里接着轮询运行记录，
 * 跑完把结果按同样的结构交回去——调用方（测试台、表单运行条、提交前检查、对话里的工具）不用关心是哪一种。
 */
async function awaitRun(data: AiToolRunResult | RunAccepted, options?: AiToolRunOptions): Promise<AiToolRunResult> {
  if (!isAccepted(data)) return data;
  const started = Date.now();

  const poll = async (wait: number, failures: number): Promise<AiToolRunResult> => {
    await sleep(wait);
    const nextWait = Math.min(POLL_MAX_MS, wait + 300);
    let run: AiToolRun;
    try {
      run = await fetchAiToolRun(data.run_id);
    } catch (error) {
      // 轮询偶尔失败（网络抖动、网关重载）不等于运行失败，连着 5 次才放弃
      if (failures + 1 >= 5) throw error;
      return poll(nextWait, failures + 1);
    }
    const steps = run.steps ?? [];
    options?.onProgress?.({ run_id: run.id, status: run.status, steps, steps_total: run.steps_total ?? data.steps_total });
    if (run.status === 'succeeded' && run.result) return run.result;
    if (run.status === 'failed') {
      throw new AiToolRunError({ code: run.error_code || 'TOOL_RUN_FAILED', message: run.error || '运行失败，请重试' }, steps);
    }
    if (Date.now() - started > POLL_LIMIT_MS) {
      throw new AiToolRunError({ code: 'TOOL_TIMEOUT', message: '等了很久还没有结果，请到运行记录里查看这次运行' }, steps);
    }
    return poll(nextWait, 0);
  };

  return poll(POLL_FIRST_MS, 0);
}

export async function testAiTool(id: number, inputs: Record<string, unknown>, dynamicOutputs?: AiParamSpec[], options?: AiToolRunOptions) {
  const res = await post<AiToolRunResult | RunAccepted>(`/${id}/test`, { inputs, dynamic_outputs: dynamicOutputs });
  return awaitRun(res.data, options);
}

/**
 * 工作流：只试运行一个节点。vars 是上游节点的变量值（节点 id → 变量名 → 值），一般取自上一次完整测试的执行记录。
 * 返回这个节点的执行记录。
 */
export async function testAiToolNode(id: number, nodeId: string, inputs: Record<string, unknown>, vars: Record<string, Record<string, unknown>>) {
  const res = await post<AiToolRunResult | RunAccepted>(`/${id}/test`, { inputs, node_id: nodeId, vars });
  const result = await awaitRun(res.data);
  const step = result.steps?.[0];
  if (!step) throw new AiToolRunError({ code: 'TOOL_RUN_FAILED', message: '这一步没有返回执行记录' });
  return step;
}

export async function fetchAiToolRuns(id: number, params: { page?: number; per_page?: number; kind?: string } = {}) {
  const res = await get<AiToolRun[]>(`/${id}/runs`, params);
  return { runs: res.data, meta: res.meta as unknown as { current_page: number; last_page: number; total: number; stats: AiToolStats } };
}

// ---------- 使用面 ----------

export async function resolveAiTools(refs: { tool_id: number; version?: number | null }[]) {
  const res = await post<AiToolResolved[]>('/resolve', { refs });
  syncExtFromMeta(res.meta as AiToolsMeta | undefined);
  return { resolved: res.data, meta: res.meta as unknown as AiToolsMeta };
}

export interface AiToolRunContext {
  system_key?: string;
  system_name?: string;
  column_key?: string;
  column_name?: string;
  form_name?: string;
  record_id?: string;
  field_id?: string;
  binding_id?: string;
  trigger?: string;
  /** 绑定级补充规则（挂表单的人写给这张表的要求，拼进提示词） */
  extra_rules?: string;
}

export async function estimateAiToolRun(id: number, inputs: Record<string, unknown>, version?: number | null, dynamicOutputs?: AiParamSpec[]) {
  // 工作流带条件分支时是个区间：points = 最贵的走法，另带 points_min / points_max / steps
  return (
    await post<{ points: number; model: string; tier: string; points_min?: number; points_max?: number; steps?: number }>(`/${id}/estimate`, {
      inputs,
      version,
      dynamic_outputs: dynamicOutputs,
    })
  ).data;
}

/** 估算点数的写法：单步是一个数，工作流分支不同消耗不同时写成区间 */
export function estimateText(est: { points: number; points_min?: number; points_max?: number }): string {
  const { points_min: min, points_max: max } = est;
  if (typeof min === 'number' && typeof max === 'number' && max - min >= 0.01) return `${min} ～ ${max}`;
  return String(est.points);
}

/** 列表批量：一条待跑的行 */
export interface AiToolBatchItemInput {
  record_id?: string;
  inputs: Record<string, unknown>;
}

export interface AiToolBatchEstimate {
  count: number;
  total_points: number;
  items: Array<{ index: number; record_id: string; points: number; model?: string; error?: string; code?: string }>;
  truncated: boolean;
  max_items: number;
}

export interface AiToolBatchItemResult {
  id: number;
  seq: number;
  record_id: string;
  status: 'queued' | 'running' | 'succeeded' | 'failed' | 'skipped';
  run_id: number | null;
  outputs: Record<string, unknown> | null;
  confidence: Record<string, number | null> | null;
  checks?: Record<string, AiToolCheck> | null;
  evidence: Record<string, string> | null;
  warnings: string[];
  must_confirm: boolean;
  points: number;
  duration_ms: number;
  error: string | null;
}

export interface AiToolBatch {
  id: number;
  tool_id: number;
  tool_version: number;
  status: 'queued' | 'running' | 'succeeded' | 'failed' | 'cancelled';
  total: number;
  done: number;
  succeeded_count: number;
  failed_count: number;
  points: number;
  context: Record<string, unknown> | null;
  error: string | null;
  started_at: string | null;
  finished_at: string | null;
  created_at: string | null;
  items: AiToolBatchItemResult[];
}

export async function estimateAiToolBatch(id: number, body: { items: AiToolBatchItemInput[]; version?: number | null; dynamic_outputs?: AiParamSpec[] }) {
  return (await post<AiToolBatchEstimate>(`/${id}/batch/estimate`, body)).data;
}

export async function startAiToolBatch(
  id: number,
  body: { items: AiToolBatchItemInput[]; version?: number | null; dynamic_outputs?: AiParamSpec[]; context?: AiToolRunContext },
) {
  return (await post<AiToolBatch>(`/${id}/batch`, body)).data;
}

export async function fetchAiToolBatch(batchId: number) {
  return (await get<AiToolBatch>(`/batches/${batchId}`)).data;
}

export async function cancelAiToolBatch(batchId: number) {
  return (await post<AiToolBatch>(`/batches/${batchId}/cancel`, {})).data;
}

export async function runAiTool(
  id: number,
  body: { inputs: Record<string, unknown>; version?: number | null; dynamic_outputs?: AiParamSpec[]; context?: AiToolRunContext },
  options?: AiToolRunOptions,
) {
  const res = await post<AiToolRunResult | RunAccepted>(`/${id}/run`, body);
  return awaitRun(res.data, options);
}

/** 运行中的一句话进度：「第 2 步 / 共 4 步 · 出临时管控措施」；还没开始或不是工作流时返回空串 */
export function runProgressText(p: AiToolRunProgress): string {
  if (!p.steps_total) return '';
  if (p.status === 'queued') return '排队中…';
  const running = p.steps.find((s) => s.status === 'running');
  const done = p.steps.filter((s) => s.status === 'succeeded').length;
  const at = Math.min(p.steps_total, done + 1);
  return running ? `第 ${at} 步 / 共 ${p.steps_total} 步 · ${running.node_name}` : `第 ${at} 步 / 共 ${p.steps_total} 步`;
}

export async function sendAiToolFeedback(
  runId: number,
  body: { accepted: boolean; edited_keys?: string[]; applied_keys?: string[]; confirmed?: boolean },
) {
  return (await post<AiToolRun>(`/runs/${runId}/feedback`, body)).data;
}
