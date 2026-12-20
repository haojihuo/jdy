/**
 * 即时推送：POST Api.pushmessage（不走 crontab 定时脚本）。
 * 文档：https://crontab.jdyclouds.com/apidoc.html#/
 * 企业任务按人调用（cid>0）；平台任务有 sendman 规则时由服务端一次展开全体收件人。
 */
import axios from 'axios';
import { toCrontabCompanyPushChannels } from '../shared/company-service-account-record';
import {
  type CompanyPushChannelState,
  pickCompanyPushChannelState,
} from '../shared/company-push-channel-state';
import { crontabAxios, crontabRequest, getCrontabBaseURL } from './crontab';
import { buildPlatformTaskPushPayload } from './platform-task-push-payload';
import type { PlatformTaskPushParams } from './platform-task-push-payload';

export interface PushMessageParams {
  /** 任务 id */
  tid: string | number;
  /** 企业库 cid；平台库可省略或传 0 */
  cid?: string | number;
  /** 企业任务接收人 adminid（一人一次） */
  adminid: string;
  pushMethods?: string[] | string;
  /** 可选正文覆盖；不传则用任务库内容 */
  message?: string;
}

export interface PushMessageResult {
  ok: boolean;
  sent: number;
  failed: number;
  errors: string[];
  /** 与接收人逐一对应；null 表示旧接口或请求异常，没有逐渠道结果。 */
  channelStates?: Array<CompanyPushChannelState | null>;
  /** UI 等待超时：推送可能仍在后台继续，勿再堵死「创建并发送」按钮 */
  timedOut?: boolean;
}

/** 单人 pushmessage 超时（默认 axios 60s 过长，一人卡住会拖死整批） */
const PUSH_ONCE_TIMEOUT_MS = 20_000;
/** 平台规则任务会在一次请求内展开整批收件人，不能沿用单人 20 秒超时。 */
const PLATFORM_PUSH_TIMEOUT_MS = 120_000;
/** 创建弹窗最多干等即时推送的时长；超时后关转圈，后台继续发 */
export const PUSH_UI_BUDGET_MS = 12_000;

function normalizePushMethods(raw: string[] | string | undefined): string[] {
  if (Array.isArray(raw)) {
    return raw.map((item) => String(item).trim()).filter(Boolean);
  }
  if (typeof raw === 'string' && raw.trim()) {
    return raw
      .split(',')
      .map((item) => item.trim())
      .filter(Boolean);
  }
  return ['站内信'];
}

export async function pushPlatformTaskOnce(params: PlatformTaskPushParams) {
  return crontabRequest<unknown>({
    url: `${getCrontabBaseURL()}/Api.pushmessage`,
    method: 'post',
    data: buildPlatformTaskPushPayload(params),
    headers: { 'Content-Type': 'application/json' },
    timeout: PLATFORM_PUSH_TIMEOUT_MS,
  });
}

function collectIdsFromCsv(raw: string, into: Set<string>) {
  for (const id of raw.split(',')) {
    const next = id.trim();
    if (next) into.add(next);
  }
}

/**
 * 从 sendmanids 抽出可即时推送的人员 adminid。
 * 支持 `m:1,2` 结构化，或启用后展开的纯数字 CSV；忽略 d:/f:（部门/字段需后端展开）。
 */
export function extractAdminIdsFromSendmanids(raw: unknown): string[] {
  const text = String(raw ?? '').trim();
  if (!text) return [];
  const ids = new Set<string>();

  if (text.includes('m:') || text.includes('d:') || text.includes('f:')) {
    for (const chunk of text.split(';')) {
      const part = chunk.trim();
      if (part.startsWith('m:')) collectIdsFromCsv(part.slice(2), ids);
    }
    return [...ids];
  }

  collectIdsFromCsv(text, ids);
  return [...ids];
}

/** 单人即时推送 */
export async function pushMessageOnce(params: PushMessageParams) {
  const payload: Record<string, unknown> = {
    tid: String(params.tid),
    adminid: String(params.adminid).trim(),
    pushMethods: toCrontabCompanyPushChannels(normalizePushMethods(params.pushMethods)),
  };
  // message / content 双写，与 forms CrontabMessageClient 对齐，避免引擎只认其一
  if (params.message) {
    payload.message = params.message;
    payload.content = params.message;
  }
  if (params.cid !== undefined && params.cid !== null && String(params.cid).trim() !== '') {
    payload.cid = String(params.cid);
  }

  // 保留入参 cid，勿走 companyCrontabRequest：它会用「当前登录企业」覆盖 body.cid，
  // 平台跨企业「此刻发送」会被改成错 cid，或因平台账号无 companyId 直接失败。
  // 单人接口保留原始 channel_state。通用 crontabRequest 在 ok=false 时会丢掉响应体，
  // 使「站内信成功、服务号失败」无法分别展示。
  try {
    const response = await crontabAxios({
      url: `${getCrontabBaseURL()}/Api.pushmessage`,
      method: 'post',
      data: payload,
      headers: { 'Content-Type': 'application/json' },
      timeout: PUSH_ONCE_TIMEOUT_MS,
    });
    return { data: response.data as unknown, error: null };
  } catch (err) {
    if (axios.isAxiosError(err)) {
      const body = err.response?.data;
      const message =
        err.response?.status === 504 || err.code === 'ECONNABORTED'
          ? '消息服务响应超时，请稍后核对发送详情'
          : String(
              (body && typeof body === 'object'
                ? (body as { error?: string; message?: string; msg?: string }).error ||
                  (body as { message?: string }).message ||
                  (body as { msg?: string }).msg
                : undefined) || err.message,
            );
      return { data: body as unknown, error: new Error(message) };
    }
    return { data: null, error: new Error(String(err)) };
  }
}

