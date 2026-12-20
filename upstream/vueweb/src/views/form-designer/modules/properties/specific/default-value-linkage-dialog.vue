<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import {
  ElButton,
  ElDatePicker,
  ElDialog,
  ElIcon,
  ElInput,
  ElInputTag,
  ElMessage,
  ElOption,
  ElPopover,
  ElSelect,
  ElTree,
} from 'element-plus';
import { Delete, Document, Folder, Plus, Promotion } from '@element-plus/icons-vue';
import {
  type FormDesignerDataSourceItem,
  type FormDesignerDisplayFieldItem,
  getFormDesignerDataSources,
  getFormDesignerDisplayFields,
} from '@/service/api/form-designer';
import { type TreeNode, fetchSystemColumnTree } from '@/service/api/system-column';
import type { FieldSchema } from '../../../types/schema';
import {
  type DefaultLinkageConfig,
  createEmptyDefaultLinkageConfig,
  isDefaultLinkageConfigured,
} from '../../../utils/default-value-utils';
import {
  LINKAGE_FILTER_VALUE_TYPE_OPTIONS,
  type LinkageFilterValueType,
  currentFormTargetsForLinkageFilterRow,
  defaultLinkageOperatorForSource,
  isLinkageDateTimeSingleCompareOperator,
  isLinkageFilterRowComplete,
  linkageOperatorNeedsList,
  linkageOperatorNeedsNumberRange,
  linkageOperatorNeedsValue,
  linkageOperatorOptionsForSource,
  normalizeLinkageOperatorForSource,
  parseLinkageFilterDateRange,
  resolveLinkageValueTypeAfterSourceChange,
  serializeLinkageFilterDateRange,
} from '../../../utils/default-value-linkage-filter-utils';
import {
  type SelectDataFilterCondition,
  type SelectDataFilterOperator,
  isDateTimeFilterFieldType,
  parseSelectDataFilterNumberRangeSlots,
  parseSelectDataFilterValueList,
  serializeSelectDataFilterNumberRangeSlots,
  serializeSelectDataFilterValueList,
} from '../../../utils/select-data-runtime-utils';
import {
  type LinkageSourceTreeNode,
  buildLinkageSourceTree,
  filterLinkageSourceTree,
  linkageSourceTreeContainsId,
} from '../../../utils/default-value-linkage-source-tree';

defineOptions({ name: 'DefaultValueLinkageDialog' });

const props = defineProps<{
  field: FieldSchema;
  allFields: FieldSchema[];
  systemId?: number;
  columnId?: number;
}>();

const visible = defineModel<boolean>({ required: true });

const emit = defineEmits<{
  confirm: [config: DefaultLinkageConfig];
}>();

function createFilterId(): string {
  return `filter_${Date.now()}_${Math.random().toString(36).slice(2, 8)}`;
}

const draft = ref<DefaultLinkageConfig>(createEmptyDefaultLinkageConfig());
const sourcePickerOpen = ref(false);
const sourceSearch = ref('');
const sourceLoading = ref(false);
type LinkagePickerNode = LinkageSourceTreeNode<FormDesignerDataSourceItem>;

const formSourceItems = ref<FormDesignerDataSourceItem[]>([]);
const columnTree = ref<TreeNode[]>([]);
const sourceTreeRef = ref<InstanceType<typeof ElTree> | null>(null);
const displayFieldItems = ref<FormDesignerDisplayFieldItem[]>([]);
const displayFieldsLoading = ref(false);

const selectableSourceFields = computed(() =>
  displayFieldItems.value.filter((item) => item.selectable),
);

const linkageSourceTree = computed(() =>
  buildLinkageSourceTree(columnTree.value, formSourceItems.value, props.columnId),
);

const visibleSourceTree = computed(() =>
  filterLinkageSourceTree(linkageSourceTree.value, sourceSearch.value),
);

const selectedSourceNodeKey = computed(() => {
  const columnId = draft.value.sourceColumnId;
  if (columnId <= 0) return undefined;
  const key = String(columnId);
  return linkageSourceTreeContainsId(visibleSourceTree.value, key) ? key : undefined;
});

