import type { TemplateDoc } from '@zhenyin/engine';
import { withBase } from './base';

export class HttpError extends Error {
  constructor(public status: number, public code: string, message: string, public details?: any) {
    super(message);
  }
}

async function call<T>(method: string, url: string, body?: unknown, headers: Record<string, string> = {}): Promise<T> {
  const isForm = body instanceof FormData;
  const res = await fetch(withBase(url), {
    method,
    credentials: 'same-origin',
    headers: { ...(body !== undefined && !isForm ? { 'content-type': 'application/json' } : {}), ...headers },
    body: body === undefined ? undefined : isForm ? body : JSON.stringify(body),
  });
  const text = await res.text();
  let json: any = null;
  try {
    json = text ? JSON.parse(text) : null;
  } catch {
    /* 非 JSON 响应 */
  }
  if (!res.ok) throw new HttpError(res.status, json?.error?.code ?? 'http_error', json?.error?.message ?? `请求失败（HTTP ${res.status}）`, json?.error?.details);
  return json as T;
}

export interface AssetView {
  id: string;
  kind: 'image' | 'video' | 'audio';
  mime: string;
  size_bytes: number;
  width: number | null;
  height: number | null;
  duration: number | null;
  original_name: string | null;
  ref: string;
  url: string;
  created_at: string;
}

export interface RenderView {
  id: string;
  status: 'queued' | 'running' | 'succeeded' | 'failed' | 'canceled';
  progress: number;
  template_id: string;
  version: number | null;
  preview: boolean;
  cached: boolean;
  attempts: number;
  created_at: string;
  finished_at: string | null;
  output: null | { url: string; expires_at: string; size_bytes: number; width: number; height: number; duration: number };
  warnings: { code: string; message: string }[];
  error: null | { code: string; message: string };
  metadata: Record<string, unknown> | null;
  delivery: any;
}

export interface EditorLoad {
  template: { id: string; name: string; doc: TemplateDoc; rev: number; latest_version: number | null; updated_at: string };
  sample_video: AssetView | null;
  /** return_url：调用方在签发编辑链接时登记的回跳地址（发布后显示「返回」按钮），没有为 null */
  session: { mode: 'edit' | 'view'; expires_at: string; return_url?: string | null };
  /** 示例视频（底片）上传上限（MB），浏览器先校验 */
  limits?: { max_sample_mb?: number };
}

const EH = { 'x-zhenyin-editor': '1' };

export function editorApi(tpl: string) {
  const base = `/api/editor/${encodeURIComponent(tpl)}`;
  return {
    load: () => call<EditorLoad>('GET', base),
    save: (doc: TemplateDoc, rev: number, name?: string) => call<{ rev: number }>('PUT', `${base}/draft`, { doc, rev, name }, EH),
    publish: (rev: number) => call<{ version: number; warnings: { message: string }[] }>('POST', `${base}/publish`, { rev }, EH),
    assets: () => call<{ data: AssetView[] }>('GET', `${base}/assets`),
    upload: (file: File, purpose: 'image' | 'sample' | 'audio') => {
      const fd = new FormData();
      fd.append('purpose', purpose);
      fd.append('file', file);
      return call<AssetView>('POST', `${base}/assets`, fd, EH);
    },
    preview: (doc: TemplateDoc, values: Record<string, string>, start: number, duration: number) =>
      call<RenderView>('POST', `${base}/preview`, { doc, values, start, duration }, EH),
    render: (id: string) => call<RenderView>('GET', `${base}/renders/${encodeURIComponent(id)}`),
  };
}

export function v1Api(key: string) {
  const h = { authorization: `Bearer ${key}` };
  return {
    templates: () => call<{ data: any[] }>('GET', '/v1/templates?limit=50', undefined, h),
    template: (id: string) => call<any>('GET', `/v1/templates/${id}`, undefined, h),
    createTemplate: (name: string, aspect: string, aspect_policy: string) => call<any>('POST', '/v1/templates', { name, aspect, aspect_policy }, h),
    editorLink: (id: string) => call<{ url: string; expires_at: string }>('POST', `/v1/templates/${id}/editor-sessions`, {}, h),
    deleteTemplate: (id: string) => call<null>('DELETE', `/v1/templates/${id}`, undefined, h),
    assets: () => call<{ data: AssetView[] }>('GET', '/v1/assets?limit=50', undefined, h),
    upload: (file: File) => {
      const fd = new FormData();
      fd.append('file', file);
      return call<AssetView>('POST', '/v1/assets', fd, h);
    },
    renders: () => call<{ data: RenderView[] }>('GET', '/v1/renders?limit=30', undefined, h),
    createRender: (body: unknown, idem: string) => call<RenderView>('POST', '/v1/renders', body, { ...h, 'idempotency-key': idem }),
    cancel: (id: string) => call<RenderView>('POST', `/v1/renders/${id}/cancel`, {}, h),
  };
}
