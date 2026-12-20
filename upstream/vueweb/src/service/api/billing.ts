import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';
import type { AiQuotaSummary } from './ai-quota';
import { type PlanCenterOverview, type PlanCenterPlan, type PlanQuotaKey, fetchPlanCenterOverview } from './plan-center';

/**
 * 企业端「费用中心」接口：网关 /api/v1/billing/* 原样转给 billing-service（契约 §5.3）。
 *
 * 为什么用裸 axios 而不是 service/request 的 request：billing 统一返回 {code: 'OK', message, data}，
 * 而 request 实例按 VITE_SERVICE_SUCCESS_CODE（0000）判成功，会把每个 billing 回包都当失败。
 * 这里自己拆信封：code 不是 OK 就抛 BillingApiError（带 code / data），HTTP 4xx/5xx 保持 axios 原错误，
 * 页面用 components/billing/billing-format.ts 的 billingErrorText 统一出文案。
 *
 * /api/v1/billing/* 的错误不弹全局「额度不足」对话框（见 components/billing/billing-guard.ts），由费用中心页面就地处理。
 */

const BASE = '/api/v1/billing';

export class BillingApiError extends Error {
  code: string;

  data: unknown;

  status?: number;

  constructor(code: string, message: string, data?: unknown, status?: number) {
    super(message || code);
    this.name = 'BillingApiError';
    this.code = code;
    this.data = data;
    this.status = status;
  }
}

function headers(): Record<string, string> {
  const h: Record<string, string> = { Accept: 'application/json', 'Content-Type': 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) h.Authorization = Authorization;
  return h;
}

function unwrap<T>(body: unknown, status?: number): T {
  if (body && typeof body === 'object' && 'code' in body) {
    const env = body as Api.Billing.Envelope<T>;
    if (env.code !== 'OK' && env.code !== 'ok' && env.code !== '0000') {
      throw new BillingApiError(String(env.code), env.message || '', env.data, status);
    }
    return env.data;
  }
  // 兜底：网关 / 服务直接返回数据本体
  return body as T;
}

async function get<T>(path: string, params?: Record<string, unknown>): Promise<T> {
  const res = await axios.get(`${getServiceBaseURL()}${BASE}${path}`, { headers: headers(), params });
  return unwrap<T>(res.data, res.status);
}

async function send<T>(method: 'post' | 'put', path: string, body?: unknown): Promise<T> {
  const res = await axios.request({
    method,
    url: `${getServiceBaseURL()}${BASE}${path}`,
    headers: headers(),
    data: body ?? {},
  });
  return unwrap<T>(res.data, res.status);
}

/** 列表接口容错：{items,total} / {list,total} / {data,total} / 直接数组 */
function normalizePage<T>(raw: unknown): Api.Billing.Page<T> {
  if (Array.isArray(raw)) return { items: raw as T[], total: raw.length };
  const r = (raw ?? {}) as Record<string, unknown>;
  const items = (r.items ?? r.list ?? r.data ?? r.records ?? []) as T[];
  const total = Number(r.total ?? (Array.isArray(items) ? items.length : 0));
  return {
    items: Array.isArray(items) ? items : [],
    total: Number.isFinite(total) ? total : 0,
    page: typeof r.page === 'number' ? r.page : undefined,
    page_size: typeof r.page_size === 'number' ? r.page_size : undefined,
  };
}

// ---------------- 概览（带 20 秒缓存：首页卡片、AI 角标、费用中心共用一份） ----------------

let overviewCache: { at: number; data: Api.Billing.Overview } | null = null;
let overviewInflight: Promise<Api.Billing.Overview> | null = null;
/** billing 不可用（还没部署 / 503）时 5 分钟内不再试，首页和角标直接走老接口，避免每次轮询都多打一次 */
let overviewDownUntil = 0;
const OVERVIEW_TTL = 20_000;
const OVERVIEW_DOWN_BACKOFF = 5 * 60_000;

