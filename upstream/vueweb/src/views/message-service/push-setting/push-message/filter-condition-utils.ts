import type { FormDesignerDisplayFieldItem } from '@/service/api/form-designer';
import { normalizeDateTypeFormat } from '@/views/form-designer/utils/date-display';
import {
  isPercentNumberFormat,
  toPercentDisplayNumber,
  toPercentModelNumber,
} from '@/views/form-designer/utils/number-percent-format';
import { normalizeRadioOption } from '@/views/form-designer/utils/relation-attribute-utils';
import { formatDepartmentNames, formatMemberNames } from './receive-scope';
import type { FilterCondition } from './push-message-form-types';

export const NON_FILTER_FIELD_TYPES = new Set(['query', 'select_data', 'date_range']);

export const FIXED_FILTER_FIELD_IDS = new Set([
  '__fixed:created_by',
  '__fixed:created_at',
  '__fixed:updated_at',
]);

type FixedFilterFieldConfig = {
  fieldId: string;
  code: string;
  label: string;
  type: string;
};

function createFixedFilterField(config: FixedFilterFieldConfig): FormDesignerDisplayFieldItem {
  return {
    field_id: config.fieldId,
    code: config.code,
    label: config.label,
    type: config.type,
    parent_field_id: null,
    subform_field_id: null,
    depth: 0,
    display_path: config.label,
    selectable: true,
    is_subform_container: false,
    order: 9999,
    // 提交/更新时间筛选按「天」选值，匹配时按自然日比对（忽略时分秒）
    specialSettings:
      config.type === 'datetime'
        ? ({ format: 'YYYY-MM-DD' } as Record<string, unknown>)
        : undefined,
  };
}

/** 筛选/触发条件固定字段：表单实例元数据，不依赖业务场景字段接口 */
export const FIXED_FILTER_FIELDS: FormDesignerDisplayFieldItem[] = [
  createFixedFilterField({
    fieldId: '__fixed:created_by',
    code: 'created_by',
    label: '提交人',
    type: 'member',
  }),
  createFixedFilterField({
    fieldId: '__fixed:created_at',
    code: 'created_at',
    label: '提交时间',
    type: 'datetime',
  }),
  createFixedFilterField({
    fieldId: '__fixed:updated_at',
    code: 'updated_at',
    label: '更新时间',
    type: 'datetime',
  }),
];

export const TEXT_FILTER_OPERATORS = [
  { label: '等于', value: 'eq' },
  { label: '不等于', value: 'ne' },
  { label: '包含', value: 'contains' },
  { label: '不包含', value: 'not_contains' },
  { label: '为空', value: 'empty' },
  { label: '不为空', value: 'not_empty' },
];

/** 图片 / 附件：只支持有无文件，不做具体文件比对 */
export const FILE_FILTER_OPERATORS = [
  { label: '为空', value: 'empty' },
  { label: '不为空', value: 'not_empty' },
];

export const NUMBER_FILTER_OPERATORS = [
  { label: '等于', value: 'eq' },
  { label: '不等于', value: 'ne' },
  { label: '大于', value: 'gt' },
  { label: '大于等于', value: 'gte' },
  { label: '小于', value: 'lt' },
  { label: '小于等于', value: 'lte' },
  { label: '为空', value: 'empty' },
  { label: '不为空', value: 'not_empty' },
];

export const DATE_FILTER_OPERATORS = [
  { label: '等于', value: 'eq' },
  { label: '不等于', value: 'ne' },
  { label: '小于', value: 'lt' },
  { label: '大于', value: 'gt' },
  { label: '范围为', value: 'between' },
  { label: '为空', value: 'empty' },
  { label: '不为空', value: 'not_empty' },
];

export const MEMBER_FILTER_OPERATORS = [
  { label: '等于', value: 'eq' },
  { label: '不等于', value: 'ne' },
  { label: '等于任意一个', value: 'in' },
  { label: '不等于任意一个', value: 'not_in' },
  { label: '为空', value: 'empty' },
  { label: '不为空', value: 'not_empty' },
];

export const FILTER_OPERATOR_LABEL_MAP: Record<string, string> = {
  eq: '等于',
  ne: '不等于',
  in: '等于任意一个',
  not_in: '不等于任意一个',
  contains: '包含',
  not_contains: '不包含',
  gt: '大于',
  gte: '大于等于',
  lt: '小于',
  lte: '小于等于',
  between: '范围为',
  empty: '为空',
  not_empty: '不为空',
};

export const MEMBER_PICKER_SETTINGS = {
  scope: 'all_members',
};

