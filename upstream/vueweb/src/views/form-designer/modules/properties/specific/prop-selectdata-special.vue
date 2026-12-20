<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import {
  ElButton,
  ElCheckbox,
  ElDatePicker,
  ElDialog,
  ElInput,
  ElInputTag,
  ElMessage,
  ElOption,
  ElPopover,
  ElSelect,
} from 'element-plus';
import {
  type FormDesignerDataSourceItem,
  type FormDesignerDisplayFieldItem,
  getFormDesignerDataSources,
  getFormDesignerDisplayFields,
} from '@/service/api/form-designer';
import type { FieldSchema } from '../../../types/schema';
import {
  type FillTargetFieldOption,
  type SelectDataFillMappingRule,
  createSelectDataFillRuleId,
  getFillTargetFieldOptions,
  isSelectDataFillSourceType,
  parseSelectDataFillRules,
  resolveFillTargetFieldType,
  resolveOwnerSubformFieldId,
} from '../../../utils/select-data-fill-utils';
import type { CreateFieldAfterFn } from '../property-types';
import PropertyTextInput from '../shared/property-text-input.vue';
import PropertySwitch from '../shared/property-switch.vue';
import {
  SELECT_DATA_FILTER_OPERATOR_LABEL,
  SELECT_DATA_SOURCE_DELETED_MESSAGE,
  type SelectDataFilterOperator,
  type SelectDataSortOrder,
  defaultSelectDataFilterOperator,
  isDateTimeFilterFieldType,
  isSelectDataSourceDeletedError,
  normalizeSelectDataFilterOperator,
  normalizeSelectDataSortOrder,
  parseSelectDataFilterNumberRangeSlots,
  parseSelectDataFilterValueList,
  selectDataFilterOperatorNeedsList,
  selectDataFilterOperatorNeedsNumberRange,
  selectDataFilterOperatorsForFieldType,
  serializeSelectDataFilterNumberRangeSlots,
  serializeSelectDataFilterValueList,
} from '../../../utils/select-data-runtime-utils';

defineOptions({ name: 'PropSelectDataSpecial' });

type FilterOperator = SelectDataFilterOperator;
type FilterValueType = 'form_field' | 'static';
type FilterMatchMode = 'all' | 'any';

type SelectDataFilterCondition = {
  id: string;
  sourceFieldId: string;
  sourceDisplayPath: string;
  operator: FilterOperator;
  valueType: FilterValueType;
  targetFieldId: string;
  targetFieldLabel: string;
  staticValue: string;
};

const ALL_FILTER_OPERATOR_VALUES = new Set<FilterOperator>(
  Object.keys(SELECT_DATA_FILTER_OPERATOR_LABEL) as FilterOperator[],
);

const FILTER_MATCH_OPTIONS: { value: FilterMatchMode; label: string }[] = [
  { value: 'all', label: '所有' },
  { value: 'any', label: '任一' },
];

const FILTER_VALUE_TYPE_OPTIONS: { value: FilterValueType; label: string }[] = [
  { value: 'form_field', label: '当前表单字段' },
  { value: 'static', label: '固定值' },
];

const VALUE_LESS_OPERATORS = new Set<FilterOperator>(['empty', 'not_empty']);

