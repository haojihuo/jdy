import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/**
 * 应用市场 · 企业端接口（MF1）。契约 product/15-应用市场研发契约.md §3。
 *
 *   /api/v1/market/{products, checkout, orders, purchase-requests, cart, my, licenses, installations, tasks, after-sales, coupons, work-consents}/**  MA（已交付）
 *   /api/v1/market/{home, categories, search, topics, recommend, reviews, qa, notify-me}/**                                                       MB（第 2 波）
 *   /api/v1/market/{services, quotes, trials}/**                                                                                                  MS2（第 2 波）
 *
 * 为什么用裸 axios：market-service 统一返回 {code, message, data}，code = 'OK' 才成功；service/request 的 request 实例按 '0000' 判成功，
 * 不能用。这里自己拆信封，code 不是 OK 就抛 MarketApiError（带 code / data / status）；HTTP 4xx/5xx 保持 axios 原错误，
 * components/market/use-market-error.ts 两种都认。全局 axios 拦截器（billing-guard）对额度类码照样弹「额度不足」对话框。
 *
 * 价格只信服务端：本文件任何写接口都不带金额字段。
 * MKI（2026-12-07）已按 MA / MB / MS2 / MI 实际路由与返回逐条对齐：后端字段名与页面类型不同处一律在本文件 normalize，页面只认 typings/market.d.ts。
 *   - MB / MS2 的企业端接口按商品 id（product_id）查，页面手里是商品 code：用 productIdOf(code) 换（详情接口取过的直接走缓存）；
 *   - MS2 工单 / 询价 / 试装按单号（wo_no / request_no / trial_no）寻址，normalize 成 ticket_no / quote_no。
 */

const BASE = '/api/v1/market';

export class MarketApiError extends Error {
  code: string;

  data: unknown;

  status?: number;

  constructor(code: string, message: string, data?: unknown, status?: number) {
    super(message || code);
    this.name = 'MarketApiError';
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
    const env = body as Api.Market.Envelope<T>;
    if (env.code !== 'OK' && env.code !== 'ok' && env.code !== '0000') {
      throw new MarketApiError(String(env.code), env.message || '', env.data, status);
    }
    return env.data;
  }
  return body as T;
}

function url(path: string) {
  return `${getServiceBaseURL()}${BASE}${path}`;
}

/** 去掉 undefined / null / '' 的查询参数 */
function clean(params?: object): Record<string, unknown> | undefined {
  if (!params) return undefined;
  const out: Record<string, unknown> = {};
  Object.entries(params).forEach(([k, v]) => {
    if (v !== undefined && v !== null && v !== '') out[k] = v;
  });
  return out;
}

async function get<T>(path: string, params?: object): Promise<T> {
  const res = await axios.get(url(path), { headers: headers(), params: clean(params) });
  return unwrap<T>(res.data, res.status);
}

async function send<T>(method: 'post' | 'put' | 'delete', path: string, body?: unknown): Promise<T> {
  const res =
    method === 'delete'
      ? await axios.delete(url(path), { headers: headers(), data: body })
      : await axios[method](url(path), body ?? {}, { headers: headers() });
  return unwrap<T>(res.data, res.status);
}

function arr<T>(v: unknown): T[] {
  return Array.isArray(v) ? (v as T[]) : [];
}

/** 列表接口可能回 {items,total}、{data,total}、Laravel 分页或直接数组 */
export function toPaged<T>(data: unknown): Api.Market.Paged<T> {
  if (Array.isArray(data)) return { items: data as T[], total: data.length };
  const rec = (data && typeof data === 'object' ? data : {}) as Record<string, any>;
  const items = arr<T>(rec.items ?? rec.data ?? rec.list);
  return { ...rec, items, total: Number(rec.total ?? rec.meta?.total ?? items.length), page: rec.page, per_page: rec.per_page };
}

const enc = encodeURIComponent;

// =====================================================================================
// 商品、预检、字段匹配、作品同意（MA Catalog）
// =====================================================================================

/** 商品 code → id（MB / MS2 接口要 product_id）；详情接口拿到过的直接用 */
const productIds = new Map<string, number>();

export async function productIdOf(code: string): Promise<number> {
  const hit = productIds.get(code);
  if (hit) return hit;
  const d = await get<Api.Market.AnyRec>(`/products/${enc(code)}`);
  const id = Number(d?.id ?? 0);
  if (id > 0) productIds.set(code, id);
  return id;
}

export async function fetchMarketProduct(code: string): Promise<Api.Market.ProductDetail> {
  const d = await get<Api.Market.ProductDetail>(`/products/${enc(code)}`);
  if (d?.id) productIds.set(code, Number(d.id));
  return { ...d, skus: arr(d.skus), versions: arr(d.versions), categories: arr(d.categories), tags: arr(d.tags) };
}

export async function precheckMarketProduct(code: string, body: { sku_id: number; qty?: number; target?: Api.Market.InstallTarget | null }) {
  const d = await send<Api.Market.Precheck>('post', `/products/${enc(code)}/precheck`, { ...body, target: body.target ?? undefined });
  return { ok: Boolean(d?.ok), items: arr<Api.Market.PrecheckItem>(d?.items), usage: d?.usage ?? null };
}

