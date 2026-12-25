import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/**
 * 企业官网 S3：企业端「官网」后台接口（契约 product/28 S3；接口口径 product/site-handoff/S1-接口.md §2、§8）。
 *
 * 网关 /api/v1/website/*（S1 WebsiteBridge）→ site-service。回包 `{code, message, data}`，也认裸 JSON。
 * 错误：422 SITE_INVALID（data.errors = [{path:"pages[0].sections[2].props.title", code, message}]）、
 *       403 FEATURE_NOT_IN_PLAN / SITE_ADMIN_ONLY、404 SITE_NOT_FOUND、409 SITE_REVISION_CONFLICT（data.revision）。
 *
 * ┌──────────────────────────────────────────────────────────────────────────────────────────────┐
 * │ 唯一切换点：WEBSITE_API_MODE。'live' = 真接口；'mock' = 前端内存假后端（views/website/components/  │
 * │ mock-backend.ts，localStorage 持久化，只用于 S1 未就绪时看页面）。临时在本机浏览器切：              │
 * │ localStorage.setItem('jdy2_website_api', 'mock') 后刷新。路径都在 WEBSITE_PATHS，改口径只改这里。   │
 * └──────────────────────────────────────────────────────────────────────────────────────────────┘
 */
export const WEBSITE_API_MODE: 'live' | 'mock' = 'live';

export const WEBSITE_PATHS = {
  site: '/site',
  siteConfig: '/site/config',
  siteSettings: '/site/settings',
  siteSlug: '/site/slug',
  slugCheck: '/slug-check',
  pages: '/pages',
  pagesOrder: '/pages-order',
  catalogSections: '/catalog/sections',
  catalogThemes: '/catalog/themes',
  preview: '/preview',
  publishCheck: '/publish/check',
  publish: '/publish',
  unpublish: '/unpublish',
  versions: '/versions',
  assets: '/assets',
  /** 平台素材库（product/50，只读）：/facets、/items、/items/{id}、/sets、/resolve?ids= */
  library: '/library',
  sources: '/sources',
  overview: '/overview',
  stats: '/stats',
  /** S4 区块文案改写（site-service routes/site-ai.php，前缀 v1/website/ai；以 S4 交接单为准） */
  aiRewrite: '/ai/rewrite',
} as const;

// ---------------------------------------------------------------------------------------------- 配置（S1-接口 §2）

export interface BrandConfig {
  name: string;
  /** 图片引用：asset:<id> / static:<路径> / https://… */
  logo: string;
  primary: string;
  accent: string;
  font: string;
}

export interface NavItem {
  title: string;
  /** page:<key>、page:<key>#<区块id>、#<区块id>、http(s)://… */
  link: string;
  children?: NavItem[];
}

/** 站点级区块（header = navbar、footer = footer），无 id / source */
export interface SiteSectionRef {
  type: string;
  variant: string;
  props: Record<string, unknown>;
}

export interface SiteInfoConfig {
  company: string;
  address: string;
  phone: string;
  email: string;
  /** ICP 备案号（发布时必填） */
  icp: string;
  police: string;
  wechat_qr: string;
  lat?: number | null;
  lng?: number | null;
  copyright: string;
}

export interface SeoConfig {
  title: string;
  keywords: string;
  description: string;
}

export type AnalyticsProvider = 'baidu' | '51la';

export interface AnalyticsConfig {
  provider: AnalyticsProvider;
  id: string;
}

export type LeadMapKey = 'name' | 'phone' | 'company' | 'email' | 'need' | 'message' | 'source';

export interface LeadFormConfig {
  system_id: number;
  column_id: number;
  /** 留言字段 → 表单字段 id */
  map: Partial<Record<LeadMapKey, string>>;
  daily_limit?: number;
}

export type SourceOp = 'eq' | 'ne' | 'in' | 'contains' | 'gt' | 'gte' | 'lt' | 'lte' | 'empty' | 'not_empty';

export interface SourceFilter {
  field: string;
  op: SourceOp;
  value?: string | number | boolean | (string | number)[] | null;
}

/** 区块内容源（H8；只有 collection 区块能带） */
export interface SectionSource {
  system_id: number;
  column_id: number;
  filter?: SourceFilter[];
  sort?: { field: string; order: 'asc' | 'desc' } | null;
  limit?: number;
  /** 区块槽位 → 表单字段 id */
  map?: Record<string, string>;
}

export interface SectionInstance {
  id: string;
  type: string;
  variant: string;
  visible: boolean;
  props: Record<string, unknown>;
  source?: SectionSource | null;
}

export interface PageConfig {
  key: string;
  title: string;
  path: string;
  visible: boolean;
  seo?: Partial<SeoConfig> | null;
  sections: SectionInstance[];
}

export interface SiteConfig {
  schema?: number;
  theme: string;
  brand: BrandConfig;
  nav: NavItem[];
  header: SiteSectionRef | null;
  footer: SiteSectionRef | null;
  info: SiteInfoConfig;
  seo: SeoConfig;
  analytics: AnalyticsConfig | null;
  lead_form: LeadFormConfig | null;
  pages: PageConfig[];
  custom_css?: string;
}

// ---------------------------------------------------------------------------------------------- 站点状态

export interface SiteDto {
  id: number;
  slug: string;
  /** draft 未发布 / published 已上线 / unpublished 企业撤回 */
  status: 'draft' | 'published' | 'unpublished' | string;
  offline: boolean;
  offline_reason?: string | null;
  maintenance: boolean;
  maintenance_reason?: string | null;
  review_status: 'none' | 'pending' | 'rejected' | string;
  review_reason?: string | null;
  published_version: number | null;
  published_at: string | null;
  revision: number;
  /** 访问地址（H1） */
  url: string | null;
  preview_base?: string | null;
  /** 草稿与线上不一致（S1 有就用，没有前端按 revision 粗估） */
  has_unpublished_changes?: boolean;
  built_by?: string;
  theme_source?: string;
  /** 改过 slug：旧地址 301 到期时间（S1 有就显示） */
  old_slug?: string | null;
  old_slug_until?: string | null;
}

