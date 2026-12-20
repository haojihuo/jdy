/** 成员接口里能明确指向主部门的字段。不根据名称或列表顺序猜测。 */
export interface PrimaryDepartmentSource {
  primary_dept_id?: number | string | null;
  primary_department_name?: string | null;
  departments?: Array<{
    dept_id?: number | string | null;
    dept_name?: string | null;
    is_primary?: boolean | null;
  }> | null;
}

export interface PrimaryDepartmentRef {
  id: string;
  name: string;
}

function readDepartmentId(value: unknown): string {
  if (value === null || value === undefined) return '';
  const text = String(value).trim();
  if (!text || text === '0') return '';
  return text;
}

/**
 * 优先使用有效的 primary_dept_id。
 * 该字段为空时，仅在 departments 里恰好有一个 is_primary 部门时使用它。
 */
export function resolvePrimaryDepartmentFromMember(
  member: PrimaryDepartmentSource | null | undefined,
): PrimaryDepartmentRef | null {
  if (!member) return null;
  const primaryId = readDepartmentId(member.primary_dept_id);
  if (primaryId) {
    const name = String(member.primary_department_name ?? '').trim();
    return { id: primaryId, name: name || primaryId };
  }

  const markedIds = new Set<string>();
  let markedName = '';
  for (const item of member.departments ?? []) {
    const id = item?.is_primary === true ? readDepartmentId(item.dept_id) : '';
    if (id) {
      markedIds.add(id);
      if (!markedName) markedName = String(item.dept_name ?? '').trim();
    }
  }
  if (markedIds.size !== 1) return null;
  const id = [...markedIds][0];
  return { id, name: markedName || id };
}

export function retainAllowedDepartments<T extends { id: string }>(
  selected: T[],
  allowedIds: readonly string[],
  options: { loading?: boolean; readonly?: boolean; unresolved?: boolean },
): T[] {
  if (options.loading || options.readonly || options.unresolved) return selected;
  const allowed = new Set(allowedIds);
  return selected.filter((item) => allowed.has(item.id));
}
