import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/**
 * Q2 服务商素材工具（Partner Kit）工作台接口（契约 product/29 Q2；格式 product/site-handoff/Q2-包格式.md §7.4）。
 *
 *   /api/v1/website/kit/*   网关按 /api/v1/website/* 转发 site-service；身份 = 当前登录企业（必须是正常状态的服务商，企业管理员）。
 *
 * 前端只是编辑器：包内容的所有安全判断（模板 / CSS / 图片 / 行为属性）都在服务端做，这里不做任何「放行」判断。
 * 预览 HTML 只能放进 <iframe sandbox="allow-scripts" srcdoc>（不给 allow-same-origin），见 views/partner-center/site-kit。
 */

export class SiteKitError extends Error {
  constructor(
    public code: string,
    message: string,
    public data: unknown = null,
    public status?: number
  ) {
    super(message || code);
  }
}

function headers(json = true): Record<string, string> {
  const h: Record<string, string> = { Accept: 'application/json' };
  if (json) h['Content-Type'] = 'application/json';
  const Authorization = getAuthorization();
  if (Authorization) h.Authorization = Authorization;
  return h;
}

function unwrap<T>(body: unknown, status?: number): T {
  if (body && typeof body === 'object' && 'code' in body) {
    const env = body as { code: unknown; message?: string; data: T };
    if (env.code !== 'OK') throw new SiteKitError(String(env.code), env.message || '', env.data, status);
    return env.data;
  }
  return body as T;
}

export function toKitError(e: unknown): SiteKitError {
  if (e instanceof SiteKitError) return e;
  const res = (e as { response?: { status?: number; data?: { code?: string; message?: string; data?: unknown } } })?.response;
  if (res) {
    const b = res.data && typeof res.data === 'object' ? res.data : {};
    return new SiteKitError(String(b.code || `HTTP_${res.status}`), b.message || '请求失败', b.data ?? null, res.status);
  }
  return new SiteKitError('NETWORK', (e as Error)?.message || '网络错误');
}

const BASE = '/api/v1/website/kit';

async function call<T>(method: 'get' | 'post' | 'put' | 'delete', path: string, body?: unknown): Promise<T> {
  try {
    const url = `${getServiceBaseURL()}${BASE}${path}`;
    const cfg = { headers: headers() };
    const res =
      method === 'get' || method === 'delete'
        ? await axios[method](url, cfg)
        : await axios[method](url, body ?? {}, cfg);
    return unwrap<T>(res.data, res.status);
  } catch (e) {
    throw toKitError(e);
  }
}

async function upload<T>(path: string, form: FormData): Promise<T> {
  try {
    const res = await axios.post(`${getServiceBaseURL()}${BASE}${path}`, form, { headers: headers(false) });
    return unwrap<T>(res.data, res.status);
  } catch (e) {
    throw toKitError(e);
  }
}

// ---------------------------------------------------------------------------------------------- 类型

export type KitKind = 'section' | 'theme';
export const OFFICIAL_THEMES = ['steady-blue', 'tech-dark', 'clean-white'] as const;
export type OfficialTheme = (typeof OFFICIAL_THEMES)[number];
export const THEME_TEXT: Record<string, string> = { 'steady-blue': '稳重蓝', 'tech-dark': '科技黑', 'clean-white': '简洁白', theme: '主题样例页' };

export interface KitMe {
  partner_id: number;
  partner_name: string;
  enabled: boolean;
  limits: { zip_mb: number; files: number; images: number };
  official_themes: string[];
  behaviors: string[];
}

export interface KitIssue {
  file: string | null;
  line: number | null;
  path: string | null;
  code: string;
  message: string;
}

export interface KitPackageSummary {
  id: number;
  kind: KitKind;
  key: string;
  name: string;
  status: string;
  revision: number;
  latest_version_id: number | null;
  last_check: { ok: boolean; errors: number; warnings: number; at: string } | null;
  updated_at: string | null;
}

