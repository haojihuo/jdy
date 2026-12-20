import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/**
 * 开票接口（H5 2026-12-20）：
 *   企业端 /api/v1/billing/invoice/*        费用中心 → 发票（企业超管 / 财务管理员）
 *   平台端 /api/v1/billing/admin/invoice/*  平台管理 → 财务审核 → 开票（平台超管 / 开票审核人；改配置只有平台超管）
 * billing 统一返回 {code: 'OK', message, data}；code 不是 OK 就抛 InvoiceApiError。金额一律「分」。
 * 发票文件只能经接口带登录令牌下载（不暴露文件地址），这里拿 Blob 再触发浏览器保存。
 */

export class InvoiceApiError extends Error {
  code: string;

  data: unknown;

  constructor(code: string, message: string, data?: unknown) {
    super(message || code);
    this.name = 'InvoiceApiError';
    this.code = code;
    this.data = data;
  }
}

export interface InvoiceTitle {
  id: number;
  title_type: 'enterprise' | 'personal';
  name: string;
  tax_no: string | null;
  address: string | null;
  phone: string | null;
  bank_name: string | null;
  bank_account: string | null;
  email: string | null;
  is_default: boolean;
}

export interface InvoiceSource {
  source_type: 'ORDER' | 'RECHARGE';
  source_no: string;
  category: string;
  category_label: string;
  title: string;
  order_type: string;
  paid_at: string | null;
  gross_cents: number;
  refunded_cents: number;
  partner_cents: number;
  gift_cents: number;
  net_cents: number;
  committed_cents: number;
  issued_cents: number;
  in_progress_cents: number;
  remaining_cents: number;
  red_needed_cents: number;
  item_name: string;
  tax_rate_bp: number;
}

export interface InvoiceSummary {
  enabled: boolean;
  seller_configured: boolean;
  seller: { name: string; tax_no: string } | null;
  blocked_reason: string | null;
  basis: 'CONSUME' | 'RECHARGE';
  basis_label: string;
  allow_gift: boolean;
  types: { code: string; label: string }[];
  special_requires_cert: boolean;
  min_amount_cents: number;
  apply_within_days: number;
  need_review: boolean;
  email_channel: boolean;
  email_note: string;
  totals: { available_cents: number; in_progress_cents: number; issued_cents: number; red_needed_cents: number };
}

export interface InvoiceCheck {
  field: string;
  label: string;
  expected: string;
  actual: string;
  ok: boolean;
}

export interface InvoiceRecord {
  id: number;
  direction: 'BLUE' | 'RED';
  invoice_no: string;
  issue_date: string | null;
  total_cents: number;
  tax_cents: number;
  status: string;
  has_pdf: boolean;
  has_xml: boolean;
  red_confirm_no: string | null;
  red_reason: string | null;
  verify: { ok: boolean; checks?: InvoiceCheck[]; test_marker?: boolean } | null;
}

export interface InvoiceApplication {
  id: number;
  application_no: string;
  company_id: number;
  basis: string;
  invoice_type: string;
  invoice_type_label: string;
  buyer_name: string;
  buyer_tax_no: string | null;
  amount_cents: number;
  tax_cents: number;
  email: string | null;
  remark: string | null;
  status: string;
  status_label: string;
  source: string;
  issue_mode: string;
  issue_note: string | null;
  cert_status: string | null;
  reject_reason: string | null;
  delivery_note: string | null;
  applicant_user_id: number;
  auditor_user_id: number;
  created_at: string | null;
  audited_at: string | null;
  issued_at: string | null;
  red_at: string | null;
  red_needed_cents: number;
  title_snapshot?: Record<string, unknown>;
  items?: {
    source_type: string;
    source_no: string;
    category: string;
    category_label: string;
    item_name: string;
    tax_rate_bp: number;
    amount_cents: number;
    tax_cents: number;
    active: boolean;
  }[];
  invoices?: InvoiceRecord[];
}

