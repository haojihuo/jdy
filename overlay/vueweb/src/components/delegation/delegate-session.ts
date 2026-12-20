/**
 * 委托模式会话（合作伙伴 F 包，P5 §2「前端会话隔离」；第二批 W4 收紧，见下方「W4」）。
 *
 * 为什么放 sessionStorage：伙伴员工自己的登录态在 localStorage（所有标签页共享）。委托 token 绑的是客户企业，
 * 如果也写进 localStorage，会把伙伴自己企业的登录态顶掉，其他标签页也会悄悄变成客户企业。
 * 所以委托会话只活在「委托进入」打开的那个标签页的 sessionStorage 里，关标签页即结束。
 *
 * 做法：不逐个改上游读 token 的地方（getAuthorization、getToken、路由守卫、菜单会话戳、组织选择器、hardsys、report-view……），
 * 而是在 utils/storage.ts 的 localStg 外面包一层（patches.d/78-partner-delegation-fe.mjs）：
 *   - 本标签页处于委托模式时，localStg 的所有写入都落到 sessionStorage（前缀 `<SOY_>dlg_`），一个字节都不写 localStorage；
 *   - 读：先读 sessionStorage 那一份；没有的偏好类键（语言、主题色、暗色……）回退读 localStorage；
 *     token / companyId / refreshToken / lastLoginUserId / globalTabs 这几个会话键绝不回退（否则会读到伙伴本人的 token）。
 *   - remove / clear 也只动 sessionStorage 那一份。上游 resetStore → clearAuthStorage 在委托标签页里因此只清委托会话。
 * 这样上游所有直读 `localStg.get('token')` 的地方（P5 §2 第 5 条点名的 5 处 + getAuthorization / getToken）自动拿到委托 token。
 *
 * W4（F §5 第 22 条）：
 *   - 委托 token / refreshToken 只放在本模块的内存变量里，不再写 sessionStorage（XSS 读存储拿不到长期有效的委托 token）；
 *     sessionStorage 里只剩不含密钥的会话标记（委托单号、目标企业、怎样重新进入）和偏好类键。
 *   - 刷新页面内存清空：delegate-boot.ts 在应用启动前用伙伴本人的登录态（localStorage）重新取一次性进入码、换新的委托 token
 *     （等于自动再点一次「进入」，服务端照样校验状态 / 在册 / 有效期，单会话会顶掉旧 token）。取不到就结束委托。
 *   - localforage 也按委托会话隔离：委托标签页里的键加前缀 dlg_<委托单 id>_，读写删清都只碰这一份（jdy2DelegateAwareForage）。
 *
 * 本文件不能依赖 Vue / axios / storage.ts（storage.ts 会 import 它，避免循环），只用 window.sessionStorage。
 */

/** 委托会话标记（原始键名，不带 SOY_ 前缀，避免被 localStg 的转发规则误读） */
export const DELEGATE_SESSION_KEY = 'jdy2_delegate_session';

/** 会话键：委托模式下绝不回退去读 localStorage */
const SESSION_ONLY_KEYS = new Set(['token', 'refreshToken', 'companyId', 'lastLoginUserId', 'globalTabs']);

/** W4：只放内存、绝不落任何存储的键 */
const MEMORY_ONLY_KEYS = new Set(['token', 'refreshToken']);
const memory = new Map<string, unknown>();

/** 刷新后怎样重新拿进入码（都不是密钥）：伙伴工作台「进入」或审核人「进沙箱试填」 */
export interface DelegateReentry {
  via: 'workbench' | 'preview';
  delegation_id: number;
  target: 'sandbox' | 'production';
}

export interface DelegateInfo {
  delegation_id: number;
  delegation_no?: string;
  mode: 'sandbox' | 'production';
  target_company_id: number;
  target_company_name?: string | null;
  partner_name?: string | null;
  real_user_id?: number;
  user_display?: string | null;
  mobile_tail?: string | null;
  /** 委托 token 的过期时间（ISO8601），绝对 8 小时与授权到期取小 */
  expires_at?: string | null;
  idle_minutes?: number;
}

export interface DelegateSession {
  info: DelegateInfo;
  started_at: string;
  /** 没有时（旧链接进来的）刷新后无法恢复，只能结束委托 */
  reentry?: DelegateReentry | null;
}

/** 委托 token 是否在内存里（刷新后为 false，由 delegate-boot 恢复） */
export function hasDelegateToken(): boolean {
  return typeof memory.get('token') === 'string' && Boolean(memory.get('token'));
}

function ss(): Storage | null {
  try {
    return typeof window !== 'undefined' ? window.sessionStorage : null;
  } catch {
    return null;
  }
}

