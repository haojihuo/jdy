import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';
import { MarketApiError } from './market';
import { fetchDesignableSystemApps } from './system-app';
import { fetchWorkbenchDelegations } from './partner-delegation';

/**
 * 应用市场 · 伙伴端接口（MF2；契约 product/15 §3、§8）。
 *
 *   /api/v1/market/partner/{sales, after-sales}/**                                           MA（已交付）
 *   /api/v1/market/partner/{sources, works, products, builds, versions, bundles, pricing,
 *                           reviews, hot-terms, stats}/**                                     MB（第 2 波并行，按 M3 §9.2 / M2 先写）
 *   /api/v1/market/partner/{service-orders, joint-bundles, quotes, promotions, apply, marketplace}/**  MS2（同上）
 *
 * 为什么裸 axios：market-service 统一回 {code, message, data}，code = 'OK' 才成功（MA Api::ok）；service/request 按 '0000' 判，不能用。
 * 本文件同时导出公共请求工具（MarketApiError / mkGet / mkSend / toMkPaged），market-admin.ts、market-settlement.ts 复用，
 * 页面局部需要临时接口时也用它们（不另造请求层）。伙伴身份只由网关的 X-Company-Id 推导（契约 §4.3），这里从不传伙伴 id。
 *
 * MKI 集成（2026-12-07）：已按 MB / MS2 / MA 实际路由与返回逐条对齐（以后端为准），页面只认 typings/market-partner.d.ts 的形状，
 * 字段差异全部在本文件 normalize。后端没有、也不该由前端拼的能力（伙伴自设促销、草稿预览、婉拒询价、打包对象清单、策展参与列表）
 * 抛 MarketApiError('NOT_SUPPORTED' | 'NOT_READY')，页面按「准备中」/ 文案提示处理，不白屏。对照表见 product/market-handoff/MKI.md。
 */

// MKI：错误类与企业端共用一个（market.ts），useMarketError / useSellerError 的 instanceof 只认这一个类
export { MarketApiError };

function headers(): Record<string, string> {
  const h: Record<string, string> = { Accept: 'application/json', 'Content-Type': 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) h.Authorization = Authorization;
  return h;
}

function unwrap<T>(body: unknown, status?: number): T {
  if (body && typeof body === 'object' && 'code' in body) {
    const env = body as Api.MarketPartner.Envelope<T>;
    if (env.code !== 'OK' && env.code !== 'ok' && env.code !== '0000') {
      throw new MarketApiError(String(env.code), env.message || '', env.data, status);
    }
    return env.data;
  }
  return body as T;
}

/** 失败回包（4xx/5xx 带 {code, data}）转成 MarketApiError，页面只认一种错误 */
function rethrow(e: unknown): never {
  if (axios.isAxiosError(e)) {
    const body = e.response?.data as Record<string, any> | undefined;
    if (body && typeof body.code === 'string') {
      throw new MarketApiError(body.code, typeof body.message === 'string' ? body.message : '', body.data, e.response?.status);
    }
  }
  throw e;
}

export function mkUrl(path: string): string {
  return `${getServiceBaseURL()}/api/v1${path}`;
}

/** GET /api/v1{path} */
export async function mkGet<T>(path: string, params?: object): Promise<T> {
  try {
    const res = await axios.get(mkUrl(path), { headers: headers(), params });
    return unwrap<T>(res.data, res.status);
  } catch (e) {
    return rethrow(e);
  }
}

/** POST / PUT / DELETE /api/v1{path} */
export async function mkSend<T>(method: 'post' | 'put' | 'delete', path: string, body?: unknown): Promise<T> {
  try {
    const res =
      method === 'delete'
        ? await axios.delete(mkUrl(path), { headers: headers(), data: body })
        : await axios[method](mkUrl(path), body ?? {}, { headers: headers() });
    return unwrap<T>(res.data, res.status);
  } catch (e) {
    return rethrow(e);
  }
}

/** 列表回包可能是 {items,total}、{data,total}、Laravel 分页或直接数组 */
export function toMkPaged<T>(data: unknown): Api.MarketPartner.Paged<T> {
  if (Array.isArray(data)) return { items: data as T[], total: data.length };
  const obj = (data ?? {}) as Record<string, any>;
  const raw = obj.items ?? obj.data ?? obj.list ?? obj.rows;
  const items = Array.isArray(raw) ? (raw as T[]) : [];
  const total = Number(obj.total ?? obj.meta?.total ?? items.length);
  return { items, total: Number.isFinite(total) ? total : items.length, page: obj.page, per_page: obj.per_page };
}

export function toMkList<T>(data: unknown): T[] {
  return toMkPaged<T>(data).items;
}

/** 幂等键（结算抵销、推广位购买等写接口要求带） */
export function mkIdemKey(prefix = 'mf2'): string {
  const rnd = Math.random().toString(36).slice(2, 10);
  return `${prefix}-${Date.now().toString(36)}-${rnd}`;
}

type Q = Record<string, any>;
type P<T> = Api.MarketPartner.Paged<T>;
const MP = '/market/partner';

/** 后端确实没有的能力：前端不拼，直接给页面一个能识别的错误（handleSellerError 弹文案；isFeatureOff 认 NOT_READY 给占位） */
function notSupported(message: string): never {
  throw new MarketApiError('NOT_SUPPORTED', message, {}, 501);
}

function notReady(message: string): never {
  throw new MarketApiError('NOT_READY', message, {}, 404);
}

const toNum = (v: unknown): number | null => (v === null || v === undefined || v === '' ? null : Number(v));

// ======================= 概况 / 闸门 / 配额（MKI 补：GET partner/overview） =======================

let overviewCache: Promise<Api.MarketPartner.Overview> | null = null;

export async function fetchPartnerMarketOverview(): Promise<Api.MarketPartner.Overview> {
  const p = mkGet<Api.MarketPartner.Overview>(`${MP}/overview`);
  overviewCache = p.catch(() => ({}) as Api.MarketPartner.Overview);
  return p;
}

async function mySubjectId(): Promise<number> {
  const ov = await (overviewCache ?? fetchPartnerMarketOverview().catch(() => ({}) as Api.MarketPartner.Overview));
  return Number(ov?.subject_id ?? 0);
}

/**
 * 商品数据：MB stats 只有发现侧指标（星级、评价数、近 30 天安装、待回复、未答）；曝光 / 访问 / 成交漏斗后端还没有，页面显示 0。
 */
export async function fetchPartnerMarketStats(params?: Q): Promise<Record<string, any>> {
  const d = await mkGet<Record<string, any>>(`${MP}/stats`, params);
  const items = toMkList<Record<string, any>>(d).map((x) => ({ ...x, installs: x.installs_30d }));
  return { ...(d ?? {}), items };
}