export interface InvoiceSettingsValues {
  enabled: boolean;
  issue_mode: 'manual' | 'auto';
  auto_provider: string;
  seller: { name: string; tax_no: string; taxpayer_type: string; address_phone: string; bank_account: string };
  types: { digital_normal: boolean; digital_special: boolean };
  special_requires_cert: boolean;
  uncertified_normal_allowed: boolean;
  tax_map: Record<string, { item_name: string; rate_bp: number }>;
  allow_recharge: boolean;
  allow_gift: boolean;
  min_amount_cents: number;
  apply_within_days: number;
  need_review: boolean;
  reviewer_user_ids: number[];
}

export interface InvoiceSettingsView {
  values: InvoiceSettingsValues;
  defaults: InvoiceSettingsValues;
  version: number;
  updated_at: string | null;
  updated_by_name: string | null;
  saved: boolean;
  categories: Record<string, string>;
  types: Record<string, string>;
  providers: { code: string; label: string; ready: boolean }[];
}

export interface Paged<T> {
  items: T[];
  total: number;
}

function headers(json = true): Record<string, string> {
  const h: Record<string, string> = { Accept: 'application/json' };
  if (json) h['Content-Type'] = 'application/json';
  const Authorization = getAuthorization();
  if (Authorization) h.Authorization = Authorization;
  return h;
}

function unwrap<T>(body: unknown): T {
  if (body && typeof body === 'object' && 'code' in body) {
    const env = body as { code: string; message?: string; data: T };
    if (env.code !== 'OK' && env.code !== 'ok') throw new InvoiceApiError(String(env.code), env.message || '', env.data);
    return env.data;
  }
  return body as T;
}

async function call<T>(method: 'get' | 'post' | 'put' | 'delete', path: string, body?: unknown, params?: Record<string, unknown>): Promise<T> {
  try {
    const res = await axios.request({
      method,
      url: `${getServiceBaseURL()}/api/v1/billing${path}`,
      headers: headers(!(body instanceof FormData)),
      data: method === 'get' ? undefined : (body ?? {}),
      params,
    });
    return unwrap<T>(res.data);
  } catch (e) {
    const resp = (e as { response?: { data?: unknown } }).response;
    if (resp?.data && typeof resp.data === 'object' && 'code' in (resp.data as object)) {
      const d = resp.data as { code: string; message?: string; data?: unknown };
      throw new InvoiceApiError(String(d.code), d.message || '', d.data);
    }
    throw e;
  }
}

export function invoiceErrorText(e: unknown, fallback = '操作失败，请稍后重试'): string {
  if (e instanceof InvoiceApiError) return e.message || fallback;
  const msg = (e as { message?: string })?.message;
  return msg && !/status code|Network Error/i.test(msg) ? msg : fallback;
}

export function yuan(cents: number | null | undefined): string {
  const c = Number(cents ?? 0);
  return `¥${(c / 100).toLocaleString('zh-CN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
}

export function rateText(bp: number | null | undefined): string {
  const v = Number(bp ?? 0) / 100;
  return `${Number.isInteger(v) ? v : v.toFixed(2)}%`;
}

export function timeText(v: string | null | undefined): string {
  if (!v) return '—';
  const d = new Date(v);
  if (Number.isNaN(d.getTime())) return v;
  const p = (n: number) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())} ${p(d.getHours())}:${p(d.getMinutes())}`;
}

export const INVOICE_STATUS_TONE: Record<string, 'info' | 'warning' | 'success' | 'danger' | 'primary'> = {
  SUBMITTED: 'warning',
  APPROVED: 'primary',
  ISSUED: 'success',
  REJECTED: 'danger',
  WITHDRAWN: 'info',
  RED: 'info',
};

/** 拿文件（带登录令牌），触发浏览器保存 */
async function saveFile(path: string, fallbackName: string): Promise<void> {
  const res = await axios.get<Blob>(`${getServiceBaseURL()}/api/v1/billing${path}`, { headers: headers(false), responseType: 'blob' });
  const blob = res.data;
  if (!(blob instanceof Blob) || blob.size === 0 || blob.type.includes('json')) {
    let msg = '文件下载失败';
    try {
      const j = JSON.parse(await blob.text());
      msg = j.message || msg;
    } catch {
      // ignore
    }
    throw new Error(msg);
  }
  const cd = String(res.headers['content-disposition'] ?? '');
  const m = /filename\*=UTF-8''([^;]+)/i.exec(cd);
  const name = m ? decodeURIComponent(m[1]) : fallbackName;
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = name;
  document.body.appendChild(a);
  a.click();
  a.remove();
  window.setTimeout(() => URL.revokeObjectURL(url), 30_000);
}

