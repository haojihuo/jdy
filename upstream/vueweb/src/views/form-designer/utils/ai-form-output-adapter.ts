import type { FieldSchemaItem, FormSchemaPayload } from '../types/ai-schema';
import {
  FIELD_CATALOG,
  FIELD_TYPE_LABEL_MAP,
  type FieldSpan,
  type FieldType,
  type LayoutMode,
  newFieldId,
} from '../types/schema';
import {
  SELECT_DATA_DATE_TIME_FILTER_OPERATORS,
  SELECT_DATA_TEXT_FILTER_OPERATORS,
  type SelectDataFilterOperator,
} from './select-data-runtime-utils';
import { createSelectDataFillRuleId, normalizeSelectDataFillRule } from './select-data-fill-utils';
import { DATE_TYPE_SELECT_OPTIONS, getDateRangeDefaultPlaceholder } from './date-display';

export const AI_FORM_OUTPUT_PROTOCOL_V1 = 'ai_form_output_v1' as const;

export type AiFormOutputApplyMode = 'immediate' | 'suggest' | 'dry_run' | 'preview';

export type V1ApplyDisposition = 'immediate' | 'suggest' | 'preview_only' | 'noop';

export type AiResponseProtocol = 'legacy' | 'dual' | 'v1';

/** Phase 2.1：AI 字段 properties 白名单（未知键忽略） */
const AI_FIELD_PROPERTY_KEYS = ['label', 'required', 'description', 'readonly', 'visible'] as const;

/** Phase 2.1：specialSettings 白名单（未知键忽略；options 单独校验转换） */
const AI_SPECIAL_SETTINGS_KEYS = ['placeholder'] as const;

type AiSpecialSettingsKey = (typeof AI_SPECIAL_SETTINGS_KEYS)[number];

/** Phase 2.3：允许配置 options 的选择类组件 */
const CHOICE_FIELD_TYPES = new Set<FieldType>(['select', 'radio', 'checkbox', 'multi_select']);

/** Phase 2.5：第一阶段仅 number 支持公式 */
const FORMULA_CAPABLE_FIELD_TYPES = new Set<FieldType>(['number']);

export interface AiFormFormulaInput {
  expression?: unknown;
}

/** Phase 2.6：选择数据 AI 输入（映射至 specialSettings 已有字段） */
export interface AiSelectDataSourceInput {
  name?: unknown;
  systemId?: unknown;
  columnId?: unknown;
  definitionId?: unknown;
  system_id?: unknown;
  column_id?: unknown;
  definition_id?: unknown;
}

export interface AiSelectDataInput {
  dataSource?: AiSelectDataSourceInput | unknown;
  buttonText?: unknown;
  placeholder?: unknown;
  allowMultiple?: unknown;
  selectedDisplayFields?: unknown;
  selectedDisplayFieldIds?: unknown;
  formDisplayFields?: unknown;
  formDisplayFieldIds?: unknown;
  formDisplayConfigured?: unknown;
  filterMatchMode?: unknown;
  filters?: unknown;
  mappingRules?: unknown;
  sortField?: unknown;
  processConfigured?: unknown;
  allowCreateSourceData?: unknown;
  quickFilter?: unknown;
}

/** Phase 2.7：查询 AI 输入（映射至 query.specialSettings 已有字段） */
export interface AiQueryDataInput {
  dataSource?: AiSelectDataSourceInput | unknown;
  showTitle?: unknown;
  placeholder?: unknown;
  allowMultiple?: unknown;
  /** AI 别名 → selectedDisplayFields */
  displayFields?: unknown;
  selectedDisplayFields?: unknown;
  selectedDisplayFieldIds?: unknown;
  filterMatchMode?: unknown;
  filters?: unknown;
  /** AI 别名 → sortField */
  sort?: unknown;
  sortField?: unknown;
  processConfigured?: unknown;
  allowCreateSourceData?: unknown;
  quickFilter?: unknown;
}

/** Phase 2.8：日期范围 AI 输入 */
export interface AiDateRangeInput {
  format?: unknown;
  startPlaceholder?: unknown;
  endPlaceholder?: unknown;
}

/** Phase 2.8：成员/部门多选配置 */
export interface AiOrgPickerConfigInput {
  multiple?: unknown;
}

/** Phase 2.9.1：流水号 AI 输入 */
export interface AiSerialConfigInput {
  rules?: unknown;
}

/** Phase 2.9.2：附件 AI 输入 */
export interface AiAttachmentConfigInput {
  buttonText?: unknown;
  placeholder?: unknown;
  maxCount?: unknown;
  maxSize?: unknown;
  accept?: unknown;
}

/** Phase 2.9.3：图片上传 AI 输入 */
export interface AiImageConfigInput {
  buttonText?: unknown;
  placeholder?: unknown;
  maxCount?: unknown;
  maxSize?: unknown;
  accept?: unknown;
  displayMode?: unknown;
  recognition?: unknown;
}

/** Phase 2.9.4：多标签页 AI 输入 */
export interface AiTabInput {
  title?: unknown;
  children?: unknown;
}

/** Phase 2.9.5：富文本 AI 输入 */
export interface AiRichTextConfigInput {
  placeholder?: unknown;
  defaultContent?: unknown;
  height?: unknown;
}

export interface NormalizedAiTab {
  id: string;
  label: string;
  children: AiFormFieldInput[];
}

export interface AiFormFieldPropertiesInput {
  label?: string;
  required?: boolean;
  readonly?: boolean;
  visible?: boolean;
  description?: string;
}