export function invalidateBillingOverview() {
  overviewCache = null;
}

export async function fetchBillingOverview(options?: { force?: boolean }): Promise<Api.Billing.Overview> {
  if (!options?.force && overviewCache && Date.now() - overviewCache.at < OVERVIEW_TTL) return overviewCache.data;
  if (overviewInflight) return overviewInflight;
  overviewInflight = get<Api.Billing.Overview>('/overview')
    .then((data) => {
      overviewCache = { at: Date.now(), data };
      overviewDownUntil = 0;
      return data;
    })
    .catch((e) => {
      const status = axios.isAxiosError(e) ? e.response?.status : undefined;
      if (status === undefined || status === 404 || status >= 500) overviewDownUntil = Date.now() + OVERVIEW_DOWN_BACKOFF;
      throw e;
    })
    .finally(() => {
      overviewInflight = null;
    });
  return overviewInflight;
}

/** 首页 / 角标用：billing 最近不可用时直接返回 null，让调用方走老接口 */
async function tryOverview(): Promise<Api.Billing.Overview | null> {
  if (Date.now() < overviewDownUntil) return null;
  try {
    return await fetchBillingOverview();
  } catch {
    return null;
  }
}

export function fetchBillingUsage(query: Api.Billing.UsageQuery) {
  return get<Api.Billing.UsageResult>('/usage', { ...query });
}

export function fetchBillingCatalog() {
  return get<Api.Billing.Catalog>('/catalog');
}

/** 现在能用的付款方式。收银台、充值框每次打开都重新取：平台刚开通或停用时立即反映 */
export async function fetchBillingChannels(): Promise<Api.Billing.ChannelInfo[]> {
  return (await fetchBillingCatalog())?.channels ?? [];
}

/** 查一张充值单（在线付款时页面轮询用；后端会顺带去支付平台核对一次） */
export function fetchBillingRecharge(rechargeNo: string) {
  return get<Api.Billing.Recharge>(`/recharges/${encodeURIComponent(rechargeNo)}`);
}

export function createBillingQuote(body: Api.Billing.QuoteRequest) {
  return send<Api.Billing.Quote>('post', '/quote', body);
}

export function createBillingOrder(quoteId: string) {
  return send<Api.Billing.Order>('post', '/orders', { quote_id: quoteId });
}

export async function payBillingOrder(orderNo: string, useGift: boolean) {
  const order = await send<Api.Billing.Order>('post', `/orders/${encodeURIComponent(orderNo)}/pay`, { use_gift: useGift });
  invalidateBillingOverview();
  return order;
}

/**
 * 带付款来源的支付（合作伙伴体系新增）：source = 'TYPED:PREPAID' 时用预存款付；不传就是企业余额，和 payBillingOrder 一样。
 * 违约账单补缴只能用企业现金，后端会忽略 use_gift。
 */
export async function payBillingOrderWith(orderNo: string, options: Api.Billing.PayOptions) {
  const body: Record<string, unknown> = { use_gift: Boolean(options.use_gift) };
  if (options.source && options.source !== 'MAIN') body.source = options.source;
  const order = await send<Api.Billing.Order>('post', `/orders/${encodeURIComponent(orderNo)}/pay`, body);
  invalidateBillingOverview();
  return order;
}

/** 类型化钱包余额（预存款、保证金等） */
export async function fetchTypedWallets() {
  const r = await get<{ items?: Api.Billing.TypedWallet[] }>('/typed-wallets');
  return r?.items ?? [];
}

export async function fetchTypedWalletTransactions(code: string, params: { page?: number; page_size?: number }) {
  return normalizePage<Api.Billing.TypedWalletTxn>(await get<unknown>(`/typed-wallets/${encodeURIComponent(code)}/transactions`, params));
}

/** 本企业的套餐券 */
export async function fetchBillingCoupons() {
  const r = await get<{ items?: Api.Billing.EditionCoupon[] }>('/coupons');
  return r?.items ?? [];
}

