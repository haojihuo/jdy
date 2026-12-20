<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { fetchFormPublishEffectiveAccess } from '@/service/api/form-publish';
import {
  type FormDesignerDisplayFieldItem,
  type FormInstanceDetailRes,
  type GetFormDesignerDisplayFieldsQuery,
  type QueryFormInstancesItem,
  getFormDesignerDisplayFields,
  queryFormInstances,
} from '@/service/api/form-designer';
import {
  type SelectDataPickerDisplayLine,
  type SelectDataPickerTableColumn,
  type SelectDataPickerTableGroup,
  buildPickerTableGroups,
  buildPickerTableGroupsFromDisplayPaths,
  buildSelectDataServerQuery,
  collectSelectDataFilterFormFieldValues,
  expandPickerRecordsToDisplayLines,
  extractFieldValueFromDetail,
  flattenPickerTableColumns,
  formatSelectDataCellValue,
  indexDisplayFieldItems,
  isSelectDataSourceNotFoundError,
  pickerTableHasSubformRows,
  readSelectDataSpecialSettings,
} from '../../utils/select-data-runtime-utils';
import QueryImageCell from './query-image-cell.vue';

defineOptions({ name: 'QueryFieldView' });

const props = withDefaults(
  defineProps<{
    specialSettings?: Record<string, unknown>;
    /** 运行时：当前表单 model，用于过滤条件中的「当前表单字段」 */
    formModel?: Record<string, unknown>;
    /** 运行时：弹框字段元数据（schemaFieldId → field） */
    dialogFields?: Array<Record<string, unknown>>;
    currentSystemId?: number | null;
    currentColumnId?: number | null;
    emptyText?: string;
    /** designer=设计器占位；runtime=拉取真实数据 */
    mode?: 'designer' | 'runtime';
    variant?: 'default' | 'runtime-bare' | 'dialog-panel';
  }>(),
  {
    specialSettings: () => ({}),
    formModel: () => ({}),
    dialogFields: () => [],
    currentSystemId: null,
    currentColumnId: null,
    emptyText: '暂无内容',
    mode: 'designer',
    variant: 'default',
  },
);

const emit = defineEmits<{
  /** runtime 模式数据拉取结束（列表弹窗等场景） */
  'load-complete': [];
}>();

const loading = ref(false);
const displayFieldItems = ref<FormDesignerDisplayFieldItem[]>([]);
const sourceDefinitionId = ref<number | null>(null);
const resolvedSourceScope = ref<{
  systemId: number | null;
  columnId: number | null;
  definitionId: number | null;
}>({
  systemId: null,
  columnId: null,
  definitionId: null,
});
/** 当前页记录。过滤、排序、分页都由服务端完成，这里不再二次加工 */
const queryRecords = ref<FormInstanceDetailRes[]>([]);
/** 过滤后的总条数，取自服务端分页 */
const queryTotal = ref(0);
/** 源表（栏目/表单定义）已删除：接口返回 404 时置位，展示失效提示而非空数据 */
const sourceUnavailable = ref(false);

const settings = computed(() => readSelectDataSpecialSettings(props.specialSettings));

const pickerTableGroups = computed(() => {
  const paths = settings.value.selectedDisplayFields;
  const fromApi = buildPickerTableGroups(displayFieldItems.value, paths);
  if (fromApi.length) return fromApi;
  return buildPickerTableGroupsFromDisplayPaths(paths);
});

const flatColumns = computed(() => flattenPickerTableColumns(pickerTableGroups.value));

const hasGroupedHeader = computed(() =>
  pickerTableGroups.value.some((group) => group.kind === 'subform'),
);

const hasSubformBodyRows = computed(() => pickerTableHasSubformRows(pickerTableGroups.value));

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

/** 多条模式按源记录分页：子表展开行跟随所属记录，不会被拆到两页 */
const QUERY_PAGE_SIZES = [10, 20, 50];
const currentPage = ref(1);
const pageSize = ref(QUERY_PAGE_SIZES[0]);

const showPagination = computed(
  () =>
    props.mode === 'runtime' &&
    settings.value.allowMultiple &&
    queryTotal.value > QUERY_PAGE_SIZES[0],
);

const displayLines = computed(() =>
  expandPickerRecordsToDisplayLines(
    queryRecords.value.map((detail) => ({
      mongoInstanceId: detail.mongo_instance_id,
      detail,
    })),
    pickerTableGroups.value,
  ),
);

