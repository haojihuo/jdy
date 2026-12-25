import type {
  FormInstanceDetailRes,
  FormInstanceItem,
  SubformLineItem,
} from '@/service/api/form-designer';
import { isFormulaField } from '@/features/formula-editor/runtime';
import type { PersistedFieldSchema } from '@/views/form-designer/types/schema';
import {
  normalizeDepartmentFieldValue,
  normalizeDepartmentMultiValue,
} from '@/views/form-designer/utils/department-field-utils';
import { normalizeMemberFieldValue } from '@/views/form-designer/utils/member-field-utils';
import {
  hasConfiguredFieldDefault,
  readDefaultMode,
} from '@/views/form-designer/utils/default-value-utils';
import { toStoredNumber } from '@/views/form-designer/utils/number-text';
import type { DynamicTableColumn, DynamicTableRow } from '../types';
import { type CubeFieldSchemaNode, buildCubeFieldSchemaTree } from './field-schema-walker';

export const ROW_MONGO_INSTANCE_ID = '__mongoInstanceId';
export const ROW_STATUS_KEY = '__rowStatus';

type PayloadWalkField = {
  key: string;
  type: string;
  readonly?: boolean;
  persistReadonlyOrgDefault?: boolean;
  schemaFieldId?: string;
  schemaFieldCode?: string;
  subformCellUnsupported?: boolean;
  tabsNestedPlaceholder?: boolean;
  tabsTabList?: Array<{ id: string; label: string }>;
  tabsPaneFieldsByTabId?: Record<string, PayloadWalkField[]>;
  subformColumnFields?: PayloadWalkField[];
};

/** parity 测试与 schema walker 字段树共用的 payload 遍历字段形状 */
type DialogField = PayloadWalkField;

type PayloadAccumulator = {
  root_values: Record<string, unknown>;
  subform_values: Record<string, Array<Record<string, unknown>>>;
  /** 字段关联隐藏的字段 id（按 schemaFieldId 匹配），命中则不提交 */
  skipFieldIds?: Set<string>;
  /** 只读但仍要提交的字段 id：新增时配了默认值的只读字段、新增和编辑时的公式字段 */
  readonlyDefaultFieldIds?: Set<string>;
};

function normalizeMultiSelectValue(value: unknown): unknown {
  if (Array.isArray(value)) return value;
  const raw = String(value ?? '').trim();
  if (!raw) return [];
  return raw
    .split(/[,，]/)
    .map((s) => s.trim())
    .filter(Boolean);
}

function normalizeAttachmentValue(value: unknown): unknown {
  if (!Array.isArray(value)) return [];
  return value.map((item) => {
    if (item && typeof item === 'object') {
      const r = item as Record<string, unknown>;
      const normalized: Record<string, unknown> = {
        name: r.name,
        size: r.size,
        type: r.type,
        uid: r.uid,
      };
      // 保留 OSS 文件 id 与可访问地址用于落库/回显；上传中的本地 blob 预览地址不落库
      if (typeof r.id === 'number') normalized.id = r.id;
      if (typeof r.url === 'string' && !r.url.startsWith('blob:')) normalized.url = r.url;
      return normalized;
    }
    return item;
  });
}

/** 数字字段统一按 number 提交，排序、比较、统计、导出都不必再兼容字符串 */
function normalizeNumberValue(value: unknown): unknown {
  return toStoredNumber(value);
}

function normalizeSelectDataValue(value: unknown): unknown {
  if (value === null || value === undefined || value === '') return null;
  if (typeof value === 'object') return value;
  const text = String(value).trim();
  if (text.startsWith('{') || text.startsWith('[')) {
    try {
      return JSON.parse(text);
    } catch {
      return text;
    }
  }
  return text;
}

const DIALOG_VALUE_SKIP_TYPES = new Set(['divider', 'subform']);

