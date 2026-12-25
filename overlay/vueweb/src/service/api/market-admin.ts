import { MarketApiError, mkGet, mkSend, toMkList, toMkPaged } from './market-partner';

/**
 * 应用市场 · 平台端接口（MF2；契约 product/15 §3、§7.7、§8）。全部 /api/v1/market/admin/**，网关要求平台管理员（PLATFORM_ONLY）。
 *
 *   MA（已交付，字段照代码）：categories(+tags, tax-codes)、products(+skus, bundle-items, bundle-check, versions, status, force-delist, recall)、
 *       orders、licenses(+grant, revoke)、after-sales、compensations、promo/campaigns、reports、installer/{tasks,residuals}、dual-reviews
 *   MB（未交付，按 M3 §9.2 / M2 先写）：reviews、price-rules、slots、topics、search、feedback、supervision、listing
 *   MS2（未交付，同上）：services、joint-bundles、quotes、promotions、applications、marketplace
 *
 * 双人操作（§7.7）发起后回 {review_id, status:'PENDING'}，审批统一在 dual-reviews（另一位平台管理员）；本人审批回 409 DUAL_REVIEW_REQUIRED。
 *
 * MKI 集成（2026-12-07）：MB / MS2 已交付，本文件按后端实际路由与回包逐条对齐——页面仍只认 typings/market-admin.d.ts 的形状，
 * 字段差异（id ↔ 业务单号、状态名、分页键）都在这里转换；后端确实没有的口统一抛 NOT_READY（页面显示「准备中」）或 UNSUPPORTED（说明去哪做）。
 * 双人审核实际 action（各模块 DualReview::executor 注册）：LICENSE_GRANT、LICENSE_REVOKE、PRODUCT_FORCE_DELIST、PRODUCT_RECALL、COMPENSATION、
 * LISTING_SECURITY_UPDATE、PRICE_RULE_PUBLISH、MARKETPLACE_SWITCH、MS2_PROMO_REJECT；队列按 actions / prefix 由后端过滤。
 */

type Q = Record<string, any>;
type P<T> = Api.MarketPartner.Paged<T>;
const MA = '/market/admin';

/** 后端没有对应接口：页面按 NOT_READY 显示「准备中」占位（isFeatureOff 认这个码） */
function notReady(what: string): never {
  throw new MarketApiError('NOT_READY', `${what}还没有后端接口`, { what }, 404);
}

/** 后端有意不提供、要去别处做的操作：给出中文去向 */
function unsupported(message: string): never {
  throw new MarketApiError('UNSUPPORTED', message, {}, 400);
}

/** 双人审核实际 action 的中文名（各页标签共用） */
export const DUAL_ACTION_NAMES: Record<string, string> = {
  LICENSE_GRANT: '手工补发授权',
  LICENSE_REVOKE: '撤销授权',
  PRODUCT_FORCE_DELIST: '强制下架',
  PRODUCT_RECALL: '召回版本',
  COMPENSATION: '先行赔付',
  REFUND_SPECIAL: '特批退款',
  REFUND_SWITCH: '退款开关',
  LISTING_SECURITY_UPDATE: '强制安全更新',
  PRICE_RULE_PUBLISH: '定价规则发布',
  MARKETPLACE_SWITCH: '结算模式切换',
  MS2_PROMO_REJECT: '推广位驳回退款',
};

function withKind(d: Record<string, any>): Api.MarketAdmin.DualReview {
  return { ...d, kind: String(d.kind ?? d.action ?? '') } as Api.MarketAdmin.DualReview;
}

// ======================= 双人审核（MA Core） =======================

/**
 * 双人审核队列。params：status（PENDING 缺省 / EXECUTED / REJECTED / FAILED / ALL）、action（单个精确）、
 * actions: string[]（精确，任一）、prefix: string[]（前缀，任一）；actions 与 prefix 同时给 = 任一命中（后端 MKI 补）。
 */
export async function fetchDualReviews(params?: Q): Promise<P<Api.MarketAdmin.DualReview>> {
  const q: Q = { ...(params ?? {}) };
  if (Array.isArray(q.actions)) q.actions = q.actions.join(',') || undefined;
  if (Array.isArray(q.prefix)) q.prefix = q.prefix.join(',') || undefined;
  if (q.status === '') q.status = 'ALL';
  const p = toMkPaged<Record<string, any>>(await mkGet(`${MA}/dual-reviews`, q));
  return { ...p, items: p.items.map(withKind) };
}

export async function approveDualReview(id: number, note?: string) {
  return mkSend<Record<string, any>>('post', `${MA}/dual-reviews/${id}/approve`, { note });
}

export async function rejectDualReview(id: number, note: string) {
  return mkSend<Record<string, any>>('post', `${MA}/dual-reviews/${id}/reject`, { note });
}

// ======================= 类目 / 标签 / 税目（MA Catalog） =======================

export async function fetchCategories(params?: Q): Promise<Api.MarketAdmin.Category[]> {
  return toMkList(await mkGet(`${MA}/categories`, params));
}

export async function saveCategory(body: Q, id?: number): Promise<Api.MarketAdmin.Category> {
  return id ? mkSend('put', `${MA}/categories/${id}`, body) : mkSend('post', `${MA}/categories`, body);
}

export async function fetchTags(): Promise<Api.MarketAdmin.Tag[]> {
  return toMkList(await mkGet(`${MA}/categories/tags`));
}

export async function saveTag(body: { kind: string; name: string; sort?: number }): Promise<Api.MarketAdmin.Tag> {
  return mkSend('post', `${MA}/categories/tags`, body);
}

export async function fetchTaxCodes(): Promise<Api.MarketAdmin.TaxCode[]> {
  return toMkList(await mkGet(`${MA}/categories/tax-codes`));
}

export async function saveTaxCode(body: Api.MarketAdmin.TaxCode): Promise<Api.MarketAdmin.TaxCode> {
  return mkSend('post', `${MA}/categories/tax-codes`, body);
}

// ======================= 商品（MA Catalog；从系统一键打包 / 安全更新归 MB） =======================

export async function fetchAdminProducts(params?: Q): Promise<P<Api.MarketPartner.Product>> {
  return toMkPaged(await mkGet(`${MA}/products`, params));
}

export async function fetchAdminProduct(id: number): Promise<Api.MarketPartner.Product & { status_log?: any[] }> {
  return mkGet(`${MA}/products/${id}`);
}

/** 自营建档（owner_partner_id = 0）；策展组合 = product_type BUNDLE + bundle_kind CURATED */
export async function createAdminProduct(body: Q): Promise<{ id: number }> {
  return mkSend('post', `${MA}/products`, body);
}

export async function updateAdminProduct(id: number, body: Q): Promise<Api.MarketPartner.Product> {
  return mkSend('put', `${MA}/products/${id}`, body);
}

export async function saveAdminSku(productId: number, body: Q, skuId?: number): Promise<Api.MarketPartner.Sku> {
  return skuId ? mkSend('put', `${MA}/products/${productId}/skus/${skuId}`, body) : mkSend('post', `${MA}/products/${productId}/skus`, body);
}

