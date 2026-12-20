import type { FieldSchema } from '../types/schema';

export function getOrgScopeLabel(scope: unknown, kind: 'member' | 'department'): string {
  const s = String(scope || '');
  if (kind === 'member') {
    return (
      (
        {
          all_members: '全部成员',
          custom: '自定义范围',
          by_department_field: '由部门字段确定',
        } as Record<string, string>
      )[s] || '全部成员'
    );
  }
  return (
    (
      {
        all: '全部部门',
        current: '当前部门',
        current_and_sub: '当前部门及下级',
      } as Record<string, string>
    )[s] || '全部部门'
  );
}

export function findFieldById(fields: FieldSchema[] | undefined, id: unknown): FieldSchema | null {
  const target = String(id || '').trim();
  if (!target || !Array.isArray(fields)) return null;
  const stack = [...fields];
  while (stack.length) {
    const f = stack.shift();
    if (!f) {
      // no-op
    } else {
      if (f.id === target) return f;
      if (Array.isArray(f.children) && f.children.length) stack.push(...f.children);
    }
  }
  return null;
}

export function getMemberScopeLabel(field: FieldSchema, allFields?: FieldSchema[]): string {
  const scope = String(field.specialSettings?.scope ?? 'all_members');
  if (scope === 'all_members') return '全部成员';
  if (scope === 'custom') {
    const members = Array.isArray(field.specialSettings?.customScopeMembers)
      ? field.specialSettings.customScopeMembers
      : [];
    const count = members.filter(
      (m) => m && typeof m === 'object' && String((m as { id?: string }).id ?? '').trim(),
    ).length;
    return count > 0 ? `自定义范围（${count} 人）` : '自定义范围';
  }
  if (scope === 'by_department_field') {
    const linkedId = field.specialSettings?.relatedDepartmentFieldId;
    const linked = findFieldById(allFields, linkedId);
    if (linked) return `由部门字段确定：${linked.label}`;
    const missing = Boolean(String(linkedId ?? '').trim()) && Boolean(allFields?.length);
    return missing ? '由部门字段确定（关联部门字段已删除）' : '由部门字段确定';
  }
  return '全部成员';
}
