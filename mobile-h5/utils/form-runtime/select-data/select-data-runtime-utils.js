/** Select data runtime utils (ported from vueweb select-data-runtime-utils.ts) */

import {
  buildPreviewGroupsFromDisplayPaths,
  indexDisplayFieldItems,
  formatSelectDataCellValue,
  extractFieldValueFromDetail,
  itemToDetailShape
} from './select-data-core.js'

export {
  buildPreviewGroupsFromDisplayPaths,
  indexDisplayFieldItems,
  formatSelectDataCellValue,
  extractFieldValueFromDetail,
  itemToDetailShape
}

function createSelectDataFillRuleId() {
  return `fill_${Date.now()}_${Math.random().toString(36).slice(2, 8)}`;
}

function normalizeSelectDataFillRule(raw) {
  if (!raw || typeof raw !== 'object') return null;
  const item = raw;
  const legacySource = String(item.sourceField ?? '');
  const legacyTarget = String(item.targetField ?? '');
  const sourceFieldId = String(item.sourceFieldId ?? item.source_field_id ?? '');
  const sourceDisplayPath = String(
    item.sourceDisplayPath ?? item.source_display_path ?? legacySource,
  );
  const sourceType = String(item.sourceType ?? item.source_type ?? 'input_text');
  const targetFieldId = String(item.targetFieldId ?? item.target_field_id ?? '');
  const targetFieldLabel = String(item.targetFieldLabel ?? item.target_field_label ?? legacyTarget);
  if (!sourceDisplayPath && !sourceFieldId) return null;
  return {
    id: String(item.id ?? createSelectDataFillRuleId()),
    sourceFieldId,
    sourceDisplayPath,
    sourceType,
    targetFieldId,
    targetFieldLabel,
  };
}

function parseSelectDataFillRules(raw) {
  if (!Array.isArray(raw)) return [];
  return raw
    .map((item) => normalizeSelectDataFillRule(item))
    .filter((item) => item !== null);
}