export async function saveAdminBundleItems(productId: number, items: { child_product_id: number; child_sku_id: number }[]) {
  return mkSend<{ items: Api.MarketPartner.BundleItem[] }>('put', `${MA}/products/${productId}/bundle-items`, { items });
}

export async function checkAdminBundle(productId: number, priceCents: number): Promise<Api.MarketPartner.BundleCheck> {
  return mkSend('post', `${MA}/products/${productId}/bundle-check`, { price_cents: priceCents });
}

export async function createAdminVersion(productId: number, body: Q): Promise<Api.MarketPartner.Version> {
  return mkSend('post', `${MA}/products/${productId}/versions`, body);
}

export async function changeAdminVersionStatus(productId: number, versionId: number, body: { to: string; reason: string }) {
  return mkSend<Api.MarketPartner.Version>('post', `${MA}/products/${productId}/versions/${versionId}/status`, body);
}

/** 自营商品状态流转（伙伴商品只能强制下架） */
export async function changeAdminProductStatus(id: number, body: { to: string; reason: string }) {
  return mkSend<Api.MarketPartner.Product>('post', `${MA}/products/${id}/status`, body);
}

/** 强制下架（双人） */
export async function forceDelistProduct(id: number, reason: string) {
  return mkSend<{ review_id: number; status: string }>('post', `${MA}/products/${id}/force-delist`, { reason });
}

/** 召回某版本（双人；版本置 YANKED） */
export async function recallProductVersion(id: number, versionId: number, reason: string) {
  return mkSend<{ review_id: number; status: string }>('post', `${MA}/products/${id}/recall`, { version_id: versionId, reason });
}

/**
 * 从平台企业的系统一键打包成自营商品：{system_id, product_type, title, version}。
 * 后端是两步：MA 建档（POST products）→ MB 打包（POST listing/products/{id}/build，installer package_export）。
 */
export async function createProductFromSystem(body: Q): Promise<Record<string, any>> {
  const { system_id: systemId, version, ...rest } = body;
  const created = await mkSend<{ id: number }>('post', `${MA}/products`, rest);
  const build = await mkSend<Record<string, any>>('post', `${MA}/listing/products/${created.id}/build`, {
    version: version || '1.0.0',
    system_id: systemId,
  }).catch((e) => {
    throw Object.assign(e as object, { product_id: created.id }); // 商品已经建好了：页面要带人去那个商品，别再建一个
  });
  return { product_id: created.id, build_id: build?.id, build };
}

/** 平台自营商品「打新版本 / 提交审核 / 上架进度」要的信息（MB listing/products/{id}/release，只读） */
export interface ProductRelease {
  product_id: number;
  user_id: number;
  status: string;
  /** 还没上过架：审核通过后要再点「改为在售」 */
  first_listing: boolean;
  current: { id: number; version: string } | null;
  next_version: string;
  /** 已发布过的最大版本号，新版本号必须比它大 */
  min_version: string | null;
  used_versions: string[];
  /** 不能打包的原因；null = 可以打 */
  build_block: string | null;
  /** 一次都没打成过包：要自己选来源系统 */
  need_source: boolean;
  source: ReleaseSource | null;
  running: { version_id: number } | null;
  versions: { id: number; version: string; review_status: string; build_status: string | null; build_error: string | null; can_submit: boolean }[];
  /** 提审还缺什么、价格过不过规则（和提审接口同一套校验） */
  checks: { field: string; message: string }[];
  /** 最近一张审核单；open = 还在进行 */
  review: {
    id: number;
    version_id: number | null;
    stage: string;
    status: string;
    open: boolean;
    mine: boolean;
    failed_stage: string | null;
    reason: string | null;
    stuck: boolean;
  } | null;
  /** 待发布版本的包和上一版比；base_version = null 表示没有上一版 */
  diff: {
    version_id: number;
    version: string;
    base_version: string | null;
    total: number;
    added: ReleaseDiffItem[];
    removed: ReleaseDiffItem[];
    changed: ReleaseDiffItem[];
    menu: { columns: number; sorted: number };
    base_menu: { columns: number; sorted: number };
  } | null;
  diff_error: string | null;
}
export interface ReleaseSource {
  company_id: number;
  system_id: number;
  system_name: string | null;
  roles: { key: string; name: string; members: number[] }[];
  /** 源系统现在的菜单和上一版比；null = 上一版的包读不到，比不了 */
  columns: { added: { name: string; node_type: string; path: string }[]; removed: { name: string }[]; renamed: { from: string; to: string }[] } | null;
}
export interface PackedSystem {
  system_id: number;
  product_id: number;
  title: string;
  status: string;
}
export interface ReleaseDiffItem {
  type: string;
  name: string;
  under: string;
}

export async function fetchProductRelease(productId: number): Promise<ProductRelease> {
  return mkGet(`${MA}/listing/products/${productId}/release`);
}

/** 平台自营商品各是从哪个系统打的包 */
export async function fetchPackedSystems(): Promise<{ items: PackedSystem[]; error: string | null }> {
  return mkGet(`${MA}/listing/packed-systems`);
}

/** 给已有的自营商品打新版本：来源系统和角色照上一版原样带 */
export async function buildProductVersion(productId: number, version: string, source: Pick<ReleaseSource, 'system_id' | 'roles'>) {
  return mkSend<Record<string, any>>('post', `${MA}/listing/products/${productId}/build`, { version, system_id: source.system_id, roles: source.roles });
}

/** 自营商品的某个版本提交审核（审核人必须是另一个人）；组合、服务没有安装包，不带版本 */
export async function submitProductVersion(productId: number, versionId?: number) {
  return mkSend<Record<string, any>>('post', `${MA}/listing/products/${productId}/submit`, versionId ? { version_id: versionId } : {});
}

/** 发布强制安全更新（双人，MB LISTING_SECURITY_UPDATE）：只能对已发布版本 */
export async function securityUpdateRelease(productId: number, versionId: number, reason: string) {
  const r = await mkSend<{ dual_review_id: number }>('post', `${MA}/listing/security-updates`, { product_id: productId, version_id: versionId, reason });
  return { ...r, review_id: r?.dual_review_id, status: 'PENDING' };
}

// ======================= 上架审核工作台（MB） =======================

/** MB 审核单 → 页面 ReviewTask（列表与详情共用） */
function toReviewTask(x: Record<string, any>, product?: Record<string, any> | null): Api.MarketAdmin.ReviewTask {
  const versions = Array.isArray(product?.versions) ? (product!.versions as Record<string, any>[]) : [];
  const ver = versions.find((v) => Number(v.id) === Number(x.version_id));
  const reports = (x.reports ?? {}) as Record<string, any>;
  const verify = (reports.verify ?? null) as Record<string, any> | null;
  const machine = verify ? (verify.issues ?? verify.findings ?? verify.report ?? verify.gates ?? null) : null;
  return {
    ...x,
    product_title: x.product_title ?? x.title ?? product?.title,
    product_type: x.product_type ?? product?.product_type,
    source_type: x.source_type ?? product?.source_type ?? null,
    partner_id: x.partner_id ?? (Number(x.owner_partner_id) > 0 ? Number(x.owner_partner_id) : null),
    version: x.version ?? ver?.version,
    is_major: x.is_major ?? (x.level ? x.level === 'MAJOR' : null),
    submitted_at: x.submitted_at ?? x.created_at,
    machine_report: x.machine_report ?? machine,
    smoke: x.smoke ?? reports.smoke ?? null,
  } as Api.MarketAdmin.ReviewTask;
}

