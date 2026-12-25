import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';
import { assertIconIsNotDataUrl } from './oss';

/** 前端 CUBE 系统卡片数据结构（iconUrl 对应后端 icon） */
export interface SystemConfigItem {
  id: number;
  name: string;
  code: string;
  iconUrl?: string;
  /** 有值 = 已关闭 */
  closedAt?: string; // jdy2-sysclose: item closed
  closedByName?: string;
}

/** 创建 / 更新表单入参（前端） */
export interface SystemConfigMutationInput {
  name: string;
  iconUrl?: string;
  /** 修改时：是否显式提交 icon（含 null 表示清空） */
  iconTouched?: boolean;
}

/** 后端 system_apps 单条记录（GET/POST/PUT 响应） */
export interface SystemAppDto {
  id: number;
  name: string;
  icon: string | null;
  code: string;
  created_by_user_id?: number | null;
  closed_at?: string | null; // jdy2-sysclose: dto closed
  closed_by_name?: string | null;
  created_at?: string;
  updated_at?: string;
}

export interface SystemAppMutationInput {
  name: string;
  /** 不传表示修改时保留原 icon；传 null 表示清空 */
  icon?: string | null;
}

function systemAppHeaders(): Record<string, string> {
  const headers: Record<string, string> = {
    'Content-Type': 'application/json',
  };
  const Authorization = getAuthorization();
  if (Authorization) headers.Authorization = Authorization;
  return headers;
}

function systemAppsUrl(path = '') {
  return `${getServiceBaseURL()}/api/v1/system-apps${path}`;
}

export function mapSystemAppToConfigItem(dto: SystemAppDto): SystemConfigItem {
  return {
    id: dto.id,
    name: dto.name,
    code: dto.code,
    iconUrl: dto.icon ?? undefined,
    closedAt: dto.closed_at || undefined, // jdy2-sysclose: map closed
    closedByName: dto.closed_by_name || undefined,
  };
}

/** GET /api/v1/system-apps — 系统应用列表 */
export async function fetchSystemAppList(keyword?: string): Promise<SystemAppDto[]> {
  const params =
    keyword !== undefined && keyword !== null && String(keyword).trim()
      ? { keyword: String(keyword).trim() }
      : undefined;
  const res = await axios.get<SystemAppDto[]>(systemAppsUrl(), {
    params,
    headers: systemAppHeaders(),
  });
  return res.data;
}

/** GET /api/v1/system-apps/{id} — 系统应用详情（修改弹窗回显） */
export async function fetchSystemAppDetail(id: number): Promise<SystemAppDto> {
  const res = await axios.get<SystemAppDto>(systemAppsUrl(`/${id}`), {
    headers: systemAppHeaders(),
  });
  return res.data;
}

/** POST /api/v1/system-apps — 创建系统应用 */
export async function createSystemApp(input: SystemAppMutationInput): Promise<SystemAppDto> {
  const body: Record<string, unknown> = { name: input.name.trim() };
  if (input.icon !== undefined && input.icon !== null && String(input.icon).trim()) {
    const icon = String(input.icon).trim();
    assertIconIsNotDataUrl(icon);
    body.icon = icon;
  }
  const res = await axios.post<SystemAppDto>(systemAppsUrl(), body, {
    headers: systemAppHeaders(),
  });
  return res.data;
}

/** 系统访问成员（系统管理页） */
export interface SysAppAccessMemberDto {
  iam_user_id: number;
  user_id: number | null;
  display_name: string;
  employee_no: string;
  permission_level: string;
  email?: string | null;
  mobile?: string | null;
  /** user_companies.member_status；冻结为 frozen */
  member_status?: string | null;
  primary_department_name?: string;
}

/** GET /api/v1/system-apps/accessible — 当前用户 CUBE 可见系统 */
export async function fetchAccessibleSystemApps(): Promise<SystemAppDto[]> {
  const res = await axios.get<SystemAppDto[]>(systemAppsUrl('/accessible'), {
    headers: systemAppHeaders(),
  });
  return Array.isArray(res.data) ? res.data : [];
}

/** GET /api/v1/system-apps/designable — 当前用户表单设计器可搭建系统（build_scope） */
export async function fetchDesignableSystemApps(): Promise<SystemAppDto[]> {
  const res = await axios.get<SystemAppDto[]>(systemAppsUrl('/designable'), {
    headers: systemAppHeaders(),
  });
  return Array.isArray(res.data) ? res.data : [];
}

