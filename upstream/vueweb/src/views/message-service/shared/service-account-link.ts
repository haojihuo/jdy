/** 微信图文和站内信共用 sendurl：微信先到提示页，站内信继续使用原链接。 */
export const SERVICE_ACCOUNT_LINK_PATH = '/message-pc-link.html';

export function buildServiceAccountLink(raw: string, origin: string): string | null {
  try {
    const base = new URL(origin);
    const target = new URL(raw, base);
    if (
      !['http:', 'https:'].includes(base.protocol) ||
      !['http:', 'https:'].includes(target.protocol)
    ) {
      return null;
    }
    const bridge = new URL(SERVICE_ACCOUNT_LINK_PATH, base);
    bridge.searchParams.set('target', target.href);
    return bridge.href;
  } catch {
    return null;
  }
}

export function getOriginalServiceAccountLink(raw: string, origin: string): string | null {
  try {
    const bridge = new URL(raw, origin);
    if (bridge.origin !== origin || bridge.pathname !== SERVICE_ACCOUNT_LINK_PATH) return null;
    const targetValue = bridge.searchParams.get('target');
    if (!targetValue) return null;
    const target = new URL(targetValue);
    return ['http:', 'https:'].includes(target.protocol) ? target.href : null;
  } catch {
    return null;
  }
}
