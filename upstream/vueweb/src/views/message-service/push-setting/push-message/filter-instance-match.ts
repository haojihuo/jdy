import {
  type MemberFieldRef,
  normalizeMemberFieldValue,
  normalizeMemberMultiValue,
} from '@/views/form-designer/utils/member-field-utils';
import {
  normalizeDepartmentFieldValue,
  normalizeDepartmentMultiValue,
} from '@/views/form-designer/utils/department-field-utils';
import type { FilterCondition } from './push-message-form-types';
import {
  getFilterChoiceOptions,
  isFilterChoiceMulti,
  isFilterChoiceType,
  isFilterDateType,
  isFilterDepartmentType,
  isFilterFileType,
  isFilterMemberType,
} from './filter-condition-utils';
import { matchFilterDateOperator } from './filter-date-compare';

export interface FormInstanceForFilter {
  root_values: Record<string, unknown>;
  created_by?: number;
  created_at?: string | null;
  updated_at?: string | null;
}

function normalizeText(value: unknown): string {
  if (value === null || value === undefined) return '';
  return String(value).trim();
}

/** 图片 / 附件：空数组、空对象、无有效文件项都视为空 */
function isFilterFileValueEmpty(raw: unknown): boolean {
  if (raw === null || raw === undefined) return true;
  if (Array.isArray(raw)) {
    return raw.length === 0 || raw.every((item) => isFilterFileValueEmpty(item));
  }
  if (typeof raw === 'object') {
    const row = raw as Record<string, unknown>;
    const id = String(row.id ?? row.file_id ?? row.url ?? row.path ?? '').trim();
    const name = String(row.name ?? row.file_name ?? '').trim();
    return !id && !name;
  }
  return normalizeText(raw) === '';
}

function matchFileOperator(raw: unknown, operator: string): boolean {
  const empty = isFilterFileValueEmpty(raw);
  if (operator === 'empty') return empty;
  if (operator === 'not_empty') return !empty;
  return false;
}

export type FormFieldCodeMap = Map<string, string>;

export function buildFormFieldCodeMap(
  fields: Array<{ field_id: string; code?: string | null }>,
): FormFieldCodeMap {
  const map = new Map<string, string>();
  for (const field of fields) {
    const code = String(field.code ?? '').trim();
    if (code) map.set(field.field_id, code);
  }
  return map;
}

function resolveRootValue(
  rootValues: Record<string, unknown>,
  fieldKey: string,
  fieldCodeMap?: FormFieldCodeMap,
): unknown {
  const code = fieldCodeMap?.get(fieldKey);
  if (code && rootValues[code] !== undefined) {
    return rootValues[code];
  }
  if (fieldKey && rootValues[fieldKey] !== undefined) {
    return rootValues[fieldKey];
  }
  return undefined;
}

function resolveInstanceFieldRaw(
  instance: FormInstanceForFilter,
  condition: FilterCondition,
  fieldCodeMap?: FormFieldCodeMap,
): unknown {
  if (condition.fieldKey === '__fixed:created_by') {
    return instance.created_by ?? null;
  }
  if (condition.fieldKey === '__fixed:created_at') {
    return instance.created_at ?? null;
  }
  if (condition.fieldKey === '__fixed:updated_at') {
    return instance.updated_at ?? null;
  }
  return resolveRootValue(instance.root_values, condition.fieldKey, fieldCodeMap);
}

function collectMemberIds(raw: unknown): string[] {
  if (Array.isArray(raw)) {
    return normalizeMemberMultiValue(raw)
      .map((item) => item.id)
      .filter(Boolean);
  }
  const single = normalizeMemberFieldValue(raw);
  return single?.id ? [single.id] : [];
}

function matchMemberOperator(raw: unknown, operator: string, condition: FilterCondition): boolean {
  const selected = condition.memberRefs ?? [];
  const actualIds = collectMemberIds(raw);

  if (operator === 'empty') return actualIds.length === 0;
  if (operator === 'not_empty') return actualIds.length > 0;
  if (!selected.length) return false;

  const selectedIds = new Set(selected.map((item) => item.id));
  const hasOverlap = actualIds.some((id) => selectedIds.has(id));
  if (operator === 'eq' || operator === 'in') return hasOverlap;
  if (operator === 'ne' || operator === 'not_in') return !hasOverlap;
  return false;
}

function collectDepartmentIds(raw: unknown): string[] {
  if (Array.isArray(raw)) {
    return normalizeDepartmentMultiValue(raw)
      .map((item) => item.id)
      .filter(Boolean);
  }
  const single = normalizeDepartmentFieldValue(raw);
  return single?.id ? [single.id] : [];
}

function matchDepartmentOperator(
  raw: unknown,
  operator: string,
  condition: FilterCondition,
): boolean {
  const selected = condition.departmentRefs ?? [];
  const actualIds = collectDepartmentIds(raw);

  if (operator === 'empty') return actualIds.length === 0;
  if (operator === 'not_empty') return actualIds.length > 0;
  if (!selected.length) return false;

  const selectedIds = new Set(selected.map((item) => item.id));
  const hasOverlap = actualIds.some((id) => selectedIds.has(id));
  if (operator === 'eq' || operator === 'in') return hasOverlap;
  if (operator === 'ne' || operator === 'not_in') return !hasOverlap;
  return false;
}