function readPushOnceFailure(
  adminid: string,
  data: unknown,
  error: { message?: string } | null,
): string | null {
  if (error) return `${adminid}: ${error.message || '请求失败'}`;
  if (data && typeof data === 'object' && (data as { ok?: boolean }).ok === false) {
    return `${adminid}: ${String((data as { error?: string }).error || 'pushmessage 失败')}`;
  }
  return null;
}

/** cid 合法：平台库必须是 0；企业库 > 0。勿用 !Number(cid)，0 会被当成缺省。 */
function isValidPushCid(cid: unknown): cid is string | number {
  if (cid === undefined || cid === null || String(cid).trim() === '') return false;
  const n = Number(cid);
  return Number.isFinite(n) && n >= 0;
}

/** 企业任务按人循环即时推送。平台规则任务须用 pushPlatformTaskOnce。 */
export async function pushMessageToAdmins(options: {
  tid: string | number;
  /** 统一 cid；平台=0，企业>0；若传 recipients[].cid 则优先用每人自己的 */
  cid?: string | number;
  adminIds?: string[];
  recipients?: Array<{ adminId: string; cid?: string | number }>;
  pushMethods?: string[] | string;
  message?: string;
  /** 前端逐人发送时报告进度；只表示请求处理完毕，不表示投递成功。 */
  onProgress?: (completed: number, total: number) => void;
}): Promise<PushMessageResult> {
  const queue: Array<{ adminid: string; cid?: string | number }> = [];
  const seen = new Set<string>();
  for (const item of options.recipients || []) {
    const adminid = String(item.adminId ?? '').trim();
    if (adminid) {
      const cid = item.cid !== undefined && item.cid !== null ? item.cid : options.cid;
      const key = `${String(cid ?? '')}:${adminid}`;
      if (!seen.has(key)) {
        seen.add(key);
        queue.push({ adminid, cid });
      }
    }
  }
  if (!queue.length) {
    for (const id of options.adminIds || []) {
      const adminid = String(id ?? '').trim();
      if (adminid && !seen.has(`${String(options.cid ?? '')}:${adminid}`)) {
        seen.add(`${String(options.cid ?? '')}:${adminid}`);
        queue.push({ adminid, cid: options.cid });
      }
    }
  }

  const errors: string[] = [];
  const channelStates: Array<CompanyPushChannelState | null> = [];
  let sent = 0;
  let failed = 0;
  let completed = 0;

  // 有限并发：平台「此刻」人多时纯串行会干转很久；仍限制并发避免打爆 crontab
  const CONCURRENCY = 5;
  const chunks: Array<typeof queue> = [];
  for (let i = 0; i < queue.length; i += CONCURRENCY) {
    chunks.push(queue.slice(i, i + CONCURRENCY));
  }

  await chunks.reduce(async (prev, chunk) => {
    await prev;
    const results = await Promise.all(
      chunk.map(async (item) => {
        if (!isValidPushCid(item.cid)) {
          return {
            ok: false as const,
            error: `${item.adminid}: 缺少 cid（平台须 0），已跳过`,
            channelState: null,
          };
        }
        const { data, error } = await pushMessageOnce({
          tid: options.tid,
          cid: item.cid,
          adminid: item.adminid,
          pushMethods: options.pushMethods,
          message: options.message,
        });
        const failMsg = readPushOnceFailure(item.adminid, data, error);
        return failMsg
          ? { ok: false as const, error: failMsg, channelState: pickCompanyPushChannelState(data) }
          : { ok: true as const, error: null, channelState: pickCompanyPushChannelState(data) };
      }),
    );
    for (const result of results) {
      completed += 1;
      channelStates.push(result.channelState);
      if (result.ok) sent += 1;
      else {
        failed += 1;
        if (result.error) errors.push(result.error);
      }
    }
    options.onProgress?.(completed, queue.length);
  }, Promise.resolve());

  return { ok: failed === 0 && sent > 0, sent, failed, errors, channelStates };
}

/**
 * 供「创建并发送」弹窗使用：在 UI 预算内等齐结果；超时则立刻返回 timedOut，
 * 避免消息已到收件箱但按钮仍空转（多人/慢接口常见）。
 */
export async function pushMessageToAdminsForUi(
  options: Parameters<typeof pushMessageToAdmins>[0],
  budgetMs: number = PUSH_UI_BUDGET_MS,
): Promise<PushMessageResult> {
  const pushPromise = pushMessageToAdmins(options);
  const raced = await Promise.race([
    pushPromise.then((result) => ({ kind: 'done' as const, result })),
    new Promise<{ kind: 'timeout' }>((resolve) => {
      window.setTimeout(() => resolve({ kind: 'timeout' }), Math.max(3_000, budgetMs));
    }),
  ]);

  if (raced.kind === 'done') return raced.result;

  pushPromise
    .then((result) => {
      if (result.failed > 0 || result.errors.length) {
        // eslint-disable-next-line no-console -- 后台收尾失败需可排查
        console.warn('[message-service] 后台 pushmessage 完成（含失败）', result);
      }
    })
    .catch((err: unknown) => {
      // eslint-disable-next-line no-console -- 后台收尾异常需可排查
      console.warn('[message-service] 后台 pushmessage 异常', err);
    });

  return {
    ok: true,
    sent: 0,
    failed: 0,
    errors: [],
    timedOut: true,
  };
}
