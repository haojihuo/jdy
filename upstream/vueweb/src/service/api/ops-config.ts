import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/**
 * 平台后台 W4：功能配置总览（方案 product/admin-plan/A4 §2.2、§2.3）。
 *
 *   GET  /api/v1/ops/config/status   root 定时生成的脱敏快照（网关再投影、再扫一遍）
 *   POST /api/v1/ops/config/probe    「立即探测」：写触发文件，root 的 cron 每分钟检查，约 1–2 分钟后快照更新
 *
 * 只有平台企业的超管 / 管理员能调（网关 403）。快照里只有 SET / EMPTY / MISSING 与白名单值，**不含任何密钥**；
 * 前端也没有任何显示 / 输入密钥的地方。
 */

export type OpsStatus = 'red' | 'yellow' | 'green' | 'off' | 'absent' | 'na' | 'unknown';

/** ok = 正常；其余都按「状态未知」处理（fail-closed） */
export type OpsSnapshotState = 'ok' | 'stale' | 'missing' | 'unreadable' | 'invalid' | 'scan_failed' | 'secret_scan_failed';

export interface OpsKey {
  src: string;
  key: string;
  label: string;
  secret: boolean;
  state: 'SET' | 'EMPTY' | 'MISSING';
  value?: string;
  masked?: boolean;
  value_invalid?: boolean;
}

export interface OpsProbe {
  id: string;
  label: string;
  /** null = 没探测（地址没配之类） */
  ok: boolean | null;
  num: number | null;
  unit: 'min' | 'hour' | 'day' | 'pct' | null;
  code: number | null;
  ms: number | null;
  detail: string;
}

export interface OpsAction {
  id: string;
  label: string;
  available: boolean;
  reason: string;
}

export interface OpsModule {
  id: string;
  title: string;
  group: string;
  kind: 'env' | 'db' | 'code' | 'excluded';
  page: string | null;
  note: string | null;
  status: OpsStatus;
  conclusion: string;
  enabled: boolean | null;
  messages: { level: 'red' | 'yellow'; text: string }[];
  switch: { label: string; on: number; total: number } | null;
  keys: OpsKey[];
  probes: OpsProbe[];
  actions: OpsAction[];
  configure: { how: string | null; script: string | null; link: string | null };
}

export interface OpsSnapshot {
  state: OpsSnapshotState;
  fresh: boolean;
  age_seconds: number | null;
  stale_after_seconds: number;
  probe_pending: boolean;
  schema?: number;
  registry_version?: string;
  generated_ts?: number | null;
  generated_at?: string;
  duration_ms?: number;
  groups: { id: string; title: string }[];
  pages: Record<string, string>;
  sources: { id: string; label: string; state: 'present' | 'missing'; mtime: number | null }[];
  summary: Partial<Record<OpsStatus, number>>;
  modules: OpsModule[];
}

export interface OpsProbeResult {
  state: 'queued' | 'pending';
  requested_at: number;
  expect_within_seconds: number;
  min_interval_seconds: number;
}

function headers(): Record<string, string> {
  const result: Record<string, string> = { 'Content-Type': 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) result.Authorization = Authorization;
  return result;
}

function url(path: string) {
  return `${getServiceBaseURL()}/api/v1/ops/config${path}`;
}

export async function fetchOpsConfigStatus(): Promise<OpsSnapshot> {
  const res = await axios.get<{ data: OpsSnapshot }>(url('/status'), { headers: headers(), timeout: 30 * 1000 });
  return res.data.data;
}

export async function requestOpsConfigProbe(): Promise<OpsProbeResult> {
  const res = await axios.post<{ data: OpsProbeResult }>(url('/probe'), {}, { headers: headers(), timeout: 30 * 1000 });
  return res.data.data;
}

export function opsConfigErrorMessage(e: unknown, fallback = '加载失败'): string {
  const r = (e as { response?: { status?: number; data?: { message?: string; data?: { retry_after?: number } } } })?.response;
  if (r?.status === 429 && r.data?.data?.retry_after) return `刚探测过，${r.data.data.retry_after} 秒后可以再点`;
  if (r?.status === 403) return '该功能仅平台管理员可用';
  return r?.data?.message || (e as Error)?.message || fallback;
}
