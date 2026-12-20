<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import {
  type FormDesignerDisplayFieldItem,
  type FormInstanceDetailRes,
  type QueryFormInstancesItem,
  getFormDefinitionSchema,
  getFormDesignerDisplayFields,
  queryFormInstances,
} from '@/service/api/form-designer';
import {
  type SelectDataStoredValue,
  applySelectDataFillRulesFromDetails,
  buildPickerTableGroups,
  buildSelectDataServerQuery,
  buildSelectDataStoredValue,
  enrichSelectDataChoiceFields,
  expandPickerRecordsToDisplayLines,
  flattenPickerTableColumns,
  indexDisplayFieldItems,
  isSelectDataSourceNotFoundError,
  pickerTableHasSubformRows,
  readSelectDataSpecialSettings,
  selectDataChoiceNeedsOptions,
} from '@/views/form-designer/utils/select-data-runtime-utils';
import StandardDialog from '@/components/common/standard-dialog.vue';

defineOptions({ name: 'SelectDataPicker' });

const props = withDefaults(
  defineProps<{
    modelValue: boolean;
    field: Record<string, unknown> | null;
    formModel: Record<string, unknown>;
    dialogFields: Array<Record<string, unknown>>;
    currentSystemId: number | null;
    /** 字段位于子表行内时传所在子表 key，填充规则只写当前行 */
    ownerSubformKey?: string | null;
  }>(),
  { ownerSubformKey: null },
);

const emit = defineEmits<{
  'update:modelValue': [visible: boolean];
  confirm: [
    payload: {
      storedValue: SelectDataStoredValue;
      fillUpdates: Record<string, unknown>;
    },
  ];
}>();

const loading = ref(false);
const tableLoading = ref(false);
const displayFieldItems = ref<FormDesignerDisplayFieldItem[]>([]);
const sourceDefinitionId = ref<number | null>(null);
const searchKeyword = ref('');
const page = ref(1);
const pageSize = ref(20);
/** 当前页记录。过滤、搜索、排序、分页都由服务端完成，这里不再二次加工 */
const pageRecords = ref<Array<{ mongoInstanceId: string; detail: FormInstanceDetailRes }>>([]);
const total = ref(0);
const selectedSingleId = ref<string>('');

const SOURCE_UNAVAILABLE_MESSAGE = '数据源已失效，请联系管理员重新配置';
/** 源表单已删除或表单定义不存在：显示字段 / 数据查询接口返回 404 时置位 */
const sourceUnavailable = ref(false);

const visible = computed({
  get: () => props.modelValue,
  set: (v: boolean) => emit('update:modelValue', v),
});

const settings = computed(() =>
  readSelectDataSpecialSettings(
    (props.field?.specialSettings as Record<string, unknown> | undefined) ?? {},
  ),
);

const pickerTableGroups = computed(() =>
  buildPickerTableGroups(displayFieldItems.value, settings.value.selectedDisplayFields),
);

const flatColumns = computed(() => flattenPickerTableColumns(pickerTableGroups.value));

const hasGroupedHeader = computed(() =>
  pickerTableGroups.value.some((group) => group.kind === 'subform'),
);

const fieldIndexes = computed(() => indexDisplayFieldItems(displayFieldItems.value));

const dialogFieldBySchemaId = computed(() => {
  const map = new Map<string, Record<string, unknown>>();
  for (const field of props.dialogFields) {
    for (const alias of [field.schemaFieldId, field.id, field.key]) {
      const id = String(alias ?? '').trim();
      if (id) map.set(id, field);
    }
  }
  return map;
});

const hasSubformBodyRows = computed(() => pickerTableHasSubformRows(pickerTableGroups.value));

const displayLines = computed(() =>
  expandPickerRecordsToDisplayLines(pageRecords.value, pickerTableGroups.value),
);

const filterHint = computed(() => {
  const count = settings.value.filters.length;
  if (!count) return '';
  return `已应用 ${count} 条过滤条件（${settings.value.filterMatchMode === 'any' ? '满足任一' : '满足全部'}）`;
});

function resolveScope() {
  const system_id = settings.value.sourceSystemId ?? props.currentSystemId;
  // 不能退回当前栏目：权限会按当前表单解析，源表单删除也检测不到
  const column_id = settings.value.sourceColumnId;
  if (!system_id || !column_id) {
    throw new Error('数据源配置不完整，请在设计器中重新选择数据源');
  }
  return { system_id, column_id };
}