export interface AiFormFieldInput {
  ref?: string;
  label?: string;
  type: string;
  /** Phase 2.1：基础属性可置于 properties；与顶层同名字段合并，properties 优先 */
  properties?: AiFormFieldPropertiesInput;
  required?: boolean;
  readonly?: boolean;
  visible?: boolean;
  description?: string;
  /** Phase 2.3：选择类组件选项（字符串数组或 { label, value } 对象数组） */
  options?: unknown;
  /** Phase 2.4：仅 subform 有效；嵌套子字段 */
  children?: unknown;
  /** Phase 2.5：公式配置（仅 number 有效） */
  formula?: AiFormFormulaInput | unknown;
  /** Phase 2.6：选择数据配置（仅 select_data 有效） */
  selectData?: AiSelectDataInput | unknown;
  /** Phase 2.7：查询配置（仅 query 有效） */
  queryData?: AiQueryDataInput | unknown;
  /** Phase 2.8：日期范围配置（仅 date_range 有效） */
  dateRange?: AiDateRangeInput | unknown;
  /** Phase 2.8：成员选择配置（member_picker / member_multi） */
  memberConfig?: AiOrgPickerConfigInput | unknown;
  /** Phase 2.8：部门选择配置（department_picker / department_multi） */
  departmentConfig?: AiOrgPickerConfigInput | unknown;
  /** Phase 2.9.1：流水号配置（仅 serial_number 有效） */
  serialConfig?: AiSerialConfigInput | unknown;
  /** Phase 2.9.2：附件配置（仅 attachment 有效） */
  attachmentConfig?: AiAttachmentConfigInput | unknown;
  /** Phase 2.9.3：图片上传配置（仅 image_upload 有效） */
  imageConfig?: AiImageConfigInput | unknown;
  /** Phase 2.9.4：多标签页配置（仅 tabs 有效） */
  tabs?: AiTabInput[] | unknown;
  /** Phase 2.9.5：富文本配置（仅 rich_text 有效） */
  richTextConfig?: AiRichTextConfigInput | unknown;
  layoutSpan?: string | null;
  subformWidth?: string | null;
  tabRef?: string | null;
  specialSettings?: Record<string, unknown>;
  parentRef?: string | null;
  order?: number;
}

export interface AiFormOutputInput {
  title?: string;
  description?: string;
  layoutMode?: string;
  form?: {
    title?: string;
    layoutMode?: string;
  };
  fields?: AiFormFieldInput[];
}

const VALID_FIELD_TYPES = new Set<FieldType>(FIELD_CATALOG.map((item) => item.type));

const FULL_WIDTH_FIELD_TYPES = new Set<FieldType>(['subform', 'tabs', 'divider']);

const LAYOUT_MODES = new Set<LayoutMode>(['single', 'double', 'triple', 'quad']);

const FIELD_SPAN_VALUES = new Set<FieldSpan>(['1/4', '1/3', '1/2', '2/3', '3/4', 'full']);

const QUERY_FILTER_OPERATORS = new Set<SelectDataFilterOperator>([
  ...SELECT_DATA_TEXT_FILTER_OPERATORS,
  ...SELECT_DATA_DATE_TIME_FILTER_OPERATORS,
]);

const ALLOWED_DATE_RANGE_FORMATS = new Set(DATE_TYPE_SELECT_OPTIONS.map((item) => item.value));

/** AI dateRange.format 别名 → specialSettings.format（与 date-display 一致） */
const AI_DATE_RANGE_FORMAT_ALIASES: Record<string, string> = {
  date: 'YYYY-MM-DD',
  month: 'YYYY-MM',
  datetime: 'YYYY-MM-DD HH:mm',
  'date-time': 'YYYY-MM-DD HH:mm',
  time: 'YYYY-MM-DD HH:mm',
  'datetime-second': 'YYYY-MM-DD HH:mm:ss',
  'date-time-second': 'YYYY-MM-DD HH:mm:ss',
};

const SERIAL_DATE_PRESETS = new Set(['yyyy', 'yyyyMM', 'yyyyMMdd']);
const SERIAL_RESET_CYCLES = new Set(['none', 'day', 'month', 'year']);
const IMAGE_DISPLAY_MODES = new Set(['card', 'list']);

export class AiFormOutputAdaptError extends Error {
  constructor(message: string) {
    super(message);
    this.name = 'AiFormOutputAdaptError';
  }
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return value !== null && typeof value === 'object';
}

function readTrimmedString(value: unknown): string {
  return String(value ?? '').trim();
}

function assertValidFieldType(type: string, ref: string): FieldType {
  const normalized = readTrimmedString(type).toLowerCase();
  if (!normalized) {
    throw new AiFormOutputAdaptError(`字段 ${ref || '(unknown)'} 缺少 type`);
  }
  if (!VALID_FIELD_TYPES.has(normalized as FieldType)) {
    throw new AiFormOutputAdaptError(`字段 ${ref} 的 type "${type}" 不是合法平台组件类型`);
  }
  return normalized as FieldType;
}

function normalizeLayoutSpan(type: FieldType, rawSpan: unknown): FieldSpan {
  if (FULL_WIDTH_FIELD_TYPES.has(type)) return 'full';
  const span = readTrimmedString(rawSpan);
  if (span === '1/1') return 'full';
  if (FIELD_SPAN_VALUES.has(span as FieldSpan)) return span as FieldSpan;
  const catalogDefault = FIELD_CATALOG.find((item) => item.type === type)?.span;
  return catalogDefault || '1/3';
}

function normalizeLayoutMode(raw: unknown): LayoutMode {
  const normalized = readTrimmedString(raw).toLowerCase() as LayoutMode;
  if (LAYOUT_MODES.has(normalized)) return normalized;
  return 'triple';
}

function readSubformWidth(raw: unknown): 'half' | 'standard' | 'double' {
  const value = readTrimmedString(raw);
  if (value === 'half' || value === 'double') return value;
  return 'standard';
}

function pickWhitelistedKeys(
  raw: Record<string, unknown>,
  keys: readonly string[],
): Record<string, unknown> {
  const picked: Record<string, unknown> = {};
  for (const key of keys) {
    if (Object.hasOwn(raw, key)) {
      picked[key] = raw[key];
    }
  }
  return picked;
}

interface ResolvedFieldAttributes {
  label: string;
  required: boolean;
  readonly: boolean;
  visible: boolean;
  description: string;
}

/** 合并旧协议顶层字段与新协议 properties；仅保留白名单键，properties 覆盖顶层 */
function resolveFieldAttributes(
  field: AiFormFieldInput,
  fallbackLabel: string,
): ResolvedFieldAttributes {
  const topLevel = pickWhitelistedKeys(
    {
      label: field.label,
      required: field.required,
      description: field.description,
      readonly: field.readonly,
      visible: field.visible,
    },
    AI_FIELD_PROPERTY_KEYS,
  );
  const fromProperties = isRecord(field.properties)
    ? pickWhitelistedKeys(field.properties, AI_FIELD_PROPERTY_KEYS)
    : {};
  const merged = { ...topLevel, ...fromProperties };

  const label = readTrimmedString(merged.label) || fallbackLabel;
  return {
    label,
    required: merged.required === true,
    readonly: merged.readonly === true,
    visible: merged.visible !== false,
    description: readTrimmedString(merged.description),
  };
}

