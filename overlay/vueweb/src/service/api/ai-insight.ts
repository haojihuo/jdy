import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';
import { AiQuotaError, handleQuotaError, notifyQuotaChanged } from './ai-quota';
import type { AiQuotaErrorBody } from './ai-quota';

/**
 * AI 问数：对已发布的 AI 托管系统用自然语言查数、分析、出报告。
 *
 * 与 `ai-studio.ts` 同一个后端（ai-service），但产品流程完全独立：那边是「造系统」，
 * 这边是「用系统里的数据」。接口都在 /ai-generator/insight/* 下。
 */

export interface AiInsightSystem {
  system_app_id: number;
  name: string;
  session_id: number;
  forms: number;
  stale: number;
}

export interface AiInsightSemantic {
  form_key: string;
  name: string;
  node_type: string;
  column_id: number;
  definition_id: number | null;
  source: 'generated' | 'refreshed' | 'enriched';
  stale: boolean;
  purpose: string;
  synonyms: string[];
  business_date_field: string | null;
  fields: number;
  metrics: string[];
  dimensions: string[];
  caveats: string[];
  updated_at: string | null;
}

export interface AiInsightSession {
  id: number;
  system_app_id: number;
  title: string;
  turn_count: number;
  last_active_at: string | null;
  created_at: string | null;
  turns?: AiInsightTurn[];
}

export interface AiInsightStep {
  index?: number;
  tool: string;
  title: string;
  status: 'running' | 'done' | 'failed';
  summary?: string | null;
  error?: string | null;
  duration_ms?: number;
  args?: Record<string, unknown>;
}

export interface AiInsightEvidence {
  tool: string;
  title: string;
  args: Record<string, unknown>;
  summary: string | null;
}

/** 某一步取数的口径：表 / 时间 / 范围 / 筛选 */
export interface AiInsightSource {
  tool: string;
  form?: string;
  time?: string;
  scope?: string;
  filters?: string[];
  mode?: string;
  group_by?: string[];
  drafts_included?: number;
}

/** 服务端对回答做的数字核对：结构化块回填情况 + 叙述里对不上的数字 + 数字出处 */
export interface AiInsightVerification {
  blocks: Array<Record<string, unknown>>;
  fixed_cells: number;
  unverified_numbers: string[];
  has_blocks: boolean;
  /** 叙述里能对上工具结果的数字（原文写法）来自第几步 */
  traced?: Array<{ text: string; step: number }>;
  /** 步骤号 → 口径 */
  sources?: Record<string, AiInsightSource>;
}

export type AiInsightIntentKind = 'chat' | 'lookup' | 'detail' | 'compare' | 'analysis' | 'report';

export interface AiInsightIntent {
  kind: AiInsightIntentKind;
  label: string;
  thinking: boolean;
  effort: string;
}

export type AiInsightTurnStatus = 'running' | 'done' | 'failed' | 'cancelled';

export interface AiInsightTurn {
  id: number;
  session_id: number;
  question: string;
  status: AiInsightTurnStatus;
  reasoning: string | null;
  answer_md: string | null;
  steps: AiInsightStep[];
  evidence: AiInsightEvidence[];
  verification?: AiInsightVerification | null;
  intent?: AiInsightIntentKind | null;
  follow_ups?: string[];
  scope_label: string | null;
  duration_ms: number | null;
  token_usage: Record<string, number> | null;
  error: string | null;
  created_at: string | null;
}

export interface AiInsightReport {
  id: number;
  system_app_id: number;
  session_id: number | null;
  title: string;
  prompt: string;
  status: 'queued' | 'running' | 'done' | 'failed';
  error: string | null;
  created_by: number;
  created_at: string | null;
  started_at: string | null;
  finished_at: string | null;
  duration_ms: number | null;
  has_docx: boolean;
  summary: string | null;
  structure?: AiInsightReportStructure | null;
  markdown?: string | null;
  steps?: AiInsightStep[];
  evidence?: AiInsightEvidence[];
}

export interface AiInsightReportStructure {
  title: string;
  summary: string;
  sections: {
    heading: string;
    body: string;
    table?: { columns: string[]; rows: string[][] };
  }[];
  conclusions: string[];
  suggestions: string[];
  caveats: string[];
  meta?: { system?: string; generated_at?: string; scope?: string; prompt?: string };
}

function headers(): Record<string, string> {
  const result: Record<string, string> = { 'Content-Type': 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) result.Authorization = Authorization;
  return result;
}

function url(path: string) {
  return `${getServiceBaseURL()}/api/v1/ai-generator/insight${path}`;
}

async function get<T>(path: string, params?: Record<string, unknown>): Promise<T> {
  const res = await axios.get<{ data: T }>(url(path), { headers: headers(), params });
  return res.data.data;
}

