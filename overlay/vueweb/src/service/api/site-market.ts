import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/**
 * Q5：企业端「主题与区块市场」接口（契约 product/29 §1 Q5、J4；交接单 product/site-handoff/Q5.md）。
 *
 * 网关 /api/v1/website/market/*（S1 WebsiteBridge 原样转发）→ site-service app/SiteMarket。回包 `{code, message, data}`。
 * 买 / 领取不走这里：跳应用市场商品详情（app-market_detail?code=）下单，回来点「刷新授权」。
 * 错误：403 SITE_MARKET_LICENSE_REQUIRED（data.product_code）/ SITE_MARKET_DISABLED / FEATURE_NOT_IN_PLAN；
 *       404 SITE_NOT_FOUND；409 SITE_MARKET_NOT_INSTALLABLE / SITE_MARKET_NOT_PREVIEWABLE。
 *
 * ┌──────────────────────────────────────────────────────────────────────────────────────────┐
 * │ 唯一切换点：SITE_MARKET_API_MODE。'live' = 真接口；'mock' = 前端内存假数据（只看页面用）。 │
 * │ 临时在本机浏览器切：localStorage.setItem('jdy2_site_market_api', 'mock') 后刷新。            │
 * └──────────────────────────────────────────────────────────────────────────────────────────┘
 */
export const SITE_MARKET_API_MODE: 'live' | 'mock' = 'live';

export const SITE_MARKET_PATHS = {
  catalog: '/catalog',
  mine: '/mine',
  refresh: '/refresh',
  status: '/status',
  editorSections: '/editor-sections',
  tryOn: '/try-on',
  apply: '/apply',
} as const;

export type MarketKind = 'theme' | 'section';

/** ACTIVE 有效 / FREE 官方免费 / EXPIRED / REVOKED / SUSPENDED / NONE 未购买 */
export type LicenseState = 'ACTIVE' | 'FREE' | 'EXPIRED' | 'REVOKED' | 'SUSPENDED' | 'NONE';

export interface LicenseInfo {
  need: boolean;
  state: LicenseState;
  expires_at: string | null;
}

export interface MarketItem {
  kind: MarketKind;
  key: string;
  title: string;
  summary: string;
  cover: string | null;
  screenshots: string[];
  owner: string;
  owner_name: string;
  official: boolean;
  price_mode: 'free' | 'paid';
  price_from_cents: number | null;
  pricing_mode: string | null;
  category: string;
  industry: string[];
  rating: number | null;
  sales: number | null;
  version: string;
  product_code: string | null;
  product_id: number | null;
  variants: { key: string; title: string }[];
  /** 渲染器里已有，能在自己站点上试穿 */
  previewable: boolean;
  tokens?: Record<string, string>;
  dark?: boolean;
  license: LicenseInfo;
  /** 主题：正在用；区块：草稿里用到了 */
  applied: boolean;
  /** 区块：已放进编辑器「添加区块」列表 */
  in_editor: boolean;
}

export interface CatalogQuery {
  kind: MarketKind;
  q?: string;
  price?: '' | 'free' | 'paid' | 'owned';
  owner?: '' | 'official' | 'partner';
  industry?: string;
  category?: string;
}

export interface CatalogResult {
  items: MarketItem[];
  total: number;
  market_live: boolean;
  site: { id: number; theme: string | null } | null;
  partner_items_enabled: boolean;
}

export interface MineItem {
  kind: MarketKind;
  key: string;
  title: string;
  owner: string;
  official: boolean;
  product_code: string | null;
  license_id: number | null;
  version: string;
  license: LicenseInfo;
  in_editor: boolean;
  installable: boolean;
  checked_at: string | null;
}

export interface UsageProblem {
  kind: MarketKind;
  key: string;
  title: string;
  state: LicenseState;
  expires_at: string | null;
  product_code: string | null;
  pages: string[];
  message: string;
}

export interface StatusResult {
  site: { id: number } | null;
  problems: UsageProblem[];
  blocking: boolean;
}

export interface EditorSection {
  type: string;
  title: string;
  description: string;
  owner: string;
  available: boolean;
  license: LicenseInfo;
  usable: boolean;
  message: string;
}

export interface TryOnResult {
  page: string;
  /** 候选配置（当前草稿 + 候选主题 / 区块），交给企业端 POST /website/preview */
  config: Record<string, unknown>;
  anchor: string | null;
}

