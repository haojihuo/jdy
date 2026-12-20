import { type OrgDeptNodeDto, type OrgMemberDto } from '@/service/api/org';
import {
  fetchPickerOrgDeptTree as fetchOrgDeptTree,
  fetchPickerOrgMembers as fetchOrgMembers,
} from '@/features/department-picker/service/org-picker-data';
import type {
  MemberId,
  MemberListQuery,
  MemberListResult,
  MemberPickerData,
  MemberPickerQueryParams,
  PickerMember,
  PickerOrgNode,
} from '../types';

/** 选人弹框候选池缓存（初始化后写入，供分页列表前端过滤） */
let cachedMembers: PickerMember[] = [];
let cachedOrgTree: PickerOrgNode[] = [];

/** 从业务 params 提取身份过滤（支持单值或逗号多值，如 admin,super_admin） */
function resolvePermissionLevelFilter(params?: MemberPickerQueryParams): string | undefined {
  if (!params) return undefined;
  const raw = params.permission_level ?? params.permissionLevel;
  if (typeof raw !== 'string') return undefined;
  const trimmed = raw.trim();
  return trimmed !== '' ? trimmed : undefined;
}

function mapOrgDeptNode(dto: OrgDeptNodeDto): PickerOrgNode {
  return {
    id: String(dto.id),
    name: dto.name,
    children: Array.isArray(dto.children) ? dto.children.map(mapOrgDeptNode) : undefined,
  };
}

function mapOrgMemberDto(dto: OrgMemberDto): PickerMember {
  const primary =
    dto.departments?.find((item) => item.is_primary) ||
    dto.departments?.[0] ||
    (dto.primary_dept_id
      ? {
          dept_id: dto.primary_dept_id,
          dept_name: dto.primary_department_name || '',
          is_primary: true,
          is_dept_head: false,
        }
      : undefined);

  return {
    // id 取 iam_user_id（与 sys_app_access_member / admin_perm 等权限表口径一致）
    id: String(dto.id),
    name: dto.display_name || `成员${dto.id}`,
    jobNo: dto.employee_no || '',
    department: primary?.dept_name || dto.primary_department_name || '',
    orgId: primary ? String(primary.dept_id) : '',
    permissionRole: 'employee',
    status: dto.member_status === 'frozen' ? 'frozen' : 'normal',
    platformUserId: Number(dto.user_id) > 0 ? Number(dto.user_id) : undefined,
  };
}

/**
 * 拉取当前企业全部成员（分页聚合）。
 * permission_level 由业务场景传入，用于在服务端按身份过滤（如仅管理员）。
 */
async function fetchAllOrgMembers(permissionLevel?: string): Promise<OrgMemberDto[]> {
  const pageSize = 100;
  const first = await fetchOrgMembers({
    permission_level: permissionLevel,
    page: 1,
    page_size: pageSize,
  });
  const all: OrgMemberDto[] = [...(first.items || [])];
  const total = Number(first.total || 0);
  if (all.length >= total || all.length < pageSize) return all;

  const totalPages = Math.min(50, Math.ceil(total / pageSize));
  const restPages = Array.from({ length: totalPages - 1 }, (_, index) => index + 2);
  const restResults = await Promise.all(
    restPages.map((page) =>
      fetchOrgMembers({ permission_level: permissionLevel, page, page_size: pageSize }),
    ),
  );
  restResults.forEach((result) => {
    all.push(...(result.items || []));
  });
  return all;
}

function collectSubtreeOrgIds(nodes: PickerOrgNode[], targetId: string): Set<string> | null {
  for (const node of nodes) {
    if (node.id === targetId) {
      return collectNodeAndDescendantIds(node);
    }
    if (node.children?.length) {
      const found = collectSubtreeOrgIds(node.children, targetId);
      if (found) return found;
    }
  }
  return null;
}

function collectNodeAndDescendantIds(node: PickerOrgNode): Set<string> {
  const ids = new Set<string>([node.id]);
  node.children?.forEach((child) => {
    collectNodeAndDescendantIds(child).forEach((id) => ids.add(id));
  });
  return ids;
}

function memberSearchHaystack(member: PickerMember): string {
  return `${member.name} ${member.jobNo} ${member.department}`.toLowerCase();
}

