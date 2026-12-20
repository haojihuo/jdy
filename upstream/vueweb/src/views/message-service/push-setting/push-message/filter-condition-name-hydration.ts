import type { PickerMember } from '@/features/member-picker';
type NamedRef = { id?: string | number; name?: string };
type ConditionWithRefs = { memberRefs?: NamedRef[]; departmentRefs?: NamedRef[] };

function needsNameHydration(id: string, name: string): boolean {
  const current = name.trim();
  return !current || current === id || /^\d+$/.test(current);
}

/** 筛选组件保存 IAM 成员 ID，与落库的接收人 user_id 回显口径不同。 */
export function hydrateFilterConditionNames<T extends ConditionWithRefs>(
  conditions: T[],
  members: PickerMember[],
  deptNames: Map<string, string>,
): T[] {
  const byIam = new Map(members.map((member) => [String(member.id), member.name]));
  return conditions.map((condition) => ({
    ...condition,
    memberRefs: condition.memberRefs?.map((ref) => {
      const id = String(ref.id ?? '').trim();
      const current = String(ref.name ?? '').trim();
      if (!needsNameHydration(id, current)) return ref;
      return { ...ref, name: byIam.get(id) || current || id };
    }),
    departmentRefs: condition.departmentRefs?.map((ref) => {
      const id = String(ref.id ?? '').trim();
      const current = String(ref.name ?? '').trim();
      if (!needsNameHydration(id, current)) return ref;
      return { ...ref, name: deptNames.get(id) || current || id };
    }),
  })) as T[];
}
