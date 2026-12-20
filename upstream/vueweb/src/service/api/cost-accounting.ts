import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/**
 * 平台端「成本核算」接口（product/billing-handoff/CC-成本核算器.md）。
 * 网关 /api/v1/billing/admin/cost/* 原样转发到 billing-service；只有平台企业的超级管理员能调，别人 403。
 * 金额一律「元」（接口已换算好），点数原值；页面不自己乘除。
 */

export interface CostEnvelope<T> {
  code: string;
  message: string;
  data: T;
}

export interface CostCards {
  points: number;
  revenue_yuan: number;
  variable_cost_yuan: number;
  charging_cost_yuan: number;
  internal_cost_yuan: number;
  margin_yuan: number;
  margin_rate: number | null;
  multiple: number | null;
  storage_cost_yuan: number;
  fixed_cost_yuan: number;
  fixed_allocated_yuan: number;
  cash_yuan: number;
  all_in_profit_yuan: number;
  runs: number;
  companies: number;
}

export interface CostTrendRow {
  month: string;
  revenue_yuan: number;
  cost_yuan: number;
  all_cost_yuan: number;
  margin_yuan: number;
  margin_rate: number | null;
}

export interface CostDailyRow {
  day: string;
  cost_yuan: number;
  points: number;
  points_yuan: number;
}

export type CostPointsMode = 'estimate' | 'ledger' | 'mixed';

export type CostStatus = 'ok' | 'low' | 'loss' | 'free' | 'internal';

export interface CostActionRow {
  action_key: string;
  name: string;
  category: string;
  basis: 'run' | 'form' | 'qty' | 'free';
  price_source: string | null;
  unit_label: string;
  current_points: number;
  min_points: number;
  runs: number;
  qty: number;
  companies: number;
  points: number;
  revenue_yuan: number;
  cost_yuan: number;
  avg_cost_yuan: number;
  avg_points: number;
  margin_yuan: number;
  margin_rate: number | null;
  multiple: number | null;
  status: CostStatus;
  suggested_points: number | null;
  suggestion: string | null;
  note: string | null;
  in_catalog: boolean;
  /** 统一点数实际扣的点数（有流水才有） */
  ledger_points: number | null;
}

export interface CostCompanyRow {
  company_id: number;
  name: string;
  edition: string;
  edition_name: string;
  charging: boolean;
  runs: number;
  points: number;
  revenue_yuan: number;
  variable_cost_yuan: number;
  storage_cost_yuan: number;
  fixed_alloc_yuan: number;
  total_cost_yuan: number;
  margin_yuan: number;
  margin_rate: number | null;
  multiple: number | null;
  cash_yuan: number;
  all_in_yuan: number;
  status: CostStatus;
}

export interface CostModelRow {
  model: string;
  rate_name: string;
  rate_key: string;
  priced: boolean;
  is_estimate: boolean;
  calls: number;
  peak_calls: number;
  tokens_in: number;
  tokens_hit: number;
  tokens_out: number;
  hit_rate: number | null;
  cost_yuan: number;
  avg_call_yuan: number;
  per_10k_tokens_yuan: number | null;
  revenue_yuan: number;
  multiple: number | null;
  actions: { action_key: string; name: string; calls: number }[];
}

export interface CostServiceRow {
  service: string;
  entries: number;
  runs: number;
  points: number;
  revenue_yuan: number;
  cost_yuan: number;
  multiple: number | null;
}

export interface CostPlanRow {
  plan: string;
  companies: number;
  runs: number;
  points: number;
  revenue_yuan: number;
  variable_cost_yuan: number;
  storage_cost_yuan: number;
  fixed_alloc_yuan: number;
  cash_yuan: number;
  charging: boolean;
  multiple: number | null;
}

export interface CostSyncInfo {
  at: string;
  ai: number;
  usage: number;
  storage: number;
  points: number;
  runs: number;
  ai_ok: boolean;
  ai_error: string | null;
}