/**
 * Phase 2.3：options 格式校验与转换。
 * - 字符串数组 → { label, value } 均为字符串
 * - 对象数组 → 保留 label/value，缺 value 时用 label
 * - 非数组、空数组、非法项过滤后为空 → 不写入 Schema
 */
export function normalizeChoiceOptions(raw: unknown): ChoiceOptionItem[] | undefined {
  if (!Array.isArray(raw)) return undefined;

  const result: ChoiceOptionItem[] = [];
  for (const item of raw) {
    if (typeof item === 'string') {
      const label = readTrimmedString(item);
      if (label) result.push({ label, value: label });
    } else if (isRecord(item)) {
      const label = readTrimmedString(item.label);
      if (label) {
        const value = readTrimmedString(item.value) || label;
        result.push({ label, value });
      }
    }
  }

  return result.length > 0 ? result : undefined;
}

function resolveRawChoiceOptions(field: AiFormFieldInput): unknown {
  if (field.options !== undefined) return field.options;
  if (isRecord(field.specialSettings) && field.specialSettings.options !== undefined) {
    return field.specialSettings.options;
  }
  return undefined;
}

function resolveRawFormula(field: AiFormFieldInput): unknown {
  if (field.formula !== undefined) return field.formula;
  return undefined;
}

/**
 * Phase 2.5：formula.expression 字符串校验。
 * - 必须为 { expression: string } 且非空
 * - formula 为字符串、expression 为非字符串 → 忽略
 */
export function normalizeFormulaText(raw: unknown): string | undefined {
  if (!isRecord(raw)) return undefined;
  if (typeof raw.expression !== 'string') return undefined;
  const text = raw.expression.trim();
  return text || undefined;
}

function readPositiveInt(value: unknown): number | undefined {
  const n = Number(value);
  if (!Number.isFinite(n) || n <= 0) return undefined;
  return Math.trunc(n);
}

function normalizeStringArray(raw: unknown): string[] | undefined {
  if (!Array.isArray(raw)) return undefined;
  const result = raw.map((item) => readTrimmedString(item)).filter(Boolean);
  return result.length > 0 ? result : undefined;
}

function normalizeSelectDataMappingRules(raw: unknown): Record<string, unknown>[] | undefined {
  if (!Array.isArray(raw)) return undefined;
  const result: Record<string, unknown>[] = [];
  for (const item of raw) {
    const normalized = normalizeSelectDataFillRule(item);
    if (normalized) result.push({ ...normalized });
  }
  return result.length > 0 ? result : undefined;
}

function createQueryFilterId(): string {
  return `filter_${Date.now()}_${Math.random().toString(36).slice(2, 8)}`;
}

function normalizeDataSourceSettings(ds: unknown): {
  settings: Record<string, unknown>;
  hasAny: boolean;
} {
  const settings: Record<string, unknown> = {};
  let hasAny = false;
  if (!isRecord(ds)) return { settings, hasAny };

  if (typeof ds.name === 'string') {
    const name = ds.name.trim();
    if (name) {
      settings.sourceFormName = name;
      hasAny = true;
    }
  }
  const systemId = readPositiveInt(ds.systemId ?? ds.system_id);
  if (systemId !== undefined) {
    settings.sourceSystemId = systemId;
    hasAny = true;
  }
  const columnId = readPositiveInt(ds.columnId ?? ds.column_id);
  if (columnId !== undefined) {
    settings.sourceColumnId = columnId;
    hasAny = true;
  }
  const definitionId = readPositiveInt(ds.definitionId ?? ds.definition_id);
  if (definitionId !== undefined) {
    settings.sourceDefinitionId = definitionId;
    hasAny = true;
  }

  return { settings, hasAny };
}

function normalizeQueryFilterCondition(raw: unknown): Record<string, unknown> | null {
  if (!isRecord(raw)) return null;

  const sourceFieldId = readTrimmedString(raw.sourceFieldId ?? raw.source_field_id);
  const sourceDisplayPath = readTrimmedString(
    raw.sourceDisplayPath ?? raw.source_display_path ?? raw.sourceField ?? raw.source_field,
  );
  if (!sourceFieldId && !sourceDisplayPath) return null;

  const operatorRaw = readTrimmedString(raw.operator) || 'eq';
  if (!QUERY_FILTER_OPERATORS.has(operatorRaw as SelectDataFilterOperator)) return null;

  const valueTypeRaw = readTrimmedString(raw.valueType ?? raw.value_type);
  const valueType = valueTypeRaw === 'static' ? 'static' : 'form_field';

  return {
    id: readTrimmedString(raw.id) || createQueryFilterId(),
    sourceFieldId,
    sourceDisplayPath,
    operator: operatorRaw,
    valueType,
    targetFieldId: readTrimmedString(raw.targetFieldId ?? raw.target_field_id),
    targetFieldLabel: readTrimmedString(raw.targetFieldLabel ?? raw.target_field_label),
    staticValue: readTrimmedString(raw.staticValue ?? raw.static_value),
  };
}

function normalizeQueryFilters(raw: unknown): Record<string, unknown>[] | undefined {
  if (!Array.isArray(raw)) return undefined;
  const result: Record<string, unknown>[] = [];
  for (const item of raw) {
    const normalized = normalizeQueryFilterCondition(item);
    if (normalized) result.push(normalized);
  }
  return result.length > 0 ? result : undefined;
}

/** sort.field / sortField 字符串 → specialSettings.sortField */
function normalizeQuerySort(raw: unknown): string | undefined {
  if (typeof raw === 'string') {
    const text = raw.trim();
    return text || undefined;
  }
  if (!isRecord(raw)) return undefined;

  const field = raw.field ?? raw.sortField ?? raw.displayPath ?? raw.display_path;
  if (typeof field !== 'string') return undefined;
  const text = field.trim();
  return text || undefined;
}

function resolveQuerySortField(raw: AiQueryDataInput): string | undefined {
  if (raw.sortField !== undefined) {
    return normalizeQuerySort(raw.sortField);
  }
  if (raw.sort !== undefined) {
    return normalizeQuerySort(raw.sort);
  }
  return undefined;
}

function resolveQueryDisplayFields(raw: AiQueryDataInput): string[] | undefined {
  if (raw.displayFields !== undefined) {
    return normalizeStringArray(raw.displayFields);
  }
  return normalizeStringArray(raw.selectedDisplayFields);
}