const FILTERABLE_FORM_FIELD_TYPES = new Set([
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

function createFilterId(): string {
  return `filter_${Date.now()}_${Math.random().toString(36).slice(2, 8)}`;
}

function readFilterString(item: Record<string, unknown>, ...keys: string[]): string {
  for (const key of keys) {
    const value = item[key];
    if (value !== undefined && value !== null && value !== '') {
      return String(value);
    }
  }
  return '';
}

function parseFilterOperator(raw: unknown): FilterOperator {
  const operatorRaw = String(raw ?? 'eq') as FilterOperator;
  return ALL_FILTER_OPERATOR_VALUES.has(operatorRaw) ? operatorRaw : 'eq';
}

function parseFilterValueType(raw: unknown): FilterValueType {
  return String(raw ?? 'form_field') === 'static' ? 'static' : 'form_field';
}

function normalizeFilterCondition(raw: unknown): SelectDataFilterCondition | null {
  if (!raw || typeof raw !== 'object') return null;
  const item = raw as Record<string, unknown>;
  const sourceFieldId = readFilterString(item, 'sourceFieldId', 'source_field_id');
  const sourceDisplayPath = readFilterString(
    item,
    'sourceDisplayPath',
    'source_display_path',
    'sourceField',
  );
  if (!sourceFieldId && !sourceDisplayPath) return null;

  return {
    id: readFilterString(item, 'id') || createFilterId(),
    sourceFieldId,
    sourceDisplayPath,
    operator: parseFilterOperator(item.operator),
    valueType: parseFilterValueType(item.valueType ?? item.value_type),
    targetFieldId: readFilterString(item, 'targetFieldId', 'target_field_id'),
    targetFieldLabel: readFilterString(item, 'targetFieldLabel', 'target_field_label'),
    staticValue: readFilterString(item, 'staticValue', 'static_value'),
  };
}

function parseStoredFilters(raw: unknown): SelectDataFilterCondition[] {
  if (!Array.isArray(raw)) return [];
  return raw
    .map((item) => normalizeFilterCondition(item))
    .filter((item): item is SelectDataFilterCondition => item !== null);
}

const props = withDefaults(
  defineProps<{
    field: FieldSchema;
    updateValue: (path: string, value: unknown) => void;
    /** 当前表单全部字段，用于「填充规则」目标下拉 */
    allFields?: FieldSchema[];
    /** 「填充到新字段」时在当前容器新建字段；未传时该选项不可用 */
    createFieldAfter?: CreateFieldAfterFn;
    /** default=选择数据；query=查询组件完整配置；querySource=仅查询表（兼容旧引用） */
    variant?: 'default' | 'querySource' | 'query';
    /** 当前系统应用 id */
    systemId?: number;
    /** 当前编辑中的表单栏目 id */
    columnId?: number;
  }>(),
  {
    allFields: () => [],
    createFieldAfter: undefined,
    variant: 'default',
    systemId: undefined,
    columnId: undefined,
  },
);

const sourceFormName = computed({
  get: () => String(props.field.specialSettings.sourceFormName ?? ''),
  set: (v: string) => props.updateValue('specialSettings.sourceFormName', v),
});

/** 已配置的源表单被删除（软删）：显示字段接口返回 SOURCE_FORM_DELETED 时置位 */
const sourceUnavailable = ref(false);

/** 选择数据所在的子表 id；放在主表（含主表多标签页）内时为 null */
const ownerSubformFieldId = computed(() =>
  resolveOwnerSubformFieldId(props.allFields || [], props.field.id),
);

/**
 * 选择数据放在子表内时，源表子表字段是多行值，无法对应到子表的当前行，
 * 因此不作为「显示在表单中」与「填充规则」的候选。
 */
function excludeSourceSubformFields(
  items: FormDesignerDisplayFieldItem[],
): FormDesignerDisplayFieldItem[] {
  if (ownerSubformFieldId.value === null) return items;
  return items.filter((item) => !item.is_subform_container && !item.subform_field_id);
}

const sourceOnlyMode = computed(() => props.variant === 'querySource');
const queryMode = computed(() => props.variant === 'query');
const selectDataMode = computed(() => props.variant === 'default');

const buttonText = computed({
  get: () => String(props.field.specialSettings.buttonText ?? '选择数据'),
  set: (v: string) => props.updateValue('specialSettings.buttonText', v),
});

const allowMultiple = computed({
  get: () => Boolean(props.field.specialSettings.allowMultiple),
  set: (v: boolean) => props.updateValue('specialSettings.allowMultiple', v),
});

const sourcePickerOpen = ref(false);
const sourceTriggerRef = ref<HTMLElement | null>(null);
const sourcePopperWidth = ref(280);
const sourceCategory = ref<'form' | 'aggregate'>('form');
const sourceSearch = ref('');
const sourceLoading = ref(false);
const formSourceItems = ref<FormDesignerDataSourceItem[]>([]);
const displayFieldItems = ref<FormDesignerDisplayFieldItem[]>([]);
const displayFieldsLoading = ref(false);

const visibleSourceOptions = computed(() => {
  if (sourceCategory.value !== 'form') {
    return [] as FormDesignerDataSourceItem[];
  }
  const keyword = sourceSearch.value.trim();
  if (!keyword) return formSourceItems.value;
  return formSourceItems.value.filter((item) => item.name.includes(keyword));
});

function syncSourcePopperWidth(): void {
  const width = sourceTriggerRef.value?.offsetWidth;
  if (width && width > 0) {
    sourcePopperWidth.value = width;
  }
}

async function loadFormSources(): Promise<void> {
  if (!props.systemId || props.systemId <= 0) {
    formSourceItems.value = [];
    return;
  }
  sourceLoading.value = true;
  try {
    const res = await getFormDesignerDataSources({
      system_id: props.systemId,
      category: 'form',
      q: sourceSearch.value.trim() || undefined,
      exclude_column_id: props.columnId,
    });
    formSourceItems.value = res.items ?? [];
  } catch (e) {
    formSourceItems.value = [];
    ElMessage.error(e instanceof Error ? e.message : '加载表单数据源失败');
  } finally {
    sourceLoading.value = false;
  }
}

function chooseSource(item: FormDesignerDataSourceItem): void {
  sourceUnavailable.value = false;
  sourceFormName.value = item.name;
  props.updateValue('specialSettings.sourceColumnId', item.column_id);
  props.updateValue('specialSettings.sourceDefinitionId', item.definition_id);
  props.updateValue('specialSettings.sourceSystemId', item.system_id);
  sourcePickerOpen.value = false;
  props.updateValue('specialSettings.processConfigured', false);
  props.updateValue('specialSettings.selectedDisplayFields', []);
  props.updateValue('specialSettings.selectedDisplayFieldIds', []);
  props.updateValue('specialSettings.filters', []);
  props.updateValue('specialSettings.filterMatchMode', 'all');
  props.updateValue('specialSettings.mappingRules', []);
  props.updateValue('specialSettings.formDisplayFields', []);
  props.updateValue('specialSettings.formDisplayFieldIds', []);
  props.updateValue('specialSettings.formDisplayConfigured', false);
  displayFieldItems.value = [];
}

watch(sourcePickerOpen, (open) => {
  if (open && sourceCategory.value === 'form') {
    loadFormSources().catch(() => {});
  }
});

watch(sourceSearch, () => {
  if (sourcePickerOpen.value && sourceCategory.value === 'form') {
    loadFormSources().catch(() => {});
  }
});

watch(sourceCategory, (cat) => {
  if (sourcePickerOpen.value && cat === 'form') {
    loadFormSources().catch(() => {});
  }
});

const processConfigured = computed({
  get: () => Boolean(props.field.specialSettings.processConfigured),
  set: (v: boolean) => props.updateValue('specialSettings.processConfigured', v),
});

const processDialogOpen = ref(false);
const previewSearch = ref('');
const displayPanelOpen = ref(false);
const displaySearch = ref('');
const filterDialogOpen = ref(false);
const filterDraftMatchMode = ref<FilterMatchMode>('all');
const filterDraftConditions = ref<SelectDataFilterCondition[]>([]);
const fillDialogOpen = ref(false);
const formDisplayDialogOpen = ref(false);
const formDisplaySearch = ref('');

function filterDisplayFieldItems(
  items: FormDesignerDisplayFieldItem[],
  keyword: string,
): FormDesignerDisplayFieldItem[] {
  const trimmed = keyword.trim();
  if (!trimmed) return items;
  const words = trimmed.split(/\s+/).filter(Boolean) as string[];
  return items.filter((item) =>
    words.every(
      (w: string) =>
        item.display_path.includes(w) || item.label.includes(w) || item.code.includes(w),
    ),
  );
}

const selectableDisplayFields = computed(() =>
  displayFieldItems.value.filter((item) => item.selectable),
);

const displayFieldCandidates = computed(() =>
  filterDisplayFieldItems(displayFieldItems.value, displaySearch.value),
);

const selectableDisplayFieldCandidates = computed(() =>
  displayFieldCandidates.value.filter((item) => item.selectable),
);

const selectedDisplayFields = computed<string[]>({
  get: () => {
    const raw = props.field.specialSettings.selectedDisplayFields;
    return Array.isArray(raw) ? (raw as string[]) : [];
  },
  set: (v: string[]) => props.updateValue('specialSettings.selectedDisplayFields', v),
});

const selectedDisplayFieldIds = computed<string[]>({
  get: () => {
    const raw = props.field.specialSettings.selectedDisplayFieldIds;
    return Array.isArray(raw) ? (raw as string[]) : [];
  },
  set: (v: string[]) => props.updateValue('specialSettings.selectedDisplayFieldIds', v),
});

const isAllChecked = computed(() => {
  const list = selectableDisplayFieldCandidates.value;
  if (!list.length) return false;
  return list.every((item) => selectedDisplayFields.value.includes(item.display_path));
});

function toggleCheckAll(v: boolean): void {
  const list = selectableDisplayFieldCandidates.value;
  const paths = new Set(selectedDisplayFields.value);
  const ids = new Set(selectedDisplayFieldIds.value);
  if (!v) {
    for (const item of list) {
      paths.delete(item.display_path);
      ids.delete(item.field_id);
    }
  } else {
    for (const item of list) {
      paths.add(item.display_path);
      ids.add(item.field_id);
    }
  }
  selectedDisplayFields.value = [...paths];
  selectedDisplayFieldIds.value = [...ids];
  processConfigured.value = true;
}

function getSubformChildItems(containerFieldId: string): FormDesignerDisplayFieldItem[] {
  return displayFieldItems.value.filter(
    (item) => item.selectable && item.subform_field_id === containerFieldId,
  );
}

function isSubformContainerChecked(container: FormDesignerDisplayFieldItem): boolean {
  const children = getSubformChildItems(container.field_id);
  if (!children.length) return false;
  return children.every((item) => selectedDisplayFields.value.includes(item.display_path));
}

function isSubformContainerIndeterminate(container: FormDesignerDisplayFieldItem): boolean {
  const children = getSubformChildItems(container.field_id);
  if (!children.length) return false;
  const selectedCount = children.filter((item) =>
    selectedDisplayFields.value.includes(item.display_path),
  ).length;
  return selectedCount > 0 && selectedCount < children.length;
}

function toggleSubformContainer(container: FormDesignerDisplayFieldItem, checked: boolean): void {
  const paths = new Set(selectedDisplayFields.value);
  const ids = new Set(selectedDisplayFieldIds.value);
  for (const item of getSubformChildItems(container.field_id)) {
    if (checked) {
      paths.add(item.display_path);
      ids.add(item.field_id);
    } else {
      paths.delete(item.display_path);
      ids.delete(item.field_id);
    }
  }
  selectedDisplayFields.value = [...paths];
  selectedDisplayFieldIds.value = [...ids];
  processConfigured.value = true;
}

function displayFieldRowLabel(item: FormDesignerDisplayFieldItem): string {
  return item.is_subform_container ? item.label : item.display_path;
}

function toggleField(item: FormDesignerDisplayFieldItem, checked: boolean): void {
  if (!item.selectable) return;
  const paths = new Set(selectedDisplayFields.value);
  const ids = new Set(selectedDisplayFieldIds.value);
  if (checked) {
    paths.add(item.display_path);
    ids.add(item.field_id);
  } else {
    paths.delete(item.display_path);
    ids.delete(item.field_id);
  }
  selectedDisplayFields.value = [...paths];
  selectedDisplayFieldIds.value = [...ids];
  processConfigured.value = true;
}

const formDisplayConfigured = computed({
  get: () => Boolean(props.field.specialSettings.formDisplayConfigured),
  set: (v: boolean) => props.updateValue('specialSettings.formDisplayConfigured', v),
});

const selectedFormDisplayFields = computed<string[]>({
  get: () => {
    const raw = props.field.specialSettings.formDisplayFields;
    return Array.isArray(raw) ? (raw as string[]) : [];
  },
  set: (v: string[]) => props.updateValue('specialSettings.formDisplayFields', v),
});

const selectedFormDisplayFieldIds = computed<string[]>({
  get: () => {
    const raw = props.field.specialSettings.formDisplayFieldIds;
    return Array.isArray(raw) ? (raw as string[]) : [];
  },
  set: (v: string[]) => props.updateValue('specialSettings.formDisplayFieldIds', v),
});

const formDisplayFieldCandidates = computed(() =>
  filterDisplayFieldItems(
    excludeSourceSubformFields(displayFieldItems.value),
    formDisplaySearch.value,
  ),
);

const selectableFormDisplayFieldCandidates = computed(() =>
  formDisplayFieldCandidates.value.filter((item) => item.selectable),
);

const formDisplaySummaryText = computed(() =>
  selectedFormDisplayFields.value.length
    ? `显示 ${selectedFormDisplayFields.value.length} 个字段`
    : '设置显示字段',
);

const isFormDisplayAllChecked = computed(() => {
  const list = selectableFormDisplayFieldCandidates.value;
  if (!list.length) return false;
  return list.every((item) => selectedFormDisplayFields.value.includes(item.display_path));
});

function toggleFormDisplayCheckAll(v: boolean): void {
  const list = selectableFormDisplayFieldCandidates.value;
  const paths = new Set(selectedFormDisplayFields.value);
  const ids = new Set(selectedFormDisplayFieldIds.value);
  if (!v) {
    for (const item of list) {
      paths.delete(item.display_path);
      ids.delete(item.field_id);
    }
  } else {
    for (const item of list) {
      paths.add(item.display_path);
      ids.add(item.field_id);
    }
  }
  selectedFormDisplayFields.value = [...paths];
  selectedFormDisplayFieldIds.value = [...ids];
  formDisplayConfigured.value = paths.size > 0;
}

function toggleFormDisplayField(item: FormDesignerDisplayFieldItem, checked: boolean): void {
  if (!item.selectable) return;
  const paths = new Set(selectedFormDisplayFields.value);
  const ids = new Set(selectedFormDisplayFieldIds.value);
  if (checked) {
    paths.add(item.display_path);
    ids.add(item.field_id);
  } else {
    paths.delete(item.display_path);
    ids.delete(item.field_id);
  }
  selectedFormDisplayFields.value = [...paths];
  selectedFormDisplayFieldIds.value = [...ids];
  formDisplayConfigured.value = paths.size > 0;
}

function isFormDisplaySubformContainerChecked(container: FormDesignerDisplayFieldItem): boolean {
  const children = getSubformChildItems(container.field_id);
  if (!children.length) return false;
  return children.every((item) => selectedFormDisplayFields.value.includes(item.display_path));
}

function isFormDisplaySubformContainerIndeterminate(
  container: FormDesignerDisplayFieldItem,
): boolean {
  const children = getSubformChildItems(container.field_id);
  if (!children.length) return false;
  const selectedCount = children.filter((item) =>
    selectedFormDisplayFields.value.includes(item.display_path),
  ).length;
  return selectedCount > 0 && selectedCount < children.length;
}

function toggleFormDisplaySubformContainer(
  container: FormDesignerDisplayFieldItem,
  checked: boolean,
): void {
  const paths = new Set(selectedFormDisplayFields.value);
  const ids = new Set(selectedFormDisplayFieldIds.value);
  for (const item of getSubformChildItems(container.field_id)) {
    if (checked) {
      paths.add(item.display_path);
      ids.add(item.field_id);
    } else {
      paths.delete(item.display_path);
      ids.delete(item.field_id);
    }
  }
  selectedFormDisplayFields.value = [...paths];
  selectedFormDisplayFieldIds.value = [...ids];
  formDisplayConfigured.value = paths.size > 0;
}

async function openFormDisplayDialog(): Promise<void> {
  await loadDisplayFields();
  if (warnIfSourceUnavailable()) return;
  if (!selectableDisplayFields.value.length) {
    ElMessage.warning('请先选择数据源并确保表单已保存设计');
    return;
  }
  formDisplaySearch.value = '';
  formDisplayDialogOpen.value = true;
}

/** 源表单已删除时提示并返回 true，供各配置入口提前退出 */
function warnIfSourceUnavailable(): boolean {
  if (!sourceUnavailable.value) return false;
  ElMessage.warning(SELECT_DATA_SOURCE_DELETED_MESSAGE);
  return true;
}

function onDisplayFieldsLoadError(error: unknown, silent: boolean): void {
  displayFieldItems.value = [];
  if (isSelectDataSourceDeletedError(error)) {
    sourceUnavailable.value = true;
    return;
  }
  if (!silent) {
    ElMessage.error(error instanceof Error ? error.message : '加载显示字段失败');
  }
}

/** silent：仅探测源表单是否有效（切换控件时），失效靠面板内提示展示，不弹消息 */
async function loadDisplayFields(options: { silent?: boolean } = {}): Promise<void> {
  const columnId = Number(props.field.specialSettings.sourceColumnId ?? 0);
  const systemId = Number(props.field.specialSettings.sourceSystemId ?? props.systemId ?? 0);
  const storedDefId = Number(props.field.specialSettings.sourceDefinitionId ?? 0);

  if (columnId <= 0 && systemId <= 0 && storedDefId <= 0) {
    displayFieldItems.value = [];
    return;
  }

  displayFieldsLoading.value = true;
  try {
    // 优先按栏目解析最新 definition，避免 sourceDefinitionId 仍指向旧版 schema
    let query: Parameters<typeof getFormDesignerDisplayFields>[0] | null = null;
    if (columnId > 0 && systemId > 0) {
      query = { system_id: systemId, column_id: columnId, require_active_column: true };
    } else if (storedDefId > 0) {
      query = { definition_id: storedDefId };
    }
    if (!query) {
      displayFieldItems.value = [];
      return;
    }

    const res = await getFormDesignerDisplayFields(query);
    sourceUnavailable.value = false;
    displayFieldItems.value = res.items ?? [];

    const latestDefId = Number(res.definition_id ?? 0);
    if (latestDefId > 0 && latestDefId !== storedDefId) {
      props.updateValue('specialSettings.sourceDefinitionId', latestDefId);
    }
  } catch (e) {
    onDisplayFieldsLoadError(e, Boolean(options.silent));
  } finally {
    displayFieldsLoading.value = false;
  }
}

function flattenFieldsTree(fields: FieldSchema[], bucket: FieldSchema[] = []): FieldSchema[] {
  for (const f of fields) {
    bucket.push(f);
    if (f.children?.length) flattenFieldsTree(f.children, bucket);
  }
  return bucket;
}

const otherFormFields = computed(() =>
  flattenFieldsTree(props.allFields || []).filter((f) => f.id !== props.field.id),
);

const filterMatchMode = computed<FilterMatchMode>({
  get: () => {
    const raw = props.field.specialSettings.filterMatchMode;
    return raw === 'any' ? 'any' : 'all';
  },
  set: (v: FilterMatchMode) => props.updateValue('specialSettings.filterMatchMode', v),
});

const storedFilters = computed<SelectDataFilterCondition[]>({
  get: () => parseStoredFilters(props.field.specialSettings.filters),
  set: (v: SelectDataFilterCondition[]) => props.updateValue('specialSettings.filters', v),
});

const filterSourceFieldOptions = computed(() => selectableDisplayFields.value);

const currentFormFilterTargets = computed(() =>
  otherFormFields.value.filter((field) => FILTERABLE_FORM_FIELD_TYPES.has(field.type)),
);

function findSourceFieldItem(fieldId: string): FormDesignerDisplayFieldItem | undefined {
  return filterSourceFieldOptions.value.find((item) => item.field_id === fieldId);
}

function filterOperatorOptionsForRow(row: SelectDataFilterCondition): {
  value: FilterOperator;
  label: string;
}[] {
  const source = findSourceFieldItem(row.sourceFieldId);
  return selectDataFilterOperatorsForFieldType(source?.type).map((value) => ({
    value,
    label: SELECT_DATA_FILTER_OPERATOR_LABEL[value],
  }));
}

function normalizeOperatorForSourceField(
  field: FormDesignerDisplayFieldItem | undefined,
  operator: FilterOperator,
): FilterOperator {
  return normalizeSelectDataFilterOperator(field?.type, operator);
}

function defaultOperatorForSourceField(
  field: FormDesignerDisplayFieldItem | undefined,
): FilterOperator {
  return defaultSelectDataFilterOperator(field?.type);
}

function isDateTimeSingleCompareOperator(operator: FilterOperator): boolean {
  return operator === 'eq' || operator === 'ne' || operator === 'gte' || operator === 'lte';
}

function isFilterDateRangeMode(row: SelectDataFilterCondition): boolean {
  return (
    isDateTimeFilterFieldType(findSourceFieldItem(row.sourceFieldId)?.type) &&
    row.operator === 'range'
  );
}

function isFilterStaticDateMode(row: SelectDataFilterCondition): boolean {
  return (
    row.valueType === 'static' &&
    isDateTimeFilterFieldType(findSourceFieldItem(row.sourceFieldId)?.type) &&
    isDateTimeSingleCompareOperator(row.operator)
  );
}

function isFilterNumberRangeMode(row: SelectDataFilterCondition): boolean {
  return selectDataFilterOperatorNeedsNumberRange(
    row.operator,
    findSourceFieldItem(row.sourceFieldId)?.type,
  );
}

/** 区间类运算符没有可引用的表单字段形态，只留固定值，取值类型选择器也就不必出 */
function isFilterForcedStaticMode(row: SelectDataFilterCondition): boolean {
  return isFilterDateRangeMode(row) || isFilterNumberRangeMode(row);
}

function isFilterValueListMode(row: SelectDataFilterCondition): boolean {
  return row.valueType === 'static' && selectDataFilterOperatorNeedsList(row.operator);
}

function filterValueList(row: SelectDataFilterCondition): string[] {
  return parseSelectDataFilterValueList(row.staticValue);
}

function filterNumberRangeAt(row: SelectDataFilterCondition, position: 0 | 1): string {
  return parseSelectDataFilterNumberRangeSlots(row.staticValue)[position];
}

function currentFormFilterTargetsForRow(row: SelectDataFilterCondition): FieldSchema[] {
  if (row.operator === 'range') {
    return otherFormFields.value.filter((field) =>
      ['date_time', 'date_range'].includes(field.type),
    );
  }
  const source = findSourceFieldItem(row.sourceFieldId);
  if (isDateTimeFilterFieldType(source?.type)) {
    return otherFormFields.value.filter((field) => field.type === 'date_time');
  }
  return currentFormFilterTargets.value;
}

function parseFilterDateRange(staticValue: string): [string, string] | undefined {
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
    /* fallback comma split */
  }
  const parts = trimmed
    .split(',')
    .map((part) => part.trim())
    .filter(Boolean);
  if (parts.length >= 2) return [parts[0], parts[1]];
  return undefined;
}

function serializeFilterDateRange(value: [string, string] | null | undefined): string {
  if (!value || value.length < 2) return '';
  const start = String(value[0] ?? '').trim();
  const end = String(value[1] ?? '').trim();
  if (!start || !end) return '';
  return JSON.stringify([start, end]);
}

function resolveValueTypeAfterSourceChange(input: {
  row: SelectDataFilterCondition;
  nextOperator: FilterOperator;
  operatorChanged: boolean;
  target?: FormDesignerDisplayFieldItem;
}): FilterValueType {
  const { row, nextOperator, operatorChanged, target } = input;
  if (nextOperator === 'range' && isDateTimeFilterFieldType(target?.type)) return 'static';
  if (operatorChanged) return 'form_field';
  return row.valueType;
}

const filterCount = computed(() => storedFilters.value.length);

const filterSummaryText = computed(() =>
  filterCount.value ? `已配置 ${filterCount.value} 条` : '添加过滤条件',
);

const queryFilterSummaryText = computed(() =>
  filterCount.value ? '已添加过滤条件' : '添加过滤条件',
);

const queryDisplaySummaryText = computed(() =>
  selectedDisplayFields.value.length
    ? `显示 ${selectedDisplayFields.value.length} 个字段`
    : '设置显示字段',
);

const queryDisplayPanelOpen = ref(false);
const queryDisplayTriggerRef = ref<HTMLElement | null>(null);
const queryDisplayPopperWidth = ref(280);

function syncQueryDisplayPopperWidth(): void {
  const width = queryDisplayTriggerRef.value?.offsetWidth;
  if (width && width > 0) {
    queryDisplayPopperWidth.value = width;
  }
}

watch(queryDisplayPanelOpen, async (open) => {
  if (!open) return;
  syncQueryDisplayPopperWidth();
  displaySearch.value = '';
  await loadDisplayFields();
  if (warnIfSourceUnavailable()) {
    queryDisplayPanelOpen.value = false;
    return;
  }
  if (!selectableDisplayFields.value.length) {
    queryDisplayPanelOpen.value = false;
    ElMessage.warning('请先选择查询表并确保该表单已保存设计');
  }
});

async function openQueryFilterDialog(): Promise<void> {
  await openFilterDialog();
}

function operatorNeedsValue(operator: FilterOperator): boolean {
  return !VALUE_LESS_OPERATORS.has(operator);
}

async function openFilterDialog(): Promise<void> {
  await loadDisplayFields();
  if (warnIfSourceUnavailable()) return;
  if (!filterSourceFieldOptions.value.length) {
    ElMessage.warning('请先选择数据源并确保表单已保存设计');
    return;
  }
  filterDraftMatchMode.value = filterMatchMode.value;
  filterDraftConditions.value = storedFilters.value.map((item) => {
    const source = displayFieldItems.value.find((field) => field.field_id === item.sourceFieldId);
    return {
      ...item,
      operator: normalizeOperatorForSourceField(source, item.operator),
    };
  });
  filterDialogOpen.value = true;
}

function addFilterCondition(): void {
  const first = filterSourceFieldOptions.value[0];
  filterDraftConditions.value = [
    ...filterDraftConditions.value,
    {
      id: createFilterId(),
      sourceFieldId: first?.field_id ?? '',
      sourceDisplayPath: first?.display_path ?? '',
      operator: defaultOperatorForSourceField(first),
      valueType: isDateTimeFilterFieldType(first?.type) ? 'static' : 'form_field',
      targetFieldId: '',
      targetFieldLabel: '',
      staticValue: '',
    },
  ];
}

function removeFilterCondition(index: number): void {
  filterDraftConditions.value = filterDraftConditions.value.filter((_, i) => i !== index);
}

function updateFilterSourceField(index: number, fieldId: string): void {
  const target = findSourceFieldItem(fieldId);
  filterDraftConditions.value = filterDraftConditions.value.map((row, i) => {
    if (i !== index) return row;
    const nextOperator = normalizeOperatorForSourceField(target, row.operator);
    const operatorChanged = nextOperator !== row.operator;
    return {
      ...row,
      sourceFieldId: fieldId,
      sourceDisplayPath: target?.display_path ?? row.sourceDisplayPath,
      operator: nextOperator,
      valueType: resolveValueTypeAfterSourceChange({
        row,
        nextOperator,
        operatorChanged,
        target,
      }),
      targetFieldId: operatorChanged ? '' : row.targetFieldId,
      targetFieldLabel: operatorChanged ? '' : row.targetFieldLabel,
      staticValue: operatorChanged ? '' : row.staticValue,
    };
  });
}

function updateFilterOperator(index: number, operator: FilterOperator): void {
  filterDraftConditions.value = filterDraftConditions.value.map((row, i) => {
    if (i !== index) return row;
    const sourceType = findSourceFieldItem(row.sourceFieldId)?.type;
    const useStaticRange =
      operator === 'range' &&
      (isDateTimeFilterFieldType(sourceType) ||
        selectDataFilterOperatorNeedsNumberRange(operator, sourceType));
    return {
      ...row,
      operator,
      valueType: useStaticRange ? 'static' : row.valueType,
      targetFieldId: '',
      targetFieldLabel: '',
      staticValue: '',
    };
  });
}

function updateFilterValueType(index: number, valueType: FilterValueType): void {
  filterDraftConditions.value = filterDraftConditions.value.map((row, i) =>
    i === index
      ? {
          ...row,
          valueType,
          targetFieldId: valueType === 'form_field' ? row.targetFieldId : '',
          targetFieldLabel: valueType === 'form_field' ? row.targetFieldLabel : '',
          staticValue: valueType === 'static' ? row.staticValue : '',
        }
      : row,
  );
}

function updateFilterTargetField(index: number, fieldId: string): void {
  const row = filterDraftConditions.value[index];
  const target = row
    ? currentFormFilterTargetsForRow(row).find((field) => field.id === fieldId)
    : undefined;
  filterDraftConditions.value = filterDraftConditions.value.map((item, i) =>
    i === index
      ? {
          ...item,
          targetFieldId: fieldId,
          targetFieldLabel: target?.label ?? fieldId,
        }
      : item,
  );
}

function updateFilterStaticDateRange(
  index: number,
  value: [string, string] | null | undefined,
): void {
  filterDraftConditions.value = filterDraftConditions.value.map((row, i) =>
    i === index ? { ...row, staticValue: serializeFilterDateRange(value ?? undefined) } : row,
  );
}

function updateFilterStaticDate(index: number, value: string | null | undefined): void {
  filterDraftConditions.value = filterDraftConditions.value.map((row, i) =>
    i === index ? { ...row, staticValue: String(value ?? '').trim() } : row,
  );
}

function updateFilterStaticList(index: number, list: string[]): void {
  filterDraftConditions.value = filterDraftConditions.value.map((row, i) =>
    i === index ? { ...row, staticValue: serializeSelectDataFilterValueList(list) } : row,
  );
}

function updateFilterStaticNumberRange(
  index: number,
  position: 0 | 1,
  value: number | string | null | undefined,
): void {
  filterDraftConditions.value = filterDraftConditions.value.map((row, i) => {
    if (i !== index) return row;
    const next = parseSelectDataFilterNumberRangeSlots(row.staticValue);
    next[position] = value === null || value === undefined ? '' : String(value).trim();
    return { ...row, staticValue: serializeSelectDataFilterNumberRangeSlots(next) };
  });
}

function updateFilterStaticValue(index: number, value: string): void {
  filterDraftConditions.value = filterDraftConditions.value.map((row, i) =>
    i === index ? { ...row, staticValue: value } : row,
  );
}

function confirmFilterDialog(): void {
  filterMatchMode.value = filterDraftMatchMode.value;
  storedFilters.value = filterDraftConditions.value.map((item) => ({ ...item }));
  processConfigured.value = true;
  filterDialogOpen.value = false;
}

function cancelFilterDialog(): void {
  filterDialogOpen.value = false;
}

const sortField = computed({
  get: () => String(props.field.specialSettings.sortField ?? ''),
  set: (v: string) => {
    props.updateValue('specialSettings.sortField', v);
    processConfigured.value = true;
  },
});

const sortOrder = computed({
  get: () => normalizeSelectDataSortOrder(props.field.specialSettings.sortOrder),
  set: (v: SelectDataSortOrder) => {
    props.updateValue('specialSettings.sortOrder', v);
    processConfigured.value = true;
  },
});

const SORT_ORDER_OPTIONS: { value: SelectDataSortOrder; label: string }[] = [
  { value: 'asc', label: '升序' },
  { value: 'desc', label: '降序' },
];

/**
 * 排序字段只出主表字段：子表列一条记录对应多行，按它排序取哪一行都说不清。
 * 历史配置里若存着子表列，这里保留原值显示，运行时不参与排序。
 */
const sortableDisplayFields = computed(() =>
  selectableDisplayFields.value.filter(
    (item) => !item.subform_field_id && !item.is_subform_container,
  ),
);

const allowCreateSourceData = computed({
  get: () => Boolean(props.field.specialSettings.allowCreateSourceData),
  set: (v: boolean) => {
    props.updateValue('specialSettings.allowCreateSourceData', v);
    processConfigured.value = true;
  },
});

const mappingRules = computed<SelectDataFillMappingRule[]>({
  get: () => parseSelectDataFillRules(props.field.specialSettings.mappingRules),
  set: (v: SelectDataFillMappingRule[]) => {
    props.updateValue('specialSettings.mappingRules', v);
    props.updateValue('specialSettings.processConfigured', true);
  },
});

/** new=完成时自动新建字段作为填充目标；existing=填充到当前表单已有字段 */
type FillTargetMode = 'new' | 'existing';

type FillDraftRule = SelectDataFillMappingRule & { targetMode: FillTargetMode };

const FILL_TARGET_MODE_OPTIONS: { value: FillTargetMode; label: string }[] = [
  { value: 'new', label: '填充到新字段' },
  { value: 'existing', label: '填充到已有字段' },
];

const fillDraftRules = ref<FillDraftRule[]>([]);

const fillSourceFieldOptions = computed(() =>
  excludeSourceSubformFields(displayFieldItems.value).filter(
    (item) => item.selectable && isSelectDataFillSourceType(item.type),
  ),
);

const fillMappingCount = computed(() => mappingRules.value.length);

function resolveSourceSubformFieldId(rule: SelectDataFillMappingRule): string | null {
  const src = fillSourceFieldOptions.value.find((item) => item.field_id === rule.sourceFieldId);
  return src?.subform_field_id ?? null;
}

function buildFillTargetQuery(rule: SelectDataFillMappingRule): {
  allFields: FieldSchema[];
  excludeFieldId: string;
  sourceType: string;
  sourceSubformFieldId: string | null;
  ownerSubformFieldId: string | null;
} {
  return {
    allFields: props.allFields || [],
    excludeFieldId: props.field.id,
    sourceType: rule.sourceType || 'input_text',
    sourceSubformFieldId: resolveSourceSubformFieldId(rule),
    ownerSubformFieldId: ownerSubformFieldId.value,
  };
}

function fillTargetOptionsForRule(rule: SelectDataFillMappingRule): FillTargetFieldOption[] {
  return getFillTargetFieldOptions(buildFillTargetQuery(rule));
}

function findExistingFillTarget(rule: SelectDataFillMappingRule): FillTargetFieldOption | null {
  if (!rule.targetFieldId) return null;
  return fillTargetOptionsForRule(rule).find((field) => field.id === rule.targetFieldId) ?? null;
}

/** 数据源子表字段是多行值，无法对应到单个新字段，只能选已有子表列 */
function canCreateNewTargetField(rule: SelectDataFillMappingRule): boolean {
  return Boolean(props.createFieldAfter) && !resolveSourceSubformFieldId(rule);
}

/** 新建字段名取数据源字段名（子表字段取「子表.字段」的字段段） */
function newTargetFieldLabel(rule: SelectDataFillMappingRule): string {
  const src = fillSourceFieldOptions.value.find((item) => item.field_id === rule.sourceFieldId);
  const path = String(src?.display_path ?? rule.sourceDisplayPath ?? '').trim();
  const dotIndex = path.lastIndexOf('.');
  const leaf = dotIndex === -1 ? path : path.slice(dotIndex + 1);
  return leaf || '填充字段';
}

function toDraftRule(rule: SelectDataFillMappingRule): FillDraftRule {
  const targetMode: FillTargetMode =
    rule.targetFieldId || !canCreateNewTargetField(rule) ? 'existing' : 'new';
  return { ...rule, targetMode };
}

function toMappingRule(draft: FillDraftRule): SelectDataFillMappingRule {
  const { targetMode: _targetMode, ...rule } = draft;
  return rule;
}

function updateFillTargetMode(index: number, targetMode: FillTargetMode): void {
  fillDraftRules.value = fillDraftRules.value.map((row, i) =>
    i === index ? { ...row, targetMode, targetFieldId: '', targetFieldLabel: '' } : row,
  );
}

function hydrateFillRules(rules: SelectDataFillMappingRule[]): SelectDataFillMappingRule[] {
  return rules.map((rule) => {
    let sourceFieldId = rule.sourceFieldId;
    let sourceDisplayPath = rule.sourceDisplayPath;
    let sourceType = rule.sourceType;
    if (!sourceFieldId && sourceDisplayPath) {
      const src = fillSourceFieldOptions.value.find(
        (item) => item.display_path === sourceDisplayPath,
      );
      if (src) {
        sourceFieldId = src.field_id;
        sourceDisplayPath = src.display_path;
        sourceType = src.type;
      }
    } else if (sourceFieldId) {
      const src = fillSourceFieldOptions.value.find((item) => item.field_id === sourceFieldId);
      if (src) {
        sourceDisplayPath = src.display_path;
        sourceType = src.type;
      }
    }

    let targetFieldId = rule.targetFieldId;
    let targetFieldLabel = rule.targetFieldLabel;
    const targetOptions = getFillTargetFieldOptions(
      buildFillTargetQuery({ ...rule, sourceFieldId, sourceType }),
    );
    if (!targetFieldId && targetFieldLabel) {
      const tgt = targetOptions.find(
        (field) =>
          field.displayLabel === targetFieldLabel ||
          field.label === targetFieldLabel ||
          field.id === targetFieldLabel,
      );
      if (tgt) {
        targetFieldId = tgt.id;
        targetFieldLabel = tgt.displayLabel;
      }
    } else if (targetFieldId) {
      const tgt = targetOptions.find((field) => field.id === targetFieldId);
      if (tgt) targetFieldLabel = tgt.displayLabel;
    }

    return {
      ...rule,
      sourceFieldId,
      sourceDisplayPath,
      sourceType,
      targetFieldId,
      targetFieldLabel,
    };
  });
}

async function openFillDialog(): Promise<void> {
  await loadDisplayFields();
  if (warnIfSourceUnavailable()) return;
  if (!fillSourceFieldOptions.value.length) {
    ElMessage.warning('请先选择数据源并确保表单已保存设计');
    return;
  }
  const drafts = hydrateFillRules(mappingRules.value).map((item) => toDraftRule(item));
  // 子表内：源表子表字段已不可选，历史规则在运行时也填不下去，打开时直接剔除
  fillDraftRules.value =
    ownerSubformFieldId.value === null
      ? drafts
      : drafts.filter((rule) =>
          fillSourceFieldOptions.value.some((item) => item.field_id === rule.sourceFieldId),
        );
  fillDialogOpen.value = true;
}

function addMappingRow(): void {
  const first = fillSourceFieldOptions.value[0];
  fillDraftRules.value = [
    ...fillDraftRules.value,
    toDraftRule({
      id: createSelectDataFillRuleId(),
      sourceFieldId: first?.field_id ?? '',
      sourceDisplayPath: first?.display_path ?? '',
      sourceType: first?.type ?? 'input_text',
      targetFieldId: '',
      targetFieldLabel: '',
    }),
  ];
}

function updateFillSourceField(index: number, fieldId: string): void {
  const src = fillSourceFieldOptions.value.find((item) => item.field_id === fieldId);
  fillDraftRules.value = fillDraftRules.value.map((row, i) => {
    if (i !== index) return row;
    const next: FillDraftRule = {
      ...row,
      sourceFieldId: fieldId,
      sourceDisplayPath: src?.display_path ?? row.sourceDisplayPath,
      sourceType: src?.type ?? row.sourceType,
    };
    if (next.targetMode === 'new' && !canCreateNewTargetField(next)) next.targetMode = 'existing';
    if (next.targetFieldId) {
      const stillValid = fillTargetOptionsForRule(next).some(
        (field) => field.id === next.targetFieldId,
      );
      if (!stillValid) {
        next.targetFieldId = '';
        next.targetFieldLabel = '';
      }
    }
    return next;
  });
}

function updateMappingTarget(index: number, targetFieldId: string): void {
  const rule = fillDraftRules.value[index];
  if (!rule) return;
  const target = fillTargetOptionsForRule(rule).find((field) => field.id === targetFieldId);
  fillDraftRules.value = fillDraftRules.value.map((row, i) =>
    i === index
      ? {
          ...row,
          targetFieldId,
          targetFieldLabel: target?.displayLabel ?? targetFieldId,
        }
      : row,
  );
}

function removeMappingRow(index: number): void {
  fillDraftRules.value = fillDraftRules.value.filter((_, i) => i !== index);
}

function confirmFillDialog(): void {
  const drafts = fillDraftRules.value;
  const incomplete = drafts.some((row) => {
    if (!row.sourceFieldId) return true;
    return row.targetMode === 'existing' && !findExistingFillTarget(row);
  });
  if (incomplete) {
    ElMessage.warning('请为每条规则选择数据源字段与填充目标');
    return;
  }
  if (drafts.some((row) => row.targetMode === 'new') && !props.createFieldAfter) {
    ElMessage.warning('当前环境不支持自动生成字段，请改为填充到已有字段');
    return;
  }

  const nextRules: SelectDataFillMappingRule[] = [];
  // 新字段依次插在选择数据字段之后，保持与规则相同的左右顺序
  let insertAfterFieldId = props.field.id;

  for (const row of drafts) {
    if (row.targetMode === 'existing') {
      const target = findExistingFillTarget(row);
      nextRules.push(
        toMappingRule({
          ...row,
          targetFieldId: target?.id ?? '',
          targetFieldLabel: target?.displayLabel ?? '',
        }),
      );
    } else {
      const created = props.createFieldAfter?.(insertAfterFieldId, {
        type: resolveFillTargetFieldType(row.sourceType),
        label: newTargetFieldLabel(row),
      });
      if (!created) {
        ElMessage.error('自动生成字段失败，请改为填充到已有字段');
        return;
      }
      insertAfterFieldId = created.id;
      nextRules.push(
        toMappingRule({ ...row, targetFieldId: created.id, targetFieldLabel: created.label }),
      );
    }
  }

  mappingRules.value = nextRules;
  processConfigured.value = true;
  fillDialogOpen.value = false;
}

function cancelFillDialog(): void {
  fillDialogOpen.value = false;
}

type PreviewTableColumn = {
  key: string;
  label: string;
};

type PreviewTableHeaderGroup =
  | { kind: 'root'; column: PreviewTableColumn }
  | { kind: 'subform'; label: string; subformFieldId: string; columns: PreviewTableColumn[] };

const selectedDisplayFieldItems = computed(() => {
  const pathSet = new Set(selectedDisplayFields.value);
  return displayFieldItems.value.filter(
    (item) => item.selectable && pathSet.has(item.display_path),
  );
});

/** 预览表列分组：主表单列；子表字段合并为分组表头 */
const previewTableGroups = computed<PreviewTableHeaderGroup[]>(() => {
  const items = selectedDisplayFieldItems.value;
  if (!items.length) return [];

  const subformContainers = new Map<string, FormDesignerDisplayFieldItem>();
  for (const item of displayFieldItems.value) {
    if (item.is_subform_container) {
      subformContainers.set(item.field_id, item);
    }
  }

  const groups: PreviewTableHeaderGroup[] = [];
  for (const item of items) {
    if (item.subform_field_id) {
      const last = groups[groups.length - 1];
      const column: PreviewTableColumn = { key: item.display_path, label: item.label };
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
        column: { key: item.display_path, label: item.label },
      });
    }
  }
  return groups;
});

