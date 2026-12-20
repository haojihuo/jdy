import type { MemberFieldRef } from '@/views/form-designer/utils/member-field-utils';
import type { DepartmentFieldRef } from '@/views/form-designer/utils/department-field-utils';

export type ReceiveScopeTabKey = 'all_staff' | 'org_tree' | 'specified_users' | 'form_designer';

export interface ReceiveScopeFormMemberField {
  fieldKey: string;
  fieldLabel: string;
  fieldType: string;
}

export interface ReceiveScopeState {
  allStaff: boolean;
  orgTree: boolean;
  specifiedUsers: boolean;
  formDesigner: boolean;
  recipientMembers: MemberFieldRef[];
  recipientDepartments: DepartmentFieldRef[];
  formMemberFields: ReceiveScopeFormMemberField[];
}

export type BusinessTimeOffsetMode = 'current' | 'before' | 'after';
export type BusinessTimeOffsetUnit = 'minute' | 'hour' | 'day';

export const RECEIVE_SCOPE_TAB_OPTIONS: Array<{ key: ReceiveScopeTabKey; label: string }> = [
  { key: 'all_staff', label: '企业全员' },
  { key: 'org_tree', label: '按组织树选择' },
  { key: 'specified_users', label: '指定人员' },
  { key: 'form_designer', label: '表单设计器' },
];

export const BUSINESS_TIME_OFFSET_MODE_OPTIONS: Array<{
  label: string;
  value: BusinessTimeOffsetMode;
}> = [
  { label: '当前', value: 'current' },
  { label: '之前', value: 'before' },
  { label: '之后', value: 'after' },
];

export const BUSINESS_TIME_OFFSET_UNIT_OPTIONS: Array<{
  label: string;
  value: BusinessTimeOffsetUnit;
}> = [
  { label: '分钟', value: 'minute' },
  { label: '小时', value: 'hour' },
  { label: '天', value: 'day' },
];

/** 分钟级偏移下限：与执行发现粒度对齐，禁止小于 5 分钟 */
export const BUSINESS_TIME_MINUTE_OFFSET_MIN = 5;

export function resolveBusinessTimeOffsetMin(unit: BusinessTimeOffsetUnit): number {
  return unit === 'minute' ? BUSINESS_TIME_MINUTE_OFFSET_MIN : 1;
}

export function clampBusinessTimeOffsetValue(value: number, unit: BusinessTimeOffsetUnit): number {
  const min = resolveBusinessTimeOffsetMin(unit);
  const num = Number(value);
  if (!Number.isFinite(num) || num < min) return min;
  return Math.min(9999, Math.floor(num));
}

/** 兼容旧 meta 里误存的 second */
export function normalizeBusinessTimeOffsetUnit(raw: unknown): BusinessTimeOffsetUnit {
  if (raw === 'hour' || raw === 'day' || raw === 'minute') return raw;
  return 'minute';
}

export function createDefaultReceiveScopeState(): ReceiveScopeState {
  return {
    allStaff: true,
    orgTree: false,
    specifiedUsers: false,
    formDesigner: false,
    recipientMembers: [],
    recipientDepartments: [],
    formMemberFields: [],
  };
}

export function cloneReceiveScopeState(state: ReceiveScopeState): ReceiveScopeState {
  return {
    ...state,
    recipientMembers: [...state.recipientMembers],
    recipientDepartments: [...state.recipientDepartments],
    formMemberFields: [...state.formMemberFields],
  };
}

export function formatMemberDisplayLabel(member: MemberFieldRef): string {
  const name = String(member.name ?? '').trim();
  if (!name) return '';
  const dept = String(member.department ?? '').trim();
  const jobNo = String(member.jobNo ?? '').trim();
  // 部门为主消歧；工号非必填，有才附上，避免空括号
  const bits = [dept, jobNo ? `工号${jobNo}` : ''].filter(Boolean);
  if (!bits.length) return name;
  return `${name}（${bits.join(' · ')}）`;
}

export function formatMemberNames(members: MemberFieldRef[]): string {
  const names = members.map((item) => formatMemberDisplayLabel(item)).filter(Boolean);
  return names.length ? names.join('、') : '';
}

export function formatDepartmentNames(departments: DepartmentFieldRef[]): string {
  const names = departments.map((item) => item.name?.trim()).filter(Boolean);
  return names.length ? names.join('、') : '';
}

export function buildReceiveTargets(state: ReceiveScopeState): string {
  const parts: string[] = [];
  if (state.allStaff) parts.push('all_staff');
  if (state.orgTree && state.recipientDepartments.length) parts.push('org_tree');
  if (state.specifiedUsers && state.recipientMembers.length) parts.push('specified_users');
  if (state.formDesigner && state.formMemberFields.length) {
    const keys = state.formMemberFields
      .map((item) => String(item.fieldKey ?? '').trim())
      .filter(Boolean);
    // 把字段 key 挂在 sendman 上，详情/列表即使丢 meta 也能回读动态接收人
    parts.push(keys.length ? `form_designer:${keys.join('|')}` : 'form_designer');
  }
  return parts.join(',') || 'all_staff';
}

