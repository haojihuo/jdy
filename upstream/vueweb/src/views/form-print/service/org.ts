/**
 * 打印模块组织数据：复用主仓 org API。
 * created_by = 平台 user_id（表单实例 X-User-Id），不是 iam_user.id。
 */
import {
  type OrgDeptNodeDto as ApiOrgDeptNodeDto,
  type OrgMemberDto as ApiOrgMemberDto,
  fetchOrgDeptTree as fetchOrgDeptTreeApi,
  fetchOrgMembers as fetchOrgMembersApi,
} from '@/service/api/org';
import { getHttpClient } from './http';

export type OrgDeptNodeDto = ApiOrgDeptNodeDto;

export interface OrgMemberDto {
  id: number;
  user_id: number;
  display_name: string;
  employee_no: string | null;
  email: string | null;
  permission_level: 'super_admin' | 'admin' | 'employee';
  primary_dept_id: number | null;
  primary_department_name: string | null;
  mobile: string | null;
  wechat_bound: boolean;
  member_status: string | null;
}

export interface OrgMemberListResult {
  items: OrgMemberDto[];
  total: number;
  page: number;
  page_size: number;
}

function mapMember(m: ApiOrgMemberDto): OrgMemberDto {
  return {
    id: m.id,
    user_id: m.user_id,
    display_name: m.display_name,
    employee_no: m.employee_no,
    email: m.email,
    permission_level: m.permission_level,
    primary_dept_id: m.primary_dept_id,
    primary_department_name: m.primary_department_name,
    mobile: m.mobile,
    wechat_bound: m.wechat_bound,
    member_status: m.member_status,
  };
}

/** 成员列表（用于成员字段 id→名；成员字段存的是 iam id） */
export async function fetchOrgMembers(page = 1, pageSize = 100): Promise<OrgMemberListResult> {
  const res = await fetchOrgMembersApi({
    page,
    page_size: pageSize,
  });
  return {
    items: (res.items ?? []).map(mapMember),
    total: res.total ?? 0,
    page: res.page ?? page,
    page_size: res.page_size ?? pageSize,
  };
}

export async function fetchOrgDeptTree(): Promise<OrgDeptNodeDto[]> {
  return fetchOrgDeptTreeApi(true);
}

/**
 * 按平台 user_id 取租户内显示名（单据填写人 created_by 用这个）。
 * GET /api/v1/org/internal/platform-users/{userId}/profile
 */
export async function fetchPlatformUserDisplayName(platformUserId: number): Promise<string | null> {
  if (!Number.isFinite(platformUserId) || platformUserId <= 0) return null;
  try {
    const http = getHttpClient();
    // authorizedHttp 已带 baseURL，勿再拼 getServiceBaseURL
    const res = await http.get<{ display_name?: string }>(
      `/api/v1/org/internal/platform-users/${platformUserId}/profile`,
    );
    const name = String(res.data?.display_name ?? '').trim();
    return name || null;
  } catch {
    return null;
  }
}
