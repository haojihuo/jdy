import type { AdminLine, DistLink, DistOrder, DistributionApi, PoolProduct, SellerProduct } from '@/service/api/distribution';

/**
 * Q5 分销的演示数据（DISTRIBUTION_API_MODE = 'mock'，或 'auto' 下 Q4 接口 404 时的读接口兜底；页面会标「演示数据」）。
 * 只放内存，不发任何请求。
 */
export function createMockDistributionApi(): DistributionApi {
  const pool: PoolProduct[] = [
    p(1, 'P9-OCEAN', '海洋商务主题', 'site_theme', '九号服务商', 19900, 20),
    p(2, 'P12-INK', '水墨雅致主题', 'site_theme', '十二号设计', 29900, 15),
    p(3, 'P9-GALLERY', '作品画廊区块', 'site_section', '九号服务商', 4900, 30),
    p(4, 'P7-BUILD', '官网代建（标准版）', 'site_service', '七号网络', 380000, 10),
  ];
  const links: DistLink[] = [
    { id: 1, code: 'demo000000000001', product_id: 1, product_code: 'P9-OCEAN', product_title: '海洋商务主题', url: '/app-market/product/1?dist=demo000000000001', status: 'ACTIVE', poster: { title: '海洋商务主题', icon: null, price_from_cents: 19900, distributor_name: '五号伙伴' }, rate_percent: 20, clicks: 132, orders: 4, gmv_cents: 79600, commission_cents: 12736, created_at: '2026-12-01T10:00:00' },
  ];
  const orders: DistOrder[] = [
    { order_no: 'MO20261203001', line_no: 1, product_title: '海洋商务主题', buyer_name: '天津某安全评价公司', amount_cents: 19900, rate_percent: 20, commission_cents: 3184, status: 'PAID', created_at: '2026-12-03T09:12:00' },
    { order_no: 'MO20261120007', line_no: 1, product_title: '海洋商务主题', buyer_name: '某制造企业', amount_cents: 19900, rate_percent: 20, commission_cents: 3184, status: 'COMPLETED', created_at: '2026-11-20T15:40:00' },
  ];
  const seller: SellerProduct[] = [
    { product_id: 1, product_code: 'P9-OCEAN', title: '海洋商务主题', kind: 'site_theme', status: 'ON_SALE', price_from_cents: 19900, rate_percent: 20, rate_updated_at: '2026-11-01T00:00:00', distributable: true, enabled: true },
    { product_id: 3, product_code: 'P9-GALLERY', title: '作品画廊区块', kind: 'site_section', status: 'ON_SALE', price_from_cents: 4900, rate_percent: 0, rate_updated_at: null, distributable: true, enabled: false },
  ];
  const lines: AdminLine[] = orders.map((o) => ({ ...o, seller_name: '九号服务商', distributor_name: '五号伙伴' }));

  return {
    async pool(q) {
      const rows = pool.filter((x) => (!q.q || x.title.includes(q.q)) && (!q.kind || x.kind === q.kind));
      return { items: rows, total: rows.length };
    },
    async links() {
      return { items: links, total: links.length };
    },
    async createLink(productId) {
      const prod = pool.find((x) => x.product_id === productId);
      const dc = `demo${String(links.length + 1).padStart(12, '0')}`;
      const l: DistLink = { id: links.length + 1, code: dc, product_id: productId, product_code: prod?.product_code ?? '', product_title: prod?.title ?? '', url: `/app-market/product/${productId}?dist=${dc}`, status: 'ACTIVE', poster: prod ? { title: prod.title, icon: null, price_from_cents: prod.price_from_cents, distributor_name: '演示伙伴' } : null, rate_percent: prod?.rate_percent ?? 0, clicks: 0, orders: 0, gmv_cents: 0, commission_cents: 0, created_at: new Date().toISOString() };
      links.unshift(l);
      return l;
    },
    async stats(days) {
      const trend = Array.from({ length: Math.min(days, 30) }, (_, i) => ({ day: `D-${days - i}`, clicks: (i * 7) % 13, orders: i % 9 === 0 ? 1 : 0, commission_cents: i % 9 === 0 ? 3184 : 0 }));
      return { days, clicks: 132, orders: 4, gmv_cents: 79600, commission_pending_cents: 3184, commission_settled_cents: 9552, commission_void_cents: 0, trend };
    },
    async orders() {
      return { items: orders, total: orders.length };
    },
    async sellerProducts() {
      return { items: seller, total: seller.length };
    },
    async setSellerRate(id, rate) {
      const s = seller.find((x) => x.product_id === id);
      if (!s) throw new Error('商品不存在');
      s.rate_percent = rate;
      s.enabled = rate > 0;
      s.rate_updated_at = new Date().toISOString();
      return s;
    },
    async adminSummary(q) {
      return { from: q.from ?? '', to: q.to ?? '', orders: 4, gmv_cents: 79600, commission_cents: 12736, void_cents: 0, distributors: 1, sellers: 1 };
    },
    async adminLines() {
      return { items: lines, total: lines.length };
    },
    async adminRank(q) {
      return { items: [{ id: 5, name: q.by === 'product' ? '海洋商务主题' : '五号伙伴', orders: 4, gmv_cents: 79600, commission_cents: 12736 }], total: 1 };
    },
  };
}

function p(id: number, code: string, title: string, kind: PoolProduct['kind'], seller: string, price: number, rate: number): PoolProduct {
  return { product_id: id, product_code: code, title, kind, seller_name: seller, cover: null, price_from_cents: price, rate_percent: rate, est_commission_cents: Math.floor((price * 0.8 * rate) / 100), sales: 10 + id, own: false, has_link: id === 1 };
}