const sourceTreeKey = computed(() => sourceSearch.value.trim());

const filterMatchModeOptions = [
  { label: '所有', value: 'all' },
  { label: '任一', value: 'any' },
];

function findSourceFieldItem(fieldId: string): FormDesignerDisplayFieldItem | undefined {
  return selectableSourceFields.value.find((item) => item.field_id === fieldId);
}

function filterOperatorOptionsForRow(row: SelectDataFilterCondition) {
  return linkageOperatorOptionsForSource(findSourceFieldItem(row.sourceFieldId));
}

function currentFormFilterTargetsForRow(row: SelectDataFilterCondition): FieldSchema[] {
  return currentFormTargetsForLinkageFilterRow({
    row,
    source: findSourceFieldItem(row.sourceFieldId),
    allFields: props.allFields,
    excludeFieldId: props.field.id,
  });
}

function isLinkageFilterDateRangeMode(filter: SelectDataFilterCondition): boolean {
  return (
    isDateTimeFilterFieldType(findSourceFieldItem(filter.sourceFieldId)?.type) &&
    filter.operator === 'range'
  );
}

function isLinkageFilterStaticDateMode(filter: SelectDataFilterCondition): boolean {
  return (
    filter.valueType === 'static' &&
    isDateTimeFilterFieldType(findSourceFieldItem(filter.sourceFieldId)?.type) &&
    isLinkageDateTimeSingleCompareOperator(filter.operator)
  );
}

function isLinkageFilterNumberRangeMode(filter: SelectDataFilterCondition): boolean {
  return linkageOperatorNeedsNumberRange(
    filter.operator,
    findSourceFieldItem(filter.sourceFieldId),
  );
}

/** 区间类运算符没有可引用的表单字段形态，只留固定值 */
function isLinkageFilterForcedStaticMode(filter: SelectDataFilterCondition): boolean {
  return isLinkageFilterDateRangeMode(filter) || isLinkageFilterNumberRangeMode(filter);
}

function isLinkageFilterValueListMode(filter: SelectDataFilterCondition): boolean {
  return filter.valueType === 'static' && linkageOperatorNeedsList(filter.operator);
}

function linkageFilterValueList(filter: SelectDataFilterCondition): string[] {
  return parseSelectDataFilterValueList(filter.staticValue);
}

function linkageFilterNumberRangeAt(filter: SelectDataFilterCondition, position: 0 | 1): string {
  return parseSelectDataFilterNumberRangeSlots(filter.staticValue)[position];
}

function normalizeDraftFilters(filters: SelectDataFilterCondition[]): SelectDataFilterCondition[] {
  return filters.map((item) => {
    const source = findSourceFieldItem(item.sourceFieldId);
    return {
      ...item,
      operator: normalizeLinkageOperatorForSource(source, item.operator),
      valueType: item.valueType === 'static' ? 'static' : 'form_field',
    };
  });
}

watch(visible, (open) => {
  if (!open) return;
  const raw = props.field.specialSettings.defaultLinkage as DefaultLinkageConfig | undefined;
  draft.value = {
    ...createEmptyDefaultLinkageConfig(),
    ...(raw ?? {}),
    filters: Array.isArray(raw?.filters) ? raw!.filters.map((item) => ({ ...item })) : [],
  };
  loadDisplayFieldsForDraft()
    .then(() => {
      draft.value = {
        ...draft.value,
        filters: normalizeDraftFilters(draft.value.filters),
      };
    })
    .catch(() => {});
});

