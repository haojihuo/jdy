import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/**
 * AI 生成增强（契约 17 · AG1）：studio 的附件、联网调研笔记；企业的联网 / 附件开关；平台端模型主备。
 * 全部打在 ai-service 上（网关 /api/v1/ai-generator/* 原样透传到 /api/v1/ai/*）。
 *
 * 上传用 JSON（filename + content_base64）：网关透传 POST 时按 JSON 重发请求体，multipart 文件会丢。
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

// ---------- 类型 ----------

export type AiAttachmentStatus = 'pending' | 'processing' | 'done' | 'failed';

export interface AiAttachmentDigest {
  summary: string;
  forms: Array<{ name?: string; fields?: Array<{ name?: string; type?: string; note?: string } | string> }>;
  tables: Array<{ name?: string; columns?: string[] }>;
  flows: Array<{ name?: string; steps?: string[] }>;
  pages: Array<{ name?: string; elements?: string[] }>;
  notes: string[];
}

export interface AiAttachment {
  id: number;
  session_id: number;
  /** paste = 粘贴的长文字自动转成的附件（契约 30） */
  kind: 'image' | 'document' | 'paste';
  filename: string;
  ext: string;
  size_bytes: number;
  /** 消息里带的附件用的是 size，和 size_bytes 同义 */
  size?: number;
  /** 已随哪条消息发出；null = 还在输入框里没发 */
  message_id?: number | null;
  /** 粘贴文字的字数 */
  chars?: number | null;
  status: AiAttachmentStatus;
  error: string | null;
  extractor: string | null;
  model: string | null;
  digest: AiAttachmentDigest | null;
  created_at: string | null;
}

export type AiResearchStatus = 'pending' | 'done' | 'failed' | 'skipped';

export interface AiResearchSource {
  title: string;
  url: string;
  site_name?: string | null;
  date?: string | null;
}

export interface AiResearchNote {
  id: number;
  session_id: number;
  origin: 'manual' | 'auto';
  query: string;
  status: AiResearchStatus;
  summary: string;
  findings: Array<{ point: string; sources: number[] }>;
  sources: AiResearchSource[];
  error: string | null;
  points: number;
  created_at: string | null;
}

export interface AiSessionContext {
  attachments: AiAttachment[];
  research: AiResearchNote[];
  capabilities: {
    attachments: {
      enabled: boolean;
      /** 不能上传的原因（企业关了附件 / 未授权外部 AI），可直接给用户看；旧后端没有这个键 */
      disabled_reason?: string | null;
      /** 企业「外部 AI 授权」里的图片外发 / 文件外发（AIK） */
      images_allowed?: boolean;
      files_allowed?: boolean;
      image_ext: string[];
      doc_ext: string[];
      max_file_mb: number;
      max_session_mb: number;
      max_files: number;
      vision_available: boolean;
      file_extractor: 'kimi' | 'local';
    };
    research: {
      available: boolean;
      reason: string | null;
      message: string | null;
      used: number;
      max: number;
    };
  };
}

export interface AiContextSettings {
  web_search_enabled: boolean;
  attachments_enabled: boolean;
}

export interface AiModelEndpointStatus {
  id: string;
  provider: string;
  label: string;
  model: string;
  role: 'primary' | 'backup';
  configured: boolean;
  active: boolean;
  resting_until: number | null;
  recent_failures: number;
  last_success_at: number | null;
  last_failure: { at: number; error: string; reason?: string | null; reason_text?: string | null } | null;
}

export interface AiModelPurposeStatus {
  purpose: string;
  label: string;
  pinned: string | null;
  active: string | null;
  last_route: { endpoint: string; model: string; at: number } | null;
  endpoints: AiModelEndpointStatus[];
}

export interface AiModelsStatus {
  purposes: AiModelPurposeStatus[];
  breaker: { failures?: number; window?: number; rest?: number };
  kimi_configured: boolean;
  legacy_provider: string;
  /** 缺省主模型：deepseek = 首次部署安全阀（Kimi 只当备用）；kimi = Kimi 主 */
  primary?: 'deepseek' | 'kimi';
}

