import axios from 'axios';
import { CHUNK_THRESHOLD, uploadFileInChunks } from './oss-chunk'; // jdy2-chunk: import
import { useAuthStore } from '@/store/modules/auth';
import { localStg } from '@/utils/storage';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

const COMPANY_CERT_BIZ_DOMAIN = 'company-cert';

export interface CompanyCertLicenseFileDto {
  id: number;
  origin_filename?: string;
}

export type CertificationStatus = '未认证' | '待审核' | '变更待审核' | '已认证' | '已驳回';

export interface CompanyCertProfileDto {
  company_id: number;
  credit_code: string | null;
  license_file_id: number | null;
  enterprise_type: string | null;
  employee_count: number;
  business_scope: string | null;
  register_date: string | null;
  industry: string | null;
  register_address: string | null;
  legal_representative: string | null;
  business_address: string | null;
  legal_phone: string | null;
  cert_source: string | null;
  certified_at: string | null;
  updated_at?: string | null;
}

export interface CompanyCertApplicationDto {
  id: number;
  company_id: number;
  applicant_user_id: number;
  action: 'first_cert' | 'update_info';
  source: 'manual' | 'recognized';
  application_status: string;
  application_status_label: string;
  submitted_company_name: string | null;
  update_content: string | null;
  reject_reason: string | null;
  submitted_at: string | null;
  reviewed_at: string | null;
  credit_code: string | null;
  license_file_id: number | null;
  enterprise_type: string | null;
  employee_count: number;
  business_scope: string | null;
  register_date: string | null;
  industry: string | null;
  register_address: string | null;
  legal_representative: string | null;
  business_address: string | null;
  legal_phone: string | null;
}

export interface CompanyCertHistoryItemDto extends CompanyCertApplicationDto {
  company_name: string | null;
  action_label: string;
  source_label: string;
  applicant_account?: string | null;
  before_snapshot?: Record<string, unknown> | null;
  reviewer_user_id?: number | null;
  reviewer_account?: string | null;
}

export interface CompanyCertHistoryListDto {
  items: CompanyCertHistoryItemDto[];
  total: number;
  page: number;
  per_page: number;
}

/** 企业认证读写权限：超管 edit；员工/管理员现阶段 view */
export type CompanyCertAccess = 'edit' | 'view';

export interface CompanyCertMeDto {
  company_id: number;
  company_name: string;
  certification_status: CertificationStatus;
  access?: CompanyCertAccess;
  profile: CompanyCertProfileDto | null;
  pending_application: CompanyCertApplicationDto | null;
  latest_application: CompanyCertApplicationDto | null;
}

export interface CompanyCertSubmitInput {
  action: 'first_cert' | 'update_info';
  source?: 'recognized' | 'manual';
  ocr_token?: string;
  license_file_id?: number | null;
  company_name: string;
  credit_code: string;
  legal_representative?: string;
  enterprise_type?: string;
  employee_count?: number;
  business_scope?: string;
  register_date?: string;
  industry?: string;
  register_address?: string;
  business_address?: string;
  legal_phone?: string;
  update_content?: string;
}

export interface CompanyCertRecognizeFieldsDto {
  company_name?: string;
  credit_code?: string;
  legal_representative?: string;
  business_scope?: string;
  register_date?: string;
  register_address?: string;
}

function authHeaders(): Record<string, string> {
  const headers: Record<string, string> = {
    'Content-Type': 'application/json',
  };
  const Authorization = getAuthorization();
  if (Authorization) headers.Authorization = Authorization;
  return headers;
}

function companyCertUrl(path = '') {
  return `${getServiceBaseURL()}/api/v1/company-cert${path}`;
}

function resolveCompanyId(): number {
  const authStore = useAuthStore();
  const fromStore = authStore.userInfo.companyId;
  if (fromStore !== undefined && fromStore !== null && fromStore > 0) {
    return fromStore;
  }

  const fromStorage = localStg.get('companyId');
  if (fromStorage !== undefined && fromStorage !== null && String(fromStorage) !== '') {
    const parsed = Number(fromStorage);
    if (Number.isInteger(parsed) && parsed > 0) return parsed;
  }

  throw new Error('未获取到企业信息，请重新登录后再上传营业执照');
}

/** 上传企业认证营业执照（经 backend /api/v1/oss/files） */
export async function uploadCompanyCertLicense(file: File): Promise<CompanyCertLicenseFileDto> {
  const companyId = resolveCompanyId();
  const form = new FormData();
  form.append('enterprise_id', String(companyId));
  form.append('biz_domain', COMPANY_CERT_BIZ_DOMAIN);
  form.append('file', file);

  const headers: Record<string, string> = { Accept: 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) headers.Authorization = Authorization;
  headers['X-Company-Id'] = String(companyId);

  // jdy2-chunk: large file
  const data =
    file.size > CHUNK_THRESHOLD
      ? await uploadFileInChunks<CompanyCertLicenseFileDto>(file, {
          baseUrl: getServiceBaseURL(),
          headers: () => headers,
          bizDomain: COMPANY_CERT_BIZ_DOMAIN,
        })
      : (
          await axios.post<CompanyCertLicenseFileDto>(`${getServiceBaseURL()}/api/v1/oss/files`, form, {
            headers,
          })
        ).data;

  if (!data?.id) {
    throw new Error('OSS 上传成功但未返回文件 ID');
  }

  return data;
}

export async function fetchCompanyCertMe(): Promise<CompanyCertMeDto> {
  const res = await axios.get<CompanyCertMeDto>(companyCertUrl('/me'), {
    headers: authHeaders(),
  });
  return res.data;
}

export async function fetchCompanyCertApplicationHistory(
  params: { page?: number; per_page?: number } = {},
): Promise<CompanyCertHistoryListDto> {
  const res = await axios.get<CompanyCertHistoryListDto>(companyCertUrl('/me/applications'), {
    headers: authHeaders(),
    params,
  });
  return res.data;
}

export async function submitCompanyCertApplication(
  input: CompanyCertSubmitInput,
): Promise<{ application: CompanyCertApplicationDto; certification_status: CertificationStatus }> {
  const res = await axios.post(companyCertUrl('/applications'), input, {
    headers: authHeaders(),
  });
  return res.data;
}

export interface CompanyCertRecognizeResultDto {
  fields: CompanyCertRecognizeFieldsDto;
  ocr_token?: string;
}

export async function recognizeCompanyCertLicense(
  fileId: number,
): Promise<CompanyCertRecognizeResultDto> {
  const res = await axios.post<{
    fields?: CompanyCertRecognizeFieldsDto;
    ocr_token?: string;
  }>(companyCertUrl(`/licenses/${fileId}/recognize`), {}, { headers: authHeaders() });

  return {
    fields: res.data.fields ?? {},
    ocr_token: res.data.ocr_token,
  };
}

export function extractCompanyCertErrorMessage(error: unknown): string {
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