async function loadFormSources(): Promise<void> {
  if (!props.systemId || props.systemId <= 0) {
    formSourceItems.value = [];
    columnTree.value = [];
    return;
  }
  sourceLoading.value = true;
  try {
    const [sourcesResult, treeResult] = await Promise.allSettled([
      // 搜索只走本地过滤。请求不带 q，避免关闭后重开仍按上次关键词截断列表。
      getFormDesignerDataSources({
        system_id: props.systemId,
        category: 'form',
        exclude_column_id: props.columnId,
      }),
      fetchSystemColumnTree(props.systemId),
    ]);
    if (sourcesResult.status === 'rejected') {
      formSourceItems.value = [];
      columnTree.value = [];
      const reason = sourcesResult.reason;
      ElMessage.error(reason instanceof Error ? reason.message : '加载联动表单失败');
      return;
    }
    formSourceItems.value = sourcesResult.value.items ?? [];
    if (treeResult.status === 'fulfilled') {
      columnTree.value = treeResult.value;
      return;
    }
    columnTree.value = [];
    ElMessage.warning('栏目分组加载失败，联动表单暂时平铺展示');
  } finally {
    sourceLoading.value = false;
  }
}

async function loadDisplayFieldsForDraft(): Promise<void> {
  const linkage = draft.value;
  if (linkage.sourceSystemId <= 0 || linkage.sourceColumnId <= 0) {
    displayFieldItems.value = [];
    return;
  }
  displayFieldsLoading.value = true;
  try {
    const res = await getFormDesignerDisplayFields({
      system_id: linkage.sourceSystemId,
      column_id: linkage.sourceColumnId,
    });
    displayFieldItems.value = res.items ?? [];
    const latestDefId = Number(res.definition_id ?? 0);
    if (latestDefId > 0 && latestDefId !== draft.value.sourceDefinitionId) {
      draft.value = { ...draft.value, sourceDefinitionId: latestDefId };
    }
  } catch (e) {
    displayFieldItems.value = [];
    ElMessage.error(e instanceof Error ? e.message : '加载联动表单字段失败');
  } finally {
    displayFieldsLoading.value = false;
  }
}

function revealSelectedSource(): void {
  const key = selectedSourceNodeKey.value;
  if (!sourcePickerOpen.value || !key) return;
  nextTick(() => {
    nextTick(() => {
      sourceTreeRef.value?.setCurrentKey(key, true);
      const current = sourceTreeRef.value?.$el?.querySelector('.is-current');
      if (current instanceof HTMLElement) current.scrollIntoView({ block: 'nearest' });
    });
  });
}

function onSourceNodeClick(node: LinkagePickerNode): void {
  if (!node.selectable || !node.source) return;
  chooseSource(node.source);
}

function chooseSource(item: FormDesignerDataSourceItem): void {
  draft.value = {
    ...draft.value,
    sourceFormName: item.name,
    sourceSystemId: item.system_id,
    sourceColumnId: item.column_id,
    sourceDefinitionId: item.definition_id,
    filters: [],
    sourceFieldId: '',
    sourceDisplayPath: '',
  };
  sourcePickerOpen.value = false;
  loadDisplayFieldsForDraft().catch(() => {});
}

function addFilterCondition(): void {
  const first = selectableSourceFields.value[0];
  draft.value.filters = [
    ...draft.value.filters,
    {
      id: createFilterId(),
      sourceFieldId: first?.field_id ?? '',
      sourceDisplayPath: first?.display_path ?? '',
      operator: defaultLinkageOperatorForSource(first),
      valueType: isDateTimeFilterFieldType(first?.type) ? 'static' : 'form_field',
      targetFieldId: '',
      targetFieldLabel: '',
      staticValue: '',
    },
  ];
}

function removeFilterCondition(id: string): void {
  draft.value.filters = draft.value.filters.filter((item) => item.id !== id);
}

function updateFilterSourceField(filterId: string, fieldId: string): void {
  const target = findSourceFieldItem(fieldId);
  draft.value.filters = draft.value.filters.map((row) => {
    if (row.id !== filterId) return row;
    const nextOperator = normalizeLinkageOperatorForSource(target, row.operator);
    const operatorChanged = nextOperator !== row.operator;
    return {
      ...row,
      sourceFieldId: fieldId,
      sourceDisplayPath: target?.display_path ?? '',
      operator: nextOperator,
      valueType: resolveLinkageValueTypeAfterSourceChange({
        row,
        nextOperator,
        operatorChanged,
        source: target,
      }),
      targetFieldId: operatorChanged ? '' : row.targetFieldId,
      targetFieldLabel: operatorChanged ? '' : row.targetFieldLabel,
      staticValue: operatorChanged ? '' : row.staticValue,
    };
  });
}

