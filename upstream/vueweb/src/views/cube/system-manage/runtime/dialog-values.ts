import {
  normalizeDepartmentFieldValue,
  normalizeDepartmentMultiValue,
} from '@/views/form-designer/utils/department-field-utils';
import { normalizeMemberFieldValue } from '@/views/form-designer/utils/member-field-utils';
import type { PersistedFieldSchema } from '@/views/form-designer/types/schema';
import type { CubePersistedFileItem } from '../types';
import { type CubeFieldSchemaNode, buildCubeFieldSchemaTree } from './field-schema-walker';

export type RowDialogModelInitField = Pick<
  CubeFieldSchemaNode,
  | 'key'
  | 'type'
  | 'tabsNestedPlaceholder'
  | 'tabsTabList'
  | 'tabsPaneFieldsByTabId'
  | 'subformColumnFields'
  | 'subformDefaultRows'
  | 'subformMinRows'
>;

export type RowDialogTableRowAssignContext = {
  row: Record<string, unknown>;
  parseUpload: (raw: unknown) => CubePersistedFileItem[];
};

export function initSubformCellDefault(
  col: Pick<RowDialogModelInitField, 'key' | 'type'>,
  target: Record<string, unknown>,
): void {
  const key = col.key;
  const t = String(col.type);
  if (t === 'date_range') {
    target[key] = [];
    return;
  }
  if (t === 'checkbox' || t === 'multi_select') {
    target[key] = [];
    return;
  }
  if (t === 'number') {
    target[key] = '';
    return;
  }
  if (t === 'attachment' || t === 'image_upload') {
    target[key] = [];
    return;
  }
  if (t === 'select_data' || t === 'data_select') {
    target[key] = null;
    return;
  }
  target[key] = '';
}

export function buildEmptySubformRowFromWalkField(
  field: Pick<RowDialogModelInitField, 'subformColumnFields'>,
): Record<string, unknown> {
  const row: Record<string, unknown> = {};
  const cols = field.subformColumnFields;
  if (!cols?.length) return row;
  for (const col of cols) {
    initSubformCellDefault(col, row);
  }
  return row;
}

export function initSubformModelRowsFromWalkField(
  field: Pick<RowDialogModelInitField, 'subformColumnFields' | 'subformDefaultRows'>,
): Record<string, unknown>[] {
  const n = field.subformDefaultRows ?? 1;
  return Array.from({ length: n }, () => buildEmptySubformRowFromWalkField(field));
}

export function initRowDialogModelValueForWalkField(
  field: RowDialogModelInitField,
  next: Record<string, unknown>,
): void {
  if (field.type === 'divider') {
    return;
  }
  if (field.type === 'tabs') {
    if (field.tabsNestedPlaceholder) return;
    for (const tab of field.tabsTabList || []) {
      const pane = field.tabsPaneFieldsByTabId?.[tab.id] || [];
      pane.forEach((child) => initRowDialogModelValueForWalkField(child, next));
    }
    return;
  }
  if (field.type === 'subform') {
    next[field.key] = initSubformModelRowsFromWalkField(field);
    return;
  }
  next[field.key] = initScalarRowDialogModelValue(field);
}

export function buildEmptyRowDialogModelFromWalkFields(
  fields: RowDialogModelInitField[],
): Record<string, unknown> {
  const next: Record<string, unknown> = {};
  fields.forEach((field) => initRowDialogModelValueForWalkField(field, next));
  return next;
}

/** 基于 fieldSchema + walker 构建空弹框 model */
export function buildEmptyRowDialogModelFromSchema(
  fieldSchema: PersistedFieldSchema[],
): Record<string, unknown> {
  const schema = Array.isArray(fieldSchema) ? fieldSchema : [];
  return buildEmptyRowDialogModelFromWalkFields(buildCubeFieldSchemaTree(schema));
}

