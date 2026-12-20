import type { Answers, Others } from './types';

const DEVICE_KEY = 'survey:device';

/** 设备指纹：首次生成 24 位随机串，后端按 ^[A-Za-z0-9_-]{8,64}$ 校验 */
export function deviceId(): string {
  let d = localStorage.getItem(DEVICE_KEY);
  if (!d || !/^[A-Za-z0-9_-]{8,64}$/.test(d)) {
    const chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
    const arr = new Uint8Array(24);
    crypto.getRandomValues(arr);
    d = Array.from(arr, (b) => chars[b % chars.length]).join('');
    localStorage.setItem(DEVICE_KEY, d);
  }
  return d;
}

interface Draft {
  version: number;
  answers: Answers;
  others: Others;
  page: number;
  started_at: string;
  /** 考试的开考令牌（服务端签发），刷新页面后接着用 */
  attempt_token?: string | null;
  saved_at: number;
}

function draftKey(code: string) {
  return `survey:draft:${code}`;
}

export function loadDraft(code: string, version: number): Draft | null {
  try {
    const raw = localStorage.getItem(draftKey(code));
    if (!raw) return null;
    const d = JSON.parse(raw) as Draft;
    if (d.version !== version) return null;
    if (Date.now() - d.saved_at > 7 * 86400 * 1000) return null;
    return d;
  } catch {
    return null;
  }
}

export function saveDraft(code: string, d: Omit<Draft, 'saved_at'>) {
  try {
    localStorage.setItem(draftKey(code), JSON.stringify({ ...d, saved_at: Date.now() }));
  } catch {
    /* 容量满等忽略 */
  }
}

export function clearDraft(code: string) {
  localStorage.removeItem(draftKey(code));
}

export function markSubmitted(code: string) {
  localStorage.setItem(`survey:done:${code}`, String(Date.now()));
}
export function wasSubmitted(code: string): boolean {
  return localStorage.getItem(`survey:done:${code}`) !== null;
}