export const DEPARTMENT_PICKER_SETTINGS = {
  scope: 'all',
  allowSelectParent: true,
  maxCount: 50,
  buttonText: '选择组织',
};

export function buildFilterConditionFields(
  scenarioFields: FormDesignerDisplayFieldItem[],
): FormDesignerDisplayFieldItem[] {
  const scenarioItems = scenarioFields.filter(
    (item) =>
      item.selectable && !item.is_subform_container && !NON_FILTER_FIELD_TYPES.has(item.type),
  );
  return [...scenarioItems, ...FIXED_FILTER_FIELDS];
}

export function isFixedFilterMetaField(fieldKey: string) {
  return FIXED_FILTER_FIELD_IDS.has(fieldKey);
}

export function isFilterMemberType(t: string): boolean {
  return t === 'member' || t === 'member_picker' || t === 'member_multi';
}

export function isFilterMemberMulti(t: string): boolean {
  return t === 'member_multi';
}

export function isFilterMemberPickerMultiple(condition: FilterCondition) {
  return (
    isFilterMemberMulti(condition.fieldType) ||
    condition.operator === 'in' ||
    condition.operator === 'not_in'
  );
}

export function isFilterDepartmentPickerMultiple(condition: FilterCondition) {
  return (
    isFilterDepartmentMulti(condition.fieldType) ||
    condition.operator === 'in' ||
    condition.operator === 'not_in'
  );
}

export function isFilterDepartmentType(t: string): boolean {
  return t === 'department' || t === 'department_picker' || t === 'department_multi';
}

export function isFilterDepartmentMulti(t: string): boolean {
  return t === 'department_multi';
}

export function isFilterFileType(t: string): boolean {
  return t === 'attachment' || t === 'image_upload';
}

export function isFilterDateType(t: string): boolean {
  return t === 'date_time' || t === 'datetime' || t === 'date';
}

export function isFilterNumberType(t: string): boolean {
  return t === 'number';
}

const CHOICE_FILTER_FIELD_TYPES = new Set(['radio', 'select', 'checkbox', 'multi_select']);

export function isFilterChoiceType(t: string): boolean {
  return CHOICE_FILTER_FIELD_TYPES.has(t);
}

export function isFilterChoiceMulti(t: string): boolean {
  return t === 'checkbox' || t === 'multi_select';
}

export function getFilterChoiceOptions(
  specialSettings?: Record<string, unknown>,
): Array<{ label: string; value: string }> {
  const raw = specialSettings?.options;
  if (!Array.isArray(raw) || !raw.length) return [];
  return raw.map((item, index) => normalizeRadioOption(item, index));
}

export function resolveFilterChoiceOptionLabel(
  value: string,
  specialSettings?: Record<string, unknown>,
): string {
  const trimmed = value.trim();
  if (!trimmed) return '';
  const options = getFilterChoiceOptions(specialSettings);
  const lower = trimmed.toLowerCase();
  const matched = options.find(
    (option) => option.value.toLowerCase() === lower || option.label.toLowerCase() === lower,
  );
  return matched?.label ?? trimmed;
}

/** 将筛选值规范为 option.value，与运行态单据存储一致 */
export function normalizeFilterChoiceStoredValue(
  value: string,
  specialSettings?: Record<string, unknown>,
): string {
  const trimmed = value.trim();
  if (!trimmed) return '';
  const options = getFilterChoiceOptions(specialSettings);
  const lower = trimmed.toLowerCase();
  const matched = options.find(
    (option) => option.value.toLowerCase() === lower || option.label.toLowerCase() === lower,
  );
  return matched?.value ?? trimmed;
}

export function isFilterRangeOperator(operator: string) {
  return operator === 'between';
}

export function filterOperatorNeedsValue(operator: string) {
  return operator !== 'empty' && operator !== 'not_empty';
}

export function findFilterConditionField(fields: FormDesignerDisplayFieldItem[], fieldKey: string) {
  return fields.find((item) => item.field_id === fieldKey);
}

export function getFilterOperatorsForField(
  fields: FormDesignerDisplayFieldItem[],
  fieldKey: string,
  fieldType?: string,
) {
  const field = findFilterConditionField(fields, fieldKey);
  const t = fieldType || field?.type || 'input_text';

  if (isFilterMemberType(t) || isFilterDepartmentType(t)) {
    return MEMBER_FILTER_OPERATORS;
  }
  if (isFilterFileType(t)) {
    return FILE_FILTER_OPERATORS;
  }
  if (isFilterDateType(t)) {
    return DATE_FILTER_OPERATORS;
  }
  if (isFilterNumberType(t)) {
    return NUMBER_FILTER_OPERATORS;
  }
  return TEXT_FILTER_OPERATORS;
}