async function loadDisplayFields(): Promise<void> {
  const { sourceSystemId, sourceColumnId, sourceDefinitionId: defFromSettings } = settings.value;
  let query: Parameters<typeof getFormDesignerDisplayFields>[0] | null = null;
  if (sourceSystemId && sourceColumnId) {
    query = { system_id: sourceSystemId, column_id: sourceColumnId, require_active_column: true };
  } else if (defFromSettings) {
    query = { definition_id: defFromSettings };
  }
  if (!query) throw new Error('请先在设计器中配置数据源表单');

  const res = await getFormDesignerDisplayFields(query);
  displayFieldItems.value = res.items || [];
  sourceDefinitionId.value = res.definition_id ?? defFromSettings ?? null;
  const displayPaths = new Set([
    ...settings.value.selectedDisplayFields,
    ...settings.value.formDisplayFields,
  ]);
  if (
    sourceDefinitionId.value &&
    displayFieldItems.value.some(
      (item) => displayPaths.has(item.display_path) && selectDataChoiceNeedsOptions(item),
    )
  ) {
    try {
      const definition = await getFormDefinitionSchema({
        definition_id: sourceDefinitionId.value,
        system_id: sourceSystemId ?? props.currentSystemId ?? undefined,
      });
      displayFieldItems.value = enrichSelectDataChoiceFields(
        displayFieldItems.value,
        definition.schema,
      );
    } catch (error) {
      // 源表失效仍走原有拦截；选项补齐失败则保留原值，允许继续选择。
      if (isSelectDataSourceNotFoundError(error)) throw error;
      ElMessage.warning('选项标签加载失败，部分字段暂显示原始值，请稍后重新打开选择器重试');
    }
  }
}

/** 查询结果补齐成详情形状，供既有的取值、快照、填充规则逻辑直接复用 */
function queryItemToDetail(item: QueryFormInstancesItem): FormInstanceDetailRes {
  return {
    index_id: item.index_id,
    mongo_instance_id: item.mongo_instance_id,
    definition_id: item.definition_id,
    status: item.status,
    created_by: item.created_by,
    created_at: item.created_at,
    updated_at: item.updated_at,
    root_values: item.root_values ?? {},
    subform_values: item.subform_values ?? {},
  };
}

async function loadRecords(): Promise<void> {
  const definitionId = sourceDefinitionId.value;
  if (!definitionId || !flatColumns.value.length) {
    pageRecords.value = [];
    total.value = 0;
    return;
  }

  const plan = buildSelectDataServerQuery({
    groups: pickerTableGroups.value,
    filters: settings.value.filters,
    filterMatchMode: settings.value.filterMatchMode,
    sortField: settings.value.sortField,
    sortOrder: settings.value.sortOrder,
    fieldById: fieldIndexes.value.byId,
    fieldByPath: fieldIndexes.value.byPath,
    currentFormModel: props.formModel,
    dialogFieldBySchemaId: dialogFieldBySchemaId.value,
  });

  // 过滤条件注定无解（如引用的当前表单字段还没填），不必发请求
  if (plan.kind === 'empty') {
    pageRecords.value = [];
    total.value = 0;
    return;
  }

  tableLoading.value = true;
  try {
    const res = await queryFormInstances({
      ...resolveScope(),
      definition_id: definitionId,
      page: page.value,
      per_page: pageSize.value,
      keyword: searchKeyword.value.trim(),
      ...plan.query,
    });
    total.value = res.pagination?.total ?? res.items.length;
    pageRecords.value = res.items.map((item) => ({
      mongoInstanceId: item.mongo_instance_id,
      detail: queryItemToDetail(item),
    }));
  } catch (error) {
    pageRecords.value = [];
    total.value = 0;
    if (isSelectDataSourceNotFoundError(error)) {
      sourceUnavailable.value = true;
      ElMessage.warning(SOURCE_UNAVAILABLE_MESSAGE);
      return;
    }
    ElMessage.error(error instanceof Error ? error.message : '加载可选数据失败');
  } finally {
    tableLoading.value = false;
  }
}

async function bootstrapPicker(): Promise<void> {
  loading.value = true;
  searchKeyword.value = '';
  page.value = 1;
  selectedSingleId.value = '';
  sourceUnavailable.value = false;
  try {
    if (!settings.value.selectedDisplayFields.length) {
      displayFieldItems.value = [];
      pageRecords.value = [];
      ElMessage.warning('请先在设计器中配置「数据选择过程」的显示字段');
      return;
    }
    await loadDisplayFields();
    await loadRecords();
  } catch (error) {
    if (isSelectDataSourceNotFoundError(error)) {
      sourceUnavailable.value = true;
      pageRecords.value = [];
      total.value = 0;
      ElMessage.warning(SOURCE_UNAVAILABLE_MESSAGE);
      return;
    }
    ElMessage.error(error instanceof Error ? error.message : '初始化选择数据失败');
  } finally {
    loading.value = false;
  }
}

watch(
  () => props.modelValue,
  (open) => {
    if (open) bootstrapPicker();
  },
);

/**
 * 分页与搜索都要重新请求，这里一律用显式回调而不是 watch(page)：
 * 搜索时要把页码退回第一页，若同时监听页码会多发一次请求。
 */
