import { isAxiosError } from 'axios';
import type {
  FormDesignerDisplayFieldItem,
  FormInstanceDetailRes,
  FormInstanceItem,
} from '@/service/api/form-designer';
import {
  type ChoiceOptionLike,
  formatChoiceDisplayText,
} from '../modules/runtime/utils/choice-value';
import { buildPreviewGroupsFromDisplayPaths } from './select-data-display-utils';
import {
  type SelectDataFillMappingRule,
  mergeSelectDataFillUpdates,
  parseSelectDataFillRules,
} from './select-data-fill-utils';

/** 数据源（栏目 / 表单定义）已删除：网关与权限接口对已删除栏目统一返回 404 */
export function isSelectDataSourceNotFoundError(error: unknown): boolean {
  return isAxiosError(error) && error.response?.status === 404;
}

/**
 * 显示字段接口（带 require_active_column）明确返回「源栏目已删除」。
 * 与「表单未保存设计」同为 404，只能靠 code 区分，不能套用 isSelectDataSourceNotFoundError。
 */
export function isSelectDataSourceDeletedError(error: unknown): boolean {
  if (!isAxiosError(error) || error.response?.status !== 404) return false;
  const data = error.response.data as { code?: unknown } | undefined;
  return data?.code === 'SOURCE_FORM_DELETED';
}

export const SELECT_DATA_SOURCE_DELETED_MESSAGE = '数据源已失效（源表单已删除），请重新选择数据源';

/** 运行时（查看 / 编辑 / 填写）源表单已删除时，选择数据位置的占位文案 */
export const SELECT_DATA_SOURCE_INVALID_TEXT = '数据源已失效';

export type SelectDataFilterOperator =
  | 'eq'
  | 'ne'
  | 'contains'
  | 'not_contains'
  | 'in'
  | 'not_in'
  | 'contains_any'
  | 'contains_all'
  | 'gt'
  | 'gte'
  | 'lt'
  | 'lte'
  | 'range'
  | 'empty'
  | 'not_empty';

export const SELECT_DATA_FILTER_OPERATOR_LABEL: Record<SelectDataFilterOperator, string> = {
  eq: '等于',
  ne: '不等于',
  contains: '包含',
  not_contains: '不包含',
  in: '等于任意一个',
  not_in: '不等于任意一个',
  contains_any: '包含任意一个',
  contains_all: '同时包含',
  gt: '大于',
  gte: '大于等于',
  lt: '小于',
  lte: '小于等于',
  range: '选择范围',
  empty: '为空',
  not_empty: '不为空',
};

/** 多行文本：整段内容对不上「等于某句」是常态，只问包不包含、填没填 */
const TEXTAREA_FILTER_OPERATORS: SelectDataFilterOperator[] = [
  'contains',
  'not_contains',
  'empty',
  'not_empty',
];

/** 单行文本、单选按钮组、下拉框、流水号：标量文本，等于 / 等于任意一个 / 包含都说得通 */
export const SELECT_DATA_TEXT_FILTER_OPERATORS: SelectDataFilterOperator[] = [
  'eq',
  'ne',
  'contains',
  'not_contains',
  'empty',
  'not_empty',
  'in',
  'not_in',
];

/** 数字：数值比较加区间，不做子串那套 */
const NUMBER_FILTER_OPERATORS: SelectDataFilterOperator[] = [
  'eq',
  'ne',
  'gt',
  'gte',
  'lt',
  'lte',
  'empty',
  'not_empty',
  'range',
];

/** 日期时间、日期范围：没有大于、小于，只有两端闭区间与区间选择 */
export const SELECT_DATA_DATE_TIME_FILTER_OPERATORS: SelectDataFilterOperator[] = [
  'range',
  'eq',
  'ne',
  'gte',
  'lte',
  'empty',
  'not_empty',
];

/**
 * 复选框组、下拉复选框、成员多选、部门多选：一组勾选项。
 * 「包含任意一个 / 同时包含」说的是集合，不能复用文本的「包含」（那是子串）。
 */
const SET_FILTER_OPERATORS: SelectDataFilterOperator[] = [
  'contains_any',
  'contains_all',
  'empty',
  'not_empty',
];

/** 成员单选、部门单选：按身份比，没有子串这种说法 */
const IDENTITY_FILTER_OPERATORS: SelectDataFilterOperator[] = [
  'in',
  'eq',
  'ne',
  'empty',
  'not_empty',
];

export const SELECT_DATA_ALL_FILTER_OPERATORS = Object.keys(
  SELECT_DATA_FILTER_OPERATOR_LABEL,
) as SelectDataFilterOperator[];

const ALL_FILTER_OPERATORS = new Set<SelectDataFilterOperator>(SELECT_DATA_ALL_FILTER_OPERATORS);

/** 取值需要一组值：等于任意一个、不等于任意一个、包含任意一个、同时包含 */
const LIST_FILTER_OPERATORS = new Set<SelectDataFilterOperator>([
  'in',
  'not_in',
  'contains_any',
  'contains_all',
]);

function normalizeFilterFieldType(type: unknown): string {
  return String(type ?? '')
    .trim()
    .toLowerCase();
}

export function isDateTimeFilterFieldType(type: unknown): boolean {
  const normalized = normalizeFilterFieldType(type);
  return normalized === 'date_time' || normalized === 'date_range';
}

export function isNumberFilterFieldType(type: unknown): boolean {
  return normalizeFilterFieldType(type) === 'number';
}

/** 过滤条件的运算符按字段类型给子集，与组件语义对齐 */
export function selectDataFilterOperatorsForFieldType(type: unknown): SelectDataFilterOperator[] {
  const normalized = normalizeFilterFieldType(type);
  if (normalized === 'textarea') return TEXTAREA_FILTER_OPERATORS;
  if (normalized === 'number') return NUMBER_FILTER_OPERATORS;
  if (isDateTimeFilterFieldType(normalized)) return SELECT_DATA_DATE_TIME_FILTER_OPERATORS;
  if (
    normalized === 'checkbox' ||
    normalized === 'multi_select' ||
    normalized === 'member_multi' ||
    normalized === 'department_multi'
  ) {
    return SET_FILTER_OPERATORS;
  }
  if (normalized === 'member_picker' || normalized === 'department_picker') {
    return IDENTITY_FILTER_OPERATORS;
  }
  return SELECT_DATA_TEXT_FILTER_OPERATORS;
}

/** 换字段后沿用原运算符，不在新类型的子集里就退回该类型的第一项 */
export function normalizeSelectDataFilterOperator(
  type: unknown,
  operator: SelectDataFilterOperator,
): SelectDataFilterOperator {
  const options = selectDataFilterOperatorsForFieldType(type);
  return options.includes(operator) ? operator : options[0];
}

export function defaultSelectDataFilterOperator(type: unknown): SelectDataFilterOperator {
  return selectDataFilterOperatorsForFieldType(type)[0];
}

export function selectDataFilterOperatorNeedsList(operator: SelectDataFilterOperator): boolean {
  return LIST_FILTER_OPERATORS.has(operator);
}

/** 数字的「选择范围」只有固定值形态：表单里没有数字区间组件可引用 */
export function selectDataFilterOperatorNeedsNumberRange(
  operator: SelectDataFilterOperator,
  type: unknown,
): boolean {
  return operator === 'range' && isNumberFilterFieldType(type);
}

export type SelectDataFilterCondition = {
  id: string;
  sourceFieldId: string;
  sourceDisplayPath: string;
  operator: SelectDataFilterOperator;
  valueType: 'form_field' | 'static';
  targetFieldId: string;
  targetFieldLabel: string;
  staticValue: string;
};

export type SelectDataStoredValue = {
  mongoInstanceId: string;
  indexId?: number;
  definitionId: number;
  displaySnapshot: Record<string, unknown>;
};

export type SelectDataPickerTableColumn = {
  key: string;
  label: string;
  fieldItem: FormDesignerDisplayFieldItem;
};

export type SelectDataPickerTableGroup =
  | { kind: 'root'; column: SelectDataPickerTableColumn }
  | {
      kind: 'subform';
      label: string;
      subformFieldId: string;
      columns: SelectDataPickerTableColumn[];
    };

const VALUE_LESS_OPERATORS = new Set<SelectDataFilterOperator>(['empty', 'not_empty']);

function readFilterString(item: Record<string, unknown>, ...keys: string[]): string {
  for (const key of keys) {
    const value = item[key];
    if (value !== undefined && value !== null && value !== '') {
      return String(value);
    }
  }
  return '';
}