const previewFlatColumns = computed(() => {
  const cols: PreviewTableColumn[] = [];
  for (const group of previewTableGroups.value) {
    if (group.kind === 'root') cols.push(group.column);
    else cols.push(...group.columns);
  }
  return cols;
});

const previewHasGroupedHeader = computed(() =>
  previewTableGroups.value.some((group) => group.kind === 'subform'),
);

const processPreviewRows = computed(() => {
  const cols = previewFlatColumns.value;
  if (!cols.length) return [];
  const getVal = (kind: 'A' | 'B' | 'C') => `字段值${kind}`;
  const base = (['A', 'B', 'C'] as const).map((kind) =>
    Object.fromEntries(cols.map((col) => [col.key, getVal(kind)])),
  ) as Array<Record<string, string>>;
  const kw = previewSearch.value.trim();
  if (!kw) return base;
  return base.filter((row: Record<string, string>) =>
    Object.values(row).some((v: unknown) => String(v).includes(kw)),
  );
});

function openProcessDialog(): void {
  if (warnIfSourceUnavailable()) return;
  processDialogOpen.value = true;
}

watch(processDialogOpen, async (open: boolean) => {
  if (open) {
    await loadDisplayFields();
    if (warnIfSourceUnavailable()) processDialogOpen.value = false;
  }
});