function onPageChange(next: number) {
  page.value = next;
  loadRecords();
}

function onPageSizeChange(size: number) {
  pageSize.value = size;
  page.value = 1;
  loadRecords();
}

const SEARCH_DEBOUNCE_MS = 300;
let searchTimer: ReturnType<typeof setTimeout> | null = null;

// 搜索改为服务端匹配，逐字符发请求没必要，落键停顿后再查
watch(searchKeyword, () => {
  if (searchTimer) clearTimeout(searchTimer);
  searchTimer = setTimeout(() => {
    searchTimer = null;
    page.value = 1;
    loadRecords();
  }, SEARCH_DEBOUNCE_MS);
});

onBeforeUnmount(() => {
  if (searchTimer) clearTimeout(searchTimer);
});

function onConfirm() {
  const selectedDetails = pageRecords.value
    .filter((row) => row.mongoInstanceId === selectedSingleId.value)
    .map((row) => row.detail);

  if (!selectedDetails.length) {
    ElMessage.warning('请选择一条数据');
    return;
  }

  const { byPath } = fieldIndexes.value;
  const formDisplayPaths =
    settings.value.formDisplayFields.length > 0
      ? settings.value.formDisplayFields
      : settings.value.selectedDisplayFields;

  const fillUpdates = applySelectDataFillRulesFromDetails({
    details: selectedDetails,
    mappingRulesRaw: settings.value.mappingRules,
    fieldById: fieldIndexes.value.byId,
    fieldByPath: byPath,
    dialogFields: props.dialogFields,
    ownerSubformKey: props.ownerSubformKey,
  });

  emit('confirm', {
    storedValue: buildSelectDataStoredValue(selectedDetails[0], formDisplayPaths, byPath),
    fillUpdates,
  });
  visible.value = false;
}

function onCancel() {
  visible.value = false;
}
</script>

<template>
  <StandardDialog v-model="visible" title="选择数据" width="980px" top="6vh">
    <div v-loading="loading" class="select-data-picker">
      <div class="select-data-picker__toolbar">
        <div class="select-data-picker__search">
          <span aria-hidden="true">⌕</span>
          <ElInput v-model="searchKeyword" placeholder="搜索数据" clearable />
        </div>
        <span v-if="filterHint" class="select-data-picker__filter-hint">{{ filterHint }}</span>
      </div>

      <div v-loading="tableLoading" class="select-data-picker__table-wrap">
        <div
          v-if="sourceUnavailable"
          class="select-data-picker__empty select-data-picker__empty--block"
          role="alert"
        >
          {{ SOURCE_UNAVAILABLE_MESSAGE }}
        </div>
        <div v-else-if="flatColumns.length" class="select-data-picker__table-scroll">
          <table class="select-data-picker__table">
            <thead>
              <template v-if="hasGroupedHeader">
                <tr>
                  <th rowspan="2" class="select-data-picker__th-select">选择</th>
                  <template v-for="(group, gi) in pickerTableGroups" :key="`g-${gi}`">
                    <th
                      v-if="group.kind === 'root'"
                      rowspan="2"
                      class="select-data-picker__th-root"
                    >
                      {{ group.column.label }}
                    </th>
                    <th v-else :colspan="group.columns.length" class="select-data-picker__th-group">
                      {{ group.label }}
                    </th>
                  </template>
                </tr>
                <tr>
                  <template v-for="(group, gi) in pickerTableGroups" :key="`sg-${gi}`">
                    <template v-if="group.kind === 'subform'">
                      <th
                        v-for="col in group.columns"
                        :key="col.key"
                        class="select-data-picker__th-sub"
                      >
                        {{ col.label }}
                      </th>
                    </template>
                  </template>
                </tr>
              </template>
              <tr v-else>
                <th class="select-data-picker__th-select">选择</th>
                <th v-for="col in flatColumns" :key="col.key">{{ col.label }}</th>
              </tr>
            </thead>
            <tbody>
              <template v-if="hasSubformBodyRows">
                <tr
                  v-for="line in displayLines"
                  :key="`${line.mongoInstanceId}-${line.lineIndex}`"
                  class="select-data-picker__body-row"
                  :class="{
                    'select-data-picker__body-row--alt': line.instanceIndex % 2 === 1,
                    'select-data-picker__body-row--sub': !line.isFirstLine,
                  }"
                >
                  <td
                    v-if="line.isFirstLine"
                    :rowspan="line.lineCount"
                    class="select-data-picker__td-select"
                  >
                    <ElRadio v-model="selectedSingleId" :label="line.mongoInstanceId">
                      <span class="sr-only">选择</span>
                    </ElRadio>
                  </td>
                  <template v-for="(group, gi) in pickerTableGroups" :key="`bg-${gi}`">
                    <td
                      v-if="group.kind === 'root' && line.isFirstLine"
                      :rowspan="line.lineCount"
                      class="select-data-picker__td-root"
                    >
                      {{ line.rootCells[group.column.key] || '' }}
                    </td>
                    <template v-else-if="group.kind === 'subform'">
                      <td
                        v-for="col in group.columns"
                        :key="col.key"
                        class="select-data-picker__td-sub"
                      >
                        {{ line.subformCells[col.key] || '' }}
                      </td>
                    </template>
                  </template>
                </tr>
              </template>
              <template v-else>
                <tr
                  v-for="line in displayLines"
                  :key="line.mongoInstanceId"
                  class="select-data-picker__body-row"
                  :class="{ 'select-data-picker__body-row--alt': line.instanceIndex % 2 === 1 }"
                >
                  <td class="select-data-picker__td-select">
                    <ElRadio v-model="selectedSingleId" :label="line.mongoInstanceId">
                      <span class="sr-only">选择</span>
                    </ElRadio>
                  </td>
                  <td v-for="col in flatColumns" :key="col.key">
                    {{ line.flatCells[col.key] || '' }}
                  </td>
                </tr>
              </template>
              <tr v-if="!displayLines.length">
                <td :colspan="flatColumns.length + 1">
                  <div class="select-data-picker__empty">没有可选择的数据</div>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
        <div v-else class="select-data-picker__empty select-data-picker__empty--block">
          请先在设计器中配置显示字段
        </div>
      </div>

      <div v-if="flatColumns.length && !sourceUnavailable" class="select-data-picker__footer">
        <ElPagination
          :current-page="page"
          :page-size="pageSize"
          :total="total"
          layout="total, prev, pager, next, sizes"
          :page-sizes="[10, 20, 50]"
          @current-change="onPageChange"
          @size-change="onPageSizeChange"
        />
      </div>
    </div>

    <template #footer>
      <ElButton @click="onCancel">取消</ElButton>
      <ElButton type="primary" @click="onConfirm">确定</ElButton>
    </template>
  </StandardDialog>
