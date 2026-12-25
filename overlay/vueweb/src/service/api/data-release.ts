import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { type ReviewApi, createReviewApi } from '@/components/admin-review';
import {
  type CaseAction,
  type RuleConfig,
  gatesError,
  normalizeBatches,
  normalizeCases,
  normalizeDetail,
  normalizeNotices,
  normalizePreview,
  normalizeRules,
  normalizeRuntime,
} from '@/views/platform-manage/data-release/data-release-model';
import { getAuthorization } from '../request/shared';
import { isOpsStepUpError, opsReviewRequest, withOpsVerify } from './ops';

/**
 * 平台端「到期与数据释放」接口（契约 product/67 §7），前缀 /api/v1/platform/customer-center/data-release。
 * 改规则、提交批次、恢复运行、单家动作都是双人审批加二次验证；暂停和登记电话一个人就能做，后端要求时才弹二次验证。
 */
const CENTER = '/api/v1/platform/customer-center';
const BASE = `${CENTER}/data-release`;
const OPS_REQUESTS = `${CENTER}/ops-requests`;
type Query = Record<string, string | number>;

async function call(method: 'get' | 'post', url: string, opts: { params?: Query; body?: object; headers?: Record<string, string> } = {}): Promise<unknown> {
  const headers: Record<string, string> = { Accept: 'application/json', 'Content-Type': 'application/json', ...opts.headers };
  const Authorization = getAuthorization();
  if (Authorization) headers.Authorization = Authorization;
  const { data } = await axios.request({ method, url: `${getServiceBaseURL()}${url}`, params: opts.params, data: method === 'post' ? (opts.body ?? {}) : undefined, headers, timeout: 60 * 1000 });
  return (data as { data?: unknown } | null)?.data;
}
const verified = (url: string, body: object) => withOpsVerify((h) => call('post', url, { body, headers: h }));
async function direct(url: string, body: object) {
  try {
    return await call('post', url, { body });
  } catch (e) {
    if (!isOpsStepUpError(e)) throw e;
    return verified(url, body);
  }
}

export const fetchCases = async (q: Query) => normalizeCases(await call('get', `${BASE}/cases`, { params: q }));
export const fetchCase = async (id: number) => normalizeDetail(await call('get', `${BASE}/cases/${id}`));
export const fetchRules = async () => normalizeRules(await call('get', `${BASE}/rules`));
export const fetchBatches = async (q: Query) => normalizeBatches(await call('get', `${BASE}/batches`, { params: q }));
export const fetchNotices = async (q: Query) => normalizeNotices(await call('get', `${BASE}/notices`, { params: q }));
export const fetchRuntime = async () => normalizeRuntime(await call('get', `${BASE}/runtime`));
export const previewRules = async (config: RuleConfig) => normalizePreview(await call('post', `${BASE}/rules/preview`, { body: { config } }));

export const submitRule = (base_version: number, config: RuleConfig, reason: string) => verified(`${BASE}/changes`, { kind: 'rule', base_version, config, reason });
export const submitBatch = (batch_id: number, reason: string) => verified(`${BASE}/changes`, { kind: 'batch', batch_id, reason });
export const submitResume = (reason: string) => verified(`${BASE}/changes`, { kind: 'resume', reason });
export const pauseAll = (reason: string) => direct(`${BASE}/pause`, { reason });
export const registerPhone = (id: number, result: 'REACHED' | 'FAILED', note: string) => direct(`${BASE}/cases/${id}/phone-notice`, { result, note });
/** 单家动作和现有客户运维单同一格式：参数放在 params 里。extend 要 days，force 要 codes，其余不用 */
export const submitCaseAction = (action: Exclude<CaseAction, 'phone'>, company_id: number, reason: string, params: { days?: number; codes?: string[] } = {}) =>
  verified(`${OPS_REQUESTS}/release-${action}`, { company_id, params, reason });

/** 前提没满足批不下来（409 RELEASE_GATES）：把缺的几条接在后端的话后面，审批组件会原样显示 */
async function explainGates<T>(run: Promise<T>): Promise<T> {
  try {
    return await run;
  } catch (e) {
    const text = gatesError(e);
    throw text ? new Error(text) : e;
  }
}

/** 没有批准权限的人只看进度，自己提交的仍可撤回 */
function readOnly(api: ReviewApi, canApprove: boolean): ReviewApi {
  if (canApprove) return api;
  return {
    ...api,
    async list(...args) {
      const r = await api.list(...args);
      return { ...r, items: r.items.map((c) => ({ ...c, actions: { ...c.actions, approve: false, reject: false } })) };
    },
  };
}
export function createReleaseReviewApi(canApprove: boolean): ReviewApi {
  const api = createReviewApi(BASE, { request: opsReviewRequest() });
  return readOnly({ ...api, approve: (id, note) => explainGates(api.approve(id, note)) }, canApprove);
}
/** 单家动作走客户运维单，这里只留 release-* 的 */
export function createCaseReviewApi(canApprove: boolean): ReviewApi {
  const api = createReviewApi(OPS_REQUESTS, { request: opsReviewRequest() });
  return readOnly(
    {
      ...api,
      async list(status, _limit, subjectId) {
        const r = await api.list(status, 200, subjectId);
        const items = r.items.filter((c) => String(c.meta.action ?? '').startsWith('release-'));
        return { items, pending_count: items.filter((c) => c.status === 'pending').length };
      },
    },
    canApprove,
  );
}