/** 需求热词：后端给 heat（搜索企业数 × 3 + 搜索次数），页面按 count 画条 */
export async function fetchPartnerHotTerms(params?: Q): Promise<{ term: string; count: number; [k: string]: any }[]> {
  const list = toMkList<Record<string, any>>(await mkGet(`${MP}/hot-terms`, params ? { days: params.days } : undefined));
  const limit = Number(params?.limit ?? 0);
  const out = list.map((t) => ({ ...t, term: String(t.term), count: Number(t.count ?? t.heat ?? 0) }));
  return limit > 0 ? out.slice(0, limit) : out;
}

/** 企业端前台类目（MB Discovery，回 {items}） */
export async function fetchMarketFrontCategories(): Promise<Record<string, any>[]> {
  return toMkList(await mkGet('/market/categories'));
}

/** 伙伴可选的后台类目（主营类目白名单内）、前台类目与标签（MKI 补：GET partner/products/options） */
export async function fetchPartnerProductOptions(): Promise<{ categories?: Record<string, any>[]; tags?: Record<string, any>[]; [k: string]: any }> {
  return mkGet(`${MP}/products/options`);
}

// ======================= 作品来源 / 作品库 =======================

/**
 * 可打包来源：
 *   - 新建：本企业可设计的系统（system-apps/designable，source_type=own_system）+ 已登记的委托作品（MB sources.works → sandbox_work）；
 *   - 导入（type=delegation）：已完成的委托（W4 工作台列表，只读调用），导入后由 MB 登记成作品。
 */
export async function fetchPartnerSources(params?: Q): Promise<Api.MarketPartner.Source[]> {
  if (params?.type === 'delegation') {
    const d = await fetchWorkbenchDelegations({ tab: 'done', page_size: 100 });
    const rows = ((d as any)?.items ?? (d as any)?.list ?? []) as Record<string, any>[];
    return rows.map((x) => ({
      source_type: 'delegation_work',
      source_id: Number(x.id),
      name: String(x.raw?.title ?? x.customer_name ?? `委托 ${x.no ?? x.id}`) + (x.no ? `（${x.no}）` : ''),
      reuse_grant: (x.raw?.reuse_consent ?? x.reuse_consent ?? null) as string | null,
      updated_at: x.completed_at ?? null,
    }));
  }
  const [systems, mb] = await Promise.all([
    fetchDesignableSystemApps().catch(() => []),
    mkGet<{ works?: Record<string, any>[] }>(`${MP}/sources`),
  ]);
  const own: Api.MarketPartner.Source[] = systems.map((s) => ({ source_type: 'own_system', source_id: s.id, name: s.name, updated_at: s.updated_at ?? null }));
  const works: Api.MarketPartner.Source[] = (Array.isArray(mb?.works) ? mb.works : []).map((w) => ({
    source_type: 'sandbox_work',
    source_id: Number(w.id),
    name: String(w.title ?? `作品 ${w.id}`),
    reuse_grant: w.reuse_consent ?? null,
    consent_status: w.consent?.status ?? (w.package_hash ? 'PENDING' : 'NONE'),
    updated_at: w.created_at ?? null,
  }));
  return [...own, ...works];
}

const WORK_TYPES = ['APP_SYSTEM', 'TEMPLATE', 'AI_TOOL', 'ADDON'];

/** 作品库 = 本伙伴的包类商品（MB partner/products 带来源与最近打包）；委托来源的作品 id 在 work_id */
export async function fetchPartnerWorks(params?: Q): Promise<P<Api.MarketPartner.Work>> {
  const q: Q = { page: params?.page, per_page: params?.per_page, status: params?.product_status || params?.status || undefined, keyword: params?.keyword };
  const d = toMkPaged<Record<string, any>>(await mkGet(`${MP}/products`, q));
  const items = d.items
    .filter((p) => WORK_TYPES.includes(String(p.product_type)))
    .map((p) => ({
      ...p,
      id: Number(p.id),
      name: String(p.title ?? ''),
      source_type: String(p.source_type ?? 'own_system'),
      source_id: p.source_ref ?? null,
      work_id: p.source_type === 'sandbox_work' ? toNum(p.source_ref) : null,
      product_id: Number(p.id),
      product_code: p.code,
      product_status: p.status,
    })) as Api.MarketPartner.Work[];
  return { ...d, items };
}

export async function fetchPartnerWork(id: number): Promise<Api.MarketPartner.Work> {
  const w = await mkGet<Record<string, any>>(`${MP}/works/${id}`);
  return { ...w, id: Number(w.id), name: String(w.title ?? ''), source_type: 'sandbox_work', source_id: w.id } as Api.MarketPartner.Work;
}

/**
 * 新建作品：MB 只为「委托作品」登记作品行；自有系统 / 已登记作品直接建商品草稿（来源写进商品 source_type / source_ref），
 * 这里回一个不带 product_id 的作品，页面接着调 createPartnerProduct。
 */
export async function createPartnerWork(body: Q): Promise<Api.MarketPartner.Work> {
  return { id: toNum(body.source_id) ?? 0, name: String(body.name ?? ''), source_type: String(body.source_type), source_id: body.source_id, product_id: null };
}

/** 从委托作品导入（C10）：POST partner/works {source_delegation_id, title} */
export async function importDelegationWork(body: { delegation_work_id: number; name?: string }): Promise<Api.MarketPartner.Work> {
  const w = await mkSend<Record<string, any>>('post', `${MP}/works`, { source_delegation_id: body.delegation_work_id, title: body.name });
  return { ...w, id: Number(w.id), name: String(w.title ?? body.name ?? ''), source_type: 'sandbox_work', source_id: Number(w.id), product_id: null };
}

/** 重新请求客户同意（包哈希变化后，MZ8）：POST partner/works/{作品 id}/consent-requests */
export async function requestWorkConsent(workId: number): Promise<Record<string, any>> {
  return mkSend('post', `${MP}/works/${workId}/consent-requests`);
}

// ======================= 商品（MB Listing） =======================

export async function fetchPartnerProducts(params?: Q): Promise<P<Api.MarketPartner.Product>> {
  return toMkPaged(await mkGet(`${MP}/products`, params));
}

export async function fetchPartnerProduct(id: number): Promise<Api.MarketPartner.Product> {
  return mkGet(`${MP}/products/${id}`);
}

/** 建商品草稿：来源 id 写 source_ref；委托导入的作品按 sandbox_work + 作品 id */
export async function createPartnerProduct(body: Q): Promise<Api.MarketPartner.Product> {
  const { source_id: sourceId, work_id: workId, listing_role_id: _role, ...rest } = body;
  let sourceType = rest.source_type as string | undefined;
  let sourceRef = sourceId !== undefined && sourceId !== null ? String(sourceId) : undefined;
  if (sourceType === 'delegation_work') {
    sourceType = 'sandbox_work';
    sourceRef = workId ? String(workId) : sourceRef;
  }
  if (sourceType === 'ai_tool') sourceType = 'own_system';
  return mkSend('post', `${MP}/products`, { ...rest, source_type: sourceType, source_ref: sourceRef });
}

