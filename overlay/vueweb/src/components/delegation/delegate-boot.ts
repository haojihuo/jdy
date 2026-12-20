import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import {
  type DelegateInfo,
  type DelegateReentry,
  clearDelegateSession,
  hasDelegateToken,
  mobileTail,
  ownLoginToken,
  readDelegateSession,
  startDelegateSession,
} from './delegate-session';
import { delegateEndedUrl, wrapAxiosCreate } from './delegate-runtime';

/**
 * 委托标签页的启动（第二批 W4，F §5 第 22 条）。patches.d/78 把它放成 main.ts 的第一个 import，并让 setupApp 等它跑完：
 *
 *  1. 一加载就包 axios.create（任何模块级实例建出来之前），所有实例都有 423 设计锁提示；
 *  2. 委托 token 只在内存里。应用启动前：
 *     - 有「待换取的进入码」（delegate-enter 页刚写进 sessionStorage，几毫秒后这里就删）→ 用伙伴本人登录态换委托 token；
 *     - 有委托会话标记但内存里没 token（= 刷新了）→ 用伙伴本人登录态重新取一次性进入码（工作台「进入」/ 审核人「试填」同一个接口）再换；
 *     - 任一步失败 → 结束委托，落到「委托已结束」页并说明原因。
 *  非委托标签页什么都不做（不发请求）。
 *
 * 这里不能用 service/request（它在 store / router 之后才可用），直接用 axios + 伙伴本人 token；信封 {code, message, data}。
 */

wrapAxiosCreate();

export const DELEGATE_PENDING_KEY = 'jdy2_delegate_pending';
export const DELEGATE_ERROR_KEY = 'jdy2_delegate_error';

const PREFIX = (import.meta.env.VITE_STORAGE_PREFIX as string | undefined) || '';

interface Pending {
  code: string;
  reentry: DelegateReentry | null;
}

class BootError extends Error {}

function unwrap<T>(body: unknown): T {
  if (body && typeof body === 'object' && 'code' in body) {
    const env = body as { code: unknown; message?: string; data: T };
    if (env.code !== 'OK' && env.code !== 'ok' && env.code !== '0000') throw new BootError(env.message || String(env.code));
    return env.data;
  }
  return body as T;
}

async function post<T>(path: string, ownToken: string, body: unknown): Promise<T> {
  try {
    const res = await axios.post(`${getServiceBaseURL()}${path}`, body ?? {}, {
      headers: { Accept: 'application/json', 'Content-Type': 'application/json', Authorization: `Bearer ${ownToken}` },
    });
    return unwrap<T>(res.data);
  } catch (e) {
    if (e instanceof BootError) throw e;
    const data = (e as { response?: { data?: { message?: string } } })?.response?.data;
    throw new BootError(data?.message || '网络或服务异常');
  }
}

function infoFrom(r: Api.PartnerDelegation.ExchangeResult): DelegateInfo {
  const d = r.delegate;
  if (!r.token || !d || !(Number(d.delegation_id) > 0)) throw new BootError('委托身份换取结果不完整');
  return {
    delegation_id: Number(d.delegation_id),
    delegation_no: d.delegation_no,
    mode: d.mode === 'production' ? 'production' : 'sandbox',
    target_company_id: Number(d.target_company_id),
    target_company_name: d.target_company_name ?? null,
    partner_name: d.partner_name ?? null,
    real_user_id: d.real_user_id,
    user_display: d.user_display ?? null,
    mobile_tail: d.mobile_tail ? mobileTail(d.mobile_tail) || d.mobile_tail : null,
    // 会话到期以 token 为准（最长 8 小时）；delegate.expires_at 是委托访问有效期，可能远晚于 token
    expires_at: d.token_expires_at ?? r.expires_at ?? d.expires_at ?? null,
    idle_minutes: r.idle_minutes,
  };
}

async function exchange(code: string, ownToken: string, reentry: DelegateReentry | null, keepPrefs: boolean) {
  const r = await post<Api.PartnerDelegation.ExchangeResult>('/api/v1/auth/delegate/exchange', ownToken, { code });
  startDelegateSession(r.token, infoFrom(r), reentry, PREFIX, keepPrefs);
}

async function reenterCode(reentry: DelegateReentry, ownToken: string): Promise<string> {
  const path =
    reentry.via === 'preview'
      ? `/api/v1/partner/delegations/customer/${reentry.delegation_id}/preview/enter`
      : `/api/v1/partner/delegations/workbench/${reentry.delegation_id}/enter`;
  const r = await post<Api.PartnerDelegation.EnterCode>(path, ownToken, reentry.via === 'preview' ? {} : { target: reentry.target });
  if (!r?.code) throw new BootError('没有拿到进入码');
  return r.code;
}

function fail(message: string): Promise<never> {
  clearDelegateSession(PREFIX);
  try {
    window.sessionStorage.setItem(DELEGATE_ERROR_KEY, message);
  } catch {
    // 拿不到说明文字也照样结束
  }
  window.location.replace(delegateEndedUrl('failed'));
  // 页面马上跳走：不让应用继续用半截状态启动
  return new Promise<never>(() => undefined);
}

function takePending(): Pending | null {
  let raw: string | null = null;
  try {
    raw = window.sessionStorage.getItem(DELEGATE_PENDING_KEY);
    window.sessionStorage.removeItem(DELEGATE_PENDING_KEY); // 一次性：先删再用
  } catch {
    return null;
  }
  if (!raw) return null;
  try {
    const p = JSON.parse(raw) as Pending;
    return p && typeof p.code === 'string' && p.code ? p : null;
  } catch {
    return null;
  }
}

/** main.ts：setupApp 之前 await 它 */
export async function bootDelegateSession(): Promise<void> {
  if (typeof window === 'undefined') return;
  const pending = takePending();
  const session = readDelegateSession();
  if (!pending && (!session || hasDelegateToken())) return;

  const own = ownLoginToken(PREFIX);
  if (!own) return fail('您本人在这个浏览器里的登录已失效，请先登录，再回到委托工作台重新进入。');

  try {
    if (pending) {
      await exchange(pending.code, own, pending.reentry, false);
      return;
    }
    if (!session?.reentry) return fail('页面刷新后委托会话无法自动恢复，请回到委托工作台重新点「进入」。');
    const code = await reenterCode(session.reentry, own);
    await exchange(code, own, session.reentry, true);
  } catch (e) {
    const msg = e instanceof Error ? e.message : '';
    return fail(`${pending ? '进入委托失败' : '刷新后恢复委托会话失败'}${msg ? `：${msg}` : ''}。委托可能已暂停、终止、到期，或您已被移出；需要时请回到委托工作台重新进入。`);
  }
}
