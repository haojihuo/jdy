import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '@/service/request/shared';

/**
 * Q1 · 官网素材（契约 product/29 §1 Q1；后端 market-service app/Modules/SiteItems，交接 product/site-handoff/Q1.md）。
 *   企业端  GET /api/v1/market/site-items/{code}[/shots/{n}|/preview]
 *   平台端  GET /api/v1/market/admin/reviews/{id}/site-item | site-shots/{n}
 *   官网    GET /api/v1/website/site（S1，取当前主题做「适用于你的官网」）
 * market-service 回 {code:'OK', message, data}；截图是图片流（带登录头，用 blob 转 object URL 显示）。
 */

const enc = encodeURIComponent;

function headers(): Record<string, string> {
  const h: Record<string, string> = { Accept: 'application/json' };
  const a = getAuthorization();
  if (a) h.Authorization = a;
  return h;
}

function unwrap<T>(body: any): T {
  if (body && typeof body === 'object' && 'code' in body) {
    if (body.code !== 'OK' && body.code !== 'ok' && body.code !== '0000') {
      const e = new Error(body.message || body.code) as Error & { code?: string };
      e.code = String(body.code);
      throw e;
    }
    return body.data as T;
  }
  return body as T;
}

async function get<T>(path: string, params?: Record<string, unknown>): Promise<T> {
  const res = await axios.get(`${getServiceBaseURL()}${path}`, { headers: headers(), params });
  return unwrap<T>(res.data);
}

async function blobUrl(path: string): Promise<string | null> {
  try {
    const res = await axios.get(`${getServiceBaseURL()}${path}`, { headers: headers(), responseType: 'blob' });
    const b = res.data as Blob;
    return /^image\/(png|jpeg|gif|webp)$/.test(b.type) ? URL.createObjectURL(b) : null;
  } catch {
    return null;
  }
}

export interface SitePackage {
  id: number;
  version_id: number;
  version: string | null;
  review_status: string | null;
  kind: 'theme' | 'section';
  item_key: string;
  site_key: string;
  section_type: string | null;
  variants: string[];
  themes: string[];
  screenshot_count: number;
  builtin: boolean;
  sha256: string | null;
  bytes: number;
  owner: string;
  released_at?: string | null;
  changelog?: string | null;
  check_status?: string;
  check?: { ok?: boolean; status?: string; kit?: string; errors?: Issue[]; warnings?: Issue[]; preview?: { source: string; items: PreviewItem[] } } | null;
  checked_at?: string | null;
}

export interface Issue {
  path: string;
  code: string;
  message: string;
}

export interface PreviewItem {
  theme: string;
  device: 'desktop' | 'mobile';
  ok: boolean;
  url?: string | null;
  html?: string | null;
  error?: string | null;
}

export interface PreviewResult {
  builtin: boolean;
  theme_key?: string | null;
  source: string;
  items: PreviewItem[];
  themes?: string[];
  error?: string;
}

export interface SiteItemInfo {
  product: { id: number; code: string; title: string; subtype: string; kind: 'theme' | 'section'; owner: string };
  package: SitePackage | null;
  license: { license_id: number; license_no: string; type: string; state: string; valid: boolean; expires_at: string | null } | null;
  official_free: boolean;
  needs_feature: string;
}

export interface SiteReviewInfo {
  review: { id: number; review_no: string; stage: string; status: string; flags: string[]; level: string };
  package: SitePackage;
  official_themes: string[];
  previous: { package_id: number; version: string } | null;
  preview?: PreviewResult;
}

export const SITE_SUBTYPES = ['site_theme', 'site_section'];

/** 商品是不是官网主题 / 区块 */
export function isSiteItem(p?: { product_type?: string | null; template_subtype?: string | null } | null): boolean {
  return !!p && p.product_type === 'TEMPLATE' && SITE_SUBTYPES.includes(String(p.template_subtype ?? ''));
}

export const THEME_NAMES: Record<string, string> = { 'steady-blue': '稳重蓝', 'clean-white': '简约白', 'tech-dark': '科技深色' };

export function themeName(k: string): string {
  return k === '*' ? '全部主题' : (THEME_NAMES[k] ?? k);
}

export const FLAG_LABELS: Record<string, string> = {
  SITE_ITEM: '官网素材',
  KIT_STUB: '素材校验服务未上线（只过了市场侧本地规则，请仔细看模板与样式）',
  PREVIEW_UNAVAILABLE: '预览渲染不可用',
  SITE_WARN: '自动检查有提醒',
  DUPLICATE_SUSPECTED: '与其他服务商的包完全相同（疑似重复上架）',
};

export function fetchSiteItem(code: string) {
  return get<SiteItemInfo>(`/api/v1/market/site-items/${enc(code)}`);
}

export function fetchSiteItemPreview(code: string, device?: string) {
  return get<PreviewResult>(`/api/v1/market/site-items/${enc(code)}/preview`, device ? { device } : undefined);
}

export function siteItemShot(code: string, n: number) {
  return blobUrl(`/api/v1/market/site-items/${enc(code)}/shots/${n}`);
}

export function fetchSiteReview(reviewId: number) {
  return get<SiteReviewInfo>(`/api/v1/market/admin/reviews/${reviewId}/site-item`);
}

export function siteReviewShot(reviewId: number, n: number) {
  return blobUrl(`/api/v1/market/admin/reviews/${reviewId}/site-shots/${n}`);
}

/** S1 企业官网：当前站点（没开通 404 SITE_NOT_FOUND；没有 f_website 时 403） → 只取主题键 */
export async function fetchMySiteTheme(): Promise<{ state: 'ok' | 'none' | 'no_feature' | 'unknown'; theme?: string }> {
  try {
    const res = await axios.get(`${getServiceBaseURL()}/api/v1/website/site`, { headers: headers() });
    const d = (res.data?.data ?? res.data) as Record<string, any>;
    const theme = d?.config?.theme ?? d?.site?.theme;
    return theme ? { state: 'ok', theme: String(theme) } : { state: 'unknown' };
  } catch (e: any) {
    const status = e?.response?.status;
    const code = e?.response?.data?.code;
    if (status === 404 || code === 'SITE_NOT_FOUND') return { state: 'none' };
    if (status === 403 || code === 'FEATURE_NOT_IN_PLAN') return { state: 'no_feature' };
    return { state: 'unknown' };
  }
}
