import axios, { type AxiosRequestConfig, type AxiosResponse } from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

const TENANT_CREATING_MAX_RETRIES = 10;
const TENANT_CREATING_RETRY_MS = 1500;

export type ApiPermissionLevel = 'super_admin' | 'admin' | 'employee';

export interface OrgDeptNodeDto {
  id: number;
  company_id: number;
  parent_id: number | null;
  name: string;
  sort_order: number;
  status: number;
  path: string;
  depth: number;
  member_count?: number;
  children?: OrgDeptNodeDto[];
}

export interface OrgMemberDepartmentDto {
  dept_id: number;
  dept_name: string;
  is_primary: boolean;
  is_dept_head: boolean;
}

export interface OrgMemberDto {
  id: number;
  user_id: number;
  display_name: string;
  employee_no: string | null;
  email: string | null;
  permission_level: ApiPermissionLevel;
  primary_dept_id: number | null;
  primary_department_name: string | null;
  mobile: string | null;
  wechat_bound: boolean;
  weixin_oa_bound?: boolean;
  member_status: string | null;
  has_transfer_history?: boolean;
  /** 是否为企业创建者（companies.creator_user_id） */
  is_creator?: boolean;
  departments: OrgMemberDepartmentDto[];
}

export interface OrgMemberListResult {
  items: OrgMemberDto[];
  total: number;
  page: number;
  page_size: number;
}

export interface OrgMemberStatsDto {
  total: number;
  active_count: number;
  frozen_count: number;
  wechat_bound_count: number;
  role_counts: {
    super_admin: number;
    admin: number;
    employee: number;
  };
}

export interface OrgMemberMutationInput {
  mobile?: string;
  display_name: string;
  employee_no?: string;
  email?: string;
  permission_level: ApiPermissionLevel;
  departments: Array<{ dept_id: number; is_dept_head?: boolean }>;
  primary_dept_id: number;
  transfer_reason?: string;
  transfer_remark?: string;
}

export interface OrgMemberPatchInput {
  mobile?: string;
  display_name?: string;
  employee_no?: string | null;
  email?: string | null;
  permission_level?: ApiPermissionLevel;
  member_status?: 'active' | 'frozen';
  departments?: Array<{ dept_id: number; is_dept_head?: boolean }>;
  primary_dept_id?: number;
  transfer_reason?: string;
  transfer_remark?: string;
}

function orgHeaders(): Record<string, string> {
  const headers: Record<string, string> = {
    'Content-Type': 'application/json',
  };
  const Authorization = getAuthorization();
  if (Authorization) headers.Authorization = Authorization;
  return headers;
}

function orgUrl(path = '') {
  return `${getServiceBaseURL()}/api/v1/org${path}`;
}

function sleep(ms: number) {
  return new Promise<void>((resolve) => {
    window.setTimeout(resolve, ms);
  });
}

function downloadBlobFile(blob: Blob, filename: string) {
  const url = URL.createObjectURL(blob);
  const anchor = document.createElement('a');
  anchor.href = url;
  anchor.download = filename;
  anchor.click();
  URL.revokeObjectURL(url);
}

function parseFilenameFromDisposition(disposition: string | undefined, fallback: string): string {
  if (!disposition) return fallback;
  const utf8Match = disposition.match(/filename\*=UTF-8''([^;]+)/i);
  if (utf8Match?.[1]) {
    return decodeURIComponent(utf8Match[1]);
  }
  const plainMatch = disposition.match(/filename="?([^";]+)"?/i);
  if (plainMatch?.[1]) {
    return plainMatch[1];
  }
  return fallback;
}

async function orgRequestAttempt<T>(
  config: AxiosRequestConfig,
  retryOnTenantCreating: boolean,
  attempt: number,
): Promise<AxiosResponse<T>> {
  const response = await axios.request<T>({
    ...config,
    headers: {
      ...orgHeaders(),
      ...(config.headers as Record<string, string> | undefined),
    },
    validateStatus: () => true,
  });

  const shouldRetryTenantCreating =
    response.status === 202 && retryOnTenantCreating && attempt < TENANT_CREATING_MAX_RETRIES - 1;

  if (shouldRetryTenantCreating) {
    await sleep(TENANT_CREATING_RETRY_MS);
    return orgRequestAttempt(config, retryOnTenantCreating, attempt + 1);
  }

  if (response.status >= 400) {
    const message =
      (response.data as { message?: string } | undefined)?.message ||
      `请求失败（HTTP ${response.status}）`;
    const error = new Error(message) as Error & { response?: AxiosResponse };
    error.response = response;
    throw error;
  }

  return response;
}

