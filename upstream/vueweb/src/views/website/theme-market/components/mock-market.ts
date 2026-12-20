import type { CatalogResult, MarketItem, MineItem, SiteMarketApi } from '@/service/api/site-market';

/**
 * Q5 主题与区块市场的前端假后端（只在 SITE_MARKET_API_MODE = 'mock' 或本机 localStorage jdy2_site_market_api=mock 时加载）。
 * 数据只放内存，刷新即重置；试穿返回空配置（预览框显示「暂无预览」）。
 */
export function createMockSiteMarketApi(): SiteMarketApi {
  const lic = (state: MarketItem['license']['state'], need = true) => ({ need, state, expires_at: state === 'ACTIVE' ? '2027-12-31' : null });
  let theme = 'steady-blue';
  const items: MarketItem[] = [
    base('theme', 'steady-blue', '稳重蓝', '安评 / 职卫类机构，默认主题', true, 'free', null, lic('FREE', false), { '--c-primary': '#1F5FBF', '--c-accent': '#F29B30' }),
    base('theme', 'tech-dark', '科技深色', '制造 / 科技企业', true, 'free', null, lic('FREE', false), { '--c-primary': '#0B1220', '--c-accent': '#22D3EE' }),
    base('theme', 'clean-white', '简约白', '通用企业', true, 'free', null, lic('FREE', false), { '--c-primary': '#111827', '--c-accent': '#10B981' }),
    base('theme', 'p9-ocean', '海洋商务', '蓝绿渐变、大图横幅，适合外贸与物流', false, 'paid', 19900, lic('NONE'), { '--c-primary': '#0E7490', '--c-accent': '#F59E0B' }),
    base('theme', 'p12-ink', '水墨雅致', '中式留白，适合文旅与咨询', false, 'free', 0, lic('ACTIVE'), { '--c-primary': '#1F2937', '--c-accent': '#B91C1C' }),
    base('section', 'p9_gallery', '作品画廊', '瀑布流作品展示，支持灯箱', false, 'paid', 4900, lic('EXPIRED')),
    base('section', 'p12_price_table', '价格表', '三档套餐对比', false, 'free', 0, lic('NONE')),
  ];
  const sync = () => items.forEach((i) => { if (i.kind === 'theme') i.applied = i.key === theme; });
  sync();

  return {
    async catalog(q): Promise<CatalogResult> {
      sync();
      const rows = items.filter((i) => i.kind === q.kind)
        .filter((i) => !q.q || i.title.includes(q.q) || i.summary.includes(q.q))
        .filter((i) => !q.price || (q.price === 'owned' ? ['ACTIVE', 'FREE'].includes(i.license.state) : i.price_mode === q.price))
        .filter((i) => !q.owner || (q.owner === 'official') === i.official);
      return { items: rows.map((r) => ({ ...r })), total: rows.length, market_live: true, site: { id: 1, theme }, partner_items_enabled: true };
    },
    async mine() {
      return items.filter((i) => i.license.state !== 'NONE' && i.license.state !== 'FREE').map(toMine);
    },
    async refresh() {
      return this.mine();
    },
    async status() {
      const bad = items.filter((i) => i.license.need && i.license.state !== 'ACTIVE' && (i.kind === 'theme' ? i.key === theme : i.in_editor));
      return {
        site: { id: 1 },
        blocking: bad.length > 0,
        problems: bad.map((i) => ({ kind: i.kind, key: i.key, title: i.title, state: i.license.state, expires_at: null, product_code: i.product_code, pages: ['首页'], message: `「${i.title}」授权已过期，请续费或更换后再发布` })),
      };
    },
    async editorSections() {
      return items.filter((i) => i.kind === 'section' && i.in_editor).map((i) => ({
        type: i.key, title: i.title, description: i.summary, owner: i.owner, available: true, license: i.license,
        usable: i.license.state === 'ACTIVE', message: i.license.state === 'ACTIVE' ? '' : '授权已过期',
      }));
    },
    async removeEditorSection(key) {
      const it = items.find((i) => i.kind === 'section' && i.key === key);
      if (it) it.in_editor = false;
    },
    async tryOn(req) {
      return { page: req.page || 'home', config: {}, anchor: req.kind === 'section' ? 'sec-mk-tryon' : null };
    },
    async apply(req) {
      const it = items.find((i) => i.kind === req.kind && i.key === req.key);
      if (!it || !['ACTIVE', 'FREE'].includes(it.license.state)) {
        throw Object.assign(new Error('还没有购买或领取'), { response: { status: 403, data: { code: 'SITE_MARKET_LICENSE_REQUIRED', message: '还没有购买或领取，请先到应用市场购买 / 领取', data: { product_code: it?.product_code } } } });
      }
      if (req.kind === 'theme') theme = req.key;
      else it.in_editor = true;
      return { kind: req.kind, key: req.key, applied: true, client_patch: null, revision: null };
    },
  };
}

function base(
  kind: MarketItem['kind'], key: string, title: string, summary: string, official: boolean, price: 'free' | 'paid', cents: number | null,
  license: MarketItem['license'], tokens: Record<string, string> = {},
): MarketItem {
  return {
    kind, key, title, summary, cover: null, screenshots: [], owner: official ? 'platform' : 'partner:9', owner_name: official ? '平台官方' : '演示服务商',
    official, price_mode: price, price_from_cents: cents, pricing_mode: null, category: '', industry: [], rating: official ? null : 4.8, sales: official ? null : 36,
    version: '1.0.0', product_code: official ? null : key.toUpperCase(), product_id: null,
    variants: kind === 'section' ? [{ key: 'grid', title: '网格' }, { key: 'masonry', title: '瀑布流' }] : [],
    previewable: true, tokens, license, applied: false, in_editor: false,
  };
}

function toMine(i: MarketItem): MineItem {
  return {
    kind: i.kind, key: i.key, title: i.title, owner: i.owner, official: i.official, product_code: i.product_code, license_id: 1,
    version: i.version, license: i.license, in_editor: i.in_editor, installable: true, checked_at: null,
  };
}
