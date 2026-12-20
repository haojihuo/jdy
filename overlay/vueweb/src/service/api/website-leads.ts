import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/**
 * 企业官网「没送达的留言」（G4 2026-12-19）：site-service routes/site-leads.php，经网关 /api/v1/website/leads/*。
 * 留言写进绑定表单失败（表单被删、字段改过、必填项留言里没有）或还在自动重试时，内容加密留在官网服务里；
 * 官网管理员在概览卡片里能看、能重新投递、能标记已处理。只有官网管理员能调（site-service 判）。
 */

export interface UndeliveredLead {
  id: number;
  /** failed = 表单拒收 / 放弃自动重试；pending = 还在自动重试 */
  status: 'failed' | 'pending';
  reason: string;
  attempts: number;
  readable: boolean;
  fields: { label: string; value: string }[];
  created_at: string | null;
  updated_at: string | null;
}

export interface UndeliveredLeads {
  failed: number;
  pending: number;
  items: UndeliveredLead[];
}

function url(path: string): string {
  return `${getServiceBaseURL()}/api/v1/website/leads${path}`;
}

function headers(): Record<string, string> {
  const h: Record<string, string> = { Accept: 'application/json', 'Content-Type': 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) h.Authorization = Authorization;
  return h;
}

function unwrap<T>(body: unknown): T {
  const b = body as { data?: T } | null;
  return (b && typeof b === 'object' && 'data' in b ? b.data : body) as T;
}

export async function fetchUndeliveredLeads(): Promise<UndeliveredLeads> {
  const { data } = await axios.get(url('/undelivered'), { headers: headers() });
  const v = unwrap<Partial<UndeliveredLeads> | null>(data) || {};
  return {
    failed: Number(v.failed) || 0,
    pending: Number(v.pending) || 0,
    items: Array.isArray(v.items) ? (v.items as UndeliveredLead[]) : [],
  };
}

export async function retryUndeliveredLead(id: number): Promise<{ status: string; reason: string }> {
  const { data } = await axios.post(url(`/${id}/retry`), {}, { headers: headers() });
  const v = unwrap<{ status?: string; reason?: string } | null>(data) || {};
  return { status: String(v.status || ''), reason: String(v.reason || '') };
}

export async function dismissUndeliveredLead(id: number): Promise<void> {
  await axios.post(url(`/${id}/dismiss`), {}, { headers: headers() });
}