export async function updatePartnerProduct(id: number, body: Q): Promise<Api.MarketPartner.Product> {
  return mkSend('put', `${MP}/products/${id}`, body);
}

/** 上架 / 下架：ON_SALE → publish，OFF_SHELF → unpublish */
export async function changePartnerProductStatus(id: number, body: { to: string; reason?: string }): Promise<Api.MarketPartner.Product> {
  if (body.to === 'OFF_SHELF') return mkSend('post', `${MP}/products/${id}/unpublish`);
  return mkSend('post', `${MP}/products/${id}/publish`);
}

/** 限时上下架：待上架 / 已下架的走 publish（带时间 = 定时上架）；在售的只改 on_sale_to（PUT 资料） */
export async function schedulePartnerProduct(id: number, body: { on_sale_from?: string | null; on_sale_to?: string | null }) {
  const p = await fetchPartnerProduct(id);
  if (['APPROVED', 'OFF_SHELF'].includes(String(p.status))) {
    return mkSend<Api.MarketPartner.Product>('post', `${MP}/products/${id}/publish`, body);
  }
  return mkSend<Api.MarketPartner.Product>('put', `${MP}/products/${id}`, body);
}

/** 派生新商品（M2 §2.1）：新建草稿，来源 derived + 源商品 id */
export async function derivePartnerProduct(id: number, body: { title: string; note?: string }): Promise<Api.MarketPartner.Product> {
  const p = await fetchPartnerProduct(id);
  return mkSend('post', `${MP}/products`, {
    product_type: p.product_type,
    template_subtype: p.template_subtype ?? undefined,
    title: body.title,
    subtitle: p.subtitle ?? undefined,
    back_category_id: p.back_category_id ?? undefined,
    source_type: 'derived',
    source_ref: String(id),
  });
}

/** 草稿预览：后端没有预览链接（企业端详情只给在售商品） */
export async function previewPartnerProduct(_id: number): Promise<{ url: string; expires_at?: string }> {
  return notSupported('草稿预览暂未开放：可在提审通过后到企业端应用市场查看');
}

/** 新增 / 改规格：后端回整个商品详情，这里取出对应规格 */
export async function savePartnerSku(productId: number, body: Q, skuId?: number): Promise<Api.MarketPartner.Sku> {
  const p = skuId
    ? await mkSend<Api.MarketPartner.Product>('put', `${MP}/products/${productId}/skus/${skuId}`, body)
    : await mkSend<Api.MarketPartner.Product>('post', `${MP}/products/${productId}/skus`, body);
  const skus = Array.isArray(p?.skus) ? p.skus : [];
  return (skuId ? skus.find((x) => Number(x.id) === Number(skuId)) : [...skus].sort((a, b) => Number(b.id) - Number(a.id))[0]) ?? ({} as Api.MarketPartner.Sku);
}

/** 伙伴自设促销：后端只有平台限时折扣活动（MA Promo），伙伴侧没有排期接口 */
export async function savePartnerPromo(_productId: number, _body: Q): Promise<Api.MarketPartner.Promo> {
  return notSupported('伙伴自设促销暂未开放：限时折扣由平台活动统一排期，可联系平台运营报名');
}

export async function endPartnerPromo(_productId: number, _promoId: number): Promise<Api.MarketPartner.Promo> {
  return notSupported('伙伴自设促销暂未开放');
}

// ======================= 打包 / 报告 / 版本 / 提审 =======================

const BUILD_STATUS_MAP: Record<string, string> = { REQUESTED: 'QUEUED' };

function normBuild(b: Record<string, any>): Api.MarketPartner.Build {
  return { ...b, id: Number(b.id), status: BUILD_STATUS_MAP[String(b.status)] ?? String(b.status ?? 'QUEUED') } as Api.MarketPartner.Build;
}

/**
 * 打包：MB 打包即建版本（版本号、更新日志在打包前填），自有系统来源的 system_id 后端从商品来源取。
 * 回 {build_id, version_id}。对象勾选 / 外链声明：后端按整个来源导出；roles 带成员映射 [{key, name, members: 成员 id[]}]（ME：不带成员会触发 G1 UNMAPPED_MEMBER）。
 */
export async function buildPartnerProduct(productId: number, body: Q): Promise<{ build_id: number; [k: string]: any }> {
  // 角色归并：members 是本企业成员 id（installer package_export 的 roles[].members）；merge_to 同名的合成一个角色、成员取并集
  let roles: { key: string; name: string; members: number[] }[] | undefined;
  if (Array.isArray(body.roles)) {
    const byKey = new Map<string, { key: string; name: string; members: number[] }>();
    for (const r of body.roles as Q[]) {
      const key = String(r.merge_to || r.key);
      const cur = byKey.get(key) ?? { key, name: String(r.name || key), members: [] };
      for (const m of Array.isArray(r.members) ? r.members : []) {
        const id = Number(m);
        if (Number.isInteger(id) && id > 0 && !cur.members.includes(id)) cur.members.push(id);
      }
      byKey.set(key, cur);
    }
    roles = [...byKey.values()];
  }
  const b = await mkSend<Record<string, any>>('post', `${MP}/products/${productId}/build`, {
    version: body.version,
    changelog: body.changelog,
    edition: body.edition || undefined,
    system_id: body.system_id ?? undefined,
    anchor: body.anchor ?? undefined,
    roles,
  });
  return { ...normBuild(b), build_id: Number(b.id) };
}

/** 打包前的对象清单：MB 没有（按整个来源导出），向导按「整系统默认」走 */
export async function fetchPartnerBuildScope(_productId: number, _params?: Q): Promise<Record<string, any>> {
  return notReady('对象清单暂不可用');
}

/** 打包进度与报告：reports{G1..G4, export} 为逐条明细（MKI 补），report 为 build.done 计数 */
export async function fetchPartnerBuild(buildId: number): Promise<Api.MarketPartner.Build> {
  return normBuild(await mkGet<Record<string, any>>(`${MP}/builds/${buildId}`));
}

export async function fetchPartnerBuilds(_params?: Q): Promise<P<Api.MarketPartner.Build>> {
  return notSupported('打包记录请在作品库按商品查看');
}

const STAGE_ORDER = ['MACHINE_REVIEW', 'SMOKE_INSTALL', 'UPGRADE_DRILL', 'MANUAL_REVIEW', 'SIGNING'];
const STAGE_NAMES: Record<string, string> = {
  MACHINE_REVIEW: '机审',
  SMOKE_INSTALL: '试装',
  UPGRADE_DRILL: '升级演练',
  MANUAL_REVIEW: '人审',
  SIGNING: '签名',
};

