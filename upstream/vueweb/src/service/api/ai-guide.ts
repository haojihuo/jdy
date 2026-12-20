import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';
import type { GuideCard, GuideFile } from './ai-guide-config';
import { createSseParser } from './ai-guide-sse';

/**
 * 平台教程问答（product/guide）：提问、会话、资料库管理。只给平台管理员用。
 * 全部打在 ai-service 的 platform-content/guide/*（网关 /api/v1/ai-generator/* 转发，网关与 ai-service 各判一次平台管理员）。
 */
const ROOT = '/api/v1/ai-generator/platform-content/guide';

function url(path: string): string {
  return `${getServiceBaseURL()}${ROOT}${path}`;
}

function headers(): Record<string, string> {
  const result: Record<string, string> = { 'Content-Type': 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) result.Authorization = Authorization;
  return result;
}

async function get<T>(path: string, params?: Record<string, unknown>): Promise<T> {
  const res = await axios.get<{ data: T }>(url(path), {
    headers: headers(),
    params,
    timeout: 30 * 1000,
  });
  return res.data.data;
}

async function send<T>(
  method: 'post' | 'put' | 'delete',
  path: string,
  body?: unknown,
  timeout = 60 * 1000,
): Promise<T> {
  const res = await axios.request<{ data: T }>({
    method,
    url: url(path),
    data: body ?? {},
    headers: headers(),
    timeout,
  });
  return res.data.data;
}

/** 后端的错误编号，如 GUIDE_STALE（被别人改过）、GUIDE_KB_EMPTY（资料库是空的） */
export function guideErrorCode(e: unknown): string {
  const data = (e as { response?: { data?: { code?: unknown } } } | null)?.response?.data;
  return typeof data?.code === 'string' ? data.code : '';
}

// ---------- 类型：资料 ----------

export type GuideSupport = 'yes' | 'partial' | 'no';
/** 回答的结论比资料多两种：不确定、说明（不是在问能不能做） */
export type GuideVerdictSupport = GuideSupport | 'unknown' | 'info';
export type GuideAudience = 'tenant' | 'platform';
export type GuideConfidence = 'high' | 'medium' | 'low';
export type GuideEntryStatus = 'active' | 'disabled' | 'removed';

export interface GuideNav {
  label: string;
  path: string;
}

export interface GuideImageRef {
  name: string;
  caption: string;
}

export interface GuideSource {
  path: string;
  note: string;
}

export interface GuideEntryPayload {
  title: string;
  support: GuideSupport;
  summary: string;
  can: string[];
  cannot: string[];
  steps: string[];
  alternatives: string[];
  questions: string[];
  keywords: string[];
  related: string[];
  switches: string[];
  plan_note: string;
  audience: GuideAudience;
  roles: string[];
  plans: string[];
  confidence: GuideConfidence;
  nav: GuideNav[];
  images: GuideImageRef[];
  sources: GuideSource[];
}

export interface GuideEntryRow {
  id: number;
  key: string;
  module: string;
  module_label: string;
  title: string;
  support: GuideSupport;
  audience: GuideAudience;
  status: GuideEntryStatus;
  /** 后台改过或后台新增：重建时不会被覆盖 */
  edited: boolean;
  hits: number;
  has_pending: boolean;
  confidence: GuideConfidence;
  /** 配图张数 */
  images: number;
  summary: string;
  updated_at: string | null;
}

export interface GuideRevisionRow {
  id: number;
  actor_name: string | null;
  reason: string | null;
  created_at: string | null;
}

export interface GuideEntryDetail extends GuideEntryRow {
  entry: GuideEntryPayload;
  /** 代码里的新版本，后台又改过时才有 */
  pending: GuideEntryPayload | null;
  /** 保存时原样带回，后端据此判断有没有被别人改过 */
  version: string;
  revisions: GuideRevisionRow[];
}

export interface GuideBuildStats {
  files: number;
  added: number;
  updated: number;
  unchanged: number;
  removed: number;
  conflicts: number;
  images: number;
  embedded: number;
  embed_missing: number;
  /** 按意思查找是否可用；false 时只按关键词查 */
  semantic: boolean;
  actor_name?: string;
}

export interface GuideBuildRow {
  id: number;
  stats: GuideBuildStats;
  actor_id: number | null;
  created_at: string | null;
}

export interface GuideStats {
  modules: { module: string; module_label: string; total: number }[];
  /** 没有资料时后端给的是空数组 */
  support: Partial<Record<GuideSupport, number>> | never[];
  active: number;
  conflicts: number;
  gaps: number;
  last_build: GuideBuildRow | null;
}

export interface GuideEntryListing {
  total: number;
  items: GuideEntryRow[];
  stats: GuideStats;
}

export interface GuideEntryQuery {
  module?: string;
  support?: string;
  audience?: string;
  /** active / disabled / removed / edited / conflict；不传 = 除已移除外的全部 */
  status?: string;
  keyword?: string;
  page?: number;
  page_size?: number;
}

// ---------- 类型：问答 ----------