/**
 * 安装向导数据：MA field-match 透传 MI precheck（mode=field_match），回包 {ok, items, wizard}。
 * wizard 含可选安装形态、角色、待绑定部门（dept:*）、本企业部门列表、字段映射（仅挂表单时）。target 必填（kind 先给默认形态即可）。
 */
export async function fetchInstallWizard(
  code: string,
  body: { sku_id?: number; target: Api.Market.InstallTarget; field_map?: Api.Market.FieldMapInput },
): Promise<Api.Market.WizardResult> {
  const d = (await send<Api.Market.AnyRec>('post', `/products/${enc(code)}/field-match`, body)) ?? {};
  const w = (d.wizard ?? {}) as Api.Market.AnyRec;
  const fm = w.field_match as Api.Market.AnyRec | null | undefined;
  return {
    ok: Boolean(d.ok ?? true),
    items: arr<Api.Market.PrecheckItem>(d.items),
    usage: (d.usage as Api.Market.Usage | null | undefined) ?? null,
    wizard: {
      ...w,
      target_kinds: arr<Api.Market.TargetKind>(w.target_kinds),
      roles: arr(w.roles),
      departments: arr(w.departments),
      company_departments: arr(w.company_departments),
      field_match: fm
        ? ({
            ...fm,
            requires: arr(fm.requires),
            target_fields: arr(fm.target_fields),
            map: (fm.map ?? {}) as Api.Market.FieldMatch['map'],
            missing_required: arr<string>(fm.missing_required),
            missing_optional: arr<string>(fm.missing_optional),
            rejected: arr(fm.rejected),
          } as Api.Market.FieldMatch)
        : null,
    },
  };
}

/** partner 客户视角回包：{id, title, partner_name, delegation_no, package_hash, reuse_consent, consent{decision, decided_at}, pending_request} */
export async function fetchWorkConsent(workId: number): Promise<Api.Market.WorkConsent> {
  const d = (await get<Api.Market.AnyRec>(`/work-consents/${workId}`)) ?? {};
  const c = (d.consent ?? null) as Api.Market.AnyRec | null;
  return {
    ...d,
    work_id: Number(d.work_id ?? d.id ?? workId),
    package_sha256: d.package_sha256 ?? d.package_hash ?? null,
    status: d.status ?? (c?.decision ? String(c.decision).toUpperCase() : d.pending_request ? 'PENDING' : null),
    decided_at: d.decided_at ?? c?.decided_at ?? null,
    objects: arr(d.objects),
  };
}

export function decideWorkConsent(workId: number, body: { decision: 'AGREE' | 'REJECT'; note?: string; package_sha256?: string | null }) {
  return send<Api.Market.AnyRec>('post', `/work-consents/${workId}`, body);
}

// =====================================================================================
// 确认订单、下单、订单（MA Trade）
// =====================================================================================

export function quoteMarketCheckout(input: Api.Market.CheckoutInput) {
  return send<Api.Market.Quote>('post', '/checkout', input);
}

export function submitMarketOrder(body: {
  submit_token: string;
  invoice?: Api.Market.AnyRec | null;
  install_now?: boolean;
  /** 付款前勾选的退款规则，服务端按版本存原文 */
  refund_terms?: { version: string; agreed: true };
}) {
  return send<Api.Market.SubmitResult>('post', '/orders', body);
}

export async function fetchMarketOrders(q: { status?: string; page?: number; per_page?: number } = {}) {
  return toPaged<Api.Market.Order>(await get<unknown>('/orders', q));
}

export function fetchMarketOrder(no: string) {
  return get<Api.Market.Order>(`/orders/${enc(no)}`);
}

export function cancelMarketOrder(no: string) {
  return send<{ order_no: string; status: string }>('post', `/orders/${enc(no)}/cancel`);
}

/** 安装失败的行重试（企业管理员）；目标和选项沿用原来那次安装 */
export function retryMarketInstall(no: string, lineNo: number) {
  return send<{ task_id: string; status: string }>('post', `/orders/${enc(no)}/lines/${lineNo}/retry-install`);
}

/** 重新拉收银台（建 / 取 billing 单，幂等键 = 市场订单号） */
export function payMarketOrder(no: string) {
  return send<Api.Market.Cashier>('post', `/orders/${enc(no)}/pay`);
}

// —— 采购申请 ——
export async function fetchPurchaseRequests(q: { scope?: 'mine' | 'todo'; status?: string; page?: number; per_page?: number } = {}) {
  // 后端：非财务一律只看自己的；财务不带 scope 看全部（= 待我处理），scope=mine 看自己发起的
  const params = { ...q, scope: q.scope === 'mine' ? 'mine' : undefined };
  return toPaged<Api.Market.PurchaseRequest>(await get<unknown>('/purchase-requests', params));
}

export function createPurchaseRequest(body: { items: Api.Market.CheckoutItem[]; purpose?: string }) {
  return send<Api.Market.PurchaseRequest>('post', '/purchase-requests', body);
}