export function parseSelectDataFilterConditions(raw: unknown): SelectDataFilterCondition[] {
  if (!Array.isArray(raw)) return [];
  const out: SelectDataFilterCondition[] = [];
  for (const row of raw) {
    if (!row || typeof row !== 'object') {
      /* skip invalid row */
    } else {
      const item = row as Record<string, unknown>;
      const sourceFieldId = readFilterString(item, 'sourceFieldId', 'source_field_id');
      const sourceDisplayPath = readFilterString(
        item,
        'sourceDisplayPath',
        'source_display_path',
        'sourceField',
      );
      if (sourceFieldId || sourceDisplayPath) {
        const operatorRaw = String(item.operator ?? 'eq');
        const operator = ALL_FILTER_OPERATORS.has(operatorRaw as SelectDataFilterOperator)
          ? (operatorRaw as SelectDataFilterOperator)
          : 'eq';
        out.push({
          id: String(item.id ?? `filter_${out.length}`),
          sourceFieldId,
          sourceDisplayPath,
          operator,
          valueType:
            String(item.valueType ?? item.value_type ?? 'form_field') === 'static'
              ? 'static'
              : 'form_field',
          targetFieldId: readFilterString(item, 'targetFieldId', 'target_field_id'),
          targetFieldLabel: readFilterString(item, 'targetFieldLabel', 'target_field_label'),
          staticValue: readFilterString(item, 'staticValue', 'static_value'),
        });
      }
    }
  }
  return out;
}

export function indexDisplayFieldItems(items: FormDesignerDisplayFieldItem[]): {
  byId: Map<string, FormDesignerDisplayFieldItem>;
  byPath: Map<string, FormDesignerDisplayFieldItem>;
} {
  const byId = new Map<string, FormDesignerDisplayFieldItem>();
  const byPath = new Map<string, FormDesignerDisplayFieldItem>();
  for (const item of items) {
    byId.set(item.field_id, item);
    byPath.set(item.display_path, item);
  }
  return { byId, byPath };
}

export function buildPickerTableGroups(
  displayFieldItems: FormDesignerDisplayFieldItem[],
  selectedPaths: string[],
): SelectDataPickerTableGroup[] {
  const pathSet = new Set(selectedPaths.filter((p) => String(p).trim()));
  const selectedItems = displayFieldItems.filter(
    (item) => item.selectable && pathSet.has(item.display_path),
  );
  if (!selectedItems.length) return [];

  const subformContainers = new Map<string, FormDesignerDisplayFieldItem>();
  for (const item of displayFieldItems) {
    if (item.is_subform_container) subformContainers.set(item.field_id, item);
  }

  const groups: SelectDataPickerTableGroup[] = [];
  for (const item of selectedItems) {
    if (item.subform_field_id) {
      const last = groups[groups.length - 1];
      const column: SelectDataPickerTableColumn = {
        key: item.display_path,
        label: item.label,
        fieldItem: item,
      };
      if (last?.kind === 'subform' && last.subformFieldId === item.subform_field_id) {
        last.columns.push(column);
      } else {
        const container = subformContainers.get(item.subform_field_id);
        groups.push({
          kind: 'subform',
          label: container?.label ?? item.display_path.split('.')[0] ?? item.label,
          subformFieldId: item.subform_field_id,
          columns: [column],
        });
      }
    } else {
      groups.push({
        kind: 'root',
        column: { key: item.display_path, label: item.label, fieldItem: item },
      });
    }
  }
  return groups;
}

function stubDisplayFieldItem(
  displayPath: string,
  label: string,
  subformFieldId: string | null = null,
): FormDesignerDisplayFieldItem {
  return {
    field_id: displayPath,
    code: '',
    label,
    type: 'text',
    parent_field_id: null,
    subform_field_id: subformFieldId,
    depth: subformFieldId ? 1 : 0,
    display_path: displayPath,
    selectable: true,
    is_subform_container: false,
    order: 0,
  };
}

/** 设计器预览：仅按 display_path 构建表头分组（API 字段元数据未加载时的兜底） */
export function buildPickerTableGroupsFromDisplayPaths(
  paths: string[],
): SelectDataPickerTableGroup[] {
  const previewGroups = buildPreviewGroupsFromDisplayPaths(paths);
  const groups: SelectDataPickerTableGroup[] = [];

  for (const group of previewGroups) {
    if (group.kind === 'root') {
      groups.push({
        kind: 'root',
        column: {
          key: group.column.key,
          label: group.column.label,
          fieldItem: stubDisplayFieldItem(group.column.key, group.column.label),
        },
      });
    } else {
      const subformFieldId = `preview:${group.label}`;
      groups.push({
        kind: 'subform',
        label: group.label,
        subformFieldId,
        columns: group.columns.map((col) => ({
          key: col.key,
          label: col.label,
          fieldItem: stubDisplayFieldItem(col.key, col.label, subformFieldId),
        })),
      });
    }
  }

  return groups;
}

export function flattenPickerTableColumns(
  groups: SelectDataPickerTableGroup[],
): SelectDataPickerTableColumn[] {
  const cols: SelectDataPickerTableColumn[] = [];
  for (const group of groups) {
    if (group.kind === 'root') cols.push(group.column);
    else cols.push(...group.columns);
  }
  return cols;
}

export type SelectDataPickerDisplayLine = {
  mongoInstanceId: string;
  detail: FormInstanceDetailRes;
  instanceIndex: number;
  lineIndex: number;
  lineCount: number;
  isFirstLine: boolean;
  rootCells: Record<string, string>;
  subformCells: Record<string, string>;
  flatCells: Record<string, string>;
  searchText: string;
};

function readSubformLineCell(
  line: Record<string, unknown> | undefined,
  col: SelectDataPickerTableColumn,
): string {
  if (!line) return '';
  const code = String(col.fieldItem.code ?? '').trim();
  if (!code) return '';
  return formatSelectDataCellValue(line[code], col.fieldItem.type, col.fieldItem.specialSettings);
}

function countPickerSubformLines(
  detail: Pick<FormInstanceDetailRes, 'subform_values'>,
  groups: SelectDataPickerTableGroup[],
): number {
  let lineCount = 0;
  for (const group of groups) {
    if (group.kind === 'subform') {
      const lines = detail.subform_values[group.subformFieldId] || [];
      lineCount = Math.max(lineCount, lines.length);
    }
  }
  return Math.max(lineCount, 1);
}

/** 将一条实例展开为多行：主表列 rowspan，子表列逐行展示 */
export function buildPickerDisplayLines(
  detail: FormInstanceDetailRes,
  groups: SelectDataPickerTableGroup[],
  instanceIndex: number,
): SelectDataPickerDisplayLine[] {
  const subformGroups = groups.filter((group) => group.kind === 'subform');
  const rootGroups = groups.filter((group) => group.kind === 'root');
  const flatColumns = flattenPickerTableColumns(groups);

  const rootCells: Record<string, string> = {};
  for (const group of rootGroups) {
    if (group.kind === 'root') {
      rootCells[group.column.key] = formatSelectDataCellValue(
        extractFieldValueFromDetail(detail, group.column.fieldItem),
        group.column.fieldItem.type,
        group.column.fieldItem.specialSettings,
      );
    }
  }

  if (!subformGroups.length) {
    const flatCells = buildPickerRowFromDetail(detail, flatColumns);
    const searchText = Object.values(flatCells).join(' ');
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
        searchText,
      },
    ];
  }

  const lineCount = countPickerSubformLines(detail, groups);
  const lines: SelectDataPickerDisplayLine[] = [];

  for (let lineIndex = 0; lineIndex < lineCount; lineIndex += 1) {
    const subformCells: Record<string, string> = {};
    for (const group of subformGroups) {
      const subLines = detail.subform_values[group.subformFieldId] || [];
      const line = subLines[lineIndex] as Record<string, unknown> | undefined;
      for (const col of group.columns) {
        subformCells[col.key] = readSubformLineCell(line, col);
      }
    }

    const flatCells: Record<string, string> = { ...rootCells, ...subformCells };
    const searchText = [...Object.values(rootCells), ...Object.values(subformCells)].join(' ');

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
      searchText,
    });
  }

  return lines;
}

export function expandPickerRecordsToDisplayLines(
  records: Array<{ mongoInstanceId: string; detail: FormInstanceDetailRes }>,
  groups: SelectDataPickerTableGroup[],
): SelectDataPickerDisplayLine[] {
  const lines: SelectDataPickerDisplayLine[] = [];
  records.forEach((record, instanceIndex) => {
    lines.push(...buildPickerDisplayLines(record.detail, groups, instanceIndex));
  });
  return lines;
}

export function filterPickerDisplayLinesByKeyword(
  lines: SelectDataPickerDisplayLine[],
  keyword: string,
): SelectDataPickerDisplayLine[] {
  const kw = keyword.trim();
  if (!kw) return lines;

  const matchedInstanceIds = new Set<string>();
  for (const line of lines) {
    if (line.searchText.includes(kw)) {
      matchedInstanceIds.add(line.mongoInstanceId);
    }
  }

  return lines.filter((line) => matchedInstanceIds.has(line.mongoInstanceId));
}

