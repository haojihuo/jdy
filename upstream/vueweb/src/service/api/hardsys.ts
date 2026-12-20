import axios from 'axios';
import { ElMessage } from 'element-plus';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';
import { type AiQuotaSummary, handleQuotaError } from './ai-quota';

/**
 * 写死系统（hardsys）接口：网关 /api/v1/hardsys/** 原样透传到控制面。
 *
 *  - 读 /me /menu、要入场码：任何已登录成员
 *  - 系统 CRUD / 可见性 / scope / 角色映射 / 部署：企业超管或管理员（控制面 hs.admin 判定）
 *
 * 控制面返回的是裸 JSON（不套 {code,data}），所以这里不走 @/service/request。
 */

export type HsLevel = 'super_admin' | 'admin' | 'employee';

export interface HsMe {
  user_id: number;
  level: HsLevel;
  dept_ids: number[];
  can_manage: boolean;
}

export interface HsMenuItem {
  id: number;
  slug: string;
  name: string;
  icon: string | null;
  entry_path: string;
}

export interface HsMenu {
  items: HsMenuItem[];
  can_manage: boolean;
}

export interface HsVisibility {
  all: boolean;
  levels: HsLevel[];
  dept_ids: number[];
  user_ids: number[];
}

export interface HsSandboxInfo {
  name: string;
  status: string;
  host_port: number | null;
  last_stats: Record<string, unknown> | null;
}

export interface HsDeploymentBrief {
  id: number;
  label: string | null;
  status: string;
  cpus: number | string | null;
  memory_mb: number | null;
  deployed_at: string | null;
  sandbox: HsSandboxInfo | null;
}

export interface HsScopeItem {
  scope: string;
  label: string;
  enabled: boolean;
  /** 签名已定、平台侧实现未接：开了也只会得到 501「尚未开通」 */
  pending?: boolean;
}

export interface HsPermissionDecl {
  key: string;
  label: string;
  description?: string;
  defaults?: Array<{ level: HsLevel; data_scope: HsDataScope }>;
}

export type HsSubjectType = 'all' | 'level' | 'dept' | 'user';
export type HsDataScope = 'self' | 'dept' | 'all';

export interface HsRoleMapping {
  id?: number;
  permission: string;
  subject_type: HsSubjectType;
  subject_id: string;
  data_scope: HsDataScope;
}

export interface HsSystem {
  id: number;
  slug: string;
  name: string;
  description: string | null;
  status: string;
  menu_icon: string | null;
  visibility: HsVisibility;
  entry_path: string;
  deployed: boolean;
  deployment: HsDeploymentBrief | null;
  service_account: { account: string; token_prefix: string; last_used_at: string | null } | null;
  created_at: string | null;
  updated_at: string | null;
  /** show 才有 */
  manifest?: { name?: string; permissions?: HsPermissionDecl[]; menus?: unknown[] } | null;
  scopes?: HsScopeItem[];
  role_mappings?: HsRoleMapping[];
  known_scopes?: Record<string, string>;
}

export interface HsQuota {
  cpu_used: number;
  cpu_total: number;
  mem_used_mb: number;
  mem_total_mb: number;
  active: number;
}

export interface HsWorkspace {
  slug: string;
  name: string;
  description: string | null;
  permissions: number;
  menus: number;
}

export interface HsMember {
  user_id: number;
  display_name: string | null;
  level: HsLevel | string;
  primary_dept_id: number | null;
  primary_dept_name: string | null;
  dept_ids: number[];
}

export interface HsDept {
  id: number;
  name: string;
  children?: HsDept[];
}

export interface HsAuditRow {
  id: number;
  /** admin（设置页操作）/ user（成员入场）/ sdk（沙箱调平台）/ gateway */
  actor: string;
  action: string;
  result: string;
  user_id: number | null;
  resource: string | null;
  detail: Record<string, unknown> | null;
  ip: string | null;
  created_at: string;
}

export interface HsSession {
  enter_url: string;
  expires_in: number;
  base_path: string;
}

function headers(): Record<string, string> {
  const result: Record<string, string> = { 'Content-Type': 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) result.Authorization = Authorization;
  return result;
}