export function coerceSubformCellFromStorage(
  col: Pick<RowDialogModelInitField, 'key' | 'type'>,
  val: unknown,
  parseUpload: (raw: unknown) => CubePersistedFileItem[],
): unknown {
  const t = String(col.type);
  if (t === 'checkbox' || t === 'multi_select') {
    if (Array.isArray(val)) return val.map((item) => String(item));
    if (typeof val === 'string') {
      return val
        .split(',')
        .map((item) => item.trim())
        .filter(Boolean);
    }
    return [];
  }
  if (t === 'date_range') {
    if (Array.isArray(val) && val.length === 2) return val.map(String);
    if (typeof val === 'string' && val.includes('~')) {
      const parts = val
        .split('~')
        .map((item) => item.trim())
        .filter(Boolean);
      return parts.length === 2 ? parts : [];
    }
    return [];
  }
  if (t === 'number') {
    if (val === '' || val === null || val === undefined) return '';
    return preserveStoredNumber(val);
  }
  if (t === 'attachment' || t === 'image_upload') {
    return parseUpload(val);
  }
  return val === null || val === undefined ? '' : String(val);
}

export function mergeSubformRowWithDefaultsFromWalkField(
  raw: unknown,
  field: Pick<RowDialogModelInitField, 'subformColumnFields'>,
  parseUpload: (raw: unknown) => CubePersistedFileItem[],
): Record<string, unknown> {
  const row = buildEmptySubformRowFromWalkField(field);
  if (!raw || typeof raw !== 'object') return row;
  const obj = raw as Record<string, unknown>;
  for (const col of field.subformColumnFields || []) {
    if (Object.hasOwn(obj, col.key)) {
      row[col.key] = coerceSubformCellFromStorage(col, obj[col.key], parseUpload);
    }
  }
  return row;
}

export function normalizeSubformRowsFromStorageForWalkField(
  raw: unknown,
  field: RowDialogModelInitField,
  parseUpload: (raw: unknown) => CubePersistedFileItem[],
): Record<string, unknown>[] {
  let rows: unknown[] = [];
  if (Array.isArray(raw)) rows = raw;
  else if (typeof raw === 'string' && raw.trim()) {
    try {
      const parsed = JSON.parse(raw) as unknown;
      if (Array.isArray(parsed)) rows = parsed;
    } catch {
      rows = [];
    }
  }
  if (!rows.length) {
    return initSubformModelRowsFromWalkField(field);
  }
  const merged = rows.map((item) =>
    mergeSubformRowWithDefaultsFromWalkField(item, field, parseUpload),
  );
  const minR = field.subformMinRows ?? 1;
  while (merged.length < minR) {
    merged.push(buildEmptySubformRowFromWalkField(field));
  }
  return merged;
}

export function assignRowValueToModelWalkField(
  field: RowDialogModelInitField,
  next: Record<string, unknown>,
  ctx: RowDialogTableRowAssignContext,
): void {
  if (field.type === 'divider') {
    return;
  }
  if (field.type === 'tabs') {
    if (field.tabsNestedPlaceholder) return;
    for (const tab of field.tabsTabList || []) {
      (field.tabsPaneFieldsByTabId?.[tab.id] || []).forEach((child) =>
        assignRowValueToModelWalkField(child, next, ctx),
      );
    }
    return;
  }
  if (field.type === 'subform') {
    next[field.key] = normalizeSubformRowsFromStorageForWalkField(
      ctx.row[field.key],
      field,
      ctx.parseUpload,
    );
    return;
  }
  assignScalarDialogFieldFromRow(field, {
    next,
    row: ctx.row,
    parseUpload: ctx.parseUpload,
  });
}

/** 基于 fieldSchema + walker，将表格行合并为弹框 model（空模型 + 行回填） */
export function buildRowDialogModelFromTableRowSchema(
  fieldSchema: PersistedFieldSchema[],
  row: Record<string, unknown>,
  ctx: Pick<RowDialogTableRowAssignContext, 'parseUpload'>,
): Record<string, unknown> {
  const schema = Array.isArray(fieldSchema) ? fieldSchema : [];
  const next = buildEmptyRowDialogModelFromSchema(schema);
  const assignCtx: RowDialogTableRowAssignContext = { row, parseUpload: ctx.parseUpload };
  buildCubeFieldSchemaTree(schema).forEach((field) =>
    assignRowValueToModelWalkField(field, next, assignCtx),
  );
  return next;
}