/** 审核单（ReviewPipeline::shape）→ 各阶段进度条 */
function stagesOf(rv: Record<string, any> | null | undefined): Api.MarketPartner.ReviewStage[] | null {
  if (!rv) return null;
  const cur = STAGE_ORDER.indexOf(String(rv.stage));
  const st = String(rv.status ?? '');
  const done = ['RELEASED', 'APPROVED'].includes(st);
  const failed = ['REJECTED', 'SIGN_FAILED'].includes(st);
  return STAGE_ORDER.map((key, i) => ({
    key,
    name: STAGE_NAMES[key],
    status: done || i < cur ? 'PASSED' : i === cur ? (failed ? 'FAILED' : 'RUNNING') : 'PENDING',
    issues: i === cur && failed && Array.isArray(rv.locate) ? rv.locate : null,
  }));
}

/** 版本列表 = 商品详情里的 versions；最近一张审核单挂到它的版本上（阶段、驳回原因与定位、大小版本） */
export async function fetchPartnerVersions(productId: number): Promise<Api.MarketPartner.Version[]> {
  const p = await fetchPartnerProduct(productId);
  const rv = (p.review ?? null) as Record<string, any> | null;
  return (Array.isArray(p.versions) ? p.versions : []).map((v) => {
    const mine = rv && Number(rv.version_id) === Number(v.id) ? rv : null;
    return {
      ...v,
      id: Number(v.id),
      is_major: mine ? mine.level === 'MAJOR' : (v.is_major ?? null),
      diff_score: mine?.diff_score ?? null,
      stages: stagesOf(mine),
      reject_reason: mine && mine.status === 'REJECTED' ? (mine.reason ?? null) : null,
      reject_locate: mine && mine.status === 'REJECTED' && Array.isArray(mine.locate) ? mine.locate : null,
    } as Api.MarketPartner.Version;
  });
}

export async function fetchPartnerVersion(_productId: number, versionId: number): Promise<Api.MarketPartner.Version> {
  return mkGet(`${MP}/versions/${versionId}`);
}

/** 「建版本」：MB 打包时已建好版本，这里按打包记录取回版本（版本号以打包时填的为准） */
export async function createPartnerVersion(productId: number, body: Q): Promise<Api.MarketPartner.Version> {
  const b = await fetchPartnerBuild(Number(body.build_id));
  if (!b.version_id) return notSupported('这次打包没有生成版本，请重新打包');
  return fetchPartnerVersion(productId, Number(b.version_id));
}

/** 提审：POST partner/products/{id}/submit {version_id}（机审 → 试装 → 人审） */
export async function submitPartnerVersion(productId: number, versionId: number): Promise<Api.MarketPartner.Version> {
  return mkSend('post', `${MP}/products/${productId}/submit`, { version_id: versionId });
}

/** 撤回审核：按商品撤回进行中的审核单 */
export async function withdrawPartnerVersion(productId: number, _versionId: number): Promise<Api.MarketPartner.Version> {
  return mkSend('post', `${MP}/products/${productId}/withdraw`);
}

/** 与上一个过审版本的差异：MB 回结构指纹的增删（表单 / 字段名），转成 TenantDiff 的扁平树；节点明细没有 */
export async function fetchPartnerVersionDiff(productId: number, versionId: number, params?: Q): Promise<Record<string, any>> {
  if (params?.node) return {};
  const v = await fetchPartnerVersion(productId, versionId);
  const d = (v.diff ?? null) as { against?: string; added?: string[]; removed?: string[]; diff_score?: number } | null;
  const node = (s: string, op: 'added' | 'removed') => {
    const [a, b] = s.split('|');
    const isForm = a === 'form';
    return { key: `${op}:${s}`, type: isForm ? 'form' : 'field', name: isForm ? b : `${a}（${b}）`, op };
  };
  const tree = d ? [...(d.added ?? []).map((s) => node(s, 'added')), ...(d.removed ?? []).map((s) => node(s, 'removed'))] : [];
  return {
    tree,
    summary: { added: d?.added?.length ?? 0, modified: 0, removed: d?.removed?.length ?? 0 },
    against: d?.against ?? null,
    diff_score: d?.diff_score ?? null,
  };
}

/** 小 / 大版本预估：版本详情的 diff_score（< 15% 为小版本，契约 VersionDiff::MINOR_MAX）；首个版本一律大版本 */
export async function estimatePartnerVersion(productId: number, body: { build_id: number }): Promise<Record<string, any>> {
  const b = await fetchPartnerBuild(body.build_id);
  if (!b.version_id) return {};
  const v = await fetchPartnerVersion(productId, Number(b.version_id));
  const score = (v.diff as any)?.diff_score;
  if (score === undefined || score === null) return { is_major: true, reason: '首个版本走全流程审核' };
  return { is_major: Number(score) >= 0.15, diff_score: Number(score), reason: `对比 ${(v.diff as any)?.against ?? '上一版'}` };
}

// ======================= 组合（MB 同伙伴组合；MS2 联合组合） =======================

/** 同伙伴组合列表：partner/products?product_type=BUNDLE&bundle_kind=…，逐个补子项（列表不带） */
export async function fetchPartnerBundles(params?: Q): Promise<P<Api.MarketPartner.Product>> {
  const d = toMkPaged<Api.MarketPartner.Product>(
    await mkGet(`${MP}/products`, { product_type: 'BUNDLE', bundle_kind: params?.kind, page: params?.page, per_page: params?.per_page }),
  );
  const items = await Promise.all(d.items.map((p) => fetchPartnerProduct(Number(p.id)).catch(() => p)));
  return { ...d, items };
}

/** 同伙伴组合：新建走 POST partner/bundles；修改 = 改资料 + 换子项 + 改组合价（三个口） */
export async function savePartnerBundle(body: Q, id?: number): Promise<Api.MarketPartner.Product> {
  if (!id) return mkSend('post', `${MP}/bundles`, body);
  await updatePartnerProduct(id, { title: body.title, subtitle: body.subtitle });
  let p = await mkSend<Api.MarketPartner.Product>('put', `${MP}/products/${id}/bundle-items`, { items: body.items });
  const sku = (p.skus ?? [])[0];
  if (body.price_cents !== undefined && body.price_cents !== null) {
    p = sku
      ? await mkSend<Api.MarketPartner.Product>('put', `${MP}/products/${id}/skus/${sku.id}`, { list_price_cents: body.price_cents })
      : await mkSend<Api.MarketPartner.Product>('post', `${MP}/products/${id}/skus`, { name: '组合', pricing_mode: 'ONE_TIME', list_price_cents: body.price_cents });
  }
  return p;
}