function url(path: string) {
  return `${getServiceBaseURL()}/api/v1/hardsys${path}`;
}

async function get<T>(path: string, params?: Record<string, unknown>): Promise<T> {
  const res = await axios.get<T>(url(path), { headers: headers(), params });
  return res.data;
}

async function post<T>(path: string, body?: object, timeout?: number): Promise<T> {
  const res = await axios.post<T>(url(path), body ?? {}, { headers: headers(), timeout });
  return res.data;
}

async function put<T>(path: string, body: object, timeout?: number): Promise<T> {
  const res = await axios.put<T>(url(path), body, { headers: headers(), timeout });
  return res.data;
}

async function del<T>(path: string): Promise<T> {
  const res = await axios.delete<T>(url(path), { headers: headers() });
  return res.data;
}

/** 把控制面 / 网关的错误体变成一句可以直接弹出来的话 */
/**
 * 统一报错：企业 AI 额度错误（403 AI_NOT_IN_PLAN / 409 AI_QUOTA_EXCEEDED，与 ai-service 同形）弹「去套餐中心」，其它 toast。
 * 写死系统的 PM / 原型 / 流水线都走企业的 AI 额度账本，开始前控制面会判额。
 */
export function hsNotifyError(err: unknown, fallback = '操作失败'): void {
  if (handleQuotaError(err)) return;
  ElMessage.error(hsErrorMessage(err, fallback));
}

export function hsErrorMessage(err: unknown, fallback = '操作失败'): string {
  if (axios.isAxiosError(err)) {
    const data = err.response?.data as { message?: string; errors?: Record<string, string[]> } | undefined;
    if (data?.errors) {
      const first = Object.values(data.errors)[0];
      if (first?.length) return first[0];
    }
    if (data?.message) return data.message;
    if (err.response?.status === 403) return '没有权限';
    if (err.response?.status === 404) return '不存在或已被删除';
  }
  if (err instanceof Error && err.message) return err.message;
  return fallback;
}

// ---------- 任何成员 ----------

export function fetchHsMe() {
  return get<HsMe>('/me');
}

export function fetchHsMenu() {
  return get<HsMenu>('/menu');
}

export function createHsSession(systemId: number) {
  return post<HsSession>(`/systems/${systemId}/session`);
}

// ---------- 管理员 ----------

export function fetchHsSystems() {
  return get<{ items: HsSystem[]; quota: HsQuota }>('/systems');
}

export function fetchHsSystem(id: number) {
  return get<HsSystem>(`/systems/${id}`);
}

export function fetchHsWorkspaces() {
  return get<{ items: HsWorkspace[] }>('/workspaces');
}

export function createHsSystem(body: { slug: string; name: string; description?: string | null; menu_icon?: string | null }) {
  return post<HsSystem>('/systems', body);
}

export function updateHsSystem(id: number, body: { name?: string; description?: string | null; menu_icon?: string | null }) {
  return put<HsSystem>(`/systems/${id}`, body);
}

export function putHsVisibility(id: number, body: HsVisibility) {
  return put<{ visibility: HsVisibility }>(`/systems/${id}/visibility`, body);
}

export function putHsScopes(id: number, scopes: string[]) {
  return put<{ scopes: HsScopeItem[] }>(`/systems/${id}/scopes`, { scopes });
}

export function fetchHsRoleMappings(id: number) {
  return get<{ permissions: HsPermissionDecl[]; mappings: HsRoleMapping[] }>(`/systems/${id}/role-mappings`);
}

export function putHsRoleMappings(id: number, mappings: HsRoleMapping[]) {
  return put<{ permissions: HsPermissionDecl[]; mappings: HsRoleMapping[] }>(`/systems/${id}/role-mappings`, { mappings });
}

/** 部署要等沙箱起来并通过 healthz，前端等 3 分钟 */
export function deployHsSystem(id: number, body: { source?: string; cpus?: number; memory_mb?: number }) {
  return post<{ deployment: unknown; system: HsSystem }>(`/systems/${id}/deploy`, body, 180_000);
}