/**
 * 审核队列。status 按后端：MANUAL（待人审，缺省）/ RUNNING（机审、试装中）/ SIGNING / SIGN_FAILED / RELEASED / REJECTED / WITHDRAWN；
 * 另可 level（MATERIAL / MINOR / MAJOR）、flag（SIMILAR / DUPLICATE_SUSPECTED / PII_WARN）。后端按 SLA 排序。
 */
export async function fetchReviewTasks(params?: Q): Promise<P<Api.MarketAdmin.ReviewTask>> {
  const p = toMkPaged<Record<string, any>>(await mkGet(`${MA}/reviews`, params));
  return { ...p, items: p.items.map((x) => toReviewTask(x)) };
}

/** 详情：后端回 {review, product, similar_product, pricing[], consent_ref}，摊平成 ReviewTask */
export async function fetchReviewTask(id: number): Promise<Api.MarketAdmin.ReviewTask> {
  const d = await mkGet<Record<string, any>>(`${MA}/reviews/${id}`);
  const rv = (d?.review ?? d ?? {}) as Record<string, any>;
  const sp = d?.similar_product as Record<string, any> | null | undefined;
  return {
    ...toReviewTask(rv, d?.product),
    product: d?.product ?? null,
    similar: sp ? [{ product_id: Number(sp.id), title: String(sp.title ?? ''), score: Number(rv.similarity ?? 0), owner: sp.owner_partner_id ? `#${sp.owner_partner_id}` : '平台自营' }] : [],
    // 后端按 SKU 给定价阻断（[{sku_id, name, errors}]），不是伙伴试算回包；页面另起一栏显示
    pricing: null,
    pricing_skus: Array.isArray(d?.pricing) ? d.pricing : [],
    consent: d?.consent_ref ? { ref: d.consent_ref } : null,
  } as Api.MarketAdmin.ReviewTask;
}

/** 与上一版差异：MB 未出审核专用 diff 口（差异在打包扫描报告与版本 diff_score 里） */
export async function fetchReviewDiff(_id: number, _params?: Q): Promise<Record<string, any>> {
  return notReady('审核差异对比');
}

/** 差异节点详情按需加载（TenantDiff loadDetail）：同上 */
export async function fetchReviewDiffNode(_id: number, _key: string): Promise<Record<string, any>> {
  return notReady('审核差异节点');
}

/** 重跑机审（MB rerun） */
export async function rerunReviewTask(id: number) {
  return mkSend<Record<string, any>>('post', `${MA}/reviews/${id}/rerun`);
}

/** 签名失败重试（MB retry-sign） */
export async function retrySignReviewTask(id: number) {
  return mkSend<Record<string, any>>('post', `${MA}/reviews/${id}/retry-sign`);
}

export async function approveReviewTask(id: number, body?: { note?: string }) {
  return mkSend<Api.MarketAdmin.ReviewTask>('post', `${MA}/reviews/${id}/approve`, body);
}

/** 驳回：{reason_code, reason, locate:[{ref, path, msg}]} */
export async function rejectReviewTask(id: number, body: Q) {
  return mkSend<Api.MarketAdmin.ReviewTask>('post', `${MA}/reviews/${id}/reject`, body);
}

/** 转复核：MB 无此口（人审单人决定；复核走驳回后重提） */
export async function escalateReviewTask(_id: number, _body: { note: string }): Promise<Api.MarketAdmin.ReviewTask> {
  return notReady('转复核');
}

/** 认领：MB 无此口（队列按 SLA 排序，不做占用） */
export async function claimReviewTask(_id: number): Promise<Api.MarketAdmin.ReviewTask> {
  return notReady('认领');
}

// ======================= 坑位 / 专题 / 推广位审核 =======================

/** 推荐位位置（MB Curation::PLACEMENTS） */
export const SLOT_PLACEMENTS: Record<string, string> = { BANNER: '首页 Banner（最多 5 个同时生效）', RECOMMEND: '编辑推荐', TOPIC: '专题入口' };

/**
 * 首页坑位：MB 一行 = 一个排期条目 {placement, title, image, link, product_id | topic_id, sort, status ACTIVE|DISABLED, starts_at, ends_at, is_promoted}。
 * 删除 = 停用（DISABLED）。
 */
export async function fetchSlots(params?: Q): Promise<Api.MarketAdmin.Slot[]> {
  return toMkList<Api.MarketAdmin.Slot>(await mkGet(`${MA}/slots`, { per_page: 100, ...(params ?? {}) }));
}

export async function saveSlot(body: Q, id?: number): Promise<Api.MarketAdmin.Slot> {
  return id ? mkSend('put', `${MA}/slots/${id}`, body) : mkSend('post', `${MA}/slots`, body);
}

export async function disableSlot(id: number) {
  return mkSend<{ id: number; status: string }>('delete', `${MA}/slots/${id}`);
}

/** 专题：后端 {code, title, subtitle, cover, body, items[{kind:'product'|'partner'|'text', id?, text?}], status DRAFT|ONLINE|OFFLINE}；页面用 summary / product_ids */
function toTopic(t: Record<string, any>): Api.MarketAdmin.Topic {
  const items = Array.isArray(t.items) ? (t.items as Record<string, any>[]) : [];
  return {
    ...t,
    summary: t.summary ?? t.subtitle ?? null,
    product_ids: items.filter((i) => i.kind === 'product' && i.id).map((i) => Number(i.id)),
  } as Api.MarketAdmin.Topic;
}

export async function fetchTopics(params?: Q): Promise<P<Api.MarketAdmin.Topic>> {
  const p = toMkPaged<Record<string, any>>(await mkGet(`${MA}/topics`, params));
  return { ...p, items: p.items.map(toTopic) };
}

/**
 * 保存专题：{title, cover, summary, product_ids, status, code?}。新建时 code 必填（小写字母数字横线，企业端 /topics/{code}），不给就按时间生成。
 * status 走单独的 topics/{id}/status（DRAFT → ONLINE ⇄ OFFLINE）。
 */
export async function saveTopic(body: Q, id?: number): Promise<Api.MarketAdmin.Topic> {
  const { summary, product_ids: productIds, status, code, ...rest } = body;
  const payload: Q = { ...rest };
  if (summary !== undefined) payload.subtitle = summary;
  if (Array.isArray(productIds)) payload.items = productIds.map((pid: number) => ({ kind: 'product', id: pid }));
  if (!id) payload.code = code || `topic-${Date.now().toString(36)}`;
  let t = id ? await mkSend<Record<string, any>>('put', `${MA}/topics/${id}`, payload) : await mkSend<Record<string, any>>('post', `${MA}/topics`, payload);
  const tid = Number(t?.id ?? id);
  if (tid && (status === 'ONLINE' || status === 'OFFLINE') && t?.status !== status) {
    t = await mkSend<Record<string, any>>('post', `${MA}/topics/${tid}/status`, { status });
  }
  return toTopic(t ?? {});
}