/**
 * Phase 2.6：selectData → select_data.specialSettings（字段名与 prop-selectdata-special 一致）。
 * 非法结构忽略，不直接透传未知键。
 */
// eslint-disable-next-line complexity -- 字段逐项校验，拆分会降低可读性
export function normalizeSelectData(raw: unknown): Record<string, unknown> | undefined {
  if (!isRecord(raw)) return undefined;

  const out: Record<string, unknown> = {};
  let hasAny = false;

  const dataSource = normalizeDataSourceSettings(raw.dataSource);
  if (dataSource.hasAny) {
    Object.assign(out, dataSource.settings);
    hasAny = true;
  }

  if (typeof raw.buttonText === 'string') {
    const buttonText = raw.buttonText.trim();
    if (buttonText) {
      out.buttonText = buttonText;
      hasAny = true;
    }
  }

  if (typeof raw.placeholder === 'string') {
    out.placeholder = raw.placeholder;
    hasAny = true;
  }

  if (typeof raw.allowMultiple === 'boolean') {
    out.allowMultiple = raw.allowMultiple;
    hasAny = true;
  }

  const selectedDisplayFields = normalizeStringArray(raw.selectedDisplayFields);
  if (selectedDisplayFields) {
    out.selectedDisplayFields = selectedDisplayFields;
    out.displayFieldsText = selectedDisplayFields.join('\n');
    hasAny = true;
  }

  const selectedDisplayFieldIds = normalizeStringArray(raw.selectedDisplayFieldIds);
  if (selectedDisplayFieldIds) {
    out.selectedDisplayFieldIds = selectedDisplayFieldIds;
    hasAny = true;
  }

  const formDisplayFields = normalizeStringArray(raw.formDisplayFields);
  if (formDisplayFields) {
    out.formDisplayFields = formDisplayFields;
    hasAny = true;
  }

  const formDisplayFieldIds = normalizeStringArray(raw.formDisplayFieldIds);
  if (formDisplayFieldIds) {
    out.formDisplayFieldIds = formDisplayFieldIds;
    hasAny = true;
  }

  if (typeof raw.formDisplayConfigured === 'boolean') {
    out.formDisplayConfigured = raw.formDisplayConfigured;
    hasAny = true;
  }

  if (raw.filterMatchMode === 'all' || raw.filterMatchMode === 'any') {
    out.filterMatchMode = raw.filterMatchMode;
    hasAny = true;
  }

  const mappingRules = normalizeSelectDataMappingRules(raw.mappingRules);
  if (mappingRules) {
    out.mappingRules = mappingRules;
    out.processConfigured = true;
    hasAny = true;
  }

  if (typeof raw.sortField === 'string') {
    const sortField = raw.sortField.trim();
    if (sortField) {
      out.sortField = sortField;
      hasAny = true;
    }
  }

  if (typeof raw.processConfigured === 'boolean') {
    out.processConfigured = raw.processConfigured;
    hasAny = true;
  }

  if (typeof raw.allowCreateSourceData === 'boolean') {
    out.allowCreateSourceData = raw.allowCreateSourceData;
    hasAny = true;
  }

  if (typeof raw.quickFilter === 'boolean') {
    out.quickFilter = raw.quickFilter;
    hasAny = true;
  }

  if (selectedDisplayFields?.length) {
    out.processConfigured = true;
  }

  return hasAny ? out : undefined;
}

/**
 * Phase 2.7：queryData → query.specialSettings（字段名与 prop-query-special / schema-state 一致）。
 */
// eslint-disable-next-line complexity -- 字段逐项校验，拆分会降低可读性
export function normalizeQueryData(raw: unknown): Record<string, unknown> | undefined {
  if (!isRecord(raw)) return undefined;

  const input = raw as AiQueryDataInput;
  const out: Record<string, unknown> = {};
  let hasAny = false;

  const dataSource = normalizeDataSourceSettings(input.dataSource);
  if (dataSource.hasAny) {
    Object.assign(out, dataSource.settings);
    hasAny = true;
  }

  if (typeof input.showTitle === 'boolean') {
    out.showTitle = input.showTitle;
    hasAny = true;
  }

  if (typeof input.placeholder === 'string') {
    out.placeholder = input.placeholder;
    hasAny = true;
  }

  if (typeof input.allowMultiple === 'boolean') {
    out.allowMultiple = input.allowMultiple;
    hasAny = true;
  }

  const selectedDisplayFields = resolveQueryDisplayFields(input);
  if (selectedDisplayFields) {
    out.selectedDisplayFields = selectedDisplayFields;
    out.displayFieldsText = selectedDisplayFields.join('\n');
    hasAny = true;
  }

  const selectedDisplayFieldIds = normalizeStringArray(input.selectedDisplayFieldIds);
  if (selectedDisplayFieldIds) {
    out.selectedDisplayFieldIds = selectedDisplayFieldIds;
    hasAny = true;
  }

  if (input.filterMatchMode === 'all' || input.filterMatchMode === 'any') {
    out.filterMatchMode = input.filterMatchMode;
    hasAny = true;
  }

  const filters = normalizeQueryFilters(input.filters);
  if (filters) {
    out.filters = filters;
    hasAny = true;
  }

  const sortField = resolveQuerySortField(input);
  if (sortField) {
    out.sortField = sortField;
    hasAny = true;
  }

  if (typeof input.processConfigured === 'boolean') {
    out.processConfigured = input.processConfigured;
    hasAny = true;
  }

  if (typeof input.allowCreateSourceData === 'boolean') {
    out.allowCreateSourceData = input.allowCreateSourceData;
    hasAny = true;
  }

  if (typeof input.quickFilter === 'boolean') {
    out.quickFilter = input.quickFilter;
    hasAny = true;
  }

  if (selectedDisplayFields?.length || filters?.length || sortField) {
    out.processConfigured = true;
  }

  return hasAny ? out : undefined;
}

function normalizeAiDateRangeFormat(raw: unknown): string | undefined {
  if (typeof raw !== 'string') return undefined;
  const trimmed = raw.trim();
  if (!trimmed) return undefined;
  const alias = AI_DATE_RANGE_FORMAT_ALIASES[trimmed.toLowerCase()];
  if (alias) return alias;
  if (ALLOWED_DATE_RANGE_FORMATS.has(trimmed)) return trimmed;
  return undefined;
}