export function undeployHsSystem(id: number) {
  return post<HsSystem>(`/systems/${id}/undeploy`, {}, 60_000);
}

export function fetchHsDeployments(id: number) {
  return get<{ items: Array<Record<string, unknown>> }>(`/systems/${id}/deployments`);
}

export function fetchHsAudit(id: number, action?: string) {
  return get<{ items: HsAuditRow[] }>(`/systems/${id}/audit`, action ? { action } : undefined);
}

export function fetchHsStats(id: number) {
  return get<{ stats: Record<string, unknown> | null }>(`/systems/${id}/stats`);
}

export function fetchHsMembers(keyword?: string, deptId?: number) {
  const params: Record<string, unknown> = {};
  if (keyword) params.keyword = keyword;
  if (deptId) params.dept_id = deptId;
  return get<{ items: HsMember[] }>('/platform/members', params);
}

export function fetchHsDepts() {
  return get<{ items: HsDept[] }>('/platform/depts');
}

// ====================================================================
// 第 2 批：AI 产品经理工作台（/systems/{id}/pm/**、/plans/**、/uploads、/settings/models）
// ====================================================================

/** PM 会话状态机：BUSY = researching / thinking / reporting / planning */
export type HsPmStatus =
  | 'idle'
  | 'researching'
  | 'thinking'
  | 'asking'
  | 'reporting'
  | 'planning'
  | 'plan_ready'
  | 'approved'
  /** 第 3 批：原型生成期间会话临时处于此状态，结束回到 approved */
  | 'prototyping'
  | 'failed'
  | 'stopped';

export const HS_PM_BUSY: HsPmStatus[] = ['idle', 'researching', 'thinking', 'reporting', 'planning'];

export interface HsPmStats {
  sources: number;
  standards: number;
  competitors: number;
  practices: number;
  searches: number;
  reads: number;
  questions: number;
  answered: number;
  thinking_ms: number;
  prompt_tokens: number;
  completion_tokens: number;
  completeness: number;
}

export interface HsPmBudget {
  max_searches: number;
  max_minutes: number;
  max_tokens: number;
  max_loops: number;
}

export interface HsPmSession {
  id: number;
  status: HsPmStatus;
  phase: string;
  brief: string;
  domain: string | null;
  stats: HsPmStats;
  budget: HsPmBudget;
  loop_count: number;
  started_at: string | null;
  finished_at: string | null;
  last_error: string | null;
  context: { reference_system_apps: number[] };
}

export interface HsCompleteness {
  completeness: number;
  target?: number;
  open: number;
  by_category: Record<string, number>;
}

export interface HsPmOverview {
  system: { id: number; name: string; slug: string; status: string; description: string | null };
  session: HsPmSession | null;
  completeness?: HsCompleteness;
  pending_questions?: number;
  last_event_id?: number;
  plan?: { id: number; version: number; status: string } | null;
  /** 第 3 批：当前原型 */
  prototype?: { id: number; version: number; status: string; avg: number | null; error: string | null } | null;
  /** 第 4 批：最近一次流水线 + 当前交付版本 */
  pipeline?: { id: number; version: number; status: string; step: string; message: string | null; error: string | null } | null;
  current_version?: { id: number; version: number; status: string } | null;
  report?: { id: number; version: number } | null;
}

export interface HsQuestionOption {
  value: string;
  label: string;
  note?: string | null;
}

export interface HsMessageMeta {
  question_id?: number;
  checklist_key?: string;
  why?: string;
  options?: HsQuestionOption[];
  recommended?: string | null;
  recommend_reason?: string | null;
  round?: number;
  status?: 'pending' | 'answered' | 'defaulted' | 'skipped';
  answer?: string | null;
  from?: number;
  to?: number;
  defaulted?: boolean;
  report_id?: number;
  plan_id?: number;
  approved?: boolean;
  standards?: number;
  competitors?: number;
  adopt?: number;
  [k: string]: unknown;
}

export interface HsPmMessage {
  id: number;
  /** user / assistant / card */
  role: 'user' | 'assistant' | 'card';
  /** text / question / error / stage / research / plan */
  kind: string;
  content: string | null;
  meta: HsMessageMeta | null;
  created_at: string | null;
}