export function actPurchaseRequest(id: number, act: 'cancel' | 'reject', body: { note?: string } = {}) {
  return send<Api.Market.PurchaseRequest>('post', `/purchase-requests/${id}/${act}`, body);
}

/** 财务一键进确认订单代付：返回确认单（含 submit_token） */
export function checkoutPurchaseRequest(id: number, body: { target?: Api.Market.InstallTarget | null; coupon_nos?: string[] } = {}) {
  return send<Api.Market.Quote>('post', `/purchase-requests/${id}/checkout`, body);
}

// —— 采购清单（开关 cart） ——
export function fetchMarketCart() {
  return get<Api.Market.Cart>('/cart');
}

export function addMarketCartItem(body: { sku_id: number; qty?: number; bundle_options?: Api.Market.AnyRec | null }) {
  return send<Api.Market.Cart>('post', '/cart/items', body);
}

export function updateMarketCartItem(id: number, body: { qty?: number; selected?: boolean }) {
  return send<Api.Market.Cart>('put', `/cart/items/${id}`, body);
}

export function removeMarketCartItem(id: number) {
  return send<Api.Market.Cart>('delete', `/cart/items/${id}`);
}

export function checkoutMarketCart(body: { target?: Api.Market.InstallTarget | null; coupon_nos?: string[] } = {}) {
  return send<Api.Market.Quote>('post', '/cart/checkout', body);
}

// =====================================================================================
// 我的应用、安装与运维、续费（MA License）
// =====================================================================================

export async function fetchMyLicenses(q: { state?: string; page?: number; per_page?: number } = {}) {
  return toPaged<Api.Market.License>(await get<unknown>('/my/licenses', q));
}

export async function fetchMyInstallations(q: { page?: number; per_page?: number } = {}) {
  const p = toPaged<Api.Market.Installation>(await get<unknown>('/my/installations', q));
  p.items = p.items.map((i) => ({
    ...i,
    system_ids: arr<number>(i.system_ids),
    tool_ids: arr<number>(i.tool_ids),
    // MA 合并 MI brief：bindings 为空时 PHP 回 []（数组），统一成 null
    bindings: i.bindings && !Array.isArray(i.bindings) ? i.bindings : null,
    todo: arr(i.todo),
  }));
  return p;
}

export async function fetchMarketLicense(id: number): Promise<Api.Market.LicenseDetail> {
  const d = await get<Api.Market.LicenseDetail>(`/licenses/${id}`);
  return {
    ...d,
    children: arr(d.children),
    seats_assigned: arr(d.seats_assigned),
    installations: arr(d.installations),
    events: arr(d.events),
  };
}

export function installMarketLicense(id: number, body: Api.Market.InstallBody) {
  return send<{ task_id: string; task_type: string }>('post', `/licenses/${id}/install`, body);
}

export function assignLicenseSeats(id: number, userIds: number[]) {
  return send<Api.Market.AnyRec>('put', `/licenses/${id}/seats`, { user_ids: userIds });
}

/** 续费确认单（财务）；拿到 submit_token 后走 submitMarketOrder */
export function renewMarketLicense(id: number, body: { sku_id?: number | null; qty?: number } = {}) {
  return send<Api.Market.Quote>('post', `/licenses/${id}/renew`, body);
}

/** 自动续费：状态、每期最多扣多少、扣款时间、最近记录 */
export function fetchAutoRenew(id: number) {
  return get<Api.Market.AutoRenew>(`/licenses/${id}/auto-renew`);
}

/** 开启要财务权限 + 明确同意 + 页面上看到的每期上限（和服务端不一致回 PRICE_CHANGED）；关闭随时可以 */
export function setAutoRenew(id: number, body: { on: boolean; agree?: boolean; max_cents?: number }) {
  return send<Api.Market.AutoRenew>('post', `/licenses/${id}/auto-renew`, body);
}

/** 升档 / 加席位（开关 subscription） */
export function changeMarketLicense(id: number, body: { sku_id?: number | null; seats?: number | null }) {
  return send<Api.Market.Quote>('post', `/licenses/${id}/change`, body);
}

/** 买断的「更新服务」续期 */
export function buyLicenseUpdateService(id: number, skuId: number) {
  return send<Api.Market.Quote>('post', `/licenses/${id}/update-service`, { sku_id: skuId });
}

/** 免费试用（MA，开关 subscription；与 MS2 的「试装演示」不是一回事） */
export function startMarketTrial(code: string, skuId?: number | null) {
  return send<Api.Market.License>('post', `/products/${enc(code)}/trial`, { sku_id: skuId ?? undefined });
}

export function confirmMarketInstallation(iid: string) {
  return send<{ confirmed: boolean }>('post', `/installations/${enc(iid)}/confirm`);
}

type InstallOp = 'upgrade-preview' | 'upgrade' | 'rollback' | 'repair' | 'uninstall' | 'bindings';

