import type { OrgMemberDto } from '@/service/api/org';
import type {
  OpenMemberPickerOptions,
  PickerMember,
  PickerOrgNode,
} from '@/features/member-picker';
import type { FieldSchema } from '../types/schema';
import {
  type DepartmentFieldRef,
  fetchCurrentOrgMember,
  normalizeDepartmentFieldValue,
} from './department-field-utils';
import { customScopePickerLimits } from './member-custom-scope-org-tree';
import { findFieldById } from './org-display';

/** 成员字段运行态存储值（部门/工号可选，用于列表与详情消歧） */
export type MemberFieldRef = Pick<PickerMember, 'id' | 'name'> & {
  department?: string;
  jobNo?: string;
};

export function normalizeMemberScopeRefs(raw: unknown): MemberFieldRef[] {
  if (!Array.isArray(raw)) return [];
  const out: MemberFieldRef[] = [];
  for (const item of raw) {
    if (item && typeof item === 'object') {
      const row = item as Record<string, unknown>;
      const id = String(row.id ?? '').trim();
      const name = String(row.name ?? '').trim();
      if (id && name) {
        const department = String(row.department ?? '').trim();
        const jobNo = String(row.jobNo ?? '').trim();
        out.push({
          id,
          name,
          ...(department ? { department } : {}),
          ...(jobNo ? { jobNo } : {}),
        });
      }
    }
  }
  return out;
}

export function normalizeMemberFieldValue(raw: unknown): MemberFieldRef | null {
  if (raw === null || raw === undefined || raw === '') return null;
  if (typeof raw === 'object' && !Array.isArray(raw)) {
    const obj = raw as Record<string, unknown>;
    const id = String(obj.id ?? '').trim();
    const name = String(obj.name ?? '').trim();
    if (!id && !name) return null;
    return { id: id || name, name: name || id };
  }
  const text = String(raw).trim();
  if (!text) return null;
  if (text.startsWith('{')) {
    try {
      return normalizeMemberFieldValue(JSON.parse(text));
    } catch {
      return { id: text, name: text };
    }
  }
  return { id: text, name: text };
}

export function normalizeMemberMultiValue(raw: unknown): MemberFieldRef[] {
  if (!Array.isArray(raw)) return [];
  return raw
    .map((item) => normalizeMemberFieldValue(item))
    .filter((item): item is MemberFieldRef => Boolean(item));
}

function normalizeMemberPhone(phone: string | undefined): string {
  return String(phone || '').replace(/\D/g, '');
}

/** 解析当前登录账号（用于默认当前账号） */
export function buildMemberRefFromOrgMember(
  me: OrgMemberDto,
  pool?: PickerMember[],
): MemberFieldRef {
  if (pool?.length) {
    const meId = String(me.id);
    const hitById = pool.find((member) => member.id === meId);
    if (hitById) return { id: hitById.id, name: hitById.name };

    const mePhone = normalizeMemberPhone(me.mobile);
    if (mePhone) {
      const hitByPhone = pool.find((member) => normalizeMemberPhone(member.phone) === mePhone);
      if (hitByPhone) return { id: hitByPhone.id, name: hitByPhone.name };
    }
  }
  return {
    id: String(me.id),
    name: me.display_name || String(me.id),
  };
}

export async function resolveCurrentMemberRef(
  pool?: PickerMember[],
): Promise<MemberFieldRef | null> {
  const me = await fetchCurrentOrgMember();
  if (!me) return null;
  return buildMemberRefFromOrgMember(me, pool);
}

export function isAllowSelfEnabled(specialSettings?: Record<string, unknown>): boolean {
  return (specialSettings || {}).allowSelf !== false;
}

/** 关闭「允许选择自己」时，从候选池排除当前登录成员 */
export function filterMembersByAllowSelf(
  members: PickerMember[],
  allowSelf: boolean,
  currentMemberId?: string | null,
): PickerMember[] {
  if (allowSelf) return members;
  const id = String(currentMemberId ?? '').trim();
  if (!id) return members;
  return members.filter((member) => member.id !== id);
}