export function initScalarRowDialogModelValue(field: Record<string, any>): unknown {
  const type = String(field.type || '');

  if (type === 'date_range') return [];
  if (type === 'checkbox' || type === 'multi_select') return [];
  if (type === 'attachment' || type === 'image_upload') return [];
  if (type === 'select_data' || type === 'data_select') return null;
  if (type === 'member_picker' || type === 'department_picker') return null;
  if (type === 'member_multi' || type === 'department_multi') return [];
  if (type === 'number') return '';
  return '';
}

export function parseSelectDataRowValue(raw: unknown): unknown {
  if (raw && typeof raw === 'object') return raw;
  const text = String(raw ?? '').trim();
  if (text.startsWith('{') || text.startsWith('[')) {
    try {
      return JSON.parse(text);
    } catch {
      return text || null;
    }
  }
  return text || null;
}

export function formatSelectDataValueForTable(value: unknown): string {
  if (value === null || value === undefined || value === '') return '';
  // 历史数据里可能直接存了多条数组（现已固定单选），取首条摘要，避免与下面的解析分支互相递归
  if (Array.isArray(value)) {
    return value.length ? formatSelectDataValueForTable(value[0]) : '';
  }
  if (typeof value === 'object') {
    const obj = value as Record<string, unknown>;
    if (obj.multiple === true && Array.isArray(obj.items) && obj.items.length) {
      return formatSelectDataValueForTable(obj.items[0]);
    }
    const snap = obj.displaySnapshot;
    if (snap && typeof snap === 'object') {
      const first = Object.values(snap as Record<string, unknown>).find(
        (v) => v !== null && v !== undefined && v !== '',
      );
      return first !== undefined ? String(first) : '已选择';
    }
    if (obj.mongoInstanceId) return '已选择';
    return '已选择';
  }
  // 子表明细等场景取到的是序列化后的字符串，先还原再取展示字段，避免直接显示 JSON
  const parsed = parseSelectDataRowValue(value);
  if (parsed !== null && typeof parsed === 'object') {
    return formatSelectDataValueForTable(parsed);
  }
  return String(value);
}

function preserveStoredNumber(value: unknown): string | number {
  return typeof value === 'number' ? value : String(value);
}

function formatNumberDialogValueForTable(value: unknown): string | number {
  if (value === '' || value === null || value === undefined) return '';
  return typeof value === 'number' ? value : String(value);
}

/**
 * 多选组织字段在表格行里存的是「名称, 名称」展示串（列表取数时已按类型格式化过一次），
 * 这里作为二次格式化会拿到字符串而不是数组，按数组处理会把有值的列判成空、显示成占位符。
 */
function formatOrgMultiValueForTable(value: unknown, toName: (item: unknown) => string): string {
  if (Array.isArray(value)) {
    return value.map(toName).filter(Boolean).join(', ');
  }
  if (typeof value !== 'string') return '';
  const text = value.trim();
  if (!text) return '';
  if (text.startsWith('[')) {
    try {
      const parsed = JSON.parse(text) as unknown;
      if (Array.isArray(parsed)) return parsed.map(toName).filter(Boolean).join(', ');
    } catch {
      return text;
    }
  }
  return text;
}

function formatMemberValueForTable(type: string, value: unknown): string {
  if (type === 'member_picker') {
    return normalizeMemberFieldValue(value)?.name ?? '';
  }
  return formatOrgMultiValueForTable(value, (item) => normalizeMemberFieldValue(item)?.name ?? '');
}

function formatDepartmentValueForTable(type: string, value: unknown): string {
  if (type === 'department_picker') {
    return normalizeDepartmentFieldValue(value)?.name ?? '';
  }
  return formatOrgMultiValueForTable(
    value,
    (item) => normalizeDepartmentFieldValue(item)?.name ?? '',
  );
}