export function operateMarketInstallation(iid: string, op: InstallOp, body: Api.Market.AnyRec = {}) {
  return send<Api.Market.AnyRec & { task_id: string; task_type: string }>(
    op === 'bindings' ? 'put' : 'post',
    `/installations/${enc(iid)}/${op}`,
    body,
  );
}

export async function fetchMarketTask(taskId: string, afterSeq = 0): Promise<Api.Market.Task> {
  const d = await get<Api.Market.Task>(`/tasks/${enc(taskId)}`, { after_seq: afterSeq });
  const t = (d ?? {}) as Api.Market.Task;
  // MI MarketTasks::detail 回 logs[{seq,level,step,msg,at}] + next_seq；状态大写（PENDING / RUNNING / SUCCEEDED / FAILED / COMPENSATED…）
  return {
    ...t,
    task_id: String(t.task_id ?? t.id ?? taskId),
    status: String(t.status ?? 'running').toLowerCase(),
    events: arr<Api.Market.TaskEvent>(t.events ?? t.logs),
    last_seq: Number(t.last_seq ?? t.next_seq ?? 0),
    children: arr<Api.Market.Task>(t.children).map((c) => ({ ...c, status: String(c.status ?? '').toLowerCase() })),
  };
}

/** 升级预览结果：installer 可能同步回清单，也可能回 task_id 让前端轮询，两种都在这里兜成 UpgradePreview */
export function toUpgradePreview(raw: Api.Market.AnyRec | null | undefined): Api.Market.UpgradePreview | null {
  if (!raw) return null;
  const src = (raw.preview && typeof raw.preview === 'object' ? raw.preview : (raw.result ?? raw)) as Api.Market.AnyRec;
  let items = arr<Api.Market.MergeItem>(src.items);
  // MI UpgradeHandler 预览回 buckets{auto, kept, decide}
  if (!items.length && src.buckets && typeof src.buckets === 'object') {
    items = (['auto', 'kept', 'decide'] as const).flatMap((b) => arr<Api.Market.MergeItem>(src.buckets[b]).map((i) => ({ ...i, bucket: b })));
  }
  if (!items.length && !src.stats && !src.diff && !src.buckets) return null;
  return { ...src, items } as Api.Market.UpgradePreview;
}

/** 卸载「导出数据后删除」的导出包（MA 代理 MI exports/{task_id}，只有超管；过期 410 EXPORT_EXPIRED） */
export async function downloadMarketTaskExport(taskId: string, fileName?: string | null): Promise<void> {
  let res;
  try {
    res = await axios.get(url(`/tasks/${enc(taskId)}/export`), { headers: headers(), responseType: 'blob' });
  } catch (e: any) {
    // blob 响应里的错误信封要自己读出来，useMarketError 才认得 code
    const blob = e?.response?.data;
    if (blob instanceof Blob) {
      let body: Api.Market.AnyRec = {};
      try {
        body = JSON.parse((await blob.text()) || '{}');
      } catch {
        body = {};
      }
      throw new MarketApiError(String(body.code ?? 'DOWNLOAD_FAILED'), body.message ?? '下载失败', body.data, e.response.status);
    }
    throw e;
  }
  const a = document.createElement('a');
  a.href = URL.createObjectURL(res.data as Blob);
  a.download = fileName || `market-export-${taskId}.zip`;
  document.body.appendChild(a);
  a.click();
  a.remove();
  setTimeout(() => URL.revokeObjectURL(a.href), 10_000);
}

// =====================================================================================
// 售后（MA AfterSale）
// =====================================================================================

/** 服务端的 kind 是给旧页面看的写法，真正的类型在 kind_code；这里换好，页面只看 kind */
const realKind = (r: Api.Market.AfterSale): Api.Market.AfterSale => ({ ...r, kind: r.kind_code ?? r.kind });

export async function fetchAfterSales(q: { status?: string; page?: number; per_page?: number } = {}) {
  const d = toPaged<Api.Market.AfterSale>(await get<unknown>('/after-sales', q));
  return { ...d, items: d.items.map(realKind) };
}

export async function fetchAfterSale(id: number) {
  return realKind(await get<Api.Market.AfterSale>(`/after-sales/${id}`));
}

export async function createAfterSale(body: {
  order_no: string;
  kind: Api.Market.AfterSaleKind;
  line_nos?: number[];
  reason: string;
  evidence?: Api.Market.AnyRec[];
  whole_order?: boolean;
}) {
  return realKind(await send<Api.Market.AfterSale>('post', '/after-sales', body));
}

export async function actAfterSale(id: number, act: 'confirm-fixed' | 'not-fixed' | 'escalate' | 'cancel', note?: string) {
  return realKind(await send<Api.Market.AfterSale>('post', `/after-sales/${id}/${act}`, { note }));
}

// =====================================================================================
// 优惠券（MA Promo，开关 coupon）
// =====================================================================================

export async function fetchAvailableCoupons() {
  const d = await get<{ items: Api.Market.CouponCampaign[] }>('/coupons/available');
  return arr<Api.Market.CouponCampaign>(d?.items);
}

export function claimCoupon(campaignId: number) {
  return send<Api.Market.AnyRec>('post', `/coupons/campaigns/${campaignId}/claim`);
}

