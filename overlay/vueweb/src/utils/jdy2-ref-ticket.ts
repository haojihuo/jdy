/**
 * jdy2 overlay 新增文件（PR2 包，服务商推广）：推广票据在 PC 端的读写。
 *
 * 票据来源（按优先级）：
 *   1. 地址栏 ?t=<票据>（H5 落地页在电脑上打开时跳 /login/register?t=…；hash 路由时也可能在 # 后面）；
 *   2. localStorage `jdy2_ref_ticket`（H5 落地页用 uni.setStorageSync 写，同源共享；值可能是 uni 的 {type,data} 包装）；
 *   3. cookie `jdy2_ref_ticket`（/r/ 302 时 partner-service 写，Path=/）。
 * 读到 ?t= 时回写 localStorage（裸字符串），后面建企业时还能拿到。
 * 只认 43 位 base64url；格式不对一律当没有。票据本身不是凭证（只是归属），但也不打日志、不进地址栏以外的地方。
 */
export const REF_TICKET_KEY = 'jdy2_ref_ticket';

const TICKET_RE = /^[A-Za-z0-9_-]{43}$/;

function valid(v: unknown): v is string {
  return typeof v === 'string' && TICKET_RE.test(v);
}

function fromUrl(): string | null {
  try {
    const search = new URLSearchParams(window.location.search || '');
    const t = search.get('t');
    if (valid(t)) return t;
    const hash = window.location.hash || '';
    const q = hash.indexOf('?');
    if (q >= 0) {
      const ht = new URLSearchParams(hash.slice(q + 1)).get('t');
      if (valid(ht)) return ht;
    }
  } catch {
    // ignore
  }
  return null;
}

function fromStorage(): string | null {
  try {
    const raw = window.localStorage.getItem(REF_TICKET_KEY);
    if (!raw) return null;
    if (valid(raw)) return raw;
    // uni-app H5 的 setStorageSync 存成 {"type":"string","data":"…"}
    const parsed = JSON.parse(raw) as { data?: unknown } | string;
    if (valid(parsed)) return parsed;
    if (parsed && typeof parsed === 'object' && valid(parsed.data)) return parsed.data;
  } catch {
    // ignore
  }
  return null;
}

function fromCookie(): string | null {
  try {
    const hit = document.cookie
      .split(';')
      .map((s) => s.trim())
      .find((s) => s.startsWith(`${REF_TICKET_KEY}=`));
    if (!hit) return null;
    const v = decodeURIComponent(hit.slice(REF_TICKET_KEY.length + 1));
    return valid(v) ? v : null;
  } catch {
    return null;
  }
}

/** 页面进来时调一次：地址栏有票据就存下来（最后一次点击归因：覆盖旧的） */
export function captureRefTicket(): string | null {
  const t = fromUrl();
  if (t) {
    try {
      window.localStorage.setItem(REF_TICKET_KEY, t);
    } catch {
      // 隐私模式等存不了：cookie 还在
    }
    return t;
  }
  return getRefTicket();
}

export function getRefTicket(): string | null {
  return fromUrl() || fromStorage() || fromCookie();
}
