import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/** Tab from GET /platform/customers/summary */
export interface PlatformCustomerTabDto {
  key: string;
  label: string;
  plan_id: number | null;
  plan_code?: string | null;
  count: number;
}

export interface PlatformCustomerSubscriptionStatusCounts {
  active: number;
  grace: number;
  expired: number;
  frozen: number;
  other: number;
}

export interface PlatformCustomerSummaryDto {
  tabs: PlatformCustomerTabDto[];
  total_companies: number;
  subscription_status_counts: PlatformCustomerSubscriptionStatusCounts;
  /** Companies with non-empty customer_portrait */
  portrait_filled_count?: number;
}

export type PlatformCustomerSubscriptionStatus =
  | 'active'
  | 'grace'
  | 'expired'
  | 'frozen'
  | 'cancelled'
  | 'superseded';

export interface PlatformCustomerListItemDto {
  company_id: number;
  company_name: string;
  company_code: string;
  contact: string | null;
  account_status: string;
  certification_status: string;
  /** 企业状态：active | suspended */
  status?: string;
  plan_id: number | null;
  plan_code: string | null;
  plan_name: string | null;
  charge_mode: string | null;
  subscription_status: string | null;
  subscription_source: string | null;
  started_at: string | null;
  expires_at: string | null;
  grace_ends_at: string | null;
  remaining_days: number | null;
  /** Super admin display name; null → show 待设置 */
  super_admin_name: string | null;
  /** Admin count excluding super_admin */
  admin_count: number;
  employee_count: number;
  /** Current active contract status: draft | active | expired */
  contract_status: string | null;
  /** Current active contract payment_status: unpaid | partial | paid */
  payment_status: string | null;
  /** Customer portrait snapshot (platform follow-up) */
  customer_portrait?: string | null;
  /** Follower name snapshots: [{ id, name }] */
  followers?: PlatformCustomerFollowerDto[];
  has_special_privilege: boolean;
}

export interface PlatformCustomerFollowerDto {
  id: string;
  name: string;
}

export interface PlatformCustomerListDto {
  items: PlatformCustomerListItemDto[];
  page: number;
  limit: number;
  total: number;
}

export interface PlatformCustomerNameLookupInput {
  company_ids?: Array<string | number>;
  keyword?: string;
}

export interface PlatformCustomerNameLookupDto {
  items: Array<{ company_id: number; company_name: string }>;
  keyword_matched: boolean;
}

export interface PlatformCustomerListQuery {
  plan_id?: number;
  keyword?: string;
  subscription_status?: PlatformCustomerSubscriptionStatus;
  status?: string;
  page?: number;
  limit?: number;
}

export interface PlatformCustomerChangePlanInput {
  plan_id: number;
  remark?: string;
  payment_status?: 'unpaid' | 'partial' | 'paid';
  started_at?: string;
  expires_at?: string;
  grace_ends_at?: string;
}

export interface PlatformCustomerChangePlanResult {
  company_id: number;
  plan_id: number;
  subscription: Record<string, unknown>;
  contract?: Record<string, unknown> | null;
}

export interface PlatformCustomerExtendPeriodInput {
  expires_at: string;
  grace_ends_at?: string;
  remark?: string;
  adjust_reason?: string;
}

export interface PlatformCustomerExtendPeriodResult {
  company_id: number;
  subscription: Record<string, unknown>;
}

export type PlatformCustomerChangeLogAction =
  | 'assign'
  | 'change'
  | 'extend'
  | 'shorten'
  | 'freeze'
  | 'unfreeze'
  | 'expire'
  | 'cancel'
  | 'migrate';

export interface PlatformCustomerChangeLogDto {
  id: number;
  company_id: number;
  subscription_id: number | null;
  action: string;
  from_plan_id: number | null;
  to_plan_id: number | null;
  from_plan_name?: string | null;
  to_plan_name?: string | null;
  from_expires_at: string | null;
  to_expires_at: string | null;
  from_status: string | null;
  to_status: string | null;
  from_status_label?: string | null;
  to_status_label?: string | null;
  operator_user_id: number | null;
  operator_name?: string | null;
  remark: string | null;
  payload_json?: Record<string, unknown> | null;
  created_at: string | null;
}

export interface PlatformCustomerChangeLogListDto {
  items: PlatformCustomerChangeLogDto[];
  page: number;
  limit: number;
  total: number;
}

export interface PlatformCustomerChangeLogQuery {
  action?: PlatformCustomerChangeLogAction;
  page?: number;
  limit?: number;
}

function authHeaders(): Record<string, string> {
  const headers: Record<string, string> = {
    'Content-Type': 'application/json',
    Accept: 'application/json',
  };
  const Authorization = getAuthorization();
  if (Authorization) headers.Authorization = Authorization;
  return headers;
}

