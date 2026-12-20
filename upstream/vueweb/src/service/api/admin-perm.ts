import axios, { type AxiosRequestConfig, type AxiosResponse } from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

export type AdminPermDomainKey = 'cloud' | 'basic';
export type AdminPermAccessLevel = 'none' | 'view' | 'edit';

export interface AdminPermDomainDto {
  domain_key: AdminPermDomainKey;
  name: string;
  icon?: string | null;
  sort_order: number;
}

export interface AdminPermCatalogItemDto {
  perm_key: string;
  route_key?: string | null;
  title: string;
  domain: string;
  visibility_rule?: string | null;
  ui_placement?: string | null;
  i18n_key?: string | null;
  kind?: string;
}

export interface AdminPermGroupDto {
  id: number;
  domain: string;
  name: string;
  sort_order: number;
  status: number;
  member_count: number;
}

export interface AdminPermMemberDto {
  iam_user_id: number;
  user_id: number | null;
  display_name: string;
  employee_no: string;
  permission_level: string;
}

export interface AdminPermItemDto {
  perm_key: string;
  access_level: AdminPermAccessLevel;
}

export interface AdminPermBuildScopeDto {
  scope_mode: 'all' | 'custom';
  scopes: Array<{ system_app_id: number; column_id?: number | null }>;
}

export interface AdminPermGroupDetailDto {
  id: number;
  domain: string;
  name: string;
  sort_order: number;
  status: number;
  members: AdminPermMemberDto[];
  items: AdminPermItemDto[];
  build_scope: AdminPermBuildScopeDto;
}

function adminPermUrl(path = ''): string {
  return `${getServiceBaseURL()}/api/v1/admin-perm${path}`;
}

function headers(): Record<string, string> {
  const auth = getAuthorization();
  return auth ? { Authorization: auth } : {};
}

async function adminPermRequest<T>(config: AxiosRequestConfig): Promise<AxiosResponse<T>> {
  const response = await axios.request<T>({
    ...config,
    headers: {
      ...headers(),
      ...(config.headers as Record<string, string> | undefined),
    },
    validateStatus: () => true,
  });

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

/** GET /api/v1/admin-perm/domains */
export async function fetchAdminPermDomains(): Promise<AdminPermDomainDto[]> {
  const { data } = await adminPermRequest<{ items: AdminPermDomainDto[] }>({
    method: 'GET',
    url: adminPermUrl('/domains'),
  });
  return data.items ?? [];
}

/** GET /api/v1/admin-perm/catalog?domain= */
export async function fetchAdminPermCatalog(
  domain: AdminPermDomainKey,
): Promise<AdminPermCatalogItemDto[]> {
  const { data } = await adminPermRequest<{ items: AdminPermCatalogItemDto[] }>({
    method: 'GET',
    url: adminPermUrl('/catalog'),
    params: { domain },
  });
  return data.items ?? [];
}

/** GET /api/v1/admin-perm/groups?domain= */
export async function fetchAdminPermGroups(
  domain: AdminPermDomainKey,
): Promise<AdminPermGroupDto[]> {
  const { data } = await adminPermRequest<{ items: AdminPermGroupDto[] }>({
    method: 'GET',
    url: adminPermUrl('/groups'),
    params: { domain },
  });
  return data.items ?? [];
}

/** POST /api/v1/admin-perm/groups */
export async function createAdminPermGroup(
  domain: AdminPermDomainKey,
  name: string,
): Promise<AdminPermGroupDto> {
  const { data } = await adminPermRequest<AdminPermGroupDto>({
    method: 'POST',
    url: adminPermUrl('/groups'),
    data: { domain, name },
  });
  return data;
}

/** PATCH /api/v1/admin-perm/groups/{id} */
export async function updateAdminPermGroup(
  id: number,
  patch: { name?: string; sort_order?: number; status?: number },
): Promise<AdminPermGroupDto> {
  const { data } = await adminPermRequest<AdminPermGroupDto>({
    method: 'PATCH',
    url: adminPermUrl(`/groups/${id}`),
    data: patch,
  });
  return data;
}

/** DELETE /api/v1/admin-perm/groups/{id} */
export async function deleteAdminPermGroup(id: number): Promise<void> {
  await adminPermRequest<{ ok: boolean }>({
    method: 'DELETE',
    url: adminPermUrl(`/groups/${id}`),
  });
}

/** GET /api/v1/admin-perm/groups/{id} */
export async function fetchAdminPermGroupDetail(id: number): Promise<AdminPermGroupDetailDto> {
  const { data } = await adminPermRequest<AdminPermGroupDetailDto>({
    method: 'GET',
    url: adminPermUrl(`/groups/${id}`),
  });
  return data;
}

/** PUT /api/v1/admin-perm/groups/{id}/members */
export async function saveAdminPermGroupMembers(
  id: number,
  iamUserIds: number[],
): Promise<AdminPermGroupDetailDto> {
  const { data } = await adminPermRequest<AdminPermGroupDetailDto>({
    method: 'PUT',
    url: adminPermUrl(`/groups/${id}/members`),
    data: { iam_user_ids: iamUserIds },
  });
  return data;
}

/** PUT /api/v1/admin-perm/groups/{id}/items */
export async function saveAdminPermGroupItems(
  id: number,
  items: AdminPermItemDto[],
): Promise<AdminPermGroupDetailDto> {
  const { data } = await adminPermRequest<AdminPermGroupDetailDto>({
    method: 'PUT',
    url: adminPermUrl(`/groups/${id}/items`),
    data: { items },
  });
  return data;
}

/** PUT /api/v1/admin-perm/groups/{id}/build-scope */
export async function saveAdminPermBuildScope(
  id: number,
  scopeMode: 'all' | 'custom',
  scopes: Array<{ system_app_id: number; column_id?: number | null }> = [],
): Promise<AdminPermGroupDetailDto> {
  const { data } = await adminPermRequest<AdminPermGroupDetailDto>({
    method: 'PUT',
    url: adminPermUrl(`/groups/${id}/build-scope`),
    data: { scope_mode: scopeMode, scopes },
  });
  return data;
}
