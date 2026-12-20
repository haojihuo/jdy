import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';
import type { SystemColumnTreeNodeDto } from './system-column';

/**
 * 「AI 系统设置」页的接口：AI 工作台权限名单（ACL）、AI 生成中 / AI 托管的系统清单、
 * 托管系统在 CUBE 里的可见成员。
 *
 * 全部打在 ai-service 上（网关 /api/v1/ai-generator 原样透传），平台自己的权限体系
 * 管不到这一页，所以这里的角色由 ai-service 单独维护：
 *
 *  - admin  ：能看、能改、能发布、能改专家库、能改名单。企业超管天然是 admin。
 *  - editor ：能看、能改、能发布。
 *  - viewer ：只能看。
 *  - none   ：进不来。
 */

export type AiAclRole = 'admin' | 'editor' | 'viewer' | 'none';

export interface AiAclMe {
  company_id: number;
  user_id: number;
  role: AiAclRole;
  /** true = 没在名单里，但因为是企业超管而拿到 admin */
  inherited: boolean;
  permission_level: string;
  is_platform: boolean;
  can: {
    read: boolean;
    write: boolean;
    publish: boolean;
    experts: boolean;
    acl: boolean;
    builtin_experts: boolean;
    demo_data: boolean;
  };
  /** R1：各项 AI 应用权限（组织权限 → 管理员权限配置 → 基础设置 → AI 应用权限）；旧服务没有这一项 */
  apps?: AiAppAccess;
  /** 是否还留着旧「权限设置」名单里的授权（普通员工） */
  legacy_grant?: boolean;
}

export type AiAppLevel = 'none' | 'view' | 'edit';

export interface AiAppAccess {
  studio: AiAppLevel;
  experts: boolean;
  cube_build: boolean;
  insight: AiAppLevel;
  tools: boolean;
  guide: boolean;
  custom_page: boolean;
  survey: boolean;
  cube_build_enabled?: boolean;
}

export interface AiAclGrant {
  /** 平台用户 id（与登录态一致） */
  user_id: number;
  role: Exclude<AiAclRole, 'none'>;
  display_name: string | null;
  granted_by?: number | null;
  updated_at?: string | null;
  /** 只在超管行上出现：不是名单里的，是天然继承的 */
  inherited?: boolean;
}

export interface AiAclGrantsView {
  grants: AiAclGrant[];
  super_admins: AiAclGrant[];
  roles: string[];
}

/** 企业成员（选人用）。`id` 是组织架构里的 iam id，`user_id` 是平台用户 id */
export interface AiCompanyMember {
  id: number;
  user_id: number;
  display_name: string | null;
  permission_level: string | null;
  mobile: string | null;
  primary_department_name: string | null;
}

export interface AiSystemRun {
  id: number;
  kind: 'import' | 'sync' | 'demo';
  status: string;
  finished_at: string | null;
  errors: unknown[];
}

/** 卡片上可编辑的产品信息（产品编辑对话框） */
export interface AiSystemProduct {
  /** 一句话简介；空则卡片退回需求原文 */
  summary: string | null;
  /** 封面图 data URL；空则卡片画自动生成的原型缩略图 */
  cover: string | null;
}

export interface AiSystemWidget {
  kind: string;
  x: number;
  y: number;
  w: number;
  h: number;
}

/** 蓝图摘要：卡片右侧的产物数量 + 左侧原型缩略图的素材 */
export interface AiSystemOverview {
  app_name: string | null;
  counts: {
    forms: number;
    dashboards: number;
    aggregate_pages: number;
    data_flows: number;
    approval_flows: number;
    print_templates: number;
  };
  /** 顶层目录名（最多 8 个） */
  groups: string[];
  /** 第一块仪表盘的部件布局（最多 12 个） */
  dashboard: { name: string; widgets: AiSystemWidget[] } | null;
}

/** AI 生成中 / AI 托管的系统，一条对应一个工作台会话 */
export interface AiSystemItem {
  session_id: number;
  /** 显示名：产品编辑里填的 > 蓝图里的系统名 > 会话标题 */
  name: string;
  title: string | null;
  intent_text: string | null;
  product: AiSystemProduct;
  overview: AiSystemOverview;
  domain: string | null;
  status: string;
  is_busy: boolean;
  phase: string;
  phase_label: string;
  last_error: string | null;
  created_by: number | null;
  created_at: string | null;
  updated_at: string | null;
  /** 发布后才有：CUBE 里那套系统的 id */
  system_app_id: number | null;
  last_run: AiSystemRun | null;
}

export interface AiSystemsView {
  generating: AiSystemItem[];
  managed: AiSystemItem[];
}

/** 托管系统在 CUBE 里对哪些成员可见（company-service 的 access-members 原样） */
export interface AiAccessMember {
  iam_user_id: number;
  user_id: number | null;
  display_name: string;
  employee_no: string;
  permission_level: string;
  email: string | null;
  mobile: string | null;
  primary_department_name: string;
}

function headers(): Record<string, string> {
  const result: Record<string, string> = { 'Content-Type': 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) result.Authorization = Authorization;
  return result;
}