function customersUrl(path = '') {
  return `${getServiceBaseURL()}/api/v1/platform/customers${path}`;
}

/** GET /api/v1/platform/customers/summary � Tab labels + counts */
export async function fetchPlatformCustomerSummary(): Promise<PlatformCustomerSummaryDto> {
  const res = await axios.get<PlatformCustomerSummaryDto>(customersUrl('/summary'), {
    headers: authHeaders(),
  });
  return res.data;
}

/** GET /api/v1/platform/customers � paginated list filtered by current subscription */
export async function fetchPlatformCustomerList(
  query: PlatformCustomerListQuery = {},
): Promise<PlatformCustomerListDto> {
  const params: Record<string, unknown> = {};
  if (query.plan_id !== undefined && query.plan_id !== null) params.plan_id = query.plan_id;
  if (query.keyword) params.keyword = query.keyword;
  if (query.subscription_status) params.subscription_status = query.subscription_status;
  if (query.status) params.status = query.status;
  if (query.page) params.page = query.page;
  if (query.limit) params.limit = query.limit;

  const res = await axios.get<PlatformCustomerListDto>(customersUrl(), {
    headers: authHeaders(),
    params: Object.keys(params).length ? params : undefined,
  });
  return res.data;
}

/** POST /api/v1/platform/customers/resolve-names · Lightweight ID/name lookup for task search. */
export async function fetchPlatformCustomerNameLookup(
  input: PlatformCustomerNameLookupInput,
): Promise<PlatformCustomerNameLookupDto> {
  const res = await axios.post<PlatformCustomerNameLookupDto>(
    customersUrl('/resolve-names'),
    input,
    { headers: authHeaders() },
  );
  return res.data;
}

/** POST /api/v1/platform/customers/{companyId}/change-plan */
export async function changePlatformCustomerPlan(
  companyId: number,
  input: PlatformCustomerChangePlanInput,
): Promise<PlatformCustomerChangePlanResult> {
  const res = await axios.post<PlatformCustomerChangePlanResult>(
    customersUrl(`/${companyId}/change-plan`),
    input,
    { headers: authHeaders() },
  );
  return res.data;
}

/** POST /api/v1/platform/customers/{companyId}/extend-period */
export async function extendPlatformCustomerPeriod(
  companyId: number,
  input: PlatformCustomerExtendPeriodInput,
): Promise<PlatformCustomerExtendPeriodResult> {
  const res = await axios.post<PlatformCustomerExtendPeriodResult>(
    customersUrl(`/${companyId}/extend-period`),
    input,
    { headers: authHeaders() },
  );
  return res.data;
}

/** GET /api/v1/platform/customers/{companyId}/change-logs */
export async function fetchPlatformCustomerChangeLogs(
  companyId: number,
  query: PlatformCustomerChangeLogQuery = {},
): Promise<PlatformCustomerChangeLogListDto> {
  const params: Record<string, unknown> = {};
  if (query.action) params.action = query.action;
  if (query.page) params.page = query.page;
  if (query.limit) params.limit = query.limit;

  const res = await axios.get<PlatformCustomerChangeLogListDto>(
    customersUrl(`/${companyId}/change-logs`),
    {
      headers: authHeaders(),
      params: Object.keys(params).length ? params : undefined,
    },
  );
  return res.data;
}

export interface PlatformCustomerAccountSummaryDto {
  total: number;
  super_admin_count: number;
  admin_count: number;
  employee_count: number;
}

export interface PlatformCustomerAccountItemDto {
  iam_user_id: number;
  user_id: number;
  display_name: string | null;
  mobile: string | null;
  wechat_bound: boolean;
  permission_level: string;
  is_creator: boolean;
  remark: string | null;
}

export interface PlatformCustomerAccountsDto {
  company_id: number;
  company_name: string;
  summary: PlatformCustomerAccountSummaryDto;
  items: PlatformCustomerAccountItemDto[];
}

/** GET /api/v1/platform/customers/{companyId}/accounts */
export async function fetchPlatformCustomerAccounts(
  companyId: number,
): Promise<PlatformCustomerAccountsDto> {
  const res = await axios.get<PlatformCustomerAccountsDto>(customersUrl(`/${companyId}/accounts`), {
    headers: authHeaders(),
  });
  return res.data;
}

export interface PlatformCustomerInfoProfileDto {
  company_id?: number;
  credit_code?: string | null;
  license_file_id?: number | null;
  enterprise_type?: string | null;
  employee_count?: number | null;
  business_scope?: string | null;
  register_date?: string | null;
  industry?: string | null;
  register_address?: string | null;
  legal_representative?: string | null;
  business_address?: string | null;
  legal_phone?: string | null;
  cert_source?: string | null;
  certified_at?: string | null;
}