function scopeMembersToPickerMembers(members: MemberFieldRef[]): PickerMember[] {
  return members.map((member) => ({
    id: member.id,
    name: member.name,
    jobNo: '',
    department: '',
    orgId: '',
    permissionRole: 'employee' as const,
    status: 'normal' as const,
  }));
}

function resolveDepartmentFieldValue(
  relatedDepartmentFieldId: string,
  formModel: Record<string, unknown> | undefined,
  dialogFields: Array<Record<string, unknown>> | undefined,
): unknown {
  const linkedId = String(relatedDepartmentFieldId || '').trim();
  if (!linkedId || !formModel) return null;
  const linkedField = dialogFields?.find((field) => {
    const fieldId = String(field.id ?? field.schemaFieldId ?? field.key ?? '').trim();
    return fieldId === linkedId;
  });
  const modelId = linkedField
    ? String(linkedField.id ?? linkedField.schemaFieldId ?? linkedField.key ?? '').trim()
    : '';
  if (!modelId) return null;
  return formModel[modelId];
}

/** 解析关联部门字段当前值（单选对象 / 多选数组） */
export function resolveRelatedDepartmentRefs(
  relatedDepartmentFieldId: string,
  formModel: Record<string, unknown> | undefined,
  dialogFields: Array<Record<string, unknown>> | undefined,
): DepartmentFieldRef[] {
  const raw = resolveDepartmentFieldValue(relatedDepartmentFieldId, formModel, dialogFields);
  if (raw === null || raw === undefined || raw === '') return [];
  if (Array.isArray(raw)) {
    return raw
      .map((item) => normalizeDepartmentFieldValue(item))
      .filter((item): item is DepartmentFieldRef => Boolean(item));
  }
  const one = normalizeDepartmentFieldValue(raw);
  return one ? [one] : [];
}

/** 收集目标部门及其下级部门 ID（未命中树节点时仍保留原 ID） */
export function collectDepartmentScopeIds(
  orgTree: PickerOrgNode[] | undefined,
  targetIds: string[],
): Set<string> {
  const targets = new Set(targetIds.map((id) => String(id).trim()).filter(Boolean));
  if (!targets.size) return new Set();
  if (!orgTree?.length) return targets;

  const result = new Set<string>();
  const walk = (node: PickerOrgNode, ancestorMatched: boolean): void => {
    const matched = ancestorMatched || targets.has(node.id);
    if (matched) result.add(node.id);
    node.children?.forEach((child) => walk(child, matched));
  };
  orgTree.forEach((node) => walk(node, false));
  targets.forEach((id) => result.add(id));
  return result;
}

function orgNodeMatchesDepartmentRef(node: PickerOrgNode, deptRefs: DepartmentFieldRef[]): boolean {
  const ids = new Set(deptRefs.map((item) => String(item.id).trim()).filter(Boolean));
  if (ids.has(node.id)) return true;
  const nodeName = node.name.trim().toLowerCase();
  if (!nodeName) return false;
  return deptRefs.some((item) => {
    const name = item.name.trim().toLowerCase();
    if (!name) return false;
    return nodeName === name || nodeName.includes(name);
  });
}

function clonePickerOrgNodes(nodes: PickerOrgNode[]): PickerOrgNode[] {
  return nodes.map((node) => ({
    id: node.id,
    name: node.name,
    children: node.children?.length ? clonePickerOrgNodes(node.children) : undefined,
  }));
}

/** 按关联部门裁剪组织树（部门联动场景仅展示相关部门及下级） */
export function filterOrgTreeByDepartmentRefs(
  orgTree: PickerOrgNode[],
  deptRefs: DepartmentFieldRef[],
): PickerOrgNode[] {
  if (!deptRefs.length || !orgTree.length) return [];

  const extractMatched = (nodes: PickerOrgNode[]): PickerOrgNode[] => {
    const out: PickerOrgNode[] = [];
    for (const node of nodes) {
      if (orgNodeMatchesDepartmentRef(node, deptRefs)) {
        out.push({
          id: node.id,
          name: node.name,
          children: node.children?.length ? clonePickerOrgNodes(node.children) : undefined,
        });
      } else if (node.children?.length) {
        out.push(...extractMatched(node.children));
      }
    }
    return out;
  };

  return extractMatched(orgTree);
}

