import type { FormDesignerDisplayFieldItem } from '@/service/api/form-designer';
import type { FieldSchema } from '../types/schema';
import {
  SELECT_DATA_FILTER_OPERATOR_LABEL,
  type SelectDataFilterCondition,
  type SelectDataFilterOperator,
  defaultSelectDataFilterOperator,
  isDateTimeFilterFieldType,
  normalizeSelectDataFilterOperator,
  selectDataFilterOperatorNeedsList,
  selectDataFilterOperatorNeedsNumberRange,
  selectDataFilterOperatorsForFieldType,
} from './select-data-runtime-utils';

export type LinkageFilterValueType = 'form_field' | 'static';

export const LINKAGE_FILTER_VALUE_TYPE_OPTIONS: { value: LinkageFilterValueType; label: string }[] =
  [
    { value: 'form_field', label: '当前表单字段' },
    { value: 'static', label: '自定义' },
  ];

const LINKAGE_VALUE_LESS_OPERATORS = new Set<SelectDataFilterOperator>(['empty', 'not_empty']);

const FILTERABLE_CURRENT_FORM_FIELD_TYPES = new Set([
  'input_text',
  'textarea',
  'number',
  'date_time',
  'date_range',
  'radio',
  'checkbox',
  'select',
  'multi_select',
  'member_picker',
  'member_multi',
  'department_picker',
  'department_multi',
  'serial_number',
]);

/** 与「选择数据」的过滤条件共用同一套按类型分组的运算符，避免两处配置说法不一致 */
export function linkageOperatorOptionsForSource(
  source: FormDesignerDisplayFieldItem | undefined,
): { value: SelectDataFilterOperator; label: string }[] {
  return selectDataFilterOperatorsForFieldType(source?.type).map((value) => ({
    value,
    label: SELECT_DATA_FILTER_OPERATOR_LABEL[value],
  }));
}

export function normalizeLinkageOperatorForSource(
  source: FormDesignerDisplayFieldItem | undefined,
  operator: SelectDataFilterOperator,
): SelectDataFilterOperator {
  return normalizeSelectDataFilterOperator(source?.type, operator);
}

export function defaultLinkageOperatorForSource(
  source: FormDesignerDisplayFieldItem | undefined,
): SelectDataFilterOperator {
  return defaultSelectDataFilterOperator(source?.type);
}

export function linkageOperatorNeedsList(operator: SelectDataFilterOperator): boolean {
  return selectDataFilterOperatorNeedsList(operator);
}

export function linkageOperatorNeedsNumberRange(
  operator: SelectDataFilterOperator,
  source: FormDesignerDisplayFieldItem | undefined,
): boolean {
  return selectDataFilterOperatorNeedsNumberRange(operator, source?.type);
}

export function linkageOperatorNeedsValue(operator: SelectDataFilterOperator): boolean {
  return !LINKAGE_VALUE_LESS_OPERATORS.has(operator);
}

export function isLinkageDateTimeSingleCompareOperator(
  operator: SelectDataFilterOperator,
): boolean {
  return operator === 'eq' || operator === 'ne' || operator === 'gte' || operator === 'lte';
}

function walkCurrentFormFields(
  fields: FieldSchema[],
  excludeFieldId: string,
  out: FieldSchema[],
): void {
  for (const field of fields) {
    if (field.id === excludeFieldId) {
      /* skip self */
    } else if (field.type === 'divider' || field.type === 'query') {
      /* skip */
    } else if (field.type === 'subform' || field.type === 'tabs') {
      if (field.children?.length) walkCurrentFormFields(field.children, excludeFieldId, out);
    } else if (FILTERABLE_CURRENT_FORM_FIELD_TYPES.has(field.type)) {
      out.push(field);
    }
  }
}

export function listCurrentFormFieldsForLinkageFilter(
  allFields: FieldSchema[],
  excludeFieldId: string,
): FieldSchema[] {
  const out: FieldSchema[] = [];
  walkCurrentFormFields(allFields, excludeFieldId, out);
  return out;
}

export function currentFormTargetsForLinkageFilterRow(input: {
  row: SelectDataFilterCondition;
  source: FormDesignerDisplayFieldItem | undefined;
  allFields: FieldSchema[];
  excludeFieldId: string;
}): FieldSchema[] {
  const { row, source, allFields, excludeFieldId } = input;
  const base = listCurrentFormFieldsForLinkageFilter(allFields, excludeFieldId);
  if (row.operator === 'range') {
    return base.filter((field) => field.type === 'date_time' || field.type === 'date_range');
  }
  if (isDateTimeFilterFieldType(source?.type)) {
    return base.filter((field) => field.type === 'date_time');
  }
  return base;
}

export function resolveLinkageValueTypeAfterSourceChange(input: {
  row: SelectDataFilterCondition;
  nextOperator: SelectDataFilterOperator;
  operatorChanged: boolean;
  source?: FormDesignerDisplayFieldItem;
}): LinkageFilterValueType {
  const { row, nextOperator, operatorChanged, source } = input;
  if (nextOperator === 'range') {
    // 区间只有固定值形态：日期用区间选择器，数字用两个输入框
    if (isDateTimeFilterFieldType(source?.type)) return 'static';
    if (linkageOperatorNeedsNumberRange(nextOperator, source)) return 'static';
  }
  if (operatorChanged) return 'form_field';
  return row.valueType === 'static' ? 'static' : 'form_field';
}

export function parseLinkageFilterDateRange(staticValue: string): [string, string] | undefined {
  const trimmed = staticValue.trim();
  if (!trimmed) return undefined;
  try {
    const parsed = JSON.parse(trimmed) as unknown;
    if (Array.isArray(parsed) && parsed.length >= 2) {
      const start = String(parsed[0] ?? '').trim();
      const end = String(parsed[1] ?? '').trim();
      if (start && end) return [start, end];
    }
  } catch {
    /* comma split fallback */
  }
  const parts = trimmed
    .split(',')
    .map((part) => part.trim())
    .filter(Boolean);
  if (parts.length >= 2) return [parts[0], parts[1]];
  return undefined;
}

export function serializeLinkageFilterDateRange(
  value: [string, string] | null | undefined,
): string {
  if (!value || value.length < 2) return '';
  const start = String(value[0] ?? '').trim();
  const end = String(value[1] ?? '').trim();
  if (!start || !end) return '';
  return JSON.stringify([start, end]);
}

export function isLinkageFilterRowComplete(row: SelectDataFilterCondition): boolean {
  if (!row.sourceFieldId) return false;
  if (!linkageOperatorNeedsValue(row.operator)) return true;
  if (row.valueType === 'static') {
    return String(row.staticValue ?? '').trim() !== '';
  }
  return Boolean(row.targetFieldId);
}
