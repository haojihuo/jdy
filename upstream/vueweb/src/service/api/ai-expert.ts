import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/**
 * AI 工作流管理：领域专家与它们的知识包。
 *
 * 专家是生成器的「行业常识」来源。没有它，模型拿着一个 erp 代号只能产出一套
 * 平均水平的通用 ERP；有了它，一句「我是一家化工厂，要一套安全生产管理系统」
 * 就能对上十几个模块、几十张表单的行业蓝本。
 *
 * 走的还是 /api/v1/ai-generator 这个网关前缀（后端同一个 ai-service），
 * 所以鉴权与请求基建和工作台完全一致。
 */

export type AiExpertStatus = 'active' | 'disabled';

export type AiKnowledgeStatus = 'pending' | 'compiling' | 'ready' | 'failed';

export interface AiExpertPackStats {
  modules: number;
  forms: number;
  fields: number;
  questions: number;
  rules: number;
}

/** 路由线索：意图识别靠它判断一句需求归不归这个专家管 */
export interface AiExpertRoutingHints {
  keywords?: string[];
  scenarios?: string[];
  /** 反例，用来把容易混淆的需求挡在门外 */
  not_for?: string[];
  system_types?: string[];
}

export interface AiExpert {
  id: number;
  code: string;
  name: string;
  description: string | null;
  icon: string | null;
  domain: string | null;
  routing_hints: AiExpertRoutingHints;
  persona: string | null;
  status: AiExpertStatus;
  sort_order: number;
  /** 平台内置：全租户共享一份 */
  is_builtin: boolean;
  /** 当前账号能不能改它。内置专家只有平台公司的超管可改 */
  editable: boolean;
  pack_version: number | null;
  pack_stats: AiExpertPackStats;
  knowledge_count: number;
  created_at: string | null;
  updated_at: string | null;
}

export interface AiExpertKnowledgeField {
  code: string;
  label: string;
  type: string;
  required: boolean;
  options: string[];
}

export interface AiExpertKnowledgeForm {
  key: string;
  name: string;
  node_type: 'form' | 'flow_form';
  purpose: string;
  fields: AiExpertKnowledgeField[];
  approval_hint: string | null;
  print_hint: string | null;
  reports: string[];
  alerts: string[];
}

export interface AiExpertKnowledgeModule {
  key: string;
  name: string;
  /** core 必出，recommended 默认出，optional 看客户答了什么 */
  priority: 'core' | 'recommended' | 'optional';
  purpose: string;
  regulation_refs: string[];
  forms: AiExpertKnowledgeForm[];
}

export interface AiExpertQuestion {
  key: string;
  title: string;
  type?: 'single' | 'multiple';
  options?: string[];
  /** 推荐答案，客户可以一路按推荐走完 */
  recommended?: string | string[];
  why?: string;
  affects?: string[];
}

export type AiCompletenessRule =
  | { kind: 'module_required'; module: string }
  | { kind: 'field_required'; form: string; code: string };

export interface AiKnowledgePack {
  modules: AiExpertKnowledgeModule[];
  questions: AiExpertQuestion[];
  completeness_rules: AiCompletenessRule[];
  glossary: Array<{ term: string; explain: string }>;
}

export interface AiExpertDetail extends AiExpert {
  pack: AiKnowledgePack | null;
}

export interface AiExpertKnowledgeItem {
  id: number;
  expert_id: number;
  title: string;
  source_type: 'paste' | 'file';
  file_name: string | null;
  oss_file_id: number | null;
  status: AiKnowledgeStatus;
  compile_error: string | null;
  text_length: number;
  stats: AiExpertPackStats;
  created_at: string | null;
  updated_at: string | null;
}

export interface AiExpertKnowledgeDetail extends AiExpertKnowledgeItem {
  raw_text: string;
  compiled: AiKnowledgePack | null;
}

export interface AiExpertPackVersion {
  id: number;
  version: number;
  is_current: boolean;
  stats: AiExpertPackStats;
  created_at: string | null;
}

export interface AiExpertPackVersionDetail extends AiExpertPackVersion {
  pack: AiKnowledgePack;
}

export interface AiExpertInput {
  code?: string;
  name: string;
  description?: string | null;
  icon?: string | null;
  domain?: string | null;
  routing_hints?: AiExpertRoutingHints;
  persona?: string | null;
  status?: AiExpertStatus;
  sort_order?: number;
}

// ---------- 请求基建 ----------

function headers(): Record<string, string> {
  const result: Record<string, string> = { 'Content-Type': 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) result.Authorization = Authorization;
  return result;
}

function url(path: string) {
  return `${getServiceBaseURL()}/api/v1/ai-generator${path}`;
}

async function get<T>(path: string, params?: Record<string, unknown>): Promise<T> {
  const res = await axios.get<{ data: T }>(url(path), { headers: headers(), params });
  return res.data.data;
}

/** 编译一篇长资料要跑十几次模型调用，超时按分钟给 */
async function post<T>(path: string, body?: object, timeout = 5 * 60 * 1000): Promise<T> {
  const res = await axios.post<{ data: T }>(url(path), body ?? {}, { headers: headers(), timeout });
  return res.data.data;
}

// ---------- 专家 ----------

export function fetchExperts(activeOnly = false) {
  return get<AiExpert[]>('/experts', activeOnly ? { active_only: 1 } : undefined);
}

