import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '@/service/request/shared';
import { you } from './words';
import type { CubeAiNext, CubeAiReportResult, CubeAiSpeed, CubeAiTicket, CubeAiVerifyResult } from '../contract';

/** 搭建接口，字段见 product/37 第 6.4 节。这里只管来往，不管界面 */

export interface Lease {
  token: string;
  epoch: number;
}

export interface LeaseGrant extends Lease {
  expires_at: string;
  renew_seconds: number;
}

export interface CubeStatus {
  enabled: boolean;
  can_use: boolean;
  reason: string | null;
  limits: { max_forms: number; lease_seconds: number; renew_seconds: number; poll_ms: number };
}

export interface CubeRun {
  id: number | string;
  system_app_id: number;
  session_id: number;
  status: 'planning' | 'running' | 'paused' | 'done' | 'stopped';
  pause_reason: string | null;
  pause_text?: string | null;
  plan_version: number;
  plan_complete: boolean;
  speed: CubeAiSpeed;
  progress: {
    forms_total: number;
    forms_done: number;
    flows_total: number;
    flows_done: number;
    steps_total: number;
    steps_done: number;
    batches_total?: number;
    batches_done?: number;
  };
  replans?: { free_used: number; free_limit: number };
  checklist?: CubeChecklist | null;
  /** 停在哪张；没给就用进度说 */
  current_name?: string | null;
  finished_at?: string | null;
}

export interface CubeSystemView {
  system: { id: number; name: string };
  eligible: boolean;
  block: { code: string; message: string } | null;
  forms_total: number;
  binding: { session_id: number } | null;
  lease: { holder_name: string; is_me: boolean; expires_in: number; can_takeover?: boolean } | null;
  resume: CubeRun | null;
}

export interface CubeChecklist {
  groups?: string[];
  forms: Array<{ key: string; name: string; node_type: 'form' | 'flow_form'; fields?: number | null }>;
  flows: Array<{ form: string; name: string; nodes?: number | null; note?: string | null }>;
  points: { min: number | null; max: number | null; balance: number | null; enough: boolean; affordable_forms?: number | null };
  seconds: Partial<Record<CubeAiSpeed, number>>;
  notes: string[];
  /** 点数不够时这次只搭前几张；null = 全部 */
  max_forms?: number | null;
}

export interface CubeSummaryItem {
  batch_id: string;
  kind: 'structure' | 'form' | 'approval';
  name: string;
  column_id: number | null;
  status: string;
  /** 只有没做成的才有 */
  reason?: string;
}

export interface CubeSummary {
  run?: CubeRun;
  points?: { used?: number | null } | null;
  built: CubeSummaryItem[];
  todo: CubeSummaryItem[];
  /** 发布之前还要人做的事，做完的不列 */
  checks: Array<{ text: string; go: 'approval' | 'publish' | string; column_id: number | null }>;
  /** 要手工补的设置、没搭的东西 */
  notes: string[];
}

export interface CubeEvent {
  id: number;
  type: string;
  at: string | null;
  data: Record<string, any>;
}

const BASE = '/api/v1/ai-generator/cube-build';

function headers(): Record<string, string> {
  const out: Record<string, string> = { 'Content-Type': 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) out.Authorization = Authorization;
  return out;
}

async function get<T>(path: string, params?: Record<string, unknown>): Promise<T> {
  const res = await axios.get<{ data: T }>(`${getServiceBaseURL()}${BASE}${path}`, { headers: headers(), params, timeout: 20000 });
  return res.data.data;
}

async function post<T>(path: string, body: Record<string, unknown> = {}, timeout = 60000): Promise<T> {
  const res = await axios.post<{ data: T }>(`${getServiceBaseURL()}${BASE}${path}`, body, { headers: headers(), timeout });
  return res.data.data;
}