const singleRecord = computed(() => queryRecords.value[0] ?? null);

/** 显示字段元数据优先取 API 结果，兜底用列自带的 stub */
function columnFieldItem(col: SelectDataPickerTableColumn): FormDesignerDisplayFieldItem {
  return fieldIndexes.value.byPath.get(col.key) ?? col.fieldItem;
}

/** 图片列渲染成缩略图，不走纯文本 */
function isImageColumn(col: SelectDataPickerTableColumn): boolean {
  return String(columnFieldItem(col).type ?? '') === 'image_upload';
}

function readSubformLineCellRaw(
  line: Record<string, unknown> | undefined,
  col: SelectDataPickerTableColumn,
): unknown {
  if (!line) return null;
  const code = String(columnFieldItem(col).code ?? '').trim();
  return code ? line[code] : null;
}

function readSubformLineCell(
  line: Record<string, unknown> | undefined,
  col: SelectDataPickerTableColumn,
): string {
  const raw = readSubformLineCellRaw(line, col);
  if (raw === null || raw === undefined) return '';
  return formatSelectDataCellValue(raw, columnFieldItem(col).type);
}

function rawCellFromDetail(
  detail: FormInstanceDetailRes,
  col: SelectDataPickerTableColumn,
): unknown {
  return extractFieldValueFromDetail(detail, columnFieldItem(col));
}

/** 多行表格里当前行对应的子表原始行 */
function rawSubformCellFromLine(
  line: SelectDataPickerDisplayLine,
  subformFieldId: string,
  col: SelectDataPickerTableColumn,
): unknown {
  const lines = line.detail.subform_values[subformFieldId] || [];
  return readSubformLineCellRaw(lines[line.lineIndex] as Record<string, unknown> | undefined, col);
}

/** 单元格同时带文本与原始值：图片列要用原始值渲染缩略图 */
type QuerySubformCell = { text: string; raw: unknown };

function buildSingleSubformRows(
  group: Extract<SelectDataPickerTableGroup, { kind: 'subform' }>,
): Array<Record<string, QuerySubformCell>> {
  const emptyRow = Object.fromEntries(
    group.columns.map((col) => [col.key, { text: props.emptyText, raw: null }]),
  );

  if (props.mode !== 'runtime' || !singleRecord.value) {
    return [emptyRow];
  }

  const lines = singleRecord.value.subform_values[group.subformFieldId] || [];
  if (!lines.length) {
    return [emptyRow];
  }

  return lines.map((line) => {
    const row: Record<string, QuerySubformCell> = {};
    for (const col of group.columns) {
      const raw = readSubformLineCellRaw(line as Record<string, unknown>, col);
      const text = readSubformLineCell(line as Record<string, unknown>, col);
      row[col.key] = { text: text || props.emptyText, raw };
    }
    return row;
  });
}

function cellTextFromDetail(detail: FormInstanceDetailRes, displayPath: string): string {
  const item = fieldIndexes.value.byPath.get(displayPath);
  if (!item) return props.emptyText;
  const raw = extractFieldValueFromDetail(detail, item);
  const text = formatSelectDataCellValue(raw, item.type);
  return text || props.emptyText;
}

function resolveScope(): { system_id: number; column_id: number } | null {
  const system_id =
    settings.value.sourceSystemId ?? resolvedSourceScope.value.systemId ?? props.currentSystemId;
  const column_id =
    settings.value.sourceColumnId ?? resolvedSourceScope.value.columnId ?? props.currentColumnId;
  if (!system_id || !column_id) return null;
  return { system_id, column_id };
}

/** 表单字段变化后的查询防抖：连续输入只在停顿后查一轮 */
const QUERY_DEBOUNCE_MS = 300;

/** 每轮加载递增；异步返回时序号不是最新的就丢弃，避免慢请求覆盖新结果 */
let loadSeq = 0;
let queryDebounceTimer: ReturnType<typeof setTimeout> | null = null;
/** 源表结构已就绪：表单字段变化时复用，不必重复拉取结构 */
let sourceMetaReady = false;

function isLatestLoad(seq: number): boolean {
  return seq === loadSeq;
}

function clearQueryDebounce(): void {
  if (queryDebounceTimer !== null) {
    clearTimeout(queryDebounceTimer);
    queryDebounceTimer = null;
  }
}