export interface HsPmEvent {
  id: number;
  /** status / stats / log / message / research / report / requirements / question / plan */
  type: string;
  payload: Record<string, unknown>;
  created_at: string | null;
}

export interface HsResearchCardView {
  id: number;
  term: string;
  kind: 'standard' | 'regulation' | 'industry' | 'competitor' | 'concept';
  status: 'pending' | 'researching' | 'done' | 'unverified' | 'skipped';
  questions_total: number;
  questions_answered: number;
  findings: number;
  verified: number;
  searches: number;
  reads: number;
  rounds: number;
  summary: string | null;
  questions?: Array<{ q: string; answered: boolean; answer: string | null; source_ids: number[] }>;
  claims?: Array<{ id: string; claim: string; quote?: string; source_ids: number[]; verified?: boolean; grade?: string }>;
}

export interface HsSourceRow {
  id: number;
  url: string;
  host: string;
  title: string | null;
  grade: string;
  length: number;
  fetched_at: string | null;
}

export interface HsResearchReport {
  id: number;
  version: number;
  markdown: string;
  data: {
    standards?: Array<{ term: string; clauses: Array<{ clause: string; requirement: string; feature: string; cites: string[] }> }>;
    competitors?: Array<{ name: string; url?: string; features: Array<{ feature: string; how: string; cites: string[] }> }>;
    matrix?: { features: string[]; rows: Array<{ name: string; cells: string[] }> };
    practices?: Array<{ point: string; why: string; cites: string[] }>;
    adopt?: Array<{ id: string; item: string; reason: string; cites: string[] }>;
    unverified?: Array<{ item: string; why: string }>;
    sources?: Array<{ ref: string; id: number; url: string; title: string | null; grade: string }>;
  } | null;
  selections: { adopt_ids: string[]; reject_ids: string[] } | null;
  review: Record<string, unknown> | null;
  created_at: string | null;
}

export interface HsChecklistItem {
  key: string;
  label: string;
  category: string;
  weight: number;
  confidence: number;
  answer: string | null;
  source: string | null;
  ask?: string;
  origin?: string;
}

export interface HsRequirementItem {
  id: string;
  text: string;
  confidence: number;
  source: string;
  [k: string]: unknown;
}

export interface HsQuestionRow {
  id: number;
  checklist_key: string;
  question: string;
  why: string;
  options: HsQuestionOption[] | null;
  recommended: string | null;
  recommend_reason: string | null;
  status: 'pending' | 'answered' | 'defaulted' | 'skipped';
  answer: string | null;
  round: number;
}

export interface HsRequirements {
  version: number;
  items: Record<string, HsRequirementItem[]>;
  checklist: HsChecklistItem[];
  completeness: HsCompleteness;
  target: number;
  history: Array<{ version: number; completeness: number; created_at: string }>;
  questions: HsQuestionRow[];
}

export interface HsUsage {
  session_id: number;
  status: HsPmStatus;
  started_at: string | null;
  elapsed_s: number;
  stats: HsPmStats;
  budget: HsPmBudget;
  total: { calls: number; prompt_tokens: number; completion_tokens: number; reasoning_tokens: number; duration_ms: number; errors: number; points: number };
  by_stage: Array<{ stage: string; scene: string; model: string; calls: number; prompt_tokens: number; completion_tokens: number; reasoning_tokens: number; duration_ms: number; errors: number; points: number }>;
  /** 本会话按场景汇总的点数（hardsys_research / hardsys_pm / …） */
  by_scene: Record<string, number>;
  scene_labels: Record<string, string>;
  searches: number;
  searches_scrubbed: number;
  /** 这个系统累计（跨会话 / 原型 / 流水线） */
  system: { points: number; calls: number; unbilled: number };
  /** 企业本月 AI 额度（ai-service 摘要；拿不到为 null） */
  quota: AiQuotaSummary | null;
}

export interface HsSearchLogRow {
  id: number;
  card_id: number | null;
  query: string;
  results: number;
  scrubbed: boolean;
  per_provider: Record<string, number> | null;
  created_at: string;
}

