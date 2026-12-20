import type { DepartmentId, PickerDepartmentNode } from '../types';

/** 每个部门 → 其所有子孙 id（不含自身） */
export function buildDescendantIdMap(
  tree: PickerDepartmentNode[],
): Map<DepartmentId, Set<DepartmentId>> {
  const map = new Map<DepartmentId, Set<DepartmentId>>();

  function walk(node: PickerDepartmentNode): Set<DepartmentId> {
    const descendants = new Set<DepartmentId>();
    for (const child of node.children ?? []) {
      descendants.add(child.id);
      for (const id of walk(child)) descendants.add(id);
    }
    map.set(node.id, descendants);
    return descendants;
  }

  for (const node of tree) walk(node);
  return map;
}

/** 勾了「动态包含下级」时，已被上级覆盖的已选 id 去掉，只留显式点过的上级 */
export function pruneCoveredDepartmentIds(
  selectedIds: DepartmentId[],
  descendantMap: Map<DepartmentId, Set<DepartmentId>>,
): DepartmentId[] {
  const selected = new Set(selectedIds);
  return selectedIds.filter((id) => {
    for (const other of selected) {
      if (other !== id && descendantMap.get(other)?.has(id)) return false;
    }
    return true;
  });
}

export function isCoveredBySelectedAncestor(
  id: DepartmentId,
  selectedIds: DepartmentId[],
  descendantMap: Map<DepartmentId, Set<DepartmentId>>,
): boolean {
  return selectedIds.some(
    (selectedId) => selectedId !== id && Boolean(descendantMap.get(selectedId)?.has(id)),
  );
}