/** MS2 推广活动状态 → 页面 PROMOTION_STATUS（IN_REVIEW = 待审核，APPROVED = 已排期） */
const PROMO_STATUS_IN: Record<string, string> = { IN_REVIEW: 'PENDING_REVIEW', APPROVED: 'SCHEDULED' };
const PROMO_STATUS_OUT: Record<string, string> = { PENDING_REVIEW: 'IN_REVIEW', SCHEDULED: 'APPROVED' };

export async function fetchAdminPromotions(params?: Q): Promise<P<Api.MarketPartner.Promotion>> {
  const q: Q = { ...(params ?? {}) };
  if (q.status) q.status = PROMO_STATUS_OUT[q.status] ?? q.status;
  const p = toMkPaged<Record<string, any>>(await mkGet(`${MA}/promotions`, q));
  return {
    ...p,
    items: p.items.map(
      (c) =>
        ({
          ...c,
          raw_status: c.status,
          status: PROMO_STATUS_IN[c.status] ?? c.status,
          from: c.from ?? c.start_date,
          to: c.to ?? c.end_date,
        }) as unknown as Api.MarketPartner.Promotion,
    ),
  };
}

/**
 * 审核推广：approve 直接通过；reject = 全额退款，走双人（MS2_PROMO_REJECT，回 dual_review_id）；后端用活动号 campaign_no。
 * offline（投放中强制下线）MS2 没有这个口。
 */
export async function actAdminPromotion(row: { campaign_no?: string; id?: number } | string, act: 'approve' | 'reject' | 'offline', body?: { reason?: string }) {
  const no = typeof row === 'string' ? row : String(row.campaign_no ?? row.id ?? '');
  if (act === 'offline') return notReady('推广位强制下线');
  if (act === 'approve') return mkSend<Record<string, any>>('post', `${MA}/promotions/${encodeURIComponent(no)}/approve`, { note: body?.reason });
  return mkSend<Record<string, any>>('post', `${MA}/promotions/${encodeURIComponent(no)}/reject`, { reason: body?.reason ?? '' });
}

// ======================= 组合（策展 = MA 商品接口；联合组合协议 = MS2） =======================

/** MS2 联合协议（mkj_agreements）：lead_partner_id = 发起方；列表不带 parties（详情才有） */
export async function fetchAdminJointBundles(params?: Q): Promise<P<Api.MarketPartner.JointBundle>> {
  const p = toMkPaged<Record<string, any>>(await mkGet(`${MA}/joint-bundles`, params));
  return {
    ...p,
    items: p.items.map((a) => ({ ...a, initiator_partner_id: a.initiator_partner_id ?? a.lead_partner_id }) as Api.MarketPartner.JointBundle),
  };
}

/**
 * 平台对联合组合只能「强制终止」（suspend → terminate，按协议号）；通过 / 驳回走「上架审核」（联合组合提审后进 MB 审核队列）。
 */
export async function actAdminJointBundle(row: { agreement_no?: string; id?: number } | string, act: 'approve' | 'reject' | 'suspend', body?: { reason?: string }) {
  if (act !== 'suspend') return unsupported('联合组合的通过 / 驳回在「上架审核」里处理');
  const no = typeof row === 'string' ? row : String(row.agreement_no ?? row.id ?? '');
  return mkSend<Api.MarketPartner.JointBundle>('post', `${MA}/joint-bundles/${encodeURIComponent(no)}/terminate`, { reason: body?.reason ?? '' });
}

/** 策展补贴：MA / MB 均未提供补贴写口（补贴只在 MA 定价快照里计算） */
export async function setCuratedSubsidy(_productId: number, _body: { subsidy_cents: number; reason: string }): Promise<Record<string, any>> {
  return notReady('策展补贴设置');
}

// ======================= 定价规则（MB Pricing） =======================

/** 字段注册表：后端 {items:[{code, group, name, type, merge, layers, ...}], layers, lock_layers, scope_dims}；name → label */
export async function fetchRuleFields(): Promise<Api.MarketAdmin.RuleField[]> {
  return toMkList<Record<string, any>>(await mkGet(`${MA}/price-rules/fields`)).map((f) => ({ ...f, label: f.label ?? f.name ?? f.code }) as Api.MarketAdmin.RuleField);
}

/** 后端字段 grace_days ↔ 页面 grace_days_override */
function toRule(r: Record<string, any>): Api.MarketAdmin.PriceRule {
  return { ...r, grace_days_override: r.grace_days_override ?? r.grace_days ?? null } as Api.MarketAdmin.PriceRule;
}

/** 规则列表（每个版本一行；过滤 layer / status / code；每页最多 100） */
export async function fetchPriceRules(params?: Q): Promise<P<Api.MarketAdmin.PriceRule>> {
  const q: Q = { ...(params ?? {}) };
  if (Number(q.per_page) > 100) q.per_page = 100;
  const p = toMkPaged<Record<string, any>>(await mkGet(`${MA}/price-rules`, q));
  return { ...p, items: p.items.map(toRule) };
}

export async function fetchPriceRule(id: number): Promise<Api.MarketAdmin.PriceRule> {
  return toRule(await mkGet<Record<string, any>>(`${MA}/price-rules/${id}`));
}

export async function savePriceRule(body: Q, id?: number): Promise<Api.MarketAdmin.PriceRule> {
  const { grace_days_override: grace, ...rest } = body;
  const payload: Q = { ...rest, grace_days: rest.grace_days ?? grace ?? undefined };
  const r = id ? await mkSend<Record<string, any>>('put', `${MA}/price-rules/${id}`, payload) : await mkSend<Record<string, any>>('post', `${MA}/price-rules`, payload);
  return toRule(r ?? {});
}

/** 提交审批（双人）：{effective_from?, reason} */
export async function submitPriceRule(id: number, body: { effective_from?: string | null; reason: string }) {
  return mkSend<Record<string, any>>('post', `${MA}/price-rules/${id}/submit`, body);
}

/** 停用：MB 无单独停用口（新版本生效即替换旧版；要停用就发一版 effective_to 截止的新版本） */
export async function retirePriceRule(_id: number, _body: { reason: string }): Promise<Record<string, any>> {
  return unsupported('停用规则：请编辑规则设置「失效时间」后提交审批');
}

/** 影响面（GET，按已保存的规则算；未保存的改动先存草稿再看） */
export async function fetchRuleImpact(id: number, _body?: Q): Promise<Record<string, any>> {
  return mkGet(`${MA}/price-rules/${id}/impact`);
}

/** 版本列表：后端每个版本一行（同 code），按 code 查列表 */
export async function fetchRuleVersions(id: number): Promise<Record<string, any>[]> {
  const rule = await fetchPriceRule(id);
  return toMkList<Record<string, any>>(await mkGet(`${MA}/price-rules`, { code: rule.code, per_page: 100 })).sort((a, b) => Number(b.version) - Number(a.version));
}