/**
 * Phase 2.8：dateRange → date_range.specialSettings（与 prop-date-range-special 一致）。
 */
export function normalizeDateRange(raw: unknown): Record<string, unknown> | undefined {
  if (!isRecord(raw)) return undefined;

  const input = raw as AiDateRangeInput;
  const out: Record<string, unknown> = {};
  let hasAny = false;

  const format = normalizeAiDateRangeFormat(input.format);
  if (format) {
    out.format = format;
    out.startPlaceholder = getDateRangeDefaultPlaceholder(format, 'start');
    out.endPlaceholder = getDateRangeDefaultPlaceholder(format, 'end');
    hasAny = true;
  }

  if (typeof input.startPlaceholder === 'string') {
    out.startPlaceholder = input.startPlaceholder;
    hasAny = true;
  }

  if (typeof input.endPlaceholder === 'string') {
    out.endPlaceholder = input.endPlaceholder;
    hasAny = true;
  }

  return hasAny ? out : undefined;
}

function readOrgConfigMultiple(config: unknown): boolean | undefined {
  if (!isRecord(config)) return undefined;
  if (typeof config.multiple !== 'boolean') return undefined;
  return config.multiple;
}

/** Phase 2.8：memberConfig / departmentConfig.multiple → 解析为平台单选/多选类型 */
function resolveEffectiveFieldType(field: AiFormFieldInput, ref: string): FieldType {
  const declared = assertValidFieldType(field.type, ref);

  if (declared === 'member_picker' || declared === 'member_multi') {
    const multiple = readOrgConfigMultiple(field.memberConfig);
    if (multiple === true) return 'member_multi';
    if (multiple === false) return 'member_picker';
    return declared;
  }

  if (declared === 'department_picker' || declared === 'department_multi') {
    const multiple = readOrgConfigMultiple(field.departmentConfig);
    if (multiple === true) return 'department_multi';
    if (multiple === false) return 'department_picker';
    return declared;
  }

  return declared;
}

function createSerialRuleId(kind: string): string {
  return `${kind}_${Date.now()}_${Math.random().toString(36).slice(2, 6)}`;
}

function normalizeSerialFixedRule(
  item: Record<string, unknown>,
  id: string,
): Record<string, unknown> | null {
  const value = readTrimmedString(item.value ?? item.content);
  if (!value) return null;
  return { id, type: 'literal', value };
}

function normalizeSerialDateRule(
  item: Record<string, unknown>,
  id: string,
): Record<string, unknown> | null {
  const preset = readTrimmedString(item.preset);
  const format = readTrimmedString(item.format ?? item.customFormat);

  if (preset && SERIAL_DATE_PRESETS.has(preset)) {
    return { id, type: 'date', formatMode: 'preset', preset };
  }

  if (format) {
    if (SERIAL_DATE_PRESETS.has(format)) {
      return { id, type: 'date', formatMode: 'preset', preset: format };
    }
    return {
      id,
      type: 'date',
      formatMode: 'custom',
      preset: 'yyyy',
      customFormat: format,
    };
  }

  return { id, type: 'date', formatMode: 'preset', preset: 'yyyyMMdd' };
}

function normalizeSerialCounterRule(
  item: Record<string, unknown>,
  id: string,
): Record<string, unknown> | null {
  const hasLength = item.length !== undefined;
  const hasDigits = item.digits !== undefined;

  if (hasLength && typeof item.length !== 'number') return null;
  if (hasDigits && typeof item.digits !== 'number') return null;

  let rawDigits: unknown = 5;
  if (hasLength) rawDigits = item.length;
  else if (hasDigits) rawDigits = item.digits;

  const digits = Math.max(1, Math.trunc(Number(rawDigits)));
  if (!Number.isFinite(digits) || digits <= 0) return null;

  const resetCycleRaw = readTrimmedString(item.resetCycle) || 'none';
  const resetCycle = SERIAL_RESET_CYCLES.has(resetCycleRaw) ? resetCycleRaw : 'none';
  const initialValue = Math.max(1, Math.trunc(Number(item.initialValue ?? 1) || 1));

  return {
    id,
    type: 'counter',
    digits,
    fixedDigits: item.fixedDigits !== false,
    resetCycle,
    initialValue,
  };
}

function normalizeSerialRuleItem(raw: unknown, index: number): Record<string, unknown> | null {
  if (!isRecord(raw)) return null;

  const typeRaw = readTrimmedString(raw.type).toLowerCase();
  const id = readTrimmedString(raw.id) || createSerialRuleId(typeRaw || `rule_${index + 1}`);

  if (typeRaw === 'fixed' || typeRaw === 'literal') {
    return normalizeSerialFixedRule(raw, id);
  }
  if (typeRaw === 'date') {
    return normalizeSerialDateRule(raw, id);
  }
  if (typeRaw === 'counter') {
    return normalizeSerialCounterRule(raw, id);
  }

  return null;
}

/**
 * Phase 2.9.1：serialConfig → serial_number.specialSettings.rules。
 * AI fixed → 平台 literal + value（与 prop-serial-special / serial-display 一致）。
 */
export function normalizeSerialConfig(raw: unknown): Record<string, unknown> | undefined {
  if (!isRecord(raw)) return undefined;
  if (!Array.isArray(raw.rules)) return undefined;

  const rules: Record<string, unknown>[] = [];
  raw.rules.forEach((item, index) => {
    const normalized = normalizeSerialRuleItem(item, index);
    if (normalized) rules.push(normalized);
  });

  if (!rules.length) return undefined;
  return { rules };
}

function normalizeAttachmentAccept(raw: unknown): string | undefined {
  if (typeof raw === 'string') return undefined;
  if (!Array.isArray(raw)) return undefined;

  const parts = raw
    .map((item) => (typeof item === 'string' ? item.trim() : ''))
    .filter((item) => item.length > 0);
  if (!parts.length) return undefined;
  return parts.join(',');
}

/**
 * Phase 2.9.2：attachmentConfig → attachment.specialSettings。
 * AI maxSize → maxSizeMB；AI accept[] → allowedTypes 逗号分隔字符串。
 */