async function post<T>(path: string, body?: Record<string, unknown>, timeout = 3 * 60 * 1000) {
  try {
    const res = await axios.post<{ data: T }>(url(path), body ?? {}, { headers: headers(), timeout });
    notifyQuotaChanged();
    return res.data.data;
  } catch (error) {
    // 额度用完 / 套餐不含 AI：弹「去套餐中心」，再照常抛给调用方 toast
    handleQuotaError(error);
    throw error;
  }
}

async function del<T>(path: string): Promise<T> {
  const res = await axios.delete<{ data: T }>(url(path), { headers: headers() });
  return res.data.data;
}

// ---------- 系统 / 语义卡 ----------

export function fetchInsightSystems() {
  return get<AiInsightSystem[]>('/systems');
}

export function fetchInsightSemantics(systemAppId: number) {
  return get<AiInsightSemantic[]>(`/systems/${systemAppId}/semantics`);
}

export function refreshInsightSemantics(
  systemAppId: number,
  input: { source?: 'blueprint' | 'designer'; enrich?: boolean } = {},
) {
  return post<{ source: string; stats: Record<string, number>; enriched: number }>(
    `/systems/${systemAppId}/semantics/refresh`,
    input,
  );
}

// ---------- 会话 ----------

export function fetchInsightSessions(systemAppId?: number) {
  return get<AiInsightSession[]>('/sessions', systemAppId ? { system: systemAppId } : undefined);
}

export function createInsightSession(systemAppId: number, title?: string) {
  return post<AiInsightSession>('/sessions', { system_app_id: systemAppId, title }, 30 * 1000);
}

export function fetchInsightSession(sessionId: number) {
  return get<AiInsightSession & { turns: AiInsightTurn[] }>(`/sessions/${sessionId}`);
}

export function deleteInsightSession(sessionId: number) {
  return del<{ deleted: boolean }>(`/sessions/${sessionId}`);
}

export function fetchInsightTurns(sessionId: number) {
  return get<AiInsightTurn[]>(`/sessions/${sessionId}/turns`);
}

/** 单轮当前状态（运行中也带已落库的步骤 / 思考 / 半截回答）：SSE 被中间链路掐断时靠它轮询 */
export function fetchInsightTurn(sessionId: number, turnId: number) {
  return get<AiInsightTurn>(`/sessions/${sessionId}/turns/${turnId}`);
}

/** 非流式提问（备用：流式不可用时退化） */
export function askInsight(sessionId: number, question: string) {
  return post<AiInsightTurn>(`/sessions/${sessionId}/chat`, { question });
}

/** 用户点「停止」：服务端在下一个检查点停下，已查到的步骤和半截回答保留 */
export function cancelInsightTurn(sessionId: number, turnId: number) {
  return post<AiInsightTurn>(`/sessions/${sessionId}/turns/${turnId}/cancel`, {}, 15 * 1000);
}

export interface AiInsightStreamHandlers {
  /** 每收到一帧（含心跳 ping）都回调一次：调用方据此判断链路是不是被中间层攒住了 */
  onEvent?: (event: string) => void;
  onTurn?: (payload: { turn_id: number; session_id: number }) => void;
  onIntent?: (intent: AiInsightIntent) => void;
  onThinking?: (delta: string) => void;
  onStep?: (step: AiInsightStep) => void;
  onAnswer?: (delta: string) => void;
  onAnswerReset?: () => void;
  onEvidence?: (steps: AiInsightStep[]) => void;
  onFollowUps?: (items: string[]) => void;
  onDone?: (turn: AiInsightTurn) => void;
  onCancelled?: (turn: AiInsightTurn) => void;
  onError?: (message: string) => void;
  /** 用户点「停止」时 abort */
  signal?: AbortSignal;
}

/**
 * 流式提问。用 fetch 而不是 EventSource：EventSource 发不了 Authorization 头也发不了 POST。
 * 返回 false 表示代理层没有逐块转发（Content-Type 不是 event-stream），调用方应退化到 askInsight。
 */
export async function streamInsight(
  sessionId: number,
  question: string,
  handlers: AiInsightStreamHandlers,
): Promise<boolean> {
  const response = await fetch(url(`/sessions/${sessionId}/chat/stream`), {
    method: 'POST',
    headers: headers(),
    body: JSON.stringify({ question }),
    signal: handlers.signal,
  });

  if (!response.ok) {
    let message = `请求失败（${response.status}）`;
    let json: { message?: string; code?: string } | null = null;
    try {
      json = await response.json();
      if (json?.message) message = json.message;
    } catch {
      // 非 JSON 错误体
    }
    if (json && handleQuotaError(json)) {
      throw new AiQuotaError(json as AiQuotaErrorBody);
    }
    throw new Error(message);
  }

  if (!response.body) return false;
  if (!(response.headers.get('Content-Type') ?? '').includes('text/event-stream')) return false;

  const dispatch: Record<string, (payload: any) => void> = {
    turn: (p) => handlers.onTurn?.(p),
    intent: (p) => handlers.onIntent?.(p),
    thinking: (p) => handlers.onThinking?.(p.delta ?? ''),
    step: (p) => handlers.onStep?.(p),
    answer: (p) => handlers.onAnswer?.(p.delta ?? ''),
    answer_reset: () => handlers.onAnswerReset?.(),
    evidence: (p) => handlers.onEvidence?.(p.steps ?? []),
    follow_ups: (p) => handlers.onFollowUps?.(p.items ?? []),
    done: (p) => {
      notifyQuotaChanged();
      handlers.onDone?.(p.turn);
    },
    cancelled: (p) => {
      notifyQuotaChanged();
      handlers.onCancelled?.(p.turn);
    },
    error: (p) => handlers.onError?.(p.message ?? '查询失败'),
  };

  await readSse(response.body, (event, payload) => {
    handlers.onEvent?.(event);
    dispatch[event]?.(payload);
  });

  return true;
}