export interface ApplyResult {
  kind: MarketKind;
  key: string;
  applied: boolean;
  /** S1 没提供服务端换主题时，前端用 PATCH /website/site/settings 落库 */
  client_patch: { theme: string } | null;
  revision: number | null;
}

export interface SiteMarketApi {
  catalog(q: CatalogQuery): Promise<CatalogResult>;
  mine(): Promise<MineItem[]>;
  refresh(): Promise<MineItem[]>;
  status(): Promise<StatusResult>;
  editorSections(): Promise<EditorSection[]>;
  removeEditorSection(key: string): Promise<void>;
  tryOn(req: { kind: MarketKind; key: string; page?: string; variant?: string }): Promise<TryOnResult>;
  apply(req: { kind: MarketKind; key: string; revision?: number | null }): Promise<ApplyResult>;
}

// ---------------------------------------------------------------------------------------------- 错误

export class SiteMarketError extends Error {
  code: string;

  status: number;

  data: unknown;

  constructor(code: string, message: string, status = 0, data: unknown = null) {
    super(message || code);
    this.name = 'SiteMarketError';
    this.code = code;
    this.status = status;
    this.data = data;
  }
}

type Dict = Record<string, any>;

function isDict(v: unknown): v is Dict {
  return Boolean(v) && typeof v === 'object' && !Array.isArray(v);
}

function unwrap<T>(body: unknown): T {
  if (isDict(body) && 'code' in body && 'data' in body) {
    const code = String(body.code);
    if (code !== 'OK' && code !== 'ok' && code !== '0000') throw new SiteMarketError(code, String(body.message || ''), 200, body.data);
    return body.data as T;
  }
  return body as T;
}

/** axios 错误 / 业务错误 → {code, message, status, data} */
export function siteMarketErrorInfo(error: unknown): { code: string; message: string; status: number; data: Dict | null } {
  if (error instanceof SiteMarketError) {
    return { code: error.code, message: error.message, status: error.status, data: isDict(error.data) ? error.data : null };
  }
  const resp = (error as { response?: { status?: number; data?: unknown } })?.response;
  const body = resp?.data;
  if (isDict(body)) {
    return { code: String(body.code ?? `HTTP_${resp?.status ?? 0}`), message: String(body.message ?? ''), status: Number(resp?.status ?? 0), data: isDict(body.data) ? body.data : null };
  }
  return { code: resp?.status ? `HTTP_${resp.status}` : 'NETWORK', message: '', status: Number(resp?.status ?? 0), data: null };
}

const CODE_TEXT: Record<string, string> = {
  SITE_MARKET_LICENSE_REQUIRED: '还没有购买或领取，或授权已失效，请先到应用市场购买 / 领取',
  SITE_MARKET_DISABLED: '主题与区块市场暂未开放服务商素材',
  SITE_MARKET_NOT_INSTALLABLE: '这个素材还没同步到渲染器或已下架，暂时不能应用',
  SITE_MARKET_NOT_PREVIEWABLE: '这个素材暂时只能看截图，不能在自己的站点上试穿',
  FEATURE_NOT_IN_PLAN: '当前套餐不含企业官网，请先升级套餐',
  SITE_NOT_FOUND: '还没有开通官网',
  SITE_ADMIN_ONLY: '只有企业管理员可以管理官网',
  SITE_REVISION_CONFLICT: '站点刚被别人改过，请刷新后再试',
};

export function siteMarketErrorText(error: unknown, fallback = '操作失败，请稍后再试'): string {
  const info = siteMarketErrorInfo(error);
  if (info.message && !/^HTTP_|^NETWORK$/.test(info.message)) return info.message;
  return CODE_TEXT[info.code] || (info.status === 429 ? '操作太频繁，请稍后再试' : fallback);
}

// ---------------------------------------------------------------------------------------------- 归一化

function str(v: unknown, d = ''): string {
  return typeof v === 'string' ? v : typeof v === 'number' ? String(v) : d;
}

function numOrNull(v: unknown): number | null {
  const n = typeof v === 'string' && v.trim() !== '' ? Number(v) : v;
  return typeof n === 'number' && Number.isFinite(n) ? n : null;
}

/** 只放 https 或站内相对地址（防 javascript: / data:；服务端也滤过一遍） */
export function safeImageUrl(v: unknown): string | null {
  const s = str(v);
  if (s.startsWith('https://') || (s.startsWith('/') && !s.startsWith('//'))) return s;
  return null;
}