export interface GuideRef {
  /** 资料编号，如 form.field-types */
  id: string;
  entry_id: number;
  title: string;
  module: string;
  support: GuideSupport;
  audience: GuideAudience;
  confidence: GuideConfidence;
  sources: GuideSource[];
  updated_at: string | null;
}

/** direct 资料里直接写了；combined 由几项有资料的功能拼出来的做法，是推断 */
export type GuideBasis = 'direct' | 'combined';
export type GuideEdition = 'free' | 'basic' | 'pro' | 'flagship';
/** analysis：用户指定要分析需求；config：指定要改配置；auto 由后端判断 */
export type GuideAskMode = 'auto' | 'analysis' | 'config';

export interface GuidePoint {
  name: string;
  basis?: GuideBasis;
  /** 需求分析：对应系统的哪个功能 */
  feature?: string;
  support: Exclude<GuideVerdictSupport, 'info'>;
  note: string;
  refs: string[];
}

/** 需要的套餐：edition 不会低于 needs 里各功能写明的最低版本 */
export interface GuidePlan {
  edition: GuideEdition;
  why: string;
  needs: { title: string; edition: GuideEdition }[];
}

export interface GuideVerdict {
  support: GuideVerdictSupport;
  /** plan = 需求分析；以前的回答没有这个字段 */
  mode?: 'answer' | 'plan';
  basis?: GuideBasis;
  plan?: GuidePlan | null;
  assumptions?: string[];
  questions?: { q: string; options: string[] }[];
  summary: string;
  points: GuidePoint[];
  refs: GuideRef[];
  /** for：入口是平台后台的还是企业端的 */
  nav: (GuideNav & { for: GuideAudience })[];
  images: GuideImageRef[];
  follow_ups: string[];
}

export interface GuideStep {
  index: number;
  title: string;
  status: string;
  count: number;
}

export interface GuideCheck {
  /** 程序自动改掉的地方 */
  fixes: string[];
  /** 资料里找不到原文的名称、数字 */
  unverified: string[];
}

export type GuideTurnStatus = 'running' | 'done' | 'failed' | 'cancelled';
export type GuideFeedback = 'up' | 'down';

export interface GuideTurn {
  id: number;
  session_id: number;
  question: string;
  status: GuideTurnStatus;
  support: GuideVerdictSupport | null;
  verdict: GuideVerdict | null;
  answer_md: string | null;
  steps: GuideStep[] | null;
  check: GuideCheck | null;
  duration_ms: number;
  feedback: GuideFeedback | null;
  error: string | null;
  created_at: string | null;
  /** 跟着这条消息发的附件 */
  attachments?: GuideFile[];
  /** 这一轮出的确认卡 */
  cards?: GuideCard[];
}

export interface GuideSessionRow {
  id: number;
  title: string | null;
  turn_count: number;
  last_active_at?: string | null;
}

export interface GuideSessionDetail extends GuideSessionRow {
  turns: GuideTurn[];
}

export type GuideStreamEvent =
  | { event: 'turn'; data: { turn_id: number; session_id: number } }
  | { event: 'step'; data: GuideStep }
  | { event: 'verdict'; data: GuideVerdict }
  | { event: 'answer'; data: { delta: string } }
  | { event: 'answer_reset'; data: unknown }
  | { event: 'card'; data: GuideCard }
  | { event: 'ping'; data: { elapsed?: number } }
  | { event: 'done'; data: { turn: GuideTurn } }
  | { event: 'cancelled'; data: { turn: GuideTurn } }
  | { event: 'error'; data: { message?: string; code?: string; turn_id?: number } };

// ---------- 类型：没答好的问题 / 评测 ----------

export type GuideGapStatus = 'open' | 'done' | 'ignored';

export interface GuideGapRow {
  id: number;
  question: string;
  /** no_evidence 资料里没有；down 用户说没帮上忙 */
  reason: string;
  note: string | null;
  times: number;
  status: GuideGapStatus;
  entry_key: string | null;
  updated_at: string | null;
  answer: { support: GuideVerdictSupport | null; summary: string } | null;
}

/** 评测脚本写的内容没有固定死，展示前统一过 normalizeEval（sys-guide/modules/guide-view.ts） */
export interface GuideEvalReport {
  id: number;
  summary: Record<string, unknown> | null;
  results: unknown;
  created_at: string | null;
}

// ---------- 接口：会话与提问 ----------

export const fetchGuideSessions = () => get<GuideSessionRow[]>('/sessions');
export const createGuideSession = () => send<GuideSessionRow>('post', '/sessions');
export const fetchGuideSession = (id: number) => get<GuideSessionDetail>(`/sessions/${id}`);
export const deleteGuideSession = (id: number) =>
  send<{ deleted: boolean }>('delete', `/sessions/${id}`);
/** 非流式提问：要等整个回答写完才返回，页面默认走 streamGuideAsk */
export const askGuide = (sessionId: number, question: string) =>
  send<GuideTurn>('post', `/sessions/${sessionId}/ask`, { question }, 5 * 60 * 1000);
