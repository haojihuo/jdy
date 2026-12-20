import type { DepartmentId, DepartmentPickerScope, PickerDepartmentNode } from '../types';

export const DEPARTMENT_PARENT_SCOPE_UNRESOLVED_HINT = '无法确定当前账号的主部门，暂不能新增部门';

export interface AllowSelectParentContext {
  /** 当前登录用户的主部门。缺失或不在完整树中时，不能当作没有上级。 */
  currentDepartmentId?: DepartmentId | null;
  /** 裁剪可选范围之前的完整部门树，用于保留祖先关系。 */
  ancestorSourceTree?: PickerDepartmentNode[];
}

export interface ParentDepartmentRestriction {
  tree: PickerDepartmentNode[];
  /** 关闭上级选择，但当前主部门缺失或不在完整树中。根部门没有祖先时为 false。 */
  unresolved: boolean;
}

/**
 * 在完整部门树中收集当前部门的祖先 ID。
 * 当前部门不在树中时返回 null。空集合表示当前部门就是根部门。
 */
export function collectAncestorDepartmentIds(
  tree: PickerDepartmentNode[],
  currentDepartmentId: DepartmentId,
): Set<DepartmentId> | null {
  const ancestors = new Set<DepartmentId>();
  const found = (nodes: PickerDepartmentNode[], trail: DepartmentId[]): boolean =>
    nodes.some((node) => {
      if (node.id === currentDepartmentId) {
        trail.forEach((id) => ancestors.add(id));
        return true;
      }
      const children = node.children ?? [];
      if (!children.length) return false;
      return found(children, [...trail, node.id]);
    });
  return found(tree, []) ? ancestors : null;
}

export function findDepartmentNode(
  nodes: PickerDepartmentNode[],
  id: DepartmentId,
): PickerDepartmentNode | null {
  for (const node of nodes) {
    if (node.id === id) return node;
    if (node.children?.length) {
      const found = findDepartmentNode(node.children, id);
      if (found) return found;
    }
  }
  return null;
}

/** 新选择必须命中树上未禁用的节点。已有值的清除不走这里。 */
export function isNewDepartmentSelectionAllowed(
  tree: PickerDepartmentNode[],
  id: DepartmentId,
): boolean {
  const node = findDepartmentNode(tree, id);
  return Boolean(node && !node.disabled);
}

function disableEveryDepartment(nodes: PickerDepartmentNode[]): PickerDepartmentNode[] {
  return nodes.map((node) => ({
    ...node,
    disabled: true,
    children: node.children?.length ? disableEveryDepartment(node.children) : node.children,
  }));
}

function markAncestorDepartments(
  nodes: PickerDepartmentNode[],
  ancestors: Set<DepartmentId>,
): PickerDepartmentNode[] {
  return nodes.map((node) => {
    const disabled = Boolean(node.disabled) || ancestors.has(node.id);
    return {
      ...node,
      children: node.children?.length
        ? markAncestorDepartments(node.children, ancestors)
        : node.children,
      ...(disabled ? { disabled: true } : {}),
    };
  });
}

/**
 * 关闭「允许选择上级部门」时，只禁选当前主部门的祖先。
 * 当前部门、其下级和其他分支保持原状态，祖先节点仍保留以便展开。
 * 当前部门缺失或不在完整树中时禁用全部新选择，避免退回完整部门树；
 * 当前部门是根部门时没有祖先，保持原可选状态。
 * 开关开启时原样返回，不因缺少当前部门而限制。
 */
export function restrictParentDepartments(
  tree: PickerDepartmentNode[],
  allowSelectParent: boolean,
  context?: AllowSelectParentContext,
): ParentDepartmentRestriction {
  if (allowSelectParent) return { tree, unresolved: false };
  const currentDepartmentId = String(context?.currentDepartmentId ?? '').trim();
  if (!currentDepartmentId) return { tree: disableEveryDepartment(tree), unresolved: true };
  const ancestors = collectAncestorDepartmentIds(
    context?.ancestorSourceTree ?? tree,
    currentDepartmentId,
  );
  if (!ancestors) return { tree: disableEveryDepartment(tree), unresolved: true };
  if (!ancestors.size) return { tree, unresolved: false };
  return { tree: markAncestorDepartments(tree, ancestors), unresolved: false };
}

export interface DepartmentScopeResolution {
  tree: PickerDepartmentNode[];
  /** 受限范围下无法定位当前主部门。全部部门范围，或已定位到部门时为 false。 */
  unresolved: boolean;
}

/**
 * 只有 scope 为 all 时返回完整部门树。
 * current 只保留当前部门；current_and_sub 保留当前部门及其下级。
 * 受限范围下当前部门为空、纯空格或不在树中时返回空树，并标记范围无法确定。
 */
export function resolveScopedDepartmentTree(
  tree: PickerDepartmentNode[],
  scope: DepartmentPickerScope,
  currentDepartmentId?: DepartmentId | null,
): DepartmentScopeResolution {
  if (scope === 'all') return { tree: structuredClone(tree), unresolved: false };
  const id = String(currentDepartmentId ?? '').trim();
  if (!id) return { tree: [], unresolved: true };
  const current = findDepartmentNode(tree, id);
  if (!current) return { tree: [], unresolved: true };
  if (scope === 'current') {
    return {
      unresolved: false,
      tree: [
        {
          ...structuredClone(current),
          children: undefined,
          hasChildren: false,
        },
      ],
    };
  }
  return { unresolved: false, tree: [structuredClone(current)] };
}

/** 先按可选范围裁剪，再应用上级部门禁选。开关开启不能扩大 current / current_and_sub。 */
export function applyDepartmentFieldRules(input: {
  tree: PickerDepartmentNode[];
  scope: DepartmentPickerScope;
  currentDepartmentId?: DepartmentId | null;
  allowSelectParent: boolean;
}): DepartmentScopeResolution {
  const scoped = resolveScopedDepartmentTree(input.tree, input.scope, input.currentDepartmentId);
  const parent = restrictParentDepartments(scoped.tree, input.allowSelectParent, {
    currentDepartmentId: input.currentDepartmentId,
    ancestorSourceTree: input.tree,
  });
  return {
    tree: parent.tree,
    unresolved: scoped.unresolved || parent.unresolved,
  };
}

export function applyAllowSelectParent(
  tree: PickerDepartmentNode[],
  allowSelectParent: boolean,
  context?: AllowSelectParentContext,
): PickerDepartmentNode[] {
  return restrictParentDepartments(tree, allowSelectParent, context).tree;
}