export function fetchExpert(expertId: number) {
  return get<AiExpertDetail>(`/experts/${expertId}`);
}

export function createExpert(input: AiExpertInput & { code: string }) {
  return post<AiExpert>('/experts', input, 30 * 1000);
}

export async function updateExpert(expertId: number, input: AiExpertInput) {
  const res = await axios.put<{ data: AiExpert }>(url(`/experts/${expertId}`), input, {
    headers: headers(),
  });
  return res.data.data;
}

export function deleteExpert(expertId: number) {
  return axios.delete(url(`/experts/${expertId}`), { headers: headers() });
}

// ---------- 知识库 ----------

export function fetchExpertKnowledge(expertId: number) {
  return get<AiExpertKnowledgeItem[]>(`/experts/${expertId}/knowledge`);
}

export function fetchExpertKnowledgeDetail(expertId: number, knowledgeId: number) {
  return get<AiExpertKnowledgeDetail>(`/experts/${expertId}/knowledge/${knowledgeId}`);
}

/**
 * 投喂一篇资料。正文必须是已经解析好的纯文本（见 ai-workflow/extract-text.ts），
 * 服务端不碰二进制文档。
 */
export function addExpertKnowledge(
  expertId: number,
  input: {
    title: string;
    raw_text: string;
    source_type?: 'paste' | 'file';
    file_name?: string;
    oss_file_id?: number;
  },
) {
  return post<AiExpertKnowledgeItem>(`/experts/${expertId}/knowledge`, input, 60 * 1000);
}

export async function updateExpertKnowledge(
  expertId: number,
  knowledgeId: number,
  input: { title?: string; raw_text?: string },
) {
  const res = await axios.put<{ data: AiExpertKnowledgeItem }>(
    url(`/experts/${expertId}/knowledge/${knowledgeId}`),
    input,
    { headers: headers() },
  );
  return res.data.data;
}

export function compileExpertKnowledge(expertId: number, knowledgeId: number) {
  return post<AiExpertKnowledgeItem>(
    `/experts/${expertId}/knowledge/${knowledgeId}/compile`,
    {},
    60 * 1000,
  );
}

export function deleteExpertKnowledge(expertId: number, knowledgeId: number) {
  return axios.delete(url(`/experts/${expertId}/knowledge/${knowledgeId}`), { headers: headers() });
}

// ---------- 知识包版本 ----------

export function fetchExpertPacks(expertId: number) {
  return get<AiExpertPackVersion[]>(`/experts/${expertId}/packs`);
}

export function fetchExpertPack(expertId: number, version: number) {
  return get<AiExpertPackVersionDetail>(`/experts/${expertId}/packs/${version}`);
}

/** 手改知识包。改动落成新版本，不覆盖旧的 */
export function saveExpertPack(expertId: number, pack: AiKnowledgePack) {
  return post<AiExpertPackVersionDetail>(`/experts/${expertId}/packs`, { pack }, 60 * 1000);
}

export function activateExpertPack(expertId: number, version: number) {
  return post<AiExpertPackVersion>(`/experts/${expertId}/packs/${version}/activate`, {}, 30 * 1000);
}

// ---------- 路由试验 ----------

export interface AiRouteResult {
  expert_code: string | null;
  expert_id: number | null;
  expert_name: string | null;
  /** 0~1，低于阈值就退回通用生成 */
  confidence: number;
  reason: string;
  system_type: string | null;
}

/**
 * 拿一句需求试跑意图路由，不建会话也不消耗生成预算。
 *
 * 配完路由线索没法验证，就只能等真用户撞上来才知道配错了。
 */
export function routeTest(requirement: string) {
  return post<AiRouteResult>('/experts/route-test', { requirement }, 60 * 1000);
}

// ---------- 这套系统的专家团队（契约 30 · 2.8） ----------

export interface AiExpertTeamLead {
  expert_id: number;
  name: string;
  version?: number | null;
}

export interface AiExpertTeamMember extends AiExpertTeamLead {
  /** 负责哪一块，如「隐患排查」 */
  scope?: string | null;
  reason?: string | null;
}

export interface AiExpertTeam {
  lead: AiExpertTeamLead | null;
  members: AiExpertTeamMember[];
}

export interface AiExpertChoice {
  id: number;
  name: string;
  description?: string | null;
  domain?: string | null;
}

export interface AiSessionExperts {
  team: AiExpertTeam;
  /** 目录确认过了：主专家和现有子专家不能换，只能再加 */
  locked?: boolean;
  available: AiExpertChoice[];
}

/** 子专家最多几位（后端同一个数） */
export const AI_EXPERT_MEMBER_MAX = 4;

export async function fetchSessionExperts(sessionId: number): Promise<AiSessionExperts> {
  const data = await get<Partial<AiSessionExperts> | null>(`/sessions/${sessionId}/experts`);
  return {
    team: { lead: data?.team?.lead ?? null, members: data?.team?.members ?? [] },
    locked: data?.locked,
    available: data?.available ?? [],
  };
}

/** 目录确认前可以整体换；之后只能加子专家 */
export async function saveSessionExperts(
  sessionId: number,
  input: { lead_id: number | null; member_ids: number[] },
) {
  const res = await axios.put<{ data: Partial<AiSessionExperts> | null }>(
    url(`/sessions/${sessionId}/experts`),
    input,
    { headers: headers(), timeout: 60 * 1000 },
  );
  return res.data.data;
}