export interface HsPlanBrief {
  id: number;
  version: number;
  status: 'draft' | 'reviewed' | 'approved' | 'superseded';
  issues: number;
  conflicts: number;
  approved_at: string | null;
  created_at: string | null;
}

export interface HsPlanConflict {
  section: string;
  markdown_says: string;
  json_had: string;
  issue: string;
  suggestion: string;
}

export interface HsPlan {
  id: number;
  version: number;
  status: HsPlanBrief['status'];
  markdown: string;
  data: Record<string, unknown> | null;
  review: { verdict?: string; issues?: Array<{ section: string; issue: string; severity: string; fix: string }>; [k: string]: unknown } | null;
  conflicts: HsPlanConflict[] | null;
  approved_by?: number | null;
  approved_at?: string | null;
  created_at?: string | null;
}

export interface HsUploadRow {
  id: number;
  filename: string;
  mime: string | null;
  size: number;
  kind: 'doc' | 'image';
  created_at: string;
}

export interface HsStageRow {
  stage: string;
  label: string;
  primary: string | null;
  reviewer: string | null;
  arbiter: string | null;
  fallback: string[];
  escalate: string[];
  effort: string | null;
  max_tokens: number | null;
  default: Record<string, unknown> | null;
}

export interface HsModelRow {
  id: string;
  provider: string | null;
  label: string;
  enabled: boolean;
  vision: boolean;
  configured: boolean;
  notes: string | null;
}

export interface HsModelSettings {
  models: HsModelRow[];
  stages: HsStageRow[];
  overrides: Record<string, Record<string, unknown>>;
  scores: Array<{ suite: string; model: string; avg_score: number; n: number; passed: number; last_at: string | null }>;
}

const SLOW = 150_000;

export function startHsPm(systemId: number, body: { brief: string; reference_system_apps?: number[]; domain?: 'safety' | 'erp' | 'generic' | null }) {
  return post<HsPmSession>(`/systems/${systemId}/pm/start`, body);
}

export function fetchHsPm(systemId: number) {
  return get<HsPmOverview>(`/systems/${systemId}/pm`);
}

export function fetchHsPmMessages(systemId: number) {
  return get<{ items: HsPmMessage[] }>(`/systems/${systemId}/pm/messages`);
}

export function fetchHsPmEvents(systemId: number, after: number) {
  return get<{ items: HsPmEvent[]; status: HsPmStatus; stats: HsPmStats; last_event_id: number }>(`/systems/${systemId}/pm/events`, { after });
}

export function answerHsPm(systemId: number, questionId: number, answer: string) {
  return post<{ ok: boolean; completeness: number; status: HsPmStatus }>(`/systems/${systemId}/pm/answer`, { question_id: questionId, answer });
}

export function messageHsPm(systemId: number, text: string) {
  return post<{ ok: boolean; queued?: boolean; status: HsPmStatus; message?: string; prototype_id?: number }>(`/systems/${systemId}/pm/message`, { text });
}

export function defaultsHsPm(systemId: number) {
  return post<{ ok: boolean; status: HsPmStatus }>(`/systems/${systemId}/pm/defaults`);
}

export function stopHsPm(systemId: number) {
  return post<{ ok: boolean; status: HsPmStatus }>(`/systems/${systemId}/pm/stop`);
}

export function resumeHsPm(systemId: number) {
  return post<{ ok: boolean; status: HsPmStatus }>(`/systems/${systemId}/pm/resume`);
}

export function requestHsPlan(systemId: number) {
  return post<{ ok: boolean; status: HsPmStatus }>(`/systems/${systemId}/pm/plan`);
}

export function fetchHsResearch(systemId: number, full = false) {
  return get<{ cards: HsResearchCardView[]; sources: HsSourceRow[]; searches: number }>(`/systems/${systemId}/pm/research`, full ? { full: 1 } : undefined);
}

export function fetchHsSearchLog(systemId: number) {
  return get<{ items: HsSearchLogRow[] }>(`/systems/${systemId}/pm/search-log`);
}

export function fetchHsReport(systemId: number) {
  return get<{ report: HsResearchReport | null }>(`/systems/${systemId}/pm/report`);
}

