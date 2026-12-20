import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { PartnerApiError } from './partner-core';
import { getAuthorization } from '../request/shared';

/**
 * PV · 服务商推广视频（契约 product/19；方案 product/18 §2.1）。
 *   合作伙伴中心「推广」页：/api/v1/partner/promo/**
 *   平台端「推广模板」页：  /api/v1/partner/admin/promo/**
 * partner-service 回 {code:'OK', message, data}，照 partner-sandbox.ts 用裸 axios 自己拆信封，错误统一抛 PartnerApiError
 * （页面交给 handlePartnerError）。类型只在本文件声明，不改全局 typings。
 * 下载 / 预览拿到的是签名链接（/api/v1/partner-public/promo/files/...，10 分钟有效），直接 window.open。
 */

const P = '/api/v1/partner/promo';
const A = '/api/v1/partner/admin/promo';

export type PromoRenderStatus = 'queued' | 'rendering' | 'fetching' | 'ready' | 'failed' | 'expired';

export interface SignedLink {
  url: string;
  expires_at: string;
}

export interface PromoSettings {
  phone: string | null;
  contact: string | null;
  city: string | null;
  updated_at?: string | null;
}

export interface PromoOverview {
  eligible: boolean;
  referral: { ready: boolean; code: string | null; url: string | null };
  settings: PromoSettings;
  daily: { limit: number; used: number };
  retention_days: number;
  can_edit_settings: boolean;
}

export interface PromoTemplateCard {
  id: number;
  title: string;
  category: string;
  aspect: string;
  duration: number | null;
  version: number;
  cover: SignedLink | null;
  my_last_render: { id: number; status: PromoRenderStatus } | null;
}

export interface PromoRender {
  id: number;
  template_id: number;
  template_version: number;
  s: string;
  status: PromoRenderStatus;
  progress: number;
  error: { code: string; message: string | null } | null;
  size_bytes: number | null;
  duration: number | null;
  source: 'manual' | 'batch';
  created_at: string | null;
  finished_at: string | null;
  expires_at: string | null;
  title?: string;
  aspect?: string;
  template_listed?: boolean;
  stale?: boolean;
  stale_reason?: string | null;
  can_regenerate?: boolean;
}

export interface PromoFunnel {
  from: string;
  to: string;
  s: string | null;
  ready: boolean;
  funnel: Record<'clicks' | 'tickets' | 'registered' | 'companies' | 'bound' | 'effective', number>;
}

export interface PromoVariable {
  key: string;
  label: string;
  type: 'text' | 'image' | 'audio';
  required: boolean;
  max_len: number | null;
  default?: string | null;
}

export interface PromoVarMapItem {
  source: string;
  value?: string;
  auto?: boolean;
}

export type PromoTemplateStatus = 'DRAFT' | 'PREVIEWED' | 'LISTED' | 'UNLISTED';

export interface PromoAdminTemplate {
  id: number;
  zy_template_id: string;
  title: string;
  category: string;
  aspect: string;
  duration: number | null;
  roles: string[];
  status: PromoTemplateStatus;
  synced_version: number | null;
  listed_version: number | null;
  has_new_version: boolean;
  preview_status: string | null;
  preview_error: string | null;
  precompute: boolean;
  precompute_done_at: string | null;
  listed_at: string | null;
  updated_at: string | null;
  has_cover: boolean;
  // 详情才有
  variables?: PromoVariable[];
  var_map?: Record<string, PromoVarMapItem>;
  issues?: { key: string; message: string }[];
  preview_current?: boolean;
  sources?: Record<'text' | 'image' | 'audio', string[]>;
  source_labels?: Record<string, string>;
  base?: { asset_id?: string; video_url?: string };
  renders?: number;
}

function headers(json = true): Record<string, string> {
  const h: Record<string, string> = { Accept: 'application/json' };
  if (json) h['Content-Type'] = 'application/json';
  const Authorization = getAuthorization();
  if (Authorization) h.Authorization = Authorization;
  return h;
}

function isEnvelope(body: unknown): body is { code: unknown; message?: string; data?: unknown } {
  return Boolean(body && typeof body === 'object' && 'code' in (body as object));
}

async function request<T>(
  method: 'get' | 'post' | 'put',
  url: string,
  body?: unknown,
  params?: Record<string, unknown>,
  timeout?: number,
): Promise<T> {
  const multipart = typeof FormData !== 'undefined' && body instanceof FormData;
  try {
    const res = await axios.request({
      method,
      url: `${getServiceBaseURL()}${url}`,
      headers: headers(!multipart),
      params,
      timeout,
      data: method === 'get' ? undefined : (body ?? {}),
    });
    const env = res.data;
    if (isEnvelope(env)) {
      const code = String(env.code);
      if (code !== 'OK' && code !== 'ok' && code !== '0000') {
        throw new PartnerApiError(code, env.message || '', env.data, res.status);
      }
      return env.data as T;
    }
    return env as T;
  } catch (e) {
    if (axios.isAxiosError(e) && e.response && isEnvelope(e.response.data)) {
      const env = e.response.data;
      throw new PartnerApiError(String(env.code), env.message || '', env.data, e.response.status);
    }
    throw e;
  }
}