/** GET /api/v1/system-apps/{systemAppId}/access-members */
export async function fetchSystemAppAccessMembers(
  systemAppId: number,
): Promise<SysAppAccessMemberDto[]> {
  const res = await axios.get<{ items: SysAppAccessMemberDto[] }>(
    systemAppsUrl(`/${systemAppId}/access-members`),
    { headers: systemAppHeaders() },
  );
  return res.data.items ?? [];
}

/** PUT /api/v1/system-apps/{systemAppId}/access-members */
export async function saveSystemAppAccessMembers(
  systemAppId: number,
  iamUserIds: number[],
): Promise<SysAppAccessMemberDto[]> {
  const res = await axios.put<{ items: SysAppAccessMemberDto[] }>(
    systemAppsUrl(`/${systemAppId}/access-members`),
    { iam_user_ids: iamUserIds },
    { headers: systemAppHeaders() },
  );
  return res.data.items ?? [];
}

/** PUT /api/v1/system-apps/{id} — 修改系统应用 */
export async function updateSystemApp(
  id: number,
  input: SystemAppMutationInput,
): Promise<SystemAppDto> {
  const body: Record<string, unknown> = { name: input.name.trim() };
  if ('icon' in input) {
    if (input.icon !== null && input.icon !== undefined && String(input.icon).trim()) {
      const icon = String(input.icon).trim();
      assertIconIsNotDataUrl(icon);
      body.icon = icon;
    } else {
      body.icon = input.icon;
    }
  }
  const res = await axios.put<SystemAppDto>(systemAppsUrl(`/${id}`), body, {
    headers: systemAppHeaders(),
  });
  return res.data;
}

/** DELETE /api/v1/system-apps/{id} — 删除系统应用（栏目为空才允许） */
export async function deleteSystemApp(id: number): Promise<void> {
  await axios.delete(systemAppsUrl(`/${id}`), {
    headers: systemAppHeaders(),
  });
}

const SYSTEM_APP_HTTP_MESSAGES: Record<number, string> = {
  401: '未登录或登录已过期，请重新登录',
  403: '无权限操作（需超级管理员或具备系统配置编辑权限）',
  404: '系统不存在或已被删除',
  409: '操作冲突，请检查后重试',
  500: '服务器内部错误（500），请确认后端地址、登录状态及 company-service 是否正常',
  501: '后端未启用 remote 模式（atomic.mode），系统应用接口不可用',
  503: '租户库未就绪或 company-service 不可用，请联系管理员',
};

function readSystemAppErrorPayload(error: unknown) {
  return error as {
    response?: {
      status?: number;
      data?: {
        message?: string;
        code?: string;
        used?: number;
        limit?: number;
        errors?: Record<string, string[]>;
      };
    };
    message?: string;
  };
}

/** Token 失效或未携带（含 users-service 返回 500 + Unauthenticated 的透传场景） */
export function isSystemAppAuthError(error: unknown): boolean {
  const err = readSystemAppErrorPayload(error);
  const status = err?.response?.status;
  const message = err?.response?.data?.message;
  if (status === 401) return true;
  if (message === 'Unauthenticated' || message === 'Missing or invalid Authorization header') {
    return true;
  }
  return false;
}

export function isCubeSystemQuotaExceededError(error: unknown): boolean {
  const err = readSystemAppErrorPayload(error);
  return (
    err?.response?.status === 409 && err?.response?.data?.code === 'PLAN_CUBE_SYSTEM_QUOTA_EXCEEDED'
  );
}

export function extractSystemAppErrorMessage(error: unknown): string {
  const err = readSystemAppErrorPayload(error);
  const data = err?.response?.data;
  if (data?.errors) {
    const first = Object.values(data.errors).flat()[0];
    if (first) return first;
  }
  if (data?.message) {
    if (isSystemAppAuthError(error)) return '登录已失效，请重新登录';
    return data.message;
  }
  if (isCubeSystemQuotaExceededError(error)) {
    return '系统数量已达到当前套餐上限，请删除现有系统或升级套餐';
  }
  const status = err?.response?.status;
  if (status !== undefined && SYSTEM_APP_HTTP_MESSAGES[status]) {
    return SYSTEM_APP_HTTP_MESSAGES[status];
  }
  return err?.message || '请求失败';
}
