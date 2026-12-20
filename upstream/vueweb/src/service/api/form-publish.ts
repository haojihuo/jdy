import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/** 数据权限条件（与后端 FormPublishScope::DATA_SCOPES 对齐） */
export type FormPublishDataScope = 'add_only' | 'manage_own' | 'manage_dept' | 'manage_all';

/** 成员范围（与后端 FormPublishScope::MEMBER_SCOPES 对齐） */
export type FormPublishMemberScope = 'all' | 'custom';

export interface FormPublishScopeDto {
  id?: number;
  name?: string | null;
  data_scope: FormPublishDataScope | string;
  member_scope: FormPublishMemberScope | string;
  sort_order?: number;
  iam_user_ids: number[];
}

export interface FormPublishDto {
  id?: number | null;
  company_id?: number;
  system_app_id: number;
  column_id: number;
  definition_id?: number | null;
  form_key?: string | null;
  status: number;
  version: number;
  published_by?: number | null;
  published_at?: string | null;
  scopes: FormPublishScopeDto[];
}

export interface FormPublishScopeInput {
  name?: string;
  data_scope: FormPublishDataScope | string;
  member_scope: FormPublishMemberScope | string;
  iam_user_ids?: number[];
  sort_order?: number;
}

export interface FormPublishUpsertInput {
  definition_id?: number | null;
  form_key?: string | null;
  scopes: FormPublishScopeInput[];
}

function publishHeaders(): Record<string, string> {
  const headers: Record<string, string> = {
    'Content-Type': 'application/json',
  };
  const Authorization = getAuthorization();
  if (Authorization) headers.Authorization = Authorization;
  return headers;
}

function publishUrl(systemAppId: number, columnId: number) {
  return `${getServiceBaseURL()}/api/v1/system-apps/${systemAppId}/columns/${columnId}/publish`;
}

/** 当前用户对该栏目的有效发布权限（与后端 FormPublishService::resolveEffectiveAccess 对齐） */
export interface FormPublishEffectiveAccessDto {
  data_scope: FormPublishDataScope | string | null;
  created_by_user_ids: number[] | null;
  can_create: boolean;
  can_read: boolean;
  can_mutate: boolean;
  /** 是否超级管理员。data_scope=manage_all 也可能是被授权的普通成员，区分不出身份 */
  is_super_admin?: boolean;
}

/**
 * GET /api/v1/system-apps/{systemAppId}/columns/{columnId}/publish
 * 未发布时返回空配置（scopes=[]，id=null），HTTP 200。
 * 设计态专用（需表单设计权限）；运行态请用 fetchFormPublishEffectiveAccess。
 */
export async function fetchFormPublish(
  systemAppId: number,
  columnId: number,
): Promise<FormPublishDto | null> {
  const res = await axios.get<FormPublishDto>(publishUrl(systemAppId, columnId), {
    headers: publishHeaders(),
  });
  const data = res.data;
  if (!data?.scopes?.length) return null;
  return data;
}

/**
 * GET /api/v1/system-apps/{systemAppId}/columns/{columnId}/publish/effective-access
 * CUBE 运行态：解析当前用户对该栏目的有效 data_scope（服务端按 iam_user_id 匹配）。
 */
export async function fetchFormPublishEffectiveAccess(
  systemAppId: number,
  columnId: number,
): Promise<FormPublishEffectiveAccessDto | null> {
  const res = await axios.get<FormPublishEffectiveAccessDto>(
    `${publishUrl(systemAppId, columnId)}/effective-access`,
    { headers: publishHeaders() },
  );
  return res.data ?? null;
}

/**
 * PUT /api/v1/system-apps/{systemAppId}/columns/{columnId}/publish
 * 全量替换 scopes（upsert 主表）。
 */
export async function saveFormPublish(
  systemAppId: number,
  columnId: number,
  input: FormPublishUpsertInput,
): Promise<FormPublishDto> {
  const res = await axios.put<FormPublishDto>(publishUrl(systemAppId, columnId), input, {
    headers: publishHeaders(),
  });
  return res.data;
}

export function extractFormPublishErrorMessage(error: unknown): string {
  const data = (error as { response?: { data?: { message?: string; error?: string } } })?.response
    ?.data;
  if (data?.message && String(data.message).trim()) return String(data.message).trim();
  if (data?.error && String(data.error).trim()) return String(data.error).trim();
  if (error instanceof Error && error.message.trim()) return error.message.trim();
  return '发布配置操作失败';
}