/** 组合硬线试算：走定价校验（bundle 段 = BundleAllocator 三条硬线 + 折扣上限） */
export async function checkPartnerBundle(body: Q): Promise<Api.MarketPartner.BundleCheck> {
  const items = (Array.isArray(body.items) ? body.items : []).map((i: Q) => ({ sku_id: i.child_sku_id ?? i.sku_id, qty: i.qty ?? 1 }));
  const d = await mkSend<Record<string, any>>('post', `${MP}/pricing/validate`, {
    product_id: body.id || undefined,
    product_type: 'BUNDLE',
    bundle_kind: body.bundle_kind ?? 'SAME_OWNER',
    sku: { pricing_mode: 'ONE_TIME', price_cents: body.price_cents ?? 0 },
    bundle: { items, price_cents: body.price_cents ?? 0 },
  });
  const errors = (Array.isArray(d?.errors) ? d.errors : []).map((e: Q) => ({ ...e, code: String(e.code ?? ''), msg: e.msg ?? e.message }));
  const alloc = d?.alloc as Record<string, any> | null | undefined;
  return {
    ...d,
    ok: Boolean(d?.ok),
    errors,
    max_discount_pct: d?.allowed?.bundle_discount_max_pct ?? undefined,
    allocations: Array.isArray(alloc) ? alloc : Array.isArray(alloc?.items) ? alloc.items : [],
  };
}

/** 参与平台策展的组合列表：后端没有伙伴侧查询口（策展组合由平台在商品管理里建），页面给占位 */
export async function fetchCuratedParticipation(_params?: Q): Promise<P<Record<string, any>>> {
  return notReady('策展组合参与列表暂未开放');
}

/** 联合协议（mkj_agreements + mkj_parties）→ 页面形状：按伙伴汇总各方份额与同意 */
function normJoint(a: Record<string, any>, me: number): Api.MarketPartner.JointBundle {
  const rows = (Array.isArray(a.parties) ? a.parties : []) as Record<string, any>[];
  const by = new Map<number, Record<string, any>>();
  rows.forEach((x) => {
    const pid = Number(x.partner_subject_id);
    const g = by.get(pid) ?? { partner_id: pid, share_bp: 0, min_net_cents: 0, child_product_ids: [], children: [], consents: [] };
    g.share_bp += Number(x.share_bp ?? 0);
    g.min_net_cents += Number(x.min_net_cents ?? 0);
    g.child_product_ids.push(Number(x.child_product_id));
    g.children.push({ child_product_id: Number(x.child_product_id), child_sku_id: 0, title: x.child_title ?? undefined });
    g.consents.push(x.consent === 'AGREED' ? (x.consent_at ?? 'AGREED') : null);
    by.set(pid, g);
  });
  const parties = [...by.values()].map((g) => ({
    ...g,
    partner_name: g.partner_id === me ? '我方' : undefined,
    consent_at: g.consents.every(Boolean) ? (g.consents[0] as string) : null,
  })) as Api.MarketPartner.JointBundle['parties'];
  return {
    ...a,
    id: Number(a.id),
    no: String(a.agreement_no ?? ''),
    title: String(a.title ?? a.agreement_no ?? ''),
    version: Number(a.revision ?? 1),
    bundle_price_cents: a.price_cents ? Number(a.price_cents) : null,
    initiator_partner_id: Number(a.lead_partner_id),
    is_initiator: Number(a.lead_partner_id) === me,
    paused_until: a.pause_until ?? null,
    status: String(a.status),
    parties,
  } as Api.MarketPartner.JointBundle;
}

/** 联合组合：scope=mine 我牵头的 / invited 我参与的（后端一次回全部，这里按牵头方分） */
export async function fetchJointBundles(params?: Q): Promise<P<Api.MarketPartner.JointBundle>> {
  const [me, raw] = await Promise.all([
    mySubjectId(),
    mkGet(`${MP}/joint-bundles`, { status: params?.status, page: params?.page, per_page: params?.per_page }),
  ]);
  const d = toMkPaged<Record<string, any>>(raw);
  let items = d.items.map((a) => normJoint(a, me));
  if (params?.scope === 'mine') items = items.filter((j) => j.is_initiator);
  if (params?.scope === 'invited') items = items.filter((j) => !j.is_initiator);
  return { ...d, items, total: params?.scope ? items.length : d.total };
}

export async function fetchJointBundle(no: string | number): Promise<Api.MarketPartner.JointBundle> {
  const [me, a] = await Promise.all([mySubjectId(), mkGet<Record<string, any>>(`${MP}/joint-bundles/${encodeURIComponent(String(no))}`)]);
  return normJoint(a, me);
}

/**
 * 发起联合组合（草稿）：先建 JOINT 组合商品（子项 = 我方商品 + 对方商品编号，规格取各自第一个公开规格），
 * 再按子项写协议份额：我方份额平分到我方各子项（尾差给第一项），对方每个商品一行。
 * body：{title, bundle_price_cents, my_child_product_ids[], my_share_bp, invitees[{product_id, share_bp}]}
 */
export async function saveJointBundle(body: Q, _id?: number): Promise<Api.MarketPartner.JointBundle> {
  const mine = (body.my_child_product_ids ?? []).map(Number) as number[];
  const invitees = (body.invitees ?? []) as { product_id: number; share_bp: number }[];
  const product = await mkSend<Api.MarketPartner.Product>('post', `${MP}/bundles`, {
    title: body.title,
    bundle_kind: 'JOINT',
    price_cents: body.bundle_price_cents,
    items: [...mine, ...invitees.map((i) => Number(i.product_id))].map((id) => ({ child_product_id: id })),
  });
  const myTotal = Number(body.my_share_bp ?? 0);
  const each = mine.length ? Math.floor(myTotal / mine.length) : 0;
  const parties = [
    ...mine.map((id, i) => ({ child_product_id: id, share_bp: i === 0 ? myTotal - each * (mine.length - 1) : each })),
    ...invitees.map((i) => ({ child_product_id: Number(i.product_id), share_bp: Number(i.share_bp) })),
  ];
  const a = await mkSend<Record<string, any>>('post', `${MP}/joint-bundles`, { bundle_product_id: product.id, parties });
  return normJoint(a, await mySubjectId());
}

/**
 * 协议动作：consent → agree、reject → decline、exit；
 * submit：草稿 / 被拒 → 发起各方同意（MS2 submit，牵头方自动同意）；协议已生效 → 组合商品提审（MB products/{id}/submit）。
 */
export async function actJointBundle(j: Api.MarketPartner.JointBundle, act: 'consent' | 'reject' | 'exit' | 'submit' | 'invite', body?: Q) {
  const no = encodeURIComponent(String(j.no ?? ''));
  const reason = body?.reason as string | undefined;
  if (act === 'invite') return notSupported('邀请方在协议里按子项确定，改动请重新保存草稿');
  if (act === 'submit' && j.status === 'ACTIVE') {
    await mkSend('post', `${MP}/products/${j.bundle_product_id}/submit`);
    return fetchJointBundle(String(j.no));
  }
  const map: Record<string, string> = { consent: 'agree', reject: 'decline', exit: 'exit', submit: 'submit' };
  const a = await mkSend<Record<string, any>>('post', `${MP}/joint-bundles/${no}/${map[act]}`, { reason, note: reason });
  return normJoint(a, await mySubjectId());
}