// ---------------- 合作伙伴中心「推广」 ----------------

export const fetchPromoOverview = () => request<PromoOverview>('get', `${P}/overview`);

export const fetchPromoTemplates = (q: { category?: string; aspect?: string } = {}) =>
  request<{ items: PromoTemplateCard[]; categories: string[] }>('get', `${P}/templates`, undefined, q);

export const generatePromo = (templateId: number) =>
  request<{ render: PromoRender; reused: boolean; daily: { limit: number; used: number } }>(
    'post',
    `${P}/templates/${templateId}/generate`,
  );

export const fetchPromoRenders = () => request<{ items: PromoRender[] }>('get', `${P}/renders`);

export const fetchPromoRender = (id: number) => request<PromoRender>('get', `${P}/renders/${id}`);

export const fetchPromoDownloadLink = (id: number) => request<SignedLink>('post', `${P}/renders/${id}/download-link`);

export const fetchPromoSettings = () => request<PromoSettings>('get', `${P}/settings`);

export const savePromoSettings = (body: { phone: string; contact: string; city: string }) =>
  request<PromoSettings>('put', `${P}/settings`, body);

export const fetchPromoFunnel = (q: { from?: string; to?: string; s?: string }) =>
  request<PromoFunnel>('get', `${P}/funnel`, undefined, q);

// ---------------- 平台端「推广模板」 ----------------

export const fetchAdminPromoTemplates = (q: { status?: string; zy_template?: string } = {}) =>
  request<{ items: PromoAdminTemplate[]; roles: { code: string; name: string }[]; zhenyin_configured: boolean }>(
    'get',
    `${A}/templates`,
    undefined,
    q,
  );

export const fetchAdminPromoTemplate = (id: number) => request<PromoAdminTemplate>('get', `${A}/templates/${id}`);

/** 底片二选一：video（文件，最大约 500MB）或 video_url（https） */
export function createAdminPromoTemplate(d: {
  title: string;
  aspect: string;
  category: string;
  roles: string[];
  video?: File | null;
  video_url?: string;
}) {
  const fd = new FormData();
  fd.append('title', d.title);
  fd.append('aspect', d.aspect);
  fd.append('category', d.category);
  d.roles.forEach((r) => fd.append('roles[]', r));
  if (d.video) fd.append('video', d.video);
  if (d.video_url) fd.append('video_url', d.video_url);
  return request<{ template: PromoAdminTemplate; editor_url: string; editor_url_expires_at: string | null }>(
    'post',
    `${A}/templates`,
    fd,
    undefined,
    30 * 60 * 1000,
  );
}

export const updateAdminPromoTemplate = (
  id: number,
  body: Partial<{ title: string; category: string; roles: string[]; var_map: Record<string, PromoVarMapItem> }>,
) => request<PromoAdminTemplate>('put', `${A}/templates/${id}`, body);

export const fetchPromoEditorLink = (id: number, mode: 'edit' | 'view' = 'edit') =>
  request<{ url: string; expires_at: string | null; mode: string }>('post', `${A}/templates/${id}/editor-link`, { mode });

export const syncAdminPromoTemplate = (id: number) => request<PromoAdminTemplate>('post', `${A}/templates/${id}/sync`);

export const previewAdminPromoTemplate = (id: number, subjectId?: number | null) =>
  request<PromoAdminTemplate>('post', `${A}/templates/${id}/preview`, subjectId ? { subject_id: subjectId } : {});

export const refreshAdminPromoPreview = (id: number) =>
  request<PromoAdminTemplate>('post', `${A}/templates/${id}/preview/refresh`);

export const fetchAdminPromoFileLink = (id: number, kind: 'preview' | 'cover') =>
  request<SignedLink>('post', `${A}/templates/${id}/file-link`, { kind });

export function uploadAdminPromoCover(id: number, file: File) {
  const fd = new FormData();
  fd.append('cover', file);
  return request<PromoAdminTemplate>('post', `${A}/templates/${id}/cover`, fd);
}

export const listAdminPromoTemplate = (id: number, precompute: boolean) =>
  request<PromoAdminTemplate>('post', `${A}/templates/${id}/list`, { precompute });

export const unlistAdminPromoTemplate = (id: number) => request<PromoAdminTemplate>('post', `${A}/templates/${id}/unlist`);