export interface AiModelProbeResult {
  endpoint: string;
  provider: string;
  label: string;
  purposes: string[];
  ok: boolean;
  model?: string;
  ms: number;
  json_ok?: boolean;
  note?: string | null;
  error?: string;
  status?: number | null;
  reason?: string;
  reason_text?: string;
}

// ---------- studio：附件与调研 ----------

export function fetchSessionContext(sessionId: number) {
  return get<AiSessionContext>(`/sessions/${sessionId}/context`);
}

/** 读文件成 base64（去掉 data: 前缀） */
export function readFileAsBase64(file: File): Promise<string> {
  return new Promise((resolve, reject) => {
    const reader = new FileReader();
    reader.onload = () => {
      const text = String(reader.result ?? '');
      resolve(text.includes(',') ? text.slice(text.indexOf(',') + 1) : text);
    };
    reader.onerror = () => reject(reader.error ?? new Error('读取文件失败'));
    reader.readAsDataURL(file);
  });
}

export async function uploadAttachment(sessionId: number, file: File) {
  const content = await readFileAsBase64(file);
  return send<AiAttachment>('post', `/sessions/${sessionId}/attachments`, { filename: file.name, content_base64: content }, 120 * 1000);
}

/** 文字 → base64（按 UTF-8） */
export function textToBase64(text: string): string {
  const bytes = new TextEncoder().encode(text);
  let binary = '';
  const step = 0x8000;
  for (let i = 0; i < bytes.length; i += step) {
    binary += String.fromCharCode(...bytes.subarray(i, i + step));
  }
  return btoa(binary);
}

/** 粘贴的长文字存成附件。origin=paste 的在本地解析，不走外部文件接口 */
export function uploadPastedText(sessionId: number, filename: string, text: string) {
  return send<AiAttachment>(
    'post',
    `/sessions/${sessionId}/attachments`,
    { filename, content_base64: textToBase64(text), origin: 'paste' },
    60 * 1000,
  );
}

/** 取回粘贴的原文（只有粘贴转成的附件能取） */
export async function fetchPastedText(sessionId: number, attachmentId: number): Promise<string> {
  const data = await get<{ text: string } | string>(`/sessions/${sessionId}/attachments/${attachmentId}/text`);
  return typeof data === 'string' ? data : data?.text ?? '';
}

export function retryAttachment(sessionId: number, attachmentId: number) {
  return send<AiAttachment>('post', `/sessions/${sessionId}/attachments/${attachmentId}/retry`);
}

export function deleteAttachment(sessionId: number, attachmentId: number) {
  return send<{ deleted: boolean }>('delete', `/sessions/${sessionId}/attachments/${attachmentId}`);
}

export function startResearch(sessionId: number, query: string) {
  return send<AiResearchNote>('post', `/sessions/${sessionId}/research`, { query });
}

// ---------- 企业开关 ----------

export function fetchContextSettings() {
  return get<AiContextSettings>('/context/settings');
}

export function saveContextSettings(input: Partial<AiContextSettings>) {
  return send<AiContextSettings>('put', '/context/settings', input);
}

// ---------- 平台：模型主备 ----------

export function fetchModelsStatus() {
  return get<AiModelsStatus>('/models/status');
}

export function pinModel(purpose: string, endpoint: string | null) {
  return send<AiModelPurposeStatus>('put', `/models/${purpose}/pin`, { endpoint });
}

export function probeModel(purpose: string, endpoint?: string) {
  return send<AiModelProbeResult>(
    'post',
    `/models/${purpose}/probe`,
    endpoint ? { endpoint } : {},
    90 * 1000,
  );
}

/** 对每个配了密钥的提供方各发一次极小的真实调用（点数记平台企业） */
export function probeProviders() {
  return send<{ results: AiModelProbeResult[]; primary: 'deepseek' | 'kimi'; kimi_ready: boolean }>(
    'post',
    '/models/probe-providers',
    {},
    180 * 1000,
  );
}

/** 后端错误体 {code, message} → 人话 */
export function contextErrorMessage(e: unknown, fallback = '操作失败'): string {
  const data = (e as { response?: { data?: { message?: string } } })?.response?.data;
  return data?.message || (e as Error)?.message || fallback;
}