export function selectHsReport(systemId: number, adoptIds: string[], rejectIds: string[]) {
  return post<{ ok: boolean; selections: { adopt_ids: string[]; reject_ids: string[] } }>(`/systems/${systemId}/pm/report/select`, {
    adopt_ids: adoptIds,
    reject_ids: rejectIds,
  });
}

export function fetchHsRequirements(systemId: number) {
  return get<HsRequirements>(`/systems/${systemId}/pm/requirements`);
}

export function fetchHsUsage(systemId: number) {
  return get<HsUsage>(`/systems/${systemId}/pm/usage`);
}

export function fetchHsPlans(systemId: number) {
  return get<{ items: HsPlanBrief[]; current_plan_id: number | null }>(`/systems/${systemId}/plans`);
}

export function fetchHsPlan(systemId: number, planId: number) {
  return get<{ plan: HsPlan }>(`/systems/${systemId}/plans/${planId}`);
}

/** 用户手改 Markdown → 后端让 AI 回填 JSON 并报冲突，慢接口 */
export function editHsPlan(systemId: number, planId: number, markdown: string) {
  return put<{ plan: HsPlan }>(`/systems/${systemId}/plans/${planId}`, { markdown }, SLOW);
}

export function approveHsPlan(systemId: number, planId: number, force = false) {
  return post<{ ok: boolean; plan: { id: number; version: number; status: string } }>(`/systems/${systemId}/plans/${planId}/approve`, force ? { force: 1 } : {});
}

export function fetchHsUploads(systemId: number) {
  return get<{ items: HsUploadRow[] }>(`/systems/${systemId}/uploads`);
}

/** docx / pdf / txt 前端已解析成 text；图片传 data URL，后端用多模态模型读成文字（慢） */
export function uploadHsMaterial(systemId: number, body: { filename: string; mime?: string | null; size?: number; text?: string; image?: string }) {
  return post<{ id: number; filename: string; kind: 'doc' | 'image'; chars: number }>(`/systems/${systemId}/uploads`, body, SLOW);
}

export function deleteHsUpload(systemId: number, uploadId: number) {
  return del<{ ok: boolean }>(`/systems/${systemId}/uploads/${uploadId}`);
}

// ====================================================================
// 第 3 批：设计级原型（/systems/{id}/pm/prototype、/prototypes/**）
// ====================================================================

export type HsProtoStatus = 'generating' | 'building' | 'shooting' | 'judging' | 'fixing' | 'ready' | 'approved' | 'failed' | 'superseded';

export const HS_PROTO_BUSY: HsProtoStatus[] = ['generating', 'building', 'shooting', 'judging', 'fixing'];

export interface HsProtoPage {
  key: string;
  path: string;
  title: string;
  kind: string;
  icon: string;
  permission: string | null;
  in_menu: boolean;
  description: string;
  actions: Array<{ key: string; label: string; permission: string | null; kind: string }>;
  refs: string[];
}

export interface HsProtoRole {
  key: string;
  name: string;
  level: HsLevel;
  data_scope: HsDataScope;
  permissions: string[];
  user_name?: string | null;
  dept_name?: string | null;
}

export interface HsProtoShot {
  page: string;
  role: string;
  file: string;
  ok: boolean;
  errors: string[];
  url: string;
  score: number | null;
  issues: string[];
}

export interface HsPrototypeBrief {
  id: number;
  version: number;
  status: HsProtoStatus;
  plan_id: number | null;
  rounds: number;
  avg: number | null;
  error: string | null;
  revision_note: string | null;
  pages: number | HsProtoPage[];
  roles: number | HsProtoRole[];
  approved_at: string | null;
  created_at: string | null;
  updated_at: string | null;
  is_current: boolean;
  preview_path: string | null;
}

export interface HsPrototype extends HsPrototypeBrief {
  pages: HsProtoPage[];
  roles: HsProtoRole[];
  shots: HsProtoShot[];
  scores: {
    build?: { ok: boolean; typecheck?: boolean; type_errors?: number; ms: number; stage: string; attempt: number };
    shots?: { ok: boolean; ms: number; error: string | null };
    judge?: {
      avg: number;
      pages: Record<string, { file: string; page: string; role: string; similarity: number; usability: number; score: number; issues: string[]; fix: string; carried?: boolean }>;
      failed: string[];
      carried?: string[];
    };
    history?: Array<{ round: number; avg: number; at: string }>;
  } | null;
  files: Array<{ path: string; bytes: number }> | null;
}

