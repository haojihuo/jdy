import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';
import type { CompanyCertApplicationDto } from './company-cert';

export type CompanyCertAuditTab = 'pending' | 'approved' | 'rejected' | 'all';

export interface CompanyCertAuditItemDto extends CompanyCertApplicationDto {
  company_name: string | null;
  action_label: string;
  source_label: string;
  is_reviewable: boolean;
  applicant_account?: string | null;
  before_snapshot?: Record<string, unknown> | null;
  reviewer_user_id?: number | null;
  reviewer_account?: string | null;
}

export interface CompanyCertAuditListDto {
  items: CompanyCertAuditItemDto[];
  total: number;
  page?: number;
  per_page?: number;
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

function auditUrl(path = '') {
  return `${getServiceBaseURL()}/api/v1/company-cert/applications${path}`;
}

export async function fetchCompanyCertAuditList(
  params: {
    tab?: CompanyCertAuditTab;
    keyword?: string;
    page?: number;
    per_page?: number;
  } = {},
): Promise<CompanyCertAuditListDto> {
  const res = await axios.get<CompanyCertAuditListDto>(auditUrl(), {
    headers: authHeaders(),
    params,
  });
  return res.data;
}

export async function fetchCompanyCertAuditDetail(id: number): Promise<CompanyCertAuditItemDto> {
  const res = await axios.get<CompanyCertAuditItemDto>(auditUrl(`/${id}`), {
    headers: authHeaders(),
  });
  return res.data;
}

export async function approveCompanyCertApplication(id: number): Promise<{
  application: CompanyCertAuditItemDto;
  certification_status: string;
}> {
  const res = await axios.post(auditUrl(`/${id}/approve`), {}, { headers: authHeaders() });
  return res.data;
}

export async function rejectCompanyCertApplication(
  id: number,
  rejectReason: string,
): Promise<{
  application: CompanyCertAuditItemDto;
  certification_status: string;
}> {
  const res = await axios.post(
    auditUrl(`/${id}/reject`),
    { reject_reason: rejectReason },
    { headers: authHeaders() },
  );
  return res.data;
}

export function extractCompanyCertAuditErrorMessage(error: unknown): string {
  const err = error as {
    response?: { data?: { message?: string; errors?: Record<string, string[]> } };
    message?: string;
  };
  const data = err?.response?.data;
  if (data?.errors) {
    const first = Object.values(data.errors).flat()[0];
    if (first) return first;
  }
  if (data?.message) return data.message;
  return err?.message || '请求失败';
}
