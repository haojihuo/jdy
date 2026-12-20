import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/**
 * 合作伙伴 · 沙箱（G 包）企业端接口：网关 /api/v1/partner/** 原样转给 partner-service（契约 product/13 §3、§7）。
 *
 * 为什么用裸 axios 而不是 service/request 的 request：partner-service 统一返回 {code: 'OK', message, data}，
 * 而 request 实例按 VITE_SERVICE_SUCCESS_CODE（0000）判成功，会把每个回包都当失败并弹全局错误。
 * 这里照 billing.ts 的做法自己拆信封：code 不是 OK 就抛 PartnerApiError（带 code / data / HTTP 状态），
 * HTTP 4xx/5xx 时如果响应体也是信封，同样转成 PartnerApiError，页面只需按 code 分支（FEATURE_DISABLED、STATE_CONFLICT…）。
 */

const SANDBOX = '/api/v1/partner/sandbox';
/** 通过 / 驳回 / 进沙箱试填属于 F 包（委托模块）的接口，这里只做 URL 包装，后端行为以 F 包为准 */
const DELEGATION_CUSTOMER = '/api/v1/partner/delegations/customer';

export class PartnerApiError extends Error {
  code: string;

  data: unknown;

  status?: number;

  constructor(code: string, message: string, data?: unknown, status?: number) {
    super(message || code);
    this.name = 'PartnerApiError';
    this.code = code;
    this.data = data;
    this.status = status;
  }
}

function headers(): Record<string, string> {
  const h: Record<string, string> = { Accept: 'application/json', 'Content-Type': 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) h.Authorization = Authorization;
  return h;
}

function isEnvelope(body: unknown): body is Api.PartnerSandbox.Envelope<unknown> {
  return Boolean(body && typeof body === 'object' && 'code' in (body as object));
}

function unwrap<T>(body: unknown, status?: number): T {
  if (isEnvelope(body)) {
    const code = String(body.code);
    if (code !== 'OK' && code !== 'ok' && code !== '0000') {
      throw new PartnerApiError(code, body.message || '', body.data, status);
    }
    return body.data as T;
  }
  // 兜底：网关 / 服务直接返回数据本体
  return body as T;
}

/** HTTP 错误时，响应体若是信封就转成 PartnerApiError，否则保留 axios 原错误（网络中断、网关 502 页面等） */
function rethrow(e: unknown): never {
  if (axios.isAxiosError(e) && e.response && isEnvelope(e.response.data)) {
    const env = e.response.data;
    throw new PartnerApiError(String(env.code), env.message || '', env.data, e.response.status);
  }
  throw e;
}

async function request<T>(method: 'get' | 'post', url: string, body?: unknown, params?: Record<string, unknown>) {
  try {
    const res = await axios.request({
      method,
      url: `${getServiceBaseURL()}${url}`,
      headers: headers(),
      params,
      data: method === 'get' ? undefined : (body ?? {}),
    });
    return unwrap<T>(res.data, res.status);
  } catch (e) {
    return rethrow(e);
  }
}

/** 给页面统一出错误文案：信封错误用后端 message，其余用兜底文案 */
export function partnerErrorText(e: unknown, fallback = '操作失败，请稍后重试'): string {
  if (e instanceof PartnerApiError) return e.message || e.code || fallback;
  if (axios.isAxiosError(e)) {
    const status = e.response?.status;
    if (status === 401) return '登录已过期，请重新登录';
    if (status && status >= 500) return '服务暂不可用，请稍后重试';
  }
  return fallback;
}

// ---------------- 沙箱 / 审核 / 发布（G 包） ----------------

export function fetchSandboxStatus(delegationId: number) {
  return request<Api.PartnerSandbox.SandboxStatus>('get', `${SANDBOX}/delegations/${delegationId}/status`);
}

/** status=PENDING 表示 installer 还在算 diff，由页面轮询 */
export function fetchReview(delegationId: number, submissionId: number) {
  return request<Api.PartnerSandbox.Review>(
    'get',
    `${SANDBOX}/delegations/${delegationId}/submissions/${submissionId}/review`,
  );
}

/** 重新跑 diff + lint（例如生产在审核期间被超管改过，或上次计算失败） */
export function refreshReview(delegationId: number, submissionId: number) {
  return request<Api.PartnerSandbox.Review>(
    'post',
    `${SANDBOX}/delegations/${delegationId}/submissions/${submissionId}/review/refresh`,
  );
}