function filterMembersByDepartmentRefs(
  members: PickerMember[],
  deptRefs: DepartmentFieldRef[],
  orgTree?: PickerOrgNode[],
): PickerMember[] {
  if (!deptRefs.length) return [];
  const scopeIds = collectDepartmentScopeIds(
    orgTree,
    deptRefs.map((item) => item.id),
  );
  const scopeNames = deptRefs
    .map((item) => item.name.trim().toLowerCase())
    .filter((name) => Boolean(name));

  return members.filter((member) => {
    if (member.orgId && scopeIds.has(member.orgId)) return true;
    const deptName = String(member.department || '')
      .trim()
      .toLowerCase();
    if (!deptName || !scopeNames.length) return false;
    return scopeNames.some((name) => deptName === name || deptName.includes(name));
  });
}

/** 根据字段配置解析成员选择器打开参数（含可选范围） */
export function buildMemberPickerOpenOptions(input: {
  specialSettings?: Record<string, unknown>;
  formModel?: Record<string, unknown>;
  dialogFields?: Array<Record<string, unknown>>;
  schemaFields?: FieldSchema[];
  selected?: MemberFieldRef | MemberFieldRef[] | null;
  title?: string;
  maxSelection?: number;
  scene?: string;
  /** 已按范围过滤的候选；传入后会写入 allowedMemberIds，保证弹窗与下拉一致 */
  scopedCandidates?: PickerMember[];
  /** 完整组织树；部门联动时用于裁剪弹框左侧组织树 */
  orgTree?: PickerOrgNode[];
}): OpenMemberPickerOptions {
  const ss = input.specialSettings || {};
  const scope = String(ss.scope ?? 'all_members');
  let selectedList: MemberFieldRef[] = [];
  if (Array.isArray(input.selected)) {
    selectedList = input.selected;
  } else if (input.selected) {
    selectedList = [input.selected];
  }
  const selectedMembers = scopeMembersToPickerMembers(selectedList);
  const base: OpenMemberPickerOptions = {
    title: input.title ?? '选择成员',
    selectedIds: selectedList.map((member) => member.id),
    selectedMembers,
    maxSelection: input.maxSelection,
    params: {
      scene: input.scene ?? 'form-runtime-member-field',
      scope,
    },
  };

  if (scope === 'custom') {
    const customMembers = normalizeMemberScopeRefs(ss.customScopeMembers);
    const scoped = input.scopedCandidates;
    const visibleMembers = scoped ?? scopeMembersToPickerMembers(customMembers);
    const limits = customScopePickerLimits(visibleMembers, input.orgTree);
    base.allowedMemberIds = limits.allowedMemberIds;
    base.scopeMembers = scoped?.length ? scoped : scopeMembersToPickerMembers(customMembers);
    base.scopeOrgTree = limits.scopeOrgTree;
    return base;
  }

  if (scope === 'by_department_field') {
    const relatedDepartmentFieldId = String(ss.relatedDepartmentFieldId ?? '').trim();
    const departmentValue = resolveDepartmentFieldValue(
      relatedDepartmentFieldId,
      input.formModel,
      input.dialogFields,
    );
    const linked = findFieldById(input.schemaFields, relatedDepartmentFieldId);
    const deptRefs = resolveRelatedDepartmentRefs(
      relatedDepartmentFieldId,
      input.formModel,
      input.dialogFields,
    );
    const scoped = input.scopedCandidates ?? [];
    base.allowedMemberIds = scoped.map((member) => member.id);
    base.scopeMembers = scoped;
    base.scopeOrgTree = filterOrgTreeByDepartmentRefs(input.orgTree ?? [], deptRefs);
    base.params = {
      ...base.params,
      relatedDepartmentFieldId,
      relatedDepartmentFieldKey: linked ? String(linked.id) : '',
      departmentValue,
    };
    return base;
  }

  if (scope === 'all_members' && input.scopedCandidates && !isAllowSelfEnabled(ss)) {
    base.allowedMemberIds = input.scopedCandidates.map((member) => member.id);
  }

  return base;
}