// ======================= 定价助手（MB Pricing） =======================

export async function validatePartnerPricing(body: Api.MarketPartner.PricingValidateReq): Promise<Api.MarketPartner.PricingValidateResp> {
  const { category_id: cat, ...rest } = body as Api.MarketPartner.PricingValidateReq & { category_id?: number | null };
  const d = await mkSend<Api.MarketPartner.PricingValidateResp>('post', `${MP}/pricing/validate`, {
    ...rest,
    category_ids: cat ? [cat] : (rest as Q).category_ids,
  });
  const fix = (list: unknown) =>
    (Array.isArray(list) ? list : []).map((e: Q) => ({ ...e, code: String(e.code ?? ''), msg: e.msg ?? e.message }) as Api.MarketPartner.PricingIssue);
  return { ...d, errors: fix(d?.errors), warnings: fix(d?.warnings), allowed: d?.allowed ?? {} };
}

/** 对我生效的规则：后端回 {items: trace + name/group/layer_name, fee} */
export async function fetchPartnerPolicy(params?: Q): Promise<{ fields: Api.MarketPartner.PolicyField[]; notices?: any[]; [k: string]: any }> {
  const d = await mkGet<any>(`${MP}/pricing/policy`, params);
  const list = (Array.isArray(d?.fields) ? d.fields : toMkList<Record<string, any>>(d)) as Record<string, any>[];
  return { ...(d ?? {}), fields: list.map((f) => ({ ...f, label: f.label ?? f.name, layer: f.layer_name ?? f.layer })) as Api.MarketPartner.PolicyField[] };
}

/** 商品第一个公开规格 + 定价校验 → 建议价（价格待调整、一键调价共用） */
async function suggestFor(productId: number, skuId?: number | null) {
  const p = await fetchPartnerProduct(productId);
  const skus = (p.skus ?? []).filter((s) => !s.private_company_id);
  const sku = (skuId ? skus.find((s) => Number(s.id) === Number(skuId)) : null) ?? skus.find((s) => Number(s.list_price_cents) > 0) ?? skus[0];
  if (!sku) return { product: p, sku: null, check: null };
  const check = await validatePartnerPricing({
    product_id: productId,
    sku: { sku_id: sku.id, pricing_mode: String(sku.pricing_mode), price_cents: Number(sku.list_price_cents) },
  });
  return { product: p, sku, check };
}

/** 价格待调整：后端按商品给越界原因与宽限截止；这里补规格与建议价（每个商品一次校验） */
export async function fetchPartnerNeedsAdjust(): Promise<Record<string, any>[]> {
  const rows = toMkList<Record<string, any>>(await mkGet(`${MP}/pricing/needs-adjust`));
  return Promise.all(
    rows.map(async (r) => {
      const errs = (Array.isArray(r.errors) ? r.errors : []) as Q[];
      const base = { ...r, product_title: r.title, reason: errs.map((e) => e.message ?? e.msg).filter(Boolean).join('；') || null, deadline: r.deadline_at };
      try {
        const { sku, check } = await suggestFor(Number(r.product_id), errs[0]?.sku_id);
        return {
          ...base,
          sku_id: sku?.id ?? null,
          sku_name: sku?.name ?? null,
          pricing_mode: sku?.pricing_mode,
          price_cents: sku?.list_price_cents,
          suggested_cents: check?.allowed?.suggested_cents ?? null,
        };
      } catch {
        return base;
      }
    }),
  );
}

/** 一键按建议价调整：校验拿建议价 → 改规格标价（改价仍过服务端规则与改价额度） */
export async function applySuggestedPrice(body: { product_id: number; sku_id: number }): Promise<Record<string, any>> {
  const { sku, check } = await suggestFor(body.product_id, body.sku_id || null);
  const cents = check?.allowed?.suggested_cents;
  if (!sku || cents === null || cents === undefined) return notSupported('当前规则没有建议价，请手动改价');
  return savePartnerSku(body.product_id, { list_price_cents: cents }, Number(sku.id));
}

/** 改价额度（MKI 补：GET partner/pricing/change-quota） */
export async function fetchPartnerChangeQuota(params?: Q): Promise<Record<string, any>> {
  return mkGet(`${MP}/pricing/change-quota`, params);
}

/** 同类参考（P25/P50/P75，不显示具体对手）；后端不给样本数与分布 */
export async function fetchPartnerPriceReference(params: Q): Promise<Api.MarketPartner.PriceReference> {
  const d = await mkGet<Record<string, any>>(`${MP}/pricing/reference`, params);
  return { ...d, sample_size: Number(d?.sample_size ?? (d?.p50_cents ? NaN : 0)), buckets: Array.isArray(d?.buckets) ? d.buckets : [] } as Api.MarketPartner.PriceReference;
}

// ======================= 评价与问答（MB Discovery） =======================

let titleCache: Promise<Map<number, string>> | null = null;

function productTitles(): Promise<Map<number, string>> {
  titleCache ??= mkGet(`${MP}/products`, { per_page: 100 })
    .then((d) => new Map(toMkList<Record<string, any>>(d).map((p) => [Number(p.id), String(p.title)])))
    .catch(() => new Map());
  return titleCache;
}

/** 评价：status=unreplied → 只看待回复；low → 本页 ≤ 2 星；其他状态后端不分 */
export async function fetchPartnerReviews(params?: Q): Promise<P<Api.MarketPartner.Review>> {
  const st = params?.status;
  const [titles, raw] = await Promise.all([
    productTitles(),
    mkGet(`${MP}/reviews`, { product_id: params?.product_id, page: params?.page, per_page: params?.per_page, unreplied: st === 'unreplied' ? 1 : undefined }),
  ]);
  const d = toMkPaged<Record<string, any>>(raw);
  let items = d.items.map((r) => ({
    ...r,
    id: Number(r.id),
    product_id: Number(r.product_id),
    product_title: titles.get(Number(r.product_id)),
    rating: Number(r.stars ?? r.rating ?? 0),
    append: r.append_content ?? null,
    append_reply: null,
    hidden: r.status !== 'PUBLISHED',
  })) as Api.MarketPartner.Review[];
  if (st === 'low') items = items.filter((r) => r.rating <= 2);
  if (st === 'append_unreplied') items = items.filter((r) => r.append);
  return { ...d, items };
}

export async function replyPartnerReview(id: number, body: { content: string }) {
  return mkSend<Api.MarketPartner.Review>('post', `${MP}/reviews/${id}/reply`, body);
}

/** 申诉 = 举报评价（平台裁定）：reason 走 OTHER，申诉理由与证据写进 detail */
export async function appealPartnerReview(id: number, body: { reason: string; evidence?: string[] }) {
  const detail = [body.reason, ...(body.evidence ?? [])].filter(Boolean).join('\n').slice(0, 1000);
  return mkSend<Api.MarketPartner.Review>('post', `${MP}/reviews/${id}/report`, { reason: 'OTHER', detail });
}

