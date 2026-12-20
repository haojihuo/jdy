import { type OrgMemberDto } from '@/service/api/org';
import { useAuthStore } from '@/store/modules/auth';
import {
  fetchPickerOrgMembers as fetchOrgMembers,
  shareOrgPickerRequest,
} from '@/features/department-picker/service/org-picker-data';
import type {
  DepartmentPickerScope,
  OpenDepartmentPickerOptions,
  PickerDepartment,
  PickerDepartmentNode,
} from '@/features/department-picker';
import {
  DEPARTMENT_PARENT_SCOPE_UNRESOLVED_HINT,
  applyDepartmentFieldRules,
  flattenSelectableDepartmentNodes,
} from '@/features/department-picker';
import { resolvePrimaryDepartmentFromMember, retainAllowedDepartments } from './department-primary';

/** 部门字段运行态存储值 */
export type DepartmentFieldRef = Pick<PickerDepartment, 'id' | 'name'> & { path?: string };

export function normalizeDepartmentFieldValue(raw: unknown): DepartmentFieldRef | null {
  if (raw === null || raw === undefined || raw === '') return null;
  if (typeof raw === 'object' && !Array.isArray(raw)) {
    const obj = raw as Record<string, unknown>;
    const id = String(obj.id ?? '').trim();
    const name = String(obj.name ?? '').trim();
    if (!id && !name) return null;
    const path = String(obj.path ?? '').trim();
    return {
      id: id || name,
      name: name || id,
      ...(path ? { path } : {}),
    };
  }
  const text = String(raw).trim();
  if (!text) return null;
  if (text.startsWith('{')) {
    try {
      return normalizeDepartmentFieldValue(JSON.parse(text));
    } catch {
      return { id: text, name: text };
    }
  }
  return { id: text, name: text };
}

export function normalizeDepartmentMultiValue(raw: unknown): DepartmentFieldRef[] {
  if (!Array.isArray(raw)) return [];
  return raw
    .map((item) => normalizeDepartmentFieldValue(item))
    .filter((item): item is DepartmentFieldRef => Boolean(item));
}

/** 从组织成员接口解析当前登录用户记录 */
export async function fetchCurrentOrgMember(): Promise<OrgMemberDto | null> {
  const auth = useAuthStore();
  const key = JSON.stringify(['current-member', auth.userInfo.userId, auth.userInfo.mobile]);
  return shareOrgPickerRequest(key, () => loadCurrentOrgMember());
}

async function loadCurrentOrgMember(): Promise<OrgMemberDto | null> {
  const auth = useAuthStore();
  const userId = String(auth.userInfo.userId || '').trim();
  if (!userId) return null;

  const mobile = String(auth.userInfo.mobile || '').trim();
  if (mobile) {
    try {
      const result = await fetchOrgMembers({ keyword: mobile, page: 1, page_size: 20 });
      const me = (result.items || []).find((item) => String(item.user_id) === userId);
      if (me) return me;
    } catch {
      /* fall through */
    }
  }

  try {
    const pageSize = 100;
    const first = await fetchOrgMembers({ page: 1, page_size: pageSize });
    const total = Number(first.total || 0);
    const all = [...(first.items || [])];
    let me: OrgMemberDto | null = all.find((item) => String(item.user_id) === userId) ?? null;
    if (me) return me;

    const totalPages = Math.min(20, Math.ceil(total / pageSize));
    const findFromPage = async (page: number): Promise<OrgMemberDto | null> => {
      if (page > totalPages) return null;
      const result = await fetchOrgMembers({ page, page_size: pageSize });
      all.push(...(result.items || []));
      const matched = all.find((item) => String(item.user_id) === userId);
      if (matched) return matched;
      return findFromPage(page + 1);
    };
    me = await findFromPage(2);
    if (me) return me;
  } catch {
    return null;
  }

  return null;
}

/** 解析当前登录用户主部门（用于可选范围 / 默认当前部门） */
export async function resolveCurrentDepartmentRef(): Promise<DepartmentFieldRef | null> {
  const me = await fetchCurrentOrgMember();
  return resolvePrimaryDepartmentFromMember(me);
}

export { DEPARTMENT_PARENT_SCOPE_UNRESOLVED_HINT, retainAllowedDepartments };

/** 根据字段配置组装选部门弹窗参数 */
export function buildDepartmentPickerOpenOptions(input: {
  specialSettings?: Record<string, unknown>;
  selected?: DepartmentFieldRef | DepartmentFieldRef[] | null;
  multiple?: boolean;
  title?: string;
  currentDepartmentId?: string | null;
  scene?: string;
}): OpenDepartmentPickerOptions {
  const ss = input.specialSettings || {};
  const scope = String(ss.scope ?? 'all') as DepartmentPickerScope;
  const multiple = input.multiple === true;
  let selectedList: DepartmentFieldRef[] = [];
  if (Array.isArray(input.selected)) {
    selectedList = input.selected;
  } else if (input.selected) {
    selectedList = [input.selected];
  }

  return {
    title: input.title ?? '选择部门',
    multiple,
    maxSelection: multiple ? Number(ss.maxCount ?? 50) || 50 : 1,
    selectedIds: selectedList.map((item) => item.id),
    selectedDepartments: selectedList.map((item) => ({
      id: item.id,
      name: item.name,
      path: item.path,
    })),
    scope: scope === 'current' || scope === 'current_and_sub' ? scope : 'all',
    currentDepartmentId: input.currentDepartmentId ?? null,
    allowSelectParent: ss.allowSelectParent !== false,
    params: {
      scene: input.scene ?? 'form-runtime-department-field',
      scope,
    },
  };
}

/** 按字段配置解析运行态可选部门（含可选范围与上级部门规则） */
export function resolveDepartmentFieldScope(input: {
  tree: PickerDepartmentNode[];
  specialSettings?: Record<string, unknown>;
  currentDepartmentId?: string | null;
}): { candidates: PickerDepartment[]; unresolved: boolean; hint: string } {
  const ss = input.specialSettings || {};
  const rawScope = String(ss.scope ?? 'all');
  const scope = rawScope === 'current' || rawScope === 'current_and_sub' ? rawScope : 'all';
  const applied = applyDepartmentFieldRules({
    tree: input.tree,
    scope,
    currentDepartmentId: input.currentDepartmentId,
    allowSelectParent: ss.allowSelectParent !== false,
  });
  return {
    candidates: flattenSelectableDepartmentNodes(applied.tree),
    unresolved: applied.unresolved,
    hint: applied.unresolved ? DEPARTMENT_PARENT_SCOPE_UNRESOLVED_HINT : '',
  };
}

export function resolveDepartmentFieldCandidates(input: {
  tree: PickerDepartmentNode[];
  specialSettings?: Record<string, unknown>;
  currentDepartmentId?: string | null;
}): PickerDepartment[] {
  return resolveDepartmentFieldScope(input).candidates;
}

export function departmentAvatarChar(name: string): string {
  const text = String(name || '').trim();
  return text ? text.charAt(0) : '?';
}

const DEPT_AVATAR_COLORS = ['#3370ff', '#14b8a6', '#f59e0b', '#8b5cf6', '#0ea5e9', '#64748b'];

export function departmentAvatarColor(name: string): string {
  const text = String(name || '');
  let hash = 0;
  for (let i = 0; i < text.length; i += 1) {
    hash = (hash + text.charCodeAt(i)) % DEPT_AVATAR_COLORS.length;
  }
  return DEPT_AVATAR_COLORS[hash] || DEPT_AVATAR_COLORS[0];
}
