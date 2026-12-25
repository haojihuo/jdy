import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { type ReviewApi, type ReviewChange, createReviewApi, normalizeChange } from '@/components/admin-review';
import {
  type TrashAction,
  type TrashPage,
  type TrashQuery,
  type TrashSettings,
  isTrashChange,
  normalizeSettings,
  normalizeTrashPage,
} from '@/views/platform-manage/system-trash/system-trash-model';
import { getAuthorization } from '../request/shared';
import { opsReviewRequest, withOpsVerify } from './ops';

/**
 * 平台端「已删除系统留底」的接口（product/60-系统关闭与删除契约.md §3.2，格式 2026-12-24 与后端对齐）：
 *   GET  /api/v1/platform/customer-center/system-trash              列表，筛选 / 排序 / 分页都由后端做
 *   GET  /api/v1/platform/customer-center/system-trash/settings     保留期
 *   PUT  /api/v1/platform/customer-center/system-trash/settings     {months, reason}，凭证只放请求头，立即生效，只影响以后删除的
 *   POST /api/v1/platform/customer-center/ops-requests/recover-system | extend-system-trash   {company_id, params, reason}
 *   GET / POST …/ops-requests/changes*                              复核，沿用客户运维单（双审组件同形）
 * 写请求都要二次验证凭证（头 X-Ops-Verify-Token），由 service/api/ops 的 withOpsVerify 弹框换取。
 */
const CENTER = '/api/v1/platform/customer-center';
export const SYSTEM_TRASH_BASE = `${CENTER}/system-trash`;
export const OPS_REQUEST_BASE = `${CENTER}/ops-requests`;

async function call<T>(method: 'get' | 'post' | 'put', path: string, opts: { params?: object; body?: object; headers?: Record<string, string> } = {}): Promise<T> {
  const headers: Record<string, string> = { Accept: 'application/json', 'Content-Type': 'application/json', ...opts.headers };
  const Authorization = getAuthorization();
  if (Authorization) headers.Authorization = Authorization;
  const { data } = await axios.request({
    method,
    url: `${getServiceBaseURL()}${path}`,
    params: opts.params,
    data: method === 'get' ? undefined : (opts.body ?? {}),
    headers,
    timeout: 60 * 1000,
  });
  return (data as { data?: unknown } | null)?.data as T;
}

export async function fetchSystemTrash(query: TrashQuery): Promise<TrashPage> {
  return normalizeTrashPage(await call<unknown>('get', SYSTEM_TRASH_BASE, { params: query }));
}

export async function fetchTrashSettings(): Promise<TrashSettings> {
  return normalizeSettings(await call<unknown>('get', `${SYSTEM_TRASH_BASE}/settings`));
}

export function saveTrashSettings(months: number, reason: string): Promise<unknown> {
  return withOpsVerify((h) => call('put', `${SYSTEM_TRASH_BASE}/settings`, { body: { months, reason }, headers: h }));
}

/** 发起找回 / 延长：只是提交一张待复核的运维单，另一位员工通过后才执行 */
export function submitTrashRequest(action: TrashAction, companyId: number, params: Record<string, number>, reason: string): Promise<ReviewChange> {
  return withOpsVerify((h) => call<unknown>('post', `${OPS_REQUEST_BASE}/${action}`, { body: { company_id: companyId, params, reason }, headers: h })).then(normalizeChange);
}

/** 执行结果没拿到（下游超时）的单子再执行一次，后端用同一个幂等键，不会做两遍 */
export function retryTrashRequest(id: number | string): Promise<ReviewChange> {
  return withOpsVerify((h) => call<unknown>('post', `${OPS_REQUEST_BASE}/changes/${encodeURIComponent(String(id))}/retry`, { headers: h })).then(normalizeChange);
}

/** 双审组件用：运维单列表里只留「找回 / 延长」这两种；给了 trashId 就只留这一条留底的 */
export function createTrashReviewApi(trashId: number | null = null): ReviewApi {
  const api = createReviewApi(OPS_REQUEST_BASE, { request: opsReviewRequest() });
  return {
    ...api,
    async list(status, _limit, subjectId) {
      // 运维单列表最多给 200 张，里面还有别的动作，所以按上限取再筛
      const r = await api.list(status, 200, subjectId);
      const items = r.items.filter((c) => isTrashChange(c, trashId));
      return { items, pending_count: items.filter((c) => c.status === 'pending').length };
    },
  };
}