function buildDisplayFieldsQuery(): GetFormDesignerDisplayFieldsQuery | null {
  const { sourceSystemId, sourceColumnId, sourceDefinitionId: defFromSettings } = settings.value;
  if (sourceSystemId && sourceColumnId) {
    return { system_id: sourceSystemId, column_id: sourceColumnId };
  }
  if (!defFromSettings) return null;
  const headerSystemId = sourceSystemId ?? props.currentSystemId ?? null;
  return {
    definition_id: defFromSettings,
    ...(headerSystemId ? { system_id: headerSystemId } : {}),
  };
}

async function loadDisplayFields(seq: number): Promise<boolean> {
  const { sourceSystemId, sourceColumnId, sourceDefinitionId: defFromSettings } = settings.value;
  const query = buildDisplayFieldsQuery();

  if (!query) {
    displayFieldItems.value = [];
    sourceDefinitionId.value = null;
    resolvedSourceScope.value = { systemId: null, columnId: null, definitionId: null };
    return false;
  }

  try {
    const res = await getFormDesignerDisplayFields(query);
    if (!isLatestLoad(seq)) return false;
    displayFieldItems.value = res.items || [];
    const definitionId = res.definition_id ?? defFromSettings ?? null;
    sourceDefinitionId.value = definitionId;
    resolvedSourceScope.value = {
      systemId: res.system_id ?? sourceSystemId ?? props.currentSystemId ?? null,
      columnId: res.column_id ?? sourceColumnId ?? props.currentColumnId ?? null,
      definitionId,
    };
    return Boolean(definitionId);
  } catch (error) {
    if (!isLatestLoad(seq)) return false;
    if (isSelectDataSourceNotFoundError(error)) sourceUnavailable.value = true;
    displayFieldItems.value = [];
    sourceDefinitionId.value = null;
    resolvedSourceScope.value = { systemId: null, columnId: null, definitionId: null };
    return false;
  }
}

/**
 * 设计态只读表单结构，表单定义在栏目删除后仍在，结构接口查不出失效；
 * 借运行态同一个权限接口确认源栏目还在。仅 404 视为失效，无权限等其它错误不打扰设计。
 */
async function checkSourceColumnExists(seq: number): Promise<void> {
  const scope = resolveScope();
  if (!scope) return;
  try {
    await fetchFormPublishEffectiveAccess(scope.system_id, scope.column_id);
  } catch (error) {
    if (isLatestLoad(seq) && isSelectDataSourceNotFoundError(error)) {
      sourceUnavailable.value = true;
    }
  }
}

/** 查询结果补齐成详情形状，供既有的取值、图片与子表展开逻辑直接复用 */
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

function clearQueryResult(): void {
  queryRecords.value = [];
  queryTotal.value = 0;
}

/**
 * 当前配置 → 服务端查询入参。源表未就绪、范围不全或过滤条件注定无解时返回 null，不必发请求。
 */
function buildQueryRequest(): Parameters<typeof queryFormInstances>[0] | null {
  const definitionId =
    resolvedSourceScope.value.definitionId ??
    sourceDefinitionId.value ??
    settings.value.sourceDefinitionId;
  const requestScope = resolveScope();
  if (!sourceMetaReady || !definitionId || !requestScope) return null;

  const { allowMultiple } = settings.value;
  const plan = buildSelectDataServerQuery({
    groups: pickerTableGroups.value,
    filters: settings.value.filters,
    filterMatchMode: settings.value.filterMatchMode,
    // 单条模式不排序，取服务端默认顺序（最新在前）的第一条
    sortField: allowMultiple ? settings.value.sortField : '',
    sortOrder: settings.value.sortOrder,
    fieldById: fieldIndexes.value.byId,
    fieldByPath: fieldIndexes.value.byPath,
    currentFormModel: props.formModel,
    dialogFieldBySchemaId: dialogFieldBySchemaId.value,
  });
  // 例如引用的当前表单字段还没填
  if (plan.kind === 'empty') return null;

  return {
    ...requestScope,
    definition_id: definitionId,
    page: allowMultiple ? currentPage.value : 1,
    per_page: allowMultiple ? pageSize.value : 1,
    ...plan.query,
  };
}

/**
 * 运行态取数。reloadMeta=true 时重新拉取源表结构（配置变化）；
 * 仅表单字段变化时复用已就绪的结构，只重查数据。
 */