// ---------------- 企业端 ----------------

export const fetchInvoiceSummary = () => call<InvoiceSummary>('get', '/invoice/summary');
export const fetchInvoiceSources = () => call<{ items: InvoiceSource[] }>('get', '/invoice/sources').then((r) => r.items);
export const fetchInvoiceTitles = () => call<{ items: InvoiceTitle[] }>('get', '/invoice/titles').then((r) => r.items);
export const createInvoiceTitle = (t: Partial<InvoiceTitle>) => call<InvoiceTitle>('post', '/invoice/titles', t);
export const updateInvoiceTitle = (id: number, t: Partial<InvoiceTitle>) => call<InvoiceTitle>('put', `/invoice/titles/${id}`, t);
export const deleteInvoiceTitle = (id: number) => call<{ deleted: boolean }>('delete', `/invoice/titles/${id}`);
export const setDefaultInvoiceTitle = (id: number) => call<{ items: InvoiceTitle[] }>('post', `/invoice/titles/${id}/default`);
export const fetchInvoiceApplications = (params: { status?: string; page?: number; per_page?: number }) =>
  call<Paged<InvoiceApplication>>('get', '/invoice/applications', undefined, params);
export const fetchInvoiceApplication = (id: number) => call<InvoiceApplication>('get', `/invoice/applications/${id}`);
export const applyInvoice = (body: { title_id: number; invoice_type: string; source_nos: string[]; email?: string; remark?: string }) =>
  call<InvoiceApplication>('post', '/invoice/applications', body);
export const withdrawInvoice = (id: number) => call<InvoiceApplication>('post', `/invoice/applications/${id}/withdraw`);
export const downloadInvoiceFile = (invoice: InvoiceRecord, kind: 'pdf' | 'xml') =>
  saveFile(`/invoice/invoices/${invoice.id}/file/${kind}`, `发票-${invoice.invoice_no}.${kind}`);

// ---------------- 平台端 ----------------

export const fetchInvoiceSettings = () => call<InvoiceSettingsView>('get', '/admin/invoice/settings');
export const saveInvoiceSettings = (version: number, values: InvoiceSettingsValues) =>
  call<InvoiceSettingsView>('put', '/admin/invoice/settings', { version, values });
export const fetchInvoiceCounts = () => call<{ submitted: number; approved: number; needs_red: number }>('get', '/admin/invoice/counts');
export const fetchAdminInvoiceApplications = (params: { status?: string; page?: number; per_page?: number; keyword?: string }) =>
  call<Paged<InvoiceApplication>>('get', '/admin/invoice/applications', undefined, params);
export const fetchAdminInvoiceApplication = (id: number) => call<InvoiceApplication>('get', `/admin/invoice/applications/${id}`);
export const approveInvoice = (id: number) => call<InvoiceApplication>('post', `/admin/invoice/applications/${id}/approve`);
export const rejectInvoice = (id: number, reason: string) => call<InvoiceApplication>('post', `/admin/invoice/applications/${id}/reject`, { reason });
export function issueInvoice(id: number, pdf: File, xml: File) {
  const fd = new FormData();
  fd.append('pdf', pdf);
  fd.append('xml', xml);
  return call<InvoiceApplication>('post', `/admin/invoice/applications/${id}/issue`, fd);
}
export function redInvoice(invoiceId: number, body: { red_invoice_no?: string; red_confirm_no?: string; reason: string }, xml?: File | null) {
  const fd = new FormData();
  Object.entries(body).forEach(([k, v]) => {
    if (v) fd.append(k, v);
  });
  if (xml) fd.append('xml', xml);
  return call<InvoiceApplication>('post', `/admin/invoice/invoices/${invoiceId}/red`, fd);
}
export const downloadAdminInvoiceFile = (invoice: InvoiceRecord, kind: 'pdf' | 'xml') =>
  saveFile(`/admin/invoice/invoices/${invoice.id}/file/${kind}`, `发票-${invoice.invoice_no}.${kind}`);