export interface SiteBundle {
  site: SiteDto;
  config: SiteConfig;
}

export type SiteSettingsPatch = Partial<Pick<SiteConfig, 'theme' | 'brand' | 'nav' | 'header' | 'footer' | 'info' | 'seo' | 'analytics' | 'lead_form'>>;

/** 写操作的统一结果：新 revision，有就带回最新站点 / 配置 */
export interface WriteResult {
  revision: number | null;
  site?: SiteDto | null;
  config?: SiteConfig | null;
}

// ---------------------------------------------------------------------------------------------- 目录

/** JSON Schema（S1-接口 §3.1 的子集 + S2 的 x-widget 提示） */
export interface JsonSchema {
  type?: string | string[];
  title?: string;
  description?: string;
  default?: unknown;
  enum?: unknown[];
  enumNames?: string[];
  const?: unknown;
  oneOf?: JsonSchema[];
  anyOf?: JsonSchema[];
  properties?: Record<string, JsonSchema>;
  required?: string[];
  items?: JsonSchema;
  minItems?: number;
  maxItems?: number;
  minLength?: number;
  maxLength?: number;
  minimum?: number;
  maximum?: number;
  multipleOf?: number;
  pattern?: string;
  format?: string;
  $ref?: string;
  definitions?: Record<string, JsonSchema>;
  $defs?: Record<string, JsonSchema>;
  additionalProperties?: boolean | JsonSchema;
  [ext: `x-${string}`]: unknown;
}

export interface SectionVariantDef {
  key: string;
  title: string;
  description?: string;
  thumbnail?: string | null;
}

export interface SlotDef {
  title: string;
  type: string;
  required: boolean;
}

export interface SectionDef {
  type: string;
  title: string;
  description: string;
  category: string;
  variants: SectionVariantDef[];
  /** props 的 object schema */
  schema: JsonSchema;
  fixture: Record<string, unknown> | null;
  /** 能带 source 从表单取条目 */
  collection: boolean;
  /** source 必填 */
  sourceRequired: boolean;
  slots: Record<string, SlotDef>;
  /** 'header' / 'footer' = 站点级（导航 / 页脚），不进页面 */
  siteLevel: 'header' | 'footer' | null;
  owner: string;
  price_mode: string;
  status: string;
  /**
   * Q5 EditorGate 给需要授权的服务商区块加的授权状态（官方免费区块没有）。
   * usable=false：授权已过期 / 被撤销但草稿里还在用 → 列表里保留、不能再添加（显示「授权已过期」）。
   */
  marketLicense?: { state: string; usable: boolean; expiresAt: string | null; productCode: string | null } | null;
}

export interface ThemeDef {
  key: string;
  name: string;
  description: string;
  is_default: boolean;
  dark: boolean;
  swatches: string[];
  defaults: { primary: string; accent: string; font: string };
  fonts: { key: string; title: string }[];
  owner: string;
  price_mode: string;
  status: string;
}

export interface WebsiteCatalog {
  sections: SectionDef[];
  themes: ThemeDef[];
}

// ---------------------------------------------------------------------------------------------- 其余

export interface PreviewResult {
  /** 一次性预览地址（/site-preview/<token>/…，CSP sandbox）；iframe src */
  url?: string;
  /** 兜底：直接给 HTML（mock / 旧口径），iframe srcdoc */
  html?: string;
  expires_at?: string | null;
  /** 新选的数据来源里，看预览的人没有权限的部分（没有显示出来的原因） */
  notices?: { page: string; section: string; message: string }[];
}

export interface PublishProblem {
  code: string;
  message: string;
  path?: string | null;
  /** warn = 建议处理（不挡发布）；fail = 必须处理 */
  level?: 'warn' | 'fail';
}

export interface PublishCheckResult {
  ok: boolean;
  problems: PublishProblem[];
}

export interface VersionDto {
  version: number;
  /** building / ready / live / pending_review / rejected / failed / superseded */
  status: string;
  note: string;
  created_at: string | null;
  published_at: string | null;
  operator: string;
  actor_type?: string | null;
  error?: string | null;
  config?: SiteConfig | null;
}

export interface SlugCheckResult {
  available: boolean;
  reason?: string | null;
}

export interface OverviewDto {
  url: string | null;
  status: string;
  offline: boolean;
  maintenance: boolean;
  review_status: string;
  review_reason?: string | null;
  published_version: number | null;
  published_at: string | null;
  visits: { day: string; pv: number; uv: number }[];
  visits_7d: number;
  leads_total: number | null;
  leads_7d: number | null;
}

export interface AssetDto {
  id: number | string;
  /** 能直接显示的地址（缩略图用） */
  url: string;
  name?: string;
  kind?: string;
  width?: number | null;
  height?: number | null;
}