export const cubeApi = {
  status: () => get<CubeStatus>('/status'),
  system: (app: number) => get<CubeSystemView>(`/systems/${app}`),
  open: (app: number) => post<{ session_id: number }>(`/systems/${app}/open`),
  lease: (app: number, body: { tab: string; token?: string; takeover?: boolean }) =>
    post<LeaseGrant>(`/systems/${app}/lease`, body),
  renew: (app: number, lease: Lease) => post<{ expires_at: string }>(`/systems/${app}/lease/renew`, { lease }, 8000),
  askLease: (app: number) => post<unknown>(`/systems/${app}/lease/request`),
  preview: (app: number, sessionId: number) =>
    post<{ checklist: CubeChecklist } | CubeChecklist>(`/systems/${app}/preview`, { session_id: sessionId }),
  start: (body: { system_app_id: number; session_id: number; speed: CubeAiSpeed; lease: Lease; client_id: string; max_forms?: number }) =>
    post<{ run: CubeRun } | CubeRun>('/runs', body),
  runs: (app: number) => get<CubeRun[]>('/runs', { system_app_id: app }),
  claim: (id: string, lease: Lease, fresh: boolean) =>
    post<{ batch: any | null; wait: { reason: 'drawing' | 'done' | 'paused'; retry_ms?: number; say?: string } | null }>(
      `/runs/${id}/claim`,
      { lease, ...(fresh ? { fresh: true } : {}) },
    ),
  ticket: (id: string, step: string, lease: Lease, base?: number | string | null) =>
    post<CubeAiTicket>(`/runs/${id}/steps/${encodeURIComponent(step)}/ticket`, { lease, ...(base ? { base } : {}) }, 15000),
  receipts: (id: string, lease: Lease, receipts: unknown[]) =>
    post<CubeAiReportResult & { run?: CubeRun; next: CubeAiNext }>(`/runs/${id}/receipts`, { lease, receipts }, 20000),
  verify: (id: string, step: string, lease: Lease) =>
    post<CubeAiVerifyResult>(`/runs/${id}/steps/${encodeURIComponent(step)}/verify`, { lease }, 20000),
  replan: (id: string, lease: Lease, body: { batch_id: string | number; reason: string; current?: unknown }) =>
    post<{ batch: any | null; changes?: string[]; next?: CubeAiNext; question?: string }>(`/runs/${id}/replan`, { lease, ...body }, 120000),
  pause: (id: string, lease: Lease, reason: string, text?: string) =>
    post<unknown>(`/runs/${id}/pause`, { lease, reason, ...(text ? { text } : {}) }, 15000),
  resume: (id: string, lease: Lease) => post<{ run?: CubeRun; changes?: string[] }>(`/runs/${id}/resume`, { lease }),
  stop: (id: string) => post<unknown>(`/runs/${id}/stop`),
  speed: (id: string, speed: CubeAiSpeed) => post<unknown>(`/runs/${id}/speed`, { speed }, 15000),
  retract: (id: string, batch: string | number, lease: Lease) =>
    post<{ cleanup: 'canvas' | 'user_delete'; column_id?: number | null }>(`/runs/${id}/batches/${batch}/retract`, { lease }),
  events: (id: string, after: number) => get<{ events: CubeEvent[]; next_after: number; run?: CubeRun }>(`/runs/${id}/events`, { after, limit: 100 }),
  summary: (id: string) => get<CubeSummary>(`/runs/${id}/summary`),
};

/** 关页面时顺手放掉执行权。普通请求会被浏览器掐断，keepalive 的不会；没送到也不要紧，30 秒后自己失效 */
export function releaseOnLeave(app: number, lease: Lease) {
  try {
    void fetch(`${getServiceBaseURL()}${BASE}/systems/${app}/lease/release`, {
      method: 'POST',
      keepalive: true,
      headers: headers(),
      body: JSON.stringify({ lease }),
    }).catch(() => undefined);
  } catch {
    // 同上
  }
}

export interface CubeError {
  code: string;
  message: string;
  status: number;
  holder: string;
}

const PLAIN: Record<number, string> = {
  401: '登录已过期，请重新登录后接着搭',
  403: '没有权限做这一步',
  404: '没有找到，可能已经被删除',
  429: '操作太快了，请过几秒再试',
  500: '服务器出了点问题，请稍后再试',
  502: '服务正在重启，请稍后再试',
  503: '服务暂时忙不过来，请稍后再试',
};

/** 把任何错误变成一句能给用户看的话。连不上服务器时 code = OFFLINE */
export function cubeError(error: unknown, fallback = '没有成功，请再试一次'): CubeError {
  if (axios.isAxiosError(error)) {
    const status = error.response?.status ?? 0;
    if (!status) return { code: 'OFFLINE', message: '网络断了，恢复后可以从这里接着搭', status, holder: '' };
    const body = (error.response?.data ?? {}) as { code?: string; message?: string; holder?: { holder_name?: string } };
    const holder = body.holder?.holder_name ?? '';
    const said = typeof body.message === 'string' && /[一-龥]/.test(body.message) ? you(body.message) : '';
    return { code: status === 401 ? 'OFFLINE' : (body.code ?? ''), message: said || PLAIN[status] || fallback, status, holder };
  }
  return { code: '', message: fallback, status: 0, holder: '' };
}