async function loadQueryData(seq: number, reloadMeta: boolean): Promise<void> {
  if (props.mode !== 'runtime') return;
  if (!settings.value.selectedDisplayFields.length) {
    clearQueryResult();
    emit('load-complete');
    return;
  }

  loading.value = true;
  try {
    if (reloadMeta || !sourceMetaReady) {
      const ready = await loadDisplayFields(seq);
      if (!isLatestLoad(seq)) return;
      sourceMetaReady = ready;
    }

    const request = buildQueryRequest();
    if (!request) {
      clearQueryResult();
      return;
    }

    const res = await queryFormInstances(request);
    if (!isLatestLoad(seq)) return;

    queryRecords.value = res.items.map(queryItemToDetail);
    queryTotal.value = res.pagination?.total ?? res.items.length;
  } catch (error) {
    if (!isLatestLoad(seq)) return;
    if (isSelectDataSourceNotFoundError(error)) sourceUnavailable.value = true;
    clearQueryResult();
  } finally {
    if (isLatestLoad(seq)) {
      loading.value = false;
      emit('load-complete');
    }
  }
}

/** 配置变化：立即重载（含源表结构） */
async function reloadForConfigChange(): Promise<void> {
  clearQueryDebounce();
  loadSeq += 1;
  const seq = loadSeq;
  sourceUnavailable.value = false;
  sourceMetaReady = false;
  currentPage.value = 1;

  if (props.mode === 'runtime') {
    await loadQueryData(seq, true).catch(() => {});
    return;
  }
  if (settings.value.selectedDisplayFields.length) {
    const loaded = await loadDisplayFields(seq).catch(() => false);
    if (loaded && isLatestLoad(seq)) await checkSourceColumnExists(seq);
  } else {
    displayFieldItems.value = [];
    sourceDefinitionId.value = null;
    resolvedSourceScope.value = { systemId: null, columnId: null, definitionId: null };
  }
  if (isLatestLoad(seq)) emit('load-complete');
}

/** 过滤条件引用的表单字段变化：防抖后只重查数据 */
function scheduleQueryForFormChange(): void {
  if (props.mode !== 'runtime') return;
  clearQueryDebounce();
  queryDebounceTimer = setTimeout(() => {
    queryDebounceTimer = null;
    // 条件变了，原页码对应的已是另一批数据
    currentPage.value = 1;
    loadSeq += 1;
    loadQueryData(loadSeq, false).catch(() => {});
  }, QUERY_DEBOUNCE_MS);
}

/** 翻页只重查数据，不重拉源表结构；进行中的防抖查询让位给这次请求 */
function reloadCurrentPage(): void {
  clearQueryDebounce();
  loadSeq += 1;
  loadQueryData(loadSeq, false).catch(() => {});
}

function onPageChange(next: number): void {
  currentPage.value = next;
  reloadCurrentPage();
}

function onPageSizeChange(size: number): void {
  pageSize.value = size;
  currentPage.value = 1;
  reloadCurrentPage();
}

/** 只序列化被过滤条件引用的字段值，表单其它字段输入不会触发查询 */
const filterFormFieldValuesKey = computed(() =>
  JSON.stringify(
    collectSelectDataFilterFormFieldValues(
      settings.value.filters,
      dialogFieldBySchemaId.value,
      props.formModel,
    ),
  ),
);

watch(
  () => [props.mode, props.specialSettings, props.currentSystemId, props.currentColumnId],
  () => {
    reloadForConfigChange().catch(() => {});
  },
  { deep: true, immediate: true },
);

watch(filterFormFieldValuesKey, () => {
  scheduleQueryForFormChange();
});

onBeforeUnmount(() => {
  clearQueryDebounce();
  loadSeq += 1;
});
</script>