const UPLOAD_CELL_FIELD_TYPES = new Set(['attachment', 'image_upload']);

/** 对象型字段值取可读文本：上传项取文件名，成员/部门取姓名 */
function readObjectCellText(raw: unknown): string {
  if (raw === null || raw === undefined) return '';
  if (typeof raw !== 'object') return String(raw);
  const item = raw as Record<string, unknown>;
  for (const key of ['name', 'label', 'title', 'text']) {
    const text = String(item[key] ?? '').trim();
    if (text) return text;
  }
  return '';
}

/** 上传值可能是数组，也可能是持久化后的 JSON 字符串 */
function readUploadCellItems(raw: unknown): unknown[] {
  if (Array.isArray(raw)) return raw;
  const text = typeof raw === 'string' ? raw.trim() : '';
  if (!text) return [];
  try {
    const parsed = JSON.parse(text) as unknown;
    return Array.isArray(parsed) ? parsed : [];
  } catch {
    return [];
  }
}

export interface SelectDataUploadCellItem {
  name: string;
  url: string;
}

/** 上传类字段的结构化展示项；url 为空的项无法预览，但仍计入数量 */
export function readSelectDataUploadItems(raw: unknown): SelectDataUploadCellItem[] {
  return readUploadCellItems(raw)
    .filter((item): item is Record<string, unknown> => Boolean(item) && typeof item === 'object')
    .map((item) => ({
      name: readObjectCellText(item),
      url: String(item.url ?? '').trim(),
    }));
}

/** 附件/图片概要，与列表页口径一致：单个显示文件名，多个显示数量 */
function formatUploadCellValue(raw: unknown, type: string): string {
  const items = readUploadCellItems(raw).filter(Boolean);
  if (!items.length) return '';
  const isImage = type === 'image_upload';
  if (items.length === 1) {
    return readObjectCellText(items[0]) || (isImage ? '图片' : '附件');
  }
  return isImage ? `共 ${items.length} 张图片` : `共 ${items.length} 个附件`;
}

export const SELECT_DATA_CHOICE_TYPES = new Set(['radio', 'select', 'checkbox', 'multi_select']);

export function selectDataChoiceNeedsOptions(item: FormDesignerDisplayFieldItem): boolean {
  const options = item.specialSettings?.options;
  return SELECT_DATA_CHOICE_TYPES.has(item.type) && (!Array.isArray(options) || !options.length);
}

/** display-fields 未携带选项时，从源表定义按字段 ID 补齐；不依赖可重名的字段标题。 */
export function enrichSelectDataChoiceFields(
  items: FormDesignerDisplayFieldItem[],
  schema: unknown,
): FormDesignerDisplayFieldItem[] {
  const fields = (
    schema as {
      fieldSchema?: Array<{ id: string; specialSettings?: Record<string, unknown> }>;
    } | null
  )?.fieldSchema;
  if (!Array.isArray(fields)) return items;
  const byId = new Map(fields.map((field) => [field.id, field.specialSettings]));
  return items.map((item) => {
    const settings = byId.get(item.field_id);
    if (
      !selectDataChoiceNeedsOptions(item) ||
      !Array.isArray(settings?.options) ||
      !settings.options.length
    )
      return item;
    return { ...item, specialSettings: { ...item.specialSettings, options: settings.options } };
  });
}

export function formatSelectDataCellValue(
  raw: unknown,
  type?: string,
  specialSettings?: Record<string, unknown>,
): string {
  if (raw === null || raw === undefined) return '';
  if (type && SELECT_DATA_CHOICE_TYPES.has(type)) {
    return formatChoiceDisplayText(specialSettings?.options as ChoiceOptionLike[] | undefined, raw);
  }
  if (type && UPLOAD_CELL_FIELD_TYPES.has(type)) return formatUploadCellValue(raw, type);
  if (Array.isArray(raw))
    return raw
      .map((item) => readObjectCellText(item))
      .filter(Boolean)
      .join(', ');
  if (typeof raw === 'object') return readObjectCellText(raw);
  return String(raw);
}

export function extractFieldValueFromDetail(
  detail: Pick<FormInstanceDetailRes, 'root_values' | 'subform_values'>,
  item: FormDesignerDisplayFieldItem,
): unknown {
  if (!item.subform_field_id) {
    const code = String(item.code ?? '').trim();
    if (code && detail.root_values[code] !== undefined) {
      return detail.root_values[code];
    }
    const fieldId = String(item.field_id ?? '').trim();
    if (fieldId && detail.root_values[fieldId] !== undefined) {
      return detail.root_values[fieldId];
    }
    return code ? (detail.root_values[code] ?? '') : '';
  }
  const lines = detail.subform_values[item.subform_field_id] || [];
  const childCode = String(item.code ?? '').trim();
  if (!childCode) return '';
  const vals = lines
    .map((line) => line[childCode])
    .filter((v) => v !== null && v !== undefined && v !== '');
  if (vals.length <= 1) return vals[0] ?? '';
  return vals.map((v) => String(v)).join(', ');
}

export function buildPickerRowFromDetail(
  detail: Pick<FormInstanceDetailRes, 'root_values' | 'subform_values'>,
  columns: SelectDataPickerTableColumn[],
): Record<string, string> {
  const row: Record<string, string> = {};
  for (const col of columns) {
    row[col.key] = formatSelectDataCellValue(
      extractFieldValueFromDetail(detail, col.fieldItem),
      col.fieldItem.type,
      col.fieldItem.specialSettings,
    );
  }
  return row;
}

export function itemToDetailShape(item: FormInstanceItem): FormInstanceDetailRes {
  return {
    index_id: item.index_id,
    mongo_instance_id: item.mongo_instance_id,
    definition_id: item.definition_id,
    status: item.status,
    created_by: item.created_by,
    created_at: item.created_at,
    updated_at: item.updated_at,
    root_values: item.root_values || {},
    subform_values: {},
  };
}

/** 成员、部门按 id 做身份比较。名称只在对象没有 id，或条件本身是手写文本时使用。 */
function isIdentityFilterFieldType(type: unknown): boolean {
  const normalized = normalizeFilterFieldType(type);
  return (
    normalized === 'member_picker' ||
    normalized === 'member_multi' ||
    normalized === 'department_picker' ||
    normalized === 'department_multi'
  );
}

const IDENTITY_COMPARE_OPERATORS = new Set<SelectDataFilterOperator>([
  'eq',
  'ne',
  'in',
  'not_in',
  'contains_any',
  'contains_all',
  'empty',
  'not_empty',
]);

/** id 可能是数字或字符串，比较前统一成字符串。对象不能 String()，否则会变成 [object Object]。 */
function identityText(value: unknown): string {
  if (typeof value === 'number' && Number.isFinite(value)) return String(value);
  if (typeof value === 'string') return value.trim();
  return '';
}

/** 条件下发：对象只取 id，没有 id 才用 name。 */
function identityCriteriaTokens(value: unknown): string[] {
  if (Array.isArray(value)) return value.flatMap((item) => identityCriteriaTokens(item));
  if (value !== null && typeof value === 'object') {
    const item = value as Record<string, unknown>;
    const id = identityText(item.id);
    if (id) return [id];
    const name = identityText(item.name);
    return name ? [name] : [];
  }
  return splitCompareTokens(identityText(value));
}

/** 来源记录：id 与 name 都能被条件词命中，这样手写的部门名称仍然对得上。 */
function identityRecordKeys(value: unknown): string[] {
  if (Array.isArray(value)) return value.flatMap((item) => identityRecordKeys(item));
  if (value !== null && typeof value === 'object') {
    const item = value as Record<string, unknown>;
    return [identityText(item.id), identityText(item.name)].filter(Boolean);
  }
  const text = identityText(value);
  return text ? [text] : [];
}

function matchIdentityOperator(input: {
  operator: SelectDataFilterOperator;
  sourceRaw: unknown;
  targetTokens: string[];
}): boolean {
  const keys = identityRecordKeys(input.sourceRaw);
  const tokens = input.targetTokens.filter(Boolean);
  if (!tokens.length) return false;
  const hit = tokens.some((token) => keys.includes(token));
  switch (input.operator) {
    case 'eq':
    case 'in':
    case 'contains_any':
      return hit;
    case 'ne':
    case 'not_in':
      return !hit;
    case 'contains_all':
      return tokens.every((token) => keys.includes(token));
    default:
      return false;
  }
}

function resolveIdentityCriteria(
  filter: SelectDataFilterCondition,
  ctx: SelectDataFilterEvalContext,
): string[] {
  if (filter.valueType === 'static') {
    if (LIST_FILTER_OPERATORS.has(filter.operator)) {
      return parseSelectDataFilterValueList(filter.staticValue);
    }
    const text = filter.staticValue.trim();
    return text ? [text] : [];
  }
  if (!filter.targetFieldId) return [];
  const targetField = ctx.dialogFieldBySchemaId.get(filter.targetFieldId);
  if (!targetField) return [];
  const modelId = resolveDialogFieldModelId(targetField);
  if (!modelId) return [];
  return identityCriteriaTokens(ctx.currentFormModel[modelId]);
}