export async function fetchMyCoupons(q: { status?: string; page?: number; per_page?: number } = {}) {
  return toPaged<Api.Market.Coupon>(await get<unknown>('/coupons/mine', q));
}

// =====================================================================================
// 发现（MB Discovery）
// =====================================================================================

/** MB Search::card → 页面 ProductCard（product_id→id、min_price_cents→price_from_cents、install_companies→install_count） */
export function toCard(c: Api.Market.AnyRec | null | undefined): Api.Market.ProductCard {
  const x = (c ?? {}) as Api.Market.AnyRec;
  const modes = arr<string>(x.pricing_modes);
  return {
    ...x,
    id: Number(x.id ?? x.product_id ?? 0),
    code: String(x.code ?? ''),
    title: String(x.title ?? ''),
    product_type: x.product_type,
    price_from_cents: x.price_from_cents ?? x.min_price_cents ?? null,
    pricing_mode: x.pricing_mode ?? (modes[0] as Api.Market.PricingMode | undefined) ?? null,
    install_count: x.install_count ?? x.install_companies ?? undefined,
    hits: arr(x.hits),
  } as Api.Market.ProductCard;
}

const cards = (v: unknown) => arr<Api.Market.AnyRec>(v).map(toCard);

function toCategory(c: Api.Market.AnyRec): Api.Market.Category {
  return { ...c, id: Number(c.id), name: String(c.name ?? ''), product_count: c.product_count ?? c.count, children: arr<Api.Market.AnyRec>(c.children).map(toCategory) } as Api.Market.Category;
}

/**
 * MB Storefront::home：{hot_terms, banners(坑位), recommend_slots, for_you, categories, topics, hot, new, free, bundles, partners, not_found}
 * + MKI 补的 features（布尔开关）与 viewer{role, finance}。
 */
export async function fetchMarketHome(): Promise<Api.Market.HomeData> {
  const d = ((await get<Api.Market.AnyRec>('/home')) ?? {}) as Api.Market.AnyRec;
  const sections = [
    { key: 'hot', title: '热门应用', items: cards(d.hot) },
    { key: 'new', title: '新上架', items: cards(d.new) },
    { key: 'free', title: '免费好用', items: cards(d.free) },
  ].filter((x) => x.items.length);
  return {
    ...d,
    // 坑位没填 link 时按挂的专题 / 商品生成站内链接（商品坑位只有 id，详情页按 code 打开，所以只认专题）
    banners: arr<Api.Market.AnyRec>(d.banners).map((b) => ({
      ...b,
      id: b.id,
      title: String(b.title ?? ''),
      subtitle: b.subtitle ?? null,
      image: b.image ?? null,
      link: b.link ?? (b.topic_id ? `/app-market/topic?id=${b.topic_id}` : null),
    })),
    recommend: cards(d.recommend ?? d.for_you),
    categories: arr<Api.Market.AnyRec>(d.categories).map(toCategory),
    topics: arr(d.topics),
    sections: d.sections ? arr<Api.Market.AnyRec>(d.sections).map((x) => ({ ...x, key: x.key, title: x.title, items: cards(x.items) })) : sections,
    bundles: cards(d.bundles),
    partners: arr<Api.Market.AnyRec>(d.partners).map((x) => ({ ...x, subject_id: Number(x.subject_id ?? x.partner_id), name: String(x.name ?? ''), products_count: x.products_count ?? x.on_sale })),
  };
}

export async function fetchMarketCategories(): Promise<Api.Market.Category[]> {
  const d = await get<unknown>('/categories');
  return arr<Api.Market.AnyRec>(Array.isArray(d) ? d : (d as Api.Market.AnyRec)?.items).map(toCategory);
}

const SORT_MAP: Record<string, string> = { composite: 'default', newest: 'new' };

/** MB 参数：category_id / partner_id / size；sort ∈ default|sales|new|price_asc|price_desc|rating；回包 {total, page, size, items, facets, fallbacks} */
export async function searchMarket(q: Api.Market.SearchQuery): Promise<Api.Market.SearchResult> {
  const { cat, partner, per_page, sort, ...rest } = q;
  const d = (await get<Api.Market.AnyRec>('/search', {
    ...rest,
    category_id: cat,
    partner_id: partner,
    size: per_page,
    sort: sort ? (SORT_MAP[sort] ?? sort) : undefined,
  })) as Api.Market.AnyRec;
  const p = toPaged<Api.Market.AnyRec>(d);
  return { ...p, items: p.items.map(toCard), miss: Number(p.total) === 0, facets: d?.facets } as Api.Market.SearchResult;
}

/** 专题：id 或 code 都行（MKI 后端已兼容纯数字 id）；items 是运营配置的原始条目，商品卡片在 products */
export async function fetchMarketTopic(id: number | string) {
  const d = (await get<Api.Market.AnyRec>(`/topics/${enc(String(id))}`)) ?? {};
  return { ...d, items: cards(d.products ?? d.items), sections: arr<NonNullable<Api.Market.Topic['sections']>[number]>(d.sections) } as Api.Market.Topic;
}