/** 版本对比：from / to 是版本号；后端 diff 按规则行 id（a、b）比，回 {items:[{field, name, from, to}]} */
export async function fetchRuleVersionDiff(id: number, params: { from: number; to: number }): Promise<Record<string, any>> {
  const versions = await fetchRuleVersions(id);
  const rowOf = (v: number) => versions.find((x) => Number(x.version) === Number(v))?.id;
  const a = rowOf(params.from);
  const b = rowOf(params.to);
  if (!a || !b) return { items: [] };
  return mkGet(`${MA}/price-rules/diff`, { a, b });
}

/** 回滚 = 以旧版本内容起草新版本（后端 rollback 按旧版本那一行的 id），再提交审批（双人 PRICE_RULE_PUBLISH） */
export async function rollbackPriceRule(id: number, body: { version: number; reason: string }) {
  const versions = await fetchRuleVersions(id);
  const old = versions.find((x) => Number(x.version) === Number(body.version));
  if (!old) return unsupported(`找不到 v${body.version}`);
  const draft = await mkSend<Api.MarketAdmin.PriceRule>('post', `${MA}/price-rules/${old.id}/rollback`);
  return submitPriceRule(draft.id, { reason: body.reason });
}

/**
 * 试算器：页面传 {product_id? | virtual:{product_type, category_id, partner_level, plan_id, score, region}, price_cents, pricing_mode, promo?}；
 * 后端 POST price-rules/trial 要平铺的维度 + sku{price_cents, pricing_mode}，回包同伙伴 validate（errors / warnings / allowed / suggested / fee / trace）。
 */
export async function simulatePricing(body: Q): Promise<Api.MarketPartner.PricingValidateResp & { policy?: Record<string, any> }> {
  const v = (body.virtual ?? {}) as Q;
  const payload: Q = {
    product_id: body.product_id ?? undefined,
    product_type: v.product_type ?? body.product_type,
    category_ids: v.category_id ? [v.category_id] : undefined,
    partner_level: v.partner_level ?? undefined,
    score: v.score ?? undefined,
    region: v.region ?? undefined,
    sku: { price_cents: Number(body.price_cents ?? 0), pricing_mode: body.pricing_mode ?? 'ONE_TIME' },
    promo: body.promo ?? undefined,
    rule_id: body.rule_id ?? undefined,
  };
  return mkSend('post', `${MA}/price-rules/trial`, payload);
}

/**
 * 伙伴视角预览：后端 GET price-rules/preview?subject_id=&product_type= 回 {context, trace, fee}；
 * trace 每条是一个字段的求值结果，转成定价助手的 PolicyField 形状给页面。
 */
export async function previewPartnerPolicy(params: { partner_id: number; product_type?: string; category_id?: number }) {
  const r = await mkGet<Record<string, any>>(`${MA}/price-rules/preview`, { subject_id: params.partner_id, product_type: params.product_type });
  const trace = Array.isArray(r?.trace) ? (r.trace as Record<string, any>[]) : [];
  return { ...r, fields: trace.map((t) => ({ ...t, code: t.code ?? t.field, label: t.label ?? t.name ?? t.field }) as unknown as Api.MarketPartner.PolicyField) };
}

/** 单品特批（L6 破锁）队列：MB 未单列（L6 规则就在规则列表里，layer=L6） */
export async function fetchPriceExceptions(params?: Q): Promise<P<Record<string, any>>> {
  return toMkPaged(await mkGet(`${MA}/price-rules`, { ...(params ?? {}), layer: 'L6' }));
}

// ======================= 订单 / 授权 / 服务工单 =======================

/** 订单检索：company_id / status / kind / order_no / owner_partner_id / product_id / from / to（Y-m-d，含两端；MKI 补） */
export async function fetchAdminOrders(params?: Q): Promise<P<Api.MarketAdmin.Order>> {
  return toMkPaged(await mkGet(`${MA}/orders`, params));
}

export async function fetchAdminOrder(no: string): Promise<Api.MarketAdmin.Order> {
  return mkGet(`${MA}/orders/${encodeURIComponent(no)}`);
}

export async function closeAdminOrder(no: string, reason: string) {
  return mkSend<{ order_no: string; status: string }>('post', `${MA}/orders/${encodeURIComponent(no)}/close`, { reason });
}

/** 平台替客户重试一行安装（留审计） */
export async function retryAdminInstall(no: string, lineNo: number) {
  return mkSend<{ task_id: string; status: string }>('post', `${MA}/orders/${encodeURIComponent(no)}/lines/${lineNo}/retry-install`);
}

export async function fetchAdminLicenses(params?: Q): Promise<P<Api.MarketAdmin.License>> {
  return toMkPaged(await mkGet(`${MA}/licenses`, params));
}

export async function fetchAdminLicense(id: number): Promise<{ license: Api.MarketAdmin.License; events?: any[]; [k: string]: any }> {
  return mkGet(`${MA}/licenses/${id}`);
}

/** 手工补发（双人）：{company_id, product_id, sku_id?, license_type?, expires_at?, reason} */
export async function grantAdminLicense(body: Q) {
  return mkSend<{ review_id: number; status: string }>('post', `${MA}/licenses/grant`, body);
}

export async function revokeAdminLicense(id: number, reason: string) {
  return mkSend<{ review_id: number; status: string }>('post', `${MA}/licenses/${id}/revoke`, { reason });
}

/** MS2 服务工单（mkv_work_orders，单号 wo_no）；过滤 status / company_id / owner_partner_id / order_no / no */
export async function fetchAdminServices(params?: Q): Promise<P<Api.MarketPartner.ServiceOrder>> {
  return toMkPaged(await mkGet(`${MA}/services`, params));
}

/**
 * 平台裁定（只对「介入中」的工单）：后端 POST services/{wo_no}/arbitrate {decision: continue|accept|terminate, ratio_bp?, note}。
 * 页面动作 force_accept → accept；terminate 要伙伴保留比例 ratio_bp（0–10000，缺省 0 = 全额退买家）。
 */
export async function actAdminService(row: { wo_no?: string; id?: number } | string, act: string, body: { reason: string; ratio_bp?: number; [k: string]: any }) {
  const no = typeof row === 'string' ? row : String(row.wo_no ?? row.id ?? '');
  const decision = act === 'force_accept' ? 'accept' : act;
  if (!['continue', 'accept', 'terminate'].includes(decision)) return notReady('该介入动作');
  return mkSend<Record<string, any>>('post', `${MA}/services/${encodeURIComponent(no)}/arbitrate`, {
    decision,
    note: body.reason,
    ratio_bp: decision === 'terminate' ? Number(body.ratio_bp ?? 0) : undefined,
  });
}

/** 平台自营服务的履约动作（伙伴的工单后端会拒绝） */
export async function fulfilAdminService(
  no: string,
  act: 'accept' | 'reject' | 'start' | 'submit' | 'terminate' | 'respond-terminate',
  body: Q = {},
): Promise<Record<string, any>> {
  return mkSend('post', `${MA}/services/${encodeURIComponent(no)}/${act}`, body);
}

// ======================= 售后与先行赔付（MA AfterSale） =======================

