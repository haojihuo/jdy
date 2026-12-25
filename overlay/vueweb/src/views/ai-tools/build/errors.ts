import axios from 'axios';
import type { ExtSession } from '@/service/api/ext-build';

/**
 * 说话生成扩展时的各种出错，翻成一句能看懂的话，并说清楚能不能直接再试。纯函数（errors.test.ts 直接跑）。
 *
 * lost = 没等到结果（断网、等太久、网关断开）：不知道做成没有，要先看一眼会话，不能当成没做。
 */
export type BuildErrorKind = 'lost' | 'quota' | 'conflict' | 'busy' | 'secret' | 'consent' | 'closed' | 'disabled' | 'gone' | 'forbidden' | 'login' | 'trial' | 'photo' | 'other';

export interface BuildError {
  kind: BuildErrorKind;
  message: string;
  /** 能不能用原来的内容直接再试一次 */
  retry: boolean;
  /** 后台顺便带回来的最新会话 */
  session?: ExtSession;
  /** 页面自己拦下的：没有发出去过 */
  local?: boolean;
  /**
   * 网关说连不上 AI 服务。多半是没发出去，也可能是发到了但没等到回话，所以按 lost 走：
   * 先看会话，再试用同一个编号，后台认得，不会做两遍。
   */
  unreached?: boolean;
}

/** 连不上、而且说的那句话没有做成时的提示 */
export const UNSENT_TEXT = 'AI 现在连不上，刚才那句没有发出去，请稍后再试。';

const BY_CODE: Record<string, Omit<BuildError, 'session'>> = {
  EXT_DISABLED: { kind: 'disabled', message: '这个功能还没有开放', retry: false },
  EXT_TRIAL_REQUIRED: { kind: 'trial', message: '还没试过，先拿一张照片试一次，确认都对再发布', retry: false },
  EXT_TRIAL_STALE: { kind: 'trial', message: '内容改过了，请再试一次，确认都对再发布', retry: false },
  EXT_TRIAL_INVALID: { kind: 'trial', message: '这次试跑不能用来发布，请再试一次', retry: false },
  EXT_REV_CONFLICT: { kind: 'conflict', message: '这个对话在别的窗口改过了，已为您换成最新的', retry: true },
  EXT_BUSY: { kind: 'busy', message: '上一步还没做完，请稍等', retry: true },
  EXT_SECRET_IN_TEXT: { kind: 'secret', message: '为了安全，密钥不能写在对话里。请不带密钥重新说一遍', retry: false },
  EXT_CONSENT_REQUIRED: { kind: 'consent', message: '要先由企业超级管理员同意把照片发给识别服务', retry: true },
  TOOL_CONSENT_REQUIRED: { kind: 'consent', message: '要先由企业超级管理员同意把照片发给识别服务', retry: true },
  EXT_SESSION_CLOSED: { kind: 'closed', message: '这个对话已经结束，请新建一个', retry: false },
  TOOL_UPSTREAM: { kind: 'other', message: '现在识别不了，请稍后再试', retry: true },
};

const QUOTA = /^(AI_QUOTA_EXCEEDED|AI_NOT_IN_PLAN|QUOTA_EXCEEDED|INSUFFICIENT_BALANCE|FEATURE_NOT_IN_PLAN)$/;

interface ErrorBody {
  code?: unknown;
  message?: unknown;
  reason?: unknown;
  retryable?: unknown;
  /** false = 这次没做成，没有扣点 */
  charged?: unknown;
  data?: unknown;
}

function sessionIn(body: ErrorBody): ExtSession | undefined {
  const d = body.data as Partial<ExtSession> | null | undefined;
  return d && typeof d === 'object' && typeof d.rev === 'number' && Array.isArray(d.turns) ? (d as ExtSession) : undefined;
}

/** 话里有密钥。local = 页面自己先查出来的，没有发出去；否则是后台拦下的，没有保存 */
export function secretError(local: boolean, trial = false): BuildError {
  const e: BuildError = { ...BY_CODE.EXT_SECRET_IN_TEXT, local };
  if (trial) e.message = `试的内容里像是有密钥，没有${local ? '发送' : '保存'}。请去掉再试一次`;
  return e;
}

export function explainBuildError(error: unknown, online = true): BuildError {
  const e = explain(error, online);
  const body = axios.isAxiosError(error) ? (error.response?.data as ErrorBody | undefined) : undefined;
  if (body?.charged === false && !e.message.includes('没有扣点')) e.message = `${e.message.replace(/[。；]$/, '')}。这次没做成，没有扣点`;
  return e;
}

function explain(error: unknown, online: boolean): BuildError {
  const res = axios.isAxiosError(error) ? error.response : undefined;
  if (!res) {
    if (axios.isAxiosError(error) || !(error instanceof Error)) {
      return { kind: 'lost', retry: true, message: online ? '等太久了，没收到结果' : '网络断了，没收到结果' };
    }
    return { kind: 'other', retry: true, message: error.message || '没做成，请再试一次' };
  }
  const body: ErrorBody = res.data && typeof res.data === 'object' ? (res.data as ErrorBody) : {};
  const code = String(body.code ?? '');
  const said = typeof body.message === 'string' ? body.message.trim() : '';
  const session = sessionIn(body);
  if (res.status === 401) return { kind: 'login', retry: false, message: '登录已失效，请重新登录' };
  if (res.status === 402 || QUOTA.test(code)) return { kind: 'quota', retry: true, message: said || '点数不够，充值后再试，说过的话都还在', session };
  if (body.reason === 'photo') {
    const message = said || '这张照片认不出来';
    return { kind: 'photo', retry: false, message: message.includes('重拍') ? message : `${message}，请重拍`, session };
  }
  if (code === 'AI_SERVICE_UNREACHABLE') return { kind: 'lost', retry: true, unreached: true, message: 'AI 现在连不上，请稍后再试。' };
  const known = BY_CODE[code];
  if (known) return { ...known, message: known.kind === 'other' && said ? said : known.message, session };
  if (res.status === 403) return { kind: 'forbidden', retry: false, message: '没有权限，请联系企业管理员' };
  if (res.status === 404) return { kind: 'gone', retry: false, message: '这个对话找不到了，可能不是您建的，请新建一个' };
  if (res.status === 429) return { kind: 'other', retry: true, message: said || '点得太快了，请过一会儿再试' };
  // 网关自己断开的（没有业务码）：后面可能还在做
  if (!code && [502, 503, 504].includes(res.status)) return { kind: 'lost', retry: true, message: '等太久了，没收到结果' };
  if (res.status >= 500 && !code) return { kind: 'other', retry: true, message: '服务出了点问题，请稍后再试' };
  return { kind: 'other', retry: body.retryable !== false && res.status !== 422, message: said || '没做成，请再试一次', session };
}
