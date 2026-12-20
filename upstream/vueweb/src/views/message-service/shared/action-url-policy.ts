/**
 * 推送消息「点击跳转」策略（仅本模块）：
 * - 站内相对路径、同源绝对 URL → 允许（保存时尽量收成 pathname）
 * - http(s) 外链 → 允许但点击须二次确认
 * - javascript/data 等 → 拒绝
 */

export type ActionUrlKind = 'internal' | 'external' | 'invalid';

export type ActionUrlParseResult =
  | { ok: true; kind: 'internal'; path: string; display: string }
  | { ok: true; kind: 'external'; href: string; display: string }
  | { ok: false; kind: 'invalid'; reason: string };

const BLOCKED_SCHEME = /^(javascript|data|vbscript|file):/i;

function pickTrimmed(raw: unknown): string {
  return String(raw ?? '').trim();
}

function currentOrigin(): string {
  try {
    return window.location.origin;
  } catch {
    return '';
  }
}

/** 解析配置/收件箱中的跳转地址 */
export function parseActionUrl(raw: unknown): ActionUrlParseResult {
  const input = pickTrimmed(raw);
  if (!input) return { ok: false, kind: 'invalid', reason: '请输入跳转地址' };
  if (BLOCKED_SCHEME.test(input)) {
    return { ok: false, kind: 'invalid', reason: '不支持该跳转协议' };
  }

  const normalized = input.startsWith('//') ? `${window.location.protocol}${input}` : input;

  if (/^https?:\/\//i.test(normalized)) {
    try {
      const target = new URL(normalized);
      const origin = currentOrigin();
      if (origin && target.origin === origin) {
        const path = `${target.pathname}${target.search}${target.hash}` || '/';
        return { ok: true, kind: 'internal', path, display: path };
      }
      return { ok: true, kind: 'external', href: target.href, display: target.href };
    } catch {
      return { ok: false, kind: 'invalid', reason: '跳转地址格式无效' };
    }
  }

  if (/^[a-z][a-z0-9+.-]*:/i.test(normalized)) {
    return { ok: false, kind: 'invalid', reason: '仅支持站内路径或 http(s) 链接' };
  }

  const path = normalized.startsWith('/') ? normalized : `/${normalized}`;
  if (path.includes('://')) {
    return { ok: false, kind: 'invalid', reason: '跳转地址格式无效' };
  }
  return { ok: true, kind: 'internal', path, display: path };
}

/** 创建/保存前：校验并规范（同源绝对 URL → 站内 path） */
export function normalizeActionUrlForSave(raw: unknown): {
  ok: boolean;
  value: string;
  reason?: string;
  kind?: ActionUrlKind;
} {
  const parsed = parseActionUrl(raw);
  if (!parsed.ok) return { ok: false, value: '', reason: parsed.reason, kind: 'invalid' };
  if (parsed.kind === 'internal') {
    return { ok: true, value: parsed.path, kind: 'internal' };
  }
  return { ok: true, value: parsed.href, kind: 'external' };
}

/** 写入 crontab sendurl：跳转开启时规范地址，否则空串 */
export function resolveClickActionUrlForRequest(
  clickAction: string,
  clickActionUrl: unknown,
): string {
  if (clickAction !== '跳转') return '';
  const normalized = normalizeActionUrlForSave(clickActionUrl);
  if (normalized.ok) return normalized.value;
  return pickTrimmed(clickActionUrl);
}

export function actionUrlKindLabel(kind: ActionUrlKind | undefined): string {
  if (kind === 'external') return '外部链接';
  if (kind === 'internal') return '站内页面';
  return '';
}
