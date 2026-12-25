import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { DownloadError, type FetchChunk } from '@/components/data-release/release-download';
import { type ExportItem, type ExportList, normalizeItem, normalizeList } from '@/components/data-release/release-export-model';
import { getAuthorization } from '../request/shared';

/** 整包导出（契约 product/67 §18）。只有企业超级管理员本人；发起要短信验证，手机号不由页面传。没有免登录的下载链接 */
const BASE = '/api/v1/billing/release/exports';
const url = (p = '') => `${getServiceBaseURL()}${BASE}${p}`;

function headers(more: Record<string, string> = {}) {
  const h: Record<string, string> = { Accept: 'application/json', ...more };
  const Authorization = getAuthorization();
  if (Authorization) h.Authorization = Authorization;
  return h;
}
const json = { 'Content-Type': 'application/json' };
const body = (r: { data: unknown }) => (r.data as { data?: unknown } | null)?.data;
function must<T>(v: T | null): T {
  if (v === null) throw new Error('返回的内容看不懂，请稍后再试');
  return v;
}

export async function fetchExports(): Promise<ExportList> {
  return must(normalizeList(body(await axios.get(url(), { headers: headers(), timeout: 20_000 }))));
}
export async function fetchExport(id: number): Promise<ExportItem> {
  return must(normalizeItem(body(await axios.get(url(`/${id}`), { headers: headers(), timeout: 20_000 }))));
}
export async function cancelExport(id: number): Promise<void> {
  await axios.post(url(`/${id}/cancel`), {}, { headers: headers(json), timeout: 30_000 });
}
/** key 同一次发起不变：没收到结果再点一次，后端认得是同一次 */
export async function startExport(code: string, key: string): Promise<void> {
  await axios.post(url(), { verify_code: code }, { headers: headers({ ...json, 'Idempotency-Key': key }), timeout: 90_000 });
}
export async function sendExportCode(): Promise<{ mobile: string; resend: number }> {
  const d = (body(await axios.post(url('/code'), {}, { headers: headers(json), timeout: 90_000 })) ?? {}) as { mobile_masked?: unknown; resend_in?: unknown };
  return { mobile: typeof d.mobile_masked === 'string' ? d.mobile_masked : '', resend: typeof d.resend_in === 'number' && d.resend_in > 0 ? Math.min(600, d.resend_in) : 60 };
}

export function errorInfo(e: unknown): { status: number; code: string; reason: string; retryAfter: number } {
  const r = (e as { response?: { status?: number; data?: { code?: unknown; data?: { retry_after?: unknown; reason?: unknown } } } })?.response;
  const d = r?.data?.data;
  return { status: r?.status ?? 0, code: String(r?.data?.code ?? ''), reason: String(d?.reason ?? ''), retryAfter: typeof d?.retry_after === 'number' && d.retry_after > 0 ? d.retry_after : 0 };
}

const FATAL: Record<number, string> = { 401: '登录已过期，请重新登录后再下载', 403: '没有权限下载', 404: '这次导出现在打不开，请稍后再看，或联系平台', 409: '这一卷现在不能下载，请关掉窗口重新打开看看', 410: '这次导出已过期，不能再下载', 416: '这一卷的信息变了，请关掉窗口重新打开再试' };

/** 用 fetch 不用 axios：分段的错误自己处理，不弹公共的错误框 */
export function chunkFetcher(id: number, no: number): FetchChunk {
  return async (from, to, signal) => {
    const r = await fetch(url(`/${id}/parts/${no}`), { headers: headers({ Accept: '*/*', Range: `bytes=${from}-${to}` }), signal, cache: 'no-store', credentials: 'same-origin' });
    if (r.status === 206) return r.arrayBuffer();
    void r.body?.cancel().catch(() => undefined);
    if (FATAL[r.status]) throw new DownloadError(FATAL[r.status], false);
    if (r.status === 200) throw new DownloadError('下载服务不支持分段，请联系平台', false);
    const wait = Number(r.headers.get('Retry-After'));
    throw new DownloadError(r.status === 429 ? '下载太频繁了' : '服务暂时没有响应', true, wait > 0 ? Math.min(60, wait) * 1000 : 0);
  };
}