function evaluateIdentityFilterCondition(
  filter: SelectDataFilterCondition,
  ctx: SelectDataFilterEvalContext,
  sourceRaw: unknown,
): boolean {
  if (filter.operator === 'empty') return identityRecordKeys(sourceRaw).length === 0;
  if (filter.operator === 'not_empty') return identityRecordKeys(sourceRaw).length > 0;
  const targetTokens = resolveIdentityCriteria(filter, ctx);
  if (!targetTokens.length) return false;
  return matchIdentityOperator({
    operator: filter.operator,
    sourceRaw,
    targetTokens,
  });
}

/** 文本比较里的对象取可读名称。成员、部门的身份比较不走这里。 */
function compareScalarText(value: unknown): string {
  if (value !== null && typeof value === 'object') return readObjectCellText(value);
  return String(value ?? '').trim();
}

function normalizeCompareValue(value: unknown): string {
  if (Array.isArray(value)) {
    return value
      .map((item) =>
        item !== null && typeof item === 'object' ? readObjectCellText(item) : String(item ?? ''),
      )
      .filter(Boolean)
      .join(', ');
  }
  return compareScalarText(value);
}

function parseComparableDate(value: string, endOfDay = false): number | null {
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

export function parseSelectDataStaticDateRange(
  staticValue: string,
): { start: number; end: number } | null {
  const trimmed = staticValue.trim();
  if (!trimmed) return null;

  try {
    const parsed = JSON.parse(trimmed) as unknown;
    if (Array.isArray(parsed) && parsed.length >= 2) {
      const start = parseComparableDate(String(parsed[0] ?? ''));
      const end = parseComparableDate(String(parsed[1] ?? ''), true);
      if (start !== null && end !== null) return { start, end };
    }
  } catch {
    /* fallback to comma split */
  }

  const parts = trimmed
    .split(',')
    .map((part) => part.trim())
    .filter(Boolean);
  if (parts.length >= 2) {
    const start = parseComparableDate(parts[0]);
    const end = parseComparableDate(parts[1], true);
    if (start !== null && end !== null) return { start, end };
  }

  return null;
}

function parseFormFieldDateRange(raw: unknown): { start: number; end: number } | null {
  if (!Array.isArray(raw) || raw.length < 2) return null;
  const start = parseComparableDate(String(raw[0] ?? ''));
  const end = parseComparableDate(String(raw[1] ?? ''), true);
  if (start === null || end === null) return null;
  return { start, end };
}

function matchDateTimeFilterOperator(
  sourceVal: string,
  operator: SelectDataFilterOperator,
  targetVal: string,
): boolean {
  if (operator === 'empty') return sourceVal === '';
  if (operator === 'not_empty') return sourceVal !== '';

  const sourceMs = parseComparableDate(sourceVal);
  if (sourceMs === null) return false;

  if (operator === 'range') {
    const range = parseSelectDataStaticDateRange(targetVal);
    if (!range) return false;
    return sourceMs >= range.start && sourceMs <= range.end;
  }

  const targetMs = parseComparableDate(targetVal);
  if (targetMs === null) return false;

  switch (operator) {
    case 'eq':
      return sourceMs === targetMs;
    case 'ne':
      return sourceMs !== targetMs;
    case 'gte':
      return sourceMs >= targetMs;
    case 'lte':
      return sourceMs <= targetMs;
    default:
      return true;
  }
}

function parseComparableNumber(value: string): number | null {
  const trimmed = value.trim();
  if (!trimmed) return null;
  const num = Number(trimmed);
  return Number.isFinite(num) ? num : null;
}

/**
 * 数字区间在配置界面是两个独立输入框，按位读取：
 * 只填一端时不能把值挤到另一端，所以这里不复用会过滤空值的列表解析。
 */
export function parseSelectDataFilterNumberRangeSlots(staticValue: string): [string, string] {
  const trimmed = String(staticValue ?? '').trim();
  if (!trimmed) return ['', ''];

  try {
    const parsed = JSON.parse(trimmed) as unknown;
    if (Array.isArray(parsed)) {
      return [String(parsed[0] ?? '').trim(), String(parsed[1] ?? '').trim()];
    }
  } catch {
    /* fallback comma split */
  }

  const parts = trimmed.split(/[,，]/);
  return [String(parts[0] ?? '').trim(), String(parts[1] ?? '').trim()];
}

export function serializeSelectDataFilterNumberRangeSlots(slots: [string, string]): string {
  const min = String(slots[0] ?? '').trim();
  const max = String(slots[1] ?? '').trim();
  // 只填一端也照原样存两个位置；求值时解析不出完整区间就不匹配
  return min || max ? JSON.stringify([min, max]) : '';
}

export function parseSelectDataStaticNumberRange(
  staticValue: string,
): { min: number; max: number } | null {
  const parts = parseSelectDataFilterValueList(staticValue);
  if (parts.length < 2) return null;
  const min = parseComparableNumber(parts[0]);
  const max = parseComparableNumber(parts[1]);
  if (min === null || max === null) return null;
  return min <= max ? { min, max } : { min: max, max: min };
}

/**
 * 走数值比较的运算符。改版前数字字段给的是文本那套，
 * 历史配置里可能存着「包含」，这类要继续按文本比，不能落进数值分支。
 */
const NUMERIC_COMPARE_OPERATORS = new Set<SelectDataFilterOperator>([
  'eq',
  'ne',
  'gt',
  'gte',
  'lt',
  'lte',
  'range',
]);

function matchNumberFilterOperator(
  sourceVal: string,
  operator: SelectDataFilterOperator,
  targetVal: string,
): boolean {
  const source = parseComparableNumber(sourceVal);
  if (source === null) return false;

  if (operator === 'range') {
    const range = parseSelectDataStaticNumberRange(targetVal);
    if (!range) return false;
    return source >= range.min && source <= range.max;
  }

  const target = parseComparableNumber(targetVal);
  if (target === null) return false;

  switch (operator) {
    case 'eq':
      return source === target;
    case 'ne':
      return source !== target;
    case 'gt':
      return source > target;
    case 'gte':
      return source >= target;
    case 'lt':
      return source < target;
    case 'lte':
      return source <= target;
    default:
      return true;
  }
}

/** 一组值的存法与日期区间一致：JSON 数组优先，回退逗号分隔（兼容手工填的旧值） */
export function parseSelectDataFilterValueList(raw: string): string[] {
  const trimmed = String(raw ?? '').trim();
  if (!trimmed) return [];

  try {
    const parsed = JSON.parse(trimmed) as unknown;
    if (Array.isArray(parsed)) {
      return parsed.map((item) => String(item ?? '').trim()).filter(Boolean);
    }
  } catch {
    /* fallback to comma split */
  }

  return splitCompareTokens(trimmed);
}

export function serializeSelectDataFilterValueList(list: string[]): string {
  const cleaned = list.map((item) => String(item ?? '').trim()).filter(Boolean);
  return cleaned.length ? JSON.stringify(cleaned) : '';
}

function splitCompareTokens(value: string): string[] {
  return value
    .split(/[,，]/)
    .map((part) => part.trim())
    .filter(Boolean);
}

/** 集合比较的取值：数组直接按元素拆，字符串按逗号拆（多选值拼接后的形态） */
function toCompareTokens(value: unknown): string[] {
  if (Array.isArray(value)) {
    return value.map((item) => compareScalarText(item)).filter(Boolean);
  }
  if (value !== null && typeof value === 'object') {
    const text = compareScalarText(value);
    return text ? [text] : [];
  }
  return splitCompareTokens(String(value ?? ''));
}

function matchListFilterOperator(input: {
  operator: SelectDataFilterOperator;
  sourceVal: string;
  sourceTokens: string[];
  targetTokens: string[];
}): boolean {
  const { operator, sourceVal, sourceTokens, targetTokens } = input;
  if (!targetTokens.length) return false;

  switch (operator) {
    case 'in':
      return targetTokens.includes(sourceVal.trim());
    case 'not_in':
      return !targetTokens.includes(sourceVal.trim());
    case 'contains_any':
      return sourceTokens.some((token) => targetTokens.includes(token));
    case 'contains_all':
      return targetTokens.every((token) => sourceTokens.includes(token));
    default:
      return true;
  }
}

function matchFilterOperator(input: {
  sourceVal: string;
  operator: SelectDataFilterOperator;
  targetVal: string;
  sourceType?: string;
  /** 集合语义用的原始取值；不传时按字符串逗号拆 */
  sourceRaw?: unknown;
  targetRaw?: unknown;
}): boolean {
  const { sourceVal, operator, targetVal, sourceType, sourceRaw, targetRaw } = input;

  if (operator === 'empty') return sourceVal === '';
  if (operator === 'not_empty') return sourceVal !== '';

  if (LIST_FILTER_OPERATORS.has(operator)) {
    return matchListFilterOperator({
      operator,
      sourceVal,
      sourceTokens: toCompareTokens(sourceRaw === undefined ? sourceVal : sourceRaw),
      targetTokens:
        targetRaw === undefined
          ? parseSelectDataFilterValueList(targetVal)
          : toCompareTokens(targetRaw),
    });
  }

  if (isDateTimeFilterFieldType(sourceType)) {
    return matchDateTimeFilterOperator(sourceVal, operator, targetVal);
  }

  if (isNumberFilterFieldType(sourceType) && NUMERIC_COMPARE_OPERATORS.has(operator)) {
    return matchNumberFilterOperator(sourceVal, operator, targetVal);
  }

  switch (operator) {
    case 'eq':
      return sourceVal === targetVal;
    case 'ne':
      return sourceVal !== targetVal;
    case 'contains':
      return sourceVal.includes(targetVal);
    case 'not_contains':
      return !sourceVal.includes(targetVal);
    default:
      return true;
  }
}

function matchDateTimeRangeWithRawTarget(sourceVal: string, rawTarget: unknown): boolean {
  const sourceMs = parseComparableDate(sourceVal);
  if (sourceMs === null) return false;
  const range = parseFormFieldDateRange(rawTarget);
  if (!range) return false;
  return sourceMs >= range.start && sourceMs <= range.end;
}

export type SelectDataFilterEvalContext = {
  detail: Pick<FormInstanceDetailRes, 'root_values' | 'subform_values'>;
  filters: SelectDataFilterCondition[];
  matchMode: 'all' | 'any';
  fieldById: Map<string, FormDesignerDisplayFieldItem>;
  fieldByPath: Map<string, FormDesignerDisplayFieldItem>;
  currentFormModel: Record<string, unknown>;
  dialogFieldBySchemaId: Map<string, Record<string, unknown>>;
};

function isRuntimeDialogFieldRecord(field: Record<string, unknown>): boolean {
  return typeof field.containerType === 'string';
}

/** 解析 dialog 字段对应的 model 键 */
function resolveDialogFieldModelId(field: Record<string, unknown>): string {
  if (isRuntimeDialogFieldRecord(field)) {
    return String(field.id ?? '').trim();
  }
  return String(field.key ?? field.id ?? field.schemaFieldId ?? '').trim();
}

function evaluateSelectDataFilterCondition(
  filter: SelectDataFilterCondition,
  ctx: SelectDataFilterEvalContext,
  sourceItem: FormDesignerDisplayFieldItem,
): boolean {
  const sourceRaw = extractFieldValueFromDetail(ctx.detail, sourceItem);
  if (
    isIdentityFilterFieldType(sourceItem.type) &&
    IDENTITY_COMPARE_OPERATORS.has(filter.operator)
  ) {
    return evaluateIdentityFilterCondition(filter, ctx, sourceRaw);
  }
  const sourceVal = normalizeCompareValue(sourceRaw);
  if (VALUE_LESS_OPERATORS.has(filter.operator)) {
    return matchFilterOperator({
      sourceVal,
      operator: filter.operator,
      targetVal: '',
      sourceType: sourceItem.type,
    });
  }

  if (
    filter.operator === 'range' &&
    isDateTimeFilterFieldType(sourceItem.type) &&
    filter.valueType === 'form_field' &&
    filter.targetFieldId
  ) {
    const targetField = ctx.dialogFieldBySchemaId.get(filter.targetFieldId);
    if (!targetField) return false;
    const modelId = resolveDialogFieldModelId(targetField);
    if (!modelId) return false;
    return matchDateTimeRangeWithRawTarget(sourceVal, ctx.currentFormModel[modelId]);
  }

  let targetVal = '';
  let targetRaw: unknown;
  if (filter.valueType === 'static') {
    targetVal = filter.staticValue.trim();
    if (
      filter.operator === 'range' &&
      isDateTimeFilterFieldType(sourceItem.type) &&
      !parseSelectDataStaticDateRange(targetVal)
    ) {
      return false;
    }
  } else if (filter.targetFieldId) {
    const targetField = ctx.dialogFieldBySchemaId.get(filter.targetFieldId);
    if (!targetField) return false;
    const modelId = resolveDialogFieldModelId(targetField);
    targetRaw = modelId ? ctx.currentFormModel[modelId] : undefined;
    targetVal = normalizeCompareValue(targetRaw);
    if (!targetVal) return false;
  }

  return matchFilterOperator({
    sourceVal,
    operator: filter.operator,
    targetVal,
    sourceType: sourceItem.type,
    sourceRaw,
    targetRaw,
  });
}

export function instanceMatchesSelectDataFilters(ctx: SelectDataFilterEvalContext): boolean {
  if (!ctx.filters.length) return true;

  const results = ctx.filters.map((filter) => {
    const sourceItem =
      (filter.sourceFieldId ? ctx.fieldById.get(filter.sourceFieldId) : undefined) ||
      (filter.sourceDisplayPath ? ctx.fieldByPath.get(filter.sourceDisplayPath) : undefined);
    if (!sourceItem) return true;
    return evaluateSelectDataFilterCondition(filter, ctx, sourceItem);
  });

  return ctx.matchMode === 'all' ? results.every(Boolean) : results.some(Boolean);
}

export function buildFormDisplaySnapshot(
  detail: Pick<FormInstanceDetailRes, 'root_values' | 'subform_values'>,
  formDisplayPaths: string[],
  fieldByPath: Map<string, FormDesignerDisplayFieldItem>,
): Record<string, unknown> {
  const snapshot: Record<string, unknown> = {};
  const groups = buildPreviewGroupsFromDisplayPaths(formDisplayPaths);

  for (const group of groups) {
    if (group.kind === 'root') {
      const item = fieldByPath.get(group.column.key);
      snapshot[group.column.key] = item
        ? formatSelectDataCellValue(
            extractFieldValueFromDetail(detail, item),
            item.type,
            item.specialSettings,
          )
        : '';
    } else {
      const firstColItem = fieldByPath.get(group.columns[0]?.key ?? '');
      const subformFieldId = firstColItem?.subform_field_id ?? '';
      const lines = subformFieldId ? detail.subform_values[subformFieldId] || [] : [];
      snapshot[group.label] = lines.map((line) =>
        Object.fromEntries(
          group.columns.map((col) => {
            const item = fieldByPath.get(col.key);
            const code = String(item?.code ?? col.label).trim();
            return [
              col.label,
              formatSelectDataCellValue(line[code], item?.type, item?.specialSettings),
            ];
          }),
        ),
      );
    }
  }

  return snapshot;
}

function coerceFillValue(raw: unknown, targetType: string): unknown {
  if (targetType === 'checkbox' || targetType === 'multi_select') {
    if (Array.isArray(raw)) return raw.map(String);
    const text = String(raw ?? '').trim();
    if (!text) return [];
    return text
      .split(/[,，]/)
      .map((s) => s.trim())
      .filter(Boolean);
  }
  if (targetType === 'number') {
    if (raw === '' || raw === null || raw === undefined) return '';
    const n = Number(raw);
    return Number.isFinite(n) ? n : '';
  }
  if (targetType === 'date_range') {
    return Array.isArray(raw) ? raw : [];
  }
  return raw ?? '';
}

export type SelectDataFillApplyContext = {
  detail: Pick<FormInstanceDetailRes, 'root_values' | 'subform_values'>;
  mappingRulesRaw: unknown;
  fieldById: Map<string, FormDesignerDisplayFieldItem>;
  fieldByPath: Map<string, FormDesignerDisplayFieldItem>;
  dialogFields: Array<Record<string, unknown>>;
  /** 选择数据字段自身所在的子表 key；有值时填充只落到当前行的同表列 */
  ownerSubformKey?: string | null;
};

type SubformFillTargetMeta = {
  subformKey: string;
  columnKey: string;
  columnType: string;
};

type PendingSubformFillRule = {
  sourceItem: FormDesignerDisplayFieldItem;
  target: SubformFillTargetMeta;
};

function walkDialogFieldsForFill(
  fields: Array<Record<string, unknown>>,
  visit: (field: Record<string, unknown>, parentSubform?: Record<string, unknown>) => void,
): void {
  for (const field of fields) {
    if (field.type === 'tabs' && !field.tabsNestedPlaceholder) {
      const panes = field.tabsPaneFieldsByTabId as
        | Record<string, Record<string, unknown>[]>
        | undefined;
      const tabs = field.tabsTabList as Array<{ id: string }> | undefined;
      for (const tab of tabs || []) {
        walkDialogFieldsForFill(panes?.[tab.id] || [], visit);
      }
    } else if (field.type === 'subform') {
      const cols = field.subformColumnFields as Record<string, unknown>[] | undefined;
      for (const col of cols || []) {
        visit(col, field);
      }
    } else {
      visit(field, undefined);
    }
  }
}

function resolveRuntimeSubformFillTargetMeta(
  targetFieldId: string,
  dialogFields: Array<Record<string, unknown>>,
): SubformFillTargetMeta | null {
  const id = String(targetFieldId || '').trim();
  if (!id) return null;
  const field = dialogFields.find(
    (item) => isRuntimeDialogFieldRecord(item) && String(item.id ?? '').trim() === id,
  );
  if (!field || field.containerType !== 'subform') return null;
  const subformKey = String(field.parentId ?? '').trim();
  const columnKey = String(field.id ?? '').trim();
  if (!subformKey || !columnKey) return null;
  return {
    subformKey,
    columnKey,
    columnType: String(field.type ?? ''),
  };
}

function resolveRuntimeRootFillTargetId(
  targetFieldId: string,
  dialogFields: Array<Record<string, unknown>>,
): string {
  const id = String(targetFieldId || '').trim();
  if (!id) return '';
  const field = dialogFields.find(
    (item) => isRuntimeDialogFieldRecord(item) && String(item.id ?? '').trim() === id,
  );
  if (!field || field.containerType === 'subform') return '';
  return String(field.id ?? '').trim();
}

function resolveSubformFillTargetMeta(
  targetFieldId: string,
  dialogFields: Array<Record<string, unknown>>,
): SubformFillTargetMeta | null {
  const runtimeTarget = resolveRuntimeSubformFillTargetMeta(targetFieldId, dialogFields);
  if (runtimeTarget) return runtimeTarget;

  let found: SubformFillTargetMeta | null = null;
  walkDialogFieldsForFill(dialogFields, (field, parentSubform) => {
    if (found || !parentSubform) return;
    const schemaId = String(field.schemaFieldId || '').trim();
    const key = String(field.key || '').trim();
    if (schemaId !== targetFieldId && key !== targetFieldId) return;
    const subformKey = String(parentSubform.key || '').trim();
    const columnKey = key || schemaId;
    if (!subformKey || !columnKey) return;
    found = {
      subformKey,
      columnKey,
      columnType: String(field.type || ''),
    };
  });
  return found;
}

function resolveRootFillTargetKey(
  targetFieldId: string,
  dialogFields: Array<Record<string, unknown>>,
): string {
  const runtimeTargetId = resolveRuntimeRootFillTargetId(targetFieldId, dialogFields);
  if (runtimeTargetId) return runtimeTargetId;

  let targetKey = '';
  walkDialogFieldsForFill(dialogFields, (field, parentSubform) => {
    if (targetKey || parentSubform) return;
    const schemaId = String(field.schemaFieldId || '').trim();
    const key = String(field.key || '').trim();
    if (schemaId === targetFieldId || key === targetFieldId) {
      targetKey = key || schemaId;
    }
  });
  return targetKey;
}

/**
 * 选择数据在子表行内：只认同一子表的列，写成行内 key，交由调用方合并进当前行；
 * 数据源子表字段是多行来源，落不到单行，直接忽略。
 */
function resolveRowScopedFillApplication(
  rule: SelectDataFillMappingRule,
  ctx: SelectDataFillApplyContext,
  sourceItem: FormDesignerDisplayFieldItem,
): { currentUpdate?: { key: string; value: unknown } } {
  const ownerSubformKey = String(ctx.ownerSubformKey ?? '').trim();
  if (!ownerSubformKey || sourceItem.subform_field_id) return {};
  const target = resolveSubformFillTargetMeta(rule.targetFieldId, ctx.dialogFields);
  if (!target || target.subformKey !== ownerSubformKey) return {};
  const raw = extractFieldValueFromDetail(ctx.detail, sourceItem);
  return {
    currentUpdate: {
      key: target.columnKey,
      value: coerceFillValue(raw, target.columnType || rule.sourceType || sourceItem.type || ''),
    },
  };
}

function resolveFillRuleApplication(
  rule: SelectDataFillMappingRule,
  ctx: SelectDataFillApplyContext,
): {
  currentUpdate?: { key: string; value: unknown };
  subformPending?: PendingSubformFillRule;
} {
  if (!rule.targetFieldId) return {};
  const sourceItem =
    (rule.sourceFieldId ? ctx.fieldById.get(rule.sourceFieldId) : undefined) ||
    (rule.sourceDisplayPath ? ctx.fieldByPath.get(rule.sourceDisplayPath) : undefined);
  if (!sourceItem) return {};

  if (String(ctx.ownerSubformKey ?? '').trim()) {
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
      value: coerceFillValue(raw, rule.sourceType || sourceItem.type || ''),
    },
  };
}

