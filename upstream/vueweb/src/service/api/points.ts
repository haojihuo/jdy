import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';
import { BillingApiError } from './billing';

/**
 * 统一点数（product/44，交接单 product/billing-handoff/PT-统一点数.md）。
 * 企业端 /api/v1/billing/points/*、平台后台 /api/v1/billing/admin/points/*，网关原样转给 billing-service。
 * billing 的信封是 {code:'OK', message, data}，和 billing.ts 一样自己拆，错误抛 BillingApiError。
 */

export namespace PointsApi {
  export interface Pack {
    id: number;
    pack_code: string;
    source: string;
    total: number;
    used: number;
    remaining: number;
    expires_at: string | null;
    remark: string | null;
  }

  export interface Overview {
    mode: boolean;
    exempt: boolean;
    edition: string | null;
    unlimited: boolean;
    available: number;
    held: number;
    monthly: { limit: number; used: number; remaining: number; resets_at: string };
    packs: Pack[];
    pack_remaining: number;
    month_used: number;
    month_refunded: number;
    by_action: { action: string | null; name: string; count: number; units: number; points: number }[];
    auto_topup: { enabled: boolean; pack_code: string; pack_name: string | null; pack_points: number; price_cents?: number };
    low: boolean;
    empty: boolean;
    legacy_hidden: string[];
    can_manage: boolean;
    is_super: boolean;
  }

  export interface Price {
    id: number;
    action: string;
    name: string;
    category: string | null;
    unit: string;
    points: number;
    min_points: number;
    extra_per_chars: number;
    extra_points: number;
    extra_max: number;
    billable: boolean;
    note: string | null;
    sort: number;
    effective_at: string;
    label: string;
    active?: boolean;
    scheduled?: Price | null;
    status?: number;
  }

  export interface SalePack {
    code: string;
    name: string;
    points: number;
    price_cents: number;
    cents_per_point: number;
    validity: string | null;
  }

  export interface Event {
    id: number;
    kind: string;
    kind_label: string;
    action: string | null;
    units: number;
    points: number;
    held: number;
    balance_after: number | null;
    user_id: number;
    service: string | null;
    description: string | null;
    order_no: string | null;
    delegated: boolean;
    created_at: string;
  }

  export interface ProxyOrder {
    order_no: string;
    customer_company_id: number;
    pack_code: string;
    points: number;
    amount_cents: number;
    pay_from: string | null;
    paid_at: string | null;
    duplicate?: boolean;
  }

  export interface AdminPack {
    code: string;
    name: string;
    points: number;
    price_cents: number;
    validity: string | null;
    min_edition_rank: number;
    status: number;
    sort: number;
  }

  export interface ReportRow {
    action: string | null;
    name: string;
    charges: number;
    points: number;
    refunds: number;
    cost_micros: number;
    costed: number;
  }
}

function headers(): Record<string, string> {
  const h: Record<string, string> = { Accept: 'application/json', 'Content-Type': 'application/json' };
  const auth = getAuthorization();
  if (auth) h.Authorization = auth;
  return h;
}

function unwrap<T>(body: unknown, status?: number): T {
  if (body && typeof body === 'object' && 'code' in body) {
    const env = body as { code: string; message?: string; data: T };
    if (env.code !== 'OK' && env.code !== 'ok' && env.code !== '0000') {
      throw new BillingApiError(String(env.code), env.message || '', env.data, status);
    }
    return env.data;
  }
  return body as T;
}

async function call<T>(method: 'get' | 'post' | 'put', path: string, body?: unknown, params?: object): Promise<T> {
  try {
    const res = await axios.request({
      method,
      url: `${getServiceBaseURL()}/api/v1/billing${path}`,
      headers: headers(),
      params,
      data: method === 'get' ? undefined : (body ?? {}),
    });
    return unwrap<T>(res.data, res.status);
  } catch (e) {
    // 4xx 带 billing 信封：转成 BillingApiError，页面统一出文案
    if (axios.isAxiosError(e) && e.response?.data && typeof e.response.data === 'object' && 'code' in e.response.data) {
      const d = e.response.data as { code: string; message?: string; data?: unknown };
      throw new BillingApiError(String(d.code), d.message || '', d.data, e.response.status);
    }
    throw e;
  }
}

