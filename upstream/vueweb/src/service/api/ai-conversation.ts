import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/**
 * R3 对话上下文：这个对话「AI 记得什么」、手动整理、清空 / 新开话题。
 * 工作台会话、AI 问数会话、教程问答会话各一套，接口形状一样（网关 /api/v1/ai-generator/* 透传到 ai-service）。
 */

export type AiConversationKind = 'studio' | 'insight' | 'guide';

export interface AiConversationView {
  kind: AiConversationKind;
  /** 条（工作台按消息算）或 轮（问数、教程问答按一问一答算） */
  unit: string;
  /** 较早对话整理成的要点；还没整理过是 null */
  summary: string | null;
  /** 用户提过的要求 */
  constraints: string[];
  /** 已经定下的事 */
  decisions: string[];
  /** AI 现在记得原话的条数 */
  kept_count: number;
  /** 已经整理进要点的条数（累计） */
  folded_count: number;
  /** 超出上限、下一句话会自动整理的条数 */
  waiting_count: number;
  recent: Array<{ lines: Array<{ role: 'user' | 'ai'; text: string }> }>;
  used_chars: number;
  budget_chars: number;
  used_percent: number;
  auto_limit: { count: number; chars: number; keep: number };
  can_compress: boolean;
  compress_count: number;
  points_total: number;
  compressed_at: string | null;
  cleared_at: string | null;
  /** 新开话题以后还没整理过 */
  fresh_after_clear?: boolean;
  /** 只有工作台有：这次对话发过的附件，以及此刻 AI 能不能读 */
  attachments: Array<{ id: number; filename: string; in_use: boolean }>;
  /** 整理 / 清空之后带回来的结果说明 */
  result?: { status: 'done' | 'too_short' | 'failed' | 'cleared'; message: string };
}

const ROOTS: Record<AiConversationKind, string> = {
  studio: '/api/v1/ai-generator/sessions',
  insight: '/api/v1/ai-generator/insight/sessions',
  guide: '/api/v1/ai-generator/platform-content/guide/sessions',
};

function headers(): Record<string, string> {
  const result: Record<string, string> = { 'Content-Type': 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) result.Authorization = Authorization;
  return result;
}

function url(kind: AiConversationKind, sessionId: number, tail = '') {
  return `${getServiceBaseURL()}${ROOTS[kind]}/${sessionId}/conversation${tail}`;
}

export async function fetchConversation(kind: AiConversationKind, sessionId: number): Promise<AiConversationView> {
  const res = await axios.get<{ data: AiConversationView }>(url(kind, sessionId), { headers: headers(), timeout: 30 * 1000 });
  return res.data.data;
}

/** 手动整理：较早的对话交给 AI 并成要点（会用掉少量点数），最近两条原话保留 */
export async function compressConversation(kind: AiConversationKind, sessionId: number): Promise<AiConversationView> {
  const res = await axios.post<{ data: AiConversationView }>(url(kind, sessionId, '/compress'), {}, { headers: headers(), timeout: 120 * 1000 });
  return res.data.data;
}

/** 清空 / 新开话题：之前的对话不再交给 AI（对话记录还在，系统不受影响） */
export async function clearConversation(kind: AiConversationKind, sessionId: number): Promise<AiConversationView> {
  const res = await axios.post<{ data: AiConversationView }>(url(kind, sessionId, '/clear'), {}, { headers: headers(), timeout: 30 * 1000 });
  return res.data.data;
}

export function conversationErrorMessage(e: unknown, fallback = '操作失败'): string {
  const data = (e as { response?: { data?: { message?: string } } })?.response?.data;
  // 只用后端给的中文说明；网络错误、超时这类英文原文不给用户看（复测 L3）
  const msg = typeof data?.message === 'string' ? data.message.trim() : '';
  return msg && /[\u4e00-\u9fa5]/.test(msg) ? msg : fallback;
}