// eslint-disable-next-line max-params -- 字段上下文拆参便于调用方传参
export function normalizeFilterOperatorForField(
  fields: FormDesignerDisplayFieldItem[],
  fieldKey: string,
  fieldType: string,
  operator: string,
) {
  const ops = getFilterOperatorsForField(fields, fieldKey, fieldType);
  return ops.some((item) => item.value === operator) ? operator : ops[0].value;
}

export function isFilterConditionValueComplete(condition: FilterCondition): boolean {
  if (!filterOperatorNeedsValue(condition.operator)) return true;

  if (isFilterRangeOperator(condition.operator)) {
    return Boolean(condition.value.trim() && (condition.valueEnd ?? '').trim());
  }
  if (isFilterMemberType(condition.fieldType)) {
    return (condition.memberRefs ?? []).length > 0;
  }
  if (isFilterDepartmentType(condition.fieldType)) {
    return (condition.departmentRefs ?? []).length > 0;
  }
  return Boolean(condition.value.trim());
}

export function findFilterConditionIncompleteMessage(conditions: FilterCondition[]) {
  for (let index = 0; index < conditions.length; index += 1) {
    const condition = conditions[index];
    if (!isFilterConditionValueComplete(condition)) {
      if (isFilterRangeOperator(condition.operator)) {
        return `第 ${index + 1} 条筛选条件请填写完整的时间范围`;
      }
      if (isFilterMemberType(condition.fieldType)) {
        return `第 ${index + 1} 条筛选条件请选择成员`;
      }
      if (isFilterDepartmentType(condition.fieldType)) {
        return `第 ${index + 1} 条筛选条件请选择部门`;
      }
      return `第 ${index + 1} 条筛选条件请填写筛选值`;
    }
  }
  return null;
}

export function resolveFilterDateFormat(ss?: Record<string, unknown>): string {
  return normalizeDateTypeFormat(ss?.format as string | undefined);
}

export function resolveFilterDatePickerType(
  ss?: Record<string, unknown>,
): 'month' | 'date' | 'datetime' {
  const fmt = resolveFilterDateFormat(ss);
  if (fmt === 'YYYY-MM') return 'month';
  if (fmt === 'YYYY-MM-DD') return 'date';
  return 'datetime';
}

export function resolveFilterDatePlaceholder(ss?: Record<string, unknown>): string {
  const t = resolveFilterDatePickerType(ss);
  if (t === 'datetime') return '请选择日期时间';
  if (t === 'month') return '请选择年月';
  return '请选择日期';
}

export function resolveFilterDateRangePickerType(
  ss?: Record<string, unknown>,
): 'monthrange' | 'daterange' | 'datetimerange' {
  const single = resolveFilterDatePickerType(ss);
  if (single === 'month') return 'monthrange';
  if (single === 'datetime') return 'datetimerange';
  return 'daterange';
}

/** 筛选日期条件下方说明：精度与匹配语义 */
export function resolveFilterDateConditionHint(
  condition: Pick<FilterCondition, 'operator' | 'specialSettings' | 'fieldType'>,
): string {
  if (!isFilterDateType(condition.fieldType)) return '';
  if (!filterOperatorNeedsValue(condition.operator)) return '';
  const picker = resolveFilterDatePickerType(condition.specialSettings);
  if (picker === 'month') {
    return '该字段类型为「年-月」，按月份匹配；「年-月」字段也不能用作「表单日期提醒」的触发字段。';
  }
  if (isFilterRangeOperator(condition.operator)) {
    if (picker === 'datetime') {
      return '时间范围按起止时刻比对（含边界）。';
    }
    return '日期范围按起止日期的整天比对（结束日含当天 23:59:59）。';
  }
  if (picker === 'datetime') {
    return '等于/比较按所选时刻精确匹配；若只要某一天，请把字段类型改为「年-月-日」，或改用「范围为」。';
  }
  return '等于某一天时，按该自然日整天匹配（提交时间含时分秒也会命中）。';
}

export function isFilterYearMonthFormat(ss?: Record<string, unknown>): boolean {
  return resolveFilterDateFormat(ss) === 'YYYY-MM';
}

export function getFilterDateRangeValue(condition: FilterCondition): [string, string] | null {
  const start = condition.value.trim();
  const end = (condition.valueEnd ?? '').trim();
  if (!start || !end) return null;
  return [start, end];
}