const DIALOG_VALUE_NORMALIZERS: Record<string, (value: unknown) => unknown> = {
  checkbox: normalizeMultiSelectValue,
  multi_select: normalizeMultiSelectValue,
  date_range: (value) => (Array.isArray(value) ? value : []),
  attachment: normalizeAttachmentValue,
  image_upload: normalizeAttachmentValue,
  number: normalizeNumberValue,
  select_data: normalizeSelectDataValue,
  data_select: normalizeSelectDataValue,
  member_picker: (value) => normalizeMemberFieldValue(value),
  member_multi: (value) => {
    if (!Array.isArray(value)) return [];
    return value
      .map((item) => normalizeMemberFieldValue(item))
      .filter((item): item is NonNullable<ReturnType<typeof normalizeMemberFieldValue>> =>
        Boolean(item),
      );
  },
  department_picker: (value) => normalizeDepartmentFieldValue(value),
  department_multi: (value) => normalizeDepartmentMultiValue(value),
};

function dialogValueToApi(type: string, value: unknown): unknown {
  if (DIALOG_VALUE_SKIP_TYPES.has(type)) return undefined;

  const normalizer = DIALOG_VALUE_NORMALIZERS[type];
  if (normalizer) return normalizer(value);

  if (value === null || value === undefined) return null;
  return value;
}

function mapSubformRowToApi(
  row: Record<string, unknown>,
  columns: PayloadWalkField[] | undefined,
): Record<string, unknown> {
  const out: Record<string, unknown> = {};
  for (const col of columns || []) {
    if (!col.subformCellUnsupported) {
      const code = String(col.schemaFieldCode || col.key || '');
      if (code) {
        out[code] = dialogValueToApi(String(col.type || ''), row[col.key]);
      }
    }
  }
  return out;
}

function appendSubformPayload(
  field: PayloadWalkField,
  model: Record<string, unknown>,
  acc: PayloadAccumulator,
): void {
  const sfKey = String(field.schemaFieldId || field.key || '');
  if (!sfKey) return;
  const rows = model[field.key];
  const arr = Array.isArray(rows) ? rows : [];
  acc.subform_values[sfKey] = arr.map((row) =>
    mapSubformRowToApi(row as Record<string, unknown>, field.subformColumnFields),
  );
}

function appendLeafFieldPayload(
  field: PayloadWalkField,
  model: Record<string, unknown>,
  acc: PayloadAccumulator,
): void {
  if (field.schemaFieldId && acc.skipFieldIds?.has(field.schemaFieldId)) return;
  const code = String(field.schemaFieldCode || field.key || '');
  if (!code) return;
  const apiVal = dialogValueToApi(String(field.type || ''), model[field.key]);
  if (apiVal !== undefined) acc.root_values[code] = apiVal;
}

function isSkippedReadonlyField(field: PayloadWalkField, acc: PayloadAccumulator): boolean {
  if (!field.readonly) return false;
  if (field.type === 'subform') return true;
  return !(field.schemaFieldId && acc.readonlyDefaultFieldIds?.has(field.schemaFieldId));
}

function walkFieldsForPayload(
  fields: PayloadWalkField[],
  model: Record<string, unknown>,
  acc: PayloadAccumulator,
): void {
  for (const field of fields) {
    const hasReadonlyOrgDefault =
      field.persistReadonlyOrgDefault && Boolean(dialogValueToApi(field.type, model[field.key]));
    const isTabsContainer = field.type === 'tabs' && !field.tabsNestedPlaceholder;
    // 只读标签页的下级字段自身也带只读标记，下钻后由各自的判定决定是否提交
    const descendIntoReadonlyTabs = isTabsContainer && Boolean(acc.readonlyDefaultFieldIds?.size);
    if (
      field.type === 'divider' ||
      (isSkippedReadonlyField(field, acc) && !hasReadonlyOrgDefault && !descendIntoReadonlyTabs)
    ) {
      /* skip */
    } else if (isTabsContainer) {
      for (const tab of field.tabsTabList || []) {
        walkFieldsForPayload(field.tabsPaneFieldsByTabId?.[tab.id] || [], model, acc);
      }
    } else if (field.type === 'subform') {
      appendSubformPayload(field, model, acc);
    } else {
      appendLeafFieldPayload(field, model, acc);
    }
  }
}