/** 平台素材（product/50）：配置里存 ref（`lib:<id>`），图片所有企业共用、不占本站素材 */
export interface LibraryItemDto {
  id: string;
  ref: string;
  name: string;
  style: string;
  style_title: string;
  /** light = 配白字，dark = 浅色图配深色字 */
  text: 'light' | 'dark';
  align: 'left' | 'center';
  /** 建议遮罩（%） */
  overlay: number;
  industries: string[];
  alt: string;
  retired: boolean;
  urls: { pc: string; m: string; thumb: string };
  license: { type: string; name: string };
}
export interface LibrarySetDto {
  id: string;
  name: string;
  style: string;
  style_title: string;
  text: 'light' | 'dark' | 'mixed';
  industries: string[];
  height: number;
  interval: number;
  items: LibraryItemDto[];
}
export interface LibraryFacet {
  key: string;
  title: string;
  items: number;
  sets: number;
}
export interface LibraryFacets {
  total: { items: number; sets: number };
  styles: LibraryFacet[];
  industries: LibraryFacet[];
  colors: LibraryFacet[];
}
export interface LibraryQuery {
  style?: string;
  industry?: string;
  color?: string;
  text?: string;
  kind?: string;
  q?: string;
  page?: number;
  per_page?: number;
}
export interface LibraryPage<T> {
  items: T[];
  total: number;
  page: number;
}
export interface LibrarySource {
  type: string;
  page: string;
  file: string;
  author: string;
  license: string;
  license_url: string;
}

export type AiRewriteMode = 'professional' | 'concise' | 'qualification' | 'cases' | 'custom';

export interface AiRewriteRequest {
  page: string;
  section_id: string;
  type: string;
  variant: string;
  props: Record<string, unknown>;
  mode: AiRewriteMode;
  instruction?: string;
}

export interface AiRewriteResult {
  props: Record<string, unknown>;
  points_used?: number | null;
}

export interface WebsiteApi {
  getSite(): Promise<SiteBundle | null>;
  saveConfig(config: SiteConfig, revision: number): Promise<WriteResult>;
  patchSettings(patch: SiteSettingsPatch, revision: number): Promise<WriteResult>;
  getCatalog(): Promise<WebsiteCatalog>;
  createPage(input: { key: string; title: string; path?: string; template?: string }): Promise<WriteResult>;
  updatePage(key: string, patch: { title?: string; path?: string; visible?: boolean; seo?: Partial<SeoConfig> }): Promise<WriteResult>;
  deletePage(key: string): Promise<WriteResult>;
  reorderPages(keys: string[]): Promise<WriteResult>;
  preview(req: { page?: string; config?: SiteConfig }): Promise<PreviewResult>;
  publishCheck(): Promise<PublishCheckResult>;
  publish(note: string): Promise<VersionDto | null>;
  unpublish(): Promise<void>;
  versions(): Promise<VersionDto[]>;
  version(v: number): Promise<VersionDto>;
  rollback(v: number, reason: string): Promise<VersionDto | null>;
  checkSlug(slug: string): Promise<SlugCheckResult>;
  changeSlug(slug: string): Promise<WriteResult>;
  overview(): Promise<OverviewDto>;
  uploadAsset(file: File): Promise<AssetDto>;
  listAssets(): Promise<AssetDto[]>;
  libraryFacets(): Promise<LibraryFacets>;
  libraryItems(q: LibraryQuery): Promise<LibraryPage<LibraryItemDto>>;
  librarySets(q: LibraryQuery): Promise<LibraryPage<LibrarySetDto>>;
  /** 已选图片的缩略图（含已下架的） */
  libraryResolve(ids: string[]): Promise<LibraryItemDto[]>;
  librarySource(id: string): Promise<LibrarySource>;
  aiRewrite(req: AiRewriteRequest): Promise<AiRewriteResult>;
}

// ---------------------------------------------------------------------------------------------- 归一化（S1 / S2 两种目录写法都认）

type Dict = Record<string, unknown>;

function isDict(v: unknown): v is Dict {
  return Boolean(v) && typeof v === 'object' && !Array.isArray(v);
}
function str(v: unknown, d = ''): string {
  return typeof v === 'string' ? v : typeof v === 'number' ? String(v) : d;
}
function num(v: unknown): number | null {
  const n = typeof v === 'string' && v.trim() !== '' ? Number(v) : v;
  return typeof n === 'number' && Number.isFinite(n) ? n : null;
}

/** 平台素材图片只认本平台的 /site-library/ 地址 */
function libraryUrl(v: unknown): string {
  const s = str(v);
  return /^\/site-library\/[a-z0-9.-]+\.webp$/.test(s) ? s : '';
}
function normalizeLibraryItem(raw: unknown): LibraryItemDto | null {
  if (!isDict(raw) || !/^lib:[a-z0-9][a-z0-9-]{1,62}$/.test(str(raw.ref))) return null;
  const urls = isDict(raw.urls) ? raw.urls : {};
  const license = isDict(raw.license) ? raw.license : {};
  return {
    id: str(raw.id),
    ref: str(raw.ref),
    name: str(raw.name),
    style: str(raw.style),
    style_title: str(raw.style_title, str(raw.style)),
    text: raw.text === 'dark' ? 'dark' : 'light',
    align: raw.align === 'center' ? 'center' : 'left',
    overlay: Math.min(80, Math.max(0, num(raw.overlay) ?? 35)),
    industries: Array.isArray(raw.industries) ? raw.industries.map((x) => str(x)).filter(Boolean) : [],
    alt: str(raw.alt),
    retired: raw.retired === true,
    urls: { pc: libraryUrl(urls.pc), m: libraryUrl(urls.m), thumb: libraryUrl(urls.thumb) },
    license: { type: str(license.type), name: str(license.name) },
  };
}
function libraryItemsOf(v: unknown): LibraryItemDto[] {
  return (Array.isArray(v) ? v : []).map(normalizeLibraryItem).filter((x): x is LibraryItemDto => x !== null);
}
function normalizeFacets(v: unknown): LibraryFacet[] {
  return (Array.isArray(v) ? v : []).filter(isDict).map((f) => ({ key: str(f.key), title: str(f.title, str(f.key)), items: num(f.items) ?? 0, sets: num(f.sets) ?? 0 }));
}
async function getLibrary(path: string, params: Record<string, unknown> = {}): Promise<Dict> {
  const clean = Object.fromEntries(Object.entries(params).filter(([, v]) => v !== '' && v !== undefined && v !== null));
  const { data } = await axios.get(websiteUrl(WEBSITE_PATHS.library + path), { headers: websiteHeaders(false), params: clean });
  return unwrapWebsite<Dict>(data) || {};
}

