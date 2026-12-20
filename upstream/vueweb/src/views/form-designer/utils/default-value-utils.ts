import {
  formatBracketFormulaRef,
  rewriteFormulaReferences,
} from '@/features/formula-editor/utils/formula-atoms';
import type { FieldSchema, FieldType } from '../types/schema';
import { formatCurrentTimeByFieldFormat } from './date-display';
import { listChoiceOptionStoredValues } from './relation-attribute-utils';
import type { SelectDataFilterCondition } from './select-data-runtime-utils';

/** 默认值模式：无 / 自定义 / 数据联动 / 公式编辑 */
export type DefaultValueMode = 'none' | 'custom' | 'linkage' | 'formula';

export interface DefaultLinkageConfig {
  sourceFormName: string;
  sourceSystemId: number;
  sourceColumnId: number;
  sourceDefinitionId: number | null;
  filterMatchMode: 'all' | 'any';
  filters: SelectDataFilterCondition[];
  sourceFieldId: string;
  sourceDisplayPath: string;
}

const DEFAULT_VALUE_FIELD_TYPES = new Set<FieldType>([
  'input_text',
  'textarea',
  'number',
  'radio',
  'checkbox',
  'select',
  'multi_select',
  'date_time',
]);

const LINKAGE_SOURCE_FIELD_TYPES = new Set<FieldType>([
  'input_text',
  'textarea',
  'number',
  'date_time',
  'radio',
  'checkbox',
  'select',
  'multi_select',
  'serial_number',
]);

export function fieldTypeSupportsDefaultValue(type: string): boolean {
  return DEFAULT_VALUE_FIELD_TYPES.has(type as FieldType);
}

export function parseDefaultValueMode(raw: unknown): DefaultValueMode {
  const mode = String(raw ?? 'none');
  if (mode === 'custom' || mode === 'linkage' || mode === 'formula') return mode;
  return 'none';
}

function readString(item: Record<string, unknown>, ...keys: string[]): string {
  for (const key of keys) {
    const value = item[key];
    if (value !== undefined && value !== null && value !== '') {
      return String(value);
    }
  }
  return '';
}

export function parseDefaultLinkageConfig(raw: unknown): DefaultLinkageConfig | null {
  if (!raw || typeof raw !== 'object') return null;
  const item = raw as Record<string, unknown>;
  const sourceSystemId = Number(item.sourceSystemId ?? item.source_system_id ?? 0);
  const sourceColumnId = Number(item.sourceColumnId ?? item.source_column_id ?? 0);
  if (sourceSystemId <= 0 || sourceColumnId <= 0) return null;

  const filtersRaw = item.filters;
  const filters = Array.isArray(filtersRaw) ? (filtersRaw as SelectDataFilterCondition[]) : [];

  return {
    sourceFormName: readString(item, 'sourceFormName', 'source_form_name'),
    sourceSystemId,
    sourceColumnId,
    sourceDefinitionId: Number(item.sourceDefinitionId ?? item.source_definition_id ?? 0) || null,
    filterMatchMode:
      String(item.filterMatchMode ?? item.filter_match_mode ?? 'all') === 'any' ? 'any' : 'all',
    filters,
    sourceFieldId: readString(item, 'sourceFieldId', 'source_field_id'),
    sourceDisplayPath: readString(item, 'sourceDisplayPath', 'source_display_path'),
  };
}

export function createEmptyDefaultLinkageConfig(): DefaultLinkageConfig {
  return {
    sourceFormName: '',
    sourceSystemId: 0,
    sourceColumnId: 0,
    sourceDefinitionId: null,
    filterMatchMode: 'all',
    filters: [],
    sourceFieldId: '',
    sourceDisplayPath: '',
  };
}

export function isDefaultLinkageConfigured(
  config: DefaultLinkageConfig | null | undefined,
): boolean {
  if (!config) return false;
  if (config.sourceSystemId <= 0 || config.sourceColumnId <= 0) return false;
  if (!config.sourceFieldId && !config.sourceDisplayPath) return false;
  return true;
}

export function defaultLinkageSummary(config: DefaultLinkageConfig | null | undefined): string {
  if (!isDefaultLinkageConfigured(config)) return '未配置';
  const formName = config?.sourceFormName?.trim() || '联动表单';
  const fieldPath = config?.sourceDisplayPath?.trim() || config?.sourceFieldId || '联动字段';
  return `${formName} · ${fieldPath}`;
}

export function defaultFormulaSummary(formulaText: unknown): string {
  const text = String(formulaText ?? '').trim();
  if (!text) return '未配置';
  if (text.length <= 36) return text;
  return `${text.slice(0, 36)}…`;
}