export interface HsProtoSession extends HsSession {
  roles: HsProtoRole[];
  pages: HsProtoPage[];
}

/** 首次生成原型（要求计划书已批准）；note 可选 */
export function startHsPrototype(systemId: number, note?: string) {
  return post<{ prototype: HsPrototype }>(`/systems/${systemId}/pm/prototype`, note ? { note } : {}, SLOW);
}

export function fetchHsPrototypes(systemId: number) {
  return get<{ items: HsPrototypeBrief[]; current_prototype_id: number | null; system_status: string }>(`/systems/${systemId}/prototypes`);
}

export function fetchHsPrototype(systemId: number, prototypeId: number) {
  return get<{ prototype: HsPrototype }>(`/systems/${systemId}/prototypes/${prototypeId}`);
}

/** 截图地址（走网关，带登录态的 <img> 不能带 header，所以这里返回 blob URL） */
export async function fetchHsPrototypeShot(systemId: number, prototypeId: number, file: string): Promise<string> {
  const res = await axios.get(url(`/systems/${systemId}/prototypes/${prototypeId}/shots/${file}`), { headers: headers(), responseType: 'blob' });
  return URL.createObjectURL(res.data as Blob);
}

export function reviseHsPrototype(systemId: number, prototypeId: number, note: string) {
  return post<{ prototype: HsPrototype }>(`/systems/${systemId}/prototypes/${prototypeId}/revise`, { note }, SLOW);
}

export function approveHsPrototype(systemId: number, prototypeId: number) {
  return post<{ ok: boolean; prototype: HsPrototype }>(`/systems/${systemId}/prototypes/${prototypeId}/approve`);
}

/** 预览入场码：enter_url 换 cookie 后 302 到 /hs/{slug}/_proto/ */
export function createHsPrototypeSession(systemId: number, prototypeId: number) {
  return post<HsProtoSession>(`/systems/${systemId}/prototypes/${prototypeId}/session`);
}

// ====================================================================
// 第 4 批 a：代码生成流水线（/systems/{id}/pipeline/**、/versions/**）
// ====================================================================

// awaiting_publish：自检通过后停在「待管理员确认发布」（审计 Z-094，控制面默认开启二次确认）
export type HsPipelineStatus = 'queued' | 'running' | 'stuck' | 'failed' | 'succeeded' | 'cancelled' | 'awaiting_publish';

export const HS_PIPELINE_BUSY: HsPipelineStatus[] = ['queued', 'running'];

/** 七步：spec → backend → frontend → assemble → selfcheck → deploy → deliver */
export type HsPipelineStepName = 'spec' | 'backend' | 'frontend' | 'assemble' | 'selfcheck' | 'deploy' | 'deliver';

export interface HsPipelineStep {
  name: HsPipelineStepName;
  label: string;
  seq: number;
  status: 'pending' | 'running' | 'ok' | 'failed' | 'skipped';
  error: string | null;
  duration_ms: number;
  tokens: number;
  retries: number;
  output: Record<string, unknown> | null;
  started_at: string | null;
  finished_at: string | null;
}

export interface HsSelfCheckItem {
  name: 'locked' | 'php' | 'routes' | 'tsc' | 'vite' | 'phpunit' | 'smoke';
  label: string;
  ok: boolean;
  ms: number;
  detail: string;
  files: string[];
  cases?: Array<{ path: string; who: string; expect: number; got: number | string; ok: boolean }>;
}

export interface HsPipelineReport {
  selfcheck?: HsSelfCheckItem[];
  smoke?: HsSelfCheckItem;
}