/** 页面场景 → MB 场景：also_bought / addon → co_bought；my_systems → missing（和我已装应用配套、我还没有的） */
const SCENE_MAP: Record<string, string> = { also_bought: 'co_bought', addon: 'co_bought', my_systems: 'missing' };

export async function fetchMarketRecommend(scene: string, params: { code?: string; limit?: number } = {}) {
  const s = SCENE_MAP[scene] ?? scene;
  const product_id = params.code ? await productIdOf(params.code) : undefined;
  const d = await get<unknown>('/recommend', { scene: s, product_id, limit: params.limit });
  return cards(Array.isArray(d) ? d : (d as Api.Market.AnyRec)?.items);
}

/** 页面维度键（fit / ease / service）↔ MB 维度键（match / ease / response） */
const DIM_TO_MB: Record<string, string> = { fit: 'match', ease: 'ease', service: 'response' };
const DIM_FROM_MB: Record<string, string> = { match: 'fit', ease: 'ease', response: 'service' };

function mapKeys(o: unknown, m: Record<string, string>): Record<string, number> {
  const out: Record<string, number> = {};
  Object.entries((o && typeof o === 'object' ? o : {}) as Record<string, number>).forEach(([k, v]) => {
    out[m[k] ?? k] = v;
  });
  return out;
}

function toReview(r: Api.Market.AnyRec): Api.Market.Review {
  const badges = (r.badges ?? {}) as Api.Market.AnyRec;
  return {
    ...r,
    rating: Number(r.rating ?? r.stars ?? 0),
    dims: r.dims ? mapKeys(r.dims, DIM_FROM_MB) : null,
    content: String(r.content ?? ''),
    images: arr<string>(r.images),
    used_days: r.used_days ?? badges.used_days ?? null,
    industry: r.industry ?? badges.industry ?? null,
    append: r.append ?? r.append_content ?? null,
    useful_count: Number(r.useful_count ?? r.helpful_count ?? 0),
  } as Api.Market.Review;
}

/** MB：GET /reviews?product_id&sort=helpful|newest&size；能不能写评价另查 /reviews/eligibility（失败按「不能」） */
export async function fetchMarketReviews(code: string, q: { page?: number; per_page?: number; sort?: string } = {}) {
  const product_id = await productIdOf(code);
  const [d, elig] = await Promise.all([
    get<Api.Market.AnyRec>('/reviews', { product_id, page: q.page, size: q.per_page, sort: q.sort === 'useful' ? 'helpful' : q.sort }),
    get<Api.Market.AnyRec>('/reviews/eligibility', { product_id }).catch(() => null),
  ]);
  const p = toPaged<Api.Market.AnyRec>(d);
  const sm = (d?.summary ?? null) as Api.Market.AnyRec | null;
  return {
    ...p,
    items: p.items.map(toReview),
    summary: sm ? { rating: sm.rating ?? sm.average ?? null, count: Number(sm.count ?? 0), dims: sm.dims ? mapKeys(sm.dims, DIM_FROM_MB) : undefined } : null,
    can_review: Boolean(elig?.ok),
  } as Api.Market.ReviewList;
}

export async function createMarketReview(body: { product_code: string; rating: number; dims?: Record<string, number>; content: string; images?: string[] }) {
  const product_id = await productIdOf(body.product_code);
  const r = await send<Api.Market.AnyRec>('post', '/reviews', {
    product_id,
    stars: body.rating,
    dims: body.dims ? mapKeys(body.dims, DIM_TO_MB) : undefined,
    content: body.content,
    images: body.images,
  });
  return toReview(r ?? {});
}

export async function appendMarketReview(id: number, content: string) {
  return toReview((await send<Api.Market.AnyRec>('post', `/reviews/${id}/append`, { content })) ?? {});
}

/** MB 叫 helpful */
export function markReviewUseful(id: number) {
  return send<Api.Market.AnyRec>('post', `/reviews/${id}/helpful`);
}

/** MB 问答：{content, answers[{is_owner}]}；能否回答由后端在提交时判（主人 / 已购企业），这里统一给入口 */
export async function fetchMarketQa(code: string, q: { page?: number; per_page?: number } = {}) {
  const product_id = await productIdOf(code);
  const p = toPaged<Api.Market.AnyRec>(await get<unknown>('/qa', { product_id, page: q.page, size: q.per_page }));
  return {
    ...p,
    items: p.items.map(
      (x) =>
        ({
          ...x,
          question: String(x.question ?? x.content ?? ''),
          can_answer: x.can_answer ?? true,
          answers: arr<Api.Market.AnyRec>(x.answers).map((a) => ({ ...a, by_owner: Boolean(a.by_owner ?? a.is_owner) })),
        }) as unknown as Api.Market.Question,
    ),
  };
}

export async function askMarketQuestion(code: string, question: string) {
  const product_id = await productIdOf(code);
  return send<Api.Market.Question>('post', '/qa', { product_id, content: question });
}

