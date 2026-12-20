import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import {
  type SupportInfo,
  clearSupportSession,
  hasSupportToken,
  ownStaffToken,
  readSupportSession,
  startSupportSession,
} from './support-session';

/**
 * Y3 代查看标签页的启动（patches.d/93 让 main.ts 在委托启动之前 await 它）：
 *   - 有「待换取的进入码」（support-enter 页刚写进 sessionStorage，这里取走即删）→ 用员工本人登录态换只读 token；
 *   - 有代查看会话标记但内存里没 token（= 刷新了）→ 用员工本人登录态 reenter 取新进入码再换（服务端照样核会话 / 授权是否还有效）；
 *   - 任一步失败 → 结束代查看，落到 support-enter 的「已结束」页并说明原因。
 * 非代查看标签页立即返回、不发请求。这里不能用 service/request（store / router 之后才可用），直接 axios + 员工本人 token。
 */

export const SUPPORT_PENDING_KEY = 'jdy2_support_pending';
export const SUPPORT_ERROR_KEY = 'jdy2_support_error';

const PREFIX = (import.meta.env.VITE_STORAGE_PREFIX as string | undefined) || '';
const BASE = '/api/v1/platform/customer-center/support';

class BootError extends Error {}

interface ExchangeResult {
  token: string;
  session: SupportInfo & { session_id: number; company_id: number };
}

function routerBase(): string {
  const b = (import.meta.env.VITE_BASE_URL as string | undefined) || '/';
  return b.endsWith('/') ? b : `${b}/`;
}

export function supportEndedUrl(reason: string): string {
  return `${routerBase()}support-enter?ended=${encodeURIComponent(reason)}`;
}

async function post<T>(path: string, ownToken: string, body: unknown): Promise<T> {
  try {
    const res = await axios.post(`${getServiceBaseURL()}${path}`, body ?? {}, {
      headers: { Accept: 'application/json', 'Content-Type': 'application/json', Authorization: `Bearer ${ownToken}` },
    });
    const env = res.data as { code?: unknown; message?: string; data?: T };
    if (env && typeof env === 'object' && 'code' in env && env.code !== 'OK') throw new BootError(env.message || String(env.code));
    return (env?.data ?? (res.data as T)) as T;
  } catch (e) {
    if (e instanceof BootError) throw e;
    const data = (e as { response?: { data?: { message?: string } } })?.response?.data;
    throw new BootError(data?.message || '网络或服务异常');
  }
}

export function infoFromSession(s: ExchangeResult['session']): SupportInfo {
  return {
    session_id: Number(s.session_id),
    session_no: s.session_no,
    request_id: s.request_id,
    company_id: Number(s.company_id),
    company_name: s.company_name ?? null,
    staff_name: s.staff_name ?? null,
    expires_at: s.expires_at ?? null,
    watermark: s.watermark ?? null,
  };
}

async function exchange(code: string, own: string, keepPrefs: boolean) {
  const r = await post<ExchangeResult>(`${BASE}/exchange`, own, { code });
  if (!r?.token || !r.session || !(Number(r.session.session_id) > 0)) throw new BootError('只读会话换取结果不完整');
  startSupportSession(r.token, infoFromSession(r.session), PREFIX, keepPrefs);
}

function fail(message: string): Promise<never> {
  clearSupportSession(PREFIX);
  try {
    window.sessionStorage.setItem(SUPPORT_ERROR_KEY, message);
  } catch {
    // 拿不到说明文字也照样结束
  }
  window.location.replace(supportEndedUrl('failed'));
  return new Promise<never>(() => undefined);
}

function takePending(): string {
  try {
    const raw = window.sessionStorage.getItem(SUPPORT_PENDING_KEY);
    window.sessionStorage.removeItem(SUPPORT_PENDING_KEY);
    return raw && /^[A-Za-z0-9_-]{32,64}$/.test(raw) ? raw : '';
  } catch {
    return '';
  }
}

export async function bootSupportSession(): Promise<void> {
  if (typeof window === 'undefined') return;
  const code = takePending();
  const session = readSupportSession();
  if (!code && (!session || hasSupportToken())) return;
  const own = ownStaffToken(PREFIX);
  if (!own) return fail('您本人在这个浏览器里的登录已失效，请先登录平台后台，再从「代查看」重新进入。');
  try {
    if (code) {
      await exchange(code, own, false);
      return;
    }
    const r = await post<{ code: string }>(`${BASE}/sessions/${session!.info.session_id}/reenter`, own, {});
    if (!r?.code) throw new BootError('没有拿到进入码');
    await exchange(r.code, own, true);
  } catch (e) {
    const msg = e instanceof Error ? e.message : '';
    return fail(`${code ? '进入代查看失败' : '刷新后恢复代查看失败'}${msg ? `：${msg}` : ''}。会话可能已到期、被客户撤销或已结束。`);
  }
}
