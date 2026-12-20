import type { PersistedFieldSchema } from '@/views/form-designer/types/schema';

/** 子表容器类型（含历史别名） */
export function isSubformContainerType(type: string | undefined): boolean {
  return type === 'subform' || type === 'child_table';
}

/**
 * 打印侧可拖「整表明细」的子表容器。
 * 子表可在根上，也可挂在 tabs 下（parentId = tabs 字段 id）；
 * 仅排除「子表套子表」。
 */
export function listSubformContainers(fields: PersistedFieldSchema[]): PersistedFieldSchema[] {
  const byId = new Map(fields.map((f) => [f.id, f]));
  return fields.filter((f) => {
    if (!isSubformContainerType(f.type)) return false;
    if (!f.parentId) return true;
    const parent = byId.get(f.parentId);
    if (!parent) return true;
    if (isSubformContainerType(parent.type)) return false;
    return true;
  });
}

export function subformContainerIdSet(fields: PersistedFieldSchema[]): Set<string> {
  return new Set(listSubformContainers(fields).map((f) => f.id));
}

/** 是否为某子表下的列字段（不应出现在主表/标签页扁平列表） */
export function isSubformChildField(field: PersistedFieldSchema, subformIds: Set<string>): boolean {
  return Boolean(field.parentId && subformIds.has(field.parentId));
}