function updateFilterOperator(filterId: string, operator: SelectDataFilterOperator): void {
  draft.value.filters = draft.value.filters.map((row) => {
    if (row.id !== filterId) return row;
    const source = findSourceFieldItem(row.sourceFieldId);
    const useStaticRange =
      operator === 'range' &&
      (isDateTimeFilterFieldType(source?.type) ||
        linkageOperatorNeedsNumberRange(operator, source));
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

function updateFilterValueType(filterId: string, valueType: LinkageFilterValueType): void {
  draft.value.filters = draft.value.filters.map((row) =>
    row.id === filterId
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

function updateFilterTargetField(filterId: string, fieldId: string): void {
  const row = draft.value.filters.find((item) => item.id === filterId);
  const target = row
    ? currentFormFilterTargetsForRow(row).find((field) => field.id === fieldId)
    : undefined;
  draft.value.filters = draft.value.filters.map((item) =>
    item.id === filterId
      ? {
          ...item,
          targetFieldId: fieldId,
          targetFieldLabel: target?.label ?? fieldId,
        }
      : item,
  );
}

function updateFilterStaticDateRange(
  filterId: string,
  value: [string, string] | null | undefined,
): void {
  draft.value.filters = draft.value.filters.map((row) =>
    row.id === filterId
      ? { ...row, staticValue: serializeLinkageFilterDateRange(value ?? undefined) }
      : row,
  );
}

function updateFilterStaticDate(filterId: string, value: string | null | undefined): void {
  draft.value.filters = draft.value.filters.map((row) =>
    row.id === filterId ? { ...row, staticValue: String(value ?? '').trim() } : row,
  );
}

function updateFilterStaticValue(filterId: string, value: string): void {
  draft.value.filters = draft.value.filters.map((row) =>
    row.id === filterId ? { ...row, staticValue: value } : row,
  );
}

function updateFilterStaticList(filterId: string, list: string[]): void {
  draft.value.filters = draft.value.filters.map((row) =>
    row.id === filterId ? { ...row, staticValue: serializeSelectDataFilterValueList(list) } : row,
  );
}

function updateFilterStaticNumberRange(
  filterId: string,
  position: 0 | 1,
  value: number | string | null | undefined,
): void {
  draft.value.filters = draft.value.filters.map((row) => {
    if (row.id !== filterId) return row;
    const next = parseSelectDataFilterNumberRangeSlots(row.staticValue);
    next[position] = value === null || value === undefined ? '' : String(value).trim();
    return { ...row, staticValue: serializeSelectDataFilterNumberRangeSlots(next) };
  });
}

function onLinkageSourceFieldChange(fieldId: string): void {
  const item = selectableSourceFields.value.find((row) => row.field_id === fieldId);
  draft.value.sourceFieldId = fieldId;
  draft.value.sourceDisplayPath = item?.display_path ?? '';
}

function handleConfirm(): void {
  const normalizedFilters = draft.value.filters.filter((item) => isLinkageFilterRowComplete(item));
  const nextDraft = { ...draft.value, filters: normalizedFilters };
  if (!isDefaultLinkageConfigured(nextDraft)) {
    ElMessage.warning('请完整配置联动表单与联动显示字段');
    return;
  }
  emit('confirm', nextDraft);
  visible.value = false;
}

watch(sourcePickerOpen, (open) => {
  if (!open) return;
  loadFormSources()
    .then(() => {
      revealSelectedSource();
    })
    .catch(() => {});
});
</script>

<template>
  <ElDialog v-model="visible" title="数据联动设置" width="820px" destroy-on-close append-to-body>
    <div class="default-linkage-dialog">
      <div class="default-linkage-dialog__row">
        <span class="default-linkage-dialog__label">联动表单</span>
        <ElPopover
          v-model:visible="sourcePickerOpen"
          trigger="click"
          placement="bottom-start"
          :width="360"
        >
          <template #reference>
            <ElButton class="default-linkage-dialog__source-btn">
              {{ draft.sourceFormName || '请选择联动表单' }}
            </ElButton>
          </template>
          <div class="default-linkage-dialog__source-pop">
            <ElInput v-model="sourceSearch" clearable placeholder="搜索表单" />
            <div v-loading="sourceLoading" class="default-linkage-dialog__source-list">
              <ElTree
                v-if="visibleSourceTree.length"
                :key="sourceTreeKey"
                ref="sourceTreeRef"
                :data="visibleSourceTree"
                node-key="id"
                :props="{ label: 'name', children: 'children' }"
                default-expand-all
                :expand-on-click-node="true"
                :current-node-key="selectedSourceNodeKey"
                class="default-linkage-dialog__source-tree"
                @node-click="onSourceNodeClick"
              >
                <template #default="{ data }">
                  <div
                    class="default-linkage-dialog__source-node"
                    :class="{
                      'is-group': data.kind === 'group',
                      'is-form': data.selectable,
                      'is-selected': data.selectable && data.id === selectedSourceNodeKey,
                    }"
                    :title="data.name"
                  >
                    <ElIcon class="default-linkage-dialog__source-node-icon">
                      <Folder v-if="data.kind === 'group'" />
                      <Promotion v-else-if="data.flowForm" />
                      <Document v-else />
                    </ElIcon>
                    <span class="default-linkage-dialog__source-node-label">{{ data.name }}</span>
                  </div>
                </template>
              </ElTree>
              <div
                v-if="!sourceLoading && !visibleSourceTree.length"
                class="default-linkage-dialog__empty"
              >
                暂无可用表单
              </div>
            </div>
          </div>
        </ElPopover>
      </div>

      <div class="default-linkage-dialog__filters">
        <div class="default-linkage-dialog__filters-title">
          <span>联动表单字段满足以下</span>
          <ElSelect v-model="draft.filterMatchMode" class="default-linkage-dialog__match-mode">
            <ElOption
              v-for="item in filterMatchModeOptions"
              :key="item.value"
              :label="item.label"
              :value="item.value"
            />
          </ElSelect>
          <span>条件时</span>
        </div>

        <div
          v-for="filter in draft.filters"
          :key="filter.id"
          class="default-linkage-dialog__filter-row"
        >
          <ElSelect
            :model-value="filter.sourceFieldId"
            placeholder="请选择字段"
            filterable
            class="default-linkage-dialog__filter-field"
            @update:model-value="updateFilterSourceField(filter.id, String($event ?? ''))"
          >
            <ElOption
              v-for="item in selectableSourceFields"
              :key="item.field_id"
              :label="item.display_path"
              :value="item.field_id"
            />
          </ElSelect>

          <ElSelect
            :model-value="filter.operator"
            class="default-linkage-dialog__filter-operator"
            @update:model-value="
              updateFilterOperator(filter.id, $event as SelectDataFilterOperator)
            "
          >
            <ElOption
              v-for="opt in filterOperatorOptionsForRow(filter)"
              :key="opt.value"
              :label="opt.label"
              :value="opt.value"
            />
          </ElSelect>

          <template v-if="linkageOperatorNeedsValue(filter.operator)">
            <ElSelect
              v-if="!isLinkageFilterForcedStaticMode(filter)"
              :model-value="filter.valueType"
              class="default-linkage-dialog__filter-value-type"
              @update:model-value="
                updateFilterValueType(filter.id, $event as LinkageFilterValueType)
              "
            >
              <ElOption
                v-for="opt in LINKAGE_FILTER_VALUE_TYPE_OPTIONS"
                :key="opt.value"
                :label="opt.label"
                :value="opt.value"
              />
            </ElSelect>

            <div
              v-if="isLinkageFilterNumberRangeMode(filter)"
              class="default-linkage-dialog__filter-number-range"
            >
              <ElInput
                :model-value="linkageFilterNumberRangeAt(filter, 0)"
                type="number"
                placeholder="最小值"
                @update:model-value="updateFilterStaticNumberRange(filter.id, 0, $event)"
              />
              <span class="default-linkage-dialog__filter-range-sep">~</span>
              <ElInput
                :model-value="linkageFilterNumberRangeAt(filter, 1)"
                type="number"
                placeholder="最大值"
                @update:model-value="updateFilterStaticNumberRange(filter.id, 1, $event)"
              />
            </div>

            <ElDatePicker
              v-else-if="isLinkageFilterDateRangeMode(filter)"
              :model-value="parseLinkageFilterDateRange(filter.staticValue)"
              type="daterange"
              range-separator="~"
              start-placeholder="开始时间"
              end-placeholder="结束时间"
              value-format="YYYY-MM-DD"
              class="default-linkage-dialog__filter-target"
              @update:model-value="
                updateFilterStaticDateRange(
                  filter.id,
                  $event as [string, string] | null | undefined,
                )
              "
            />

            <ElSelect
              v-else-if="filter.valueType === 'form_field'"
              :model-value="filter.targetFieldId"
              placeholder="请选择当前表单字段"
              filterable
              clearable
              class="default-linkage-dialog__filter-target"
              @update:model-value="updateFilterTargetField(filter.id, String($event ?? ''))"
            >
              <ElOption
                v-for="targetField in currentFormFilterTargetsForRow(filter)"
                :key="targetField.id"
                :label="targetField.label || targetField.id"
                :value="targetField.id"
              />
            </ElSelect>

            <ElDatePicker
              v-else-if="isLinkageFilterStaticDateMode(filter)"
              :model-value="filter.staticValue || undefined"
              type="date"
              placeholder="请选择日期"
              value-format="YYYY-MM-DD"
              class="default-linkage-dialog__filter-target"
              @update:model-value="
                updateFilterStaticDate(filter.id, $event as string | null | undefined)
              "
            />

            <ElInputTag
              v-else-if="isLinkageFilterValueListMode(filter)"
              :model-value="linkageFilterValueList(filter)"
              class="default-linkage-dialog__filter-target"
              placeholder="回车添加，可填多个"
              clearable
              @update:model-value="updateFilterStaticList(filter.id, ($event as string[]) ?? [])"
            />

            <ElInput
              v-else-if="filter.valueType === 'static'"
              :model-value="filter.staticValue"
              class="default-linkage-dialog__filter-target"
              placeholder="自定义"
              @update:model-value="updateFilterStaticValue(filter.id, String($event ?? ''))"
            />
          </template>

          <div
            v-else
            class="default-linkage-dialog__filter-target default-linkage-dialog__filter-target--placeholder"
          />

          <ElButton text type="danger" :icon="Delete" @click="removeFilterCondition(filter.id)" />
        </div>

        <ElButton text type="primary" :icon="Plus" @click="addFilterCondition">
          添加过滤条件
        </ElButton>
      </div>

      <div class="default-linkage-dialog__mapping">
        <div class="default-linkage-dialog__mapping-title">触发以下联动</div>
        <div class="default-linkage-dialog__mapping-row">
          <div class="default-linkage-dialog__mapping-col">
            <div class="default-linkage-dialog__mapping-head">当前表单</div>
            <div class="default-linkage-dialog__current-field">{{ field.label }}</div>
          </div>
          <div class="default-linkage-dialog__mapping-arrow">联动显示</div>
          <div class="default-linkage-dialog__mapping-col">
            <div class="default-linkage-dialog__mapping-head">联动表单</div>
            <ElSelect
              :model-value="draft.sourceFieldId"
              placeholder="联动表单字段"
              filterable
              :loading="displayFieldsLoading"
              @update:model-value="onLinkageSourceFieldChange(String($event ?? ''))"
            >
              <ElOption
                v-for="item in selectableSourceFields"
                :key="`map-${item.field_id}`"
                :label="item.display_path"
                :value="item.field_id"
              />
            </ElSelect>
          </div>
          <span class="default-linkage-dialog__mapping-suffix">的值</span>
        </div>
      </div>
    </div>

    <template #footer>
      <ElButton @click="visible = false">取消</ElButton>
      <ElButton type="primary" @click="handleConfirm">确定</ElButton>
    </template>
  </ElDialog>
</template>

<style scoped lang="scss">
.default-linkage-dialog {
  display: flex;
  flex-direction: column;
  gap: 20px;
}

.default-linkage-dialog__row {
  display: flex;
  align-items: center;
  gap: 12px;
}

.default-linkage-dialog__label {
  width: 72px;
  flex-shrink: 0;
  font-size: 13px;
  color: #606266;
}

.default-linkage-dialog__source-btn {
  min-width: 240px;
  justify-content: flex-start;
}

.default-linkage-dialog__source-pop {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.default-linkage-dialog__source-list {
  max-height: 280px;
  overflow: auto;
}

.default-linkage-dialog__source-tree {
  background: transparent;

  :deep(.el-tree-node__content) {
    height: 32px;
    border-radius: 6px;
  }

  :deep(.el-tree-node__content:hover) {
    background: #f5f7fb;
  }

  :deep(.el-tree-node__content:has(.is-selected)),
  :deep(.el-tree-node__content:has(.is-selected):hover) {
    background: #ecf5ff;
  }
}

.default-linkage-dialog__source-node {
  display: flex;
  align-items: center;
  gap: 6px;
  min-width: 0;
  flex: 1;
  overflow: hidden;

  &.is-form {
    cursor: pointer;
  }

  &.is-selected {
    color: var(--el-color-primary);
  }
}

.default-linkage-dialog__source-node-icon {
  flex-shrink: 0;
  color: #909399;
}

.default-linkage-dialog__source-node-label {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-size: 13px;
}

.default-linkage-dialog__empty {
  padding: 12px 8px;
  color: #909399;
  font-size: 12px;
}

.default-linkage-dialog__filters-title {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 12px;
  font-size: 13px;
  color: #606266;
}

.default-linkage-dialog__match-mode {
  width: 88px;
}

.default-linkage-dialog__filter-row {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 8px;
}

.default-linkage-dialog__filter-field {
  flex: 1.2;
  min-width: 0;
}

.default-linkage-dialog__filter-operator {
  width: 108px;
  flex-shrink: 0;
}

.default-linkage-dialog__filter-value-type {
  width: 128px;
  flex-shrink: 0;
}

.default-linkage-dialog__filter-number-range {
  flex: 1;
  min-width: 160px;
  display: flex;
  align-items: center;
  gap: 6px;
}

.default-linkage-dialog__filter-range-sep {
  color: var(--el-text-color-secondary);
  flex-shrink: 0;
}

.default-linkage-dialog__filter-target {
  flex: 1;
  min-width: 160px;

  &--placeholder {
    min-height: 32px;
  }

  :deep(.el-date-editor) {
    width: 100%;
  }
}

.default-linkage-dialog__mapping-title {
  margin-bottom: 12px;
  font-size: 13px;
  font-weight: 600;
  color: #303133;
}

.default-linkage-dialog__mapping-row {
  display: flex;
  align-items: flex-end;
  gap: 12px;
}

.default-linkage-dialog__mapping-col {
  flex: 1;
  min-width: 0;
}

.default-linkage-dialog__mapping-head {
  margin-bottom: 6px;
  font-size: 12px;
  color: #909399;
}

.default-linkage-dialog__current-field {
  height: 32px;
  padding: 0 12px;
  border: 1px solid #e4e7ed;
  border-radius: 4px;
  background: #f5f7fa;
  color: #606266;
  line-height: 32px;
}

.default-linkage-dialog__mapping-arrow {
  flex-shrink: 0;
  padding-bottom: 6px;
  color: #909399;
  font-size: 12px;
}

.default-linkage-dialog__mapping-suffix {
  flex-shrink: 0;
  padding-bottom: 6px;
  color: #606266;
  font-size: 13px;
}
</style>
