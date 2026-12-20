import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/**
 * 平台后台 Y5：配置变更单（A4 §2.4 B 类 / C9；契约 product/24 Y5、F4、F7；交接单 product/admin-handoff/Y5.md）。
 *
 *   GET  /api/v1/ops/config-changes/catalog          可在线修改的键（首批 5 个枚举键）+ 当前值 + 执行器开关 / 2FA 状态
 *   GET  /api/v1/ops/config-changes?status=pending|open|history|all
 *   GET  /api/v1/ops/config-changes/{id}
 *   POST /api/v1/ops/config-changes                  提交 {key, value, reason}（L3：带 X-Ops-Verify-Token）
 *   POST /api/v1/ops/config-changes/{id}/approve     复核通过（L3：两位不同员工，都不是提交人）
 *   POST /api/v1/ops/config-changes/{id}/reject      拒绝 {reason}
 *   POST /api/v1/ops/config-changes/{id}/withdraw    撤回（提交人）
 *
 * 新值只能从登记表给的枚举里选；页面上没有任何自由输入值的地方，也不显示任何密钥。真正改 jdy2.conf 的是服务器 root 执行器。
 */

export type ConfigChangeStatus = 'pending' | 'approved' | 'running' | 'succeeded' | 'failed' | 'rejected' | 'withdrawn' | 'expired';

export interface ConfigChangeKey {
  key: string;
  label: string;
  module_id: string;
  module_title: string;
  values: string[];
  script: string;
  level: string;
  why: string;
  current: { state: 'SET' | 'EMPTY' | 'MISSING' | 'UNKNOWN'; value: string | null };
  open_change_id: number | null;
}

export interface ConfigChangeCatalog {
  enabled: boolean;
  executor_enabled: boolean;
  required_approvals: number;
  approve_ttl_hours: number;
  second_factor_header: string;
  second_factor_ready: boolean;
  snapshot_fresh: boolean;
  keys: ConfigChangeKey[];
}

export interface ConfigChange {
  id: number;
  status: ConfigChangeStatus;
  title: string;
  summary: string;
  effect: string;
  subject: { type: string; id: string; label: string };
  note: string | null;
  requested_by: number;
  requested_by_name: string | null;
  requested_at: string | null;
  requested_by_me: boolean;
  reviewed_by: number | null;
  reviewed_by_name: string | null;
  reviewed_at: string | null;
  review_note: string | null;
  reviews: { by: number; name: string | null; at: string | null; note: string | null }[];
  diff: { key: string; label: string; kind: 'value'; before: string | null; after: string }[];
  actions: { approve: boolean; reject: boolean; withdraw: boolean };
  closed: { by_name: string | null; at: string | null; reason: string | null } | null;
  exec: { claimed_at: string | null; finished_at: string | null; result: string | null; rc: number | null; detail: string | null; backup: string | null };
  meta: {
    config_key: string;
    module_id: string | null;
    script: string | null;
    level: string;
    old_state: string;
    approvals: number;
    required_approvals: number;
    approved_at: string | null;
    version: number;
  };
}

export const CONFIG_CHANGES_BASE = '/api/v1/ops/config-changes';

function headers(extra: Record<string, string> = {}): Record<string, string> {
  const result: Record<string, string> = { 'Content-Type': 'application/json', ...extra };
  const Authorization = getAuthorization();
  if (Authorization) result.Authorization = Authorization;
  return result;
}

function url(path: string) {
  return `${getServiceBaseURL()}${CONFIG_CHANGES_BASE}${path}`;
}

export async function fetchConfigChangeCatalog(): Promise<ConfigChangeCatalog> {
  const res = await axios.get<{ data: ConfigChangeCatalog }>(url('/catalog'), { headers: headers(), timeout: 30 * 1000 });
  return res.data.data;
}

export async function fetchConfigChanges(status: 'pending' | 'open' | 'history' | 'all' = 'all', limit = 50): Promise<{ items: ConfigChange[]; pending_count: number }> {
  const res = await axios.get<{ data: { items: ConfigChange[]; pending_count: number } }>(url(`?status=${status}&limit=${limit}`), {
    headers: headers(),
    timeout: 30 * 1000,
  });
  return res.data.data;
}

export async function submitConfigChange(body: { key: string; value: string; reason: string }, verify: Record<string, string>): Promise<ConfigChange> {
  const res = await axios.post<{ data: ConfigChange }>(url(''), body, { headers: headers(verify), timeout: 30 * 1000 });
  return res.data.data;
}

export async function actOnConfigChange(
  id: number,
  action: 'approve' | 'reject' | 'withdraw',
  body: Record<string, unknown>,
  verify: Record<string, string>,
): Promise<ConfigChange> {
  const res = await axios.post<{ data: ConfigChange }>(url(`/${encodeURIComponent(String(id))}/${action}`), body, {
    headers: headers(verify),
    timeout: 30 * 1000,
  });
  return res.data.data;
}

/** 双审组件（components/admin-review）的请求函数：把 X4 同形路径 {base}/changes… 映射到本模块的路径，并给写请求带上 2FA 凭证头 */
export function configChangeReviewRequest(getVerify: () => Promise<Record<string, string>>) {
  return async (method: 'get' | 'post', path: string, body?: unknown): Promise<unknown> => {
    const real = path.replace(`${CONFIG_CHANGES_BASE}/changes`, CONFIG_CHANGES_BASE);
    const extra = method === 'post' ? await getVerify() : {};
    const res = await axios.request<{ data?: unknown }>({
      method,
      url: `${getServiceBaseURL()}${real}`,
      data: method === 'post' ? (body ?? {}) : undefined,
      headers: headers(extra),
      timeout: 30 * 1000,
    });
    return res.data?.data;
  };
}

export function configChangeErrorMessage(e: unknown, fallback = '操作失败'): string {
  const r = (e as { response?: { status?: number; data?: { code?: string; message?: string } } })?.response;
  if (r?.status === 403 && r.data?.code === 'PLATFORM_ONLY') return '该功能仅平台管理员可用';
  return r?.data?.message || (e as Error)?.message || fallback;
}

/** 2FA 凭证失效 / 缺失（网关 ops.perm 428 OPS_STEP_UP_REQUIRED，或本模块 403 OPS_2FA_REQUIRED）：清缓存后可重试一次 */
export function isStepUpError(e: unknown): boolean {
  const r = (e as { response?: { status?: number; data?: { code?: string } } })?.response;
  return r?.status === 428 || r?.data?.code === 'OPS_2FA_REQUIRED' || r?.data?.code === 'OPS_STEP_UP_REQUIRED';
}