// ---------------- 企业端 ----------------

let overviewCache: { at: number; data: PointsApi.Overview } | null = null;

export async function fetchPointsOverview(force = false) {
  if (!force && overviewCache && Date.now() - overviewCache.at < 15_000) return overviewCache.data;
  const data = await call<PointsApi.Overview>('get', '/points/overview');
  overviewCache = { at: Date.now(), data };
  return data;
}

export function fetchPointsPrices() {
  return call<{ prices: PointsApi.Price[]; packs: PointsApi.SalePack[]; mode: boolean }>('get', '/points/prices');
}

export function fetchPointsEvents(params: { month?: string; kind?: string; action?: string; page?: number; limit?: number }) {
  return call<{ items: PointsApi.Event[]; total: number; page: number; limit: number }>('get', '/points/events', undefined, params);
}

/** 导出 CSV：带登录头下载成文件 */
export async function downloadPointsEvents(params: { month?: string; kind?: string; action?: string }) {
  const res = await axios.get(`${getServiceBaseURL()}/api/v1/billing/points/events/export`, { headers: headers(), params, responseType: 'blob' });
  const url = URL.createObjectURL(res.data as Blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = `点数明细-${params.month ?? ''}.csv`;
  a.click();
  window.setTimeout(() => URL.revokeObjectURL(url), 2000);
}

export function quotePoints(action: string, units = 1) {
  return call<{ action: string; points: number; available: number; enough: boolean; free?: boolean }>('post', '/points/quote', { action, units });
}

export function savePointsSettings(body: { auto_topup: boolean; pack_code?: string | null }) {
  overviewCache = null;
  return call<{ auto_topup: boolean; pack_code: string }>('put', '/points/settings', body);
}

export function createProxyPointsOrder(body: { customer_company_id: number; pack_code: string; qty: number; pay_from?: 'MAIN' | 'PREPAID'; idempotency_key: string }) {
  return call<PointsApi.ProxyOrder>('post', '/points/proxy-orders', body);
}

export function fetchProxyPointsOrders() {
  return call<{ items: PointsApi.ProxyOrder[] }>('get', '/points/proxy-orders');
}

// ---------------- 平台后台 ----------------

export function fetchAdminPointPrices() {
  return call<{ mode: boolean; current: PointsApi.Price[]; history: PointsApi.Price[]; raise_notice_days: number }>('get', '/admin/points/prices');
}

export function scheduleAdminPointPrice(body: Partial<Omit<PointsApi.Price, 'effective_at'>> & { action: string; points: number; effective_at?: string | null }) {
  return call<PointsApi.Price>('post', '/admin/points/prices', body);
}

export function cancelAdminPointPrice(id: number) {
  return call<{ cancelled: boolean }>('post', `/admin/points/prices/${id}/cancel`);
}

export function fetchAdminPointMonthly() {
  return call<{ items: { edition_code: string; name: string; sellable: boolean; points: number }[] }>('get', '/admin/points/monthly');
}

export function saveAdminPointMonthly(items: { edition_code: string; points: number }[]) {
  return call<unknown>('put', '/admin/points/monthly', { items });
}

export function fetchAdminPointPacks() {
  return call<{ items: PointsApi.AdminPack[] }>('get', '/admin/points/packs');
}

export function saveAdminPointPacks(items: Pick<PointsApi.AdminPack, 'code' | 'name' | 'points' | 'price_cents' | 'status'>[]) {
  return call<unknown>('put', '/admin/points/packs', { items });
}

export function fetchAdminPointReport(month?: string) {
  return call<{ month: string; items: PointsApi.ReportRow[] }>('get', '/admin/points/report', undefined, month ? { month } : undefined);
}
