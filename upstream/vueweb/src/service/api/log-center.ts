import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/**
 * 日志中心接口（平台后台 X2；契约 product/23 X2 / E5，设计 product/admin-plan/A3 §2.5 / §2.6，交接单 product/admin-handoff/X2.md）。
 *
 *   /api/v1/platform/logs/{login|audit|events|security|access|sys/...}   平台端，网关转 log-service 查询 API（只放平台企业超管 / 管理员）
 *   /api/v1/platform/logs/exports[/{id}[/download]]                      平台端异步导出（L2：原因 + 确认）
 *   /api/v1/tenant/logs/{context|login|my-login|audit|platform-ops}      企业端，网关按登录企业 / 本人强制过滤，E5 权益在网关判
 *   /api/v1/tenant/logs/exports[/{id}[/download]]                        企业端异步导出
 *   /api/v1/billing/admin/companies/{id}/ledger、/billing/admin/reports/usage   计费流水回源 billing（已有接口）
 *
 * 系统运行 / 最近日志（X1 LG4 / LG5）的路径集中写在 SYS_ENDPOINTS；接口还没部署（404）时页面显示「尚未上线」。
 */

export type LogScope = 'platform' | 'tenant';
export type PlatformLogKind = 'login' | 'audit' | 'events' | 'security' | 'access';
export type TenantLogKind = 'login' | 'my-login' | 'audit' | 'platform-ops';
export type LogKind = PlatformLogKind | TenantLogKind;

export type LogRow = Record<string, any> & { id?: number | string; at?: string; at_utc?: string };

export interface LogPage {
  items: LogRow[];
  page: number;
  per_page: number;
  total: number;
  from?: string;
  to?: string;
  tier?: 'basic' | 'full';
  days?: number;
}

export interface TenantLogContext {
  role: string;
  is_admin: boolean;
  is_super: boolean;
  tier: 'basic' | 'full';
  days: number;
  basic_days: number;
  full_days: number;
  can: { login_all: boolean; operation: boolean; platform_ops: boolean; delegation: boolean; export: boolean };
}

export interface LogExportJob {
  id: string;
  kind: string;
  status: 'pending' | 'running' | 'done' | 'failed' | 'expired';
  rows: number;
  total: number | null;
  truncated: boolean;
  max_rows: number;
  size: number;
  reason: string | null;
  filters: Record<string, unknown> | null;
  error: string | null;
  created_at: string | null;
  finished_at: string | null;
  expires_at: string | null;
}

/** 接口错误：带后端 code（如 FEATURE_NOT_IN_PLAN、LOG_RANGE_TOO_WIDE）与 HTTP 状态 */
export class LogApiError extends Error {
  code: string;

  status: number;

  data: unknown;

  constructor(message: string, code: string, status: number, data?: unknown) {
    super(message);
    this.code = code;
    this.status = status;
    this.data = data;
  }
}

/**
 * X1 LG4 / LG5 的系统运行查询路径（相对 /api/v1/platform/logs/ → log-service /api/v1/log/admin/）。
 * 按 X1 的 SysQueryController（2026-12-08 在制版）对齐；X1 定稿若改名只改这里。
 */
export const SYS_ENDPOINTS = {
  top: 'sys/top',
  digest: 'sys/digest',
  trend: 'sys/trend',
  jobs: 'sys/jobs',
  jobRuns: 'sys/job-runs',
  health: 'sys/health',
  sync: 'sys/sync',
  tailKeys: 'sys/tail',
  tail: (key: string) => `sys/tail/${encodeURIComponent(key)}`,
} as const;

const PLATFORM = '/api/v1/platform/logs';
const TENANT = '/api/v1/tenant/logs';

function headers(): Record<string, string> {
  const h: Record<string, string> = { Accept: 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) h.Authorization = Authorization;
  return h;
}

function toError(e: unknown): LogApiError {
  if (e instanceof LogApiError) return e;
  const resp = (e as { response?: { status?: number; data?: any } })?.response;
  if (resp) {
    const body = resp.data ?? {};
    const code = typeof body.code === 'string' ? body.code : `HTTP_${resp.status ?? 0}`;
    const msg = typeof body.message === 'string' && body.message ? body.message : resp.status === 404 ? '接口不存在' : '加载失败';
    return new LogApiError(msg, code, resp.status ?? 0, body.data);
  }
  return new LogApiError((e as Error)?.message || '网络异常', 'NETWORK', 0);
}

function unwrap<T>(body: any): T {
  if (body && typeof body === 'object' && 'code' in body && 'data' in body) {
    const c = body.code;
    if (c !== 'OK' && c !== 0 && c !== '0' && c !== null && c !== undefined) {
      throw new LogApiError(body.message || '加载失败', String(c), 200, body.data);
    }
    return body.data as T;
  }
  return body as T;
}

/** 空值、空串不发；数组 / 对象不发 */
export function cleanParams(params: Record<string, unknown>): Record<string, string | number> {
  const out: Record<string, string | number> = {};
  Object.entries(params).forEach(([k, v]) => {
    if (v === null || v === undefined) return;
    if (typeof v === 'number') {
      if (Number.isFinite(v)) out[k] = v;
      return;
    }
    if (typeof v === 'string') {
      const s = v.trim();
      if (s !== '') out[k] = s;
    }
  });
  return out;
}