/** `{code,message,data}` 信封与裸 JSON 都认 */
export function unwrapWebsite<T>(body: unknown): T {
  if (isDict(body) && 'data' in body && ('code' in body || 'message' in body)) {
    return body.data as T;
  }
  return body as T;
}

export function normalizeSectionDef(raw: unknown): SectionDef | null {
  if (!isDict(raw)) return null;
  const type = str(raw.type);
  if (!type) return null;
  const schema = (isDict(raw.schema) ? raw.schema : {}) as unknown as JsonSchema & Dict;
  const xs = isDict(schema['x-section']) ? (schema['x-section'] as Dict) : {};
  const meta = isDict(raw.meta) ? raw.meta : isDict(schema['x-meta']) ? (schema['x-meta'] as Dict) : {};

  // 变体：目录 variants（[{key,title}] 或 [key]）> x-section.variants > x-variants + x-variant-names
  const rawVariants: unknown[] = Array.isArray(raw.variants)
    ? raw.variants
    : Array.isArray(xs.variants)
      ? (xs.variants as unknown[])
      : Array.isArray(schema['x-variants'])
        ? (schema['x-variants'] as unknown[])
        : [];
  const names = Array.isArray(raw.variant_names)
    ? (raw.variant_names as unknown[])
    : Array.isArray(schema['x-variant-names'])
      ? (schema['x-variant-names'] as unknown[])
      : [];
  const variants: SectionVariantDef[] = rawVariants
    .map((v, i) => {
      if (isDict(v)) return { key: str(v.key), title: str(v.title, str(names[i], str(v.key))), description: str(v.description), thumbnail: str(v.thumbnail) || null };
      return { key: str(v), title: str(names[i], str(v)) };
    })
    .filter((v) => v.key);
  if (variants.length === 0) variants.push({ key: str(xs.default_variant, 'default'), title: '默认' });

  const src = isDict(xs.source) ? xs.source : null;
  const collection = raw.collection === true || schema['x-collection'] === true || (src ? src.supported === true : false);
  const slotSrc = isDict(raw.slots) ? raw.slots : isDict(schema['x-slots']) ? (schema['x-slots'] as Dict) : src && isDict(src.item_fields) ? src.item_fields : {};
  const slots: Record<string, SlotDef> = {};
  Object.entries(slotSrc).forEach(([k, v]) => {
    const d = isDict(v) ? v : {};
    slots[k] = { title: str(d.title, k), type: str(d.type, 'text'), required: d.required === true };
  });

  let siteLevel: SectionDef['siteLevel'] = null;
  const slot = str(raw.slot, str(xs.slot));
  if (raw.site_level === true || schema['x-site-level'] === true || slot === 'header' || slot === 'footer') {
    siteLevel = slot === 'footer' || type === 'footer' ? 'footer' : 'header';
  }

  // 前端拿到的 schema 去掉顶层 x-（只剩 props 的 object schema）
  const props: JsonSchema = {};
  Object.entries(schema).forEach(([k, v]) => {
    if (!k.startsWith('x-') && k !== '$schema') (props as unknown as Dict)[k] = v;
  });
  props.type = 'object';

  return {
    type,
    title: str(raw.title, str(schema.title, type)),
    description: str(raw.description, str(schema.description)),
    category: str(raw.category, str(meta.category, str(xs.category, '常用'))),
    variants,
    schema: props,
    fixture: isDict(raw.fixture) ? raw.fixture : null,
    collection,
    sourceRequired: Boolean(src && src.required === true),
    slots,
    siteLevel,
    owner: str(meta.owner, str(xs.owner, 'platform')),
    price_mode: str(meta.price_mode, str(xs.price_mode, 'free')),
    status: str(meta.status, str(xs.status, 'listed')),
    marketLicense: isDict(raw.market_license)
      ? {
          state: str(raw.market_license.state),
          usable: raw.market_license.usable === true,
          expiresAt: typeof raw.market_license.expires_at === 'string' ? raw.market_license.expires_at : null,
          productCode: typeof raw.market_license.product_code === 'string' ? raw.market_license.product_code : null,
        }
      : null,
  };
}

export function normalizeThemeDef(raw: unknown): ThemeDef | null {
  if (!isDict(raw)) return null;
  const key = str(raw.key);
  if (!key) return null;
  const c = isDict(raw.customizable) ? raw.customizable : {};
  const p = isDict(c.primary) ? c.primary : {};
  const a = isDict(c.accent) ? c.accent : {};
  const f = isDict(c.font) ? c.font : {};
  const fontKeys = Array.isArray(f.enum) ? (f.enum as unknown[]).map((x) => str(x)).filter(Boolean) : [];
  const fontNames = Array.isArray(f['x-enumNames']) ? (f['x-enumNames'] as unknown[]) : Array.isArray(f.enumNames) ? (f.enumNames as unknown[]) : [];
  const preview = isDict(raw.preview) ? raw.preview : {};
  const tokens = isDict(raw.tokens) ? raw.tokens : {};
  return {
    key,
    name: str(raw.name, str(raw.title, key)),
    description: str(raw.description),
    is_default: raw.is_default === true,
    dark: raw.dark === true,
    swatches: Array.isArray(preview.swatches) ? (preview.swatches as unknown[]).map((x) => str(x)).filter(Boolean) : [str(p.default), str(a.default)].filter(Boolean),
    defaults: {
      primary: str(p.default, str(tokens['--p'], '#1F5FBF')),
      accent: str(a.default, str(tokens['--a'], '#F29B30')),
      font: str(f.default, fontKeys[0] || ''),
    },
    fonts: fontKeys.map((k, i) => ({ key: k, title: str(fontNames[i], k) })),
    owner: str(raw.owner, 'platform'),
    price_mode: str(raw.price_mode, 'free'),
    status: str(raw.status, 'listed'),
  };
}