const STATES: LicenseState[] = ['ACTIVE', 'FREE', 'EXPIRED', 'REVOKED', 'SUSPENDED', 'NONE'];

function toLicense(v: unknown): LicenseInfo {
  const d = isDict(v) ? v : {};
  const state = str(d.state).toUpperCase() as LicenseState;
  return { need: Boolean(d.need), state: STATES.includes(state) ? state : 'NONE', expires_at: str(d.expires_at) || null };
}

export function normalizeMarketItem(raw: unknown): MarketItem | null {
  if (!isDict(raw)) return null;
  const kind: MarketKind = raw.kind === 'section' ? 'section' : 'theme';
  const key = str(raw.key);
  if (!key) return null;
  const tokens: Record<string, string> = {};
  if (isDict(raw.tokens)) {
    Object.entries(raw.tokens).forEach(([k, v]) => {
      if (typeof v === 'string' && /^#[0-9a-fA-F]{3,8}$/.test(v)) tokens[k] = v;
    });
  }
  return {
    kind,
    key,
    title: str(raw.title, key),
    summary: str(raw.summary),
    cover: safeImageUrl(raw.cover),
    screenshots: (Array.isArray(raw.screenshots) ? raw.screenshots : []).map(safeImageUrl).filter((u): u is string => Boolean(u)),
    owner: str(raw.owner, 'platform'),
    owner_name: str(raw.owner_name),
    official: Boolean(raw.official ?? raw.owner === 'platform'),
    price_mode: raw.price_mode === 'free' ? 'free' : 'paid',
    price_from_cents: numOrNull(raw.price_from_cents),
    pricing_mode: str(raw.pricing_mode) || null,
    category: str(raw.category),
    industry: (Array.isArray(raw.industry) ? raw.industry : []).map((x) => str(x)).filter(Boolean),
    rating: numOrNull(raw.rating),
    sales: numOrNull(raw.sales),
    version: str(raw.version),
    product_code: str(raw.product_code) || null,
    product_id: numOrNull(raw.product_id),
    variants: (Array.isArray(raw.variants) ? raw.variants : [])
      .filter(isDict)
      .map((v) => ({ key: str(v.key), title: str(v.title, str(v.key)) }))
      .filter((v) => v.key),
    previewable: raw.previewable !== false,
    tokens,
    dark: Boolean(raw.dark),
    license: toLicense(raw.license),
    applied: Boolean(raw.applied),
    in_editor: Boolean(raw.in_editor),
  };
}

function normalizeMine(raw: unknown): MineItem | null {
  if (!isDict(raw) || !str(raw.key)) return null;
  return {
    kind: raw.kind === 'section' ? 'section' : 'theme',
    key: str(raw.key),
    title: str(raw.title, str(raw.key)),
    owner: str(raw.owner, 'platform'),
    official: Boolean(raw.official),
    product_code: str(raw.product_code) || null,
    license_id: numOrNull(raw.license_id),
    version: str(raw.version),
    license: toLicense(raw.license),
    in_editor: Boolean(raw.in_editor),
    installable: raw.installable !== false,
    checked_at: str(raw.checked_at) || null,
  };
}

function list<T>(v: unknown, fn: (x: unknown) => T | null): T[] {
  const arr = Array.isArray(v) ? v : isDict(v) && Array.isArray(v.items) ? v.items : [];
  return arr.map(fn).filter((x): x is T => x !== null);
}

// ---------------------------------------------------------------------------------------------- 真接口

function url(path: string): string {
  return `${getServiceBaseURL()}/api/v1/website/market${path}`;
}

function headers(): Record<string, string> {
  const h: Record<string, string> = { Accept: 'application/json', 'Content-Type': 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) h.Authorization = Authorization;
  return h;
}

function cleanQuery(q: object): Record<string, unknown> {
  const out: Record<string, unknown> = {};
  Object.entries(q).forEach(([k, v]) => {
    if (v !== undefined && v !== null && v !== '') out[k] = v;
  });
  return out;
}

const liveApi: SiteMarketApi = {
  async catalog(q) {
    const { data } = await axios.get(url(SITE_MARKET_PATHS.catalog), { headers: headers(), params: cleanQuery(q) });
    const d = unwrap<Dict>(data) || {};
    return {
      items: list(d.items, normalizeMarketItem),
      total: Number(d.total ?? 0),
      market_live: Boolean(d.market_live),
      site: isDict(d.site) ? { id: Number(d.site.id), theme: str(d.site.theme) || null } : null,
      partner_items_enabled: d.partner_items_enabled !== false,
    };
  },
  async mine() {
    const { data } = await axios.get(url(SITE_MARKET_PATHS.mine), { headers: headers() });
    return list(unwrap<Dict>(data)?.items, normalizeMine);
  },
  async refresh() {
    const { data } = await axios.post(url(SITE_MARKET_PATHS.refresh), {}, { headers: headers() });
    return list(unwrap<Dict>(data)?.items, normalizeMine);
  },
  async status() {
    const { data } = await axios.get(url(SITE_MARKET_PATHS.status), { headers: headers() });
    const d = unwrap<Dict>(data) || {};
    const problems = (Array.isArray(d.problems) ? d.problems : []).filter(isDict).map(
      (p): UsageProblem => ({
        kind: p.kind === 'section' ? 'section' : 'theme',
        key: str(p.key),
        title: str(p.title, str(p.key)),
        state: (STATES.includes(str(p.state) as LicenseState) ? str(p.state) : 'NONE') as LicenseState,
        expires_at: str(p.expires_at) || null,
        product_code: str(p.product_code) || null,
        pages: (Array.isArray(p.pages) ? p.pages : []).map((x: unknown) => str(x)),
        message: str(p.message),
      }),
    );
    return { site: isDict(d.site) ? { id: Number(d.site.id) } : null, problems, blocking: Boolean(d.blocking) };
  },
  async editorSections() {
    const { data } = await axios.get(url(SITE_MARKET_PATHS.editorSections), { headers: headers() });
    return (unwrap<Dict>(data)?.items ?? []).filter(isDict).map(
      (s: Dict): EditorSection => ({
        type: str(s.type),
        title: str(s.title, str(s.type)),
        description: str(s.description),
        owner: str(s.owner),
        available: Boolean(s.available),
        license: toLicense(s.license),
        usable: Boolean(s.usable),
        message: str(s.message),
      }),
    );
  },
  async removeEditorSection(key) {
    const { data } = await axios.delete(url(`${SITE_MARKET_PATHS.editorSections}/${encodeURIComponent(key)}`), { headers: headers() });
    unwrap(data);
  },
  async tryOn(req) {
    const { data } = await axios.post(url(SITE_MARKET_PATHS.tryOn), req, { headers: headers() });
    const d = unwrap<Dict>(data) || {};
    return { page: str(d.page, 'home'), config: isDict(d.config) ? d.config : {}, anchor: str(d.anchor) || null };
  },
  async apply(req) {
    const { data } = await axios.post(url(SITE_MARKET_PATHS.apply), req, { headers: headers() });
    const d = unwrap<Dict>(data) || {};
    return {
      kind: d.kind === 'section' ? 'section' : 'theme',
      key: str(d.key, req.key),
      applied: Boolean(d.applied),
      client_patch: isDict(d.client_patch) && str(d.client_patch.theme) ? { theme: str(d.client_patch.theme) } : null,
      revision: numOrNull(d.revision),
    };
  },
};

// ---------------------------------------------------------------------------------------------- 切换

// FD7：生产构建只走真接口；localStorage 切 mock 只在 pnpm dev 下生效，假数据不进 dist
function currentMode(): 'live' | 'mock' {
  if (!import.meta.env.DEV) return 'live';
  try {
    const v = typeof localStorage !== 'undefined' ? localStorage.getItem('jdy2_site_market_api') : null;
    if (v === 'mock' || v === 'live') return v;
  } catch {
    /* 隐私模式取不到 localStorage：按常量 */
  }
  return SITE_MARKET_API_MODE;
}

let mockApi: Promise<SiteMarketApi> | null = null;

/** 当前生效的实现（页面一律通过它调） */
export async function siteMarketApi(): Promise<SiteMarketApi> {
  if (currentMode() === 'live') return liveApi;
  if (import.meta.env.DEV) {
    if (!mockApi) mockApi = import('@/views/website/theme-market/components/mock-market').then((m) => m.createMockSiteMarketApi());
    return mockApi;
  }
  return liveApi;
}

export function isSiteMarketMock(): boolean {
  return currentMode() === 'mock';
}