export function normalizeAttachmentConfig(raw: unknown): Record<string, unknown> | undefined {
  if (!isRecord(raw)) return undefined;

  const out: Record<string, unknown> = {};

  const buttonText = readTrimmedString(raw.buttonText);
  if (buttonText) out.buttonText = buttonText;

  const placeholder = readTrimmedString(raw.placeholder);
  if (placeholder) out.placeholder = placeholder;

  if (typeof raw.maxCount === 'number' && Number.isFinite(raw.maxCount)) {
    out.maxCount = Math.max(1, Math.trunc(raw.maxCount));
  }

  if (typeof raw.maxSize === 'number' && Number.isFinite(raw.maxSize)) {
    out.maxSizeMB = Math.max(1, Math.trunc(raw.maxSize));
  }

  const allowedTypes = normalizeAttachmentAccept(raw.accept);
  if (allowedTypes) out.allowedTypes = allowedTypes;

  if (!Object.keys(out).length) return undefined;
  return out;
}

/**
 * Phase 2.9.3：imageConfig → image_upload.specialSettings。
 * AI maxSize → maxSizeMB；AI accept[] → allowedTypes；AI recognition → enableImageRecognition。
 */
export function normalizeImageConfig(raw: unknown): Record<string, unknown> | undefined {
  if (!isRecord(raw)) return undefined;

  const out: Record<string, unknown> = {};

  const buttonText = readTrimmedString(raw.buttonText);
  if (buttonText) out.buttonText = buttonText;

  const placeholder = readTrimmedString(raw.placeholder);
  if (placeholder) out.placeholder = placeholder;

  if (typeof raw.maxCount === 'number' && Number.isFinite(raw.maxCount)) {
    out.maxCount = Math.max(1, Math.trunc(raw.maxCount));
  }

  if (typeof raw.maxSize === 'number' && Number.isFinite(raw.maxSize)) {
    out.maxSizeMB = Math.max(1, Math.trunc(raw.maxSize));
  }

  const allowedTypes = normalizeAttachmentAccept(raw.accept);
  if (allowedTypes) out.allowedTypes = allowedTypes;

  const displayMode = readTrimmedString(raw.displayMode);
  if (displayMode && IMAGE_DISPLAY_MODES.has(displayMode)) {
    out.displayMode = displayMode;
  }

  if (typeof raw.recognition === 'boolean') {
    out.enableImageRecognition = raw.recognition;
  }

  if (!Object.keys(out).length) return undefined;
  return out;
}

/**
 * Phase 2.9.5：richTextConfig → rich_text.specialSettings。
 * AI height → minHeight；AI defaultContent → defaultValue + defaultMode。
 */
export function normalizeRichTextConfig(raw: unknown): Record<string, unknown> | undefined {
  if (!isRecord(raw)) return undefined;

  const out: Record<string, unknown> = {};

  if (typeof raw.placeholder === 'string') {
    out.placeholder = raw.placeholder;
  }

  if (typeof raw.defaultContent === 'string') {
    out.defaultValue = raw.defaultContent;
    out.defaultMode = 'custom';
  }

  if (typeof raw.height === 'number' && Number.isFinite(raw.height)) {
    out.minHeight = Math.max(160, Math.trunc(raw.height));
  }

  if (!Object.keys(out).length) return undefined;
  return out;
}

function resolveDataFieldRelationTargets(records: FieldSchemaItem[]): void {
  const buckets = new Map<string | null, Map<string, string>>();
  for (const record of records) {
    const parentKey = record.parentId ?? null;
    if (!buckets.has(parentKey)) buckets.set(parentKey, new Map());
    buckets.get(parentKey)!.set(record.label, record.id);
  }

  for (const record of records) {
    const siblingLabels = buckets.get(record.parentId ?? null);

    if (record.type === 'select_data') {
      const rawRules = record.specialSettings?.mappingRules;
      if (Array.isArray(rawRules) && rawRules.length > 0) {
        record.specialSettings.mappingRules = rawRules.map((item) => {
          if (!isRecord(item)) return item;
          const targetFieldId = readTrimmedString(item.targetFieldId);
          if (targetFieldId) return item;

          const targetFieldLabel = readTrimmedString(item.targetFieldLabel);
          const resolvedId = targetFieldLabel ? siblingLabels?.get(targetFieldLabel) : undefined;
          if (!resolvedId) return item;

          return {
            ...item,
            targetFieldId: resolvedId,
            id: readTrimmedString(item.id) || createSelectDataFillRuleId(),
          };
        });
      }
    } else if (record.type === 'query') {
      const rawFilters = record.specialSettings?.filters;
      if (Array.isArray(rawFilters) && rawFilters.length > 0) {
        record.specialSettings.filters = rawFilters.map((item) => {
          if (!isRecord(item)) return item;
          if (readTrimmedString(item.valueType) !== 'form_field') return item;

          const targetFieldId = readTrimmedString(item.targetFieldId);
          if (targetFieldId) return item;

          const targetFieldLabel = readTrimmedString(item.targetFieldLabel);
          const resolvedId = targetFieldLabel ? siblingLabels?.get(targetFieldLabel) : undefined;
          if (!resolvedId) return item;

          return {
            ...item,
            targetFieldId: resolvedId,
            id: readTrimmedString(item.id) || createQueryFilterId(),
          };
        });
      }
    }
  }
}