</template>

<style scoped lang="scss">
.select-data-picker {
  display: flex;
  flex-direction: column;
  gap: 12px;
  min-height: 420px;
}

.select-data-picker__toolbar {
  display: flex;
  align-items: center;
  gap: 12px;
}

.select-data-picker__search {
  flex: 1;
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 8px 10px;
  border: 1px solid var(--el-border-color);
  border-radius: 10px;
  color: #667085;
}

.select-data-picker__filter-hint {
  flex: none;
  font-size: 12px;
  color: var(--el-text-color-secondary);
  white-space: nowrap;
}

.select-data-picker__table-wrap {
  flex: 1;
  min-height: 320px;
  border: 1px solid var(--el-border-color);
  border-radius: 12px;
  overflow: hidden;
  background: #fff;
}

.select-data-picker__table-scroll {
  max-height: 52vh;
  overflow: auto;
}

.select-data-picker__table {
  width: 100%;
  border-collapse: collapse;
  font-size: 12px;
}

.select-data-picker__table th,
.select-data-picker__table td {
  border: 1px solid var(--el-border-color-lighter);
  padding: 10px 12px;
  text-align: left;
  color: #344054;
  vertical-align: middle;
}

.select-data-picker__table thead th {
  background: #f2f4f7;
  color: #303133;
  font-weight: 600;
  position: sticky;
  top: 0;
  z-index: 1;
}

.select-data-picker__th-sub {
  top: 39px;
  font-weight: 500;
  color: #475467;
}

.select-data-picker__th-group {
  text-align: center;
}

.select-data-picker__th-select,
.select-data-picker__td-select {
  width: 56px;
  text-align: center;
}

.select-data-picker__table tbody tr.select-data-picker__body-row--alt td {
  background: #fafbfc;
}

.select-data-picker__td-root {
  vertical-align: middle;
}

.select-data-picker__td-sub {
  vertical-align: middle;
}

.select-data-picker__body-row--sub .select-data-picker__td-sub {
  border-top-style: dashed;
  border-top-color: #e8ecf0;
}

.select-data-picker__table tbody tr:nth-child(even) td {
  background: transparent;
}

.select-data-picker__empty {
  padding: 48px 16px;
  text-align: center;
  color: #909399;
  font-size: 13px;
}

.select-data-picker__empty--block {
  min-height: 280px;
  display: flex;
  align-items: center;
  justify-content: center;
}

.select-data-picker__footer {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: 12px;
}

.sr-only {
  position: absolute;
  width: 1px;
  height: 1px;
  padding: 0;
  margin: -1px;
  overflow: hidden;
  clip: rect(0, 0, 0, 0);
  white-space: nowrap;
  border: 0;
}
</style>