export interface CostOverview {
  month: string;
  /** estimate 全按价目表估 / ledger 全按统一点数实扣 / mixed 上线前估、上线后实扣 */
  points_mode: CostPointsMode;
  /** 从哪天起按实扣（统一点数第一条扣点流水的第二天）；还没有流水为 null */
  ledger_since: string | null;
  settings: { point_yuan: number; target_multiple: number };
  cards: CostCards;
  trend: CostTrendRow[];
  daily: CostDailyRow[];
  low_actions: CostActionRow[];
  /** 收费企业里最费钱的 */
  top_companies: CostCompanyRow[];
  /** 不收费企业（平台自己、内部无限版、沙箱）里最费钱的：平台自己承担，不算亏本 */
  top_internal: CostCompanyRow[];
  open_alerts: number;
  last_sync: CostSyncInfo | null;
}

export interface CostRateVersion {
  id: number;
  rate_key: string;
  category: 'model' | 'api' | 'storage' | 'self';
  name: string;
  pricing: 'tokens' | 'unit';
  unit_label: string;
  in_miss_yuan: number;
  in_hit_yuan: number;
  out_yuan: number;
  unit_yuan: number;
  peak_multiplier: number;
  peak_windows: string | null;
  effective_from: string;
  is_estimate: boolean;
  source_note: string | null;
  created_by: number;
  created_at: string;
}

export interface CostRateItem {
  rate_key: string;
  current: CostRateVersion;
  pending: CostRateVersion | null;
  history: CostRateVersion[];
  used_30d: { entries: number; cost_yuan: number };
}

export interface CostRateInput {
  rate_key: string;
  name?: string;
  pricing?: 'tokens' | 'unit';
  unit_label?: string;
  in_miss_yuan?: number;
  in_hit_yuan?: number;
  out_yuan?: number;
  unit_yuan?: number;
  peak_multiplier?: number;
  peak_windows?: string | null;
  effective_from?: string;
  is_estimate?: boolean;
  source_note?: string | null;
}

export interface CostImpactRow {
  action_key: string;
  name: string;
  runs: number;
  cost_before_yuan: number;
  cost_after_yuan: number;
  multiple_before: number | null;
  multiple_after: number | null;
  free: boolean;
  current_points: number;
  suggested_points: number | null;
}

export interface CostPriceRow {
  action_key: string;
  name: string;
  category: string;
  basis: 'run' | 'form' | 'qty' | 'free';
  points: number;
  min_points: number;
  extra_per: number;
  extra_points: number;
  extra_max: number;
  unit_label: string;
  note: string | null;
  price_source: string;
}

export interface CostFixedItem {
  name: string;
  monthly_yuan: number;
  is_estimate?: boolean;
  note?: string;
}

export type CostAllocationRule = 'calls' | 'users' | 'even';

export interface CostAllocation {
  fixed_costs: CostFixedItem[];
  allocation_rule: CostAllocationRule;
  allocate_internal: boolean;
  preview: {
    month: string;
    fixed_month_yuan: number;
    items: { company_id: number; name: string; charging: boolean; calls: number; users: number; alloc_yuan: number }[];
  };
}

export interface CostSettings {
  point_yuan: number;
  target_multiple: number;
  company_alert_yuan: number;
  points_mode: CostPointsMode;
  price_source: string;
}

export interface CostAlert {
  id: number;
  kind: string;
  month: string;
  subject: string;
  level: 'info' | 'warn' | 'danger';
  title: string;
  message: string | null;
  data: Record<string, unknown> | null;
  status: 'open' | 'done';
  handled_by: number;
  handled_at: string | null;
  created_at: string;
  updated_at: string;
}

export interface CostSource {
  key: string;
  name: string;
  status: 'ok' | 'partial' | 'none';
  where: string;
  how: string;
  gap: string;
  entries: number;
  cost_yuan: number;
}

export interface CostCompanyDetail {
  company: Partial<CostCompanyRow> & { company_id: number; name: string };
  actions: CostActionRow[];
  models: CostModelRow[];
  daily: CostDailyRow[];
}