export function buildInstanceSubmitPayload(
  dialogFields: DialogField[],
  model: Record<string, unknown>,
  skipFieldIds?: Set<string>,
): {
  root_values: Record<string, unknown>;
  subform_values: Record<string, Array<Record<string, unknown>>>;
} {
  const acc: PayloadAccumulator = { root_values: {}, subform_values: {}, skipFieldIds };
  walkFieldsForPayload(dialogFields, model, acc);
  return acc;
}

/** 基于 fieldSchema + walker 构建提交 payload（与 buildInstanceSubmitPayload 语义一致） */
export function buildInstanceSubmitPayloadFromSchema(
  fieldSchema: PersistedFieldSchema[],
  model: Record<string, unknown>,
  skipFieldIds?: Set<string>,
): {
  root_values: Record<string, unknown>;
  subform_values: Record<string, Array<Record<string, unknown>>>;
} {
  const acc: PayloadAccumulator = { root_values: {}, subform_values: {}, skipFieldIds };
  const schema = Array.isArray(fieldSchema) ? fieldSchema : [];
  walkFieldsForPayload(buildCubeFieldSchemaTree(schema), model, acc);
  return acc;
}

function walkSchemaWithSubmittedReadonly(
  schema: PersistedFieldSchema[],
  model: Record<string, unknown>,
  ids: { submitted: (field: PersistedFieldSchema) => boolean; skipFieldIds?: Set<string> },
): {
  root_values: Record<string, unknown>;
  subform_values: Record<string, Array<Record<string, unknown>>>;
} {
  const acc: PayloadAccumulator = {
    root_values: {},
    subform_values: {},
    skipFieldIds: ids.skipFieldIds,
    readonlyDefaultFieldIds: new Set(schema.filter(ids.submitted).map((field) => field.id)),
  };
  walkFieldsForPayload(buildCubeFieldSchemaTree(schema), model, acc);
  return acc;
}

/** 公式字段不可手填但值由页面实时算出，需随新增和编辑一起保存 */
function isFormulaSchemaField(field: PersistedFieldSchema): boolean {
  return isFormulaField((field.specialSettings || {}) as Record<string, unknown>);
}

/**
 * jdy2-g6：编辑时随依赖重算的只读字段也要交：公式字段，以及默认值按公式生效的字段
 * （服务端 FormReadonlyValueGuard 编辑时同样放行这两类）。
 */
function isEditRecalculatedField(field: PersistedFieldSchema): boolean {
  if (isFormulaSchemaField(field)) return true;
  return readDefaultMode((field.specialSettings || {}) as Record<string, unknown>) === 'formula';
}

/**
 * 新增用的提交载荷：在 {@link buildInstanceSubmitPayloadFromSchema} 基础上，
 * 配了默认值的只读字段和公式字段也随提交保存。
 */
export function buildInstanceCreatePayloadFromSchema(
  fieldSchema: PersistedFieldSchema[],
  model: Record<string, unknown>,
  skipFieldIds?: Set<string>,
): {
  root_values: Record<string, unknown>;
  subform_values: Record<string, Array<Record<string, unknown>>>;
} {
  const schema = Array.isArray(fieldSchema) ? fieldSchema : [];
  return walkSchemaWithSubmittedReadonly(schema, model, {
    submitted: (field) => hasConfiguredFieldDefault(field) || isFormulaSchemaField(field),
    skipFieldIds,
  });
}

/**
 * 编辑用的提交载荷：只读字段保持原值不提交，公式字段按依赖字段重算后的值保存。
 * 审批人编辑按节点授权提交，不走这里。
 */