export function readDelegateSession(): DelegateSession | null {
  const s = ss();
  if (!s) return null;
  const raw = s.getItem(DELEGATE_SESSION_KEY);
  if (!raw) return null;
  try {
    const parsed = JSON.parse(raw) as DelegateSession;
    if (parsed && parsed.info && Number(parsed.info.delegation_id) > 0) return parsed;
  } catch {
    // 坏数据按不在委托模式处理
  }
  return null;
}

/** 本标签页是否处于委托模式 */
export function isDelegateMode(): boolean {
  return readDelegateSession() !== null;
}

let storagePrefixCache = '';

/**
 * 进入委托模式：委托 token 只进内存；sessionStorage 写会话标记和目标企业（companyId 写成和 createStorage 一样的 JSON 格式）。
 * 由 delegate-boot.ts 在应用启动前调用，之后所有 store 用委托 token 初始化。
 * keepPrefs=true（刷新恢复）时保留本标签页已有的委托偏好键（标签页、主题等），只换 token。
 */
export function startDelegateSession(
  token: string,
  info: DelegateInfo,
  reentry: DelegateReentry | null = null,
  storagePrefix = storagePrefixCache,
  keepPrefs = false,
): void {
  const s = ss();
  if (!s) throw new Error('浏览器禁用了会话存储，无法进入委托模式');
  const prev = readDelegateSession();
  if (!keepPrefs || !prev || prev.info.delegation_id !== info.delegation_id || prev.info.target_company_id !== info.target_company_id) {
    clearDelegateSession(storagePrefix);
  }
  const p = `${storagePrefix}dlg_`;
  // 兼容第一批：老版本把 token 落在 sessionStorage，这里顺手清掉
  s.removeItem(`${p}token`);
  s.removeItem(`${p}refreshToken`);
  memory.set('token', token);
  s.setItem(`${p}companyId`, JSON.stringify(info.target_company_id));
  s.setItem(
    DELEGATE_SESSION_KEY,
    JSON.stringify({ info, started_at: prev?.started_at ?? new Date().toISOString(), reentry } as DelegateSession),
  );
}

/** 伙伴本人的 token（localStorage，createStorage 的 JSON 格式）。委托标签页刷新恢复时用它重新取进入码；读不到返回空串 */
export function ownLoginToken(storagePrefix = storagePrefixCache): string {
  try {
    const raw = window.localStorage.getItem(`${storagePrefix}token`);
    const v = raw ? JSON.parse(raw) : '';
    return typeof v === 'string' ? v : '';
  } catch {
    return '';
  }
}

/** 结束委托模式：只清本标签页 sessionStorage 里委托相关的键，localStorage（伙伴本人登录态）一个字节不动 */
export function clearDelegateSession(storagePrefix = storagePrefixCache): void {
  const s = ss();
  if (!s) return;
  const p = `${storagePrefix}dlg_`;
  const keys: string[] = [];
  for (let i = 0; i < s.length; i += 1) {
    const k = s.key(i);
    if (k && k.startsWith(p)) keys.push(k);
  }
  keys.forEach((k) => s.removeItem(k));
  const prev = readDelegateSession();
  s.removeItem(DELEGATE_SESSION_KEY);
  memory.clear();
  if (prev) clearDelegateForage(prev.info.delegation_id);
}

interface StorageLike<T extends object> {
  set<K extends keyof T>(key: K, value: T[K]): void;
  get<K extends keyof T>(key: K): T[K] | null;
  remove(key: keyof T): void;
  clear(): void;
}

/**
 * 包装 localStg：委托模式时把读写转到 sessionStorage（见文件头）。非委托模式完全等于原来的 localStg。
 * 每次调用都现判模式（不缓存）：进入 / 退出委托后不用刷新包装对象。
 */
export function jdy2DelegateAwareStorage<T extends object>(
  local: StorageLike<T>,
  session: StorageLike<T>,
  storagePrefix = '',
): StorageLike<T> {
  storagePrefixCache = storagePrefix;
  return {
    set(key, value) {
      if (!isDelegateMode()) local.set(key, value);
      else if (MEMORY_ONLY_KEYS.has(String(key))) memory.set(String(key), value);
      else session.set(key, value);
    },
    get(key) {
      if (!isDelegateMode()) return local.get(key);
      if (MEMORY_ONLY_KEYS.has(String(key))) return (memory.get(String(key)) as any) ?? null;
      const v = session.get(key);
      if (v !== null || SESSION_ONLY_KEYS.has(String(key))) return v;
      // 偏好类键回退读伙伴本人的设置（只读，不会写回 localStorage）
      return local.get(key);
    },
    remove(key) {
      if (!isDelegateMode()) local.remove(key);
      else if (MEMORY_ONLY_KEYS.has(String(key))) memory.delete(String(key));
      else session.remove(key);
    },
    clear() {
      // 上游 clear() 会清整个存储；委托模式下只清委托这一份
      if (isDelegateMode()) clearDelegateSession(storagePrefix);
      else local.clear();
    },
  };
}