export function fetchPrecheck(delegationId: number, submissionId: number) {
  return request<Api.PartnerSandbox.Precheck>(
    'get',
    `${SANDBOX}/delegations/${delegationId}/submissions/${submissionId}/precheck`,
  );
}

export function publishSubmission(delegationId: number, submissionId: number, options: Api.PartnerSandbox.PublishOptions) {
  return request<{ task_id: number; publish_id: number }>(
    'post',
    `${SANDBOX}/delegations/${delegationId}/submissions/${submissionId}/publish`,
    options,
  );
}

/** 没有发布过时 data 为 null */
export function fetchLatestPublish(delegationId: number) {
  return request<Api.PartnerSandbox.PublishRecord | null>('get', `${SANDBOX}/delegations/${delegationId}/publishes/latest`);
}

/** 增量取日志：after_seq 传上次的 next_seq，避免每次轮询都拉全量 */
export function fetchTaskProgress(taskId: number, afterSeq = 0) {
  return request<Api.PartnerSandbox.TaskProgress>('get', `${SANDBOX}/tasks/${taskId}`, undefined, {
    after_seq: afterSeq,
  });
}

/** 回滚本次发布：只回配置，不回数据（P5 §3.5） */
export function rollbackPublish(delegationId: number) {
  return request<{ task_id: number }>('post', `${SANDBOX}/delegations/${delegationId}/rollback`);
}

// ---------------- 审核结论与试填（接口归 F 包，这里只是 URL 包装） ----------------

export interface ReviewDecisionBody {
  comment?: string;
  /** 逐对象意见，键 = 差异树节点逻辑键（DiffNode.key） */
  comments?: Record<string, string>;
}

/** F 包：通过 */
export function approveSubmission(delegationId: number, submissionId: number, body: ReviewDecisionBody) {
  return request<unknown>('post', `${DELEGATION_CUSTOMER}/${delegationId}/submissions/${submissionId}/approve`, body);
}

/** F 包：驳回（comment 必填） */
export function rejectSubmission(
  delegationId: number,
  submissionId: number,
  body: { comment: string; comments?: Record<string, string> },
) {
  return request<unknown>('post', `${DELEGATION_CUSTOMER}/${delegationId}/submissions/${submissionId}/reject`, body);
}

/**
 * F 包：换一次性进入码，再 window.open(`/delegate-enter?code=`) 进沙箱试填。
 * 后端字段是 code（与伙伴 enter 接口一致，R3 P1-11）；enter_code 只为兼容旧版本保留读取。
 */
export async function enterSandboxPreview(delegationId: number): Promise<{ code: string; expires_at: string | null }> {
  const r = await request<{ code?: string; enter_code?: string; expires_at?: string | null }>(
    'post',
    `${DELEGATION_CUSTOMER}/${delegationId}/preview/enter`,
  );
  return { code: String(r?.code ?? r?.enter_code ?? ''), expires_at: r?.expires_at ?? null };
}

// ---------------- 平台端：残留清理队列（委托第二批 W1） ----------------

const ADMIN_RESIDUALS = '/api/v1/partner/admin/sandbox/residuals';

export function fetchResiduals(query: Api.PartnerSandbox.ResidualQuery) {
  const params: Record<string, unknown> = {};
  Object.entries(query).forEach(([k, v]) => {
    if (v !== undefined && v !== null && v !== '') params[k] = v;
  });
  return request<Api.PartnerSandbox.ResidualPage>('get', ADMIN_RESIDUALS, undefined, params);
}

export function fetchResidual(id: number) {
  return request<Api.PartnerSandbox.Residual>('get', `${ADMIN_RESIDUALS}/${id}`);
}

/**
 * 发起「重试」或「标记已处理」：只建双人审核单（动作 SANDBOX_RESIDUAL），另一位平台管理员在「审核待办」里通过后才执行。
 * 一次只能选同一张委托单的条目。
 */
export function requestResidualAction(body: { delegation_id: number; ids: number[]; action: 'RETRY' | 'DISMISS'; reason: string }) {
  return request<{ review: { id: number; status: string } | null }>('post', `${ADMIN_RESIDUALS}/request`, body);
}

/** 把第一批留下的不完整发布 / 回滚、平台放弃后又写进生产的发布补进队列（幂等） */
export function harvestResiduals() {
  return request<{ created: number }>('post', `${ADMIN_RESIDUALS}/harvest`);
}