export function emptyInfo(): SiteInfoConfig {
  return { company: '', address: '', phone: '', email: '', icp: '', police: '', wechat_qr: '', lat: null, lng: null, copyright: '' };
}

/** 服务端配置补齐成编辑器能直接用的形状（缺段给空值；pages 对象写法转数组） */
export function normalizeConfig(raw: unknown): SiteConfig {
  const c = isDict(raw) ? raw : {};
  const brand = isDict(c.brand) ? c.brand : {};
  const seo = isDict(c.seo) ? c.seo : {};
  const info = isDict(c.info) ? c.info : {};
  let pagesRaw: unknown[] = [];
  if (Array.isArray(c.pages)) pagesRaw = c.pages;
  else if (isDict(c.pages)) pagesRaw = Object.entries(c.pages).map(([key, p]) => ({ key, ...(isDict(p) ? p : {}) }));
  const pages: PageConfig[] = pagesRaw.filter(isDict).map((p) => ({
    key: str(p.key),
    title: str(p.title, str(p.key)),
    path: str(p.path, str(p.key) === 'home' ? '' : str(p.key)),
    visible: p.visible !== false,
    seo: isDict(p.seo) ? (p.seo as unknown as Partial<SeoConfig>) : null,
    sections: (Array.isArray(p.sections) ? p.sections : []).filter(isDict).map((s) => ({
      id: str(s.id),
      type: str(s.type),
      variant: str(s.variant),
      visible: s.visible !== false,
      props: isDict(s.props) ? s.props : {},
      source: isDict(s.source) ? (s.source as unknown as SectionSource) : null,
    })),
  }));
  const ref = (v: unknown): SiteSectionRef | null =>
    isDict(v) && str(v.type) ? { type: str(v.type), variant: str(v.variant), props: isDict(v.props) ? v.props : {} } : null;
  const analytics = isDict(c.analytics) && str(c.analytics.provider) ? { provider: str(c.analytics.provider) as AnalyticsProvider, id: str(c.analytics.id) } : null;
  const lf = isDict(c.lead_form) && num(c.lead_form.system_id) ? c.lead_form : null;
  return {
    ...(typeof c.schema === 'number' ? { schema: c.schema } : {}),
    theme: str(c.theme),
    brand: { name: str(brand.name), logo: str(brand.logo), primary: str(brand.primary), accent: str(brand.accent), font: str(brand.font) },
    nav: Array.isArray(c.nav) ? (c.nav as NavItem[]) : [],
    header: ref(c.header),
    footer: ref(c.footer),
    info: { ...emptyInfo(), ...(info as unknown as Partial<SiteInfoConfig>) },
    seo: { title: str(seo.title), keywords: str(seo.keywords), description: str(seo.description) },
    analytics,
    lead_form: lf
      ? {
          system_id: num(lf.system_id) ?? 0,
          column_id: num(lf.column_id) ?? 0,
          map: isDict(lf.map) ? (lf.map as LeadFormConfig['map']) : {},
          ...(num(lf.daily_limit) ? { daily_limit: num(lf.daily_limit) as number } : {}),
        }
      : null,
    pages,
    ...(typeof c.custom_css === 'string' ? { custom_css: c.custom_css } : {}),
  };
}

export function normalizeSite(raw: unknown): SiteDto {
  const s = isDict(raw) ? raw : {};
  return {
    ...(s as unknown as Partial<SiteDto>),
    id: num(s.id) ?? 0,
    slug: str(s.slug),
    status: str(s.status, 'draft'),
    offline: s.offline === true || s.offline === 1,
    offline_reason: str(s.offline_reason) || null,
    maintenance: s.maintenance === true || s.maintenance === 1,
    maintenance_reason: str(s.maintenance_reason) || null,
    review_status: str(s.review_status, 'none'),
    review_reason: str(s.review_reason) || null,
    published_version: num(s.published_version),
    published_at: str(s.published_at) || null,
    revision: num(s.revision) ?? 0,
    url: str(s.url, str(s.public_url)) || null,
  };
}

function toWriteResult(body: unknown): WriteResult {
  const v = unwrapWebsite<unknown>(body);
  if (!isDict(v)) return { revision: null };
  const site = isDict(v.site) ? normalizeSite(v.site) : null;
  const revision = num(v.revision) ?? (site ? site.revision : null);
  return { revision, site, config: isDict(v.config) ? normalizeConfig(v.config) : null };
}

function normalizeVersion(raw: unknown): VersionDto | null {
  if (!isDict(raw)) return null;
  const v = num(raw.version);
  if (v === null) return null;
  return {
    version: v,
    status: str(raw.status, 'ready'),
    note: str(raw.note),
    created_at: str(raw.created_at) || null,
    published_at: str(raw.published_at) || null,
    operator: str(raw.operator, str(raw.created_by_name, str(raw.actor_name, raw.actor_type === 'system' ? '系统' : ''))),
    actor_type: str(raw.actor_type) || null,
    error: str(raw.error) || null,
    config: isDict(raw.config) ? normalizeConfig(raw.config) : null,
  };
}