export interface HsPipelineRun {
  id: number;
  version: number;
  status: HsPipelineStatus;
  step: HsPipelineStepName;
  step_label: string;
  from_step: HsPipelineStepName | null;
  error: string | null;
  version_id: number | null;
  prototype_id: number | null;
  budget: number;
  repairs: number;
  smoke_repairs: number;
  /** 最近一次心跳文案（生成后端 2/5：hazard …） */
  message: string | null;
  heartbeat_age: number | null;
  stuck_after: number;
  can_rerun: boolean;
  busy: boolean;
  /** 这一版在等管理员确认发布（旧版控制面不返回这个字段） */
  can_publish?: boolean;
  started_at: string | null;
  finished_at: string | null;
  created_at: string | null;
  steps: HsPipelineStep[];
  /** 详情才有 */
  report?: HsPipelineReport | null;
  spec_summary?: {
    entities: Array<{ key: string; name: string; table: string; fields: number; endpoints: number; state_machine: boolean }>;
    permissions: number;
    menus: number;
  } | null;
}

export interface HsPipelineOverview {
  current: HsPipelineRun | null;
  items: HsPipelineRun[];
  steps: Array<{ name: HsPipelineStepName; label: string }>;
  system_status: string;
  current_version_id: number | null;
  can_start: boolean;
}

export interface HsVersionBrief {
  id: number;
  version: number;
  status: 'built' | 'deployed' | 'retired';
  commit: string | null;
  short_commit: string | null;
  files_count: number;
  deployment_id: number | null;
  run_id: number | null;
  workspace_path: string | null;
  is_current: boolean;
  created_at: string | null;
  export_url: string;
}

export interface HsVersion extends HsVersionBrief {
  changelog: string | null;
  reports: HsPipelineReport | null;
}

/** 一键开发：要求原型已批准；有正在跑的回 409 HS_PIPELINE_BUSY */
export function startHsPipeline(systemId: number) {
  return post<{ run: HsPipelineRun }>(`/systems/${systemId}/pipeline/start`);
}

export function fetchHsPipeline(systemId: number) {
  return get<HsPipelineOverview>(`/systems/${systemId}/pipeline`);
}

export function fetchHsPipelineRun(systemId: number, runId: number) {
  return get<{ run: HsPipelineRun }>(`/systems/${systemId}/pipeline/${runId}`);
}

export function rerunHsPipeline(systemId: number, runId: number, fromStep: HsPipelineStepName) {
  return post<{ run: HsPipelineRun }>(`/systems/${systemId}/pipeline/${runId}/rerun`, { from_step: fromStep });
}

export function cancelHsPipeline(systemId: number, runId: number) {
  return post<{ run: HsPipelineRun }>(`/systems/${systemId}/pipeline/${runId}/cancel`);
}

/** 确认发布：自检通过后的版本要管理员点一下才真正部署（审计 Z-094） */
export function publishHsPipeline(systemId: number, runId: number) {
  return post<{ run: HsPipelineRun }>(`/systems/${systemId}/pipeline/${runId}/publish`);
}

export function fetchHsVersions(systemId: number) {
  return get<{ items: HsVersionBrief[]; current_version_id: number | null }>(`/systems/${systemId}/versions`);
}

export function fetchHsVersion(systemId: number, versionId: number) {
  return get<{ version: HsVersion }>(`/systems/${systemId}/versions/${versionId}`);
}

/** 导出代码 zip（带登录态，所以走 blob 再触发下载） */
export async function downloadHsVersion(systemId: number, v: HsVersionBrief, slug: string): Promise<void> {
  const res = await axios.get(url(`/systems/${systemId}/versions/${v.id}/export`), { headers: headers(), responseType: 'blob', timeout: 120_000 });
  const href = URL.createObjectURL(res.data as Blob);
  const a = document.createElement('a');
  a.href = href;
  a.download = `${slug}-v${v.version}.zip`;
  document.body.appendChild(a);
  a.click();
  a.remove();
  setTimeout(() => URL.revokeObjectURL(href), 10_000);
}

export function fetchHsModelSettings() {
  return get<HsModelSettings>('/settings/models');
}

export function putHsModelSettings(stages: Record<string, Record<string, unknown>>) {
  return put<{ ok: boolean; overrides: Record<string, Record<string, unknown>> }>('/settings/models', { stages });
}