/** 我商品下的问答（MKI 补：GET partner/questions，status=unanswered|answered） */
export async function fetchPartnerQuestions(params?: Q): Promise<P<Api.MarketPartner.Question>> {
  return toMkPaged(await mkGet(`${MP}/questions`, params));
}

/** 回答：企业端问答口（主人身份后端判，开关 qa 关时 403） */
export async function answerPartnerQuestion(id: number, body: { content: string }) {
  return mkSend<Api.MarketPartner.Question>('post', `/market/qa/${id}/answers`, body);
}

// ======================= 销售订单 / 售后（MA） =======================

export async function fetchPartnerSales(params?: Q): Promise<P<Api.MarketPartner.SaleLine>> {
  return toMkPaged(await mkGet(`${MP}/sales`, params));
}

export async function fetchPartnerSale(no: string): Promise<{ order_no: string; lines: Api.MarketPartner.SaleLine[]; [k: string]: any }> {
  return mkGet(`${MP}/sales/${encodeURIComponent(no)}`);
}

/** 服务端的 kind 是给旧页面看的写法，真正的类型在 kind_code；这里换好，页面只看 kind */
const realKind = <T extends { kind?: any; kind_code?: any }>(r: T): T => ({ ...r, kind: r.kind_code ?? r.kind });

export async function fetchPartnerAfterSales(params?: Q): Promise<P<Api.MarketPartner.AfterSale>> {
  const d = toMkPaged<Api.MarketPartner.AfterSale>(await mkGet(`${MP}/after-sales`, params));
  return { ...d, items: d.items.map(realKind) };
}

export async function fetchPartnerAfterSale(id: number): Promise<Api.MarketPartner.AfterSale> {
  return realKind(await mkGet<Api.MarketPartner.AfterSale>(`${MP}/after-sales/${id}`));
}

/** agree 同意退款 / repair 承诺修复 / reject 不同意（买家可申请平台介入） */
export async function actPartnerAfterSale(id: number, act: 'agree' | 'repair' | 'reject', body?: { note?: string; evidence?: string[] }) {
  return mkSend<Record<string, any>>('post', `${MP}/after-sales/${id}/${act}`, body);
}

// ======================= 服务履约与里程碑（MS2 Service；按工单号 wo_no 寻址） =======================

function normService(w: Record<string, any>): Api.MarketPartner.ServiceOrder {
  const ms = (Array.isArray(w.milestones) ? w.milestones : []) as Record<string, any>[];
  return {
    ...w,
    id: Number(w.id),
    no: String(w.wo_no ?? ''),
    product_title: w.title ?? w.product_title,
    amount_cents: Number(w.pay_cents ?? 0),
    milestones: ms.map((m) => ({
      ...m,
      no: Number(m.no),
      name: String(m.name ?? ''),
      pct: m.pct_bp !== undefined ? Number(m.pct_bp) / 100 : (m.pct ?? null),
      amount_cents: Number(m.pay_cents ?? m.amount_cents ?? 0),
      status: String(m.status),
      note: m.deliverable?.note ?? null,
      attachments: m.deliverable?.files ?? [],
      man_days: m.mandays ?? null,
    })),
  } as unknown as Api.MarketPartner.ServiceOrder;
}

export async function fetchPartnerServiceOrders(params?: Q): Promise<P<Api.MarketPartner.ServiceOrder>> {
  const d = toMkPaged<Record<string, any>>(await mkGet(`${MP}/service-orders`, params));
  return { ...d, items: d.items.map(normService) };
}

export async function fetchPartnerServiceOrder(no: string | number): Promise<Api.MarketPartner.ServiceOrder> {
  return normService(await mkGet(`${MP}/service-orders/${encodeURIComponent(String(no))}`));
}

/** accept 接单（48h 内）/ decline 拒单（= reject，全额退款，要写原因）/ start 开始服务 */
export async function actPartnerServiceOrder(no: string | number, act: 'accept' | 'decline' | 'start', body?: Q) {
  const a = act === 'decline' ? 'reject' : act;
  return normService(await mkSend('post', `${MP}/service-orders/${encodeURIComponent(String(no))}/${a}`, body));
}

/** 申请终止（ratio_bp = 进行中阶段自己保留的比例，万分比）/ 答复终止 / 申请平台介入 */
export async function disputePartnerServiceOrder(no: string | number, act: 'terminate' | 'respond-terminate' | 'intervene', body: Q) {
  return normService(await mkSend('post', `${MP}/service-orders/${encodeURIComponent(String(no))}/${act}`, body));
}

/** 提交里程碑交付：{note, attachments?, man_days?} → {milestone_no, deliverable{note, files}, mandays} */
export async function submitPartnerMilestone(no: string | number, msNo: number, body: Q) {
  return normService(
    await mkSend('post', `${MP}/service-orders/${encodeURIComponent(String(no))}/submit`, {
      milestone_no: msNo,
      deliverable: { note: body.note, files: body.attachments ?? [] },
      mandays: body.man_days ?? undefined,
    }),
  );
}

// ======================= 询价报价（MS2 Quote；按需求单号 request_no 寻址） =======================

function normQuote(x: Record<string, any>): Api.MarketPartner.Quote {
  const quotes = (Array.isArray(x.quotes) ? x.quotes : []) as Record<string, any>[];
  const live = quotes.find((q) => ['SENT', 'ACCEPTED', 'ORDERED'].includes(String(q.status)));
  return {
    ...x,
    id: Number(x.id),
    no: String(x.request_no ?? ''),
    quote_no: String(x.request_no ?? ''),
    title: x.product_title ?? x.title,
    status: x.status === 'QUOTED' ? 'OFFERED' : String(x.status),
    live_quote_no: live?.status === 'SENT' ? String(live.quote_no) : null,
    buyer_label: x.company_id ? `企业 #${x.company_id}` : '接受报价后可见',
    offer_cents: live ? Number(live.price_cents) : (x.offer_cents ?? null),
    offer_note: live?.note ?? null,
    valid_until: live?.valid_until ?? x.offer_valid_until ?? null,
  } as Api.MarketPartner.Quote;
}

export async function fetchPartnerQuotes(params?: Q): Promise<P<Api.MarketPartner.Quote>> {
  const st = params?.status === 'OFFERED' ? 'QUOTED' : params?.status;
  const d = toMkPaged<Record<string, any>>(await mkGet(`${MP}/quotes`, { ...(params ?? {}), status: st }));
  return { ...d, items: d.items.map(normQuote) };
}

export async function fetchPartnerQuote(no: string | number): Promise<Api.MarketPartner.Quote> {
  return normQuote(await mkGet(`${MP}/quotes/${encodeURIComponent(String(no))}`));
}