function formatOrgFieldValueForTable(type: string, value: unknown): string | null {
  if (type === 'member_picker' || type === 'member_multi') {
    return formatMemberValueForTable(type, value);
  }
  if (type === 'department_picker' || type === 'department_multi') {
    return formatDepartmentValueForTable(type, value);
  }
  return null;
}

export function formatDialogValueForTable(
  type: string,
  value: unknown,
  serializeUpload: (raw: unknown) => string,
): string | number {
  if (type === 'divider') return '';
  if (type === 'subform') {
    const arr = Array.isArray(value) ? value : [];
    return JSON.stringify(arr);
  }
  if (type === 'attachment' || type === 'image_upload') {
    return serializeUpload(value);
  }
  if (type === 'checkbox' || type === 'multi_select') {
    return Array.isArray(value) ? value.join(', ') : '';
  }
  if (type === 'date_range') {
    return Array.isArray(value) ? value.filter(Boolean).join(' ~ ') : '';
  }
  if (type === 'date_time') return value ? String(value) : '';
  if (type === 'number') return formatNumberDialogValueForTable(value);
  if (type === 'select_data' || type === 'data_select') {
    return formatSelectDataValueForTable(value);
  }
  const orgText = formatOrgFieldValueForTable(type, value);
  if (orgText !== null) return orgText;
  return value === null || value === undefined ? '' : String(value);
}

function assignMemberOrDepartmentFromRow(input: {
  type: string;
  raw: unknown;
  next: Record<string, any>;
  key: string;
}): boolean {
  const { type, raw, next, key } = input;
  if (type === 'member_picker') {
    next[key] = normalizeMemberFieldValue(raw);
    return true;
  }
  if (type === 'member_multi') {
    if (Array.isArray(raw)) {
      next[key] = raw
        .map((item) => normalizeMemberFieldValue(item))
        .filter((item): item is NonNullable<ReturnType<typeof normalizeMemberFieldValue>> =>
          Boolean(item),
        );
      return true;
    }
    const text = String(raw ?? '').trim();
    next[key] = text
      ? text
          .split(',')
          .map((item) => item.trim())
          .filter(Boolean)
          .map((name) => ({ id: name, name }))
      : [];
    return true;
  }
  if (type === 'department_picker') {
    next[key] = normalizeDepartmentFieldValue(raw);
    return true;
  }
  if (type === 'department_multi') {
    if (Array.isArray(raw)) {
      next[key] = normalizeDepartmentMultiValue(raw);
      return true;
    }
    const text = String(raw ?? '').trim();
    next[key] = text
      ? text
          .split(',')
          .map((item) => item.trim())
          .filter(Boolean)
          .map((name) => ({ id: name, name }))
      : [];
    return true;
  }
  return false;
}

export function assignScalarDialogFieldFromRow(
  field: Record<string, any>,
  ctx: {
    next: Record<string, any>;
    row: Record<string, unknown>;
    parseUpload: (raw: unknown) => CubePersistedFileItem[];
  },
): void {
  const type = String(field.type || '');
  const raw = ctx.row[field.key];

  if (type === 'checkbox' || type === 'multi_select') {
    ctx.next[field.key] = String(raw ?? '')
      .split(',')
      .map((item) => item.trim())
      .filter(Boolean);
    return;
  }
  if (type === 'date_range') {
    const text = String(raw ?? '').trim();
    if (!text) {
      ctx.next[field.key] = [];
      return;
    }
    const dateParts = text
      .split('~')
      .map((item) => item.trim())
      .filter(Boolean);
    ctx.next[field.key] = dateParts.length === 2 ? dateParts : [];
    return;
  }
  if (type === 'attachment' || type === 'image_upload') {
    ctx.next[field.key] = ctx.parseUpload(raw);
    return;
  }
  if (type === 'select_data' || type === 'data_select') {
    ctx.next[field.key] = parseSelectDataRowValue(raw);
    return;
  }
  if (assignMemberOrDepartmentFromRow({ type, raw, next: ctx.next, key: field.key })) return;
  ctx.next[field.key] = String(raw ?? '');
}