function url(path: string) {
  return `${getServiceBaseURL()}/api/v1/ai-generator${path}`;
}

async function get<T>(path: string, params?: Record<string, unknown>): Promise<T> {
  const res = await axios.get<{ data: T }>(url(path), { headers: headers(), params });
  return res.data.data;
}

async function put<T>(path: string, body: object): Promise<T> {
  const res = await axios.put<{ data: T }>(url(path), body, { headers: headers() });
  return res.data.data;
}

// ---------- 权限 ----------

export function fetchAiAclMe() {
  return get<AiAclMe>('/acl/me');
}

export function fetchAiAclGrants() {
  return get<AiAclGrantsView>('/acl/grants');
}

export function replaceAiAclGrants(
  grants: Array<{ user_id: number; role: Exclude<AiAclRole, 'none'>; display_name?: string | null }>,
) {
  return put<{ grants: AiAclGrant[] }>('/acl/grants', { grants });
}

export function fetchAiAclCandidates(keyword?: string) {
  return get<AiCompanyMember[]>('/acl/candidates', keyword ? { keyword } : undefined);
}

// ---------- 系统清单 ----------

export function fetchAiSystems() {
  return get<AiSystemsView>('/systems');
}

/** 产品编辑：`cover` 不传 = 不动封面；传 null = 删掉封面 */
export function updateAiSystemProduct(
  sessionId: number,
  body: { name: string; summary: string | null; cover?: string | null },
) {
  return put<{ session_id: number; name: string; product: AiSystemProduct }>(`/sessions/${sessionId}/product`, body);
}

/** access-members 返回的是 `{items}` 而不是 `{data}`，单独拆开 */
export async function fetchAiSystemAccessMembers(systemAppId: number) {
  const res = await axios.get<{ items: AiAccessMember[] }>(
    url(`/systems/${systemAppId}/access-members`),
    { headers: headers() },
  );
  return res.data.items ?? [];
}

export async function replaceAiSystemAccessMembers(systemAppId: number, iamUserIds: number[]) {
  const res = await axios.put<{ items: AiAccessMember[] }>(
    url(`/systems/${systemAppId}/access-members`),
    { iam_user_ids: iamUserIds },
    { headers: headers() },
  );
  return res.data.items ?? [];
}

// ---------- 表单 / 页面发布权限 ----------

/** 权限类型：与 company-service form_publish_scope.data_scope 一致 */
export type AiPublishDataScope = 'add_only' | 'manage_own' | 'manage_dept' | 'manage_all';
/** 权限成员：全员 / 指定成员 */
export type AiPublishMemberScope = 'all' | 'custom';

export interface AiColumnPublishScope {
  data_scope: AiPublishDataScope;
  member_scope: AiPublishMemberScope;
  /** member_scope = custom 时的组织架构 iam id 列表 */
  iam_user_ids?: number[];
  sort_order?: number;
}

/** 某栏目当前的发布配置；从未发布时 id 为 null、scopes 为空 */
export interface AiColumnPublishView {
  id: number | null;
  definition_id: number | null;
  status: number;
  scopes: AiColumnPublishScope[];
}

/** 托管系统的栏目树（company-service /columns/tree 原样：裸数组） */
export async function fetchAiSystemColumns(systemAppId: number) {
  const res = await axios.get<SystemColumnTreeNodeDto[] | { data: SystemColumnTreeNodeDto[] }>(
    url(`/systems/${systemAppId}/columns`),
    { headers: headers() },
  );
  const body = res.data;
  if (Array.isArray(body)) return body;
  return Array.isArray(body?.data) ? body.data : [];
}

/** 栏目发布配置是裸对象（不包 data） */
export async function fetchAiSystemColumnPublish(systemAppId: number, columnId: number) {
  const res = await axios.get<AiColumnPublishView>(
    url(`/systems/${systemAppId}/columns/${columnId}/publish`),
    { headers: headers() },
  );
  return res.data;
}

/**
 * 整份替换某栏目的发布权限。
 * 表单按栏目 form_key 发布；仪表盘 / 聚合页要 `keepDefinition = true`，让后端把当前钉住的 definition_id 带回去。
 */
export async function saveAiSystemColumnPublish(
  systemAppId: number,
  columnId: number,
  body: { scopes: AiColumnPublishScope[]; keepDefinition?: boolean },
) {
  const res = await axios.put<AiColumnPublishView>(
    url(`/systems/${systemAppId}/columns/${columnId}/publish`),
    { scopes: body.scopes, keep_definition: Boolean(body.keepDefinition) },
    { headers: headers() },
  );
  return res.data;
}

/** 后端错误体统一是 `{code, message}`，网络层错误退回 axios 自己的 message */
export function resolveAiSystemError(error: unknown, fallback = '操作失败，请稍后重试'): string {
  if (axios.isAxiosError(error)) {
    const body = error.response?.data as { message?: string } | undefined;
    if (body?.message) return body.message;
    if (error.response?.status === 403) return '没有权限执行这个操作';
    if (error.response?.status === 401) return '登录已失效，请重新登录';
    return error.message || fallback;
  }
  if (error instanceof Error && error.message) return error.message;
  return fallback;
}