/** 将 `{字段}` 转为 `[字段]`，兼容旧写法与表单设计器公式语法 */
export function normalizeDefaultFormulaFieldRefs(formulaText: string): string {
  return rewriteFormulaReferences(String(formulaText ?? ''), (ref, raw) =>
    ref.kind === 'brace' ? formatBracketFormulaRef(ref.label) : raw,
  );
}

/**
 * 默认值公式文本：优先 defaultFormulaText；为空时回落到 formulaText。
 * 后者是已下线的独立公式入口留下的存储位置，回落后历史配置仍可编辑与求值。
 */
export function readDefaultFormulaText(
  specialSettings: Record<string, unknown> | null | undefined,
): string {
  const settings = specialSettings ?? {};
  const current = String(settings.defaultFormulaText ?? '').trim();
  return normalizeDefaultFormulaFieldRefs(current || String(settings.formulaText ?? '').trim());
}

function hasConfiguredCustomDefault(value: unknown): boolean {
  if (value === undefined || value === null) return false;
  if (Array.isArray(value)) return value.length > 0;
  return String(value) !== '';
}

/**
 * 默认值模式：显式 defaultMode 有对应配置时以它为准，否则按实际配置推断。
 * 新建字段会默认写入 'custom'，这层空壳不应盖掉已配置的公式或联动。
 */
export function readDefaultMode(
  specialSettings: Record<string, unknown> | null | undefined,
): DefaultValueMode {
  const settings = specialSettings ?? {};
  const explicit = parseDefaultValueMode(settings.defaultMode);

  const hasFormula = readDefaultFormulaText(settings) !== '';
  const hasLinkage = isDefaultLinkageConfigured(parseDefaultLinkageConfig(settings.defaultLinkage));
  const hasCustom = hasConfiguredCustomDefault(settings.defaultValue);

  if (explicit === 'formula' && hasFormula) return 'formula';
  if (explicit === 'linkage' && hasLinkage) return 'linkage';
  if (explicit === 'custom' && hasCustom) return 'custom';

  if (hasFormula) return 'formula';
  if (hasLinkage) return 'linkage';
  if (hasCustom) return 'custom';

  return explicit;
}

const MEMBER_FIELD_TYPES = new Set(['member_picker', 'member_multi']);
const DEPARTMENT_FIELD_TYPES = new Set(['department_picker', 'department_multi']);

/**
 * 字段是否配置了会在新增时自动带出的默认值。
 *
 * 只读字段新增时靠它决定要不要随提交保存：只读只是不让填写人改，默认值仍应落库。
 * 旧的独立公式入口（formulaText）不在此列，另行处理。
 * 后端 FormReadonlyValueGuard 用同一套规则放行，两边需保持一致。
 */
export function hasConfiguredFieldDefault(field: {
  type?: unknown;
  specialSettings?: Record<string, unknown> | null;
}): boolean {
  const settings = field.specialSettings ?? {};
  const type = String(field.type ?? '');
  if (String(settings.formulaText ?? '').trim() !== '') return false;
  if (MEMBER_FIELD_TYPES.has(type) && settings.defaultCurrentAccount === true) return true;
  if (DEPARTMENT_FIELD_TYPES.has(type) && settings.defaultCurrentDepartment === true) return true;
  // 生效条件与渲染页求值一致：公式按推断模式，联动与自定义值要求显式选中
  const explicit = String(settings.defaultMode ?? 'none');
  const dynamicMode = explicit === 'linkage' || explicit === 'formula';
  if (type === 'date_time' && settings.defaultCurrentTime === true && !dynamicMode) return true;
  if (readDefaultMode(settings) === 'formula') return true;
  if (explicit === 'linkage') {
    return isDefaultLinkageConfigured(parseDefaultLinkageConfig(settings.defaultLinkage));
  }
  if (explicit === 'custom') return hasConfiguredCustomDefault(settings.defaultValue);
  return false;
}

export type DefaultValueLinkageFieldOption = {
  fieldId: string;
  label: string;
  type: string;
};

function walkFieldsForLinkage(
  fields: FieldSchema[],
  excludeFieldId: string,
  out: DefaultValueLinkageFieldOption[],
): void {
  for (const field of fields) {
    if (field.id === excludeFieldId) {
      /* skip self */
    } else if (field.type === 'divider' || field.type === 'query') {
      /* skip non-input */
    } else if (field.type === 'subform' || field.type === 'tabs') {
      if (field.children?.length) {
        walkFieldsForLinkage(field.children, excludeFieldId, out);
      }
    } else if (LINKAGE_SOURCE_FIELD_TYPES.has(field.type)) {
      out.push({
        fieldId: field.id,
        label: String(field.label || field.id).trim() || field.id,
        type: field.type,
      });
    }
  }
}