export function answerMarketQuestion(id: number, content: string) {
  return send<Api.Market.AnyRec>('post', `/qa/${id}/answers`, { content });
}

/**
 * 收藏商品 / 关键词到货通知（MB notify-me：kind = PRODUCT | KEYWORD）。
 * PRODUCT_FAVORITE ↔ PRODUCT（target = 商品 code，带卡片）；KEYWORD ↔ KEYWORD（target = 关键词）。
 * 「关注服务商」（PARTNER_FOLLOW）MB 未实现：列表为空，创建报 NOT_SUPPORTED。
 */
const NOTIFY_KIND: Record<string, Api.Market.NotifyKind> = { PRODUCT: 'PRODUCT_FAVORITE', KEYWORD: 'KEYWORD' };

export async function fetchNotifySubs(kind?: Api.Market.NotifyKind) {
  const d = await get<unknown>('/notify-me');
  const all = toPaged<Api.Market.AnyRec>(d).items.map(
    (x) =>
      ({
        ...x,
        kind: NOTIFY_KIND[String(x.kind)] ?? x.kind,
        target: String(x.kind === 'PRODUCT' ? (x.product_code ?? x.product_id ?? '') : (x.keyword ?? '')),
        title: x.product?.title ?? x.keyword ?? null,
        product: x.product ? toCard(x.product) : null,
        hit_count: x.status === 'NOTIFIED' ? 1 : 0,
      }) as Api.Market.NotifySub,
  );
  const items = kind ? all.filter((x) => x.kind === kind) : all;
  return { items, total: items.length } as Api.Market.Paged<Api.Market.NotifySub>;
}

export async function createNotifySub(kind: Api.Market.NotifyKind, target: string) {
  if (kind === 'PARTNER_FOLLOW') throw new MarketApiError('NOT_SUPPORTED', '关注服务商暂未开放');
  const body = kind === 'PRODUCT_FAVORITE' ? { product_id: await productIdOf(target) } : { keyword: target };
  const x = (await send<Api.Market.AnyRec>('post', '/notify-me', body)) ?? {};
  return { ...x, kind, target } as Api.Market.NotifySub;
}

export function deleteNotifySub(id: number) {
  return send<Api.Market.AnyRec>('delete', `/notify-me/${id}`);
}

// =====================================================================================
// 服务工单、询价、试装演示（MS2）
// =====================================================================================

const SCOPE_PENDING = ['REQUESTED', 'DRAFT', 'DISABLED', 'FAILED'];

/** MS2 WorkOrders::shape：wo_no、title、delegation_state、milestones[{no, name, pay_cents, deliverable}] */
function toTicket(w: Api.Market.AnyRec): Api.Market.ServiceTicket {
  return {
    ...w,
    ticket_no: String(w.ticket_no ?? w.wo_no ?? ''),
    product_title: String(w.product_title ?? w.title ?? ''),
    scope_pending: Boolean(w.needs_delegation) && SCOPE_PENDING.includes(String(w.delegation_state ?? '')) && w.status !== 'CLOSED_REFUNDED',
    scheduled_at: w.scheduled_at ?? w.scheduled_start_at ?? null,
    milestones: arr<Api.Market.AnyRec>(w.milestones).map(
      (m) =>
        ({
          ...m,
          seq: Number(m.seq ?? m.no),
          amount_cents: m.amount_cents ?? m.pay_cents ?? null,
          deliverables: m.deliverables ?? (m.deliverable && typeof m.deliverable === 'object' ? (m.deliverable.note ?? null) : (m.deliverable ?? null)),
        }) as Api.Market.Milestone,
    ),
  } as Api.Market.ServiceTicket;
}

export async function fetchServiceTickets(q: { status?: string; page?: number; per_page?: number } = {}) {
  const p = toPaged<Api.Market.AnyRec>(await get<unknown>('/services', q));
  return { ...p, items: p.items.map(toTicket) };
}

export async function fetchServiceTicket(no: string) {
  return toTicket((await get<Api.Market.AnyRec>(`/services/${enc(no)}`)) ?? {});
}

/** MS2：POST services/{wo_no}/accept|reject {milestone_no, reason}（驳回必须写原因） */
export function actServiceMilestone(no: string, milestoneNo: number, act: 'accept' | 'reject', note?: string) {
  return send<Api.Market.AnyRec>('post', `/services/${enc(no)}/${act}`, { milestone_no: milestoneNo, reason: note });
}

/** 取消（未启动，全额退）/ 启动 / 申请终止 / 答复终止 / 申请平台介入；ratio_bp = 进行中阶段给服务商保留的比例（万分比） */
export function actServiceOrder(
  no: string,
  act: 'cancel' | 'start' | 'terminate' | 'respond-terminate' | 'intervene',
  body: { reason?: string; ratio_bp?: number; decision?: 'agree' | 'disagree' | 'withdraw' } = {},
) {
  return send<Api.Market.AnyRec>('post', `/services/${enc(no)}/${act}`, body);
}