/** 流断了用它查最终结果 */
export const fetchGuideTurn = (id: number) => get<GuideTurn>(`/turns/${id}`);
export const cancelGuideTurn = (id: number) =>
  send<GuideTurn>('post', `/turns/${id}/cancel`, {}, 15 * 1000);
export const sendGuideFeedback = (id: number, value: GuideFeedback, note?: string) =>
  send<GuideTurn>('post', `/turns/${id}/feedback`, { value, note: note || null });

/** 配图要带登录凭证，<img> 直连拿不到：取回 Blob 由调用方生成并释放本地地址 */
export async function fetchGuideImage(name: string, signal?: AbortSignal): Promise<Blob> {
  const res = await axios.get<Blob>(url(`/images/${encodeURIComponent(name)}`), {
    headers: headers(),
    responseType: 'blob',
    timeout: 30 * 1000,
    signal,
  });
  return res.data;
}

/**
 * 流式提问。用 fetch：EventSource 发不了登录凭证，也发不了 POST。
 * 正常返回只代表连接结束了，有没有答完由调用方按收到的事件判断；连不上或被拒绝时抛错（形状同 axios 错误）。
 */
export async function streamGuideAsk(
  sessionId: number,
  question: string,
  mode: GuideAskMode,
  attachmentIds: number[],
  onEvent: (e: GuideStreamEvent) => void,
  signal?: AbortSignal,
): Promise<void> {
  const response = await fetch(url(`/sessions/${sessionId}/ask/stream`), {
    method: 'POST',
    headers: { ...headers(), Accept: 'text/event-stream' },
    body: JSON.stringify({ question, mode, attachment_ids: attachmentIds }),
    signal,
  });
  if (!response.ok) {
    const data = await response.json().catch(() => null);
    throw Object.assign(new Error('提问失败'), { response: { status: response.status, data } });
  }
  if (!response.body) return;

  const reader = response.body.getReader();
  const decoder = new TextDecoder();
  const parser = createSseParser();
  const deliver = (frames: ReturnType<typeof parser.push>) =>
    frames.forEach((f) => onEvent(f as GuideStreamEvent));
  for (;;) {
    // eslint-disable-next-line no-await-in-loop -- 等下一块数据
    const { done, value } = await reader.read();
    if (done) break;
    deliver(parser.push(decoder.decode(value, { stream: true })));
  }
  deliver(parser.push(decoder.decode()));
  deliver(parser.flush());
}

// ---------- 接口：资料库 ----------

export interface GuideEntryInput {
  entry: GuideEntryPayload;
  /** 修改说明，记进历史版本 */
  reason?: string;
  /** 从「没答好的问题」过来时带上，保存后那条自动标成已处理 */
  gap_id?: number;
}

export const fetchGuideEntries = (query: GuideEntryQuery) =>
  get<GuideEntryListing>('/entries', { ...query });
export const fetchGuideEntry = (id: number) => get<GuideEntryDetail>(`/entries/${id}`);
export const createGuideEntry = (body: GuideEntryInput & { module: string }) =>
  send<GuideEntryDetail>('post', '/entries', body, 5 * 60 * 1000);
export const updateGuideEntry = (id: number, body: GuideEntryInput & { version: string }) =>
  send<GuideEntryDetail>('put', `/entries/${id}`, body, 5 * 60 * 1000);
export const setGuideEntryStatus = (id: number, status: 'active' | 'disabled', version: string) =>
  send<GuideEntryDetail>('post', `/entries/${id}/status`, { status, version }, 5 * 60 * 1000);
/** code = 用代码里的新版；mine = 保留后台改过的 */
export const resolveGuidePending = (id: number, use: 'code' | 'mine', version: string) =>
  send<GuideEntryDetail>('post', `/entries/${id}/pending`, { use, version }, 5 * 60 * 1000);
/** 某个历史版本的内容：还原前先看清楚 */
export const fetchGuideRevision = (id: number, revisionId: number) =>
  get<GuideRevisionRow & { entry: GuideEntryPayload }>(`/entries/${id}/revisions/${revisionId}`);
export const restoreGuideRevision = (
  id: number,
  revisionId: number,
  version: string,
  reason?: string,
) =>
  send<GuideEntryDetail>(
    'post',
    `/entries/${id}/revisions/${revisionId}/restore`,
    { reason, version },
    5 * 60 * 1000,
  );

export const rebuildGuide = () => send<GuideBuildStats>('post', '/rebuild', {}, 5 * 60 * 1000);
export const fetchGuideBuilds = () => get<GuideBuildRow[]>('/builds');
/** data：data:image/png;base64,…、data:video/mp4;base64,… 或纯 base64 */
export const uploadGuideImage = (data: string) =>
  send<{ name: string }>('post', '/images', { data }, 2 * 60 * 1000);

export const fetchGuideGaps = (status: GuideGapStatus) => get<GuideGapRow[]>('/gaps', { status });
export const handleGuideGap = (id: number, status: GuideGapStatus) =>
  send<{ id: number; status: GuideGapStatus }>('put', `/gaps/${id}`, { status });
export const fetchGuideEval = () => get<GuideEvalReport | null>('/eval');
