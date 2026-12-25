/**
 * 自动生成，不要手改。来源：电脑端 vueweb 源码；生成方法见 cli/gen-pc-engine.mjs。
 */
/* eslint-disable */
const jdyHasOwn = (target, key) => Object.prototype.hasOwnProperty.call(target, key)
// src/views/form-designer/utils/select-data-runtime-utils.ts
var SELECT_DATA_FILTER_OPERATOR_LABEL = {
  eq: "等于",
  ne: "不等于",
  contains: "包含",
  not_contains: "不包含",
  in: "等于任意一个",
  not_in: "不等于任意一个",
  contains_any: "包含任意一个",
  contains_all: "同时包含",
  gt: "大于",
  gte: "大于等于",
  lt: "小于",
  lte: "小于等于",
  range: "选择范围",
  empty: "为空",
  not_empty: "不为空"
};
var SELECT_DATA_ALL_FILTER_OPERATORS = Object.keys(
  SELECT_DATA_FILTER_OPERATOR_LABEL
);
var ALL_FILTER_OPERATORS = new Set(SELECT_DATA_ALL_FILTER_OPERATORS);
var LIST_FILTER_OPERATORS = /* @__PURE__ */ new Set([
  "in",
  "not_in",
  "contains_any",
  "contains_all"
]);
function normalizeFilterFieldType(type) {
  return String(type != null ? type : "").trim().toLowerCase();
}
function isDateTimeFilterFieldType(type) {
  const normalized = normalizeFilterFieldType(type);
  return normalized === "date_time" || normalized === "date_range";
}
function isNumberFilterFieldType(type) {
  return normalizeFilterFieldType(type) === "number";
}
var VALUE_LESS_OPERATORS = /* @__PURE__ */ new Set(["empty", "not_empty"]);
function readObjectCellText(raw) {
  var _a;
  if (raw === null || raw === void 0) return "";
  if (typeof raw !== "object") return String(raw);
  const item = raw;
  for (const key of ["name", "label", "title", "text"]) {
    const text = String((_a = item[key]) != null ? _a : "").trim();
    if (text) return text;
  }
  return "";
}
function isIdentityFilterFieldType(type) {
  const normalized = normalizeFilterFieldType(type);
  return normalized === "member_picker" || normalized === "member_multi" || normalized === "department_picker" || normalized === "department_multi";
}
function identityText(value) {
  if (typeof value === "number" && Number.isFinite(value)) return String(value);
  if (typeof value === "string") return value.trim();
  return "";
}
function identityCriteriaTokens(value) {
  if (Array.isArray(value)) return value.flatMap((item) => identityCriteriaTokens(item));
  if (value !== null && typeof value === "object") {
    const item = value;
    const id = identityText(item.id);
    if (id) return [id];
    const name = identityText(item.name);
    return name ? [name] : [];
  }
  return splitCompareTokens(identityText(value));
}
function compareScalarText(value) {
  if (value !== null && typeof value === "object") return readObjectCellText(value);
  return String(value != null ? value : "").trim();
}
function normalizeCompareValue(value) {
  if (Array.isArray(value)) {
    return value.map(
      (item) => item !== null && typeof item === "object" ? readObjectCellText(item) : String(item != null ? item : "")
    ).filter(Boolean).join(", ");
  }
  return compareScalarText(value);
}
function parseSelectDataFilterNumberRangeSlots(staticValue) {
  var _a, _b, _c, _d;
  const trimmed = String(staticValue != null ? staticValue : "").trim();
  if (!trimmed) return ["", ""];
  try {
    const parsed = JSON.parse(trimmed);
    if (Array.isArray(parsed)) {
      return [String((_a = parsed[0]) != null ? _a : "").trim(), String((_b = parsed[1]) != null ? _b : "").trim()];
    }
  } catch (e) {
  }
  const parts = trimmed.split(/[,，]/);
  return [String((_c = parts[0]) != null ? _c : "").trim(), String((_d = parts[1]) != null ? _d : "").trim()];
}
function parseSelectDataFilterValueList(raw) {
  const trimmed = String(raw != null ? raw : "").trim();
  if (!trimmed) return [];
  try {
    const parsed = JSON.parse(trimmed);
    if (Array.isArray(parsed)) {
      return parsed.map((item) => String(item != null ? item : "").trim()).filter(Boolean);
    }
  } catch (e) {
  }
  return splitCompareTokens(trimmed);
}
function splitCompareTokens(value) {
  return value.split(/[,，]/).map((part) => part.trim()).filter(Boolean);
}
function toCompareTokens(value) {
  if (Array.isArray(value)) {
    return value.map((item) => compareScalarText(item)).filter(Boolean);
  }
  if (value !== null && typeof value === "object") {
    const text = compareScalarText(value);
    return text ? [text] : [];
  }
  return splitCompareTokens(String(value != null ? value : ""));
}
function isRuntimeDialogFieldRecord(field) {
  return typeof field.containerType === "string";
}
function resolveDialogFieldModelId(field) {
  var _a, _b, _c, _d;
  if (isRuntimeDialogFieldRecord(field)) {
    return String((_a = field.id) != null ? _a : "").trim();
  }
  return String((_d = (_c = (_b = field.key) != null ? _b : field.id) != null ? _c : field.schemaFieldId) != null ? _d : "").trim();
}
function serverFieldType(type) {
  if (isNumberFilterFieldType(type)) return "number";
  if (isDateTimeFilterFieldType(type)) return "date_time";
  if (isIdentityFilterFieldType(type)) {
    const normalized = normalizeFilterFieldType(type);
    return normalized === "member_picker" || normalized === "member_multi" ? "member" : "department";
  }
  return "text";
}
function containerCodeOf(item) {
  var _a;
  return String((_a = item.display_path) != null ? _a : "").split(".")[0].trim();
}
function serverFieldKey(item) {
  var _a, _b;
  const key = String((_a = item.code) != null ? _a : "").trim() || String((_b = item.field_id) != null ? _b : "").trim();
  if (!key) return "";
  if (!item.subform_field_id) return key;
  const containerCode = containerCodeOf(item);
  return containerCode ? `${containerCode}.${key}` : "";
}
function readFormFieldRaw(targetFieldId, dialogFieldBySchemaId, currentFormModel) {
  const targetField = dialogFieldBySchemaId.get(targetFieldId);
  if (!targetField) return { found: false, raw: void 0 };
  const modelId = resolveDialogFieldModelId(targetField);
  if (!modelId) return { found: false, raw: void 0 };
  return { found: true, raw: currentFormModel[modelId] };
}
function collectSelectDataFilterFormFieldValues(filters, dialogFieldBySchemaId, currentFormModel) {
  return filters.filter((filter) => filter.valueType === "form_field" && filter.targetFieldId).map(
    (filter) => readFormFieldRaw(filter.targetFieldId, dialogFieldBySchemaId, currentFormModel).raw
  );
}
function resolveStaticFilterValues(filter, sourceItem) {
  const staticValue = filter.staticValue.trim();
  if (filter.operator === "range") {
    const [start, end] = parseSelectDataFilterNumberRangeSlots(staticValue);
    if (!start && !end) return null;
    if (isDateTimeFilterFieldType(sourceItem.type) && (!start || !end)) return null;
    return [start, end];
  }
  if (LIST_FILTER_OPERATORS.has(filter.operator)) {
    const list = parseSelectDataFilterValueList(staticValue);
    return list.length ? list : null;
  }
  return [staticValue];
}
function resolveFormFieldFilterValues(filter, ctx, sourceType) {
  var _a, _b;
  if (!filter.targetFieldId) return null;
  const { found, raw } = readFormFieldRaw(
    filter.targetFieldId,
    ctx.dialogFieldBySchemaId,
    ctx.currentFormModel
  );
  if (!found) return null;
  if (isIdentityFilterFieldType(sourceType)) {
    const tokens = identityCriteriaTokens(raw);
    return tokens.length ? tokens : null;
  }
  if (filter.operator === "range") {
    const range = Array.isArray(raw) ? raw : parseSelectDataFilterNumberRangeSlots(String(raw != null ? raw : ""));
    const start = String((_a = range[0]) != null ? _a : "").trim();
    const end = String((_b = range[1]) != null ? _b : "").trim();
    return start && end ? [start, end] : null;
  }
  if (LIST_FILTER_OPERATORS.has(filter.operator)) {
    const tokens = toCompareTokens(raw);
    return tokens.length ? tokens : null;
  }
  const targetVal = normalizeCompareValue(raw);
  return targetVal ? [targetVal] : null;
}
function resolveServerFilterValues(filter, sourceItem, ctx) {
  if (VALUE_LESS_OPERATORS.has(filter.operator)) return [];
  return filter.valueType === "static" ? resolveStaticFilterValues(filter, sourceItem) : resolveFormFieldFilterValues(filter, ctx, sourceItem.type);
}
function pushDownFilter(filter, ctx) {
  var _a;
  const sourceItem = (_a = ctx.fieldById.get(filter.sourceFieldId)) != null ? _a : filter.sourceDisplayPath ? ctx.fieldByPath.get(filter.sourceDisplayPath) : void 0;
  if (!sourceItem) return { kind: "always" };
  const fieldId = serverFieldKey(sourceItem);
  if (!fieldId) return { kind: "always" };
  const value = resolveServerFilterValues(filter, sourceItem, ctx);
  if (value === null) return { kind: "never" };
  return {
    kind: "filter",
    filter: { fieldId, operator: filter.operator, value },
    sourceItem
  };
}
function mergeSubformSpec(specs, item) {
  var _a;
  const containerCode = containerCodeOf(item);
  const code = String((_a = item.code) != null ? _a : "").trim();
  if (!containerCode || !code || !item.subform_field_id) return;
  const existing = specs.find((spec) => spec.container_code === containerCode);
  if (!existing) {
    specs.push({
      container_code: containerCode,
      container_field_id: item.subform_field_id,
      value_keys: [code]
    });
    return;
  }
  if (!existing.value_keys.includes(code)) {
    existing.value_keys.push(code);
  }
}
function collectDisplayColumnMeta(groups) {
  const meta = {
    fieldIds: [],
    keywordFieldIds: [],
    fieldTypes: {},
    subformSpecs: []
  };
  for (const group of groups) {
    if (group.kind === "root") {
      const key = serverFieldKey(group.column.fieldItem);
      if (key) {
        meta.fieldIds.push(key);
        meta.keywordFieldIds.push(key);
        meta.fieldTypes[key] = serverFieldType(group.column.fieldItem.type);
      }
    } else {
      const firstColumn = group.columns[0];
      const containerCode = firstColumn ? containerCodeOf(firstColumn.fieldItem) : "";
      const namedColumns = group.columns.filter(
        (column) => {
          var _a;
          return String((_a = column.fieldItem.code) != null ? _a : "").trim() !== "";
        }
      );
      if (containerCode && namedColumns.length) {
        for (const column of namedColumns) {
          const code = String(column.fieldItem.code).trim();
          meta.fieldTypes[`${containerCode}.${code}`] = serverFieldType(column.fieldItem.type);
        }
        meta.subformSpecs.push({
          container_code: containerCode,
          container_field_id: group.subformFieldId,
          value_keys: namedColumns.map((column) => String(column.fieldItem.code).trim())
        });
      }
    }
  }
  return meta;
}
function collectPushedFilters(ctx, meta) {
  const pushed = [];
  let hasAlwaysTrue = false;
  let hasNever = false;
  for (const filter of ctx.filters) {
    const result = pushDownFilter(filter, ctx);
    if (result.kind === "always") {
      hasAlwaysTrue = true;
    } else if (result.kind === "never") {
      hasNever = true;
    } else {
      pushed.push(result.filter);
      meta.fieldTypes[result.filter.fieldId] = serverFieldType(result.sourceItem.type);
      if (result.sourceItem.subform_field_id) {
        mergeSubformSpec(meta.subformSpecs, result.sourceItem);
      }
    }
  }
  return { pushed, hasAlwaysTrue, hasNever };
}
function buildSelectDataServerQuery(ctx) {
  const meta = collectDisplayColumnMeta(ctx.groups);
  const { pushed, hasAlwaysTrue, hasNever } = collectPushedFilters(ctx, meta);
  if (ctx.filterMatchMode === "all") {
    if (hasNever) return { kind: "empty" };
  } else if (hasAlwaysTrue) {
    pushed.length = 0;
  } else if (!pushed.length && hasNever) {
    return { kind: "empty" };
  }
  const sortItem = ctx.sortField ? ctx.fieldByPath.get(ctx.sortField) : void 0;
  const sortField = sortItem && !sortItem.subform_field_id && !sortItem.is_subform_container ? serverFieldKey(sortItem) : "";
  if (sortField && sortItem) {
    meta.fieldTypes[sortField] = serverFieldType(sortItem.type);
  }
  return {
    kind: "query",
    query: {
      field_ids: Array.from(new Set(meta.fieldIds)),
      field_types: meta.fieldTypes,
      keyword_field_ids: Array.from(new Set(meta.keywordFieldIds)),
      subform_specs: meta.subformSpecs,
      sort_field: sortField,
      sort_order: ctx.sortOrder,
      filters: pushed,
      filter_match_mode: ctx.filterMatchMode
    }
  };
}
function buildLinkageServerQuery(ctx) {
  var _a;
  const { sourceItem, ...rest } = ctx;
  const label = String((_a = sourceItem.label) != null ? _a : "");
  const column = { key: serverFieldKey(sourceItem), label, fieldItem: sourceItem };
  const subformFieldId = sourceItem.subform_field_id;
  return buildSelectDataServerQuery({
    ...rest,
    groups: [
      subformFieldId ? { kind: "subform", label, subformFieldId, columns: [column] } : { kind: "root", column }
    ],
    // 不指定排序字段时，服务端按创建先后倒序
    sortField: "",
    sortOrder: "desc"
  });
}
export {
  buildLinkageServerQuery,
  buildSelectDataServerQuery,
  collectSelectDataFilterFormFieldValues
};