export function buildInstanceEditPayloadFromSchema(
  fieldSchema: PersistedFieldSchema[],
  model: Record<string, unknown>,
  skipFieldIds?: Set<string>,
): {
  root_values: Record<string, unknown>;
  subform_values: Record<string, Array<Record<string, unknown>>>;
} {
  const schema = Array.isArray(fieldSchema) ? fieldSchema : [];
  return walkSchemaWithSubmittedReadonly(schema, model, {
    submitted: isEditRecalculatedField,
    skipFieldIds,
  });
}

function findSubformWalkField(
  fields: PayloadWalkField[],
  subformFieldId: string,
): PayloadWalkField | undefined {
  for (const field of fields) {
    if (field.type === 'subform' && field.schemaFieldId === subformFieldId) return field;
    for (const pane of Object.values(field.tabsPaneFieldsByTabId || {})) {
      const found = findSubformWalkField(pane, subformFieldId);
      if (found) return found;
    }
  }
  return undefined;
}

/**
 * 单行子表接口（addSubformLine / updateSubformLine）的 values：
 * 与整表提交同一套列映射与归一化（数字列转 number）。找不到子表时原样返回，由后端兜底转换。
 */
export function buildSubformLineValuesFromSchema(
  fieldSchema: PersistedFieldSchema[],
  subformFieldId: string,
  row: Record<string, unknown>,
): Record<string, unknown> {
  const schema = Array.isArray(fieldSchema) ? fieldSchema : [];
  const subform = findSubformWalkField(buildCubeFieldSchemaTree(schema), subformFieldId);
  return subform ? mapSubformRowToApi(row, subform.subformColumnFields) : { ...row };
}

function formatOrgApiValueForTable(type: string, value: unknown): string | null {
  if (type === 'member_picker') {
    return normalizeMemberFieldValue(value)?.name ?? '';
  }
  if (type === 'member_multi') {
    if (!Array.isArray(value)) return '';
    return value
      .map((item) => normalizeMemberFieldValue(item)?.name ?? '')
      .filter(Boolean)
      .join(', ');
  }
  if (type === 'department_picker') {
    return normalizeDepartmentFieldValue(value)?.name ?? '';
  }
  if (type === 'department_multi') {
    return normalizeDepartmentMultiValue(value)
      .map((item) => item.name)
      .join(', ');
  }
  return null;
}

function apiValueToTableCell(type: string, value: unknown): string | number {
  if (value === null || value === undefined) return '';
  if (type === 'checkbox' || type === 'multi_select') {
    if (Array.isArray(value)) return value.map(String).join(', ');
    return String(value);
  }
  if (type === 'date_range' && Array.isArray(value)) {
    return value.filter(Boolean).join(' ~ ');
  }
  if (type === 'attachment' || type === 'image_upload' || type === 'subform') {
    return JSON.stringify(value);
  }
  if (type === 'select_data' || type === 'data_select') {
    const normalized = normalizeSelectDataValue(value);
    if (normalized === null || normalized === undefined || normalized === '') return '';
    if (typeof normalized === 'object') return JSON.stringify(normalized);
    return String(normalized);
  }
  const orgText = formatOrgApiValueForTable(type, value);
  if (orgText !== null) return orgText;
  if (type === 'number' && typeof value === 'number') return value;
  return String(value);
}

export function mapInstanceItemToRow(
  item: FormInstanceItem,
  columns: DynamicTableColumn[],
  subformKeyByFieldId: Map<string, string>,
): DynamicTableRow {
  const row: DynamicTableRow = {
    id: item.index_id,
    [ROW_MONGO_INSTANCE_ID]: item.mongo_instance_id,
    [ROW_STATUS_KEY]: item.status === 'draft' ? 'draft' : 'submitted',
    createdAt: item.created_at ?? '',
    updatedAt: item.updated_at ?? '',
  };
  for (const col of columns) {
    if (col.type === 'subform') {
      let lineCount = 0;
      for (const [fieldId, meta] of Object.entries(item.subforms || {})) {
        if (subformKeyByFieldId.get(fieldId) === col.key) {
          lineCount = meta.line_count ?? 0;
          break;
        }
      }
      row[col.key] = JSON.stringify(Array.from({ length: lineCount }, () => ({})));
    } else {
      const raw = item.root_values?.[col.key];
      row[col.key] = apiValueToTableCell(col.type, raw);
    }
  }
  return row;
}