export async function fetchBillingOrders(params: { page?: number; page_size?: number; status?: string; type?: string; category?: string }) {
  return normalizePage<Api.Billing.Order>(await get<unknown>('/orders', params));
}

export function fetchBillingOrder(orderNo: string) {
  return get<Api.Billing.Order>(`/orders/${encodeURIComponent(orderNo)}`);
}

export function cancelBillingOrder(orderNo: string) {
  return send<Api.Billing.Order>('post', `/orders/${encodeURIComponent(orderNo)}/cancel`);
}

/**
 * 应用市场订单选对公转账（product/15 MH1）：生成一张金额 = 订单应付的对公转账充值单并关联到订单，订单保留到转账审核期满。
 * 企业照常在「钱包」里上传回单，平台审核入账后自动付掉这张订单。重复调用返回同一张充值单。
 */
export function startMarketOrderTransfer(orderNo: string) {
  return send<Api.Billing.Recharge>('post', `/orders/${encodeURIComponent(orderNo)}/transfer`);
}

export function fetchBillingWallet() {
  return get<Api.Billing.WalletBalance>('/wallet');
}

export async function fetchBillingTransactions(params: { page?: number; page_size?: number; account?: string }) {
  return normalizePage<Api.Billing.Transaction>(await get<unknown>('/wallet/transactions', params));
}

export function createBillingRecharge(amountCents: number, channel: Api.Billing.PayChannel) {
  return send<Api.Billing.Recharge>('post', '/recharges', { amount_cents: amountCents, channel });
}

export function submitBillingRechargeReceipt(rechargeNo: string, file: { file_id: number; url?: string | null; name?: string }) {
  return send<Api.Billing.Recharge>('post', `/recharges/${encodeURIComponent(rechargeNo)}/receipt`, file);
}

export async function fetchBillingRecharges(params: { page?: number; page_size?: number }) {
  return normalizePage<Api.Billing.Recharge>(await get<unknown>('/recharges', params));
}

export function fetchBillingSettings() {
  return get<Api.Billing.Settings>('/settings');
}

export async function saveBillingSettings(body: Partial<Api.Billing.Settings>) {
  const saved = await send<Api.Billing.Settings>('put', '/settings', body);
  invalidateBillingOverview();
  return saved;
}

export async function applyBillingTrial() {
  const res = await send<unknown>('post', '/trial', { edition: 'PRO' });
  invalidateBillingOverview();
  return res;
}

// ---------------- 首页卡片 / AI 角标的适配（由 overlay/patches.d/75-billing-enterprise.mjs 接进去） ----------------

/** 老接口把「不限」存成 2000000000 这类哨兵值，首页卡片按 >= 1e9 判不限；这里把 -1 翻成同一口径 */
const LEGACY_UNLIMITED = 2_000_000_000;

function legacyLimit(v: number | undefined | null): number {
  if (v === undefined || v === null) return 0;
  return v < 0 ? LEGACY_UNLIMITED : v;
}

function nextMonthStart(): Date {
  const now = new Date();
  return new Date(now.getFullYear(), now.getMonth() + 1, 1);
}

/** 平台企业：契约 D4 不计费 */
export function isPlatformOverview(o: Api.Billing.Overview): boolean {
  return Boolean(o.is_platform) || o.exempt_reason === 'platform';
}

/**
 * billing 概览 → 旧的 AiQuotaSummary（AI 额度角标、首页卡片沿用原组件，只换数据来源）。
 * 额度 = 本月套餐额度 + 资源包剩余 + 赠送剩余；billing 不可用时返回 null，调用方回落老接口。
 */
/** FXQ：/billing/points/overview 里角标要用的几项（完整类型见 points.ts 的 PointsApi.Overview） */
interface PointsOverviewLite {
  mode: boolean;
  exempt: boolean;
  unlimited: boolean;
  available: number;
  held: number;
  monthly?: { limit: number; used: number; remaining: number; resets_at: string };
  pack_remaining: number;
  month_used: number;
  low: boolean;
  empty: boolean;
}

