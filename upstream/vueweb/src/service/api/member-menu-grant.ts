import axios, { type AxiosRequestConfig, type AxiosResponse } from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

export interface MemberMenuCatalogItemDto {
  route_key: string;
  title: string;
  perm_key?: string | null;
  domain?: string | null;
  i18n_key?: string | null;
  icon?: string | null;
}

export interface MemberMenuGrantDto {
  iam_user_id: number;
  route_keys: string[];
}

function memberMenuUrl(path = ''): string {
  return `${getServiceBaseURL()}/api/v1/member-menu-grants${path}`;
}

function headers(): Record<string, string> {
  const auth = getAuthorization();
  return auth ? { Authorization: auth } : {};
}

async function memberMenuRequest<T>(config: AxiosRequestConfig): Promise<AxiosResponse<T>> {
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

/** GET /api/v1/member-menu-grants/catalog */
export async function fetchMemberMenuCatalog(): Promise<MemberMenuCatalogItemDto[]> {
  const { data } = await memberMenuRequest<{ items: MemberMenuCatalogItemDto[] }>({
    method: 'GET',
    url: memberMenuUrl('/catalog'),
  });
  return data.items ?? [];
}

/** GET /api/v1/member-menu-grants/{iamUserId} */
export async function fetchMemberMenuGrants(iamUserId: number): Promise<MemberMenuGrantDto> {
  const { data } = await memberMenuRequest<MemberMenuGrantDto>({
    method: 'GET',
    url: memberMenuUrl(`/${iamUserId}`),
  });
  return data;
}

/** PUT /api/v1/member-menu-grants/{iamUserId} */
export async function saveMemberMenuGrants(
  iamUserId: number,
  routeKeys: string[],
): Promise<MemberMenuGrantDto> {
  const { data } = await memberMenuRequest<MemberMenuGrantDto>({
    method: 'PUT',
    url: memberMenuUrl(`/${iamUserId}`),
    data: { route_keys: routeKeys },
  });
  return data;
}

export function extractMemberMenuErrorMessage(error: unknown): string {
  const err = error as {
    response?: { status?: number; data?: { message?: string } };
    message?: string;
  };
  if (err?.response?.data?.message) return err.response.data.message;
  if (err?.response?.status === 403) return '无权限操作（需超级管理员或内部组织编辑权限）';
  return err?.message || '请求失败';
}

export function isMemberMenuAuthError(error: unknown): boolean {
  const err = error as { response?: { status?: number; data?: { message?: string } } };
  const status = err?.response?.status;
  const message = err?.response?.data?.message;
  if (status === 401) return true;
  if (message === 'Unauthenticated' || message === 'Missing or invalid Authorization header') {
    return true;
  }
  return false;
}