export function getCurrentFormFieldOptionsForLinkage(
  allFields: FieldSchema[],
  excludeFieldId: string,
): DefaultValueLinkageFieldOption[] {
  const out: DefaultValueLinkageFieldOption[] = [];
  walkFieldsForLinkage(allFields, excludeFieldId, out);
  return out;
}

export function getDefaultLinkageTriggerFieldIds(
  linkage: DefaultLinkageConfig | null | undefined,
): string[] {
  if (!linkage?.filters?.length) return [];
  const ids = new Set<string>();
  for (const filter of linkage.filters) {
    if (filter.valueType === 'form_field') {
      const id = String(filter.targetFieldId ?? '').trim();
      if (id) ids.add(id);
    }
  }
  return [...ids];
}

export function readFieldDefaultMode(field: FieldSchema): DefaultValueMode {
  return readDefaultMode(field.specialSettings);
}

export function readFieldDefaultLinkage(field: FieldSchema): DefaultLinkageConfig | null {
  return parseDefaultLinkageConfig(field.specialSettings.defaultLinkage);
}

const CHOICE_DEFAULT_FIELD_TYPES = new Set(['radio', 'checkbox', 'select', 'multi_select']);

export function isChoiceDefaultFieldType(type: string): boolean {
  return CHOICE_DEFAULT_FIELD_TYPES.has(String(type || ''));
}

function isMultiChoiceDefaultFieldType(type: string): boolean {
  return type === 'checkbox' || type === 'multi_select';
}

export function coerceDefaultValueByFieldType(raw: unknown, fieldType: string): unknown {
  const type = String(fieldType || '');
  if (type === 'checkbox' || type === 'multi_select') {
    if (Array.isArray(raw)) return raw.map(String);
    const text = String(raw ?? '').trim();
    if (!text) return [];
    return text
      .split(/[,，]/)
      .map((s) => s.trim())
      .filter(Boolean);
  }
  if (type === 'number') {
    if (raw === '' || raw === null || raw === undefined) return '';
    return typeof raw === 'string' || typeof raw === 'number' ? raw : '';
  }
  if (type === 'date_range') {
    return Array.isArray(raw) ? raw : [];
  }
  if (raw === null || raw === undefined) return '';
  return raw;
}

function hasNonEmptyCustomDefaultValue(value: unknown): boolean {
  if (value === undefined || value === null) return false;
  if (typeof value === 'string') return value.trim() !== '';
  if (Array.isArray(value)) return value.length > 0;
  return true;
}

/** model 中已有有效值时不补 custom 默认；仅 undefined / null / 空串 / 空数组视为可补 */
export function hasEffectiveModelValueForCustomDefault(value: unknown): boolean {
  if (value === undefined) return false;
  if (value === null) return false;
  if (typeof value === 'string') return value.trim() !== '';
  if (Array.isArray(value)) return value.length > 0;
  if (typeof value === 'number') return Number.isFinite(value);
  if (typeof value === 'boolean') return true;
  if (typeof value === 'object') return true;
  return true;
}

export function resolveDefaultCurrentTimeFromField(
  field: FieldSchema,
  now: Date = new Date(),
): string | undefined {
  if (field.type !== 'date_time') return undefined;
  if (!field.specialSettings?.defaultCurrentTime) return undefined;

  const mode = String(field.specialSettings.defaultMode ?? 'none');
  if (mode === 'linkage' || mode === 'formula') return undefined;

  return formatCurrentTimeByFieldFormat(String(field.specialSettings.format ?? ''), now);
}

/** 把选项自定义默认值读成稳定取值。多选认数组或逗号分隔，单选认整段文本。 */
export function readChoiceDefaultTokens(fieldType: string, raw: unknown): string[] {
  if (!isChoiceDefaultFieldType(fieldType)) return [];
  const coerced = coerceDefaultValueByFieldType(raw, fieldType);
  if (Array.isArray(coerced)) {
    return coerced.map((item) => String(item).trim()).filter(Boolean);
  }
  const text = String(coerced ?? '').trim();
  return text ? [text] : [];
}

/**
 * 选项自定义默认值只保留当前选项的稳定取值。
 * 多选得到数组，全部失效时为 []；单选得到字符串，失效时为 ''。
 * 比对取值（无显式 value 时回退标题），不按当前显示标题认。
 */