<template>
  <div
    class="query-field-view"
    :class="{
      'query-field-view--runtime-bare': variant === 'runtime-bare',
      'query-field-view--dialog-panel': variant === 'dialog-panel',
      'query-field-view--loading': loading,
    }"
  >
    <div v-if="sourceUnavailable" class="query-field-view__invalid" role="alert">
      查询源表已删除或不可用，请重新配置查询来源
    </div>

    <div v-else-if="!pickerTableGroups.length" class="query-field-view__empty">
      请先配置显示字段
    </div>

    <template v-else-if="!settings.allowMultiple">
      <div class="query-field-view__single">
        <template v-for="(group, gi) in pickerTableGroups" :key="`single-${gi}`">
          <div v-if="group.kind === 'root'" class="query-field-view__row">
            <span class="query-field-view__label">{{ group.column.label }}</span>
            <span class="query-field-view__value">
              <QueryImageCell
                v-if="isImageColumn(group.column)"
                :value="
                  mode === 'runtime' && singleRecord
                    ? rawCellFromDetail(singleRecord, group.column)
                    : null
                "
                :empty-text="emptyText"
              />
              <template v-else>
                {{
                  mode === 'runtime' && singleRecord
                    ? cellTextFromDetail(singleRecord, group.column.key)
                    : emptyText
                }}
              </template>
            </span>
          </div>
          <div v-else class="query-field-view__row query-field-view__row--with-table">
            <span class="query-field-view__label">{{ group.label }}</span>
            <div class="query-field-view__subform-table-wrap">
              <table class="query-field-view__subform-table">
                <thead>
                  <tr>
                    <th v-for="col in group.columns" :key="col.key">{{ col.label }}</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="(row, ri) in buildSingleSubformRows(group)" :key="ri">
                    <td v-for="col in group.columns" :key="col.key">
                      <QueryImageCell
                        v-if="isImageColumn(col)"
                        :value="row[col.key]?.raw"
                        :empty-text="emptyText"
                      />
                      <template v-else>{{ row[col.key]?.text || emptyText }}</template>
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>
        </template>
      </div>
    </template>

    <template v-else>
      <div v-if="flatColumns.length" class="query-field-view__table-wrap">
        <div class="query-field-view__table-scroll">
          <table class="query-field-view__table">
            <thead>
              <template v-if="hasGroupedHeader">
                <tr>
                  <template v-for="(group, gi) in pickerTableGroups" :key="`g-${gi}`">
                    <th v-if="group.kind === 'root'" rowspan="2" class="query-field-view__th-root">
                      {{ group.column.label }}
                    </th>
                    <th v-else :colspan="group.columns.length" class="query-field-view__th-group">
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
                        class="query-field-view__th-sub"
                      >
                        {{ col.label }}
                      </th>
                    </template>
                  </template>
                </tr>
              </template>
              <tr v-else>
                <th v-for="col in flatColumns" :key="col.key">{{ col.label }}</th>
              </tr>
            </thead>
            <tbody>
              <template v-if="mode === 'designer'">
                <tr>
                  <td v-for="col in flatColumns" :key="col.key">{{ emptyText }}</td>
                </tr>
              </template>
              <template v-else-if="displayLines.length">
                <tr v-for="(line, idx) in displayLines" :key="`${line.mongoInstanceId}-${idx}`">
                  <template v-for="(group, gi) in pickerTableGroups" :key="`row-g-${gi}`">
                    <template v-if="group.kind === 'root'">
                      <td
                        v-if="line.isFirstLine"
                        :rowspan="hasSubformBodyRows ? line.lineCount : 1"
                      >
                        <QueryImageCell
                          v-if="isImageColumn(group.column)"
                          :value="rawCellFromDetail(line.detail, group.column)"
                          :empty-text="emptyText"
                        />
                        <template v-else>
                          {{ line.rootCells[group.column.key] || emptyText }}
                        </template>
                      </td>
                    </template>
                    <template v-else>
                      <td v-for="col in group.columns" :key="col.key">
                        <QueryImageCell
                          v-if="isImageColumn(col)"
                          :value="rawSubformCellFromLine(line, group.subformFieldId, col)"
                          :empty-text="emptyText"
                        />
                        <template v-else>{{ line.subformCells[col.key] || emptyText }}</template>
                      </td>
                    </template>
                  </template>
                </tr>
              </template>
              <tr v-else>
                <td :colspan="flatColumns.length || 1">
                  <div class="query-field-view__empty">{{ loading ? '加载中…' : emptyText }}</div>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
        <div v-if="showPagination" class="query-field-view__pagination">
          <ElPagination
            :current-page="currentPage"
            :page-size="pageSize"
            :total="queryTotal"
            :page-sizes="QUERY_PAGE_SIZES"
            :pager-count="5"
            :disabled="loading"
            layout="total, prev, pager, next, sizes"
            size="small"
            @current-change="onPageChange"
            @size-change="onPageSizeChange"
          />
        </div>
      </div>
    </template>
  </div>
</template>