watch(
  [
    () => props.field.id,
    () => props.field.specialSettings.sourceSystemId,
    () => props.field.specialSettings.sourceColumnId,
  ],
  () => {
    sourceUnavailable.value = false;
    if (Number(props.field.specialSettings.sourceColumnId ?? 0) > 0) {
      loadDisplayFields({ silent: true });
    }
  },
  { immediate: true },
);

watch(displayPanelOpen, (open: boolean) => {
  if (open && processDialogOpen.value) {
    loadDisplayFields().catch(() => {});
  }
});
</script>

<template>
  <div class="selectdata-special">
    <!-- 与 表单设计器.html 右侧「类型专属」select_data / relation_data 块一致 -->
    <div class="selectdata-special__block">
      <div class="selectdata-special__label">
        <span class="selectdata-special__req">*</span>
        {{ queryMode || sourceOnlyMode ? '查询表' : '数据源' }}
      </div>
      <ElPopover
        v-model:visible="sourcePickerOpen"
        class="selectdata-special__source-popover"
        trigger="click"
        placement="bottom-start"
        :teleported="true"
        :show-arrow="false"
        :offset="8"
        :width="sourcePopperWidth"
        popper-class="selectdata-source-popper"
        @show="syncSourcePopperWidth"
      >
        <template #reference>
          <div ref="sourceTriggerRef" class="selectdata-special__source-trigger" data-ai="source.trigger">
            <span :class="{ 'selectdata-special__source-placeholder': !sourceFormName }">
              {{ sourceFormName || '请选择数据源表单'
              }}{{ sourceUnavailable && sourceFormName ? '（已删除）' : '' }}
            </span>
            <span>{{ sourcePickerOpen ? '⌃' : '⌄' }}</span>
          </div>
        </template>
        <div class="selectdata-special__source-panel">
          <div class="selectdata-special__source-search">
            <span>⌕</span>
            <ElInput v-model="sourceSearch" placeholder="搜索" />
          </div>
          <div class="selectdata-special__source-tabs">
            <button
              type="button"
              class="selectdata-special__source-tab"
              :class="{ active: sourceCategory === 'form' }"
              @click="sourceCategory = 'form'"
            >
              表单
            </button>
            <button
              type="button"
              class="selectdata-special__source-tab"
              :class="{ active: sourceCategory === 'aggregate' }"
              @click="sourceCategory = 'aggregate'"
            >
              聚合表
            </button>
          </div>
          <div class="selectdata-special__source-list">
            <div v-if="sourceCategory === 'aggregate'" class="selectdata-special__source-empty">
              聚合表数据源接口尚未接入
            </div>
            <div v-else-if="!systemId" class="selectdata-special__source-empty">
              缺少系统 id，请从 Cube 进入设计器
            </div>
            <div v-else-if="sourceLoading" class="selectdata-special__source-empty">加载中…</div>
            <div v-else-if="!visibleSourceOptions.length" class="selectdata-special__source-empty">
              暂无表单栏目
            </div>
            <button
              v-for="opt in visibleSourceOptions"
              :key="opt.column_id"
              :data-ai-source="opt.column_id"
              :data-ai-source-name="opt.name"
              type="button"
              class="selectdata-special__source-option"
              :class="{ active: sourceFormName === opt.name }"
              @click="chooseSource(opt)"
            >
              <span class="selectdata-special__source-icon">▦</span>
              <span>{{ opt.name }}</span>
              <span v-if="!opt.has_definition" class="selectdata-special__source-tag">未设计</span>
            </button>
          </div>
        </div>
      </ElPopover>
      <div v-if="sourceUnavailable" class="selectdata-special__source-invalid" role="alert">
        {{ SELECT_DATA_SOURCE_DELETED_MESSAGE }}
      </div>
    </div>

    <template v-if="queryMode">
      <div class="selectdata-special__block">
        <div class="selectdata-special__label">
          <span class="selectdata-special__req">*</span>
          查询结果的展示效果
        </div>
        <div class="selectdata-special__label selectdata-special__label--sub">查询数据条数</div>
        <div class="query-result-mode">
          <button
            type="button"
            class="query-result-mode__btn"
            :class="{ active: !allowMultiple }"
            @click="allowMultiple = false"
          >
            单条
          </button>
          <button
            type="button"
            class="query-result-mode__btn"
            :class="{ active: allowMultiple }"
            @click="allowMultiple = true"
          >
            多条
          </button>
        </div>
      </div>

      <div class="selectdata-special__block">
        <div class="selectdata-special__label">
          <span class="selectdata-special__req">*</span>
          显示哪些字段
        </div>
        <ElPopover
          v-model:visible="queryDisplayPanelOpen"
          class="selectdata-special__display-popover"
          trigger="click"
          placement="bottom-start"
          :teleported="true"
          :show-arrow="false"
          :offset="8"
          :width="queryDisplayPopperWidth"
          popper-class="selectdata-source-popper"
          @show="syncQueryDisplayPopperWidth"
        >
          <template #reference>
            <div
              ref="queryDisplayTriggerRef"
              class="selectdata-special__trigger selectdata-special__trigger--link"
            >
              <span>{{ queryDisplaySummaryText }}</span>
              <span class="selectdata-special__chev">✎</span>
            </div>
          </template>
          <div class="selectdata-process__display-panel query-display-panel">
            <ElInput v-model="displaySearch" placeholder="搜索（多个关键词用空格隔开）" />
            <div v-if="displayFieldsLoading" class="selectdata-process__display-loading">
              加载字段中…
            </div>
            <template v-else>
              <label class="selectdata-process__display-row">
                <ElCheckbox
                  :model-value="isAllChecked"
                  :disabled="!selectableDisplayFieldCandidates.length"
                  @update:model-value="toggleCheckAll(Boolean($event))"
                />
                全选
              </label>
              <label
                v-for="item in displayFieldCandidates"
                :key="item.field_id"
                class="selectdata-process__display-row"
                :class="{ 'selectdata-process__display-row--container': item.is_subform_container }"
                :style="{ paddingLeft: `${8 + item.depth * 16}px` }"
              >
                <ElCheckbox
                  v-if="item.is_subform_container"
                  :model-value="isSubformContainerChecked(item)"
                  :indeterminate="isSubformContainerIndeterminate(item)"
                  @update:model-value="toggleSubformContainer(item, Boolean($event))"
                />
                <ElCheckbox
                  v-else
                  :model-value="selectedDisplayFields.includes(item.display_path)"
                  :disabled="!item.selectable"
                  @update:model-value="toggleField(item, Boolean($event))"
                />
                {{ displayFieldRowLabel(item) }}
              </label>
              <div v-if="!displayFieldCandidates.length" class="selectdata-process__display-empty">
                {{ displayFieldItems.length ? '无匹配字段' : '请先选择查询表' }}
              </div>
            </template>
          </div>
        </ElPopover>
      </div>

      <div class="selectdata-special__block">
        <div class="selectdata-special__label">
          <span class="selectdata-special__req">*</span>
          展示哪些数据
        </div>
        <div
          class="selectdata-special__trigger selectdata-special__trigger--link"
          @click="openQueryFilterDialog"
        >
          <span>{{ queryFilterSummaryText }}</span>
          <span class="selectdata-special__chev">✎</span>
        </div>
      </div>

      <div v-if="allowMultiple" class="selectdata-special__block">
        <div class="selectdata-special__label">排序</div>
        <ElSelect v-model="sortField" class="w-full" placeholder="请选择排序字段" clearable>
          <ElOption
            v-for="item in selectableDisplayFields"
            :key="item.field_id"
            :label="item.display_path"
            :value="item.display_path"
          />
        </ElSelect>
      </div>
    </template>

    <template v-if="selectDataMode">
      <div class="selectdata-special__block">
        <div class="selectdata-special__title">数据选择过程</div>
        <div
          class="selectdata-special__trigger"
          :class="{ muted: !processConfigured }"
          @click="openProcessDialog"
          data-ai="source.process"
        >
          <span>{{ processConfigured ? '已设置' : '未设置' }}</span>
          <span>✎</span>
        </div>
      </div>

      <div class="selectdata-special__block">
        <div class="selectdata-special__title">数据选择后</div>
        <div class="selectdata-special__label selectdata-special__label--sub">显示在表单中</div>
        <div
          class="selectdata-special__trigger selectdata-special__trigger--link"
          @click="openFormDisplayDialog"
          data-ai="source.form-display"
        >
          <span>{{ formDisplaySummaryText }}</span>
          <span class="selectdata-special__chev">›</span>
        </div>
        <div class="selectdata-special__label selectdata-special__label--sub">填充到表单字段</div>
        <div
          class="selectdata-special__trigger selectdata-special__trigger--link"
          @click="openFillDialog"
          data-ai="source.fill"
        >
          <span>
            {{ fillMappingCount ? `已配置 ${fillMappingCount} 条填充规则` : '填充规则设置' }}
          </span>
          <span class="selectdata-special__chev">›</span>
        </div>
      </div>

      <!-- 数据选择过程（与 HTML selectDataProcessModal 右侧 + 左侧预览一致） -->
      <ElDialog
        v-model="processDialogOpen"
        title="数据选择过程"
        width="980px"
        destroy-on-close
        @closed="displayPanelOpen = false"
      >
        <div class="selectdata-process">
          <div class="selectdata-process__main">
            <div class="selectdata-process__toolbar">
              <div class="selectdata-process__search">
                <span>⌕</span>
                <ElInput v-model="previewSearch" placeholder="搜索数据" />
              </div>
              <button type="button" class="selectdata-process__btn" @click="openFilterDialog">
                筛选
              </button>
            </div>

            <div v-if="selectedDisplayFields.length" class="selectdata-process__table-wrap">
              <div class="selectdata-process__table-scroll">
                <table class="selectdata-process__table">
                  <thead>
                    <template v-if="previewHasGroupedHeader">
                      <tr>
                        <template v-for="(group, gi) in previewTableGroups" :key="`g-${gi}`">
                          <th
                            v-if="group.kind === 'root'"
                            rowspan="2"
                            class="selectdata-process__th-root"
                          >
                            {{ group.column.label }}
                          </th>
                          <th
                            v-else
                            :colspan="group.columns.length"
                            class="selectdata-process__th-group"
                          >
                            {{ group.label }}
                          </th>
                        </template>
                      </tr>
                      <tr>
                        <template v-for="(group, gi) in previewTableGroups" :key="`sg-${gi}`">
                          <template v-if="group.kind === 'subform'">
                            <th
                              v-for="col in group.columns"
                              :key="col.key"
                              class="selectdata-process__th-sub"
                            >
                              {{ col.label }}
                            </th>
                          </template>
                        </template>
                      </tr>
                    </template>
                    <tr v-else>
                      <th v-for="col in previewFlatColumns" :key="col.key">{{ col.label }}</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="(row, idx) in processPreviewRows" :key="idx">
                      <td v-for="col in previewFlatColumns" :key="col.key">
                        {{ row[col.key] || '' }}
                      </td>
                    </tr>
                    <tr v-if="!processPreviewRows.length">
                      <td :colspan="previewFlatColumns.length">
                        <div class="selectdata-process__empty">没有可选择的数据</div>
                      </td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </div>
            <div v-else class="selectdata-process__empty">
              <div>
                <div class="selectdata-process__empty-icon">⛯</div>
                <div>请选择右侧显示字段</div>
              </div>
            </div>
          </div>

          <div class="selectdata-process__side">
            <div class="selectdata-process__item">
              <div class="selectdata-process__label">按钮文字</div>
              <PropertyTextInput v-model="buttonText" placeholder="选择数据" />
            </div>

            <div class="selectdata-process__item">
              <div class="selectdata-process__label">选择数据时的显示字段</div>
              <div
                class="selectdata-process__trigger"
                @click="displayPanelOpen = !displayPanelOpen"
                data-ai="source.columns"
              >
                <span>显示 {{ selectedDisplayFields.length }} 个字段</span>
                <span>✎</span>
              </div>
              <div
                v-if="displayPanelOpen"
                class="selectdata-process__display-panel selectdata-process__display-panel--inline"
              >
                <ElInput v-model="displaySearch" placeholder="搜索（多个关键词用空格隔开）" />
                <div v-if="displayFieldsLoading" class="selectdata-process__display-loading">
                  加载字段中…
                </div>
                <template v-else>
                  <label class="selectdata-process__display-row">
                    <ElCheckbox
                      :model-value="isAllChecked"
                      :disabled="!selectableDisplayFieldCandidates.length"
                      @update:model-value="toggleCheckAll(Boolean($event))"
                    />
                    全选
                  </label>
                  <label
                    v-for="item in displayFieldCandidates"
                    :key="item.field_id"
                    :data-ai-process-field="item.display_path"
                    class="selectdata-process__display-row"
                    :class="{
                      'selectdata-process__display-row--container': item.is_subform_container,
                    }"
                    :style="{ paddingLeft: `${8 + item.depth * 16}px` }"
                  >
                    <ElCheckbox
                      v-if="item.is_subform_container"
                      :model-value="isSubformContainerChecked(item)"
                      :indeterminate="isSubformContainerIndeterminate(item)"
                      @update:model-value="toggleSubformContainer(item, Boolean($event))"
                    />
                    <ElCheckbox
                      v-else
                      :model-value="selectedDisplayFields.includes(item.display_path)"
                      :disabled="!item.selectable"
                      @update:model-value="toggleField(item, Boolean($event))"
                    />
                    {{ displayFieldRowLabel(item) }}
                  </label>
                  <div
                    v-if="!displayFieldCandidates.length"
                    class="selectdata-process__display-empty"
                  >
                    {{ displayFieldItems.length ? '无匹配字段' : '请先选择数据源表单' }}
                  </div>
                </template>
                <div class="selectdata-process__tip">
                  开启后可添加筛选字段，表格左侧会显示字段值供成员快速选择。
                </div>
              </div>
            </div>

            <div class="selectdata-process__item">
              <div class="selectdata-process__label">数据过滤</div>
              <div class="selectdata-process__trigger" @click="openFilterDialog">
                <span>{{ filterSummaryText }}</span>
                <span>✎</span>
              </div>
            </div>

            <div class="selectdata-process__item">
              <div class="selectdata-process__label">数据排序规则</div>
              <div class="selectdata-process__sort">
                <ElSelect
                  v-model="sortField"
                  class="selectdata-process__sort-field"
                  placeholder="请选择排序字段"
                  filterable
                  clearable
                >
                  <ElOption
                    v-for="item in sortableDisplayFields"
                    :key="item.field_id"
                    :label="item.display_path"
                    :value="item.display_path"
                  />
                </ElSelect>
                <ElSelect
                  v-model="sortOrder"
                  class="selectdata-process__sort-order"
                  :disabled="!sortField"
                >
                  <ElOption
                    v-for="opt in SORT_ORDER_OPTIONS"
                    :key="opt.value"
                    :label="opt.label"
                    :value="opt.value"
                  />
                </ElSelect>
              </div>
            </div>

            <div class="selectdata-process__item">
              <div class="selectdata-special__switch-row">
                <span class="selectdata-special__switch-label">允许新增数据源表数据</span>
                <PropertySwitch v-model="allowCreateSourceData" />
              </div>
            </div>
          </div>
        </div>
        <template #footer>
          <ElButton @click="processDialogOpen = false">关闭</ElButton>
        </template>
      </ElDialog>

      <ElDialog
        v-model="formDisplayDialogOpen"
        title="设置显示字段"
        width="520px"
        destroy-on-close
        class="selectdata-form-display-dialog"
      >
        <div class="selectdata-form-display">
          <p class="selectdata-form-display__desc">
            选择数据后，在表单中只读展示以下字段（显示在表单中）。
          </p>
          <div class="selectdata-form-display__summary">
            <span>显示 {{ selectedFormDisplayFields.length }} 个字段</span>
          </div>
          <ElInput
            v-model="formDisplaySearch"
            placeholder="搜索（多个关键词用空格隔开）"
            class="selectdata-form-display__search"
          />
          <div v-if="displayFieldsLoading" class="selectdata-process__display-loading">
            加载字段中…
          </div>
          <div v-else class="selectdata-form-display__panel">
            <label class="selectdata-process__display-row">
              <ElCheckbox
                :model-value="isFormDisplayAllChecked"
                :disabled="!selectableFormDisplayFieldCandidates.length"
                @update:model-value="toggleFormDisplayCheckAll(Boolean($event))"
              />
              全选
            </label>
            <label
              v-for="item in formDisplayFieldCandidates"
              :key="item.field_id"
              :data-ai-display-field="item.display_path"
              class="selectdata-process__display-row"
              :class="{ 'selectdata-process__display-row--container': item.is_subform_container }"
              :style="{ paddingLeft: `${8 + item.depth * 16}px` }"
            >
              <ElCheckbox
                v-if="item.is_subform_container"
                :model-value="isFormDisplaySubformContainerChecked(item)"
                :indeterminate="isFormDisplaySubformContainerIndeterminate(item)"
                @update:model-value="toggleFormDisplaySubformContainer(item, Boolean($event))"
              />
              <ElCheckbox
                v-else
                :model-value="selectedFormDisplayFields.includes(item.display_path)"
                :disabled="!item.selectable"
                @update:model-value="toggleFormDisplayField(item, Boolean($event))"
              />
              {{ displayFieldRowLabel(item) }}
            </label>
            <div
              v-if="!formDisplayFieldCandidates.length"
              class="selectdata-process__display-empty"
            >
              {{ displayFieldItems.length ? '无匹配字段' : '请先选择数据源表单' }}
            </div>
          </div>
        </div>
        <template #footer>
          <ElButton @click="formDisplayDialogOpen = false">完成</ElButton>
        </template>
      </ElDialog>

      <!-- 与 HTML selectDataFillModal 一致 -->
      <ElDialog v-model="fillDialogOpen" title="填充规则设置" width="720px" destroy-on-close>
        <div class="fill-modal">
          <p class="fill-modal__tip">
            选择数据后，将按以下规则把所选字段的值填充到当前表单字段。可选择自动新建字段，新字段会创建在选择数据所在位置之后（选择数据在子表内时即为同一子表的新列）。
          </p>
          <ElButton size="small" text type="primary" class="fill-modal__add" @click="addMappingRow">
            ＋ 选择字段
          </ElButton>
          <div v-if="fillDraftRules.length" class="fill-modal__list">
            <div v-for="(rule, index) in fillDraftRules" :key="rule.id" class="fill-modal__row">
              <ElSelect
                :model-value="rule.sourceFieldId"
                class="fill-modal__source"
                placeholder="请选择数据源字段"
                filterable
                @update:model-value="updateFillSourceField(index, String($event ?? ''))"
              >
                <ElOption
                  v-for="item in fillSourceFieldOptions"
                  :key="item.field_id"
                  :label="item.display_path"
                  :value="item.field_id"
                  :style="{ paddingLeft: `${8 + item.depth * 16}px` }"
                />
              </ElSelect>
              <span class="fill-modal__mid">的值</span>
              <ElSelect
                :model-value="rule.targetMode"
                class="fill-modal__mode"
                :disabled="!rule.sourceFieldId"
                @update:model-value="updateFillTargetMode(index, $event as 'new' | 'existing')"
              >
                <ElOption
                  v-for="opt in FILL_TARGET_MODE_OPTIONS"
                  :key="opt.value"
                  :label="opt.label"
                  :value="opt.value"
                  :disabled="opt.value === 'new' && !canCreateNewTargetField(rule)"
                />
              </ElSelect>
              <ElSelect
                v-if="rule.targetMode === 'existing'"
                :model-value="rule.targetFieldId || undefined"
                class="fill-modal__target"
                placeholder="请选择当前表单字段"
                filterable
                clearable
                :disabled="!rule.sourceFieldId"
                @update:model-value="updateMappingTarget(index, String($event ?? ''))"
              >
                <ElOption
                  v-for="targetField in fillTargetOptionsForRule(rule)"
                  :key="targetField.id"
                  :label="targetField.displayLabel"
                  :value="targetField.id"
                />
              </ElSelect>
              <span v-else class="fill-modal__new-hint">
                完成后新建字段「{{ newTargetFieldLabel(rule) }}」
              </span>
              <ElButton text type="danger" @click="removeMappingRow(index)">删除</ElButton>
            </div>
          </div>
          <div v-else class="fill-modal__empty">点击「选择字段」添加填充规则</div>
        </div>
        <template #footer>
          <ElButton @click="cancelFillDialog">取消</ElButton>
          <ElButton type="primary" @click="confirmFillDialog">完成</ElButton>
        </template>
      </ElDialog>
    </template>

    <ElDialog
      v-if="selectDataMode || queryMode"
      v-model="filterDialogOpen"
      title="添加过滤条件"
      width="720px"
      destroy-on-close
      class="selectdata-filter-dialog"
    >
      <div class="selectdata-filter">
        <p class="selectdata-filter__desc">
          {{ queryMode ? '添加过滤条件来限定查询数据范围' : '添加过滤条件来限定可选数据范围' }}
        </p>

        <div class="selectdata-filter__logic">
          <span>符合以下</span>
          <ElSelect v-model="filterDraftMatchMode" class="selectdata-filter__logic-select">
            <ElOption
              v-for="opt in FILTER_MATCH_OPTIONS"
              :key="opt.value"
              :label="opt.label"
              :value="opt.value"
            />
          </ElSelect>
          <span>条件的数据</span>
        </div>

        <div class="selectdata-filter__add-wrap">
          <ElButton size="small" text type="primary" @click="addFilterCondition">
            ＋ 添加过滤条件
          </ElButton>
        </div>

        <div v-if="filterDraftConditions.length" class="selectdata-filter__list">
          <div
            v-for="(row, index) in filterDraftConditions"
            :key="row.id"
            class="selectdata-filter__row"
          >
            <ElSelect
              :model-value="row.sourceFieldId"
              class="selectdata-filter__field"
              placeholder="请选择数据源字段"
              filterable
              @update:model-value="updateFilterSourceField(index, String($event ?? ''))"
            >
              <ElOption
                v-for="item in filterSourceFieldOptions"
                :key="item.field_id"
                :label="item.display_path"
                :value="item.field_id"
              />
            </ElSelect>

            <ElSelect
              :model-value="row.operator"
              class="selectdata-filter__operator"
              @update:model-value="updateFilterOperator(index, $event as FilterOperator)"
            >
              <ElOption
                v-for="opt in filterOperatorOptionsForRow(row)"
                :key="opt.value"
                :label="opt.label"
                :value="opt.value"
              />
            </ElSelect>

            <template v-if="operatorNeedsValue(row.operator)">
              <ElSelect
                v-if="!isFilterForcedStaticMode(row)"
                :model-value="row.valueType"
                class="selectdata-filter__value-type"
                @update:model-value="updateFilterValueType(index, $event as FilterValueType)"
              >
                <ElOption
                  v-for="opt in FILTER_VALUE_TYPE_OPTIONS"
                  :key="opt.value"
                  :label="opt.label"
                  :value="opt.value"
                />
              </ElSelect>

              <div v-if="isFilterNumberRangeMode(row)" class="selectdata-filter__number-range">
                <ElInput
                  :model-value="filterNumberRangeAt(row, 0)"
                  type="number"
                  placeholder="最小值"
                  @update:model-value="updateFilterStaticNumberRange(index, 0, $event)"
                />
                <span class="selectdata-filter__range-sep">~</span>
                <ElInput
                  :model-value="filterNumberRangeAt(row, 1)"
                  type="number"
                  placeholder="最大值"
                  @update:model-value="updateFilterStaticNumberRange(index, 1, $event)"
                />
              </div>
              <ElDatePicker
                v-else-if="isFilterDateRangeMode(row)"
                :model-value="parseFilterDateRange(row.staticValue)"
                type="daterange"
                range-separator="~"
                start-placeholder="开始时间"
                end-placeholder="结束时间"
                value-format="YYYY-MM-DD"
                class="selectdata-filter__target"
                @update:model-value="
                  updateFilterStaticDateRange(index, $event as [string, string] | null | undefined)
                "
              />
              <ElSelect
                v-else-if="row.valueType === 'form_field'"
                :model-value="row.targetFieldId"
                class="selectdata-filter__target"
                placeholder="请选择当前表单字段"
                filterable
                clearable
                @update:model-value="updateFilterTargetField(index, String($event ?? ''))"
              >
                <ElOption
                  v-for="targetField in currentFormFilterTargetsForRow(row)"
                  :key="targetField.id"
                  :label="targetField.label || targetField.id"
                  :value="targetField.id"
                />
              </ElSelect>
              <ElDatePicker
                v-else-if="isFilterStaticDateMode(row)"
                :model-value="row.staticValue || undefined"
                type="date"
                placeholder="请选择日期"
                value-format="YYYY-MM-DD"
                class="selectdata-filter__target"
                @update:model-value="
                  updateFilterStaticDate(index, $event as string | null | undefined)
                "
              />
              <ElInputTag
                v-else-if="isFilterValueListMode(row)"
                :model-value="filterValueList(row)"
                class="selectdata-filter__target"
                placeholder="回车添加，可填多个"
                clearable
                @update:model-value="updateFilterStaticList(index, ($event as string[]) ?? [])"
              />
              <ElInput
                v-else-if="row.valueType === 'static'"
                :model-value="row.staticValue"
                class="selectdata-filter__target"
                placeholder="自定义"
                @update:model-value="updateFilterStaticValue(index, String($event ?? ''))"
              />
            </template>
            <div v-else class="selectdata-filter__target selectdata-filter__target--placeholder" />

            <ElButton
              text
              type="danger"
              class="selectdata-filter__remove"
              @click="removeFilterCondition(index)"
            >
              删除
            </ElButton>
          </div>
        </div>
      </div>
      <template #footer>
        <ElButton @click="cancelFilterDialog">取消</ElButton>
        <ElButton type="primary" @click="confirmFilterDialog">确定</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