type SubformDisplayColumn = {
  key?: string;
  schemaFieldCode?: string;
  type?: string;
};

/** 子表行分页 API 的 values（字段 code）→ 明细表格行（UI key，展示用文本） */
export function mapSubformLineItemsToRows(
  items: SubformLineItem[],
  columns: SubformDisplayColumn[] | undefined,
): Array<Record<string, unknown>> {
  return items.map((item) => {
    const row: Record<string, unknown> = {};
    for (const col of columns || []) {
      const code = String(col.schemaFieldCode || col.key || '').trim();
      const uiKey = String(col.key || code).trim();
      if (uiKey) {
        const raw = code ? (item.values?.[code] ?? item.values?.[uiKey]) : item.values?.[uiKey];
        const type = String(col.type || '');
        row[uiKey] = type ? apiValueToTableCell(type, raw) : (raw ?? '');
      }
    }
    return row;
  });
}

function normalizeMemberMultiValue(raw: unknown): ReturnType<typeof normalizeMemberFieldValue>[] {
  if (!Array.isArray(raw)) return [];
  return raw
    .map((item) => normalizeMemberFieldValue(item))
    .filter((item): item is NonNullable<ReturnType<typeof normalizeMemberFieldValue>> =>
      Boolean(item),
    );
}

type DetailAssignField = Pick<CubeFieldSchemaNode, 'key' | 'type'>;

function assignRootFieldValue(
  model: Record<string, unknown>,
  field: DetailAssignField,
  raw: unknown,
): void {
  if (field.type === 'member_picker') {
    model[field.key] = normalizeMemberFieldValue(raw);
    return;
  }
  if (field.type === 'member_multi') {
    model[field.key] = normalizeMemberMultiValue(raw);
    return;
  }
  if (field.type === 'department_picker') {
    model[field.key] = normalizeDepartmentFieldValue(raw);
    return;
  }
  if (field.type === 'department_multi') {
    model[field.key] = normalizeDepartmentMultiValue(raw);
    return;
  }
  if (field.type === 'select_data' || field.type === 'data_select') {
    model[field.key] = normalizeSelectDataValue(raw);
    return;
  }
  model[field.key] = raw ?? '';
}

export function mapDetailToDialogModel(
  detail: FormInstanceDetailRes,
  fieldSchema: PersistedFieldSchema[],
): Record<string, unknown> {
  const model: Record<string, unknown> = {};
  const dialogFields = buildCubeFieldSchemaTree(fieldSchema);

  function assignField(field: CubeFieldSchemaNode) {
    if (field.type === 'divider') return;
    if (field.type === 'tabs' && !field.tabsNestedPlaceholder) {
      for (const tab of field.tabsTabList || []) {
        (field.tabsPaneFieldsByTabId?.[tab.id] || []).forEach(assignField);
      }
      return;
    }
    if (field.type === 'subform') {
      const sfKey = String(field.schemaFieldId || field.key || '');
      const lines = detail.subform_values?.[sfKey] || [];
      model[field.key] = lines.map((line) => {
        const row: Record<string, unknown> = {};
        for (const col of field.subformColumnFields || []) {
          const code = String(col.schemaFieldCode || col.key || '');
          if (code) {
            // 与主表一致：成员/部门等需归一化为控件可识别结构，不能直接塞原始值
            assignRootFieldValue(row, col, line[code]);
          }
        }
        return row;
      });
      return;
    }
    const code = String(field.schemaFieldCode || field.key || '');
    if (code) {
      assignRootFieldValue(model, field, detail.root_values?.[code]);
    }
  }

  dialogFields.forEach(assignField);
  return model;
}