<style scoped lang="scss">
.query-field-view {
  width: 100%;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  background: var(--el-fill-color-blank);
  padding: 12px 14px;
}

.query-field-view--runtime-bare {
  border: none;
  background: transparent;
  padding: 0;
}

.query-field-view__single {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.query-field-view__row {
  display: grid;
  grid-template-columns: minmax(120px, 34%) 1fr;
  gap: 12px;
  align-items: start;
  font-size: 13px;
  line-height: 1.5;
}

.query-field-view__row--with-table {
  align-items: stretch;
}

.query-field-view__label {
  color: var(--el-text-color-secondary);
  padding-top: 2px;
}

.query-field-view__value {
  color: var(--el-text-color-primary);
  word-break: break-word;
}

.query-field-view__subform-table-wrap {
  min-width: 0;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
  overflow: hidden;
}

.query-field-view__subform-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 13px;
  table-layout: auto;
}

.query-field-view__subform-table th,
.query-field-view__subform-table td {
  border: 1px solid var(--el-border-color-lighter);
  padding: 8px 10px;
  text-align: left;
  vertical-align: top;
}

.query-field-view__subform-table th {
  background: var(--el-fill-color-light);
  font-weight: 600;
  color: var(--el-text-color-regular);
  white-space: nowrap;
}

.query-field-view__subform-table td {
  color: var(--el-text-color-primary);
  word-break: break-word;
}

.query-field-view__empty {
  padding: 16px 0;
  text-align: center;
  color: var(--el-text-color-placeholder);
  font-size: 13px;
}

.query-field-view__invalid {
  padding: 12px;
  border: 1px dashed var(--el-color-warning-light-5);
  border-radius: 6px;
  background: var(--el-color-warning-light-9);
  color: var(--el-color-warning-dark-2);
  font-size: 13px;
  line-height: 1.5;
  text-align: center;
}

.query-field-view__table-wrap {
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  overflow: hidden;
}

.query-field-view__table-scroll {
  overflow-x: auto;
}

.query-field-view__table {
  width: 100%;
  border-collapse: collapse;
  font-size: 13px;
}

.query-field-view__table th,
.query-field-view__table td {
  border: 1px solid var(--el-border-color-lighter);
  padding: 8px 10px;
  text-align: left;
  vertical-align: top;
  white-space: nowrap;
}

.query-field-view__th-root,
.query-field-view__th-group,
.query-field-view__th-sub {
  background: var(--el-fill-color-light);
  font-weight: 600;
}

.query-field-view__pagination {
  display: flex;
  justify-content: flex-end;
  padding: 8px 10px;
  border-top: 1px solid var(--el-border-color-lighter);
  overflow-x: auto;
}

.query-field-view--dialog-panel {
  border: none;
  border-radius: 0;
  background: transparent;
  padding: 0;
  box-shadow: none;
}

.query-field-view--dialog-panel .query-field-view__single {
  gap: 14px;
}

.query-field-view--dialog-panel .query-field-view__row {
  grid-template-columns: minmax(112px, 148px) 1fr;
  gap: 16px;
  font-size: 14px;
}

.query-field-view--dialog-panel .query-field-view__label {
  color: #475569;
  font-weight: 500;
}

.query-field-view--dialog-panel .query-field-view__value {
  color: #1e293b;
}

.query-field-view--dialog-panel .query-field-view__subform-table-wrap {
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  overflow: hidden;
}

.query-field-view--dialog-panel .query-field-view__subform-table th,
.query-field-view--dialog-panel .query-field-view__subform-table td {
  padding: 11px 14px;
}

.query-field-view--dialog-panel .query-field-view__subform-table th {
  background: #f8fafc;
  color: #334155;
}

.query-field-view--dialog-panel .query-field-view__subform-table td {
  color: #334155;
}

.query-field-view--dialog-panel .query-field-view__table-wrap {
  border: 1px solid #dcdfe6;
  border-radius: 4px;
  overflow: visible;
}

.query-field-view--dialog-panel .query-field-view__table-scroll {
  overflow-x: auto;
  overflow-y: visible;
}

.query-field-view--dialog-panel .query-field-view__table th,
.query-field-view--dialog-panel .query-field-view__table td {
  padding: 10px 14px;
  border: 1px solid #dcdfe6;
}

.query-field-view--dialog-panel .query-field-view__empty {
  padding: 24px 0;
  color: #94a3b8;
}
</style>