$props-border: #e8ebee;

.selectdata-special {
  display: flex;
  flex-direction: column;
  gap: 16px;
  width: 100%;
  margin-bottom: 4px;
}

.selectdata-special__req {
  color: #ef4444;
  margin-right: 2px;
}

.selectdata-special__label {
  margin: 0 0 8px;
  font-size: 13px;
  font-weight: 600;
  color: #303133;
}

.selectdata-special__label--sub {
  margin: 0 0 8px;
  font-size: 12px;
  font-weight: 500;
  color: #606266;
}

.selectdata-special__title {
  font-size: 13px;
  font-weight: 600;
  color: #303133;
  margin-bottom: 8px;
}

.selectdata-special__trigger {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 10px 12px;
  border: 1px solid $props-border;
  border-radius: 10px;
  background: #fff;
  cursor: pointer;
}

.selectdata-special__trigger.muted {
  color: #94a3b8;
}

.selectdata-special__trigger--link {
  margin-bottom: 4px;
}

.selectdata-special__chev {
  font-size: 16px;
  color: #909399;
  line-height: 1;
}

.selectdata-special__source-placeholder {
  color: #909399;
}

.selectdata-special__source-invalid {
  margin-top: 6px;
  font-size: 12px;
  line-height: 1.5;
  color: var(--el-color-danger);
}