async function readSse(
  body: ReadableStream<Uint8Array>,
  onFrame: (event: string, payload: any) => void,
) {
  const reader = body.getReader();
  const decoder = new TextDecoder();
  let buffer = '';

  const handleFrame = (frame: string) => {
    let event = '';
    let data = '';
    frame.split('\n').forEach((line) => {
      if (line.startsWith(':')) return;
      if (line.startsWith('event: ')) event = line.slice(7).trim();
      else if (line.startsWith('data: ')) data += line.slice(6);
    });
    if (!event || !data) return;
    try {
      onFrame(event, JSON.parse(data));
    } catch {
      // 半截帧，忽略
    }
  };

  for (;;) {
    // eslint-disable-next-line no-await-in-loop -- 就是在等下一块字节
    const { done, value } = await reader.read();
    if (done) break;
    buffer += decoder.decode(value, { stream: true });
    const frames = buffer.split('\n\n');
    buffer = frames.pop() ?? '';
    frames.forEach(handleFrame);
  }
  if (buffer.trim()) handleFrame(buffer);
}

// ---------- 报告 ----------

export function fetchInsightReports(systemAppId?: number) {
  return get<AiInsightReport[]>('/reports', systemAppId ? { system: systemAppId } : undefined);
}

export function createInsightReport(input: {
  system_app_id: number;
  prompt: string;
  title?: string;
  session_id?: number | null;
}) {
  return post<AiInsightReport>('/reports', input, 30 * 1000);
}

export function fetchInsightReport(reportId: number) {
  return get<AiInsightReport>(`/reports/${reportId}`);
}

export function deleteInsightReport(reportId: number) {
  return del<{ deleted: boolean }>(`/reports/${reportId}`);
}

export function regenerateInsightReport(reportId: number, prompt?: string) {
  return post<AiInsightReport>(
    `/reports/${reportId}/regenerate`,
    prompt ? { prompt } : {},
    30 * 1000,
  );
}

/**
 * 拿报告 Word 的二进制。传 downloader 时服务端按「报告下载人」重新渲染封皮；
 * fresh=true 不填下载人也按当前版式重新渲染（在线编辑用，老报告存档的 docx 可能是旧版式）；
 * 都不传就是生成时存下的那份。
 */
export async function fetchInsightReportDocx(
  report: AiInsightReport,
  downloader?: string,
  fresh = false,
) {
  const params: Record<string, string> = { format: 'docx' };
  if (downloader) params.downloader = downloader;
  if (fresh) params.fresh = '1';
  const res = await axios.get<Blob>(url(`/reports/${report.id}/export`), {
    headers: headers(),
    params,
    responseType: 'blob',
    timeout: 120 * 1000,
  });
  const disposition = String(res.headers['content-disposition'] ?? '');
  let filename = `${report.title || 'report'}.docx`;
  // 优先取 RFC 5987 的 filename*=UTF-8''…（中文名），没有再退回 ASCII 的 filename=
  const match =
    /filename\*=UTF-8''([^;]+)/i.exec(disposition) ?? /filename="?([^";]+)"?/i.exec(disposition);
  if (match?.[1]) {
    try {
      filename = decodeURIComponent(match[1].trim());
    } catch {
      filename = match[1].trim();
    }
  }
  // 内容 + 版式的指纹（不填下载人时服务端才给）；WebOffice 据此判断同一份报告的源文件有没有变
  const fingerprint = String(res.headers['x-report-fingerprint'] ?? '') || undefined;
  return { blob: res.data, filename, fingerprint };
}

/**
 * 下载 Word：带 Authorization 头拿二进制再触发保存。
 * 服务端每次都按「报告下载人」重新渲染封皮（下载人 / 公司名称 / 下载时间），所以要等几秒。
 */
export async function downloadInsightReport(report: AiInsightReport, downloader: string) {
  const { blob, filename } = await fetchInsightReportDocx(report, downloader);
  const href = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = href;
  a.download = filename;
  document.body.appendChild(a);
  a.click();
  a.remove();
  setTimeout(() => URL.revokeObjectURL(href), 1000);
}