function filterMembers(query: MemberListQuery): PickerMember[] {
  const tokens = (query.keyword ?? '').trim().toLowerCase().split(/\s+/).filter(Boolean);
  const scope =
    query.orgId && cachedOrgTree.length ? collectSubtreeOrgIds(cachedOrgTree, query.orgId) : null;
  // null/undefined = 不限制；空数组 = 无可选；非空 = 仅这些 ID
  const allowed =
    query.allowedMemberIds === null || query.allowedMemberIds === undefined
      ? null
      : new Set(query.allowedMemberIds);

  return cachedMembers.filter((member) => {
    if (allowed && !allowed.has(member.id)) return false;
    if (scope && !scope.has(member.orgId)) return false;
    if (!tokens.length) return true;
    const haystack = memberSearchHaystack(member);
    return tokens.every((token) => haystack.includes(token));
  });
}

/**
 * 从当前登录企业的组织接口拉取部门树与成员
 * （Authorization 已绑定当前公司，不会串到其他企业）
 */
async function fetchMemberPickerFromApi(
  params?: MemberPickerQueryParams,
): Promise<MemberPickerData> {
  const permissionLevel = resolvePermissionLevelFilter(params);
  const [deptTree, members] = await Promise.all([
    fetchOrgDeptTree(false),
    fetchAllOrgMembers(permissionLevel),
  ]);

  const orgTree = Array.isArray(deptTree) ? deptTree.map(mapOrgDeptNode) : [];
  const mappedMembers = members.map(mapOrgMemberDto);

  cachedOrgTree = orgTree;
  cachedMembers = mappedMembers;

  return {
    orgTree,
    members: mappedMembers,
  };
}

/**
 * 拉取组织树与成员列表（初始化入口）
 *
 * - 优先走当前企业组织接口
 * - 接口失败时返回空数据，避免展示其它企业的数据
 */
export async function fetchMemberPickerData(
  params?: MemberPickerQueryParams,
): Promise<MemberPickerData> {
  try {
    return await fetchMemberPickerFromApi(params);
  } catch {
    cachedOrgTree = [];
    cachedMembers = [];
    return { orgTree: [], members: [] };
  }
}

/**
 * 按组织 / 关键词 / 分页查询成员
 *
 * - 基于初始化缓存做前端过滤与分页（含 allowedMemberIds 范围收窄）
 */
export async function fetchMemberList(query: MemberListQuery): Promise<MemberListResult> {
  const page = query.page ?? 1;
  const pageSize = query.pageSize ?? 10;
  const filtered = filterMembers(query);
  const start = (page - 1) * pageSize;
  return {
    list: filtered.slice(start, start + pageSize),
    total: filtered.length,
  };
}

/** 冻结成员在 blockFrozenSelection 场景下不能被新选中。 */
export function canNewlySelectMember(
  member: Pick<PickerMember, 'status'> | undefined,
  blockFrozenSelection: boolean,
): boolean {
  if (!blockFrozenSelection) return true;
  return member?.status !== 'frozen';
}

/** 返回当前筛选条件下的全部成员（不分页，供「全部成员」批量勾选） */
export function queryFilteredMembers(
  query: Omit<MemberListQuery, 'page' | 'pageSize'>,
): PickerMember[] {
  return filterMembers(query);
}

/** 根据 ID 列表解析完整成员对象（保留 ids 顺序；同 id 以 candidates 为准） */
export function resolvePickerMembersByIds(
  ids: MemberId[],
  candidates: PickerMember[],
  extras: PickerMember[] = [],
): PickerMember[] {
  const pool = new Map<string, PickerMember>();
  // extras 先入、candidates 后入：列表/候选池覆盖残缺回显（如 department 为空）
  [...extras, ...candidates].forEach((member) => {
    pool.set(member.id, member);
  });

  return ids.map((id) => pool.get(id)).filter((member): member is PickerMember => Boolean(member));
}

/** 同步选人弹框当前候选池（范围过滤后写入，供分页列表查询） */
export function syncMemberPickerCache(data: MemberPickerData): void {
  cachedOrgTree = data.orgTree;
  cachedMembers = data.members;
}
