import { ElMessage } from 'element-plus';
import { openDepartmentPicker } from '@/features/department-picker/composables/use-department-picker';
import { openMemberPicker } from '@/features/member-picker/composables/use-member-picker';
import { fetchMemberPickerData } from '@/features/member-picker/service/member-api';

/** 「固定的人」「固定的部门」里的一个：id 是组织成员号 / 部门号，和字段里存的一样 */
export interface FixedPick {
  id: number;
  name: string;
}

/** 多选字段一次最多填几个（和后端同一个数）；单选只能一个 */
export function fixedLimit(fieldType: string): number {
  return fieldType.endsWith('_multi') ? 20 : 1;
}

const validIds = (list: Array<{ id: string; name: string }>): FixedPick[] =>
  list.map((x) => ({ id: Number(x.id), name: x.name })).filter((x) => Number.isInteger(x.id) && x.id > 0);

interface PickInput {
  kind: 'member' | 'dept';
  label: string;
  max: number;
  current: FixedPick[];
}

async function pickMembers({ label, max, current }: PickInput): Promise<FixedPick[]> {
  // 名册里已经没有的人（离职了）不带进选人框，等于重新选
  const roster = current.length ? await fetchMemberPickerData().catch(() => null) : null;
  const seeds = (roster?.members ?? []).filter((m) => current.some((c) => String(c.id) === m.id));
  const { members } = await openMemberPicker({
    title: `「${label}」固定填谁`,
    selectedIds: seeds.map((m) => m.id),
    selectedMembers: seeds,
    maxSelection: max,
    blockFrozenSelection: true,
  });
  return validIds(members);
}

async function pickDepts({ label, max, current }: PickInput): Promise<FixedPick[]> {
  const { departments } = await openDepartmentPicker({
    title: `「${label}」固定填哪个部门`,
    multiple: max > 1,
    maxSelection: max,
    selectedIds: current.map((d) => String(d.id)),
    selectedDepartments: current.map((d) => ({ id: String(d.id), name: d.name })),
  });
  const picked = validIds(departments);
  if (departments.length && !picked.length) ElMessage.error('部门没有取到，请稍后再选');
  return picked;
}

/** 取消选择时返回 null，原来选的不动 */
export async function pickFixed(input: PickInput): Promise<FixedPick[] | null> {
  try {
    return await (input.kind === 'member' ? pickMembers(input) : pickDepts(input));
  } catch {
    return null;
  }
}