.selectdata-special__switch-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 10px 12px;
  border: 1px solid $props-border;
  border-radius: 10px;
  background: #fff;
}

.selectdata-special__switch-label {
  font-size: 13px;
  font-weight: 600;
  color: #303133;
}

.selectdata-special__source-popover,
.selectdata-special__display-popover {
  display: block;
  width: 100%;
}

.selectdata-special__source-trigger {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding: 10px 12px;
  border: 1px solid $props-border;
  border-radius: 10px;
  background: #fff;
  cursor: pointer;
  font-size: 13px;
  color: #303133;
}

.selectdata-special__source-panel {
  border: 1px solid $props-border;
  border-radius: 12px;
  background: #fff;
  padding: 10px;
  box-shadow: 0 8px 24px rgb(15 23 42 / 12%);
}

/* Popover 浮层：teleport 到 body，需 global 覆盖 EP 默认 padding/阴影 */
:global(.selectdata-source-popper) {
  padding: 0 !important;
  border: none !important;
  background: transparent !important;
  box-shadow: none !important;
}

:global(.selectdata-source-popper .el-popper__arrow) {
  display: none;
}

.selectdata-special__source-search {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 8px 10px;
  border: 1px solid $props-border;
  border-radius: 10px;
  color: #667085;
  margin-bottom: 10px;
}