/** 下拉 / 弹窗候选池：严格按可选范围过滤 */
export function filterMembersByFieldScope(
  members: PickerMember[],
  options: {
    specialSettings?: Record<string, unknown>;
    formModel?: Record<string, unknown>;
    dialogFields?: Array<Record<string, unknown>>;
    orgTree?: PickerOrgNode[];
    currentMemberId?: string | null;
  },
): PickerMember[] {
  const ss = options.specialSettings || {};
  const scope = String(ss.scope ?? 'all_members');
  let result: PickerMember[];

  if (scope === 'custom') {
    const customMembers = normalizeMemberScopeRefs(ss.customScopeMembers);
    if (!customMembers.length) return [];
    const allowed = new Set(customMembers.map((item) => item.id));
    const fromPool = members.filter((member) => allowed.has(member.id));
    const foundIds = new Set(fromPool.map((member) => member.id));
    const missing = customMembers.filter((item) => !foundIds.has(item.id));
    result = [...fromPool, ...scopeMembersToPickerMembers(missing)];
  } else if (scope === 'by_department_field') {
    const deptRefs = resolveRelatedDepartmentRefs(
      String(ss.relatedDepartmentFieldId ?? ''),
      options.formModel,
      options.dialogFields,
    );
    result = filterMembersByDepartmentRefs(members, deptRefs, options.orgTree);
  } else {
    result = members;
  }

  return filterMembersByAllowSelf(result, isAllowSelfEnabled(ss), options.currentMemberId);
}

export const MEMBER_RELATED_DEPARTMENT_MISSING_HINT = '关联的部门字段已删除，请联系管理员重新配置';

/**
 * 可选范围「由部门字段确定」时，关联的部门控件已不在表单中（被删除或不再是部门控件）。
 * schemaFields 为空说明调用方没有表单结构（如消息推送里复用的成员控件），无法判断，按未缺失处理。
 */
export function isRelatedDepartmentFieldMissing(
  specialSettings: Record<string, unknown> | undefined,
  schemaFields: FieldSchema[] | undefined,
): boolean {
  const ss = specialSettings || {};
  if (String(ss.scope ?? '') !== 'by_department_field') return false;
  const linkedId = String(ss.relatedDepartmentFieldId ?? '').trim();
  if (!linkedId || !schemaFields?.length) return false;
  const linked = findFieldById(schemaFields, linkedId);
  return !linked || (linked.type !== 'department_picker' && linked.type !== 'department_multi');
}

/** 下拉空态文案 */
export function getMemberScopeEmptyHint(options: {
  specialSettings?: Record<string, unknown>;
  formModel?: Record<string, unknown>;
  dialogFields?: Array<Record<string, unknown>>;
  schemaFields?: FieldSchema[];
}): string {
  const ss = options.specialSettings || {};
  const scope = String(ss.scope ?? 'all_members');
  if (scope === 'custom') {
    const customMembers = normalizeMemberScopeRefs(ss.customScopeMembers);
    return customMembers.length ? '暂无可选成员' : '请先在设计器中设置自定义可选成员';
  }
  if (isRelatedDepartmentFieldMissing(ss, options.schemaFields)) {
    return MEMBER_RELATED_DEPARTMENT_MISSING_HINT;
  }
  if (scope === 'by_department_field') {
    const deptRefs = resolveRelatedDepartmentRefs(
      String(ss.relatedDepartmentFieldId ?? ''),
      options.formModel,
      options.dialogFields,
    );
    return deptRefs.length ? '所选部门下暂无可选成员' : '请先选择关联的部门字段';
  }
  return '暂无可选成员';
}

export function memberAvatarChar(name: string): string {
  const text = String(name || '').trim();
  return text ? text.charAt(0) : '?';
}

const MEMBER_AVATAR_COLORS = ['#3370ff', '#14b8a6', '#f59e0b', '#8b5cf6', '#ec4899', '#0ea5e9'];

export function memberAvatarColor(name: string): string {
  const text = String(name || '');
  let hash = 0;
  for (let i = 0; i < text.length; i += 1) {
    hash = (hash + text.charCodeAt(i)) % MEMBER_AVATAR_COLORS.length;
  }
  return MEMBER_AVATAR_COLORS[hash] || MEMBER_AVATAR_COLORS[0];
}