export async function fetchAdminAfterSales(params?: Q): Promise<P<Api.MarketPartner.AfterSale>> {
  return toMkPaged(await mkGet(`${MA}/after-sales`, params));
}

export async function fetchAdminAfterSale(id: number): Promise<Api.MarketPartner.AfterSale> {
  return mkGet(`${MA}/after-sales/${id}`);
}

/** arbitrate 仲裁（winner BUYER|PARTNER, refund lines）/ retry / agree / repair / reject */
export async function actAdminAfterSale(id: number, act: 'arbitrate' | 'retry' | 'agree' | 'repair' | 'reject', body?: Q) {
  return mkSend<Record<string, any>>('post', `${MA}/after-sales/${id}/${act}`, body);
}

export async function fetchCompensations(params?: Q): Promise<P<Api.MarketAdmin.Compensation>> {
  return toMkPaged(await mkGet(`${MA}/compensations`, params));
}

/** 先行赔付（K5，双人）：{order_no, after_sale_id?, lines:[{line_no, amount_cents}], reason} */
export async function createCompensation(body: Q) {
  return mkSend<Record<string, any>>('post', `${MA}/compensations`, body);
}

// ======================= 评价问答举报（MB feedback） =======================

/**
 * 反馈：MB 有 feedback/reviews（评价审核，状态 PENDING / PUBLISHED / HIDDEN / REJECTED，缺省 PENDING）、
 * feedback/questions（问答，PENDING / PUBLISHED / HIDDEN）、feedback/reports（伙伴对评价的申诉，PENDING / UPHELD / DISMISSED）。
 * 页面的「评价申诉」= 后端 reports；页面的「举报」（买家举报商品）后端没有。
 */
export async function fetchAdminFeedback(kind: 'reviews' | 'questions' | 'appeals' | 'reports', params?: Q): Promise<P<Record<string, any>>> {
  if (kind === 'reports') return notReady('商品举报');
  const path = kind === 'appeals' ? 'reports' : kind;
  const p = toMkPaged<Record<string, any>>(await mkGet(`${MA}/feedback/${path}`, params));
  const items = p.items.map((x) => {
    if (kind === 'appeals') {
      const rv = (x.review ?? {}) as Record<string, any>;
      return { ...x, review_content: rv.content, rating: rv.stars, product_id: rv.product_id, partner_name: x.reporter_partner_id ? `#${x.reporter_partner_id}` : undefined };
    }
    if (kind === 'questions') {
      const ans = Array.isArray(x.answers) ? x.answers : [];
      return { ...x, question: x.content, answer: ans[0]?.content ?? null, hidden: x.status === 'HIDDEN' };
    }
    return { ...x, rating: x.stars, hidden: x.status === 'HIDDEN', buyer_label: x.company_id ? `企业 #${x.company_id}` : undefined };
  });
  return { ...p, items };
}

/**
 * 处理：reviews → moderate {action: approve|reject|hide|restore, reason}；reviews reply → {content}；
 * questions → moderate {action: approve|hide|restore}；appeals → reports/{id}/decide {uphold, note}（uphold = 成立 / dismiss = 驳回）。
 */
export async function actAdminFeedback(kind: string, id: number, act: string, body?: Q) {
  const note = body?.note ?? body?.reason;
  if (kind === 'appeals') {
    return mkSend<Record<string, any>>('post', `${MA}/feedback/reports/${id}/decide`, { uphold: act === 'uphold', note });
  }
  if (kind === 'reviews' && act === 'reply') {
    return mkSend<Record<string, any>>('post', `${MA}/feedback/reviews/${id}/reply`, { content: body?.content ?? note });
  }
  if (kind === 'reviews' || kind === 'questions') {
    return mkSend<Record<string, any>>('post', `${MA}/feedback/${kind}/${id}/moderate`, { action: act, reason: note });
  }
  return notReady('商品举报处理');
}

// ======================= 搜索运营（MB Discovery） =======================

/**
 * 搜索词：后端 GET search/terms?kind=hot|zero|demand&days=（近 N 天，缺省 30），回 {kind, items:[{term, norm_term, searches, zero_results, low_results, companies}]}。
 * 页面 kind：terms 搜索词 → hot；misses 无结果词 → zero；hot-terms 需求热词 → demand。
 */
export async function fetchSearchTerms(kind: 'terms' | 'misses' | 'hot-terms', params?: Q): Promise<P<Api.MarketAdmin.SearchTerm>> {
  const k = { terms: 'hot', misses: 'zero', 'hot-terms': 'demand' }[kind];
  const p = toMkPaged<Record<string, any>>(await mkGet(`${MA}/search/terms`, { kind: k, days: params?.days }));
  return {
    ...p,
    items: p.items.map((x) => ({ ...x, count: Number(x.count ?? x.searches ?? 0), zero_result: Number(x.zero_results ?? 0) > 0 }) as Api.MarketAdmin.SearchTerm),
  };
}

/** 同义词：后端一行 = {id, term, synonyms[]}；页面用 words = [term, ...synonyms] */
export async function fetchSynonyms(): Promise<Api.MarketAdmin.Synonym[]> {
  return toMkList<Record<string, any>>(await mkGet(`${MA}/search/synonyms`, { per_page: 100 })).map(
    (x) => ({ ...x, words: [String(x.term ?? ''), ...((Array.isArray(x.synonyms) ? x.synonyms : []) as string[])].filter(Boolean) }) as Api.MarketAdmin.Synonym,
  );
}

/** 整表保存：后端逐行增删改（POST / PUT / DELETE search/synonyms），这里按 id 比对现有行 */
export async function saveSynonyms(items: Api.MarketAdmin.Synonym[]) {
  const existing = await fetchSynonyms();
  const keep = new Set<number>();
  for (const it of items) {
    const words = (it.words ?? []).map((w) => String(w).trim()).filter(Boolean);
    if (words.length < 2) continue;
    const body = { term: words[0], synonyms: words.slice(1) };
    if (it.id) {
      keep.add(Number(it.id));
      await mkSend('put', `${MA}/search/synonyms/${it.id}`, body);
    } else {
      await mkSend('post', `${MA}/search/synonyms`, body);
    }
  }
  for (const old of existing) {
    if (old.id && !keep.has(Number(old.id))) await mkSend('delete', `${MA}/search/synonyms/${old.id}`);
  }
  return { saved: true };
}

/** 排序权重：后端回 {weights, defaults} */
export async function fetchRankWeights(): Promise<Record<string, number>> {
  const r = await mkGet<Record<string, any>>(`${MA}/search/rank-weights`);
  return (r?.weights ?? r ?? {}) as Record<string, number>;
}

export async function saveRankWeights(weights: Record<string, number>) {
  return mkSend<Record<string, any>>('put', `${MA}/search/rank-weights`, { weights });
}

/** 无结果词标记处理：MB 无此口（加同义词请直接在同义词表里加） */
export async function actSearchMiss(_term: string, _body: Q): Promise<Record<string, any>> {
  return unsupported('无结果词请直接加到「同义词」里处理');
}

