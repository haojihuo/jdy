import { ElMessageBox } from 'element-plus';
import axios from 'axios';
import { router } from '@/router';
import { getAuthorization } from '@/service/request/shared';
import { getServiceBaseURL } from '@/utils/service';

/**
 * 套餐 AI 额度（点 / 月）。
 *
 * ai-service 按自然月记账：1 点 ≈ 1,000 token（推理模型加权），套餐里的 ai_traffic_quota 就是每月上限。
 * 额度用完后调模型的接口返回 409 AI_QUOTA_EXCEEDED；套餐不含 AI（额度 0）返回 403 AI_NOT_IN_PLAN。
 * 这里统一：取摘要、识别这两类错误、弹「去套餐中心」、广播「额度变了」让徽章刷新。
 */

export type AiQuotaScene = 'generate' | 'modify' | 'chat' | 'demo' | 'expert' | 'insight' | 'report' | 'other';

export interface AiQuotaSummary {
  company_id: number;
  period: string;
  limit: number;
  used: number;
  /** -1 = 不限 */
  remaining: number;
  percent: number;
  unlimited: boolean;
  in_plan: boolean;
  /** 实际会拦（开关打开 + 套餐查得到 + 非不限） */
  enforced: boolean;
  warn: boolean;
  exhausted: boolean;
  resets_at: string;
  resets_at_label: string;
  tokens_per_point: number;
  plan_id: number | null;
  plan_available: boolean;
  scenes?: Partial<Record<AiQuotaScene, number>>;
  scene_labels?: Record<string, string>;
  months?: { period: string; points: number; calls: number }[];
  /** FXQ：统一点数模式（数据来自 /billing/points/overview，和费用中心「点数」页、开工冻结同一个数） */
  points_mode?: boolean;
  /** 点数模式：现在可用（套餐赠送剩余 + 买的点，已扣掉冻结中的） */
  available?: number;
  /** 点数模式：本月套餐赠送还剩 */
  plan_left?: number;
  /** 点数模式：买的点还剩 */
  pack_left?: number;
  /** 点数模式：冻结中（做完按实际结算，失败全退） */
  held?: number;
}

export interface AiQuotaErrorBody {
  code: 'AI_QUOTA_EXCEEDED' | 'AI_NOT_IN_PLAN';
  message: string;
  quota?: Partial<AiQuotaSummary>;
}

/** 额度被消耗 / 被拒后广播，徽章监听它刷新 */
export const AI_QUOTA_CHANGED = 'ai-quota:changed';

export function notifyQuotaChanged() {
  if (typeof window !== 'undefined') window.dispatchEvent(new CustomEvent(AI_QUOTA_CHANGED));
}

export async function fetchAiQuota(): Promise<AiQuotaSummary> {
  const headers: Record<string, string> = { 'Content-Type': 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) headers.Authorization = Authorization;
  const res = await axios.get<{ data: AiQuotaSummary }>(`${getServiceBaseURL()}/api/v1/ai-generator/quota`, {
    headers,
  });
  return res.data.data;
}

/** axios 错误 / fetch 的 JSON 错误体 → 额度错误；不是则 null */
export function resolveQuotaError(error: unknown): AiQuotaErrorBody | null {
  let body: unknown = null;
  if (axios.isAxiosError(error)) {
    body = error.response?.data;
  } else if (error && typeof error === 'object' && 'code' in error) {
    body = error;
  }
  if (!body || typeof body !== 'object') return null;
  const code = (body as { code?: unknown }).code;
  if (code !== 'AI_QUOTA_EXCEEDED' && code !== 'AI_NOT_IN_PLAN') return null;
  return body as AiQuotaErrorBody;
}

/** streamInsight 这类用 fetch 的地方：抛出的 Error 上挂了 code，这里也认 */
export class AiQuotaError extends Error {
  code: AiQuotaErrorBody['code'];

  quota?: Partial<AiQuotaSummary>;

  constructor(body: AiQuotaErrorBody) {
    super(body.message);
    this.name = 'AiQuotaError';
    this.code = body.code;
    this.quota = body.quota;
  }
}

let dialogOpen = false;

/**
 * 额度错误弹窗：一次只弹一个（流水线并发多次请求时不会叠一摞），带「去套餐中心」。
 * 返回 true 表示这是额度错误且已处理，调用方不必再 toast。
 */
export function handleQuotaError(error: unknown): boolean {
  const body = resolveQuotaError(error);
  if (!body) return false;
  notifyQuotaChanged();
  if (dialogOpen) return true;
  dialogOpen = true;

  const exceeded = body.code === 'AI_QUOTA_EXCEEDED';
  const q = body.quota ?? {};
  const detail =
    exceeded && typeof q.limit === 'number'
      ? `本月已用 ${formatPoints(q.used ?? 0)} / ${formatPoints(q.limit)} 点${q.resets_at_label ? `，${q.resets_at_label}重置` : ''}。`
      : '';

  ElMessageBox.confirm(
    `${body.message}${detail ? `\n${detail}` : ''}`,
    exceeded ? '本月 AI 额度已用完' : '当前套餐不包含 AI 能力',
    {
      type: 'warning',
      confirmButtonText: '去套餐中心',
      cancelButtonText: '我知道了',
      customStyle: { whiteSpace: 'pre-line' },
    },
  )
    .then(() => router.push({ name: 'plan-center' as never }))
    .catch(() => undefined)
    .finally(() => {
      dialogOpen = false;
    });

  return true;
}

export function formatPoints(points: number): string {
  if (!Number.isFinite(points)) return '—';
  const rounded = points >= 100 ? Math.round(points) : Math.round(points * 10) / 10;
  return rounded.toLocaleString('zh-CN');
}