function isPlainObject(value) {
  return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function isSubformFillRows(value) {
  return Array.isArray(value) && value.length > 0 && value.every((row) => isPlainObject(row));
}

function mergeStringishFillValues(existing, incoming) {
  const left = String(existing ?? '').trim();
  const right = String(incoming ?? '').trim();
  if (!left) return incoming;
  if (!right) return existing;
  return `${left}、${right}`;
}

function mergeArrayFillValues(existing, incoming) {
  const left = Array.isArray(existing) ? existing : [];
  const right = Array.isArray(incoming) ? incoming : [];
  return [...left, ...right];
}

function mergeSelectDataFillUpdates(base, next) {
  const merged = { ...base };
  for (const [key, incoming] of Object.entries(next)) {
    const existing = merged[key];
    if (existing === undefined) {
      merged[key] = incoming;
    } else if (isSubformFillRows(incoming) || isSubformFillRows(existing)) {
      merged[key] = mergeArrayFillValues(existing, incoming);
    } else if (Array.isArray(incoming) || Array.isArray(existing)) {
      merged[key] = mergeArrayFillValues(existing, incoming);
    } else if (typeof existing === 'string' || typeof incoming === 'string') {
      merged[key] = mergeStringishFillValues(existing, incoming);
    } else {
      merged[key] = incoming;
    }
  }
  return merged;
}

export const SELECT_DATA_FILTER_OPERATOR_LABEL = {
  eq: "\u7B49\u4E8E",
  ne: "\u4E0D\u7B49\u4E8E",
  contains: "\u5305\u542B",
  not_contains: "\u4E0D\u5305\u542B",
  in: "\u7B49\u4E8E\u4EFB\u610F\u4E00\u4E2A",
  not_in: "\u4E0D\u7B49\u4E8E\u4EFB\u610F\u4E00\u4E2A",
  contains_any: "\u5305\u542B\u4EFB\u610F\u4E00\u4E2A",
  contains_all: "\u540C\u65F6\u5305\u542B",
  gt: "\u5927\u4E8E",
  gte: "\u5927\u4E8E\u7B49\u4E8E",
  lt: "\u5C0F\u4E8E",
  lte: "\u5C0F\u4E8E\u7B49\u4E8E",
  range: "\u9009\u62E9\u8303\u56F4",
  empty: "\u4E3A\u7A7A",
  not_empty: "\u4E0D\u4E3A\u7A7A"
};
const TEXTAREA_FILTER_OPERATORS = [
  "contains",
  "not_contains",
  "empty",
  "not_empty"
];
export const SELECT_DATA_TEXT_FILTER_OPERATORS = [
  "eq",
  "ne",
  "contains",
  "not_contains",
  "empty",
  "not_empty",
  "in",
  "not_in"
];
const NUMBER_FILTER_OPERATORS = [
  "eq",
  "ne",
  "gt",
  "gte",
  "lt",
  "lte",
  "empty",
  "not_empty",
  "range"
];
export const SELECT_DATA_DATE_TIME_FILTER_OPERATORS = [
  "range",
  "eq",
  "ne",
  "gte",
  "lte",
  "empty",
  "not_empty"
];
const SET_FILTER_OPERATORS = [
  "contains_any",
  "contains_all",
  "empty",
  "not_empty"
];
const IDENTITY_FILTER_OPERATORS = [
  "in",
  "eq",
  "ne",
  "empty",
  "not_empty"
];
export const SELECT_DATA_ALL_FILTER_OPERATORS = Object.keys(
  SELECT_DATA_FILTER_OPERATOR_LABEL
);
const ALL_FILTER_OPERATORS = new Set(SELECT_DATA_ALL_FILTER_OPERATORS);
const LIST_FILTER_OPERATORS = /* @__PURE__ */ new Set([
  "in",
  "not_in",
  "contains_any",
  "contains_all"
]);
function normalizeFilterFieldType(type) {
  return String(type ?? "").trim().toLowerCase();
}
export function isDateTimeFilterFieldType(type) {
  const normalized = normalizeFilterFieldType(type);
  return normalized === "date_time" || normalized === "date_range";
}
export function isNumberFilterFieldType(type) {
  return normalizeFilterFieldType(type) === "number";
}
export function selectDataFilterOperatorsForFieldType(type) {
  const normalized = normalizeFilterFieldType(type);
  if (normalized === "textarea") return TEXTAREA_FILTER_OPERATORS;
  if (normalized === "number") return NUMBER_FILTER_OPERATORS;
  if (isDateTimeFilterFieldType(normalized)) return SELECT_DATA_DATE_TIME_FILTER_OPERATORS;
  if (normalized === "checkbox" || normalized === "multi_select" || normalized === "member_multi" || normalized === "department_multi") {
    return SET_FILTER_OPERATORS;
  }
  if (normalized === "member_picker" || normalized === "department_picker") {
    return IDENTITY_FILTER_OPERATORS;
  }
  return SELECT_DATA_TEXT_FILTER_OPERATORS;
}
export function normalizeSelectDataFilterOperator(type, operator) {
  const options = selectDataFilterOperatorsForFieldType(type);
  return options.includes(operator) ? operator : options[0];
}
export function defaultSelectDataFilterOperator(type) {
  return selectDataFilterOperatorsForFieldType(type)[0];
}
export function selectDataFilterOperatorNeedsList(operator) {
  return LIST_FILTER_OPERATORS.has(operator);
}
export function selectDataFilterOperatorNeedsNumberRange(operator, type) {
  return operator === "range" && isNumberFilterFieldType(type);
}
const VALUE_LESS_OPERATORS = /* @__PURE__ */ new Set(["empty", "not_empty"]);
function readFilterString(item, ...keys) {
  for (const key of keys) {
    const value = item[key];
    if (value !== void 0 && value !== null && value !== "") {
      return String(value);
    }
  }
  return "";
}
export function parseSelectDataFilterConditions(raw) {
  if (!Array.isArray(raw)) return [];
  const out = [];
  for (const row of raw) {
    if (!row || typeof row !== "object") {
    } else {
      const item = row;
      const sourceFieldId = readFilterString(item, "sourceFieldId", "source_field_id");
      const sourceDisplayPath = readFilterString(
        item,
        "sourceDisplayPath",
        "source_display_path",
        "sourceField"
      );
      if (sourceFieldId || sourceDisplayPath) {
        const operatorRaw = String(item.operator ?? "eq");
        const operator = ALL_FILTER_OPERATORS.has(operatorRaw) ? operatorRaw : "eq";
        out.push({
          id: String(item.id ?? `filter_${out.length}`),
          sourceFieldId,
          sourceDisplayPath,
          operator,
          valueType: String(item.valueType ?? item.value_type ?? "form_field") === "static" ? "static" : "form_field",
          targetFieldId: readFilterString(item, "targetFieldId", "target_field_id"),
          targetFieldLabel: readFilterString(item, "targetFieldLabel", "target_field_label"),
          staticValue: readFilterString(item, "staticValue", "static_value")
        });
      }
    }
  }
  return out;
}
export function buildPickerTableGroups(displayFieldItems, selectedPaths) {
  const pathSet = new Set(selectedPaths.filter((p) => String(p).trim()));
  const selectedItems = displayFieldItems.filter(
    (item) => item.selectable && pathSet.has(item.display_path)
  );
  if (!selectedItems.length) return [];
  const subformContainers = /* @__PURE__ */ new Map();
  for (const item of displayFieldItems) {
    if (item.is_subform_container) subformContainers.set(item.field_id, item);
  }
  const groups = [];
  for (const item of selectedItems) {
    if (item.subform_field_id) {
      const last = groups[groups.length - 1];
      const column = {
        key: item.display_path,
        label: item.label,
        fieldItem: item
      };
      if (last?.kind === "subform" && last.subformFieldId === item.subform_field_id) {
        last.columns.push(column);
      } else {
        const container = subformContainers.get(item.subform_field_id);
        groups.push({
          kind: "subform",
          label: container?.label ?? item.display_path.split(".")[0] ?? item.label,
          subformFieldId: item.subform_field_id,
          columns: [column]
        });
      }
    } else {
      groups.push({
        kind: "root",
        column: { key: item.display_path, label: item.label, fieldItem: item }
      });
    }
  }
  return groups;
}
function stubDisplayFieldItem(displayPath, label, subformFieldId = null) {
  return {
    field_id: displayPath,
    code: "",
    label,
    type: "text",
    parent_field_id: null,
    subform_field_id: subformFieldId,
    depth: subformFieldId ? 1 : 0,
    display_path: displayPath,
    selectable: true,
    is_subform_container: false,
    order: 0
  };
}
export function buildPickerTableGroupsFromDisplayPaths(paths) {
  const previewGroups = buildPreviewGroupsFromDisplayPaths(paths);
  const groups = [];
  for (const group of previewGroups) {
    if (group.kind === "root") {
      groups.push({
        kind: "root",
        column: {
          key: group.column.key,
          label: group.column.label,
          fieldItem: stubDisplayFieldItem(group.column.key, group.column.label)
        }
      });
    } else {
      const subformFieldId = `preview:${group.label}`;
      groups.push({
        kind: "subform",
        label: group.label,
        subformFieldId,
        columns: group.columns.map((col) => ({
          key: col.key,
          label: col.label,
          fieldItem: stubDisplayFieldItem(col.key, col.label, subformFieldId)
        }))
      });
    }
  }
  return groups;
}
export function flattenPickerTableColumns(groups) {
  const cols = [];
  for (const group of groups) {
    if (group.kind === "root") cols.push(group.column);
    else cols.push(...group.columns);
  }
  return cols;
}
function readSubformLineCell(line, col) {
  if (!line) return "";
  const code = String(col.fieldItem.code ?? "").trim();
  if (!code) return "";
  return formatSelectDataCellValue(line[code]);
}
function countPickerSubformLines(detail, groups) {
  let lineCount = 0;
  for (const group of groups) {
    if (group.kind === "subform") {
      const lines = detail.subform_values[group.subformFieldId] || [];
      lineCount = Math.max(lineCount, lines.length);
    }
  }
  return Math.max(lineCount, 1);
}
export function buildPickerDisplayLines(detail, groups, instanceIndex) {
  const subformGroups = groups.filter((group) => group.kind === "subform");
  const rootGroups = groups.filter((group) => group.kind === "root");
  const flatColumns = flattenPickerTableColumns(groups);
  const rootCells = {};
  for (const group of rootGroups) {
    if (group.kind === "root") {
      rootCells[group.column.key] = formatSelectDataCellValue(
        extractFieldValueFromDetail(detail, group.column.fieldItem)
      );
    }
  }
  if (!subformGroups.length) {
    const flatCells = buildPickerRowFromDetail(detail, flatColumns);
    const searchText = Object.values(flatCells).join(" ");
    return [
      {
        mongoInstanceId: detail.mongo_instance_id,
        detail,
        instanceIndex,
        lineIndex: 0,
        lineCount: 1,
        isFirstLine: true,
        rootCells,
        subformCells: flatCells,
        flatCells,
        searchText
      }
    ];
  }
  const lineCount = countPickerSubformLines(detail, groups);
  const lines = [];
  for (let lineIndex = 0; lineIndex < lineCount; lineIndex += 1) {
    const subformCells = {};
    for (const group of subformGroups) {
      const subLines = detail.subform_values[group.subformFieldId] || [];
      const line = subLines[lineIndex];
      for (const col of group.columns) {
        subformCells[col.key] = readSubformLineCell(line, col);
      }
    }
    const flatCells = { ...rootCells, ...subformCells };
    const searchText = [...Object.values(rootCells), ...Object.values(subformCells)].join(" ");
    lines.push({
      mongoInstanceId: detail.mongo_instance_id,
      detail,
      instanceIndex,
      lineIndex,
      lineCount,
      isFirstLine: lineIndex === 0,
      rootCells,
      subformCells,
      flatCells,
      searchText
    });
  }
  return lines;
}
export function expandPickerRecordsToDisplayLines(records, groups) {
  const lines = [];
  records.forEach((record, instanceIndex) => {
    lines.push(...buildPickerDisplayLines(record.detail, groups, instanceIndex));
  });
  return lines;
}
export function filterPickerDisplayLinesByKeyword(lines, keyword) {
  const kw = keyword.trim();
  if (!kw) return lines;
  const matchedInstanceIds = /* @__PURE__ */ new Set();
  for (const line of lines) {
    if (line.searchText.includes(kw)) {
      matchedInstanceIds.add(line.mongoInstanceId);
    }
  }
  return lines.filter((line) => matchedInstanceIds.has(line.mongoInstanceId));
}
export function buildPickerRowFromDetail(detail, columns) {
  const row = {};
  for (const col of columns) {
    row[col.key] = formatSelectDataCellValue(extractFieldValueFromDetail(detail, col.fieldItem));
  }
  return row;
}
function normalizeCompareValue(value) {
  if (Array.isArray(value))
    return value.map((v) => String(v ?? "")).filter(Boolean).join(", ");
  return String(value ?? "").trim();
}
function parseComparableDate(value, endOfDay = false) {
  const trimmed = value.trim();
  if (!trimmed) return null;
  const ms = Date.parse(trimmed);
  if (Number.isNaN(ms)) return null;
  if (endOfDay && !/(T|\s)\d{1,2}:\d/.test(trimmed)) {
    const date = new Date(ms);
    date.setHours(23, 59, 59, 999);
    return date.getTime();
  }
  return ms;
}
export function parseSelectDataStaticDateRange(staticValue) {
  const trimmed = staticValue.trim();
  if (!trimmed) return null;
  try {
    const parsed = JSON.parse(trimmed);
    if (Array.isArray(parsed) && parsed.length >= 2) {
      const start = parseComparableDate(String(parsed[0] ?? ""));
      const end = parseComparableDate(String(parsed[1] ?? ""), true);
      if (start !== null && end !== null) return { start, end };
    }
  } catch {
  }
  const parts = trimmed.split(",").map((part) => part.trim()).filter(Boolean);
  if (parts.length >= 2) {
    const start = parseComparableDate(parts[0]);
    const end = parseComparableDate(parts[1], true);
    if (start !== null && end !== null) return { start, end };
  }
  return null;
}
function parseFormFieldDateRange(raw) {
  if (!Array.isArray(raw) || raw.length < 2) return null;
  const start = parseComparableDate(String(raw[0] ?? ""));
  const end = parseComparableDate(String(raw[1] ?? ""), true);
  if (start === null || end === null) return null;
  return { start, end };
}
function matchDateTimeFilterOperator(sourceVal, operator, targetVal) {
  if (operator === "empty") return sourceVal === "";
  if (operator === "not_empty") return sourceVal !== "";
  const sourceMs = parseComparableDate(sourceVal);
  if (sourceMs === null) return false;
  if (operator === "range") {
    const range = parseSelectDataStaticDateRange(targetVal);
    if (!range) return false;
    return sourceMs >= range.start && sourceMs <= range.end;
  }
  const targetMs = parseComparableDate(targetVal);
  if (targetMs === null) return false;
  switch (operator) {
    case "eq":
      return sourceMs === targetMs;
    case "ne":
      return sourceMs !== targetMs;
    case "gte":
      return sourceMs >= targetMs;
    case "lte":
      return sourceMs <= targetMs;
    default:
      return true;
  }
}
function parseComparableNumber(value) {
  const trimmed = value.trim();
  if (!trimmed) return null;
  const num = Number(trimmed);
  return Number.isFinite(num) ? num : null;
}
export function parseSelectDataFilterNumberRangeSlots(staticValue) {
  const trimmed = String(staticValue ?? "").trim();
  if (!trimmed) return ["", ""];
  try {
    const parsed = JSON.parse(trimmed);
    if (Array.isArray(parsed)) {
      return [String(parsed[0] ?? "").trim(), String(parsed[1] ?? "").trim()];
    }
  } catch {
  }
  const parts = trimmed.split(/[,，]/);
  return [String(parts[0] ?? "").trim(), String(parts[1] ?? "").trim()];
}
export function serializeSelectDataFilterNumberRangeSlots(slots) {
  const min = String(slots[0] ?? "").trim();
  const max = String(slots[1] ?? "").trim();
  return min || max ? JSON.stringify([min, max]) : "";
}
export function parseSelectDataStaticNumberRange(staticValue) {
  const parts = parseSelectDataFilterValueList(staticValue);
  if (parts.length < 2) return null;
  const min = parseComparableNumber(parts[0]);
  const max = parseComparableNumber(parts[1]);
  if (min === null || max === null) return null;
  return min <= max ? { min, max } : { min: max, max: min };
}
const NUMERIC_COMPARE_OPERATORS = /* @__PURE__ */ new Set([
  "eq",
  "ne",
  "gt",
  "gte",
  "lt",
  "lte",
  "range"
]);
function matchNumberFilterOperator(sourceVal, operator, targetVal) {
  const source = parseComparableNumber(sourceVal);
  if (source === null) return false;
  if (operator === "range") {
    const range = parseSelectDataStaticNumberRange(targetVal);
    if (!range) return false;
    return source >= range.min && source <= range.max;
  }
  const target = parseComparableNumber(targetVal);
  if (target === null) return false;
  switch (operator) {
    case "eq":
      return source === target;
    case "ne":
      return source !== target;
    case "gt":
      return source > target;
    case "gte":
      return source >= target;
    case "lt":
      return source < target;
    case "lte":
      return source <= target;
    default:
      return true;
  }
}
export function parseSelectDataFilterValueList(raw) {
  const trimmed = String(raw ?? "").trim();
  if (!trimmed) return [];
  try {
    const parsed = JSON.parse(trimmed);
    if (Array.isArray(parsed)) {
      return parsed.map((item) => String(item ?? "").trim()).filter(Boolean);
    }
  } catch {
  }
  return splitCompareTokens(trimmed);
}
export function serializeSelectDataFilterValueList(list) {
  const cleaned = list.map((item) => String(item ?? "").trim()).filter(Boolean);
  return cleaned.length ? JSON.stringify(cleaned) : "";
}
function splitCompareTokens(value) {
  return value.split(/[,，]/).map((part) => part.trim()).filter(Boolean);
}
function toCompareTokens(value) {
  if (Array.isArray(value)) {
    return value.map((item) => String(item ?? "").trim()).filter(Boolean);
  }
  return splitCompareTokens(String(value ?? ""));
}
function matchListFilterOperator(input) {
  const { operator, sourceVal, sourceTokens, targetTokens } = input;
  if (!targetTokens.length) return false;
  switch (operator) {
    case "in":
      return targetTokens.includes(sourceVal.trim());
    case "not_in":
      return !targetTokens.includes(sourceVal.trim());
    case "contains_any":
      return sourceTokens.some((token) => targetTokens.includes(token));
    case "contains_all":
      return targetTokens.every((token) => sourceTokens.includes(token));
    default:
      return true;
  }
}
function matchFilterOperator(input) {
  const { sourceVal, operator, targetVal, sourceType, sourceRaw, targetRaw } = input;
  if (operator === "empty") return sourceVal === "";
  if (operator === "not_empty") return sourceVal !== "";
  if (LIST_FILTER_OPERATORS.has(operator)) {
    return matchListFilterOperator({
      operator,
      sourceVal,
      sourceTokens: toCompareTokens(sourceRaw === void 0 ? sourceVal : sourceRaw),
      targetTokens: targetRaw === void 0 ? parseSelectDataFilterValueList(targetVal) : toCompareTokens(targetRaw)
    });
  }
  if (isDateTimeFilterFieldType(sourceType)) {
    return matchDateTimeFilterOperator(sourceVal, operator, targetVal);
  }
  if (isNumberFilterFieldType(sourceType) && NUMERIC_COMPARE_OPERATORS.has(operator)) {
    return matchNumberFilterOperator(sourceVal, operator, targetVal);
  }
  switch (operator) {
    case "eq":
      return sourceVal === targetVal;
    case "ne":
      return sourceVal !== targetVal;
    case "contains":
      return sourceVal.includes(targetVal);
    case "not_contains":
      return !sourceVal.includes(targetVal);
    default:
      return true;
  }
}
function matchDateTimeRangeWithRawTarget(sourceVal, rawTarget) {
  const sourceMs = parseComparableDate(sourceVal);
  if (sourceMs === null) return false;
  const range = parseFormFieldDateRange(rawTarget);
  if (!range) return false;
  return sourceMs >= range.start && sourceMs <= range.end;
}
function isRuntimeDialogFieldRecord(field) {
  return typeof field.containerType === "string";
}
function resolveDialogFieldModelId(field) {
  if (isRuntimeDialogFieldRecord(field)) {
    return String(field.id ?? "").trim();
  }
  return String(field.key ?? field.id ?? field.schemaFieldId ?? "").trim();
}
function evaluateSelectDataFilterCondition(filter, ctx, sourceItem) {
  const sourceRaw = extractFieldValueFromDetail(ctx.detail, sourceItem);
  const sourceVal = normalizeCompareValue(sourceRaw);
  if (VALUE_LESS_OPERATORS.has(filter.operator)) {
    return matchFilterOperator({
      sourceVal,
      operator: filter.operator,
      targetVal: "",
      sourceType: sourceItem.type
    });
  }
  if (filter.operator === "range" && isDateTimeFilterFieldType(sourceItem.type) && filter.valueType === "form_field" && filter.targetFieldId) {
    const targetField = ctx.dialogFieldBySchemaId.get(filter.targetFieldId);
    if (!targetField) return false;
    const modelId = resolveDialogFieldModelId(targetField);
    if (!modelId) return false;
    return matchDateTimeRangeWithRawTarget(sourceVal, ctx.currentFormModel[modelId]);
  }
  let targetVal = "";
  let targetRaw;
  if (filter.valueType === "static") {
    targetVal = filter.staticValue.trim();
    if (filter.operator === "range" && isDateTimeFilterFieldType(sourceItem.type) && !parseSelectDataStaticDateRange(targetVal)) {
      return false;
    }
  } else if (filter.targetFieldId) {
    const targetField = ctx.dialogFieldBySchemaId.get(filter.targetFieldId);
    if (!targetField) return false;
    const modelId = resolveDialogFieldModelId(targetField);
    targetRaw = modelId ? ctx.currentFormModel[modelId] : void 0;
    targetVal = normalizeCompareValue(targetRaw);
    if (!targetVal) return false;
  }
  return matchFilterOperator({
    sourceVal,
    operator: filter.operator,
    targetVal,
    sourceType: sourceItem.type,
    sourceRaw,
    targetRaw
  });
}
export function instanceMatchesSelectDataFilters(ctx) {
  if (!ctx.filters.length) return true;
  const results = ctx.filters.map((filter) => {
    const sourceItem = (filter.sourceFieldId ? ctx.fieldById.get(filter.sourceFieldId) : void 0) || (filter.sourceDisplayPath ? ctx.fieldByPath.get(filter.sourceDisplayPath) : void 0);
    if (!sourceItem) return true;
    return evaluateSelectDataFilterCondition(filter, ctx, sourceItem);
  });
  return ctx.matchMode === "all" ? results.every(Boolean) : results.some(Boolean);
}
export function buildFormDisplaySnapshot(detail, formDisplayPaths, fieldByPath) {
  const snapshot = {};
  const groups = buildPreviewGroupsFromDisplayPaths(formDisplayPaths);
  for (const group of groups) {
    if (group.kind === "root") {
      const item = fieldByPath.get(group.column.key);
      snapshot[group.column.key] = item ? formatSelectDataCellValue(extractFieldValueFromDetail(detail, item)) : "";
    } else {
      const firstColItem = fieldByPath.get(group.columns[0]?.key ?? "");
      const subformFieldId = firstColItem?.subform_field_id ?? "";
      const lines = subformFieldId ? detail.subform_values[subformFieldId] || [] : [];
      snapshot[group.label] = lines.map(
        (line) => Object.fromEntries(
          group.columns.map((col) => {
            const item = fieldByPath.get(col.key);
            const code = String(item?.code ?? col.label).trim();
            return [col.label, formatSelectDataCellValue(line[code])];
          })
        )
      );
    }
  }
  return snapshot;
}
function coerceFillValue(raw, targetType) {
  if (targetType === "checkbox" || targetType === "multi_select") {
    if (Array.isArray(raw)) return raw.map(String);
    const text = String(raw ?? "").trim();
    if (!text) return [];
    return text.split(/[,，]/).map((s) => s.trim()).filter(Boolean);
  }
  if (targetType === "number") {
    if (raw === "" || raw === null || raw === void 0) return "";
    const n = Number(raw);
    return Number.isFinite(n) ? n : "";
  }
  if (targetType === "date_range") {
    return Array.isArray(raw) ? raw : [];
  }
  return raw ?? "";
}
function walkDialogFieldsForFill(fields, visit) {
  for (const field of fields) {
    if (field.type === "tabs" && !field.tabsNestedPlaceholder) {
      const panes = field.tabsPaneFieldsByTabId;
      const tabs = field.tabsTabList;
      for (const tab of tabs || []) {
        walkDialogFieldsForFill(panes?.[tab.id] || [], visit);
      }
    } else if (field.type === "subform") {
      const cols = field.subformColumnFields;
      for (const col of cols || []) {
        visit(col, field);
      }
    } else {
      visit(field, void 0);
    }
  }
}
function resolveRuntimeSubformFillTargetMeta(targetFieldId, dialogFields) {
  const id = String(targetFieldId || "").trim();
  if (!id) return null;
  const field = dialogFields.find(
    (item) => isRuntimeDialogFieldRecord(item) && String(item.id ?? "").trim() === id
  );
  if (!field || field.containerType !== "subform") return null;
  const subformKey = String(field.parentId ?? "").trim();
  const columnKey = String(field.id ?? "").trim();
  if (!subformKey || !columnKey) return null;
  return {
    subformKey,
    columnKey,
    columnType: String(field.type ?? "")
  };
}
function resolveRuntimeRootFillTargetId(targetFieldId, dialogFields) {
  const id = String(targetFieldId || "").trim();
  if (!id) return "";
  const field = dialogFields.find(
    (item) => isRuntimeDialogFieldRecord(item) && String(item.id ?? "").trim() === id
  );
  if (!field || field.containerType === "subform") return "";
  return String(field.id ?? "").trim();
}
function resolveSubformFillTargetMeta(targetFieldId, dialogFields) {
  const runtimeTarget = resolveRuntimeSubformFillTargetMeta(targetFieldId, dialogFields);
  if (runtimeTarget) return runtimeTarget;
  let found = null;
  walkDialogFieldsForFill(dialogFields, (field, parentSubform) => {
    if (found || !parentSubform) return;
    const schemaId = String(field.schemaFieldId || "").trim();
    const key = String(field.key || "").trim();
    if (schemaId !== targetFieldId && key !== targetFieldId) return;
    const subformKey = String(parentSubform.key || "").trim();
    const columnKey = key || schemaId;
    if (!subformKey || !columnKey) return;
    found = {
      subformKey,
      columnKey,
      columnType: String(field.type || "")
    };
  });
  return found;
}
function resolveRootFillTargetKey(targetFieldId, dialogFields) {
  const runtimeTargetId = resolveRuntimeRootFillTargetId(targetFieldId, dialogFields);
  if (runtimeTargetId) return runtimeTargetId;
  let targetKey = "";
  walkDialogFieldsForFill(dialogFields, (field, parentSubform) => {
    if (targetKey || parentSubform) return;
    const schemaId = String(field.schemaFieldId || "").trim();
    const key = String(field.key || "").trim();
    if (schemaId === targetFieldId || key === targetFieldId) {
      targetKey = key || schemaId;
    }
  });
  return targetKey;
}
function resolveRowScopedFillApplication(rule, ctx, sourceItem) {
  const ownerSubformKey = String(ctx.ownerSubformKey ?? "").trim();
  if (!ownerSubformKey || sourceItem.subform_field_id) return {};
  const target = resolveSubformFillTargetMeta(rule.targetFieldId, ctx.dialogFields);
  if (!target || target.subformKey !== ownerSubformKey) return {};
  const raw = extractFieldValueFromDetail(ctx.detail, sourceItem);
  return {
    currentUpdate: {
      key: target.columnKey,
      value: coerceFillValue(raw, target.columnType || rule.sourceType || sourceItem.type || "")
    }
  };
}
function resolveFillRuleApplication(rule, ctx) {
  if (!rule.targetFieldId) return {};
  const sourceItem = (rule.sourceFieldId ? ctx.fieldById.get(rule.sourceFieldId) : void 0) || (rule.sourceDisplayPath ? ctx.fieldByPath.get(rule.sourceDisplayPath) : void 0);
  if (!sourceItem) return {};
  if (String(ctx.ownerSubformKey ?? "").trim()) {
    return resolveRowScopedFillApplication(rule, ctx, sourceItem);
  }
  if (sourceItem.subform_field_id) {
    const target = resolveSubformFillTargetMeta(rule.targetFieldId, ctx.dialogFields);
    return target ? { subformPending: { sourceItem, target } } : {};
  }
  const targetKey = resolveRootFillTargetKey(rule.targetFieldId, ctx.dialogFields);
  if (!targetKey) return {};
  const raw = extractFieldValueFromDetail(ctx.detail, sourceItem);
  return {
    currentUpdate: {
      key: targetKey,
      value: coerceFillValue(raw, rule.sourceType || sourceItem.type || "")
    }
  };
}
export function applySelectDataFillRules(ctx) {
  const rules = parseSelectDataFillRules(ctx.mappingRulesRaw);
  const updates = {};
  const pendingSubformRules = [];
  for (const rule of rules) {
    const applied = resolveFillRuleApplication(rule, ctx);
    if (applied.currentUpdate) {
      updates[applied.currentUpdate.key] = applied.currentUpdate.value;
    }
    if (applied.subformPending) {
      pendingSubformRules.push(applied.subformPending);
    }
  }
  const grouped = /* @__PURE__ */ new Map();
  for (const item of pendingSubformRules) {
    const list = grouped.get(item.target.subformKey) || [];
    list.push(item);
    grouped.set(item.target.subformKey, list);
  }
  for (const [subformKey, group] of grouped) {
    const sourceSubformId = group[0]?.sourceItem.subform_field_id;
    if (sourceSubformId) {
      const sourceLines = ctx.detail.subform_values[sourceSubformId] || [];
      const rows = sourceLines.map((line) => {
        const row = {};
        for (const item of group) {
          const sourceCode = String(item.sourceItem.code ?? "").trim();
          if (sourceCode) {
            row[item.target.columnKey] = coerceFillValue(
              line[sourceCode],
              item.target.columnType || item.sourceItem.type || ""
            );
          }
        }
        return row;
      });
      updates[subformKey] = rows;
    }
  }
  return updates;
}
export function applySelectDataFillRulesFromDetails(ctx) {
  const { details, ...rest } = ctx;
  if (!details.length) return {};
  if (details.length === 1) {
    return applySelectDataFillRules({ ...rest, detail: details[0] });
  }
  let merged = {};
  for (const detail of details) {
    const part = applySelectDataFillRules({ ...rest, detail });
    merged = mergeSelectDataFillUpdates(merged, part);
  }
  return merged;
}
export function buildSelectDataStoredValue(detail, formDisplayPaths, fieldByPath) {
  return {
    mongoInstanceId: detail.mongo_instance_id,
    indexId: detail.index_id,
    definitionId: detail.definition_id,
    displaySnapshot: buildFormDisplaySnapshot(detail, formDisplayPaths, fieldByPath)
  };
}
export function readSelectDataSpecialSettings(specialSettings) {
  const ss = specialSettings || {};
  const toInt = (v) => {
    const n = Number(v);
    return Number.isFinite(n) && n > 0 ? n : null;
  };
  const selectedDisplayFields = Array.isArray(ss.selectedDisplayFields) ? ss.selectedDisplayFields.filter((v) => String(v).trim()) : [];
  const formDisplayFields = Array.isArray(ss.formDisplayFields) ? ss.formDisplayFields.filter((v) => String(v).trim()) : formDisplayFieldsFromLegacy(ss);
  return {
    sourceSystemId: toInt(ss.sourceSystemId ?? ss.source_system_id),
    sourceColumnId: toInt(ss.sourceColumnId ?? ss.source_column_id),
    sourceDefinitionId: toInt(ss.sourceDefinitionId ?? ss.source_definition_id),
    selectedDisplayFields,
    formDisplayFields,
    filterMatchMode: String(ss.filterMatchMode ?? "all") === "any" ? "any" : "all",
    filters: parseSelectDataFilterConditions(ss.filters),
    mappingRules: parseSelectDataFillRules(ss.mappingRules),
    allowMultiple: ss.allowMultiple === true,
    processConfigured: ss.processConfigured === true,
    sortField: String(ss.sortField ?? "").trim(),
    sortOrder: normalizeSelectDataSortOrder(ss.sortOrder)
  };
}
export function normalizeSelectDataSortOrder(raw) {
  return String(raw ?? "").trim() === "desc" ? "desc" : "asc";
}
function formDisplayFieldsFromLegacy(ss) {
  const text = String(ss.displayFieldsText ?? "").trim();
  if (!text) return [];
  return text.split("\n").map((line) => line.trim()).filter(Boolean);
}
export function filterPickerRowsByKeyword(rows, keyword) {
  const kw = keyword.trim();
  if (!kw) return rows;
  return rows.filter((row) => Object.values(row.cells).some((value) => String(value).includes(kw)));
}
export function pickerTableHasSubformRows(groups) {
  return groups.some((group) => group.kind === "subform");
}
/** 过滤/回填：targetFieldId 可能为 schemaFieldId / id / code / key */
export function buildDialogFieldBySchemaId(fields) {
  const map = new Map();
  for (const field of fields || []) {
    for (const alias of [field.schemaFieldId, field.id, field.code, field.key]) {
      const id = String(alias ?? "").trim();
      if (id) map.set(id, field);
    }
  }
  return map;
}