export function applySelectDataFillRules(ctx: SelectDataFillApplyContext): Record<string, unknown> {
  const rules = parseSelectDataFillRules(ctx.mappingRulesRaw);
  const updates: Record<string, unknown> = {};
  const pendingSubformRules: PendingSubformFillRule[] = [];

  for (const rule of rules) {
    const applied = resolveFillRuleApplication(rule, ctx);
    if (applied.currentUpdate) {
      updates[applied.currentUpdate.key] = applied.currentUpdate.value;
    }
    if (applied.subformPending) {
      pendingSubformRules.push(applied.subformPending);
    }
  }

  const grouped = new Map<string, PendingSubformFillRule[]>();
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
        const row: Record<string, unknown> = {};
        for (const item of group) {
          const sourceCode = String(item.sourceItem.code ?? '').trim();
          if (sourceCode) {
            row[item.target.columnKey] = coerceFillValue(
              line[sourceCode],
              item.target.columnType || item.sourceItem.type || '',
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

export type SelectDataFillApplyDetailsContext = Omit<SelectDataFillApplyContext, 'detail'> & {
  details: Array<Pick<FormInstanceDetailRes, 'root_values' | 'subform_values'>>;
};

/** 单选走原逻辑；多选按条 apply 后 merge，不改变 storedValue / model 结构。 */
export function applySelectDataFillRulesFromDetails(
  ctx: SelectDataFillApplyDetailsContext,
): Record<string, unknown> {
  const { details, ...rest } = ctx;
  if (!details.length) return {};
  if (details.length === 1) {
    return applySelectDataFillRules({ ...rest, detail: details[0]! });
  }

  let merged: Record<string, unknown> = {};
  for (const detail of details) {
    const part = applySelectDataFillRules({ ...rest, detail });
    merged = mergeSelectDataFillUpdates(merged, part);
  }
  return merged;
}

export function buildSelectDataStoredValue(
  detail: FormInstanceDetailRes,
  formDisplayPaths: string[],
  fieldByPath: Map<string, FormDesignerDisplayFieldItem>,
): SelectDataStoredValue {
  return {
    mongoInstanceId: detail.mongo_instance_id,
    indexId: detail.index_id,
    definitionId: detail.definition_id,
    displaySnapshot: buildFormDisplaySnapshot(detail, formDisplayPaths, fieldByPath),
  };
}

export function pickerNeedsSubformDetail(groups: SelectDataPickerTableGroup[]): boolean {
  return groups.some((group) => group.kind === 'subform');
}

export function readSelectDataSpecialSettings(
  specialSettings: Record<string, unknown> | undefined,
): {
  sourceSystemId: number | null;
  sourceColumnId: number | null;
  sourceDefinitionId: number | null;
  selectedDisplayFields: string[];
  formDisplayFields: string[];
  filterMatchMode: 'all' | 'any';
  filters: SelectDataFilterCondition[];
  mappingRules: SelectDataFillMappingRule[];
  allowMultiple: boolean;
  processConfigured: boolean;
  sortField: string;
  sortOrder: SelectDataSortOrder;
} {
  const ss = specialSettings || {};
  const toInt = (v: unknown): number | null => {
    const n = Number(v);
    return Number.isFinite(n) && n > 0 ? n : null;
  };
  const selectedDisplayFields = Array.isArray(ss.selectedDisplayFields)
    ? (ss.selectedDisplayFields as string[]).filter((v) => String(v).trim())
    : [];
  const formDisplayFields = Array.isArray(ss.formDisplayFields)
    ? (ss.formDisplayFields as string[]).filter((v) => String(v).trim())
    : formDisplayFieldsFromLegacy(ss);

  return {
    sourceSystemId: toInt(ss.sourceSystemId ?? ss.source_system_id),
    sourceColumnId: toInt(ss.sourceColumnId ?? ss.source_column_id),
    sourceDefinitionId: toInt(ss.sourceDefinitionId ?? ss.source_definition_id),
    selectedDisplayFields,
    formDisplayFields,
    filterMatchMode: String(ss.filterMatchMode ?? 'all') === 'any' ? 'any' : 'all',
    filters: parseSelectDataFilterConditions(ss.filters),
    mappingRules: parseSelectDataFillRules(ss.mappingRules),
    allowMultiple: ss.allowMultiple === true,
    processConfigured: ss.processConfigured === true,
    sortField: String(ss.sortField ?? '').trim(),
    sortOrder: normalizeSelectDataSortOrder(ss.sortOrder),
  };
}

/**
 * 取数器的服务端查询入参。字段键与后端约定：
 * 主表列用字段 code，子表列用 {容器段}.{列 code}（容器段取自 display_path 的第一段）。
 */
export type SelectDataServerQuery = {
  field_ids: string[];
  field_types: Record<string, string>;
  /** 关键词搜索的主表列。子表列不列在这里，服务端按 subform_specs 一并搜索 */
  keyword_field_ids: string[];
  subform_specs: Array<{
    container_code: string;
    container_field_id: string;
    value_keys: string[];
  }>;
  sort_field: string;
  sort_order: SelectDataSortOrder;
  filters: Array<{ fieldId: string; operator: SelectDataFilterOperator; value: string[] }>;
  filter_match_mode: 'all' | 'any';
};

/** 过滤条件已经注定无解（如引用的当前表单字段还没填）时不必发请求，直接空列表 */
export type SelectDataServerQueryPlan =
  | { kind: 'query'; query: SelectDataServerQuery }
  | { kind: 'empty' };

/** 单条条件的下推结果：拿到条件 / 恒不成立 / 恒成立（无法定位源字段，与客户端一致地不参与过滤） */
type FilterPushdown =
  | {
      kind: 'filter';
      filter: { fieldId: string; operator: SelectDataFilterOperator; value: string[] };
      sourceItem: FormDesignerDisplayFieldItem;
    }
  | { kind: 'never' }
  | { kind: 'always' };

/** 服务端按这个类型决定数值、日期、身份还是字符串比较 */
function serverFieldType(type: unknown): string {
  if (isNumberFilterFieldType(type)) return 'number';
  if (isDateTimeFilterFieldType(type)) return 'date_time';
  if (isIdentityFilterFieldType(type)) {
    const normalized = normalizeFilterFieldType(type);
    return normalized === 'member_picker' || normalized === 'member_multi'
      ? 'member'
      : 'department';
  }
  return 'text';
}

/** 子表列的容器段：display_path 形如 {容器段}.{列 code} */
function containerCodeOf(item: FormDesignerDisplayFieldItem): string {
  return String(item.display_path ?? '')
    .split('.')[0]
    .trim();
}

function serverFieldKey(item: FormDesignerDisplayFieldItem): string {
  // 与 extractFieldValueFromDetail 同源：root_values / 子表行都以 code 为键，field_id 仅作兜底
  const key = String(item.code ?? '').trim() || String(item.field_id ?? '').trim();
  if (!key) return '';
  if (!item.subform_field_id) return key;
  const containerCode = containerCodeOf(item);
  return containerCode ? `${containerCode}.${key}` : '';
}

function readFormFieldRaw(
  targetFieldId: string,
  dialogFieldBySchemaId: Map<string, Record<string, unknown>>,
  currentFormModel: Record<string, unknown>,
): { found: boolean; raw: unknown } {
  const targetField = dialogFieldBySchemaId.get(targetFieldId);
  if (!targetField) return { found: false, raw: undefined };
  const modelId = resolveDialogFieldModelId(targetField);
  if (!modelId) return { found: false, raw: undefined };
  return { found: true, raw: currentFormModel[modelId] };
}

/**
 * 过滤条件实际引用的「当前表单字段」取值（按条件顺序）。
 * 运行态据此判断是否需要重新查询：表单其它字段变化不影响查询结果。
 */
export function collectSelectDataFilterFormFieldValues(
  filters: SelectDataFilterCondition[],
  dialogFieldBySchemaId: Map<string, Record<string, unknown>>,
  currentFormModel: Record<string, unknown>,
): unknown[] {
  return filters
    .filter((filter) => filter.valueType === 'form_field' && filter.targetFieldId)
    .map(
      (filter) =>
        readFormFieldRaw(filter.targetFieldId, dialogFieldBySchemaId, currentFormModel).raw,
    );
}

/** 固定值右值。返回 null 表示条件恒不成立 */
function resolveStaticFilterValues(
  filter: SelectDataFilterCondition,
  sourceItem: FormDesignerDisplayFieldItem,
): string[] | null {
  const staticValue = filter.staticValue.trim();

  if (filter.operator === 'range') {
    // 数字区间与日期区间存的都是两槽位形态（JSON 数组或逗号分隔）
    const [start, end] = parseSelectDataFilterNumberRangeSlots(staticValue);
    if (!start && !end) return null;
    // 日期区间必须两端齐全，与客户端 parseSelectDataStaticDateRange 的要求一致
    if (isDateTimeFilterFieldType(sourceItem.type) && (!start || !end)) return null;
    return [start, end];
  }

  if (LIST_FILTER_OPERATORS.has(filter.operator)) {
    const list = parseSelectDataFilterValueList(staticValue);
    // 客户端 matchListFilterOperator 在右值为空时直接返回 false
    return list.length ? list : null;
  }

  return [staticValue];
}

/** 引用当前表单字段的右值，就地解析成字面值。返回 null 表示条件恒不成立 */
function resolveFormFieldFilterValues(
  filter: SelectDataFilterCondition,
  ctx: {
    currentFormModel: Record<string, unknown>;
    dialogFieldBySchemaId: Map<string, Record<string, unknown>>;
  },
  sourceType: unknown,
): string[] | null {
  if (!filter.targetFieldId) return null;
  const { found, raw } = readFormFieldRaw(
    filter.targetFieldId,
    ctx.dialogFieldBySchemaId,
    ctx.currentFormModel,
  );
  if (!found) return null;

  if (isIdentityFilterFieldType(sourceType)) {
    const tokens = identityCriteriaTokens(raw);
    return tokens.length ? tokens : null;
  }

  if (filter.operator === 'range') {
    // 引用当前表单的日期区间字段：值形如 [start, end]
    const range = Array.isArray(raw)
      ? raw
      : parseSelectDataFilterNumberRangeSlots(String(raw ?? ''));
    const start = String(range[0] ?? '').trim();
    const end = String(range[1] ?? '').trim();
    return start && end ? [start, end] : null;
  }

  if (LIST_FILTER_OPERATORS.has(filter.operator)) {
    const tokens = toCompareTokens(raw);
    return tokens.length ? tokens : null;
  }

  const targetVal = normalizeCompareValue(raw);
  // 客户端在右值取不到内容时返回 false，不能退化成「不过滤」，否则会放出本该被过滤掉的记录
  return targetVal ? [targetVal] : null;
}

/**
 * 解析条件右值。返回 null 表示这条条件恒不成立，与客户端求值的 return false 一一对应。
 */
function resolveServerFilterValues(
  filter: SelectDataFilterCondition,
  sourceItem: FormDesignerDisplayFieldItem,
  ctx: {
    currentFormModel: Record<string, unknown>;
    dialogFieldBySchemaId: Map<string, Record<string, unknown>>;
  },
): string[] | null {
  if (VALUE_LESS_OPERATORS.has(filter.operator)) return [];

  return filter.valueType === 'static'
    ? resolveStaticFilterValues(filter, sourceItem)
    : resolveFormFieldFilterValues(filter, ctx, sourceItem.type);
}

function pushDownFilter(
  filter: SelectDataFilterCondition,
  ctx: {
    fieldById: Map<string, FormDesignerDisplayFieldItem>;
    fieldByPath: Map<string, FormDesignerDisplayFieldItem>;
    currentFormModel: Record<string, unknown>;
    dialogFieldBySchemaId: Map<string, Record<string, unknown>>;
  },
): FilterPushdown {
  const sourceItem =
    ctx.fieldById.get(filter.sourceFieldId) ??
    (filter.sourceDisplayPath ? ctx.fieldByPath.get(filter.sourceDisplayPath) : undefined);
  // 与 instanceMatchesSelectDataFilters 一致：定位不到源字段就不参与过滤
  if (!sourceItem) return { kind: 'always' };

  const fieldId = serverFieldKey(sourceItem);
  if (!fieldId) return { kind: 'always' };

  const value = resolveServerFilterValues(filter, sourceItem, ctx);
  if (value === null) return { kind: 'never' };

  return {
    kind: 'filter',
    filter: { fieldId, operator: filter.operator, value },
    sourceItem,
  };
}

/** 把子表列并入容器声明：条件可能引用未展示的子表列，服务端要靠这个定位 */
function mergeSubformSpec(
  specs: SelectDataServerQuery['subform_specs'],
  item: FormDesignerDisplayFieldItem,
): void {
  const containerCode = containerCodeOf(item);
  const code = String(item.code ?? '').trim();
  if (!containerCode || !code || !item.subform_field_id) return;

  const existing = specs.find((spec) => spec.container_code === containerCode);
  if (!existing) {
    specs.push({
      container_code: containerCode,
      container_field_id: item.subform_field_id,
      value_keys: [code],
    });
    return;
  }
  if (!existing.value_keys.includes(code)) {
    existing.value_keys.push(code);
  }
}

type DisplayColumnMeta = {
  fieldIds: string[];
  keywordFieldIds: string[];
  fieldTypes: Record<string, string>;
  subformSpecs: SelectDataServerQuery['subform_specs'];
};

/** 显示列 → 主表字段列表、关键词搜索列与子表容器声明 */
function collectDisplayColumnMeta(groups: SelectDataPickerTableGroup[]): DisplayColumnMeta {
  const meta: DisplayColumnMeta = {
    fieldIds: [],
    keywordFieldIds: [],
    fieldTypes: {},
    subformSpecs: [],
  };

  for (const group of groups) {
    if (group.kind === 'root') {
      const key = serverFieldKey(group.column.fieldItem);
      if (key) {
        meta.fieldIds.push(key);
        meta.keywordFieldIds.push(key);
        meta.fieldTypes[key] = serverFieldType(group.column.fieldItem.type);
      }
    } else {
      const firstColumn = group.columns[0];
      const containerCode = firstColumn ? containerCodeOf(firstColumn.fieldItem) : '';
      const namedColumns = group.columns.filter(
        (column) => String(column.fieldItem.code ?? '').trim() !== '',
      );
      if (containerCode && namedColumns.length) {
        for (const column of namedColumns) {
          const code = String(column.fieldItem.code).trim();
          meta.fieldTypes[`${containerCode}.${code}`] = serverFieldType(column.fieldItem.type);
        }
        meta.subformSpecs.push({
          container_code: containerCode,
          container_field_id: group.subformFieldId,
          value_keys: namedColumns.map((column) => String(column.fieldItem.code).trim()),
        });
      }
    }
  }

  return meta;
}

/**
 * 逐条下推过滤条件，并记录「有恒真分支」「有恒假分支」，交由调用方按匹配模式定夺。
 */
function collectPushedFilters(
  ctx: Parameters<typeof buildSelectDataServerQuery>[0],
  meta: DisplayColumnMeta,
): { pushed: SelectDataServerQuery['filters']; hasAlwaysTrue: boolean; hasNever: boolean } {
  const pushed: SelectDataServerQuery['filters'] = [];
  let hasAlwaysTrue = false;
  let hasNever = false;

  for (const filter of ctx.filters) {
    const result = pushDownFilter(filter, ctx);
    if (result.kind === 'always') {
      hasAlwaysTrue = true;
    } else if (result.kind === 'never') {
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

/**
 * 把设计器配置的过滤条件、排序与显示列翻译成服务端查询入参。
 *
 * 右值里引用当前表单字段的部分在这里就地解析成字面值，服务端不需要知道当前表单的存在。
 */
export function buildSelectDataServerQuery(ctx: {
  groups: SelectDataPickerTableGroup[];
  filters: SelectDataFilterCondition[];
  filterMatchMode: 'all' | 'any';
  sortField: string;
  sortOrder: SelectDataSortOrder;
  fieldById: Map<string, FormDesignerDisplayFieldItem>;
  fieldByPath: Map<string, FormDesignerDisplayFieldItem>;
  currentFormModel: Record<string, unknown>;
  dialogFieldBySchemaId: Map<string, Record<string, unknown>>;
}): SelectDataServerQueryPlan {
  const meta = collectDisplayColumnMeta(ctx.groups);
  const { pushed, hasAlwaysTrue, hasNever } = collectPushedFilters(ctx, meta);

  if (ctx.filterMatchMode === 'all') {
    // 且：任一条恒不成立即整体无解
    if (hasNever) return { kind: 'empty' };
  } else if (hasAlwaysTrue) {
    // 或：存在恒成立的分支则整体恒真，不下推任何过滤
    pushed.length = 0;
  } else if (!pushed.length && hasNever) {
    // 或：所有分支都恒假
    return { kind: 'empty' };
  }

  const sortItem = ctx.sortField ? ctx.fieldByPath.get(ctx.sortField) : undefined;
  // 排序只支持主表列，与设计器里可选排序字段的范围一致
  const sortField =
    sortItem && !sortItem.subform_field_id && !sortItem.is_subform_container
      ? serverFieldKey(sortItem)
      : '';
  if (sortField && sortItem) {
    meta.fieldTypes[sortField] = serverFieldType(sortItem.type);
  }

  return {
    kind: 'query',
    query: {
      field_ids: Array.from(new Set(meta.fieldIds)),
      field_types: meta.fieldTypes,
      keyword_field_ids: Array.from(new Set(meta.keywordFieldIds)),
      subform_specs: meta.subformSpecs,
      sort_field: sortField,
      sort_order: ctx.sortOrder,
      filters: pushed,
      filter_match_mode: ctx.filterMatchMode,
    },
  };
}

/**
 * 关联取数的服务端查询：按同一套过滤条件取最近创建的一条。
 * 源表数据多、最近一页里找不到时用，规则与「选择数据」一致。
 */
export function buildLinkageServerQuery(
  ctx: Omit<
    Parameters<typeof buildSelectDataServerQuery>[0],
    'groups' | 'sortField' | 'sortOrder'
  > & { sourceItem: FormDesignerDisplayFieldItem },
): SelectDataServerQueryPlan {
  const { sourceItem, ...rest } = ctx;
  const label = String(sourceItem.label ?? '');
  const column = { key: serverFieldKey(sourceItem), label, fieldItem: sourceItem };
  const subformFieldId = sourceItem.subform_field_id;
  return buildSelectDataServerQuery({
    ...rest,
    groups: [
      subformFieldId
        ? { kind: 'subform', label, subformFieldId, columns: [column] }
        : { kind: 'root', column },
    ],
    // 不指定排序字段时，服务端按创建先后倒序
    sortField: '',
    sortOrder: 'desc',
  });
}

export type SelectDataSortOrder = 'asc' | 'desc';

export function normalizeSelectDataSortOrder(raw: unknown): SelectDataSortOrder {
  return String(raw ?? '').trim() === 'desc' ? 'desc' : 'asc';
}

function resolveSortFieldItem(
  sortFieldPath: string,
  fieldByPath: Map<string, FormDesignerDisplayFieldItem>,
): FormDesignerDisplayFieldItem | null {
  const path = sortFieldPath.trim();
  return path ? (fieldByPath.get(path) ?? null) : null;
}

function compareSortValues(a: string, b: string, order: SelectDataSortOrder): number {
  // 空值恒排最后，不随升降序翻转：否则选降序时头几屏全是空行
  if (!a && !b) return 0;
  if (!a) return 1;
  if (!b) return -1;

  const na = Number(a);
  const nb = Number(b);
  const result =
    Number.isFinite(na) && Number.isFinite(nb)
      ? na - nb
      : a.localeCompare(b, 'zh-CN', { numeric: true });
  return order === 'desc' ? -result : result;
}

function buildRecordSortComparator<
  T extends Pick<FormInstanceDetailRes, 'root_values' | 'subform_values'>,
>(item: FormDesignerDisplayFieldItem, order: SelectDataSortOrder): (a: T, b: T) => number {
  return (a, b) =>
    compareSortValues(
      normalizeCompareValue(extractFieldValueFromDetail(a, item)),
      normalizeCompareValue(extractFieldValueFromDetail(b, item)),
      order,
    );
}

/** 查询组件：按配置的 display_path 升序排列实例列表（多条模式，暂无方向配置） */
export function sortQueryInstanceDetails(
  records: FormInstanceDetailRes[],
  sortFieldPath: string,
  fieldByPath: Map<string, FormDesignerDisplayFieldItem>,
): FormInstanceDetailRes[] {
  if (records.length <= 1) return records;
  const item = resolveSortFieldItem(sortFieldPath, fieldByPath);
  if (!item) return records;

  return [...records].sort(buildRecordSortComparator(item, 'asc'));
}

function formDisplayFieldsFromLegacy(ss: Record<string, unknown>): string[] {
  const text = String(ss.displayFieldsText ?? '').trim();
  if (!text) return [];
  return text
    .split('\n')
    .map((line) => line.trim())
    .filter(Boolean);
}

export function filterPickerRowsByKeyword(
  rows: Array<{ cells: Record<string, string> }>,
  keyword: string,
): Array<{ cells: Record<string, string> }> {
  const kw = keyword.trim();
  if (!kw) return rows;
  return rows.filter((row) => Object.values(row.cells).some((value) => String(value).includes(kw)));
}

export function pickerTableHasSubformRows(groups: SelectDataPickerTableGroup[]): boolean {
  return groups.some((group) => group.kind === 'subform');
}