export function resolveFixedReceiveScopeSummary(state: ReceiveScopeState): string {
  const parts: string[] = [];
  if (state.allStaff) parts.push('企业全员');
  if (state.orgTree && state.recipientDepartments.length) {
    parts.push(`组织：${formatDepartmentNames(state.recipientDepartments)}`);
  }
  if (state.specifiedUsers && state.recipientMembers.length) {
    parts.push(`指定人员：${formatMemberNames(state.recipientMembers)}`);
  }
  return parts.length ? parts.join('；') : '未配置';
}

export function resolveDynamicReceiveScopeSummary(state: ReceiveScopeState): string {
  if (state.formDesigner && state.formMemberFields.length) {
    return state.formMemberFields.map((item) => item.fieldLabel).join('、');
  }
  return '未配置';
}

export function hasFixedReceiveScope(state: ReceiveScopeState): boolean {
  return (
    state.allStaff ||
    (state.orgTree && state.recipientDepartments.length > 0) ||
    (state.specifiedUsers && state.recipientMembers.length > 0)
  );
}

export function hasDynamicReceiveScope(state: ReceiveScopeState): boolean {
  return state.formDesigner && state.formMemberFields.length > 0;
}

export type ReceiveScopeChipKind = 'all' | 'member' | 'department' | 'field';

export interface ReceiveScopeChip {
  id: string;
  label: string;
  kind: ReceiveScopeChipKind;
}

/** 配置回显 chip（不是预计接收人样本名单） */
export function buildReceiveScopeChips(state: ReceiveScopeState): ReceiveScopeChip[] {
  const chips: ReceiveScopeChip[] = [];
  if (state.allStaff) {
    chips.push({ id: 'all-staff', label: '企业全员', kind: 'all' });
  }
  if (state.orgTree) {
    state.recipientDepartments.forEach((item, index) => {
      const name = item.name?.trim() || String(item.id);
      chips.push({ id: `dept-${item.id}-${index}`, label: name, kind: 'department' });
    });
  }
  if (state.specifiedUsers) {
    state.recipientMembers.forEach((item, index) => {
      const name = item.name?.trim() || String(item.id);
      chips.push({ id: `member-${item.id}-${index}`, label: name, kind: 'member' });
    });
  }
  if (state.formDesigner) {
    state.formMemberFields.forEach((item, index) => {
      chips.push({
        id: `field-${item.fieldKey}-${index}`,
        label: item.fieldLabel || item.fieldKey,
        kind: 'field',
      });
    });
  }
  return chips;
}

export function resolveReceiveScopeSummary(state: ReceiveScopeState): string {
  const fixed = resolveFixedReceiveScopeSummary(state);
  const dynamic = resolveDynamicReceiveScopeSummary(state);
  const parts: string[] = [];
  if (fixed !== '未配置') parts.push(`固定：${fixed}`);
  if (dynamic !== '未配置') parts.push(`动态：${dynamic}`);
  return parts.length ? parts.join('；') : '未配置';
}

export function validateReceiveScopeState(state: ReceiveScopeState): string | null {
  const hasAllStaff = state.allStaff;
  const hasOrg = state.orgTree && state.recipientDepartments.length > 0;
  const hasSpecified = state.specifiedUsers && state.recipientMembers.length > 0;
  const hasFormFields = state.formDesigner && state.formMemberFields.length > 0;

  if (!hasAllStaff && !hasOrg && !hasSpecified && !hasFormFields) {
    return '请至少配置一种接收范围';
  }
  if (hasAllStaff && hasFormFields) {
    return '企业全员已覆盖全部成员，请取消全员后再选表单成员字段';
  }
  if (state.orgTree && !state.recipientDepartments.length) {
    return '已启用「按组织树选择」，请选择组织';
  }
  if (state.specifiedUsers && !state.recipientMembers.length) {
    return '已启用「指定人员」，请选择人员';
  }
  if (state.formDesigner && !state.formMemberFields.length) {
    return '已启用「表单成员字段」，请选择本表单的成员字段';
  }
  return null;
}

/** 归一化：企业全员与表单成员字段互斥（保留全员，清动态） */
export function normalizeReceiveScopeMutex(state: ReceiveScopeState): ReceiveScopeState {
  const next = cloneReceiveScopeState(state);
  if (next.allStaff && (next.formDesigner || next.formMemberFields.length)) {
    next.formDesigner = false;
    next.formMemberFields = [];
  }
  return next;
}

export function migrateLegacyReceiveMethod(
  receiveMethod: string,
  members: MemberFieldRef[],
  departments: DepartmentFieldRef[],
): ReceiveScopeState {
  const state = createDefaultReceiveScopeState();
  if (receiveMethod === 'org_tree') {
    state.allStaff = false;
    state.orgTree = true;
    state.recipientDepartments = [...departments];
    return state;
  }
  if (receiveMethod === 'specified_users') {
    state.allStaff = false;
    state.specifiedUsers = true;
    state.recipientMembers = [...members];
    return state;
  }
  if (receiveMethod === 'role_permission') {
    state.allStaff = false;
    return state;
  }
  return state;
}
