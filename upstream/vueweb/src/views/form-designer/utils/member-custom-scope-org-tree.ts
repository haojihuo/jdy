import type { PickerMember, PickerOrgNode } from '@/features/member-picker';

function orgTreeHasId(nodes: PickerOrgNode[], id: string): boolean {
  for (const node of nodes) {
    if (node.id === id) return true;
    if (node.children?.length && orgTreeHasId(node.children, id)) return true;
  }
  return false;
}

/**
 * 按成员真实 orgId 裁剪组织树：保留所属部门及祖先路径，不保留无关兄弟和整棵下级。
 * 有成员缺少 orgId，或 orgId 不在树中时返回空树，避免退回完整组织树，也避免选中部门后把这些成员滤掉。
 */
export function pruneOrgTreeToMemberDepartments(
  orgTree: PickerOrgNode[],
  members: PickerMember[],
): PickerOrgNode[] {
  if (!members.length || !orgTree.length) return [];
  const orgIds = members.map((member) => String(member.orgId ?? '').trim());
  if (orgIds.some((id) => !id || !orgTreeHasId(orgTree, id))) return [];
  const targets = new Set(orgIds);

  const prune = (nodes: PickerOrgNode[]): PickerOrgNode[] => {
    const kept: PickerOrgNode[] = [];
    for (const node of nodes) {
      const children = node.children?.length ? prune(node.children) : [];
      if (targets.has(node.id) || children.length) {
        kept.push({
          id: node.id,
          name: node.name,
          ...(children.length ? { children } : {}),
        });
      }
    }
    return kept;
  };

  return prune(orgTree);
}

/** 自定义范围弹窗使用的成员 id 与部门树，成员集合由调用方按可选范围收窄后再传入。 */
export function customScopePickerLimits(
  visibleMembers: PickerMember[],
  orgTree: PickerOrgNode[] | undefined,
): { allowedMemberIds: string[]; scopeOrgTree: PickerOrgNode[] } {
  return {
    allowedMemberIds: visibleMembers.map((member) => member.id),
    scopeOrgTree: pruneOrgTreeToMemberDepartments(orgTree ?? [], visibleMembers),
  };
}
