/**
 * 收件箱「跳转处理」：按推送模块策略执行（见 action-url-policy）。
 */

import { parseActionUrl } from './action-url-policy';
import { getOriginalServiceAccountLink } from './service-account-link';

export type NavigateActionResult =
  | { ok: true; mode: 'internal' | 'external' }
  | { ok: false; reason: string; cancelled?: boolean };

export async function navigateActionUrl(
  raw: string,
  options: {
    push: (path: string) => unknown;
    /** 外链二次确认；返回 false 则取消 */
    confirmExternal?: (href: string) => boolean | Promise<boolean>;
  },
): Promise<NavigateActionResult> {
  const original = getOriginalServiceAccountLink(raw, window.location.origin);
  const parsed = parseActionUrl(original || raw);
  if (!parsed.ok) return { ok: false, reason: parsed.reason };

  if (parsed.kind === 'internal') {
    options.push(parsed.path);
    return { ok: true, mode: 'internal' };
  }

  const allowed = options.confirmExternal ? await options.confirmExternal(parsed.href) : true;
  if (!allowed) return { ok: false, reason: '已取消跳转', cancelled: true };

  window.open(parsed.href, '_blank', 'noopener,noreferrer');
  return { ok: true, mode: 'external' };
}
