import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';
import { assertContractSaveResult } from './platform-contract-validation';

export type PlatformContractStatus = 'draft' | 'active' | 'expired';
export type PlatformContractPaymentStatus = 'unpaid' | 'partial' | 'paid';
export type PlatformContractSource = 'manual' | 'plan_change_auto';

export interface PlatformContractDto {
  id: number;
  company_id: number;
  company_name: string | null;
  plan_id: number | null;
  plan_name: string | null;
  contract_no: string;
  status: PlatformContractStatus | string;
  payment_status: PlatformContractPaymentStatus | string;
  contract_amount: string | null;
  payment_amount: string | null;
  plan_changed_at: string | null;
  started_at: string | null;
  expires_at: string | null;
  signed_at: string | null;
  planned_payment_at: string | null;
  payment_date: string | null;
  payment_method: string | null;
  contract_file_id: number | null;
  payment_voucher_file_id: number | null;
  source: PlatformContractSource | string;
  operator_user_id: number | null;
  remark: string | null;
  created_at: string | null;
  updated_at: string | null;
}

export interface PlatformContractListDto {
  items: PlatformContractDto[];
  page: number;
  limit: number;
  total: number;
}

export interface PlatformContractListQuery {
  keyword?: string;
  status?: PlatformContractStatus;
  payment_status?: PlatformContractPaymentStatus;
  company_id?: number;
  page?: number;
  limit?: number;
}

export interface PlatformContractSummaryDto {
  records: number;
  active: number;
  total_amount: string;
  paid_amount: string;
}

export interface PlatformContractUpsertInput {
  plan_id?: number | null;
  plan_name?: string | null;
  contract_no?: string | null;
  status?: PlatformContractStatus;
  payment_status?: PlatformContractPaymentStatus;
  contract_amount?: number | null;
  payment_amount?: number | null;
  plan_changed_at?: string | null;
  started_at?: string | null;
  expires_at?: string | null;
  signed_at?: string | null;
  planned_payment_at?: string | null;
  payment_date?: string | null;
  payment_method?: string | null;
  contract_file_id?: number | null;
  payment_voucher_file_id?: number | null;
  source?: PlatformContractSource;
  remark?: string | null;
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

function contractsUrl(path = '') {
  return `${getServiceBaseURL()}/api/v1/platform/contracts${path}`;
}

function buildListParams(
  query: PlatformContractListQuery = {},
): Record<string, unknown> | undefined {
  const params: Record<string, unknown> = {};
  if (query.keyword) params.keyword = query.keyword;
  if (query.status) params.status = query.status;
  if (query.payment_status) params.payment_status = query.payment_status;
  if (query.company_id !== undefined && query.company_id !== null) {
    params.company_id = query.company_id;
  }
  if (query.page) params.page = query.page;
  if (query.limit) params.limit = query.limit;
  return Object.keys(params).length ? params : undefined;
}

/** GET /api/v1/platform/contracts/summary */
export async function fetchPlatformContractSummary(
  query: PlatformContractListQuery = {},
): Promise<PlatformContractSummaryDto> {
  const res = await axios.get<PlatformContractSummaryDto>(contractsUrl('/summary'), {
    headers: authHeaders(),
    params: buildListParams(query),
  });
  return res.data;
}

/** GET /api/v1/platform/contracts */
export async function fetchPlatformContractList(
  query: PlatformContractListQuery = {},
): Promise<PlatformContractListDto> {
  const res = await axios.get<PlatformContractListDto>(contractsUrl(), {
    headers: authHeaders(),
    params: buildListParams(query),
  });
  return res.data;
}

/** GET /api/v1/platform/contracts/{id} */
export async function fetchPlatformContract(id: number): Promise<PlatformContractDto> {
  const res = await axios.get<PlatformContractDto>(contractsUrl(`/${id}`), {
    headers: authHeaders(),
  });
  return res.data;
}

/** GET /api/v1/platform/customers/{companyId}/contracts */
export async function fetchCompanyContractList(
  companyId: number,
  query: Omit<PlatformContractListQuery, 'company_id'> = {},
): Promise<PlatformContractListDto> {
  const res = await axios.get<PlatformContractListDto>(customersUrl(`/${companyId}/contracts`), {
    headers: authHeaders(),
    params: buildListParams(query),
  });
  return res.data;
}

/** POST /api/v1/platform/customers/{companyId}/contracts */
export async function createCompanyContract(
  companyId: number,
  input: PlatformContractUpsertInput,
): Promise<PlatformContractDto> {
  const res = await axios.post<PlatformContractDto>(
    customersUrl(`/${companyId}/contracts`),
    input,
    { headers: authHeaders() },
  );
  assertContractSaveResult(res.data, companyId);
  return res.data;
}

/** GET /api/v1/platform/customers/{companyId}/contracts/{id} */
export async function fetchCompanyContract(
  companyId: number,
  id: number,
): Promise<PlatformContractDto> {
  const res = await axios.get<PlatformContractDto>(customersUrl(`/${companyId}/contracts/${id}`), {
    headers: authHeaders(),
  });
  return res.data;
}

/** PUT /api/v1/platform/customers/{companyId}/contracts/{id} */
export async function updateCompanyContract(
  companyId: number,
  id: number,
  input: PlatformContractUpsertInput,
): Promise<PlatformContractDto> {
  const res = await axios.put<PlatformContractDto>(
    customersUrl(`/${companyId}/contracts/${id}`),
    input,
    { headers: authHeaders() },
  );
  assertContractSaveResult(res.data, companyId, id);
  return res.data;
}

/** DELETE /api/v1/platform/customers/{companyId}/contracts/{id} */
export async function deleteCompanyContract(companyId: number, id: number): Promise<void> {
  await axios.delete(customersUrl(`/${companyId}/contracts/${id}`), {
    headers: authHeaders(),
  });
}

function readErrorPayload(error: unknown) {
  return error as {
    response?: { status?: number; data?: { message?: string; errors?: Record<string, string[]> } };
    message?: string;
  };
}

export function extractPlatformContractErrorMessage(error: unknown): string {
  const err = readErrorPayload(error);
  const data = err?.response?.data;
  if (data?.errors) {
    const first = Object.values(data.errors).flat()[0];
    if (first) return first;
  }
  if (data?.message) return data.message;
  return err?.message || '\u8BF7\u6C42\u5931\u8D25';
}