export interface PlatformCustomerInfoHistoryItemDto {
  id: number;
  action?: string;
  action_label?: string;
  application_status?: string;
  application_status_label?: string;
  source?: string;
  source_label?: string;
  submitted_at?: string | null;
  reviewed_at?: string | null;
  reject_reason?: string | null;
  update_content?: string | null;
  submitted_company_name?: string | null;
  company_name?: string | null;
  credit_code?: string | null;
  license_file_id?: number | null;
  enterprise_type?: string | null;
  employee_count?: number | null;
  business_scope?: string | null;
  register_date?: string | null;
  industry?: string | null;
  register_address?: string | null;
  legal_representative?: string | null;
  business_address?: string | null;
  legal_phone?: string | null;
  before_snapshot?: Record<string, unknown> | null;
}

export interface PlatformCustomerInfoDto {
  company_id: number;
  company_name: string;
  certification_status: string;
  profile: PlatformCustomerInfoProfileDto | null;
  history: PlatformCustomerInfoHistoryItemDto[];
  history_total: number;
}

/** GET /api/v1/platform/customers/{companyId}/info */
export async function fetchPlatformCustomerInfo(
  companyId: number,
): Promise<PlatformCustomerInfoDto> {
  const res = await axios.get<PlatformCustomerInfoDto>(customersUrl(`/${companyId}/info`), {
    headers: authHeaders(),
  });
  return res.data;
}

export interface PlatformCustomerFollowUpDto {
  company_id: number;
  customer_portrait: string;
  followers: PlatformCustomerFollowerDto[];
  updated_by_user_id?: number | null;
  updated_at?: string | null;
}

export interface PlatformCustomerFollowUpInput {
  customer_portrait?: string;
  followers?: PlatformCustomerFollowerDto[];
}

/** GET /api/v1/platform/customers/{companyId}/follow-up */
export async function fetchPlatformCustomerFollowUp(
  companyId: number,
): Promise<PlatformCustomerFollowUpDto> {
  const res = await axios.get<PlatformCustomerFollowUpDto>(
    customersUrl(`/${companyId}/follow-up`),
    { headers: authHeaders() },
  );
  return res.data;
}

/** PUT /api/v1/platform/customers/{companyId}/follow-up */
export async function savePlatformCustomerFollowUp(
  companyId: number,
  input: PlatformCustomerFollowUpInput,
): Promise<PlatformCustomerFollowUpDto> {
  const res = await axios.put<PlatformCustomerFollowUpDto>(
    customersUrl(`/${companyId}/follow-up`),
    input,
    { headers: authHeaders() },
  );
  return res.data;
}

export interface PlatformCustomerSuspendInput {
  reason_type?: 'violation' | 'overdue' | 'other';
  reason?: string;
  notify_admin?: boolean;
}

export interface PlatformCustomerRestoreInput {
  reason?: string;
}

export interface PlatformCustomerStatusLogDto {
  id: number;
  company_id: number;
  from_status: string;
  to_status: string;
  reason_type: string | null;
  reason: string | null;
  operator_id: number | null;
  operator_name: string | null;
  created_at: string;
}

/** PUT /api/v1/platform/customers/{companyId}/suspend */
export async function suspendPlatformCustomer(
  companyId: number,
  input: PlatformCustomerSuspendInput = {},
): Promise<Record<string, unknown>> {
  const res = await axios.put<Record<string, unknown>>(
    customersUrl(`/${companyId}/suspend`),
    input,
    { headers: authHeaders() },
  );
  return res.data;
}

/** PUT /api/v1/platform/customers/{companyId}/restore */
export async function restorePlatformCustomer(
  companyId: number,
  input: PlatformCustomerRestoreInput = {},
): Promise<Record<string, unknown>> {
  const res = await axios.put<Record<string, unknown>>(
    customersUrl(`/${companyId}/restore`),
    input,
    { headers: authHeaders() },
  );
  return res.data;
}

/** GET /api/v1/platform/customers/{companyId}/status-logs */
export async function fetchPlatformCustomerStatusLogs(
  companyId: number,
): Promise<PlatformCustomerStatusLogDto[]> {
  const res = await axios.get<{ items: PlatformCustomerStatusLogDto[] }>(
    customersUrl(`/${companyId}/status-logs`),
    { headers: authHeaders() },
  );
  return res.data.items ?? [];
}

function readErrorPayload(error: unknown) {
  return error as {
    response?: { status?: number; data?: { message?: string; errors?: Record<string, string[]> } };
    message?: string;
  };
}

export function extractPlatformCustomerErrorMessage(error: unknown): string {
  const err = readErrorPayload(error);
  const data = err?.response?.data;
  if (data?.errors) {
    const first = Object.values(data.errors).flat()[0];
    if (first) return first;
  }
  if (data?.message) return data.message;
  return err?.message || '请求失败';
}
