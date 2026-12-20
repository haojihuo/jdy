import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/**
 * Q5：商品分销前端接口（契约 product/29 J6；后端 Q4：market-service Modules/Distribution、partner-service Modules/Distribution、
 * billing Commission DISTRIBUTION）。三处页面共用：
 *   伙伴中心「分销中心」  market-service   /api/v1/market/partner/distribution/{catalog,links,orders,stats}  选品库、链接、业绩、分销订单
 *                         partner-service  /api/v1/partner/distribution/overview                            佣金汇总（数据在 billing）
 *   伙伴中心「分销设置」  market-service   /api/v1/market/partner/distribution/settings[/{id}]               卖家设比例（0–30 整数）+ 开关
 *   平台「分销报表」      market-service   /api/v1/market/admin/distribution/{report,lines}                 只读（网关只放平台管理员）
 * 字段以 product/site-handoff/Q4-分销接口.md（含文末变更记录）为准；market 分页 ?page=&per_page=。
 * 分销链接 / 海报二维码一律用接口回的 url，不在前端拼。
 * 佣金明细不在这里：跳 V2「推广收益」页（partner-center_earnings，明细类型 DISTRIBUTION）。
 *
 * ┌──────────────────────────────────────────────────────────────────────────────────────────────────────┐
 * │ 唯一切换点：DISTRIBUTION_API_MODE + DISTRIBUTION_PATHS。                                                │
 * │   'live' = 真接口；'mock' = 演示数据；'auto' = 真接口，接口 404（Q4 未部署）时退回演示数据并标 demo=true。 │
 * │ FD7 联调已通过，改成 'live'；localStorage 切 mock / auto 只在 pnpm dev 下生效，演示数据不进 dist。           │
 * └──────────────────────────────────────────────────────────────────────────────────────────────────────┘
 */
export const DISTRIBUTION_API_MODE: 'live' | 'mock' | 'auto' = 'live';

export const DISTRIBUTION_PATHS = {
  // market-service（分销人）
  pool: '/api/v1/market/partner/distribution/catalog',
  links: '/api/v1/market/partner/distribution/links',
  stats: '/api/v1/market/partner/distribution/stats',
  orders: '/api/v1/market/partner/distribution/orders',
  // partner-service（分销人的佣金汇总，数据在 billing）
  overview: '/api/v1/partner/distribution/overview',
  // market-service（卖家）
  sellerProducts: '/api/v1/market/partner/distribution/settings',
  // market-service（平台，只读）
  adminReport: '/api/v1/market/admin/distribution/report',
  adminLines: '/api/v1/market/admin/distribution/lines',
  // 买家落地（登录后：记归因）
  land: '/api/v1/market/distribution/land',
} as const;

/** 分销比例上限（J6：0–30 整数百分比） */
export const MAX_RATE_PERCENT = 30;

export type DistKind = 'site_theme' | 'site_section' | 'site_service' | 'app' | 'other';

export const KIND_TEXT: Record<DistKind, string> = {
  site_theme: '官网主题',
  site_section: '官网区块',
  site_service: '官网建设服务',
  app: '应用',
  other: '其他',
};

export interface PoolProduct {
  product_id: number;
  product_code: string;
  title: string;
  kind: DistKind;
  seller_name: string;
  cover: string | null;
  price_from_cents: number | null;
  rate_percent: number;
  /** 按起售价估算的单笔佣金（分；平台抽成后从卖家到手部分扣，最终以订单为准） */
  est_commission_cents: number | null;
  sales: number | null;
  /** 自己的商品：不能分销给自己（J6） */
  own: boolean;
  has_link: boolean;
}

export interface DistPoster {
  title: string;
  icon: string | null;
  price_from_cents: number | null;
  distributor_name: string;
}

export interface DistLink {
  id: number;
  code: string;
  product_id: number;
  product_code: string;
  product_title: string;
  /** 接口回的完整链接（二维码 / 海报只用它） */
  url: string;
  status: string;
  poster: DistPoster | null;
  rate_percent: number;
  clicks: number;
  orders: number;
  gmv_cents: number;
  commission_cents: number;
  created_at: string | null;
}

export interface DistStats {
  days: number;
  clicks: number;
  orders: number;
  gmv_cents: number;
  commission_pending_cents: number;
  commission_settled_cents: number;
  commission_void_cents: number;
  trend: { day: string; clicks: number; orders: number; commission_cents: number }[];
}