.selectdata-special__source-tabs {
  display: flex;
  gap: 8px;
  margin-bottom: 10px;
}

.selectdata-special__source-tab {
  border: 1px solid $props-border;
  background: #fff;
  border-radius: 10px;
  padding: 6px 10px;
  cursor: pointer;
  font-size: 12px;
  color: #344054;
}

.selectdata-special__source-tab.active {
  border-color: #5b7cf2;
  color: #5b7cf2;
  font-weight: 600;
}

.selectdata-special__source-list {
  display: flex;
  flex-direction: column;
  gap: 6px;
  max-height: 220px;
  overflow: auto;
}

.selectdata-special__source-option {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 10px 10px;
  border: 1px solid transparent;
  background: #fff;
  border-radius: 10px;
  cursor: pointer;
  text-align: left;
  color: #344054;
}

.selectdata-special__source-option.active {
  border-color: #5b7cf2;
  background: rgba(91, 124, 242, 0.06);
}

.selectdata-special__source-empty {
  padding: 12px;
  color: var(--fd-text-muted, #909399);
  font-size: 12px;
}

.selectdata-special__source-tag {
  margin-left: auto;
  font-size: 11px;
  color: var(--fd-text-muted, #909399);
}

.selectdata-special__source-icon {
  width: 18px;
  height: 18px;
  border-radius: 6px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  background: #f2f4f7;
  color: #667085;
  flex-shrink: 0;
}

.selectdata-process {
  display: grid;
  grid-template-columns: minmax(520px, 1fr) 320px;
  gap: 14px;
  min-height: 520px;
}

.selectdata-process__main {
  border: 1px solid $props-border;
  border-radius: 12px;
  background: #fff;
  overflow: hidden;
  display: flex;
  flex-direction: column;
  min-width: 0;
}

.selectdata-process__toolbar {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 12px;
  border-bottom: 1px solid $props-border;
}

.selectdata-process__search {
  flex: 1;
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 8px 10px;
  border: 1px solid $props-border;
  border-radius: 10px;
  color: #667085;
}

.selectdata-process__btn {
  border: 1px solid $props-border;
  background: #fff;
  border-radius: 10px;
  padding: 8px 12px;
  cursor: pointer;
  color: #344054;
}

.selectdata-process__table-wrap {
  flex: 1;
  min-height: 0;
}

.selectdata-process__table-scroll {
  height: 100%;
  overflow: auto;
}

.selectdata-process__table {
  width: 100%;
  border-collapse: collapse;
  font-size: 12px;
  border: 1px solid $props-border;
  table-layout: auto;
}

.selectdata-process__table th,
.selectdata-process__table td {
  border: 1px solid $props-border;
  padding: 10px 12px;
  text-align: left;
  color: #344054;
  vertical-align: middle;
}

.selectdata-process__table thead th {
  background: #f2f4f7;
  color: #303133;
  font-weight: 600;
}

.selectdata-process__table tbody tr:nth-child(even) td {
  background: #fafbfc;
}

.selectdata-process__table th {
  position: sticky;
  top: 0;
  z-index: 1;
}

.selectdata-process__th-group {
  text-align: center;
}

.selectdata-process__th-sub {
  top: 39px;
  z-index: 1;
  font-weight: 500;
  color: #475467;
}

.selectdata-process__th-root {
  vertical-align: middle;
}

.selectdata-process__empty {
  flex: 1;
  display: flex;
  align-items: center;
  justify-content: center;
  min-height: 280px;
  color: #606266;
}

.selectdata-process__empty-icon {
  font-size: 56px;
  opacity: 0.18;
  margin-bottom: 10px;
}

.selectdata-process__side {
  border: 1px solid $props-border;
  border-radius: 12px;
  background: #fff;
  padding: 12px;
  display: flex;
  flex-direction: column;
  gap: 12px;
  min-height: 0;
}

.selectdata-process__item {
  padding-bottom: 8px;
  border-bottom: 1px dashed #eef1f6;
}

.selectdata-process__item:last-child {
  border-bottom: none;
}

.selectdata-process__label {
  margin: 0 0 8px;
  font-size: 13px;
  font-weight: 600;
  color: #303133;
}

.selectdata-process__sort {
  display: flex;
  align-items: center;
  gap: 8px;
}

.selectdata-process__sort-field {
  flex: 1;
  min-width: 0;
}

.selectdata-process__sort-order {
  width: 88px;
  flex-shrink: 0;
}

.selectdata-process__trigger {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 10px 12px;
  border: 1px solid $props-border;
  border-radius: 10px;
  background: #fff;
  cursor: pointer;
}

.selectdata-process__display-panel {
  border: 1px solid $props-border;
  border-radius: 12px;
  background: #fff;
  padding: 10px;
  display: flex;
  flex-direction: column;
  gap: 8px;
  max-height: 260px;
  overflow: auto;
  box-shadow: 0 8px 24px rgb(15 23 42 / 12%);
}

.selectdata-process__display-panel--inline {
  margin-top: 10px;
  box-shadow: none;
}

.selectdata-process__display-row {
  display: flex;
  align-items: center;
  gap: 10px;
  font-size: 13px;
  color: #344054;
}

.selectdata-process__display-row--container {
  color: #667085;
  font-weight: 500;
}

.selectdata-process__display-loading,
.selectdata-process__display-empty {
  font-size: 12px;
  color: #909399;
  padding: 4px 0;
}

.selectdata-process__tip {
  margin: 8px 0 0;
  font-size: 12px;
  color: #909399;
  line-height: 1.5;
}

.fill-modal__tip {
  margin: 0 0 12px;
  font-size: 12px;
  color: #909399;
  line-height: 1.6;
  text-align: left;
}

.fill-modal__add {
  margin-bottom: 12px;
}

.fill-modal__list {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.fill-modal__row {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}

.fill-modal__source {
  flex: 1;
  min-width: 180px;
}

.fill-modal__mid {
  font-size: 12px;
  color: #606266;
  white-space: nowrap;
}

.fill-modal__mode {
  width: 148px;
  flex-shrink: 0;
}

.fill-modal__target {
  flex: 1;
  min-width: 180px;
}

.fill-modal__new-hint {
  flex: 1;
  min-width: 180px;
  font-size: 12px;
  color: #909399;
}

.fill-modal__empty {
  font-size: 13px;
  color: #909399;
  padding: 8px 0 4px;
}

.selectdata-filter__desc {
  margin: 0 0 16px;
  font-size: 13px;
  color: #606266;
}

.selectdata-filter__logic {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 12px;
  font-size: 13px;
  color: #303133;
}

.selectdata-filter__logic-select {
  width: 88px;
}

.selectdata-filter__add-wrap {
  margin-bottom: 16px;
}

.selectdata-filter__list {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.selectdata-filter__row {
  display: flex;
  align-items: center;
  gap: 8px;
}

.selectdata-filter__field {
  flex: 1.2;
  min-width: 160px;
}

.selectdata-filter__operator {
  width: 110px;
  flex-shrink: 0;
}

.selectdata-filter__value-type {
  width: 132px;
  flex-shrink: 0;
}

.selectdata-filter__target {
  flex: 1;
  min-width: 160px;
}

.selectdata-filter__target :deep(.el-date-editor) {
  width: 100%;
}

.selectdata-filter__target--placeholder {
  min-height: 32px;
}

.selectdata-filter__number-range {
  flex: 1;
  min-width: 160px;
  display: flex;
  align-items: center;
  gap: 6px;
}

.selectdata-filter__range-sep {
  color: var(--el-text-color-secondary);
  flex-shrink: 0;
}

.selectdata-filter__remove {
  flex-shrink: 0;
  padding: 0 4px;
}

.selectdata-form-display__desc {
  margin: 0 0 12px;
  font-size: 13px;
  color: #606266;
  line-height: 1.6;
}

.selectdata-form-display__summary {
  margin-bottom: 10px;
  padding: 10px 12px;
  border: 1px solid $props-border;
  border-radius: 10px;
  background: #f9fafb;
  font-size: 13px;
  color: #303133;
}

.selectdata-form-display__search {
  margin-bottom: 10px;
}

.selectdata-form-display__panel {
  border: 1px solid $props-border;
  border-radius: 12px;
  background: #fff;
  padding: 10px;
  display: flex;
  flex-direction: column;
  gap: 8px;
  max-height: 320px;
  overflow: auto;
}
.query-display-panel {
  max-height: 320px;
}

.query-result-mode {
  display: inline-flex;
  padding: 3px;
  border-radius: 8px;
  background: var(--el-fill-color-light);
  gap: 4px;
}

.query-result-mode__btn {
  border: none;
  background: transparent;
  padding: 6px 16px;
  border-radius: 6px;
  font-size: 13px;
  color: var(--el-text-color-regular);
  cursor: pointer;
}

.query-result-mode__btn.active {
  background: #fff;
  color: var(--el-color-primary);
  box-shadow: 0 1px 3px rgb(15 23 42 / 8%);
}
</style>