async function orgRequest<T>(
  config: AxiosRequestConfig,
  retryOnTenantCreating = true,
): Promise<AxiosResponse<T>> {
  return orgRequestAttempt(config, retryOnTenantCreating, 0);
}

const ORG_HTTP_MESSAGES: Record<number, string> = {
  401: '未登录或登录已过期，请重新登录',
  404: '资源不存在',
  409: '操作冲突，请检查数据后重试',
  501: '后端未启用 remote 模式，组织接口不可用',
  503: '服务不可用，请稍后重试',
};

function readOrgErrorPayload(error: unknown) {
  return error as {
    response?: { status?: number; data?: { message?: string; errors?: Record<string, string[]> } };
    message?: string;
  };
}

export function extractOrgErrorMessage(error: unknown): string {
  const err = readOrgErrorPayload(error);
  const data = err?.response?.data;
  if (data?.errors) {
    const first = Object.values(data.errors).flat()[0];
    if (first) return first;
  }
  if (data?.message) return data.message;
  const status = err?.response?.status;
  if (status !== undefined && ORG_HTTP_MESSAGES[status]) {
    return ORG_HTTP_MESSAGES[status];
  }
  return err?.message || '请求失败';
}

/** GET /api/v1/org/depts/tree */
export async function fetchOrgDeptTree(includeMemberCount = true): Promise<OrgDeptNodeDto[]> {
  const res = await orgRequest<{ items: OrgDeptNodeDto[] }>({
    method: 'GET',
    url: orgUrl('/depts/tree'),
    params: includeMemberCount ? { include_member_count: 1 } : undefined,
  });
  return res.data.items ?? [];
}

/** POST /api/v1/org/depts */
export async function createOrgDept(input: {
  parent_id?: number | null;
  name: string;
  sort_order?: number;
}): Promise<OrgDeptNodeDto> {
  const res = await orgRequest<OrgDeptNodeDto>({
    method: 'POST',
    url: orgUrl('/depts'),
    data: input,
  });
  return res.data;
}

/** PATCH /api/v1/org/depts/{id} */
export async function updateOrgDept(
  id: number,
  input: { name?: string; sort_order?: number; status?: number },
): Promise<OrgDeptNodeDto> {
  const res = await orgRequest<OrgDeptNodeDto>({
    method: 'PATCH',
    url: orgUrl(`/depts/${id}`),
    data: input,
  });
  return res.data;
}

/** DELETE /api/v1/org/depts/{id} */
export async function deleteOrgDept(id: number): Promise<void> {
  await orgRequest({
    method: 'DELETE',
    url: orgUrl(`/depts/${id}`),
  });
}

/** GET /api/v1/org/members */
export async function fetchOrgMembers(params: {
  dept_id?: number;
  keyword?: string;
  /** 单值或逗号多值，如 admin 或 admin,super_admin */
  permission_level?: string;
  page?: number;
  page_size?: number;
  /**
   * 平台跨企业拉某客户组织成员时传入；不传则跟当前登录企业。
   * 对应请求头 X-Company-Id。
   */
  companyId?: number | string;
}): Promise<OrgMemberListResult> {
  const headers: Record<string, string> = {};
  if (
    params.companyId !== undefined &&
    params.companyId !== null &&
    String(params.companyId).trim() !== ''
  ) {
    headers['X-Company-Id'] = String(params.companyId).trim();
  }
  const res = await orgRequest<OrgMemberListResult>({
    method: 'GET',
    url: orgUrl('/members'),
    params: {
      dept_id: params.dept_id,
      keyword: params.keyword,
      permission_level: params.permission_level,
      page: params.page,
      page_size: params.page_size,
    },
    headers,
  });
  return res.data;
}

/** GET /api/v1/org/members/stats */
export async function fetchOrgMemberStats(params: {
  dept_id?: number;
  keyword?: string;
  /** 单值或逗号多值，如 admin 或 admin,super_admin */
  permission_level?: string;
}): Promise<OrgMemberStatsDto> {
  const res = await orgRequest<OrgMemberStatsDto>({
    method: 'GET',
    url: orgUrl('/members/stats'),
    params,
  });
  return res.data;
}

/** POST /api/v1/org/members */
export async function createOrgMember(input: OrgMemberMutationInput): Promise<OrgMemberDto> {
  const res = await orgRequest<OrgMemberDto>({
    method: 'POST',
    url: orgUrl('/members'),
    data: input,
  });
  return res.data;
}