/** 分销订单行看的是 market 订单状态（佣金状态在 billing，见「推广收益」明细） */
export type DistOrderStatus = 'PAID' | 'FULFILLING' | 'PARTIAL' | 'DELIVERED' | 'COMPLETED' | 'REFUNDED' | 'CLOSED';

export const ORDER_STATUS: Record<DistOrderStatus, { text: string; type: 'info' | 'warning' | 'primary' | 'success' | 'danger' }> = {
  PAID: { text: '已支付', type: 'primary' },
  FULFILLING: { text: '交付中', type: 'warning' },
  PARTIAL: { text: '部分交付', type: 'warning' },
  DELIVERED: { text: '已交付', type: 'success' },
  COMPLETED: { text: '已完成', type: 'success' },
  REFUNDED: { text: '已退款', type: 'danger' },
  CLOSED: { text: '已关闭', type: 'info' },
};

export interface DistOrder {
  order_no: string;
  line_no: number | null;
  product_title: string;
  buyer_name: string;
  amount_cents: number;
  rate_percent: number;
  commission_cents: number;
  status: DistOrderStatus;
  created_at: string | null;
}

export interface SellerProduct {
  product_id: number;
  product_code: string;
  title: string;
  kind: DistKind;
  status: string;
  price_from_cents: number | null;
  rate_percent: number;
  /** 改动只对之后的订单生效（J6）：最近一次改动生效时间 */
  rate_updated_at: string | null;
  /** 平台官方商品 / 不在分销范围的商品不开商品分销 */
  distributable: boolean;
  enabled: boolean;
}

export interface AdminSummary {
  from: string;
  to: string;
  orders: number;
  gmv_cents: number;
  commission_cents: number;
  void_cents: number;
  distributors: number;
  sellers: number;
}

export interface AdminLine {
  order_no: string;
  line_no: number | null;
  product_title: string;
  seller_name: string;
  distributor_name: string;
  buyer_name: string;
  amount_cents: number;
  rate_percent: number;
  commission_cents: number;
  status: DistOrderStatus;
  created_at: string | null;
}

export interface AdminRankRow {
  id: number;
  name: string;
  orders: number;
  gmv_cents: number;
  commission_cents: number;
}

export interface Paged<T> {
  items: T[];
  total: number;
  /** 演示数据（Q4 未部署，auto 模式退回） */
  demo?: boolean;
}

// ---------------------------------------------------------------------------------------------- 工具

type Dict = Record<string, any>;

const isDict = (v: unknown): v is Dict => Boolean(v) && typeof v === 'object' && !Array.isArray(v);
const str = (v: unknown, d = ''): string => (typeof v === 'string' ? v : typeof v === 'number' ? String(v) : d);
const int = (v: unknown, d = 0): number => {
  const n = Number(v);
  return Number.isFinite(n) ? Math.trunc(n) : d;
};
const intOrNull = (v: unknown): number | null => (v === null || v === undefined || v === '' ? null : Number.isFinite(Number(v)) ? Math.trunc(Number(v)) : null);

export function yuan(cents: number | null | undefined): string {
  if (cents === null || cents === undefined || !Number.isFinite(cents)) return '—';
  return `¥${(cents / 100).toFixed(2)}`;
}

export function fmtTime(v: string | null | undefined): string {
  if (!v) return '—';
  return v.replace('T', ' ').slice(0, 16);
}

/** 比例：0–30 整数；超出夹到范围内 */
export function clampRate(v: unknown): number {
  const n = Math.round(Number(v));
  if (!Number.isFinite(n) || n < 0) return 0;
  return Math.min(MAX_RATE_PERCENT, n);
}

/** 只放 https 或站内相对地址 */
function safeUrl(v: unknown): string | null {
  const s = str(v);
  return s.startsWith('https://') || (s.startsWith('/') && !s.startsWith('//')) ? s : null;
}

