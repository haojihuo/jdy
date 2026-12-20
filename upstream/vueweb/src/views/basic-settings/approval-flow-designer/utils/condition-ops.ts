import type { ConditionOperator, ConditionRule } from '../types';

/**
 * 条件运算符按组件类型给不同子集。
 *
 * 日期的「动态筛选」（今天、最近七天这类）这批先不做——那是另一套相对时间，
 * 不是多一个运算符那么简单。
 */

export const CONDITION_OP_LABEL: Record<ConditionOperator, string> = {
  eq: '等于',
  ne: '不等于',
  in: '等于任意一个',
  notIn: '不等于任意一个',
  contains: '包含',
  notContains: '不包含',
  containsAny: '包含任意一个',
  containsAll: '同时包含',
  gt: '大于',
  lt: '小于',
  gte: '大于等于',
  lte: '小于等于',
  between: '选择范围',
  empty: '为空',
  notEmpty: '不为空',
};

/** 多行文本：没有等于。整段对不上「等于某句」是常态，只问包不包含、填没填 */
const TEXTAREA_OPS: ConditionOperator[] = ['contains', 'notContains', 'empty', 'notEmpty'];

/** 单行文本、单选、下拉：标量，等于 / 等于任意一个 / 包含 都能说清 */
const TEXT_OPS: ConditionOperator[] = [
  'eq',
  'ne',
  'in',
  'notIn',
  'contains',
  'notContains',
  'empty',
  'notEmpty',
];

/** 数字：比较加上范围。范围用 between，两个值落在 value / value2 */
const NUMBER_OPS: ConditionOperator[] = [
  'eq',
  'ne',
  'gt',
  'gte',
  'lt',
  'lte',
  'between',
  'empty',
  'notEmpty',
];

/** 日期时间：没有大于、小于，只有等于和两端闭区间 */
const DATE_OPS: ConditionOperator[] = ['eq', 'ne', 'gte', 'lte', 'between', 'empty', 'notEmpty'];

/**
 * 复选框 / 下拉复选 / 成员多选 / 部门多选：一组勾选项。
 * 包含任意一个 / 同时包含 说的是集合，不能复用文本的「包含」（那是子串）。
 */
const SET_OPS: ConditionOperator[] = ['containsAny', 'containsAll', 'eq', 'empty', 'notEmpty'];

/** 成员单选 / 部门单选：按身份比，没有「包含」这种子串说法 */
const IDENTITY_OPS: ConditionOperator[] = ['eq', 'ne', 'in', 'notIn', 'empty', 'notEmpty'];

export function isNumberFieldType(type: string | undefined): boolean {
  return (type ?? '') === 'number';
}

export function isDateFieldType(type: string | undefined): boolean {
  const t = type ?? '';
  return t === 'date_time' || t === 'date';
}

export function isTextareaFieldType(type: string | undefined): boolean {
  return (type ?? '') === 'textarea';
}

export function isCheckboxFieldType(type: string | undefined): boolean {
  return (type ?? '') === 'checkbox';
}

export function isMemberFieldType(type: string | undefined): boolean {
  const t = type ?? '';
  return t === 'member_picker' || t === 'member_multi';
}

export function isDepartmentFieldType(type: string | undefined): boolean {
  const t = type ?? '';
  return t === 'department_picker' || t === 'department_multi';
}

export function isSetFieldType(type: string | undefined): boolean {
  const t = type ?? '';
  return (
    t === 'checkbox' || t === 'multi_select' || t === 'member_multi' || t === 'department_multi'
  );
}

export function isIdentityFieldType(type: string | undefined): boolean {
  const t = type ?? '';
  return t === 'member_picker' || t === 'department_picker';
}

export function opsForFieldType(type: string | undefined): ConditionOperator[] {
  if (isTextareaFieldType(type)) return TEXTAREA_OPS;
  if (isNumberFieldType(type)) return NUMBER_OPS;
  if (isDateFieldType(type)) return DATE_OPS;
  if (isSetFieldType(type)) return SET_OPS;
  if (isIdentityFieldType(type)) return IDENTITY_OPS;
  // 单行文本、单选、下拉、流水号
  return TEXT_OPS;
}

export function operatorNeedsValue(op: ConditionOperator): boolean {
  return op !== 'empty' && op !== 'notEmpty';
}

export function operatorNeedsRange(op: ConditionOperator): boolean {
  return op === 'between';
}

export function operatorNeedsList(op: ConditionOperator): boolean {
  return op === 'in' || op === 'notIn' || op === 'containsAny' || op === 'containsAll';
}

/**
 * 成员 / 部门单选的等于、不等于只能点一个；
 * 等于任意一个、不等于任意一个，以及多选字段，都是多选。
 */
export function conditionValuePickMultiple(
  type: string | undefined,
  op: ConditionOperator,
): boolean {
  return !(
    (type === 'department_picker' || type === 'member_picker') &&
    (op === 'eq' || op === 'ne')
  );
}

export interface ConditionDeptPickerExtras {
  unfilled: boolean;
  includeSubDepts: boolean;
}

/**
 * 部门条件取值里，「未填写 / 动态包含下级」按运算符出：
 * - 单选 + 等于任意一个：两项都出
 * - 多选 + 包含任意一个：只出动态包含下级
 * - 其余（等于、不等于、不等于任意一个、同时包含）：都不出
 */
export function conditionDeptPickerExtras(
  type: string | undefined,
  op: ConditionOperator,
): ConditionDeptPickerExtras {
  if (type === 'department_picker' && op === 'in') {
    return { unfilled: true, includeSubDepts: true };
  }
  if (type === 'department_multi' && op === 'containsAny') {
    return { unfilled: false, includeSubDepts: true };
  }
  return { unfilled: false, includeSubDepts: false };
}

export interface ConditionMemberPickerExtras {
  unfilled: boolean;
}

/**
 * 成员条件取值里，「未填写」只在成员单选 + 等于任意一个出。
 * 等于、不等于、不等于任意一个，以及成员多选，都不出。
 */
export function conditionMemberPickerExtras(
  type: string | undefined,
  op: ConditionOperator,
): ConditionMemberPickerExtras {
  if (type === 'member_picker' && op === 'in') {
    return { unfilled: true };
  }
  return { unfilled: false };
}

/** 预览 / 节点摘要里条件右侧那一段 */
export function formatConditionExpect(
  rule: Pick<
    ConditionRule,
    'operator' | 'value' | 'value2' | 'valueRefs' | 'includeEmpty' | 'includeSubDepts'
  >,
): string {
  if (!operatorNeedsValue(rule.operator)) return '';
  if (operatorNeedsRange(rule.operator)) {
    return `${rule.value || '?'} ~ ${rule.value2 || '?'}`;
  }
  const names = (rule.valueRefs ?? []).map((item) => item.name.trim() || item.id).filter(Boolean);
  const parts = names.length
    ? [...names]
    : rule.value
        .split(/[,，]/)
        .map((item) => item.trim())
        .filter(Boolean);
  if (rule.includeEmpty) parts.push('未填写');
  let text = parts.join('、') || '?';
  if (rule.includeSubDepts) text += '（含下级）';
  return text;
}