/** 重建搜索索引（MB reindex；可带 product_id 只重建一个） */
export async function reindexSearch(productId?: number) {
  return mkSend<Record<string, any>>('post', `${MA}/search/reindex`, productId ? { product_id: productId } : {});
}

// ======================= 活动（MA Promo） =======================

export async function fetchCampaigns(params?: Q): Promise<P<Api.MarketAdmin.Campaign>> {
  return toMkPaged(await mkGet(`${MA}/promo/campaigns`, params));
}

export async function fetchCampaign(id: number): Promise<Api.MarketAdmin.Campaign> {
  return mkGet(`${MA}/promo/campaigns/${id}`);
}

export async function saveCampaign(body: Q, id?: number): Promise<Api.MarketAdmin.Campaign> {
  return id ? mkSend('put', `${MA}/promo/campaigns/${id}`, body) : mkSend('post', `${MA}/promo/campaigns`, body);
}

export async function changeCampaignStatus(id: number, to: 'activate' | 'end' | 'cancel') {
  return mkSend<Api.MarketAdmin.Campaign>('post', `${MA}/promo/campaigns/${id}/${to}`);
}

// ======================= 安装任务 / 审核沙箱 / 残留（MA → installer） =======================

/**
 * 安装任务（MA → installer GET /internal/installer/market/tasks）：installer 过滤 company_id / license_id / installation_id / task_type（逗号分隔）/ status，
 * 回 {task_id, task_type, lane, status, progress, error, company_id, license_id, installation_id, package_sha256, created_at, finished_at}。
 * installer 不支持按 lane 过滤：lane 在这里对当前页筛（review 通道任务一般很少）。
 */
export async function fetchInstallerTasks(params?: Q): Promise<P<Api.MarketAdmin.InstallerTask>> {
  const { lane, kind, ...rest } = (params ?? {}) as Q;
  const q: Q = { ...rest };
  if (kind) q.task_type = kind;
  const p = toMkPaged<Record<string, any>>(await mkGet(`${MA}/installer/tasks`, q));
  let items = p.items.map((t) => ({ ...t, id: String(t.id ?? t.task_id), kind: t.kind ?? t.task_type, type: t.type ?? t.task_type }) as Api.MarketAdmin.InstallerTask);
  if (lane) items = items.filter((t) => String(t.lane ?? '') === String(lane));
  return { ...p, items };
}

/** 残留（installer ins_residuals）：status OPEN（缺省）/ 其他终态；{id, installation_id, task_id, company_id, label, message, status, attempts, last_error} */
export async function fetchInstallerResiduals(params?: Q): Promise<P<Record<string, any>>> {
  return toMkPaged(await mkGet(`${MA}/installer/residuals`, params));
}

/** 残留处理：retry 按记下的补偿记录再撤一次 / dismiss 忽略（MA 留审计） */
export async function actInstallerResidual(id: number | string, act: 'retry' | 'dismiss') {
  return mkSend<Record<string, any>>('post', `${MA}/installer/residuals/${id}/${act}`);
}

export async function retryInstallerTask(taskId: string) {
  return mkSend<Record<string, any>>('post', `${MA}/installer/tasks/${encodeURIComponent(taskId)}/retry`);
}

// ======================= 市场伙伴监管（MB supervision） =======================

/** 伙伴看板（MB）：{partner_subject_id, on_sale, total, needs_adjust, gmv_30d_cents, quality_refunds, rating, cases, similar_alerts} */
export async function fetchSupervisionBoard(params?: Q): Promise<P<Api.MarketAdmin.SupervisionRow>> {
  const p = toMkPaged<Record<string, any>>(await mkGet(`${MA}/supervision/partners`, params));
  return {
    ...p,
    items: p.items.map(
      (x) =>
        ({
          ...x,
          partner_id: Number(x.partner_id ?? x.partner_subject_id),
          gmv_cents: x.gmv_cents ?? x.gmv_30d_cents,
          score: x.score ?? x.rating,
          violations: x.violations ?? x.cases,
          complaints: x.complaints ?? x.quality_refunds,
        }) as Api.MarketAdmin.SupervisionRow,
    ),
  };
}

/** 风险雷达：MB 没有雷达口；用已确认的处置记录（listing/cases：抄袭、恶意差价 / 虚标原价、强制安全更新）代替展示 */
export async function fetchRiskRadar(params?: Q): Promise<P<Api.MarketAdmin.RadarItem>> {
  const q: Q = { ...(params ?? {}) };
  if (q.partner_id) {
    q.owner_partner_id = q.partner_id;
    delete q.partner_id;
  }
  const p = toMkPaged<Record<string, any>>(await mkGet(`${MA}/listing/cases`, q));
  return {
    ...p,
    items: p.items.map(
      (c) =>
        ({
          ...c,
          partner_id: Number(c.owner_partner_id ?? 0) || undefined,
          detail: c.note,
          suggestion: null,
        }) as Api.MarketAdmin.RadarItem,
    ),
  };
}

/** 处罚建议处理：处置记录已是「已确认」，没有确认 / 驳回流转 */
export async function actRiskItem(_id: number, _act: 'dismiss' | 'confirm', _body: { note: string }): Promise<Record<string, any>> {
  return notReady('风险处置确认');
}

/** 抄袭裁定（MB，发 market.plagiarism.confirmed 评分事件；下架另走强制下架双人） */
export async function decidePlagiarism(body: { product_id: number; related_product_id?: number | null; level: 'GENERAL' | 'SEVERE'; note: string }) {
  return mkSend<{ case_id: number }>('post', `${MA}/listing/plagiarism`, body);
}

/** 恶意差价 / 虚标原价裁定（MB，发 market.price.violation） */
export async function decidePriceViolation(body: { product_id: number; level: 'GENERAL' | 'SEVERE'; note: string; kind?: 'MALICIOUS_DIFF' | 'FAKE_ORIGINAL_PRICE' }) {
  return mkSend<{ case_id: number }>('post', `${MA}/supervision/price-violations`, body);
}

// ======================= 自助申请上架 / 白名单（MS2 applications + MB listing） =======================

/** MS2 自助申请（mky_applications，单号 application_no，主体 subject_id；状态 SUBMITTED / APPROVED / REJECTED / WITHDRAWN） */
export async function fetchApplications(params?: Q): Promise<P<Api.MarketPartner.Application & { partner_name?: string }>> {
  const p = toMkPaged<Record<string, any>>(await mkGet(`${MA}/applications`, params));
  return {
    ...p,
    items: p.items.map((a) => ({ ...a, partner_id: a.partner_id ?? a.subject_id, submitted_at: a.submitted_at ?? a.created_at }) as unknown as Api.MarketPartner.Application & { partner_name?: string }),
  };
}

/**
 * 审核：后端 POST applications/{no}/review {decision: approve|reject, note}；通过即进白名单（MB Whitelist）。
 * 通过时勾的主营类目再写 listing/categories/{subject_id}（partner-service 类目白名单）。
 */