/** 文件表：文本文件是原文；图片是 "base64:<…>" */
export type KitFiles = Record<string, string>;

export interface KitPackageDetail extends KitPackageSummary {
  files: KitFiles;
}

export interface KitReport {
  ok: boolean;
  kind: KitKind | null;
  key: string | null;
  version: string | null;
  sha256: string | null;
  bytes: number;
  file_count: number;
  installed_key: string | null;
  errors: KitIssue[];
  warnings: KitIssue[];
  manifest: Record<string, unknown> | null;
  render: Record<string, { ok: boolean; bytes?: number; ms?: number; code?: string; error?: string }> | null;
}

export interface KitPreview {
  html: Record<string, string>;
  errors: KitIssue[];
  warnings: KitIssue[];
}

export type KitVersionStatus = 'submitted' | 'review' | 'listed' | 'rejected' | 'offline' | 'withdrawn';

/** Q1 市场侧状态快照（提交回包 market / 兜底查询 market_live），只展示，本地 status 以 Q1 回写为准 */
export interface KitMarketState {
  product_id?: number;
  product_code?: string;
  version_id?: number;
  review_id?: number;
  /** 提交回包：IN_REVIEW / NEEDS_LISTING / RELEASED / REJECTED；兜底查询：review / listed / rejected / offline */
  status?: string;
  review_status?: string;
  product_status?: string;
  reason?: string;
  blocked?: string[];
  checked_at?: string;
}

export interface KitVersion {
  id: number;
  package_id: number;
  kind: KitKind;
  key: string;
  seq: number;
  version: string;
  installed_key: string;
  sha256: string;
  bytes: number;
  status: KitVersionStatus;
  reason: string | null;
  note: string | null;
  market_product_id: number | null;
  market_version_id: number | null;
  market: KitMarketState | null;
  /** 版本列表里在途版本才有 */
  market_live?: KitMarketState | null;
  created_at: string | null;
  reviewed_at: string | null;
  installed_at: string | null;
}

export const VERSION_STATUS: Record<KitVersionStatus, { text: string; type: 'info' | 'warning' | 'success' | 'danger' }> = {
  submitted: { text: '已提交（等市场受理）', type: 'info' },
  review: { text: '审核中', type: 'warning' },
  listed: { text: '已上架', type: 'success' },
  rejected: { text: '已驳回', type: 'danger' },
  offline: { text: '已下架', type: 'info' },
  withdrawn: { text: '已撤回', type: 'info' },
};

const ERROR_TEXT: Record<string, string> = {
  SITE_KIT_DISABLED: '素材工具未开放',
  SITE_KIT_NOT_PARTNER: '当前企业不是正常状态的服务商，或你不是企业管理员',
  KIT_NOT_FOUND: '素材包不存在',
  KIT_KEY_EXISTS: '同类型下已有这个标识',
  KIT_TOO_MANY: '素材包数量已达上限',
  KIT_REVISION_CONFLICT: '内容已在别处被修改，请刷新后再改',
  KIT_CHECK_FAILED: '检查没通过，不能提交',
  KIT_VERSION_NOT_NEWER: '版本号必须比上一次提交的大（改 manifest.json 的 version）',
  KIT_IN_REVIEW: '上一个版本还在审核中',
  KIT_KEY_MISMATCH: 'manifest 里的 kind / key 和素材包不一致',
  KIT_IN_USE: '有审核中或已上架的版本，不能删除',
  KIT_ALREADY_SENT: '这个版本已经送到应用市场了',
  KIT_MARKET_UNAVAILABLE: '应用市场暂时不通，请稍后再试',
  KIT_IMAGE_INVALID: '只收 png / jpg / webp / gif（按文件内容判断，不收 SVG）',
};

export function kitErrorText(e: unknown): string {
  const err = toKitError(e);
  return ERROR_TEXT[err.code] || err.message || err.code;
}