/** 点数钱包 → AiQuotaSummary；不是点数模式返回 null */
/** 非负数；缺省 / 非数字按 0 */
function nonNeg(v: unknown): number {
  const n = Number(v);
  return Number.isFinite(n) && n > 0 ? n : 0;
}

/**
 * billing 给的 ISO 时间（带 +08:00）→ { date: YYYY-MM-DD, label: n 月 j 日 }；解析不了给空串。
 * 直接取字符串里的日期，不经 Date 换算：浏览器不在东八区时 2027-01-01T00:00+08:00 会变成 12 月 31 日。
 */
function resetDay(iso: string | undefined): { date: string; label: string } {
  const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso ?? '');
  if (!m) return { date: '', label: '' };
  return { date: `${m[1]}-${m[2]}-${m[3]}`, label: `${Number(m[2])} 月 ${Number(m[3])} 日` };
}

async function fetchPointsAiQuota(): Promise<AiQuotaSummary | null> {
  const p = await get<PointsOverviewLite>('/points/overview');
  if (!p?.mode) return null;
  const unlimited = Boolean(p.unlimited || p.exempt);
  const available = nonNeg(p.available);
  const used = nonNeg(p.month_used);
  const total = available + used;
  const reset = resetDay(p.monthly?.resets_at);
  const now = new Date();
  return {
    company_id: 0,
    period: `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}`,
    limit: unlimited ? 0 : total,
    used,
    remaining: unlimited ? -1 : available,
    percent: unlimited || total <= 0 ? 0 : Math.min(100, Math.round((used / total) * 100)),
    unlimited,
    in_plan: true,
    enforced: !unlimited,
    warn: !unlimited && Boolean(p.low),
    exhausted: !unlimited && (Boolean(p.empty) || available <= 0),
    resets_at: reset.date,
    resets_at_label: reset.label,
    tokens_per_point: 1000,
    plan_id: null,
    plan_available: true,
    points_mode: true,
    available,
    plan_left: nonNeg(p.monthly?.remaining),
    pack_left: nonNeg(p.pack_remaining),
    held: nonNeg(p.held),
  };
}

/** 点数模式下的角标数据；不是点数模式、问不到、或 billing 刚被判定不可用都返回 null */
async function tryPointsAiQuota(): Promise<AiQuotaSummary | null> {
  if (Date.now() < overviewDownUntil) return null;
  try {
    return await fetchPointsAiQuota();
  } catch {
    return null;
  }
}

export async function fetchBillingAiQuota(): Promise<AiQuotaSummary | null> {
  // FXQ：统一点数模式下老的「算力点」只记不限（billing 把它当成本账），拿它显示会出「额度不限」、
  // 实际开工却按点数冻结被拦。点数模式一律读点数钱包（和费用中心「点数」页、开工冻结同一个数）；
  // 不是点数模式 / 问不到再走下面的老口径
  const fromPoints = await tryPointsAiQuota();
  if (fromPoints) return fromPoints;
  const o = await tryOverview();
  const m = o?.meters?.ai_points;
  if (!o || !m) return null;
  const used = Number(m.used ?? 0);
  const unlimited = m.limit < 0 || o.edition === 'INTERNAL';
  const limit = unlimited ? -1 : m.limit + Number(m.pack_remaining ?? 0) + Number(m.grant_remaining ?? 0);
  const percent = unlimited || limit <= 0 ? (used > 0 && !unlimited ? 100 : 0) : Math.min(100, Math.round((used / limit) * 100));
  const reset = nextMonthStart();
  const pad = (n: number) => String(n).padStart(2, '0');
  return {
    company_id: Number(o.company_id ?? 0),
    period: `${new Date().getFullYear()}-${pad(new Date().getMonth() + 1)}`,
    limit: unlimited ? 0 : limit,
    used,
    remaining: unlimited ? -1 : Math.max(0, limit - used),
    percent,
    unlimited,
    in_plan: unlimited || limit > 0,
    enforced: !unlimited && !o.exempt && o.enforce !== false,
    warn: !unlimited && percent >= 80,
    exhausted: !unlimited && limit > 0 && used >= limit,
    resets_at: `${reset.getFullYear()}-${pad(reset.getMonth() + 1)}-01 00:00:00`,
    resets_at_label: `${reset.getMonth() + 1} 月 1 日`,
    tokens_per_point: 1000,
    plan_id: null,
    plan_available: true,
  };
}

