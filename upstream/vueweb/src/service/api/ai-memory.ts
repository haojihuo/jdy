import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/**
 * AI 记忆库（契约 30 · 2.6）：让 AI 记住的偏好和说法。
 * company = 整个企业都生效（要 AI 管理员才能改）；session = 只对这一套系统生效。
 */

export type AiMemoryScope = 'company' | 'session';

export interface AiMemory {
  id: number;
  scope: AiMemoryScope;
  session_id: number | null;
  content: string;
  enabled: boolean;
  /** manual = 自己加的；chat = 在对话里确认后记下的 */
  source: 'manual' | 'chat';
  created_by?: number | null;
  created_at?: string | null;
}

export const AI_MEMORY_MAX = 500;

function headers(): Record<string, string> {
  const result: Record<string, string> = { 'Content-Type': 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) result.Authorization = Authorization;
  return result;
}

function url(path: string) {
  return `${getServiceBaseURL()}/api/v1/ai-generator${path}`;
}

async function send<T>(method: 'get' | 'post' | 'put' | 'delete', path: string, body?: unknown): Promise<T> {
  const res = await axios.request<{ data: T }>({
    method,
    url: url(path),
    ...(method === 'get' ? {} : { data: body ?? {} }),
    headers: headers(),
    timeout: 30 * 1000,
  });
  return res.data.data;
}

/** 企业级的 + 这个会话自己的 */
export async function fetchMemories(sessionId: number): Promise<AiMemory[]> {
  const data = await send<AiMemory[] | { items?: AiMemory[] }>('get', `/memories?session=${sessionId}`);
  return Array.isArray(data) ? data : (data?.items ?? []);
}

export function createMemory(input: { scope: AiMemoryScope; session_id?: number; content: string }) {
  return send<AiMemory>('post', '/memories', input);
}

export function updateMemory(id: number, input: { content?: string; enabled?: boolean }) {
  return send<AiMemory>('put', `/memories/${id}`, input);
}

export function deleteMemory(id: number) {
  return send<unknown>('delete', `/memories/${id}`);
}

export function memoryErrorMessage(e: unknown, fallback = '操作失败'): string {
  const data = (e as { response?: { data?: { message?: string } } })?.response?.data;
  return data?.message || (e as Error)?.message || fallback;
}
