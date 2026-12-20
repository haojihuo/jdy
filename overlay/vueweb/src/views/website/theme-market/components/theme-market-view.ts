import type { LicenseInfo, MarketItem } from '@/service/api/site-market';

/**
 * Q5 主题与区块市场：页面共用的纯函数（有单测 theme-market-view.test.ts）。
 */

export const THEME_MARKET_ROUTE = {
  routeKey: 'website_theme-market',
  title: '主题与区块市场',
  localIcon: 'menu-website',
} as const;

type TagType = 'success' | 'info' | 'warning' | 'danger' | 'primary';

export function yuan(cents: number | null | undefined): string {
  if (cents === null || cents === undefined || !Number.isFinite(cents)) return '—';
  const v = cents / 100;
  return `¥${Number.isInteger(v) ? v : v.toFixed(2)}`;
}

export function priceText(item: Pick<MarketItem, 'price_mode' | 'price_from_cents' | 'official' | 'license'>): string {
  if (item.official && !item.license.need) return '官方免费';
  if (item.price_mode === 'free') return '免费领取';
  if (item.price_from_cents === null) return '收费';
  return `${yuan(item.price_from_cents)} 起`;
}

export function licenseTag(lic: LicenseInfo): { text: string; type: TagType } | null {
  switch (lic.state) {
    case 'FREE':
      return null;
    case 'ACTIVE':
      return { text: lic.expires_at ? `已拥有 · ${lic.expires_at.slice(0, 10)} 到期` : '已拥有', type: 'success' };
    case 'EXPIRED':
      return { text: '授权已过期', type: 'danger' };
    case 'REVOKED':
      return { text: '授权已撤销', type: 'danger' };
    case 'SUSPENDED':
      return { text: '授权已暂停', type: 'warning' };
    default:
      return null;
  }
}

export function owned(lic: LicenseInfo): boolean {
  return lic.state === 'ACTIVE' || lic.state === 'FREE';
}

/** 卡片主按钮：正在用 / 应用 / 放进编辑器 / 购买 / 领取 / 续费 */
export type PrimaryAction = 'using' | 'apply' | 'add-to-editor' | 'in-editor' | 'buy' | 'claim' | 'renew' | 'unavailable';

export function primaryAction(item: MarketItem): PrimaryAction {
  if (owned(item.license)) {
    if (item.kind === 'theme') return item.applied ? 'using' : item.previewable ? 'apply' : 'unavailable';
    if (item.in_editor) return 'in-editor';
    return item.previewable ? 'add-to-editor' : 'unavailable';
  }
  if (!item.product_code) return 'unavailable';
  if (['EXPIRED', 'REVOKED', 'SUSPENDED'].includes(item.license.state)) return 'renew';
  return item.price_mode === 'free' ? 'claim' : 'buy';
}

export const ACTION_TEXT: Record<PrimaryAction, string> = {
  using: '正在使用',
  apply: '应用到站点',
  'add-to-editor': '放进编辑器',
  'in-editor': '已在编辑器',
  buy: '去购买',
  claim: '免费领取',
  renew: '去续费',
  unavailable: '暂不可用',
};

export function ownerText(item: Pick<MarketItem, 'official' | 'owner_name'>): string {
  if (item.official) return '平台官方';
  return item.owner_name || '服务商';
}

/** 主题卡片的色块（tokens 里的颜色，最多 4 个） */
export function swatches(tokens: Record<string, string> | undefined): string[] {
  return Object.values(tokens || {})
    .filter((c) => /^#[0-9a-fA-F]{3,8}$/.test(c))
    .slice(0, 4);
}