const LEGACY_STATUS: Record<string, string> = {
  ACTIVE: 'active',
  TRIAL: 'active',
  GRACE: 'grace',
  EXPIRED: 'expired',
  FROZEN: 'frozen',
};

const EDITION_NAMES: Record<string, string> = {
  FREE: '免费版',
  BASIC: '基础版',
  PRO: '专业版',
  FLAGSHIP: '旗舰版',
  INTERNAL: '内部无限版',
};

/**
 * 首页「套餐与用量」卡片：先读 billing 概览，拼成卡片原来认的 PlanCenterOverview 形状；
 * billing 不可用时回落老接口 /api/v1/plan-center/overview（卡片照常显示，只是数据是旧口径）。
 */
export async function fetchHomePlanOverview(): Promise<PlanCenterOverview> {
  const o = await tryOverview();
  if (!o) return fetchPlanCenterOverview();
  const meter = (key: string) => o.meters?.[key];
  const quotas = {
    max_employees: legacyLimit(meter('max_employees')?.limit),
    max_admins: legacyLimit(meter('max_admins')?.limit),
    max_super_admins: legacyLimit(meter('max_super_admins')?.limit),
    max_cube_systems: legacyLimit(meter('max_cube_systems')?.limit),
    max_records: legacyLimit(meter('max_records')?.limit),
    attachment_storage_mb: legacyLimit(meter('storage_mb')?.limit),
    single_file_mb: legacyLimit(meter('single_file_mb')?.limit),
    data_factory_cards: legacyLimit(meter('data_factory_cards')?.limit),
    max_install_products: 0,
    ai_traffic_quota: legacyLimit(meter('ai_points')?.limit),
  } as Record<PlanQuotaKey, number>;
  const editionName = o.edition_name || EDITION_NAMES[String(o.edition)] || String(o.edition);
  const expires = o.expires_at ?? null;
  const remaining = expires ? Math.max(0, Math.ceil((Date.parse(expires.replace(' ', 'T')) - Date.now()) / 86_400_000)) : null;
  const plan = {
    id: 0,
    code: String(o.edition),
    name: editionName,
    description: null,
    charge_mode: o.edition === 'FREE' ? 'free' : 'paid',
    price_type: '',
    price: 0,
    discount_price: 0,
    default_days: 0,
    billing_cycle: null,
    sort_order: 0,
    quotas,
    features: {},
    is_current: true,
  } as unknown as PlanCenterPlan;
  return {
    is_platform: isPlatformOverview(o),
    subscription: {
      company_id: Number(o.company_id ?? 0),
      plan_id: null,
      plan_code: String(o.edition),
      plan_name: editionName,
      status: LEGACY_STATUS[String(o.status).toUpperCase()] ?? String(o.status).toLowerCase(),
      expires_at: expires,
      grace_ends_at: o.grace_ends_at ?? null,
      remaining_days: Number.isFinite(remaining) ? remaining : null,
      readonly: false,
      is_platform: isPlatformOverview(o),
    },
    current_plan: plan,
    catalog: [],
    usage: {
      max_employees: meter('max_employees')?.used ?? null,
      max_cube_systems: meter('max_cube_systems')?.used ?? null,
    },
    contact: null,
    bridge: null,
  };
}