function pickList(body: unknown, ...keys: string[]): unknown[] {
  const v = unwrapWebsite<unknown>(body);
  if (Array.isArray(v)) return v;
  if (isDict(v)) {
    for (const k of keys) if (Array.isArray(v[k])) return v[k] as unknown[];
  }
  return [];
}

function toPreview(body: unknown, contentType: string): PreviewResult {
  if (typeof body === 'string') {
    if (contentType.toLowerCase().includes('json')) {
      try {
        return toPreview(JSON.parse(body), 'application/json');
      } catch {
        return { html: body };
      }
    }
    return { html: body };
  }
  const v = unwrapWebsite<Dict>(body) || {};
  const notices = (Array.isArray(v.notices) ? v.notices : [])
    .filter(isDict)
    .map((n) => ({ page: str(n.page), section: str(n.section), message: str(n.message) }))
    .filter((n) => n.message);
  return { url: str(v.url) || undefined, html: str(v.html) || undefined, expires_at: str(v.expires_at) || null, notices };
}

function normalizeAsset(raw: unknown): AssetDto | null {
  const v = unwrapWebsite<unknown>(raw);
  const a = isDict(v) && isDict(v.asset) ? v.asset : v;
  if (!isDict(a) || (a.id === undefined && !a.url)) return null;
  const variants = isDict(a.variants) ? a.variants : {};
  const firstVariant = Object.values(variants).find((x) => typeof x === 'string') as string | undefined;
  return {
    id: (a.id as number | string) ?? '',
    url: str(a.url, str(a.thumb_url, str(a.preview_url, firstVariant || ''))),
    name: str(a.name),
    kind: str(a.kind, 'image'),
    width: num(a.width),
    height: num(a.height),
  };
}

// ---------------------------------------------------------------------------------------------- 真接口

function websiteUrl(path = ''): string {
  return `${getServiceBaseURL()}/api/v1/website${path}`;
}

function websiteHeaders(json = true): Record<string, string> {
  const headers: Record<string, string> = { Accept: 'application/json' };
  if (json) headers['Content-Type'] = 'application/json';
  const Authorization = getAuthorization();
  if (Authorization) headers.Authorization = Authorization;
  return headers;
}