/** 分销链接只认 http(s) 绝对地址或站内路径（防 javascript:） */
export function safeLink(v: unknown): string {
  const s = str(v);
  if (/^https?:\/\//i.test(s) || (s.startsWith('/') && !s.startsWith('//'))) return s;
  return '';
}

function kindOf(v: unknown, productType?: unknown): DistKind {
  const s = str(v).toLowerCase();
  if (str(productType).toUpperCase() === 'SERVICE') return 'site_service';
  if (s === 'site_theme' || s === 'site_section' || s === 'site_service') return s;
  if (s === 'app' || s === 'application') return 'app';
  return 'other';
}

function statusOf(v: unknown): DistOrderStatus {
  const s = str(v).toUpperCase();
  return (Object.keys(ORDER_STATUS) as DistOrderStatus[]).includes(s as DistOrderStatus) ? (s as DistOrderStatus) : 'PAID';
}

export class DistributionError extends Error {
  code: string;

  status: number;

  constructor(code: string, message: string, status = 0) {
    super(message || code);
    this.name = 'DistributionError';
    this.code = code;
    this.status = status;
  }
}

/** Q4 业务错误码 → 中文（接口 message 之外的兜底；冻结伙伴不能新建链接） */
export const DIST_ERROR_TEXT: Record<string, string> = {
  PARTNER_NOT_ACTIVE: '你的伙伴身份当前不可用（可能被平台临时冻结），暂时不能生成新的分销链接；已有链接和已成交订单不受影响。',
  FEATURE_DISABLED: '分销功能已暂停，请稍后再试',
  DIST_NOT_ELIGIBLE: '这个商品不在分销范围内（只支持官网主题、区块和官网建设服务）',
  VALIDATION_FAILED: '分销比例需为 0–30 的整数',
};

export function distributionErrorText(e: unknown, fallback = '操作失败，请稍后再试'): string {
  if (e instanceof DistributionError) return DIST_ERROR_TEXT[e.code] ?? (e.message || fallback);
  const body = (e as { response?: { data?: unknown; status?: number } })?.response?.data;
  if (isDict(body) && typeof body.code === 'string' && DIST_ERROR_TEXT[body.code]) return DIST_ERROR_TEXT[body.code];
  if (isDict(body) && typeof body.message === 'string' && body.message) return body.message;
  const status = (e as { response?: { status?: number } })?.response?.status;
  if (status === 403) return '没有权限';
  if (status === 429) return '操作太频繁，请稍后再试';
  return fallback;
}

function headers(): Record<string, string> {
  const h: Record<string, string> = { Accept: 'application/json', 'Content-Type': 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) h.Authorization = Authorization;
  return h;
}

function unwrap<T>(body: unknown, status: number): T {
  if (isDict(body) && 'code' in body && 'data' in body) {
    const code = String(body.code);
    if (!['OK', 'ok', '0000', '0'].includes(code)) throw new DistributionError(code, str(body.message), status);
    return body.data as T;
  }
  return body as T;
}

function clean(q?: object): Record<string, unknown> | undefined {
  if (!q) return undefined;
  const out: Record<string, unknown> = {};
  Object.entries(q).forEach(([k, v]) => {
    if (v !== undefined && v !== null && v !== '') out[k] = v;
  });
  return out;
}

async function http<T>(method: 'get' | 'post' | 'put', path: string, body?: unknown, params?: object): Promise<T> {
  const url = `${getServiceBaseURL()}${path}`;
  const res =
    method === 'get'
      ? await axios.get(url, { headers: headers(), params: clean(params) })
      : await axios[method](url, body ?? {}, { headers: headers() });
  return unwrap<T>(res.data, res.status);
}

function pageOf<T>(d: unknown, fn: (x: Dict) => T): Paged<T> {
  const rec = isDict(d) ? d : {};
  const arr = Array.isArray(d) ? d : Array.isArray(rec.items) ? rec.items : Array.isArray(rec.data) ? rec.data : [];
  const items = arr.filter(isDict).map(fn);
  return { items, total: int(rec.total ?? rec.meta?.total, items.length) };
}

// ---------------------------------------------------------------------------------------------- 归一化（Q4 字段名以其交接单为准，只改这里）

const bpToPct = (bp: unknown): number => clampRate(Number(bp ?? 0) / 100);

export function normalizePool(x: Dict): PoolProduct {
  const my = isDict(x.my_link) ? x.my_link : null;
  return {
    product_id: int(x.product_id ?? x.id),
    product_code: str(x.product_code ?? x.code),
    title: str(x.title),
    kind: kindOf(x.template_subtype ?? x.kind, x.product_type),
    seller_name: str(x.seller_name ?? x.owner_name),
    cover: safeUrl(x.icon ?? x.cover),
    price_from_cents: intOrNull(x.price_from_cents),
    rate_percent: clampRate(x.rate_pct ?? x.rate_percent),
    // 选品库不给预估（平台抽成要到下单定价时才定）
    est_commission_cents: intOrNull(x.est_commission_cents),
    sales: intOrNull(x.sales),
    // 选品库已排除自己的商品；字段保留给兼容
    own: Boolean(x.own),
    has_link: Boolean(my ?? x.has_link),
  };
}

function normalizePoster(v: unknown): DistPoster | null {
  if (!isDict(v)) return null;
  return { title: str(v.title), icon: safeUrl(v.icon), price_from_cents: intOrNull(v.price_from_cents), distributor_name: str(v.distributor_name) };
}

export function normalizeLink(x: Dict): DistLink {
  const poster = normalizePoster(x.poster);
  return {
    id: int(x.id),
    code: str(x.code),
    product_id: int(x.product_id),
    product_code: str(x.product_code),
    product_title: str(x.product_title ?? x.title ?? poster?.title),
    url: safeLink(x.url),
    status: str(x.status, 'ACTIVE'),
    poster,
    rate_percent: clampRate(x.rate_pct ?? (x.poster as Dict | undefined)?.rate_pct ?? x.rate_percent),
    clicks: int(x.clicks),
    orders: int(x.orders),
    gmv_cents: int(x.paid_cents ?? x.gmv_cents),
    commission_cents: int(x.est_commission_cents ?? x.commission_cents),
    created_at: str(x.created_at) || null,
  };
}

function normalizeOrder(x: Dict): DistOrder {
  return {
    order_no: str(x.order_no),
    line_no: intOrNull(x.line_no),
    product_title: str(x.title ?? x.product_title),
    // 买家脱敏：只给 buyer_ref
    buyer_name: str(x.buyer_name) || (x.buyer_ref ? `买家 ${str(x.buyer_ref)}` : ''),
    amount_cents: int(x.pay_cents ?? x.amount_cents),
    rate_percent: x.dist_rate_bp !== undefined ? bpToPct(x.dist_rate_bp) : clampRate(x.rate_percent),
    commission_cents: int(x.est_commission_cents ?? x.commission_cents),
    status: statusOf(x.order_status ?? x.status),
    created_at: str(x.paid_at ?? x.created_at) || null,
  };
}

function normalizeSeller(x: Dict): SellerProduct {
  return {
    product_id: int(x.product_id ?? x.id),
    product_code: str(x.product_code ?? x.code),
    title: str(x.title),
    kind: kindOf(x.template_subtype ?? x.kind, x.product_type),
    status: str(x.status),
    price_from_cents: intOrNull(x.price_from_cents),
    rate_percent: clampRate(x.rate_pct ?? x.rate_percent),
    rate_updated_at: str(x.updated_at ?? x.rate_updated_at) || null,
    distributable: x.eligible !== false && x.distributable !== false,
    enabled: Boolean(x.enabled),
  };
}

function normalizeAdminLine(x: Dict): AdminLine {
  const owner = int(x.owner_partner_id);
  const dist = int(x.distributor_partner_id);
  return {
    ...normalizeOrder(x),
    buyer_name: x.company_id ? `企业 #${int(x.company_id)}` : '',
    seller_name: str(x.seller_name) || (owner ? `伙伴 #${owner}` : ''),
    distributor_name: str(x.distributor_name) || (dist ? `伙伴 #${dist}` : ''),
  };
}

/** 统计区间：最近 days 天（含今天），YYYY-MM-DD */
export function spanOfDays(days: number, now = new Date()): { from: string; to: string } {
  const d = (t: Date) => `${t.getFullYear()}-${String(t.getMonth() + 1).padStart(2, '0')}-${String(t.getDate()).padStart(2, '0')}`;
  const from = new Date(now.getTime() - Math.max(0, days - 1) * 86400000);
  return { from: d(from), to: d(now) };
}

// ---------------------------------------------------------------------------------------------- 接口

export interface DistributionApi {
  pool(q: { q?: string; kind?: string; sort?: string; page?: number; per_page?: number }): Promise<Paged<PoolProduct>>;
  links(q: { page?: number; per_page?: number }): Promise<Paged<DistLink>>;
  createLink(productId: number): Promise<DistLink>;
  stats(days: number): Promise<DistStats & { demo?: boolean }>;
  orders(q: { status?: string; page?: number; per_page?: number }): Promise<Paged<DistOrder>>;
  sellerProducts(): Promise<Paged<SellerProduct>>;
  setSellerRate(productId: number, ratePercent: number, enabled?: boolean): Promise<SellerProduct>;
  adminSummary(q: { from?: string; to?: string }): Promise<AdminSummary & { demo?: boolean }>;
  adminLines(q: { from?: string; to?: string; q?: string; status?: string; page?: number; per_page?: number }): Promise<Paged<AdminLine>>;
  adminRank(q: { by: 'distributor' | 'product'; from?: string; to?: string }): Promise<Paged<AdminRankRow>>;
}

const POOL_KIND: Record<string, string> = { site_theme: 'theme', site_section: 'section', site_service: 'service' };

const liveApi: DistributionApi = {
  async pool(q) {
    const params = { keyword: q.q, kind: q.kind ? POOL_KIND[q.kind] ?? q.kind : undefined, page: q.page, per_page: q.per_page };
    return pageOf(await http('get', DISTRIBUTION_PATHS.pool, undefined, params), normalizePool);
  },
  async links(q) {
    return pageOf(await http('get', DISTRIBUTION_PATHS.links, undefined, q), normalizeLink);
  },
  async createLink(productId) {
    return normalizeLink((await http<Dict>('post', DISTRIBUTION_PATHS.links, { product_id: productId })) || {});
  },
  async stats(days) {
    const span = spanOfDays(days);
    const [d, o] = await Promise.all([
      http<Dict>('get', DISTRIBUTION_PATHS.stats, undefined, span),
      // 佣金汇总在 partner-service（数据在 billing）；拿不到不影响业绩数
      http<Dict>('get', DISTRIBUTION_PATHS.overview).catch(() => ({}) as Dict),
    ]);
    const s = d || {};
    const ov = o || {};
    return {
      days,
      clicks: int(s.clicks),
      orders: int(s.orders),
      gmv_cents: int(s.paid_cents),
      commission_pending_cents: int(ov.cooling_cents) + int(ov.due_cents) + int(ov.in_statement_cents),
      commission_settled_cents: int(ov.settled_cents),
      commission_void_cents: int(ov.void_cents) + Math.abs(int(ov.clawback_cents)),
      trend: [],
    };
  },
  async orders(q) {
    return pageOf(await http('get', DISTRIBUTION_PATHS.orders, undefined, { page: q.page, per_page: q.per_page }), normalizeOrder);
  },
  async sellerProducts() {
    return pageOf(await http('get', DISTRIBUTION_PATHS.sellerProducts), normalizeSeller);
  },
  async setSellerRate(productId, ratePercent, enabled) {
    const rate = clampRate(ratePercent);
    const body = { rate_pct: rate, enabled: enabled ?? rate > 0 };
    const d = await http<Dict>('put', `${DISTRIBUTION_PATHS.sellerProducts}/${encodeURIComponent(String(productId))}`, body);
    return normalizeSeller(isDict(d) ? d : {});
  },
  async adminSummary(q) {
    const d = (await http<Dict>('get', DISTRIBUTION_PATHS.adminReport, undefined, q)) || {};
    const t = isDict(d.totals) ? d.totals : {};
    return {
      from: q.from ?? '',
      to: q.to ?? '',
      orders: int(t.orders),
      gmv_cents: int(t.paid_cents),
      commission_cents: int(t.est_commission_cents),
      void_cents: int(t.refunded_cents),
      distributors: Array.isArray(d.by_distributor) ? d.by_distributor.length : 0,
      sellers: Array.isArray(d.by_product) ? d.by_product.length : 0,
    };
  },
  async adminLines(q) {
    return pageOf(await http('get', DISTRIBUTION_PATHS.adminLines, undefined, { page: q.page, per_page: q.per_page }), normalizeAdminLine);
  },
  async adminRank(q) {
    const d = (await http<Dict>('get', DISTRIBUTION_PATHS.adminReport, undefined, { from: q.from, to: q.to })) || {};
    const rows = Array.isArray(q.by === 'product' ? d.by_product : d.by_distributor) ? (q.by === 'product' ? d.by_product : d.by_distributor) : [];
    const items = (rows as unknown[]).filter(isDict).map((x: Dict) => ({
      id: int(x.id),
      name: str(x.name) || (q.by === 'product' ? `商品 #${int(x.id)}` : `伙伴 #${int(x.id)}`),
      orders: int(x.lines ?? x.orders),
      gmv_cents: int(x.paid_cents),
      commission_cents: int(x.est_commission_cents),
    }));
    return { items, total: items.length };
  },
};

/**
 * 买家落地（商品详情页 ?dist= 时调用；登录态 → market 直接记归因）。
 * 未登录买家走网关免登录口 /api/v1/market-public/distribution/land（或分销链接经网关 302 落地），
 * 令牌放在 HttpOnly cookie jdy2_dist 里，网关在 touch / 下单时自动带给 market。失败静默。
 */
export async function landDistribution(dist: unknown, productId: number | null | undefined): Promise<boolean> {
  const code = typeof dist === 'string' ? dist.trim().toLowerCase() : '';
  if (!/^[a-z0-9]{16}$/.test(code) || !productId || productId <= 0) return false;
  const key = `jdy2_dist_landed:${code}:${productId}`;
  try {
    if (typeof sessionStorage !== 'undefined' && sessionStorage.getItem(key)) return false;
    const d = await http<Dict>('get', DISTRIBUTION_PATHS.land, undefined, { dist: code, product_id: productId });
    if (typeof sessionStorage !== 'undefined') sessionStorage.setItem(key, '1');
    return Boolean(d?.attributed);
  } catch {
    return false;
  }
}

// ---------------------------------------------------------------------------------------------- 切换

let mockApi: Promise<DistributionApi> | null = null;

function loadMock(): Promise<DistributionApi> {
  if (import.meta.env.DEV) {
    if (!mockApi) mockApi = import('@/views/partner-center/distribution/components/mock-distribution').then((m) => m.createMockDistributionApi());
    return mockApi;
  }
  return Promise.resolve(liveApi);
}

function isNotDeployed(e: unknown): boolean {
  const status = (e as { response?: { status?: number } })?.response?.status;
  return status === 404 || status === 501;
}

function mode(): 'live' | 'mock' | 'auto' {
  if (!import.meta.env.DEV) return DISTRIBUTION_API_MODE;
  try {
    const v = typeof localStorage !== 'undefined' ? localStorage.getItem('jdy2_distribution_api') : null;
    if (v === 'live' || v === 'mock' || v === 'auto') return v;
  } catch {
    /* ignore */
  }
  return DISTRIBUTION_API_MODE;
}

const WRITE_KEYS: (keyof DistributionApi)[] = ['createLink', 'setSellerRate'];

/** auto：每个方法先调真接口，404 / 501（Q4 未部署）才退回演示数据，结果带 demo=true */
function autoApi(): DistributionApi {
  const wrap =
    <K extends keyof DistributionApi>(k: K) =>
    async (...args: Parameters<DistributionApi[K]>): Promise<Awaited<ReturnType<DistributionApi[K]>>> => {
      try {
        return await (liveApi[k] as (...a: unknown[]) => Promise<Awaited<ReturnType<DistributionApi[K]>>>)(...args);
      } catch (e) {
        if (!isNotDeployed(e)) throw e;
        // 写操作不假装成功
        if (WRITE_KEYS.includes(k)) throw new DistributionError('DIST_NOT_READY', '分销功能还在上线中，暂时不能操作', 404);
        const m = await loadMock();
        const r = await (m[k] as (...a: unknown[]) => Promise<Awaited<ReturnType<DistributionApi[K]>>>)(...args);
        return isDict(r) ? ({ ...r, demo: true } as Awaited<ReturnType<DistributionApi[K]>>) : r;
      }
    };
  const keys = Object.keys(liveApi) as (keyof DistributionApi)[];
  return Object.fromEntries(keys.map((k) => [k, wrap(k)])) as unknown as DistributionApi;
}

let auto: DistributionApi | null = null;

export async function distributionApi(): Promise<DistributionApi> {
  const m = mode();
  if (m === 'live') return liveApi;
  if (m === 'mock') return loadMock();
  if (!auto) auto = autoApi();
  return auto;
}