/** 新素材首次提交：市场商品还没截图 / 规格 / 价格，要去伙伴中心「商品管理」补齐后自己提审 */
export function needsListing(v: Pick<KitVersion, 'status' | 'market'>): boolean {
  return v.status === 'submitted' && v.market?.status === 'NEEDS_LISTING';
}

/** 停在 submitted 且没送达市场（当时市场不通）→ 可「重新发送」 */
export function canResend(v: Pick<KitVersion, 'status' | 'market'>): boolean {
  return v.status === 'submitted' && !v.market;
}

/** 伙伴中心「商品管理」里这个商品（补截图 / 规格 / 价格、提审） */
export function marketProductLink(v: Pick<KitVersion, 'market_product_id'>): string {
  return v.market_product_id ? `/partner-center/market-products?product=${v.market_product_id}` : '/partner-center/market-products';
}

export function isBinaryPath(path: string): boolean {
  return /\.(png|jpe?g|webp|gif)$/i.test(path);
}

/** 文件表里的图片 → 可放进 <img> 的 data URI（只用于工作台缩略图） */
export function imageDataUri(path: string, content: string): string {
  const ext = (path.split('.').pop() || '').toLowerCase();
  const mime = ext === 'jpg' || ext === 'jpeg' ? 'image/jpeg' : `image/${ext}`;
  return `data:${mime};base64,${content.startsWith('base64:') ? content.slice(7) : ''}`;
}

// ---------------------------------------------------------------------------------------------- 接口

export const siteKitApi = {
  me: () => call<KitMe>('get', '/me'),
  list: () => call<{ items: KitPackageSummary[] }>('get', '/packages'),
  create: (body: { kind: KitKind; key: string; name: string; from: 'blank' | 'example' }) => call<KitPackageDetail>('post', '/packages', body),
  get: (id: number) => call<KitPackageDetail>('get', `/packages/${id}`),
  /** files：path → 内容；null = 删除该文件。revision 用来防覆盖（409 KIT_REVISION_CONFLICT） */
  putFiles: (id: number, files: Record<string, string | null>, revision?: number) =>
    call<{ revision: number; package: KitPackageSummary }>('put', `/packages/${id}/files`, { files, revision }),
  uploadImage: (id: number, file: File, name: string, dir: 'images' | 'screenshots' = 'images', revision?: number) => {
    const f = new FormData();
    f.append('file', file);
    f.append('name', name);
    f.append('dir', dir);
    if (revision) f.append('revision', String(revision));
    return upload<{ path: string; revision: number }>(`/packages/${id}/images`, f);
  },
  validate: (id: number) => call<KitReport>('post', `/packages/${id}/validate`),
  /** files 给了就预览未保存的改动（不落库） */
  preview: (id: number, theme?: string, files?: Record<string, string | null>) =>
    call<KitPreview>('post', `/packages/${id}/preview`, { theme, files }),
  submit: (id: number, note = '') => call<KitVersion>('post', `/packages/${id}/submit`, { note }),
  versions: (id: number) => call<{ items: KitVersion[] }>('get', `/packages/${id}/versions`),
  resend: (id: number, versionId: number) => call<KitVersion>('post', `/packages/${id}/versions/${versionId}/resend`),
  remove: (id: number) => call<{ deleted: boolean }>('delete', `/packages/${id}`),
  importZip: (file: File) => {
    const f = new FormData();
    f.append('file', file);
    return upload<KitPackageDetail & { warnings: KitIssue[] }>('/import', f);
  },
  /** 导出 zip：带登录头取 blob，再用临时链接触发下载 */
  async exportZip(id: number, filename: string): Promise<void> {
    try {
      const res = await axios.get(`${getServiceBaseURL()}${BASE}/packages/${id}/export`, { headers: headers(false), responseType: 'blob' });
      const url = URL.createObjectURL(res.data as Blob);
      const a = document.createElement('a');
      a.href = url;
      a.download = filename;
      a.click();
      setTimeout(() => URL.revokeObjectURL(url), 1000);
    } catch (e) {
      throw toKitError(e);
    }
  },
};