/** PATCH /api/v1/org/members/{id} */
export async function updateOrgMember(
  iamUserId: number,
  input: OrgMemberPatchInput,
): Promise<OrgMemberDto> {
  const res = await orgRequest<OrgMemberDto>({
    method: 'PATCH',
    url: orgUrl(`/members/${iamUserId}`),
    data: input,
  });
  return res.data;
}

/** DELETE /api/v1/org/members/{id} */
export async function deleteOrgMember(iamUserId: number): Promise<void> {
  await orgRequest({
    method: 'DELETE',
    url: orgUrl(`/members/${iamUserId}`),
  });
}

export interface OrgTransferLogItemDto {
  id: number;
  action: string;
  dept_id: number;
  dept_name: string;
  is_dept_head: boolean | null;
  is_primary: boolean | null;
}

export interface OrgTransferLogDisplayRowDto {
  display_name: string;
  mobile: string | null;
  permission_level: ApiPermissionLevel;
  department_path: string;
  operated_at: string | null;
}

export interface OrgTransferLogDto {
  id: number;
  iam_user_id: number;
  user_id: number;
  transfer_type: string;
  reason: string | null;
  remark: string | null;
  operated_by_user_id: number;
  effective_at: string | null;
  created_at: string | null;
  display_row?: OrgTransferLogDisplayRowDto;
  items: OrgTransferLogItemDto[];
}

export interface OrgTransferListResult {
  items: OrgTransferLogDto[];
  total: number;
  page: number;
  page_size: number;
}

/** GET /api/v1/org/members/{id}/transfers */
export async function fetchOrgMemberTransfers(
  iamUserId: number,
  page = 1,
  pageSize = 10,
): Promise<OrgTransferListResult> {
  const res = await orgRequest<OrgTransferListResult>({
    method: 'GET',
    url: orgUrl(`/members/${iamUserId}/transfers`),
    params: { page, page_size: pageSize },
  });
  return res.data;
}

export interface OrgMemberImportResult {
  total: number;
  success: number;
  failed: number;
  errors: Array<{ row: number; mobile: string | null; message: string }>;
}

export interface OrgMemberExportParams {
  dept_id?: number;
  keyword?: string;
  permission_level?: ApiPermissionLevel;
}

/** GET /api/v1/org/members/import-template */
export async function downloadOrgMemberImportTemplate(): Promise<void> {
  const res = await axios.get(`${orgUrl('/members/import-template')}`, {
    responseType: 'blob',
    headers: orgHeaders(),
    validateStatus: () => true,
  });
  if (res.status >= 400) {
    throw new Error('模板下载失败');
  }
  const filename = parseFilenameFromDisposition(
    res.headers['content-disposition'] as string | undefined,
    'org-members-import-template.csv',
  );
  downloadBlobFile(res.data as Blob, filename);
}

/** GET /api/v1/org/members/export */
export async function exportOrgMembers(params: OrgMemberExportParams = {}): Promise<void> {
  const res = await axios.get(`${orgUrl('/members/export')}`, {
    params,
    responseType: 'blob',
    headers: orgHeaders(),
    validateStatus: () => true,
  });
  if (res.status >= 400) {
    throw new Error('导出失败');
  }
  const filename = parseFilenameFromDisposition(
    res.headers['content-disposition'] as string | undefined,
    `org-members-${Date.now()}.csv`,
  );
  downloadBlobFile(res.data as Blob, filename);
}

/** POST /api/v1/org/members/import */
export async function importOrgMembers(
  rows: Array<Record<string, string>>,
): Promise<OrgMemberImportResult> {
  const res = await orgRequest<OrgMemberImportResult>({
    method: 'POST',
    url: orgUrl('/members/import'),
    data: { rows },
    timeout: 180_000,
  });
  return res.data;
}

export function toApiPermissionLevel(
  role: 'superAdmin' | 'admin' | 'employee',
): ApiPermissionLevel {
  if (role === 'superAdmin') return 'super_admin';
  return role;
}

export function fromApiPermissionLevel(
  level: ApiPermissionLevel,
): 'superAdmin' | 'admin' | 'employee' {
  if (level === 'super_admin') return 'superAdmin';
  return level;
}

export function getApiPermissionLevelLabel(level: ApiPermissionLevel): string {
  if (level === 'super_admin') return '超级管理员';
  if (level === 'admin') return '管理员';
  return '员工';
}