/** 报价：{offer_cents, offer_note, valid_until, milestones?} → {price_cents, note, valid_days, milestones[{name,pct}]}；有效期 1～30 天 */
export async function offerPartnerQuote(no: string | number, body: Q) {
  const until = body.valid_until ? Date.parse(String(body.valid_until)) : NaN;
  const days = Number.isFinite(until) ? Math.min(30, Math.max(1, Math.ceil((until - Date.now()) / 86_400_000))) : undefined;
  await mkSend('post', `${MP}/quotes/${encodeURIComponent(String(no))}/quote`, {
    price_cents: body.offer_cents,
    note: body.offer_note || undefined,
    valid_days: days,
    milestones: Array.isArray(body.milestones) ? body.milestones.map((m: Q) => ({ name: m.name, pct: m.pct })) : undefined,
  });
  return fetchPartnerQuote(no);
}

/** 婉拒这个询价（原因买家会看到） */
export async function declinePartnerQuote(no: string | number, body: { reason: string }): Promise<Api.MarketPartner.Quote> {
  return normQuote(await mkSend('post', `${MP}/quotes/${encodeURIComponent(String(no))}/decline`, body));
}

/** 撤回已发出、还没被接受的报价 */
export async function withdrawPartnerQuote(no: string | number, quoteNo: string): Promise<Api.MarketPartner.Quote> {
  return normQuote(await mkSend('post', `${MP}/quotes/${encodeURIComponent(String(no))}/withdraw`, { quote_no: quoteNo }));
}

// ======================= 推广位（MS2 Promotion；按活动号 campaign_no 寻址） =======================

let slotCache: Api.MarketPartner.PromotionSlot[] = [];

export async function fetchPromotionSlots(): Promise<Api.MarketPartner.PromotionSlot[]> {
  const d = await mkGet<{ slots?: Record<string, any>[] }>(`${MP}/promotions/slots`);
  slotCache = (Array.isArray(d?.slots) ? d.slots : toMkList<Record<string, any>>(d)).map((s) => ({
    ...s,
    id: Number(s.id),
    code: String(s.code),
    name: String(s.name),
    position: s.placement ?? null,
    price_cents_per_day: Number(s.price_per_day_cents ?? 0),
    max_per_page: s.capacity ?? null,
  }));
  return slotCache;
}

function normPromo(c: Record<string, any>): Api.MarketPartner.Promotion {
  return {
    ...c,
    id: Number(c.id),
    no: String(c.campaign_no ?? ''),
    slot_code: slotCache.find((s) => Number(s.id) === Number(c.slot_id))?.code ?? String(c.placement ?? ''),
    from: c.start_date,
    to: c.end_date,
    order_no: c.billing_order_no ?? null,
    reject_reason: ['REJECTED', 'CANCELLED'].includes(String(c.status)) ? (c.review_note ?? null) : null,
  } as Api.MarketPartner.Promotion;
}

export async function fetchPartnerPromotions(params?: Q): Promise<P<Api.MarketPartner.Promotion>> {
  const d = toMkPaged<Record<string, any>>(await mkGet(`${MP}/promotions`, params));
  return { ...d, items: d.items.map(normPromo) };
}

/** 申请推广位：{slot_code, product_id, from, to} → {slot_id, product_id, start_date, days}；金额服务端算，回 billing 单号给收银台 */
export async function applyPartnerPromotion(body: Q): Promise<Record<string, any>> {
  if (!slotCache.length) await fetchPromotionSlots();
  const slot = slotCache.find((s) => s.code === body.slot_code);
  const from = Date.parse(String(body.from));
  const to = Date.parse(String(body.to));
  const days = Number.isFinite(from) && Number.isFinite(to) ? Math.round((to - from) / 86_400_000) + 1 : 0;
  const d = await mkSend<Record<string, any>>('post', `${MP}/promotions`, {
    slot_id: slot?.id,
    product_id: body.product_id,
    start_date: String(body.from).slice(0, 10),
    days,
  });
  return { ...normPromo(d?.campaign ?? {}), order_no: d?.billing_order_no ?? null, pay_path: d?.pay_path ?? null };
}

/** 取消：只有待付款的能取消（已付的要平台驳回退款） */
export async function cancelPartnerPromotion(no: string | number): Promise<Api.MarketPartner.Promotion> {
  return normPromo(await mkSend('post', `${MP}/promotions/${encodeURIComponent(String(no))}/cancel`));
}

// ======================= 自助申请上架（MS2 SelfApply） =======================

/** 我的申请：最近一张 + 是否已在白名单；资格条件取概况的 gates */
export async function fetchPartnerApplication(): Promise<Api.MarketPartner.Application> {
  const [d, ov] = await Promise.all([
    mkGet<{ whitelisted?: boolean; applications?: Record<string, any>[] } | null>(`${MP}/apply`),
    fetchPartnerMarketOverview().catch(() => null),
  ]);
  const a = (Array.isArray(d?.applications) ? d.applications[0] : null) ?? null;
  const gates = Array.isArray(ov?.gates) ? ov.gates : [];
  if (d?.whitelisted) return { ...(a ?? {}), status: 'WHITELISTED', gates };
  if (!a) return { status: 'NONE', gates };
  return {
    ...a,
    no: a.application_no,
    status: String(a.status),
    cases: (Array.isArray(a.samples) ? a.samples : []).map((x: string) => {
      const [title, ...rest] = String(x).split('：');
      return { title, desc: rest.join('：') };
    }),
    reject_reason: a.status === 'REJECTED' ? (a.review_note ?? null) : null,
    submitted_at: a.created_at ?? null,
    gates,
  };
}

/**
 * 提交申请：{contact_name, contact_phone, intro, product_types, cases[], category_names[]} → MS2 {…, samples[]}。
 * 后端没有草稿，也没有主营类目字段：主营类目写进介绍末尾，由平台审核时在白名单里设。
 */
export async function savePartnerApplication(body: Q, submit = false): Promise<Api.MarketPartner.Application> {
  if (!submit) return notSupported('申请不支持存草稿，请填完后直接提交');
  const cats = (Array.isArray(body.category_names) ? body.category_names : []).filter(Boolean);
  await mkSend('post', `${MP}/apply`, {
    contact_name: body.contact_name,
    contact_phone: body.contact_phone,
    intro: `${String(body.intro ?? '')}${cats.length ? `\n\n主营类目：${cats.join('、')}` : ''}`,
    product_types: body.product_types,
    samples: (Array.isArray(body.cases) ? body.cases : []).map((c: Q) => (c.desc ? `${c.title}：${c.desc}` : String(c.title))),
  });
  return fetchPartnerApplication();
}

// ======================= 撮合制（MS2 Marketplace，只读） =======================

export async function fetchPartnerMarketplace(): Promise<Record<string, any>> {
  return mkGet(`${MP}/marketplace`);
}