export async function actApplication(
  app: { application_no?: string; subject_id?: number; partner_id?: number; id?: number },
  act: 'approve' | 'reject',
  body?: { reason?: string; category_ids?: number[] },
) {
  const res = await mkSend<Record<string, any>>('post', `${MA}/applications/${encodeURIComponent(String(app.application_no ?? app.id ?? ''))}/review`, {
    decision: act,
    note: body?.reason,
  });
  const sid = Number(app.subject_id ?? app.partner_id ?? 0);
  if (act === 'approve' && sid > 0 && body?.category_ids?.length) {
    await mkSend('put', `${MA}/listing/categories/${sid}`, { category_ids: body.category_ids });
  }
  return res;
}

/** 白名单（mkl_seller_whitelist）：{subject_id, source INVITE|SELF_APPLY|ADMIN, status ACTIVE|REMOVED, note} */
export async function fetchWhitelist(params?: Q): Promise<P<Record<string, any>>> {
  const p = toMkPaged<Record<string, any>>(await mkGet(`${MA}/listing/whitelist`, params));
  return { ...p, items: p.items.map((w) => ({ ...w, partner_id: w.partner_id ?? w.subject_id })) };
}

/** 加入白名单：页面给 {partner_id, category_ids[], product_types[], note}；后端只收 {subject_id, note}，类目另写；商品类型由闸门按 K1 定（只开软件类） */
export async function addWhitelist(body: Q) {
  const sid = Number(body.partner_id ?? body.subject_id);
  const res = await mkSend<Record<string, any>>('post', `${MA}/listing/whitelist`, { subject_id: sid, note: body.note || undefined });
  if (Array.isArray(body.category_ids) && body.category_ids.length) {
    await mkSend('put', `${MA}/listing/categories/${sid}`, { category_ids: body.category_ids });
  }
  return res;
}

export async function removeWhitelist(partnerId: number, reason: string) {
  return mkSend<Record<string, any>>('delete', `${MA}/listing/whitelist/${partnerId}`, { note: reason });
}

// ======================= 询价报价监管（MS2） =======================

/** MS2 需求单（mkq_requests，单号 request_no）；过滤 status / company_id / owner_partner_id / product_id */
export async function fetchAdminQuotes(params?: Q): Promise<P<Api.MarketPartner.Quote & { partner_name?: string; company_id?: number }>> {
  const p = toMkPaged<Record<string, any>>(await mkGet(`${MA}/quotes`, params));
  return { ...p, items: p.items.map((x) => ({ ...x, quote_no: x.quote_no ?? x.request_no }) as Api.MarketPartner.Quote & { company_id?: number }) };
}

export async function fetchAdminQuote(no: string): Promise<Record<string, any>> {
  return mkGet(`${MA}/quotes/${encodeURIComponent(no)}`);
}

/** close 监管关闭（任何商品，要写原因）；withdraw 撤回报价 / decline 婉拒只限平台自营商品 */
export async function actAdminQuote(no: string, act: 'close' | 'withdraw' | 'decline', body: { reason?: string; quote_no?: string }): Promise<Record<string, any>> {
  return mkSend('post', `${MA}/quotes/${encodeURIComponent(no)}/${act}`, body);
}

/** 平台给自营商品报价（MS2 adminQuote，body 同伙伴报价 QUOTE_RULES） */
export async function adminSendQuote(no: string, body: Q) {
  return mkSend<Record<string, any>>('post', `${MA}/quotes/${encodeURIComponent(no)}/quote`, body);
}

// ======================= 撮合制（MS2 Marketplace） =======================

/**
 * 撮合制：后端 GET marketplace 一次回 {onboardings[], switch_requests[]}（读不受开关限制，写受 feature:marketplace）。
 * 开关状态后端不单独给：enabled = null 表示未知，写操作被关时后端回 FEATURE_DISABLED。
 */
export async function fetchMarketplaceStatus(): Promise<{ enabled?: boolean | null; billing_enabled?: boolean | null; [k: string]: any }> {
  const r = await mkGet<Record<string, any>>(`${MA}/marketplace`);
  return { enabled: r?.enabled ?? null, billing_enabled: r?.billing_enabled ?? null };
}

/** 伙伴进件（mkx_onboardings：subject_id、entity_name、status SUBMITTED / APPROVED / REJECTED、channel_ref） */
export async function fetchMarketplaceOnboarding(_params?: Q): Promise<P<Record<string, any>>> {
  const r = await mkGet<Record<string, any>>(`${MA}/marketplace`);
  const items = (Array.isArray(r?.onboardings) ? r.onboardings : []).map((o: Record<string, any>) => ({
    ...o,
    partner_id: o.subject_id,
    partner_name: o.entity_name,
    psp_sub_merchant_id: o.channel_ref,
  }));
  return { items, total: items.length };
}

/** 商品切换申请（伙伴发起；mkx_switch_requests：request_no、from_mode → to_mode、status SUBMITTED / IN_REVIEW（双人中）/ APPROVED / REJECTED / WITHDRAWN） */
export async function fetchMarketplaceSwitches(_params?: Q): Promise<P<Record<string, any>>> {
  const r = await mkGet<Record<string, any>>(`${MA}/marketplace`);
  const items = (Array.isArray(r?.switch_requests) ? r.switch_requests : []).map((s: Record<string, any>) => ({
    ...s,
    from: s.from_mode,
    to: s.to_mode,
    dual_pending: s.status === 'IN_REVIEW',
  }));
  return { items, total: items.length };
}

/** 审进件：approve / reject，可回填通道进件号 channel_ref */
export async function reviewMarketplaceOnboarding(subjectId: number, decision: 'approve' | 'reject', body: { note?: string; channel_ref?: string } = {}) {
  return mkSend<Record<string, any>>('post', `${MA}/marketplace/onboardings/${subjectId}/review`, { decision, ...body });
}

/** 审切换申请：approve = 发起双人（MARKETPLACE_SWITCH，另一位管理员在双人队列批准后执行）；reject 直接驳回。平台不能代伙伴发起切换 */
export async function reviewMarketplaceSwitch(no: string, decision: 'approve' | 'reject', reason: string) {
  return mkSend<Record<string, any>>('post', `${MA}/marketplace/switch-requests/${encodeURIComponent(no)}/review`, { decision, reason });
}

/** 旧入口（平台直接发起切换）：后端只允许伙伴申请、平台审批 */
export async function requestMarketplaceSwitch(_body: Q): Promise<Record<string, any>> {
  return unsupported('结算模式切换由伙伴在「伙伴中心 → 撮合制」申请，平台在本页审批');
}

// ======================= 报表（MA Reports） =======================

export async function fetchReportOverview(params?: { from?: string; to?: string }): Promise<Record<string, any>> {
  return mkGet(`${MA}/reports/overview`, params);
}

export async function fetchReportFunnel(params?: { from?: string; to?: string; product_id?: number }) {
  return mkGet<{ from: string; to: string; stages: any[] }>(`${MA}/reports/funnel`, params);
}

/** 排行：dim product|partner|category，metric gmv|orders|refunds；每项 {key, label, value}（label MKI 补） */
export async function fetchReportRanking(params?: { from?: string; to?: string; dim?: string; metric?: string; limit?: number }) {
  return toMkList<Record<string, any>>(await mkGet(`${MA}/reports/ranking`, params));
}