// ---------------------------------------------------------------- localforage 隔离（W4）

interface ForageLike {
  getItem(key: any, ...rest: any[]): Promise<any>;
  setItem(key: any, value: any, ...rest: any[]): Promise<any>;
  removeItem(key: any, ...rest: any[]): Promise<void>;
  keys(...rest: any[]): Promise<string[]>;
  clear(...rest: any[]): Promise<void>;
  iterate(fn: (value: any, key: string, n: number) => any, ...rest: any[]): Promise<any>;
}

let forageRef: ForageLike | null = null;
const FORAGE_DLG = 'dlg_';

function foragePrefix(): string | null {
  const s = readDelegateSession();
  return s ? `${FORAGE_DLG}${s.info.delegation_id}_` : null;
}

/** 结束委托时清掉这张委托在 localforage 里的那份（尽力而为，失败不影响退出） */
function clearDelegateForage(delegationId: number): void {
  const f = forageRef;
  if (!f) return;
  const p = `${FORAGE_DLG}${delegationId}_`;
  f.keys()
    .then((keys) => Promise.all(keys.filter((k) => k.startsWith(p)).map((k) => f.removeItem(k))))
    .catch(() => undefined);
}

/**
 * 包装 storage.ts 的 localforage（patches.d/78 接入）：委托标签页里所有键加 dlg_<委托单 id>_ 前缀，
 * keys / iterate 只看得到本委托的键（去掉前缀后给出），clear 只清本委托的；非委托模式看不到任何 dlg_ 键，行为与原来一致。
 */
export function jdy2DelegateAwareForage<F extends object>(forage: F): F {
  const f = forage as unknown as ForageLike;
  forageRef = f;
  const wrapped: Partial<ForageLike> = {
    getItem: (key, ...rest) => f.getItem(`${foragePrefix() ?? ''}${String(key)}`, ...rest),
    setItem: (key, value, ...rest) => f.setItem(`${foragePrefix() ?? ''}${String(key)}`, value, ...rest),
    removeItem: (key, ...rest) => f.removeItem(`${foragePrefix() ?? ''}${String(key)}`, ...rest),
    keys: async () => {
      const p = foragePrefix();
      const all = await f.keys();
      return p ? all.filter((k) => k.startsWith(p)).map((k) => k.slice(p.length)) : all.filter((k) => !k.startsWith(FORAGE_DLG));
    },
    clear: async () => {
      const p = foragePrefix();
      if (!p) return f.clear();
      const all = await f.keys();
      await Promise.all(all.filter((k) => k.startsWith(p)).map((k) => f.removeItem(k)));
      return undefined;
    },
    iterate: (fn, ...rest) => {
      const p = foragePrefix();
      let n = 0;
      return f.iterate((value, key) => {
        const mine = p ? key.startsWith(p) : !key.startsWith(FORAGE_DLG);
        if (!mine) return undefined;
        n += 1;
        return fn(value, p ? key.slice(p.length) : key, n);
      }, ...rest);
    },
  };
  return new Proxy(forage, {
    get(target, prop, receiver) {
      if (typeof prop === 'string' && prop in wrapped) return (wrapped as Record<string, unknown>)[prop];
      return Reflect.get(target, prop, receiver);
    },
  });
}

/** 手机号只留尾号（水印用） */
export function mobileTail(mobile: string | null | undefined): string {
  const digits = String(mobile ?? '').replace(/\D/g, '');
  return digits.length >= 4 ? digits.slice(-4) : '';
}

/** 距离委托 token 过期还有多少毫秒；没有过期时间返回 null */
export function delegateRemainingMs(info: DelegateInfo | null | undefined, now = Date.now()): number | null {
  if (!info?.expires_at) return null;
  const t = Date.parse(info.expires_at);
  return Number.isFinite(t) ? t - now : null;
}

export function formatRemaining(ms: number | null): string {
  if (ms === null) return '';
  if (ms <= 0) return '已到期';
  const totalMin = Math.floor(ms / 60000);
  const d = Math.floor(totalMin / 1440);
  const h = Math.floor((totalMin % 1440) / 60);
  const m = totalMin % 60;
  if (d > 0) return `${d} 天 ${h} 小时`;
  if (h > 0) return `${h} 小时 ${m} 分`;
  return `${m} 分钟`;
}