/** specialSettings 白名单提取；options / formula / selectData 经校验转换；非法键忽略 */
// eslint-disable-next-line complexity -- 按 type 分支写入 specialSettings，集中维护
function normalizeAiSpecialSettings(
  field: AiFormFieldInput,
  type: FieldType,
): Record<string, unknown> {
  const raw = isRecord(field.specialSettings) ? field.specialSettings : {};
  const picked = pickWhitelistedKeys(raw, AI_SPECIAL_SETTINGS_KEYS);
  const out: Partial<Record<AiSpecialSettingsKey, unknown>> = {};
  if (typeof picked.placeholder === 'string') {
    out.placeholder = picked.placeholder;
  }

  if (CHOICE_FIELD_TYPES.has(type)) {
    const options = normalizeChoiceOptions(resolveRawChoiceOptions(field));
    if (options) {
      out.options = options;
    }
  }

  if (FORMULA_CAPABLE_FIELD_TYPES.has(type)) {
    const formulaText = normalizeFormulaText(resolveRawFormula(field));
    if (formulaText) {
      out.formulaText = formulaText;
    }
  }

  if (type === 'select_data' && field.selectData !== undefined) {
    const selectDataSettings = normalizeSelectData(field.selectData);
    if (selectDataSettings) {
      Object.assign(out, selectDataSettings);
    }
  }

  if (type === 'query' && field.queryData !== undefined) {
    const queryDataSettings = normalizeQueryData(field.queryData);
    if (queryDataSettings) {
      Object.assign(out, queryDataSettings);
    }
  }

  if (type === 'date_range' && field.dateRange !== undefined) {
    const dateRangeSettings = normalizeDateRange(field.dateRange);
    if (dateRangeSettings) {
      Object.assign(out, dateRangeSettings);
    }
  }

  if (type === 'serial_number' && field.serialConfig !== undefined) {
    const serialSettings = normalizeSerialConfig(field.serialConfig);
    if (serialSettings) {
      Object.assign(out, serialSettings);
    }
  }

  if (type === 'attachment' && field.attachmentConfig !== undefined) {
    const attachmentSettings = normalizeAttachmentConfig(field.attachmentConfig);
    if (attachmentSettings) {
      Object.assign(out, attachmentSettings);
    }
  }

  if (type === 'image_upload' && field.imageConfig !== undefined) {
    const imageSettings = normalizeImageConfig(field.imageConfig);
    if (imageSettings) {
      Object.assign(out, imageSettings);
    }
  }

  if (type === 'tabs' && field.tabs !== undefined) {
    const tabsSettings = normalizeTabsConfig(field.tabs);
    if (tabsSettings) {
      Object.assign(out, tabsSettings);
    }
  }

  if (type === 'rich_text' && field.richTextConfig !== undefined) {
    const richTextSettings = normalizeRichTextConfig(field.richTextConfig);
    if (richTextSettings) {
      Object.assign(out, richTextSettings);
    }
  }

  return out;
}

function resolveFieldRef(field: AiFormFieldInput, index: number, refPrefix = 'field'): string {
  const ref = readTrimmedString(field.ref);
  if (ref) return ref;
  return `${refPrefix}_${index + 1}`;
}

/** Phase 2.4：过滤非法 children，仅保留含 type 的对象项 */
function normalizeChildrenInput(raw: unknown): AiFormFieldInput[] {
  if (!Array.isArray(raw) || raw.length === 0) return [];
  return raw.filter(
    (item): item is AiFormFieldInput => isRecord(item) && readTrimmedString(item.type).length > 0,
  );
}

function createTabId(usedIds: Set<string>): string {
  let seq = 1;
  while (usedIds.has(`tab_${seq}`)) seq += 1;
  const id = `tab_${seq}`;
  usedIds.add(id);
  return id;
}

function parseAiTabsInput(raw: unknown): NormalizedAiTab[] {
  if (!Array.isArray(raw)) return [];

  const usedIds = new Set<string>();
  const tabs: NormalizedAiTab[] = [];

  raw.forEach((item) => {
    if (!isRecord(item)) return;

    const label = readTrimmedString(item.title ?? item.label);
    if (!label) return;

    const rawId = readTrimmedString(item.id);
    const id = rawId && !usedIds.has(rawId) ? rawId : createTabId(usedIds);
    usedIds.add(id);

    tabs.push({
      id,
      label,
      children: normalizeChildrenInput(item.children),
    });
  });

  return tabs;
}

/**
 * Phase 2.9.4：tabs → tabs.specialSettings.tabs / activeTabId。
 * AI title → 平台 label；子字段由 normalizeAiField 写入 parentId + tabId。
 */
export function normalizeTabsConfig(raw: unknown): Record<string, unknown> | undefined {
  const tabs = parseAiTabsInput(raw);
  if (!tabs.length) return undefined;

  return {
    tabs: tabs.map(({ id, label }) => ({ id, label })),
    activeTabId: tabs[0].id,
  };
}

interface FlattenFieldsContext {
  records: FieldSchemaItem[];
  refToId: Map<string, string>;
  codeCounter: number;
}

function nextFieldCode(ctx: FlattenFieldsContext): string {
  ctx.codeCounter += 1;
  return `field_${ctx.codeCounter}`;
}

function registerFieldRefs(
  fields: AiFormFieldInput[],
  refPrefix: string,
  refToId: Map<string, string>,
): void {
  fields.forEach((field, index) => {
    if (!isRecord(field)) return;
    const ref = resolveFieldRef(field, index, refPrefix);
    if (refToId.has(ref)) {
      throw new AiFormOutputAdaptError(`form_output.fields 中存在重复 ref: ${ref}`);
    }
    refToId.set(ref, '');

    const type = readTrimmedString(field.type).toLowerCase();
    if (type === 'tabs') {
      parseAiTabsInput(field.tabs).forEach((tab, tabIndex) => {
        registerFieldRefs(tab.children, `${ref}_tab${tabIndex + 1}`, refToId);
      });
    }
    if (type === 'subform') {
      registerFieldRefs(normalizeChildrenInput(field.children), `${ref}_child`, refToId);
    }
  });
}

/** 单字段归一化并写入扁平 fieldSchema；subform / tabs 递归处理 children */
// eslint-disable-next-line max-params -- 扁平化递归需传递 parentId/refPrefix/tabId 等上下文
function normalizeAiField(
  field: AiFormFieldInput,
  index: number,
  parentId: string | null,
  refPrefix: string,
  ctx: FlattenFieldsContext,
  fallbackLabel: string,
  tabId: string | null = null,
): void {
  const ref = resolveFieldRef(field, index, refPrefix);
  const type = resolveEffectiveFieldType(field, ref);
  const attrs = resolveFieldAttributes(field, fallbackLabel);
  const layoutSpan = normalizeLayoutSpan(type, field.layoutSpan);

  const parentRef = readTrimmedString(field.parentRef);
  let resolvedParentId = parentId;
  if (parentRef) {
    const mappedParentId = ctx.refToId.get(parentRef);
    if (!mappedParentId) {
      throw new AiFormOutputAdaptError(`字段 ${ref} 的 parentRef "${parentRef}" 未找到对应 ref`);
    }
    resolvedParentId = mappedParentId;
  }

  const id = newFieldId();
  ctx.refToId.set(ref, id);

  const siblingOrder =
    typeof field.order === 'number' && field.order > 0
      ? field.order
      : ctx.records.filter((item) => item.parentId === resolvedParentId).length + 1;

  const specialSettings = normalizeAiSpecialSettings(field, type);
  const placeholder =
    typeof specialSettings.placeholder === 'string' ? specialSettings.placeholder : undefined;

  ctx.records.push({
    id,
    parentId: resolvedParentId,
    order: siblingOrder,
    code: nextFieldCode(ctx),
    label: attrs.label,
    type,
    typeLabel: FIELD_TYPE_LABEL_MAP[type] || attrs.label,
    layoutSpan,
    effectiveSpan: layoutSpan,
    required: attrs.required,
    readonly: attrs.readonly,
    visible: attrs.visible,
    description: attrs.description,
    subformWidth: readSubformWidth(field.subformWidth),
    tabId,
    specialSettings,
    ...(placeholder ? { placeholder } : {}),
  });

  if (type === 'subform') {
    const children = normalizeChildrenInput(field.children);
    children.forEach((child, childIndex) => {
      normalizeAiField(child, childIndex, id, `${ref}_child`, ctx, `字段${childIndex + 1}`);
    });
  }

  if (type === 'tabs') {
    const tabs = parseAiTabsInput(field.tabs);
    tabs.forEach((tab) => {
      tab.children.forEach((child, childIndex) => {
        normalizeAiField(
          child,
          childIndex,
          id,
          `${ref}_tab_${tab.id}`,
          ctx,
          `字段${childIndex + 1}`,
          tab.id,
        );
      });
    });
  }
}