export interface CostExportSheet {
  name: string;
  columns: string[];
  rows: (string | number | null)[][];
}

const BASE = '/api/v1/billing/admin/cost';

function headers(): Record<string, string> {
  const h: Record<string, string> = { Accept: 'application/json', 'Content-Type': 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) h.Authorization = Authorization;
  return h;
}

function unwrap<T>(body: unknown): T {
  const env = body as Partial<CostEnvelope<T>> | null;
  if (env && typeof env === 'object' && 'code' in env && 'data' in env) {
    if (env.code && env.code !== 'OK') {
      throw Object.assign(new Error(env.message || '操作失败'), { code: env.code, data: env.data });
    }
    return env.data as T;
  }
  return body as T;
}

async function get<T>(path: string, params?: object): Promise<T> {
  const { data } = await axios.get(`${getServiceBaseURL()}${BASE}${path}`, { headers: headers(), params });
  return unwrap<T>(data);
}

async function send<T>(method: 'post' | 'put', path: string, body?: unknown): Promise<T> {
  const { data } = await axios.request({ method, url: `${getServiceBaseURL()}${BASE}${path}`, data: body ?? {}, headers: headers() });
  return unwrap<T>(data);
}

type Month = { month?: string };

export const costApi = {
  overview: (q: Month) => get<CostOverview>('/overview', q),
  companies: (q: Month & { sort?: 'cost' | 'revenue' | 'margin' }) => get<{ items: CostCompanyRow[]; total: number }>('/companies', q),
  company: (id: number, q: Month) => get<CostCompanyDetail>(`/companies/${id}`, q),
  actions: (q: Month) => get<{ items: CostActionRow[]; total: number; price_source: string; points_mode: string }>('/actions', q),
  models: (q: Month) => get<{ items: CostModelRow[]; total: number }>('/models', q),
  services: (q: Month) => get<{ items: CostServiceRow[]; total: number }>('/services', q),
  plans: (q: Month) => get<{ items: CostPlanRow[]; total: number }>('/plans', q),
  sources: (q: Month) => get<{ items: CostSource[]; last_sync: CostSyncInfo | null }>('/sources', q),
  rates: () => get<{ items: CostRateItem[] }>('/rates'),
  saveRate: (input: CostRateInput) => send<{ recomputed: { entries: number; runs: number }; impact: CostImpactRow[] }>('post', '/rates', input),
  previewRate: (input: CostRateInput) => send<{ impact: CostImpactRow[]; entries: number }>('post', '/rates/preview', input),
  priceTable: () => get<{ items: CostPriceRow[]; source: string; editable: boolean }>('/price-table'),
  savePrice: (key: string, input: { points: number; min_points?: number; extra_per_10k?: number; note?: string | null }) =>
    send<{ repriced_runs: number }>('put', `/price-table/${encodeURIComponent(key)}`, input),
  allocation: (q: Month & { rule?: CostAllocationRule; include_internal?: 0 | 1 }) => get<CostAllocation>('/allocation', q),
  saveAllocation: (input: { fixed_costs: CostFixedItem[]; allocation_rule: CostAllocationRule; allocate_internal: boolean }) =>
    send<null>('put', '/allocation', input),
  settings: () => get<CostSettings>('/settings'),
  saveSettings: (input: Partial<Pick<CostSettings, 'point_yuan' | 'target_multiple' | 'company_alert_yuan'>>) =>
    send<CostSettings>('put', '/settings', input),
  alerts: (q: { status?: 'open' | 'done' | 'all'; kind?: string; page?: number }) =>
    get<{ items: CostAlert[]; total: number; counts: Record<string, number> }>('/alerts', q),
  doneAlert: (id: number) => send<null>('post', `/alerts/${id}/done`),
  reports: () => get<{ items: { month: string; generated_at: string; overview: CostCards | null }[] }>('/reports'),
  exportData: (q: Month) => get<{ month: string; filename: string; sheets: CostExportSheet[] }>('/export', q),
  sync: () => send<Record<string, unknown>>('post', '/sync'),
};
