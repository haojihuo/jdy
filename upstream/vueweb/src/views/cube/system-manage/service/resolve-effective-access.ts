import type { FormPublishEffectiveAccessDto } from '@/service/api/form-publish';
import type { TreeNodeKind } from '@/service/api/system-column';

const RUNTIME_LEAF_KINDS = new Set<TreeNodeKind>(['form', 'aggregate', 'dashboard', 'custom_page']);

/** 是否为 CUBE 运行态需校验发布权限的栏目叶子 */
export function isRuntimeLeafKind(kind: TreeNodeKind | undefined | null): boolean {
  if (!kind) return false;
  return RUNTIME_LEAF_KINDS.has(kind);
}

/** 当前用户是否命中栏目的有效发布权限 */
export function hasPublishEffectiveAccess(
  access: FormPublishEffectiveAccessDto | null | undefined,
): boolean {
  if (!access) return false;
  if (access.can_read || access.can_create || access.can_mutate) return true;
  const scope = String(access.data_scope ?? '').trim();
  return scope.length > 0;
}