function flattenAiFields(fields: AiFormFieldInput[]): FieldSchemaItem[] {
  const refToId = new Map<string, string>();
  registerFieldRefs(fields, 'field', refToId);

  const ctx: FlattenFieldsContext = {
    records: [],
    refToId,
    codeCounter: 0,
  };

  fields.forEach((field, index) => {
    normalizeAiField(field, index, null, 'field', ctx, `字段${index + 1}`);
  });

  resolveDataFieldRelationTargets(ctx.records);

  return ctx.records;
}

function readFormOutputMeta(formOutput: AiFormOutputInput): {
  title: string;
  layoutMode: LayoutMode;
} {
  const nestedForm = isRecord(formOutput.form) ? formOutput.form : null;
  const title =
    readTrimmedString(nestedForm?.title) || readTrimmedString(formOutput.title) || 'AI 生成表单';
  const layoutMode = normalizeLayoutMode(nestedForm?.layoutMode ?? formOutput.layoutMode);
  return { title, layoutMode };
}

function sortFormFields(fields: AiFormFieldInput[]): AiFormFieldInput[] {
  return [...fields].sort((a, b) => {
    const orderA = typeof a.order === 'number' ? a.order : Number.MAX_SAFE_INTEGER;
    const orderB = typeof b.order === 'number' ? b.order : Number.MAX_SAFE_INTEGER;
    if (orderA !== orderB) return orderA - orderB;
    return 0;
  });
}

export function isAiFormOutputV1Response(response: { protocol_version?: string }): boolean {
  return readTrimmedString(response.protocol_version) === AI_FORM_OUTPUT_PROTOCOL_V1;
}

export function resolveAiResponseProtocol(response: {
  protocol_version?: string;
  response_protocol?: string;
}): AiResponseProtocol {
  const explicit = readTrimmedString(response.response_protocol).toLowerCase();
  if (explicit === 'legacy' || explicit === 'dual' || explicit === 'v1') {
    return explicit;
  }
  return isAiFormOutputV1Response(response) ? 'v1' : 'legacy';
}

/** 解析 V1 apply_mode 为前端消费语义；缺省视为 immediate（兼容旧 replace 默认） */
export function resolveV1ApplyDisposition(applyMode: unknown): V1ApplyDisposition {
  const mode = readTrimmedString(applyMode).toLowerCase();
  if (!mode) return 'immediate';
  if (mode === 'immediate' || mode === 'replace') return 'immediate';
  if (mode === 'suggest') return 'suggest';
  if (mode === 'dry_run' || mode === 'preview') return 'preview_only';
  if (mode === 'none' || mode === 'patch') return 'noop';
  return 'noop';
}

export interface V1FormOutputApplyPlan {
  disposition: V1ApplyDisposition;
  importPayload: FormSchemaPayload | null;
  error: string | null;
}

/** 规划 V1 form_output 消费方式（不写入设计器） */
export function planV1FormOutputApply(response: {
  apply_mode?: unknown;
  form_output?: unknown;
}): V1FormOutputApplyPlan {
  const disposition = resolveV1ApplyDisposition(response.apply_mode);

  if (disposition === 'suggest' || disposition === 'noop') {
    return { disposition, importPayload: null, error: null };
  }

  if (!response.form_output) {
    return { disposition, importPayload: null, error: 'V1 响应缺少 form_output' };
  }

  try {
    const importPayload = adaptFormOutputToImportPayload(response.form_output);
    return { disposition, importPayload, error: null };
  } catch (error) {
    let message = 'V1 表单转换失败';
    if (error instanceof AiFormOutputAdaptError) {
      message = error.message;
    } else if (error instanceof Error) {
      message = error.message;
    }
    return { disposition, importPayload: null, error: message };
  }
}

/** AiFormOutput → FormSchemaPayload（V1 immediate 路径专用） */
export function adaptFormOutputToImportPayload(formOutput: unknown): FormSchemaPayload {
  if (!isRecord(formOutput)) {
    throw new AiFormOutputAdaptError('form_output 必须是对象');
  }

  const parsed = formOutput as AiFormOutputInput;
  const fieldsRaw = parsed.fields;
  if (!Array.isArray(fieldsRaw)) {
    throw new AiFormOutputAdaptError('form_output.fields 必须是数组');
  }

  const { title, layoutMode } = readFormOutputMeta(parsed);
  const sortedFields = sortFormFields(
    fieldsRaw.filter((item): item is AiFormFieldInput => isRecord(item)),
  );

  const fieldSchema = flattenAiFields(sortedFields);

  return {
    formId: `ai_form_${Date.now()}`,
    parentId: '',
    title,
    schema: {
      formSchema: {
        title,
        layoutMode,
        hiddenFieldPolicy: 'recompute_on_hidden',
        frontendCache: false,
        buttonConfig: {
          submit: true,
          draft: true,
        },
        externalStyle: 'default',
        frontendEvents: 'default',
      },
      fieldSchema,
      runtimeState: {
        selectedFieldId: null,
        visibleFieldCount: fieldSchema.length,
      },
    },
  };
}
