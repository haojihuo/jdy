/**
 * Y3 只读代查看·前端会话（契约 product/24 Y3；交接单 product/admin-handoff/Y3.md）。做法照抄委托（components/delegation/delegate-session.ts）：
 *
 *  - 代查看在一个**新标签页**里进行；平台员工本人的登录态在 localStorage（所有标签页共享），代查看标签页一个字节都不写它。
 *  - 只读 token（jdy2sv_…）只放本模块内存；sessionStorage 里只有不含密钥的会话标记（会话号、企业、员工名、到期时间）。
 *  - patches.d/93 在 utils/storage.ts 的 localStg 外面再包一层 jdy2SupportAwareStorage：代查看标签页里 localStg 的读写全部转到
 *    sessionStorage（前缀 `<SOY_>sv_`），token / refreshToken 走内存；上游所有读 token 的地方（getAuthorization、路由守卫……）自动拿到只读 token。
 *  - 刷新：内存清空 → support-boot.ts 用员工本人登录态调 reenter 取新进入码再换 token（换一次轮换一次，旧 token 立即失效）。
 *
 * 本文件不能依赖 Vue / axios / storage.ts（storage.ts 会 import 它），只用 window.sessionStorage。
 */

export const SUPPORT_SESSION_KEY = 'jdy2_support_session';

const SESSION_ONLY_KEYS = new Set(['token', 'refreshToken', 'companyId', 'lastLoginUserId', 'globalTabs']);
const MEMORY_ONLY_KEYS = new Set(['token', 'refreshToken']);
const memory = new Map<string, unknown>();

export interface SupportInfo {
  session_id: number;
  session_no?: string;
  request_id?: number;
  company_id: number;
  company_name?: string | null;
  staff_name?: string | null;
  /** 会话到期（ISO8601）= min(进入 + 申请时长, 客户授权到期) */
  expires_at?: string | null;
  watermark?: string | null;
}

export interface SupportSession {
  info: SupportInfo;
  started_at: string;
}

function ss(): Storage | null {
  try {
    return typeof window !== 'undefined' ? window.sessionStorage : null;
  } catch {
    return null;
  }
}

export function readSupportSession(): SupportSession | null {
  const s = ss();
  const raw = s?.getItem(SUPPORT_SESSION_KEY);
  if (!raw) return null;
  try {
    const parsed = JSON.parse(raw) as SupportSession;
    if (parsed && parsed.info && Number(parsed.info.session_id) > 0 && Number(parsed.info.company_id) > 0) return parsed;
  } catch {
    // 坏数据按不在代查看处理
  }
  return null;
}

/** 本标签页是否处于只读代查看 */
export function isSupportMode(): boolean {
  return readSupportSession() !== null;
}

export function hasSupportToken(): boolean {
  return typeof memory.get('token') === 'string' && Boolean(memory.get('token'));
}

/** 只读 token（给 exit 等少数直接调用用；上游请求层经 localStg 包装自动拿到） */
export function supportToken(): string {
  const t = memory.get('token');
  return typeof t === 'string' ? t : '';
}

let prefixCache = '';

export function startSupportSession(token: string, info: SupportInfo, storagePrefix = prefixCache, keepPrefs = false): void {
  const s = ss();
  if (!s) throw new Error('浏览器禁用了会话存储，无法进入代查看');
  const prev = readSupportSession();
  if (!keepPrefs || !prev || prev.info.session_id !== info.session_id) clearSupportSession(storagePrefix);
  memory.set('token', token);
  s.setItem(`${storagePrefix}sv_companyId`, JSON.stringify(info.company_id));
  s.setItem(SUPPORT_SESSION_KEY, JSON.stringify({ info, started_at: prev?.started_at ?? new Date().toISOString() } as SupportSession));
}

/** 员工本人的 token（localStorage，createStorage 的 JSON 格式）；读不到返回空串 */
export function ownStaffToken(storagePrefix = prefixCache): string {
  try {
    const raw = window.localStorage.getItem(`${storagePrefix}token`);
    const v = raw ? JSON.parse(raw) : '';
    return typeof v === 'string' ? v : '';
  } catch {
    return '';
  }
}

/** 结束：只清本标签页 sessionStorage 里代查看的键和内存 token，localStorage（员工本人登录态）不动 */
export function clearSupportSession(storagePrefix = prefixCache): void {
  const s = ss();
  memory.clear();
  if (!s) return;
  const p = `${storagePrefix}sv_`;
  const keys: string[] = [];
  for (let i = 0; i < s.length; i += 1) {
    const k = s.key(i);
    if (k && k.startsWith(p)) keys.push(k);
  }
  keys.forEach(k => s.removeItem(k));
  s.removeItem(SUPPORT_SESSION_KEY);
}

interface StorageLike<T extends object> {
  set<K extends keyof T>(key: K, value: T[K]): void;
  get<K extends keyof T>(key: K): T[K] | null;
  remove(key: keyof T): void;
  clear(): void;
}

/** 包 localStg（在委托那一层外面）：代查看标签页读写转 sessionStorage / 内存；其他标签页完全等于原来的 localStg */
export function jdy2SupportAwareStorage<T extends object>(
  inner: StorageLike<T>,
  session: StorageLike<T>,
  storagePrefix = '',
): StorageLike<T> {
  prefixCache = storagePrefix;
  return {
    set(key, value) {
      if (!isSupportMode()) inner.set(key, value);
      else if (MEMORY_ONLY_KEYS.has(String(key))) memory.set(String(key), value);
      else session.set(key, value);
    },
    get(key) {
      if (!isSupportMode()) return inner.get(key);
      if (MEMORY_ONLY_KEYS.has(String(key))) return (memory.get(String(key)) as any) ?? null;
      const v = session.get(key);
      if (v !== null || SESSION_ONLY_KEYS.has(String(key))) return v;
      return inner.get(key);
    },
    remove(key) {
      if (!isSupportMode()) inner.remove(key);
      else if (MEMORY_ONLY_KEYS.has(String(key))) memory.delete(String(key));
      else session.remove(key);
    },
    clear() {
      if (isSupportMode()) clearSupportSession(storagePrefix);
      else inner.clear();
    },
  };
}

export function supportRemainingMs(info: SupportInfo | null | undefined, now = Date.now()): number | null {
  if (!info?.expires_at) return null;
  const t = Date.parse(info.expires_at);
  return Number.isFinite(t) ? t - now : null;
}

export function formatSupportRemaining(ms: number | null): string {
  if (ms === null) return '';
  if (ms <= 0) return '已到期';
  const totalMin = Math.floor(ms / 60000);
  const h = Math.floor(totalMin / 60);
  const m = totalMin % 60;
  if (h > 0) return `${h} 小时 ${m} 分`;
  if (totalMin > 0) return `${m} 分钟`;
  return `${Math.max(1, Math.floor(ms / 1000))} 秒`;
}

/** 「平台客服 张*」 */
export function maskStaff(name: string | null | undefined): string {
  const n = String(name ?? '').trim();
  return n ? `平台客服 ${n.slice(0, 1)}*` : '平台客服';
}