/** 软服一体待开通时「不进企业，直接开始」（MS2 skip-delegation）；确认委托本身在「服务商 → 委托」页面做 */
export function skipServiceDelegation(no: string) {
  return send<Api.Market.AnyRec>('post', `/services/${enc(no)}/skip-delegation`);
}

/** MS2 mkq_requests：request_no、requirement、product_id、quotes[{quote_no, price_cents, spec{name…}, valid_until, status}] */
function toQuoteRequest(x: Api.Market.AnyRec): Api.Market.QuoteRequest {
  return {
    ...x,
    quote_no: String(x.quote_no ?? x.request_no ?? ''),
    title: String(x.title ?? x.product_title ?? ''),
    requirement: String(x.requirement ?? ''),
    offers: arr<Api.Market.AnyRec>(x.offers ?? x.quotes).map((o) => {
      const spec = o.spec && typeof o.spec === 'object' ? (o.spec as Api.Market.AnyRec) : null;
      const specText = spec
        ? [spec.name, spec.period_months ? `${spec.period_months} 个月` : '', spec.seats ? `${spec.seats} 席` : '', o.note].filter(Boolean).join(' · ')
        : (o.spec ?? o.note ?? null);
      return { ...o, id: Number(o.id), quote_no: o.quote_no, price_cents: Number(o.price_cents ?? 0), spec: specText || null, status: String(o.status ?? '') };
    }),
  } as Api.Market.QuoteRequest;
}

export async function fetchMarketQuotes(q: { status?: string; page?: number; per_page?: number } = {}) {
  const p = toPaged<Api.Market.AnyRec>(await get<unknown>('/quotes', q));
  return { ...p, items: p.items.map(toQuoteRequest) };
}

export async function fetchMarketQuote(no: string) {
  return toQuoteRequest((await get<Api.Market.AnyRec>(`/quotes/${enc(no)}`)) ?? {});
}

/**
 * MS2 询价必须针对一个商品（product_id 必填），没有标题 / 期望日期字段：标题与期望日期并进需求正文。
 */
export async function createMarketQuote(body: { title: string; requirement: string; product_code?: string | null; budget_cents?: number | null; expect_at?: string | null; contact?: string | null }) {
  if (!body.product_code) throw new MarketApiError('VALIDATION_FAILED', '询价要针对某个商品', { errors: { product_id: ['必填'] } });
  const product_id = await productIdOf(body.product_code);
  const requirement = [body.title ? `【${body.title}】` : '', body.requirement, body.expect_at ? `期望完成：${body.expect_at}` : ''].filter(Boolean).join('\n');
  return toQuoteRequest((await send<Api.Market.AnyRec>('post', '/quotes', { product_id, requirement, budget_cents: body.budget_cents ?? undefined, contact: body.contact || undefined })) ?? {});
}

/** 接受报价（财务）：POST quotes/{request_no}/accept {quote_no} → {request, sku_id}；拿 sku_id 进确认订单 */
export async function acceptMarketQuoteOffer(requestNo: string, quoteNo: string) {
  const d = (await send<Api.Market.AnyRec>('post', `/quotes/${enc(requestNo)}/accept`, { quote_no: quoteNo })) ?? {};
  return { sku_id: Number(d.sku_id), product_code: (d.product_code ?? undefined) as string | undefined };
}

/** 不接受这份报价（询价还开着，可以等新报价） */
export function declineMarketQuoteOffer(requestNo: string, quoteNo: string) {
  return send<Api.Market.AnyRec>('post', `/quotes/${enc(requestNo)}/decline`, { quote_no: quoteNo });
}

export function closeMarketQuote(requestNo: string) {
  return send<Api.Market.AnyRec>('post', `/quotes/${enc(requestNo)}/close`);
}

/** MS2 Trial：trial_no、product_id、status（REQUESTED / INSTALLING / READY / FAILED / ENDED…）；进入沙箱入口本轮不开（entry_available=false） */
function toDemoTrial(t: Api.Market.AnyRec): Api.Market.DemoTrial {
  return { ...t, id: Number(t.id), product_code: String(t.product_code ?? ''), status: String(t.status ?? ''), enter_url: t.entry_available ? (t.enter_url ?? null) : null } as Api.Market.DemoTrial;
}

export async function fetchDemoTrials(code?: string) {
  const items = toPaged<Api.Market.AnyRec>(await get<unknown>('/trials', { per_page: 50 })).items;
  const pid = code ? await productIdOf(code) : 0;
  return items.filter((t) => !pid || Number(t.product_id) === pid).map(toDemoTrial);
}

export async function createDemoTrial(code: string) {
  const product_id = await productIdOf(code);
  return toDemoTrial((await send<Api.Market.AnyRec>('post', '/trials', { product_id })) ?? {});
}

// =====================================================================================
// 运行时：系统列表上的授权字段（MG 装饰 GET /system-apps/accessible）
// =====================================================================================

export async function fetchSystemLicenseStates(): Promise<Api.Market.SystemLicenseInfo[]> {
  const res = await axios.get(`${getServiceBaseURL()}/api/v1/system-apps/accessible`, { headers: headers() });
  return arr<Api.Market.SystemLicenseInfo>(res.data);
}