export function setFilterDateRangeValue(
  condition: FilterCondition,
  val: [string, string] | null | undefined,
) {
  if (!val?.length || val.length < 2) {
    condition.value = '';
    condition.valueEnd = '';
    return;
  }
  condition.value = val[0] ?? '';
  condition.valueEnd = val[1] ?? '';
}

export function formatFilterDateRangeSummary(condition: FilterCondition) {
  const start = condition.value.trim();
  const end = (condition.valueEnd ?? '').trim();
  if (!start && !end) return '';
  if (start && end) return `已选：${start} 至 ${end}`;
  return start ? `已选：${start}` : `已选：${end}`;
}

export function resolveFilterNumberPrecision(ss?: Record<string, unknown>): number | undefined {
  if (!ss?.keepDecimalDigits) return undefined;
  const n = Number(ss.precision ?? 0);
  return Number.isFinite(n) ? Math.min(6, Math.max(0, Math.trunc(n))) : 0;
}

export function isFilterNumberPercent(ss?: Record<string, unknown>): boolean {
  return isPercentNumberFormat(ss);
}

/**
 * 百分比字段存的是规范比值（0.13），筛选输入框按百分比量纲交互，
 * 否则用户填 13 会与存量为 0.13 的数据比不上。
 */
export function resolveFilterNumberInputValue(
  stored: unknown,
  ss?: Record<string, unknown>,
): number | undefined {
  if (stored === '' || stored === null || stored === undefined) return undefined;
  const n = Number(stored);
  if (!Number.isFinite(n)) return undefined;
  return isFilterNumberPercent(ss) ? toPercentDisplayNumber(n) : n;
}

export function buildFilterNumberStoredValue(
  input: number | null | undefined,
  ss?: Record<string, unknown>,
): string {
  if (input === undefined || input === null) return '';
  const n = Number(input);
  if (!Number.isFinite(n)) return '';
  return String(isFilterNumberPercent(ss) ? toPercentModelNumber(n) : n);
}

export function resolveFilterNumberPlaceholder(ss?: Record<string, unknown>): string {
  if (isFilterNumberPercent(ss)) return '请输入百分比数值';
  if (ss?.showThousandsSeparator) return '请输入数值（千分位）';
  return '请输入数值';
}

export function isFilterFixedField(field: FormDesignerDisplayFieldItem) {
  return FIXED_FILTER_FIELD_IDS.has(field.field_id);
}

export function filterFieldOptionLabel(field: FormDesignerDisplayFieldItem) {
  return field.display_path || field.label;
}

function normalizeFilterConditionValue(value: string) {
  return value.trim();
}

export function getFilterConditionFingerprint(condition: FilterCondition) {
  if (!filterOperatorNeedsValue(condition.operator)) {
    return `${condition.fieldKey}::${condition.operator}::`;
  }
  let valuePart = normalizeFilterConditionValue(condition.value);
  if (isFilterChoiceType(condition.fieldType)) {
    valuePart = normalizeFilterChoiceStoredValue(valuePart, condition.specialSettings);
  }
  if (isFilterRangeOperator(condition.operator)) {
    valuePart = `${valuePart}~${normalizeFilterConditionValue(condition.valueEnd ?? '')}`;
  } else if (isFilterMemberType(condition.fieldType) && Array.isArray(condition.memberRefs)) {
    valuePart = condition.memberRefs
      .map((r) => r.id)
      .sort()
      .join(',');
  } else if (
    isFilterDepartmentType(condition.fieldType) &&
    Array.isArray(condition.departmentRefs)
  ) {
    valuePart = condition.departmentRefs
      .map((r) => r.id)
      .sort()
      .join(',');
  }
  return `${condition.fieldKey}::${condition.operator}::${valuePart}`;
}

export function findFilterConditionDuplicateMessage(conditions: FilterCondition[]) {
  const seen = new Map<string, number>();
  for (let index = 0; index < conditions.length; index += 1) {
    const fingerprint = getFilterConditionFingerprint(conditions[index]);
    const previousIndex = seen.get(fingerprint);
    if (previousIndex !== undefined) {
      return `第 ${index + 1} 条与第 ${previousIndex + 1} 条筛选条件重复，请调整字段、运算符或筛选值`;
    }
    seen.set(fingerprint, index);
  }
  return null;
}

export function findDuplicateFilterConditionIds(conditions: FilterCondition[]) {
  const duplicateIds = new Set<string>();
  const seen = new Map<string, string>();
  conditions.forEach((condition) => {
    const fingerprint = getFilterConditionFingerprint(condition);
    const firstId = seen.get(fingerprint);
    if (firstId) {
      duplicateIds.add(firstId);
      duplicateIds.add(condition.id);
      return;
    }
    seen.set(fingerprint, condition.id);
  });
  return duplicateIds;
}