const liveApi: WebsiteApi = {
  async getSite() {
    try {
      const { data } = await axios.get(websiteUrl(WEBSITE_PATHS.site), { headers: websiteHeaders(false) });
      const v = unwrapWebsite<Dict | null>(data);
      if (!isDict(v) || !isDict(v.site)) return null;
      return { site: normalizeSite(v.site), config: normalizeConfig(v.config) };
    } catch (error) {
      if (isWebsiteNotOpened(error)) return null;
      throw error;
    }
  },
  async saveConfig(config, revision) {
    const { data } = await axios.put(websiteUrl(WEBSITE_PATHS.siteConfig), { config, revision }, { headers: websiteHeaders() });
    return toWriteResult(data);
  },
  async patchSettings(patch, revision) {
    const { data } = await axios.patch(websiteUrl(WEBSITE_PATHS.siteSettings), { ...patch, revision }, { headers: websiteHeaders() });
    return toWriteResult(data);
  },
  async getCatalog() {
    const [sec, th] = await Promise.all([
      axios.get(websiteUrl(WEBSITE_PATHS.catalogSections), { headers: websiteHeaders(false) }),
      axios.get(websiteUrl(WEBSITE_PATHS.catalogThemes), { headers: websiteHeaders(false) }),
    ]);
    return {
      sections: pickList(sec.data, 'sections', 'items').map(normalizeSectionDef).filter((d): d is SectionDef => d !== null),
      themes: pickList(th.data, 'themes', 'items').map(normalizeThemeDef).filter((d): d is ThemeDef => d !== null),
    };
  },
  async createPage(input) {
    const { data } = await axios.post(websiteUrl(WEBSITE_PATHS.pages), input, { headers: websiteHeaders() });
    return toWriteResult(data);
  },
  async updatePage(key, patch) {
    const { data } = await axios.patch(websiteUrl(`${WEBSITE_PATHS.pages}/${encodeURIComponent(key)}`), patch, { headers: websiteHeaders() });
    return toWriteResult(data);
  },
  async deletePage(key) {
    const { data } = await axios.delete(websiteUrl(`${WEBSITE_PATHS.pages}/${encodeURIComponent(key)}`), { headers: websiteHeaders(false) });
    return toWriteResult(data);
  },
  async reorderPages(keys) {
    const { data } = await axios.put(websiteUrl(WEBSITE_PATHS.pagesOrder), { keys }, { headers: websiteHeaders() });
    return toWriteResult(data);
  },
  async preview(req) {
    const res = await axios.post(websiteUrl(WEBSITE_PATHS.preview), req, {
      headers: websiteHeaders(),
      responseType: 'text',
      transformResponse: (d) => d,
    });
    return toPreview(res.data, String(res.headers['content-type'] || ''));
  },
  async publishCheck() {
    const { data } = await axios.get(websiteUrl(WEBSITE_PATHS.publishCheck), { headers: websiteHeaders(false) });
    const v = unwrapWebsite<Dict>(data) || {};
    const problems = (Array.isArray(v.problems) ? v.problems : []).filter(isDict).map((p) => ({
      code: str(p.code),
      message: str(p.message, str(p.code)),
      path: str(p.path) || null,
      level: (str(p.level) === 'warn' ? 'warn' : 'fail') as 'warn' | 'fail',
    }));
    return { ok: typeof v.ok === 'boolean' ? v.ok : !problems.some((p) => p.level === 'fail'), problems };
  },
  async publish(note) {
    const { data } = await axios.post(websiteUrl(WEBSITE_PATHS.publish), { note }, { headers: websiteHeaders() });
    const v = unwrapWebsite<Dict>(data);
    return normalizeVersion(isDict(v) && isDict(v.version) ? v.version : v);
  },
  async unpublish() {
    await axios.post(websiteUrl(WEBSITE_PATHS.unpublish), {}, { headers: websiteHeaders() });
  },
  async versions() {
    const { data } = await axios.get(websiteUrl(WEBSITE_PATHS.versions), { headers: websiteHeaders(false) });
    return pickList(data, 'versions', 'items').map(normalizeVersion).filter((v): v is VersionDto => v !== null);
  },
  async version(v) {
    const { data } = await axios.get(websiteUrl(`${WEBSITE_PATHS.versions}/${v}`), { headers: websiteHeaders(false) });
    const body = unwrapWebsite<Dict>(data);
    const out = normalizeVersion(isDict(body) && isDict(body.version) ? body.version : body);
    if (!out) throw new Error('版本不存在');
    return out;
  },
  async rollback(v, reason) {
    const { data } = await axios.post(websiteUrl(`${WEBSITE_PATHS.versions}/${v}/rollback`), { reason }, { headers: websiteHeaders() });
    const body = unwrapWebsite<Dict>(data);
    return normalizeVersion(isDict(body) && isDict(body.version) ? body.version : body);
  },
  async checkSlug(slug) {
    const { data } = await axios.get(websiteUrl(WEBSITE_PATHS.slugCheck), { headers: websiteHeaders(false), params: { slug } });
    const v = unwrapWebsite<Dict>(data) || {};
    return { available: v.available === true, reason: str(v.reason, str(v.message)) || null };
  },
  async changeSlug(slug) {
    const { data } = await axios.patch(websiteUrl(WEBSITE_PATHS.siteSlug), { slug }, { headers: websiteHeaders() });
    return toWriteResult(data);
  },
  async overview() {
    const { data } = await axios.get(websiteUrl(WEBSITE_PATHS.overview), { headers: websiteHeaders(false) });
    const v = unwrapWebsite<Dict>(data) || {};
    const site = isDict(v.site) ? v.site : v;
    const visitsRaw = Array.isArray(v.visits) ? v.visits : isDict(v.stats) && Array.isArray(v.stats.days) ? v.stats.days : [];
    const visits = (visitsRaw as unknown[]).filter(isDict).map((d) => ({ day: str(d.day, str(d.date)), pv: num(d.pv) ?? 0, uv: num(d.uv) ?? 0 }));
    const leads = isDict(v.leads) ? v.leads : {};
    return {
      url: str(site.url, str(v.url)) || null,
      status: str(site.status, 'draft'),
      offline: site.offline === true,
      maintenance: site.maintenance === true,
      review_status: str(site.review_status, 'none'),
      review_reason: str(site.review_reason) || null,
      published_version: num(site.published_version),
      published_at: str(site.published_at) || null,
      visits,
      visits_7d: num(v.visits_7d) ?? visits.reduce((a, d) => a + d.pv, 0),
      leads_total: num(v.leads_total) ?? num(leads.total),
      leads_7d: num(v.leads_7d) ?? num(leads.last_7d) ?? num(leads.days_7),
    };
  },
  async uploadAsset(file) {
    const form = new FormData();
    form.append('file', file);
    const { data } = await axios.post(websiteUrl(WEBSITE_PATHS.assets), form, { headers: websiteHeaders(false) });
    const a = normalizeAsset(data);
    if (!a) throw new Error('上传成功但没有返回素材');
    return a;
  },
  async listAssets() {
    const { data } = await axios.get(websiteUrl(WEBSITE_PATHS.assets), { headers: websiteHeaders(false) });
    return pickList(data, 'assets', 'items').map(normalizeAsset).filter((a): a is AssetDto => a !== null);
  },
  async libraryFacets() {
    const v = await getLibrary('/facets');
    const t = isDict(v.total) ? v.total : {};
    return { total: { items: num(t.items) ?? 0, sets: num(t.sets) ?? 0 }, styles: normalizeFacets(v.styles), industries: normalizeFacets(v.industries), colors: normalizeFacets(v.colors) };
  },
  async libraryItems(q) {
    const v = await getLibrary('/items', { ...q });
    return { items: libraryItemsOf(v.items), total: num(v.total) ?? 0, page: num(v.page) ?? 1 };
  },
  async librarySets(q) {
    const v = await getLibrary('/sets', { ...q });
    const items = (Array.isArray(v.items) ? v.items : []).filter(isDict).map(
      (s): LibrarySetDto => ({
        id: str(s.id),
        name: str(s.name),
        style: str(s.style),
        style_title: str(s.style_title, str(s.style)),
        text: s.text === 'dark' || s.text === 'mixed' ? s.text : 'light',
        industries: Array.isArray(s.industries) ? s.industries.map((x) => str(x)).filter(Boolean) : [],
        height: num(s.height) ?? 520,
        interval: Math.min(10, Math.max(3, num(s.interval) ?? 5)),
        items: libraryItemsOf(s.items),
      }),
    );
    return { items: items.filter((s) => s.items.length > 0), total: num(v.total) ?? 0, page: num(v.page) ?? 1 };
  },
  async libraryResolve(ids) {
    const v = await getLibrary('/resolve', { ids: ids.slice(0, 100).join(',') });
    return libraryItemsOf(v.items);
  },
  async librarySource(id) {
    const v = await getLibrary(`/items/${encodeURIComponent(id)}`);
    const s = isDict(v.item) && isDict(v.item.source) ? v.item.source : {};
    return { type: str(s.type), page: str(s.page), file: str(s.file), author: str(s.author), license: str(s.license), license_url: str(s.license_url) };
  },
  async aiRewrite(req) {
    const { data } = await axios.post(websiteUrl(WEBSITE_PATHS.aiRewrite), req, { headers: websiteHeaders(), timeout: 90_000 });
    const v = unwrapWebsite<Dict>(data) || {};
    const props = isDict(v.props) ? v.props : isDict(v.section) && isDict(v.section.props) ? v.section.props : null;
    return { props: props || {}, points_used: num(v.points_used ?? v.points) };
  },
};

