import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/**
 * 待确认操作（契约 30 · 2.5）。
 *
 * 对话里说「把张三那条删掉」「以后编号都用年月开头」这类要动数据 / 规则 / 记忆的话，AI 只提出一张确认卡，
 * 人点了「确认执行」才落库。确认是抢占式的：重复点、两个页签同时点，服务端只执行一次。
 */

export type AiActionStatus = 'pending' | 'executing' | 'done' | 'failed' | 'rejected' | 'expired';

export type AiActionKind =
  | 'rule_create'
  | 'rule_update'
  | 'rule_toggle'
  | 'rule_delete'
  | 'demo_seed'
  | 'demo_clear'
  | 'record_create'
  | 'record_update'
  | 'record_delete'
  | 'memory_create'
  | 'memory_delete';

export interface AiActionColumn {
  key: string;
  label: string;
}

/** 一行里某一列的值；后端可能直接给标量，也可能给数组（多选） */
export type AiActionCells = Record<string, unknown> | unknown[];

export interface AiActionRow {
  before?: AiActionCells | null;
  after?: AiActionCells | null;
}

export interface AiPendingAction {
  id: number;
  kind: AiActionKind | string;
  title: string;
  summary: string;
  risk: 'normal' | 'danger';
  preview: {
    /** 列：{key,label} 或只有列名 */
    columns: Array<AiActionColumn | string>;
    rows: AiActionRow[];
    /** 一共影响几条；rows 可能只是前几条 */
    total: number;
    notes: string[];
  };
  status: AiActionStatus;
  result: Record<string, unknown> | null;
  expires_at: string | null;
  created_at: string | null;
  /** 跟在哪条 AI 消息下面；老接口没有 */
  message_id?: number | null;
}

function headers(): Record<string, string> {
  const result: Record<string, string> = { 'Content-Type': 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) result.Authorization = Authorization;
  return result;
}

function url(sessionId: number, path = '') {
  return `${getServiceBaseURL()}/api/v1/ai-generator/sessions/${sessionId}/actions${path}`;
}

export async function fetchActions(sessionId: number, status?: AiActionStatus): Promise<AiPendingAction[]> {
  const res = await axios.get<{ data: AiPendingAction[] }>(url(sessionId), {
    headers: headers(),
    params: status ? { status } : undefined,
    timeout: 30 * 1000,
  });
  return Array.isArray(res.data.data) ? res.data.data : [];
}

export async function fetchAction(sessionId: number, actionId: number): Promise<AiPendingAction> {
  const res = await axios.get<{ data: AiPendingAction }>(url(sessionId, `/${actionId}`), {
    headers: headers(),
    timeout: 30 * 1000,
  });
  return res.data.data;
}

export async function confirmPendingAction(sessionId: number, actionId: number): Promise<AiPendingAction> {
  const res = await axios.post<{ data: AiPendingAction }>(
    url(sessionId, `/${actionId}/confirm`),
    {},
    { headers: headers(), timeout: 120 * 1000 },
  );
  return res.data.data;
}

export async function rejectPendingAction(sessionId: number, actionId: number): Promise<AiPendingAction> {
  const res = await axios.post<{ data: AiPendingAction }>(
    url(sessionId, `/${actionId}/reject`),
    {},
    { headers: headers(), timeout: 30 * 1000 },
  );
  return res.data.data;
}