export function sanitizeChoiceCustomDefault(
  fieldType: string,
  options: unknown,
  raw: unknown,
): unknown {
  if (!isChoiceDefaultFieldType(fieldType)) return raw;
  const valid = new Set(listChoiceOptionStoredValues(options));
  const kept = readChoiceDefaultTokens(fieldType, raw).filter((token) => valid.has(token));
  if (isMultiChoiceDefaultFieldType(fieldType)) return kept;
  return kept[0] ?? '';
}

function choiceDefaultTokensEqual(left: string[], right: string[]): boolean {
  return left.length === right.length && left.every((token, index) => token === right[index]);
}

/**
 * 选项删除后，自定义默认值里失效的引用要拿掉，仍然有效的保留。
 * 公式、联动和其他字段类型不改。取值没有变化时返回 undefined，避免无意义写回。
 */
export function nextChoiceCustomDefaultAfterOptionsChange(input: {
  fieldType: string;
  specialSettings: Record<string, unknown> | null | undefined;
  options: unknown;
}): unknown | undefined {
  if (!isChoiceDefaultFieldType(input.fieldType)) return undefined;
  const settings = input.specialSettings ?? {};
  if (readDefaultMode(settings) !== 'custom') return undefined;
  const next = sanitizeChoiceCustomDefault(input.fieldType, input.options, settings.defaultValue);
  const currentTokens = readChoiceDefaultTokens(input.fieldType, settings.defaultValue);
  const nextTokens = readChoiceDefaultTokens(input.fieldType, next);
  if (choiceDefaultTokensEqual(currentTokens, nextTokens)) return undefined;
  return next;
}

/** 清空生效的自定义默认时，同时撤掉休眠配置，避免旧模式被自动推断激活。 */
export function choiceCustomDefaultUpdates(input: {
  fieldType: string;
  specialSettings: Record<string, unknown> | null | undefined;
  options: unknown;
}): Record<string, unknown> | undefined {
  const next = nextChoiceCustomDefaultAfterOptionsChange(input);
  if (next === undefined) return undefined;
  if (readChoiceDefaultTokens(input.fieldType, next).length) return { defaultValue: next };
  // 与属性面板主动切换到自定义模式一致；真正生效的公式/联动不会进入这里。
  return {
    defaultValue: next,
    defaultMode: 'custom',
    defaultFormulaText: '',
    formulaText: '',
    defaultLinkage: null,
  };
}

/**
 * 保存或应用 Schema 前，把选项字段上失效的自定义默认值写回配置。
 * 只处理当前仍生效的自定义默认；公式、联动、非选项字段和 retiredOptionValues 保持原样。
 * 多选全部失效写成 []，单选写成 ''。主表、子表、多标签页里的字段都走同一套。
 */
export function sanitizeChoiceCustomDefaultsInFields(fields: FieldSchema[]): void {
  for (const field of fields) {
    const updates = choiceCustomDefaultUpdates({
      fieldType: field.type,
      specialSettings: field.specialSettings,
      options: field.specialSettings?.options,
    });
    if (updates && field.specialSettings) {
      Object.assign(field.specialSettings, updates);
    }
    if (field.children?.length) sanitizeChoiceCustomDefaultsInFields(field.children);
  }
}

/** 自定义默认值：选项字段先去掉失效取值，其他字段仍按原类型转换。未配置时为 undefined。 */
export function resolveCustomDefaultValue(
  fieldType: string,
  specialSettings: Record<string, unknown> | null | undefined,
): unknown {
  const settings = specialSettings ?? {};
  if (settings.defaultValue === undefined) return undefined;
  if (isChoiceDefaultFieldType(fieldType)) {
    return sanitizeChoiceCustomDefault(fieldType, settings.options, settings.defaultValue);
  }
  return coerceDefaultValueByFieldType(settings.defaultValue, fieldType);
}

/**
 * 给单个字段补静态默认值（自定义值、默认当前时间），写入 target[field.id]。
 * 已有有效值时不覆盖。主表 model 与子表行都按字段 id 存值，可共用。
 */
export function applyStaticDefaultToRecord(
  field: FieldSchema,
  target: Record<string, unknown>,
): void {
  if (hasEffectiveModelValueForCustomDefault(target[field.id])) return;

  // 开启默认当前时间时，属性面板会禁用指定日期，这里同样以当前时间为准
  const currentTime = resolveDefaultCurrentTimeFromField(field);
  if (currentTime !== undefined) {
    target[field.id] = currentTime;
    return;
  }

  const mode = String(field.specialSettings?.defaultMode ?? 'none');
  if (mode !== 'custom') return;

  const customVal = resolveCustomDefaultValue(field.type, field.specialSettings);
  if (customVal !== undefined && hasNonEmptyCustomDefaultValue(customVal)) {
    target[field.id] = customVal;
  }
}