export function validateFilterConditionsList(conditions: FilterCondition[]) {
  if (!conditions.length) return null;
  return (
    findFilterConditionDuplicateMessage(conditions) ??
    findFilterConditionIncompleteMessage(conditions)
  );
}

export function ensureFilterConditionRefs(condition: FilterCondition) {
  if (!Array.isArray(condition.memberRefs)) condition.memberRefs = [];
  if (!Array.isArray(condition.departmentRefs)) condition.departmentRefs = [];
  if (!condition.fieldType) condition.fieldType = 'input_text';
  if (condition.valueEnd === undefined || condition.valueEnd === null) condition.valueEnd = '';
}

export function summarizeFilterCondition(condition: FilterCondition) {
  const op = FILTER_OPERATOR_LABEL_MAP[condition.operator] || condition.operator;
  if (!filterOperatorNeedsValue(condition.operator)) {
    return `${condition.fieldLabel} ${op}`;
  }
  if (isFilterRangeOperator(condition.operator)) {
    const start = condition.value.trim();
    const end = (condition.valueEnd ?? '').trim();
    if (!start && !end) return `${condition.fieldLabel} ${op}（未选日期）`;
    if (start && end) return `${condition.fieldLabel} ${op} ${start} 至 ${end}`;
    return `${condition.fieldLabel} ${op} ${start || end}（范围不完整）`;
  }
  if (isFilterMemberType(condition.fieldType)) {
    const names = formatMemberNames(condition.memberRefs ?? []);
    return `${condition.fieldLabel} ${op} ${names || '未选择'}`;
  }
  if (isFilterDepartmentType(condition.fieldType)) {
    const names = formatDepartmentNames(condition.departmentRefs ?? []);
    return `${condition.fieldLabel} ${op} ${names || '未选择'}`;
  }
  if (isFilterChoiceType(condition.fieldType)) {
    const label = resolveFilterChoiceOptionLabel(condition.value, condition.specialSettings);
    return `${condition.fieldLabel} ${op} ${label || '未选择'}`;
  }
  return `${condition.fieldLabel} ${op} ${condition.value}`;
}

export function summarizeFilterConditions(conditions: FilterCondition[]) {
  if (!conditions.length) return '未设置（所有单据均可触发）';
  return conditions.map(summarizeFilterCondition).join('；');
}

export function createDefaultFilterCondition(
  fields: FormDesignerDisplayFieldItem[],
  seed: number,
): FilterCondition {
  const defaultField = fields[0];
  const defaultType = defaultField?.type || 'text';
  const defaultOps = getFilterOperatorsForField(fields, defaultField?.field_id ?? '', defaultType);
  return {
    id: `condition-${seed}`,
    fieldKey: defaultField?.field_id ?? '',
    fieldLabel: defaultField?.label ?? '',
    fieldType: defaultType,
    operator: defaultOps[0]?.value ?? 'eq',
    value: '',
    valueEnd: '',
    memberRefs: [],
    departmentRefs: [],
    specialSettings: defaultField?.specialSettings,
  };
}

export function applyFilterFieldChange(
  condition: FilterCondition,
  fields: FormDesignerDisplayFieldItem[],
  fieldKey: string,
) {
  const field = fields.find((item) => item.field_id === fieldKey);
  const newType = field?.type || 'input_text';
  const fieldChanged = condition.fieldKey !== fieldKey;
  const typeChanged = condition.fieldType !== newType;
  condition.fieldKey = fieldKey;
  condition.fieldLabel = field?.label ?? fieldKey;
  condition.fieldType = newType;
  condition.specialSettings = field?.specialSettings;
  if (fieldChanged || typeChanged) {
    condition.value = '';
    condition.valueEnd = '';
    condition.memberRefs = [];
    condition.departmentRefs = [];
  }
  condition.operator = normalizeFilterOperatorForField(
    fields,
    fieldKey,
    newType,
    condition.operator,
  );
  ensureFilterConditionRefs(condition);
}

export function applyFilterOperatorChange(condition: FilterCondition, operator: string) {
  condition.operator = operator;
  if (!filterOperatorNeedsValue(operator)) {
    condition.value = '';
    condition.valueEnd = '';
    condition.memberRefs = [];
    condition.departmentRefs = [];
    return;
  }
  if (!isFilterRangeOperator(operator)) {
    condition.valueEnd = '';
  }
}