// ---------------------------------------------------------------------------------------------- 切换

// FD7：联调完成，生产构建只走真接口；本机 localStorage 切 mock 只在 pnpm dev（import.meta.env.DEV）下生效，假后端不进 dist
function currentMode(): 'live' | 'mock' {
  if (!import.meta.env.DEV) return 'live';
  try {
    if (typeof localStorage !== 'undefined' && localStorage.getItem('jdy2_website_api') === 'mock') return 'mock';
  } catch {
    // 拿不到 localStorage：按常量
  }
  return WEBSITE_API_MODE;
}

let mockApi: Promise<WebsiteApi> | null = null;

/** 当前生效的接口实现（页面一律通过它调） */
export async function websiteApi(): Promise<WebsiteApi> {
  if (currentMode() === 'live') return liveApi;
  if (import.meta.env.DEV) {
    if (!mockApi) mockApi = import('@/views/website/components/mock-backend').then((m) => m.createMockWebsiteApi());
    return mockApi;
  }
  return liveApi;
}

export function isWebsiteMockMode(): boolean {
  return currentMode() === 'mock';
}

// ---------------------------------------------------------------------------------------------- 错误

interface AxiosLikeError {
  response?: { status?: number; data?: unknown };
  message?: string;
}

function errorBody(error: unknown): Dict | null {
  const data = (error as AxiosLikeError)?.response?.data;
  if (isDict(data)) return data;
  if (typeof data === 'string') {
    try {
      const parsed = JSON.parse(data);
      return isDict(parsed) ? parsed : null;
    } catch {
      return null;
    }
  }
  return null;
}

export function websiteErrorStatus(error: unknown): number {
  return Number((error as AxiosLikeError)?.response?.status || 0);
}

export function websiteErrorCode(error: unknown): string {
  const body = errorBody(error);
  const code = body?.code ?? (isDict(body?.error) ? (body?.error as Dict).code : undefined);
  return typeof code === 'string' ? code : '';
}

export function isWebsiteFeatureMissing(error: unknown): boolean {
  return websiteErrorStatus(error) === 403 && websiteErrorCode(error) === 'FEATURE_NOT_IN_PLAN';
}

export function isWebsiteNotOpened(error: unknown): boolean {
  return websiteErrorStatus(error) === 404 && ['', 'SITE_NOT_FOUND'].includes(websiteErrorCode(error));
}

export function isWebsiteConflict(error: unknown): boolean {
  return websiteErrorStatus(error) === 409 && websiteErrorCode(error) !== 'SITE_EXISTS';
}

/** "pages[0].sections[2].props.items[1].title" → "pages.0.sections.2.props.items.1.title" */
export function normalizeErrorPath(path: string): string {
  return path.replace(/\[(\d+)\]/g, '.$1').replace(/^\./, '');
}

/** 422 SITE_INVALID 的逐项错误（path 已转成点号写法） */
export function websiteFieldErrors(error: unknown): { path: string; code: string; message: string }[] {
  if (websiteErrorStatus(error) !== 422) return [];
  const body = errorBody(error);
  const data = isDict(body?.data) ? (body?.data as Dict) : {};
  const errors = data.errors ?? body?.errors;
  const out: { path: string; code: string; message: string }[] = [];
  if (Array.isArray(errors)) {
    errors.filter(isDict).forEach((e) => out.push({ path: normalizeErrorPath(str(e.path, str(e.field))), code: str(e.code), message: str(e.message, str(e.code)) }));
  } else if (isDict(errors)) {
    Object.entries(errors).forEach(([path, msgs]) => {
      (Array.isArray(msgs) ? msgs : [msgs]).forEach((m) => {
        if (typeof m === 'string' && m) out.push({ path: normalizeErrorPath(path), code: '', message: m });
      });
    });
  }
  return out;
}

export function extractWebsiteErrorMessage(error: unknown, fallback = '操作失败，请稍后再试'): string {
  if (isWebsiteFeatureMissing(error)) return '当前套餐未开通「企业官网」，升级套餐后可用。';
  const status = websiteErrorStatus(error);
  const code = websiteErrorCode(error);
  const fields = websiteFieldErrors(error);
  if (fields.length > 0) return fields.length > 1 ? `${fields[0].message}（另有 ${fields.length - 1} 处问题）` : fields[0].message;
  if (code === 'SITE_ADMIN_ONLY') return '只有企业管理员能管理官网';
  if (status === 409 && code !== 'SITE_EXISTS') return '官网刚被其他人改过，请刷新后再改';
  const body = errorBody(error);
  const msg = body?.message ?? body?.msg;
  if (typeof msg === 'string' && msg.trim()) return msg.trim();
  if (status === 401) return '登录已过期，请重新登录';
  if (status === 403) return '没有权限操作企业官网';
  if (status === 429) return '操作太频繁，请稍后再试';
  if (status >= 500) return '官网服务暂时不可用，请稍后再试';
  const m = (error as AxiosLikeError)?.message;
  return typeof m === 'string' && m && !m.startsWith('Request failed') ? m : fallback;
}