async function get<T>(path: string, params?: Record<string, unknown>): Promise<T> {
  try {
    const { data } = await axios.get(`${getServiceBaseURL()}${path}`, { headers: headers(), params: params ? cleanParams(params) : undefined });
    return unwrap<T>(data);
  } catch (e) {
    throw toError(e);
  }
}

async function post<T>(path: string, body: unknown): Promise<T> {
  try {
    const { data } = await axios.post(`${getServiceBaseURL()}${path}`, body, { headers: { ...headers(), 'Content-Type': 'application/json' } });
    return unwrap<T>(data);
  } catch (e) {
    throw toError(e);
  }
}

export function normalizeLogPage(data: unknown): LogPage {
  const obj = (data ?? {}) as Partial<LogPage>;
  const items = Array.isArray(obj.items) ? obj.items : Array.isArray(data) ? (data as LogRow[]) : [];
  return {
    ...obj,
    items,
    page: Number(obj.page ?? 1) || 1,
    per_page: Number(obj.per_page ?? items.length) || 20,
    total: typeof obj.total === 'number' ? obj.total : items.length,
  };
}

// ------------------------------------------------------------------ 平台端

export async function fetchPlatformLogs(path: string, params: Record<string, unknown> = {}): Promise<LogPage> {
  return normalizeLogPage(await get<unknown>(`${PLATFORM}/${path}`, params));
}

/** 原样拿（系统运行等形状未定的接口） */
export function fetchPlatformRaw<T = unknown>(path: string, params: Record<string, unknown> = {}): Promise<T> {
  return get<T>(`${PLATFORM}/${path}`, params);
}

// ------------------------------------------------------------------ 企业端

export function fetchTenantLogContext(): Promise<TenantLogContext> {
  return get<TenantLogContext>(`${TENANT}/context`);
}

export async function fetchTenantLogs(kind: TenantLogKind, params: Record<string, unknown> = {}): Promise<LogPage> {
  return normalizeLogPage(await get<unknown>(`${TENANT}/${kind}`, params));
}

// ------------------------------------------------------------------ 导出

function exportBase(scope: LogScope) {
  return scope === 'platform' ? `${PLATFORM}/exports` : `${TENANT}/exports`;
}

export function createLogExport(
  scope: LogScope,
  input: { kind: string; filters: Record<string, unknown>; reason: string },
): Promise<LogExportJob> {
  return post<LogExportJob>(exportBase(scope), { kind: input.kind, filters: cleanParams(input.filters), reason: input.reason, confirm: true });
}

export async function fetchLogExports(scope: LogScope): Promise<LogExportJob[]> {
  const data = await get<{ items?: LogExportJob[] }>(exportBase(scope));
  return Array.isArray(data?.items) ? data.items : [];
}

export function fetchLogExport(scope: LogScope, id: string): Promise<LogExportJob> {
  return get<LogExportJob>(`${exportBase(scope)}/${encodeURIComponent(id)}`);
}

/** 下载（带登录令牌取 blob，再触发浏览器保存）；错误体是 JSON 时解析出 message */
export async function downloadLogExport(scope: LogScope, job: LogExportJob): Promise<void> {
  let blob: Blob;
  try {
    const resp = await axios.get(`${getServiceBaseURL()}${exportBase(scope)}/${encodeURIComponent(job.id)}/download`, {
      headers: headers(),
      responseType: 'blob',
    });
    blob = resp.data as Blob;
  } catch (e) {
    const data = (e as { response?: { data?: unknown; status?: number } })?.response?.data;
    if (data instanceof Blob) {
      try {
        const body = JSON.parse(await data.text());
        throw new LogApiError(body?.message || '下载失败', String(body?.code ?? 'DOWNLOAD_FAILED'), 0);
      } catch (inner) {
        if (inner instanceof LogApiError) throw inner;
      }
    }
    throw toError(e);
  }
  const a = document.createElement('a');
  a.href = URL.createObjectURL(blob);
  a.download = `logs-${job.kind}-${job.id.slice(-8)}.csv`;
  a.click();
  window.setTimeout(() => URL.revokeObjectURL(a.href), 1000);
}

// ------------------------------------------------------------------ 计费流水（回源 billing）

export interface BillingLedgerPage {
  company_id: number;
  wallet?: { cash_cents: number; gift_cents: number; frozen_cents: number };
  items: Array<Record<string, any>>;
  total: number;
  page: number;
  limit: number;
}

export async function fetchBillingLedger(companyId: number, params: Record<string, unknown>): Promise<BillingLedgerPage> {
  const data = await get<BillingLedgerPage>(`/api/v1/billing/admin/companies/${companyId}/ledger`, params);
  return { ...data, items: Array.isArray(data?.items) ? data.items : [], total: Number(data?.total ?? 0) };
}

export async function fetchBillingUsageTop(params: { month?: string; meter?: string; limit?: number }) {
  const data = await get<{ month?: string; items?: Array<Record<string, any>> }>('/api/v1/billing/admin/reports/usage', params);
  return { month: data?.month ?? '', items: Array.isArray(data?.items) ? data.items : [] };
}