function buildChoiceComparableTokenSet(
  raw: unknown,
  options: Array<{ label: string; value: string }>,
): Set<string> {
  const tokens = new Set<string>();
  const push = (part: unknown) => {
    const text = normalizeText(part).toLowerCase();
    if (!text) return;
    tokens.add(text);
    const matched = options.find(
      (option) => option.value.toLowerCase() === text || option.label.toLowerCase() === text,
    );
    if (matched) {
      tokens.add(matched.value.toLowerCase());
      tokens.add(matched.label.toLowerCase());
    }
  };

  if (Array.isArray(raw)) {
    raw.forEach(push);
  } else {
    push(raw);
  }
  return tokens;
}

function choiceTokensIntersect(actualTokens: Set<string>, expectedTokens: Set<string>): boolean {
  for (const token of expectedTokens) {
    if (actualTokens.has(token)) return true;
  }
  return false;
}

function matchChoiceOperator(raw: unknown, operator: string, condition: FilterCondition): boolean {
  const options = getFilterChoiceOptions(condition.specialSettings);
  const actualTokens = buildChoiceComparableTokenSet(raw, options);
  const expectedTokens = buildChoiceComparableTokenSet(condition.value, options);
  const isMulti = isFilterChoiceMulti(condition.fieldType);

  if (operator === 'empty') {
    return actualTokens.size === 0;
  }
  if (operator === 'not_empty') {
    return actualTokens.size > 0;
  }
  if (!expectedTokens.size) return false;

  const intersects = choiceTokensIntersect(actualTokens, expectedTokens);
  if (operator === 'eq') {
    if (isMulti) return intersects;
    return actualTokens.size > 0 && intersects;
  }
  if (operator === 'ne') {
    if (isMulti) return !intersects;
    return actualTokens.size === 0 || !intersects;
  }
  if (operator === 'contains') return intersects;
  if (operator === 'not_contains') return !intersects;
  return false;
}

function matchTextOperator(raw: unknown, operator: string, condition: FilterCondition): boolean {
  const actual = normalizeText(raw).toLowerCase();
  const expected = normalizeText(condition.value).toLowerCase();

  if (operator === 'empty') return !actual;
  if (operator === 'not_empty') return Boolean(actual);
  if (operator === 'eq') return actual === expected;
  if (operator === 'ne') return actual !== expected;
  if (operator === 'contains') return actual.includes(expected);
  if (operator === 'not_contains') return !actual.includes(expected);
  return false;
}

function matchNumberOperator(raw: unknown, operator: string, condition: FilterCondition): boolean {
  const actual = Number(raw);
  const expected = Number(condition.value);
  if (operator === 'empty') return raw === null || raw === undefined || normalizeText(raw) === '';
  if (operator === 'not_empty')
    return !(raw === null || raw === undefined || normalizeText(raw) === '');
  if (!Number.isFinite(actual) || !Number.isFinite(expected)) return false;
  if (operator === 'eq') return actual === expected;
  if (operator === 'ne') return actual !== expected;
  if (operator === 'gt') return actual > expected;
  if (operator === 'gte') return actual >= expected;
  if (operator === 'lt') return actual < expected;
  if (operator === 'lte') return actual <= expected;
  return false;
}

function matchDateOperator(raw: unknown, operator: string, condition: FilterCondition): boolean {
  return matchFilterDateOperator({
    raw,
    operator,
    value: condition.value,
    valueEnd: condition.valueEnd,
  });
}

function matchFilterConditionWithRaw(raw: unknown, condition: FilterCondition): boolean {
  if (isFilterMemberType(condition.fieldType) || condition.fieldKey === '__fixed:created_by') {
    return matchMemberOperator(raw, condition.operator, condition);
  }
  if (isFilterDepartmentType(condition.fieldType)) {
    return matchDepartmentOperator(raw, condition.operator, condition);
  }
  if (isFilterDateType(condition.fieldType)) {
    return matchDateOperator(raw, condition.operator, condition);
  }
  if (condition.fieldType === 'number' || condition.fieldType === 'input_number') {
    return matchNumberOperator(raw, condition.operator, condition);
  }
  if (isFilterChoiceType(condition.fieldType)) {
    return matchChoiceOperator(raw, condition.operator, condition);
  }
  if (isFilterFileType(condition.fieldType)) {
    return matchFileOperator(raw, condition.operator);
  }
  return matchTextOperator(raw, condition.operator, condition);
}

export function matchFilterCondition(
  instance: FormInstanceForFilter,
  condition: FilterCondition,
  fieldCodeMap?: FormFieldCodeMap,
): boolean {
  const raw = resolveInstanceFieldRaw(instance, condition, fieldCodeMap);
  return matchFilterConditionWithRaw(raw, condition);
}

export function matchAllFilterConditions(
  instance: FormInstanceForFilter,
  conditions: FilterCondition[],
  fieldCodeMap?: FormFieldCodeMap,
): boolean {
  if (!conditions.length) return true;
  return conditions.every((condition) => matchFilterCondition(instance, condition, fieldCodeMap));
}

export function extractMemberRefsFromInstanceField(
  instance: FormInstanceForFilter,
  fieldKey: string,
  fieldCodeMap?: FormFieldCodeMap,
): MemberFieldRef[] {
  if (fieldKey === '__fixed:created_by') {
    const id = instance.created_by;
    if (!id) return [];
    return [{ id: String(id), name: String(id) }];
  }
  const raw = resolveRootValue(instance.root_values, fieldKey, fieldCodeMap);
  if (Array.isArray(raw)) return normalizeMemberMultiValue(raw);
  const single = normalizeMemberFieldValue(raw);
  return single ? [single] : [];
}
