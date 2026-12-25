<script setup lang="ts">
import { computed, inject, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import { useResizeObserver } from '@vueuse/core';
import { ElMessage } from 'element-plus';
import {
  Close,
  Delete,
  Document,
  Edit,
  Filter,
  Picture,
  Plus,
  Refresh,
  Setting,
  View,
} from '@element-plus/icons-vue';
import { extractSystemAppErrorMessage } from '@/service/api/system-app';
import { hasSelectDataDisplaySelection } from '@/views/form-designer/utils/select-data-display-utils';
import SelectDataFieldView from '@/views/form-designer/modules/canvas/select-data-field-view.vue';
import QueryFieldView from '@/views/form-designer/modules/canvas/query-field-view.vue';
import FormRuntime from '@/views/form-designer/modules/runtime/form-runtime.vue';
import { isRuntimeRichTextSemanticallyEmpty } from '@/views/form-designer/modules/runtime/utils/validate-runtime';
import RichTextEditor from '@/views/form-designer/modules/canvas/rich-text-editor.vue';
import type { FormSchema, PersistedFieldSchema } from '@/views/form-designer/types/schema';
import StandardDialog from '@/components/common/standard-dialog.vue';
import ColumnSetting from '@/components/common/column-setting.vue';
import { jdy2IsSafeUrl } from '@/utils/jdy2-safe-url'; // jdy2-audit: Z-106 import
import FormPrintBatchPrintDialog from '@/views/form-print/runtime/batch-print-dialog.vue';
import ApprovalStatusBadge from '@/views/approval-app/components/status-badge.vue';
import type { RuntimeScope } from '@/views/form-designer/modules/runtime/context';
import { systemManagePageKey } from '../../service/system-manage-page-key';
import { buildInstanceEditPayloadFromSchema, mapDetailToDialogModel, mapSubformLineItemsToRows } from '../../runtime/instance';
import {
  formatSelectDataValueForTable,
  parseSelectDataRowValue,
} from '../../runtime/dialog-values';
import { cubeModelToRuntimeModel, resolveCubeFieldKey } from '../../runtime/form-runtime-adapter';
import {
  type CubeFieldSchemaNode,
  buildCubeFieldSchemaTree,
  findCubeFieldSchemaNodeByKey,
} from '../../runtime/field-schema-walker';
import {
  buildRuntimeDialogFieldsForQuery,
  buildTableRowRuntimeModel,
  buildTabsPreviewFormSchema,
  getTabsFieldHintText,
} from '../../runtime/list-field-preview';
import type { CubePersistedFileItem, DynamicTableRow } from '../../types';
import SystemManageSearchBar from './components/search-bar.vue';
import SystemManageAdvancedSearch from './components/advanced-search.vue';
import Jdy2IoToolbar from './jdy2-io/io-toolbar.vue'; // jdy2-z1
import DocgenGenerateDialog from '@/views/docgen/generate-dialog.vue';
import DocgenAutomationEntry from '@/views/docgen/automation-entry.vue';
import { type DocgenAvailableRule, fetchAvailableDocgenRules } from '@/service/api/docgen';
import AiToolBatchRunDialog from '@/views/ai-tools/runtime/batch-run-dialog.vue';

defineOptions({ name: 'SystemManageTablePanel' });

type RuntimeTableColumn = {
  key: string;
  label: string;
  type: string;
  checked?: boolean;
  /** 与表单设计器 `specialSettings.enableOptionColor`（属性面板「彩色」）一致 */
  enableOptionColor?: boolean;
  options?: Array<{ label: string; value: string; color?: string }>;
};

const page = inject(systemManagePageKey)!;
const {
  rightTitle,
  dynamicTableRows,
  shownColumns,
  shownColumnOrderKey,
  appliedColumnSettingItems,
  activeTableView,
  tableViewCounts,
  draftRows,
  draftColumnSettingItems,
  checkAllColumns,
  columnSettingOpen,
  draftShowTableBorder,
  tableBorderEnabled,
  dynamicTableTotal,
  formatDisplayValueByColumn,
  selectedFd,
  advancedSearchFields,
  advancedSearchDraft,
  advancedSearchActiveCount,
  syncAdvancedSearchDraft,
  applyAdvancedSearchFromPanel,
  resetAdvancedSearchPanel,
  tablePage,
  tablePageSize,
  selectedRowIds,
  addRow,
  openBatchPrint,
  batchPrintVisible,
  batchDeleteRows,
  refreshRows,
  onColumnPopoverShow,
  onItemCheckedChange,
  onColumnFixedChange,
  cancelColumnSetting,
  applyColumnSetting,
  onSelectionChange,
  tableSortProp,
  tableSortOrder,
  setTableSort,
  clearTableSort,
  getRowStatus,
  canDeleteRow,
  canEditRow,
  canCreateByPublish,
  canReadByPublish,
  createLockedByRule,
  canMutateByPublish,
  initiatorHeldStatusOf,
  isFlowFormColumn,
  approvalCellsOf,
  deleteDraftRow,
  getDraftRowTitle,
  getDraftRowSummary,
  getDraftSavedTime,
  openViewRowDialog: openViewRowFormDialog,
  openEditRowDialog,
  deleteRow,
  apiMode,
  listLoading,
  listLoadedOnce,
  loadSubformLines,
  loadRowRuntimeModel,
  loadInstanceDetail,
  getRowMongoId,
  patchInstance,
  currentSystemId,
  currentColumnId,
} = page;

const listPanelDialogBind = {
  alignCenter: true,
  modalClass: 'list-panel-dialog-overlay',
} as const;
const draftDrawerVisible = ref(false);
/** 窄屏时不常用的按钮先收起来，点「更多」再展开 */
const toolbarMoreOpen = ref(false);
const docgenVisible = ref(false);
const docgenRules = ref<DocgenAvailableRule[]>([]);
const docgenRecordIds = ref<string[]>([]);
let docgenRulesSeq = 0;
watch(
  () => [currentSystemId.value, currentColumnId.value] as const,
  async ([sid, cid]) => {
    docgenRulesSeq += 1;
    const mine = docgenRulesSeq;
    docgenRules.value = [];
    if (!sid || !cid) return;
    try {
      const res = await fetchAvailableDocgenRules(Number(sid), Number(cid));
      if (mine === docgenRulesSeq) docgenRules.value = res.items;
    } catch {
      // 取不到规则就不显示「生成单据」入口，不影响列表
    }
  },
  { immediate: true },
);
function openDocgen() {
  const ids = new Set(selectedRowIds.value);
  const picked = dynamicTableRows.value
    .filter((r) => ids.has(Number(r.id)))
    .map((r) => getRowMongoId(r))
    .filter((id): id is string => !!id);
  if (!picked.length) {
    ElMessage.warning('请先勾选要生成单据的记录');
    return;
  }
  if (picked.length > 50) {
    ElMessage.warning('一次最多选 50 条记录，请分几次生成');
    return;
  }
  docgenRecordIds.value = picked;
  docgenVisible.value = true;
}
/** 高级搜索弹层开关。ElPopover 的 trigger 置空，只由 toggleAdvancedSearchPopover 控制 */
const advancedSearchPopoverOpen = ref(false);
const aiBatchVisible = ref(false);
const aiBatchRows = computed(() => {
  const ids = new Set(selectedRowIds.value);
  return dynamicTableRows.value.filter((r) => ids.has(Number(r.id)));
});
const aiBatchFields = computed(() => (selectedFd.value?.schema?.fieldSchema || []) as PersistedFieldSchema[]);
function openAiBatch() {
  if (!selectedRowIds.value.length) {
    ElMessage.warning('请先勾选要处理的行');
    return;
  }
  aiBatchVisible.value = true;
}
/** 直接取单据最新内容；取不到就报错，不拿列表里的旧内容顶替（追加要接在最新内容后面） */
async function aiBatchLoadDetail(mongoId: string) {
  const detail = await loadInstanceDetail(mongoId);
  const model = mapDetailToDialogModel(detail, aiBatchFields.value);
  return { root_values: cubeModelToRuntimeModel(model, aiBatchFields.value), updated_at: detail.updated_at };
}
async function aiBatchPatchRow(mongoId: string, rootValues: Record<string, unknown>, updatedAt?: string | null) {
  // 识别结果按字段 id 给，单据里按字段标识存；不带 submit_mode，已提交的仍是已提交，草稿仍是草稿
  const keys = new Map(aiBatchFields.value.filter((f) => Object.hasOwn(rootValues, f.id)).map((f) => [resolveCubeFieldKey(f), f.id]));
  const model = Object.fromEntries([...keys].map(([key, id]) => [key, rootValues[id]]));
  const { root_values: all } = buildInstanceEditPayloadFromSchema(aiBatchFields.value, model);
  const root_values = Object.fromEntries(Object.entries(all).filter(([key]) => keys.has(key)));
  await patchInstance({ mongo_instance_id: mongoId, root_values, expected_updated_at: updatedAt });
}
const subformDetailDialogVisible = ref(false);
const richTextDialogVisible = ref(false);
const richTextDialogTitle = ref('');
const richTextDialogContent = ref('');

function openRichTextDialog(
  row: Record<string, unknown>,
  col: RuntimeTableColumn,
  event: MouseEvent,
) {
  event.stopPropagation();
  richTextDialogTitle.value = col.label;
  richTextDialogContent.value = String(row[col.key] ?? '');
  richTextDialogVisible.value = true;
}
const subformDetailDialogTitle = ref('');
const subformDetailColumns = ref<RuntimeTableColumn[]>([]);
const subformDetailRows = ref<Array<Record<string, unknown>>>([]);
const subformDetailLoading = ref(false);
const SUBFORM_DETAIL_PAGE_SIZES = [20, 50, 100];
const subformDetailPage = ref(1);
const subformDetailPageSize = ref(SUBFORM_DETAIL_PAGE_SIZES[0]);
const subformDetailTotal = ref(0);
const subformDetailShowPagination = computed(
  () => subformDetailTotal.value > SUBFORM_DETAIL_PAGE_SIZES[0],
);
let subformDetailTarget: { row: Record<string, unknown>; col: RuntimeTableColumn } | null = null;
let subformDetailRequestSeq = 0;
const selectDataDetailDialogVisible = ref(false);
const selectDataDetailDialogTitle = ref('');
const selectDataDetailValue = ref<unknown>(null);
const selectDataDetailSpecialSettings = ref<Record<string, unknown>>({});
const selectDataDetailLoading = ref(false);
const queryDetailLoading = ref(false);
const tabsDetailLoading = ref(false);
const imagePreviewLoading = ref(false);
const queryDetailDialogVisible = ref(false);
const queryDetailDialogTitle = ref('');
const queryDetailContentKey = ref(0);
const queryDetailFormModel = ref<Record<string, unknown>>({});
const queryDetailSpecialSettings = ref<Record<string, unknown>>({});
const tabsDetailDialogVisible = ref(false);
const tabsDetailDialogTitle = ref('');
const tabsPreviewSchema = ref<FormSchema | null>(null);
const tabsPreviewModel = ref<Record<string, unknown>>({});
/** 标签页明细取数的请求序号，用于丢弃过期结果 */
let tabsDetailRequestSeq = 0;
const detailDialogVisible = ref(false);
const detailDialogMaximized = ref(false);
const detailRow = ref<Record<string, unknown> | null>(null);

const detailColumns = computed(() => appliedColumnSettingItems.value);

function normalizedCellText(col: RuntimeTableColumn, value: unknown): string {
  if (col.type === 'rich_text') return getRichTextSummary(value);
  return formatDisplayValueByColumn(col, value).trim();
}

function getSelectedFieldSchema(): PersistedFieldSchema[] {
  const schema = selectedFd.value?.schema?.fieldSchema;
  return Array.isArray(schema) ? (schema as PersistedFieldSchema[]) : [];
}

const listPreviewRuntimeScope = computed<RuntimeScope | undefined>(() => {
  const sid = currentSystemId.value;
  const cid = currentColumnId.value;
  if (sid === null || sid === undefined || cid === null || cid === undefined) return undefined;
  return {
    systemId: String(sid),
    columnId: String(cid),
  };
});

const runtimeDialogFieldsForQuery = computed(() =>
  buildRuntimeDialogFieldsForQuery(getSelectedFieldSchema()),
);

function isQueryColumn(col: RuntimeTableColumn): boolean {
  return col.type === 'query';
}

function isTabsColumn(col: RuntimeTableColumn): boolean {
  return col.type === 'tabs';
}

function queryCellHintText(): string {
  return '查看查询结果';
}

function tabsCellHintText(col: RuntimeTableColumn): string {
  return getTabsFieldHintText(
    getColumnFieldSchema(col)?.specialSettings as Record<string, unknown>,
  );
}

function onQueryDetailLoadComplete(): void {
  queryDetailLoading.value = false;
}

function openQueryDetailDialog(
  row: Record<string, unknown>,
  col: RuntimeTableColumn,
  event?: MouseEvent,
): void {
  event?.stopPropagation();
  queryDetailLoading.value = true;
  queryDetailDialogTitle.value = col.label;
  queryDetailFormModel.value = buildTableRowRuntimeModel(getSelectedFieldSchema(), row);
  queryDetailSpecialSettings.value = (getColumnFieldSchema(col)?.specialSettings || {}) as Record<
    string,
    unknown
  >;
  queryDetailContentKey.value += 1;
  queryDetailDialogVisible.value = true;
}

async function openTabsDetailDialog(
  row: Record<string, unknown>,
  col: RuntimeTableColumn,
  event?: MouseEvent,
): Promise<void> {
  event?.stopPropagation();
  const field = getColumnFieldSchema(col);
  if (!field) return;
  tabsDetailLoading.value = true;
  tabsPreviewSchema.value = null;
  tabsPreviewModel.value = {};
  tabsDetailDialogTitle.value = col.label;
  tabsDetailDialogVisible.value = true;
  tabsDetailRequestSeq += 1;
  const requestId = tabsDetailRequestSeq;
  await nextTick();
  tabsPreviewSchema.value = buildTabsPreviewFormSchema(
    field.id,
    getSelectedFieldSchema(),
    selectedFd.value?.schema?.formSchema,
  );
  // 标签页内的字段多半不是列表列，必须取完整明细才能回显
  const model = await loadRowRuntimeModel(row as DynamicTableRow);
  // 取数期间可能已关闭弹窗或改点了别的行，此时丢弃这次结果
  if (requestId !== tabsDetailRequestSeq || !tabsDetailDialogVisible.value) return;
  tabsPreviewModel.value = model;
  await nextTick();
  tabsDetailLoading.value = false;
}

function isEmptyCell(col: RuntimeTableColumn, value: unknown): boolean {
  if (col.type === 'attachment' || col.type === 'image_upload') {
    return getUploadChipText(col, value) === '';
  }
  if (col.type === 'rich_text') {
    return isRuntimeRichTextSemanticallyEmpty(value);
  }
  if (isQueryColumn(col) || isTabsColumn(col)) {
    return false;
  }
  if (isSelectDataColumn(col)) {
    return !hasSelectDataDisplaySelection(parseSelectDataRowValue(value));
  }
  return normalizedCellText(col, value) === '';
}

function isSelectDataColumn(col: RuntimeTableColumn): boolean {
  return col.type === 'select_data' || col.type === 'data_select';
}

function getColumnFieldSchema(col: RuntimeTableColumn): PersistedFieldSchema | null {
  const schema = selectedFd.value?.schema?.fieldSchema;
  if (!Array.isArray(schema)) return null;
  return (
    schema.find(
      (field) => resolveCubeFieldKey(field) === col.key || String(field.code || '') === col.key,
    ) ?? null
  );
}

function getSelectDataSpecialSettings(col: RuntimeTableColumn): Record<string, unknown> {
  return (getColumnFieldSchema(col)?.specialSettings || {}) as Record<string, unknown>;
}

function selectDataCellSummary(value: unknown): string {
  return formatSelectDataValueForTable(parseSelectDataRowValue(value));
}

async function openSelectDataDetailDialog(
  row: Record<string, unknown>,
  col: RuntimeTableColumn,
  event?: MouseEvent,
): Promise<void> {
  event?.stopPropagation();
  selectDataDetailLoading.value = true;
  selectDataDetailDialogTitle.value = col.label;
  selectDataDetailValue.value = parseSelectDataRowValue(row[col.key]);
  selectDataDetailSpecialSettings.value = getSelectDataSpecialSettings(col);
  selectDataDetailDialogVisible.value = true;
  await nextTick();
  selectDataDetailLoading.value = false;
}

/** 列最小宽度（px）：偏小一点，短内容时一屏多列；超长靠双行截断 + tooltip */
const TABLE_COL_MIN_WIDTH_BY_TYPE: Record<string, number> = {
  date_range: 240,
  date_time: 168,
  textarea: 180,
  input_text: 160,
  number: 96,
  radio: 120,
  select: 120,
  checkbox: 132,
  multi_select: 140,
  member_picker: 128,
  member_multi: 140,
  department_picker: 128,
  department_multi: 140,
  select_data: 140,
  data_select: 140,
  serial_number: 120,
  subform: 128,
  tabs: 128,
  query: 140,
  attachment: 144,
  image_upload: 144,
};

/** 列最大宽度（px）：先把单元格夹在 min~max；若仍有剩余宽度再按比例加宽铺满容器 */
const TABLE_COL_MAX_WIDTH_BY_TYPE: Record<string, number> = {
  date_range: 340,
  date_time: 240,
  textarea: 260,
  input_text: 240,
  number: 140,
  radio: 200,
  select: 200,
  checkbox: 260,
  multi_select: 280,
  member_picker: 240,
  member_multi: 260,
  department_picker: 240,
  department_multi: 260,
  select_data: 280,
  data_select: 280,
  serial_number: 240,
  subform: 240,
  tabs: 240,
  query: 280,
  attachment: 280,
  image_upload: 280,
};

const TABLE_SURFACE_FIXED_COLUMNS_PX = 52 + 58 + 200;
const TABLE_SURFACE_SCROLLBAR_SLACK_PX = 14;
/** 流程表单多出的流程状态、当前节点、当前审批人三列，与模板里的列宽一致 */
const APPROVAL_COLUMN_WIDTHS_PX = { status: 100, node: 140, assignees: 160 } as const;
const APPROVAL_COLUMNS_TOTAL_PX =
  APPROVAL_COLUMN_WIDTHS_PX.status +
  APPROVAL_COLUMN_WIDTHS_PX.node +
  APPROVAL_COLUMN_WIDTHS_PX.assignees;

/** 动态列数 ≥ 此时用像素宽度分配；更少时只用 min-width + fit，避免列极少时总和撑不满容器留白 */
const DYNAMIC_COL_EXPLICIT_PIXEL_WIDTH_MIN_COUNT = 7;

/** 列表列最小宽度 */
function runtimeTableColumnMinWidth(col: RuntimeTableColumn): number {
  const w = TABLE_COL_MIN_WIDTH_BY_TYPE[col.type];
  return typeof w === 'number' ? w : 132;
}

function runtimeTableColumnMaxWidth(col: RuntimeTableColumn): number {
  const w = TABLE_COL_MAX_WIDTH_BY_TYPE[col.type];
  return typeof w === 'number' ? w : 240;
}

/** 轮转加宽直至列像素之和不少于 targetSum（用于吃满表格可用宽度） */
function growWidthsToTotal(w: number[], targetSum: number): void {
  const n = w.length;
  if (!n) return;
  let sum = w.reduce((acc, wi) => acc + wi, 0);
  let i = 0;
  let guard = 0;
  const budget = Math.max(0, targetSum - sum) + n + 80;
  while (sum < targetSum && guard < budget) {
    w[i % n]! += 1;
    sum += 1;
    i += 1;
    guard += 1;
  }
}

/**
 * 将「扣除固定列后」的可分配宽度分配给各动态列：
 * - 先按均等目标夹在 [min,max]
 * - 剩余宽度优先加在未到 max 的列上；仍有多余再加到任意列直至铺满（避免单列被 fit 扯得过肥）
 */
function distributeDynamicColumnWidthsPx(
  cols: RuntimeTableColumn[],
  availForDynamic: number,
): number[] {
  const n = cols.length;
  if (n === 0) return [];
  const mins = cols.map(runtimeTableColumnMinWidth);
  const maxs = cols.map(runtimeTableColumnMaxWidth);

  const safeAvail = Math.max(0, availForDynamic);
  const fair = Math.floor(safeAvail / n);
  const w = cols.map((_, i) => Math.min(maxs[i]!, Math.max(mins[i]!, fair)));

  let slack = safeAvail - w.reduce((sum, wi) => sum + wi, 0);
  let guard = 0;
  while (slack > 0 && guard < 8000) {
    guard += 1;
    let placed = false;
    for (let i = 0; i < n && slack > 0; i += 1) {
      if (w[i]! < maxs[i]!) {
        w[i]! += 1;
        slack -= 1;
        placed = true;
      }
    }
    if (!placed) break;
  }
  const stretchCeil = cols.map((_, i) => Math.min(400, maxs[i]! + 88));
  guard = 0;
  while (slack > 0 && guard < 16000) {
    guard += 1;
    let placed = false;
    for (let i = 0; i < n && slack > 0; i += 1) {
      if (w[i]! < stretchCeil[i]!) {
        w[i]! += 1;
        slack -= 1;
        placed = true;
      }
    }
    if (!placed) break;
  }

  slack = safeAvail - w.reduce((sum, wi) => sum + wi, 0);
  guard = 0;
  while (slack < 0 && guard < 8000) {
    guard += 1;
    let bi = -1;
    let bv = -1;
    for (let i = 0; i < n; i += 1) {
      if (w[i]! > mins[i]! && w[i]! >= bv) {
        bv = w[i]!;
        bi = i;
      }
    }
    if (bi === -1) break;
    w[bi]! -= 1;
    slack += 1;
  }

  growWidthsToTotal(w, safeAvail);

  return w;
}

const tableAreaRef = ref<HTMLElement | null>(null);
const tableSurfaceRef = ref<HTMLElement | null>(null);
const tableSurfaceWidth = ref(
  typeof window !== 'undefined' ? Math.min(window.innerWidth, 1600) : 1200,
);
const tableMaxHeight = ref(320);
const dynamicTableRef = ref<{ doLayout?: () => void; clearSort?: () => void } | null>(null);
let tableLayoutCleanup: (() => void) | null = null;

function resolveTableHorizontalScrollEl(): HTMLElement | null {
  const root = tableSurfaceRef.value;
  if (!root) return null;
  const wrap = root.querySelector('.el-table__body-wrapper .el-scrollbar__wrap');
  if (wrap instanceof HTMLElement) return wrap;
  const body = root.querySelector('.el-table__body-wrapper');
  return body instanceof HTMLElement ? body : null;
}

function syncTableLayout(): void {
  nextTick(() => {
    dynamicTableRef.value?.doLayout?.();
  });
}

function bindTableLayoutSync(): void {
  tableLayoutCleanup?.();
  tableLayoutCleanup = null;
  nextTick(() => {
    dynamicTableRef.value?.doLayout?.();
    const scrollEl = resolveTableHorizontalScrollEl();
    if (!scrollEl) return;
    const onScroll = () => dynamicTableRef.value?.doLayout?.();
    scrollEl.addEventListener('scroll', onScroll, { passive: true });
    tableLayoutCleanup = () => scrollEl.removeEventListener('scroll', onScroll);
  });
}

useResizeObserver(tableAreaRef, (entries) => {
  const entry = entries[0];
  if (!entry) return;
  const w = Math.floor(entry.contentRect.width);
  if (w > 0) tableSurfaceWidth.value = w;
  const h = Math.floor(entry.contentRect.height);
  if (h > 0) tableMaxHeight.value = h;
  syncTableLayout();
});

watch(
  () =>
    [
      dynamicTableRows.value,
      shownColumns.value,
      tableBorderEnabled.value,
      tableMaxHeight.value,
      tablePage.value,
      tablePageSize.value,
    ] as const,
  () => bindTableLayoutSync(),
  { flush: 'post' },
);

onMounted(() => bindTableLayoutSync());
onUnmounted(() => {
  tableLayoutCleanup?.();
});

const dynamicColumnWidthsPx = computed(() => {
  const cols = shownColumns.value;
  const n = cols.length;
  if (!n) return [];
  const avail = Math.max(
    240,
    tableSurfaceWidth.value -
      TABLE_SURFACE_FIXED_COLUMNS_PX -
      (isFlowFormColumn.value ? APPROVAL_COLUMNS_TOTAL_PX : 0) -
      TABLE_SURFACE_SCROLLBAR_SLACK_PX,
  );
  return distributeDynamicColumnWidthsPx(cols, avail);
});

const tableUseExplicitColumnWidths = computed(
  () => shownColumns.value.length >= DYNAMIC_COL_EXPLICIT_PIXEL_WIDTH_MIN_COUNT,
);

function getRowIndex(index: number): number {
  return (tablePage.value - 1) * tablePageSize.value + index + 1;
}

function compareColumnCellValues(
  valueA: unknown,
  valueB: unknown,
  col: RuntimeTableColumn,
): number {
  const emptyA = isEmptyCell(col, valueA);
  const emptyB = isEmptyCell(col, valueB);
  if (emptyA && emptyB) return 0;
  if (emptyA) return 1;
  if (emptyB) return -1;

  if (col.type === 'number') {
    const numA = Number(valueA);
    const numB = Number(valueB);
    if (!Number.isNaN(numA) && !Number.isNaN(numB)) return numA - numB;
  }

  if (col.type === 'date_time' || col.type === 'date_range') {
    const timeA = Date.parse(String(valueA ?? ''));
    const timeB = Date.parse(String(valueB ?? ''));
    if (!Number.isNaN(timeA) && !Number.isNaN(timeB)) return timeA - timeB;
  }

  if (col.type === 'subform') {
    return getSubformRowCount(valueA) - getSubformRowCount(valueB);
  }

  return normalizedCellText(col, valueA).localeCompare(normalizedCellText(col, valueB), 'zh-CN', {
    numeric: true,
    sensitivity: 'base',
  });
}

function onDynamicTableSortChange(payload: {
  prop: string;
  order: 'ascending' | 'descending' | null;
}): void {
  setTableSort(payload.prop || '', payload.order);
}

const displayTableRows = computed(() => {
  const rows = dynamicTableRows.value.slice();
  // apiMode 下排序由服务端完成，返回的就是排好的当页；这里再排一次只会打乱跨页顺序
  if (apiMode.value) return rows;
  const prop = tableSortProp.value;
  const order = tableSortOrder.value;
  if (!prop || !order) return rows;

  const col = shownColumns.value.find((item) => item.key === prop);
  if (!col) return rows;

  const direction = order === 'ascending' ? 1 : -1;
  return rows.sort(
    (rowA, rowB) => direction * compareColumnCellValues(rowA[prop], rowB[prop], col),
  );
});

/**
 * 换视图或改列时清掉排序：被隐藏的列排不了，视图切换也重置了取数条件。
 *
 * 翻页不在此列。原先排序只作用于当页，翻页留着排序状态会造成「表头有箭头、顺序却是原始的」，
 * 所以连翻页一起清；现在排序由服务端跨页执行，翻页必须保留。
 */
watch(
  () => [activeTableView.value, shownColumns.value] as const,
  () => {
    clearTableSort();
    nextTick(() => dynamicTableRef.value?.clearSort?.());
  },
);

function getMultiValueTags(col: RuntimeTableColumn, value: unknown): string[] {
  return normalizedCellText(col, value)
    .split(',')
    .map((item) => item.trim())
    .filter(Boolean);
}

/** 列表单元格选项着色：按列 options.color 匹配展示 token */
function choiceOptionTextStyle(
  col: RuntimeTableColumn,
  displayToken: string,
): Record<string, string> {
  if (col.enableOptionColor !== true) return {};
  const token = String(displayToken || '').trim();
  if (!token) return {};
  const opts = col.options;
  if (!Array.isArray(opts) || !opts.length) return {};
  const hit = opts.find((o) => o.value === token || o.label === token);
  const c = hit?.color;
  if (typeof c === 'string' && c.trim() !== '') {
    return { color: c.trim() };
  }
  return {};
}

function parseArrayValue(value: unknown): Array<Record<string, unknown>> | null {
  if (Array.isArray(value)) return value.filter((item) => item && typeof item === 'object');
  if (typeof value !== 'string' || !value.trim()) return [];
  try {
    const parsed = JSON.parse(value) as unknown;
    if (!Array.isArray(parsed)) return null;
    return parsed.filter((item) => item && typeof item === 'object') as Array<
      Record<string, unknown>
    >;
  } catch {
    return null;
  }
}

function getArrayItems(value: unknown): Array<Record<string, unknown>> {
  return parseArrayValue(value) || [];
}

function getUploadChipText(col: RuntimeTableColumn, value: unknown): string {
  const items = parseArrayValue(value);
  const fallback = normalizedCellText(col, value);
  if (items === null) return fallback;
  if (!items.length) return '';
  if (col.type === 'image_upload') {
    if (items.length === 1) return String(items[0]?.name || '图片');
    return `共 ${items.length} 张图片`;
  }
  if (items.length === 1) return String(items[0]?.name || '附件');
  return `共 ${items.length} 个附件`;
}

/** 表格单元格附件/图片结构化解析（与弹框 CubePersistedFileItem 对齐） */
function normalizeUploadItems(value: unknown): CubePersistedFileItem[] {
  const parsed = parseArrayValue(value);
  if (parsed === null) return [];
  return parsed.map((row, idx) => ({
    name: String(row.name || '文件'),
    size: Number(row.size) || 0,
    type: String(row.type || ''),
    uid: String(row.uid || `f_${idx}_${String(row.name || '')}`),
    url: typeof row.url === 'string' && row.url.trim() ? row.url.trim() : undefined,
  }));
}

function attachmentDownloadQuestion(file: CubePersistedFileItem): string {
  return `是否下载「${file.name || '附件'}」？`;
}

function triggerFileDownload(item: CubePersistedFileItem): void {
  const url = String(item.url || '').trim();
  if (!url) {
    ElMessage.warning('暂无可下载地址');
    return;
  }
  // jdy2-audit: Z-106 guard —— 附件地址是记录里的数据，不在白名单协议内就不交给浏览器
  if (!jdy2IsSafeUrl(url)) {
    ElMessage.warning('附件地址不受支持，已阻止打开');
    return;
  }
  try {
    const a = document.createElement('a');
    a.href = url;
    a.download = item.name || 'download';
    if (/^https?:\/\//i.test(url)) {
      a.target = '_blank';
      a.rel = 'noopener noreferrer';
    }
    document.body.appendChild(a);
    a.click();
    document.body.removeChild(a);
  } catch {
    window.open(url, '_blank', 'noopener,noreferrer');
  }
}

const imagePreviewVisible = ref(false);
const imagePreviewItems = ref<Array<{ name: string; url: string }>>([]);
const imagePreviewSrcList = computed(() => imagePreviewItems.value.map((i) => i.url));

async function openImagePreviewInTable(raw: unknown): Promise<void> {
  const items = normalizeUploadItems(raw).filter((i) => i.url);
  if (!items.length) {
    ElMessage.warning('暂无可用图片地址，无法预览');
    return;
  }
  imagePreviewLoading.value = true;
  imagePreviewItems.value = items.map((i) => ({
    name: i.name || '图片',
    url: String(i.url),
  }));
  imagePreviewVisible.value = true;
  await nextTick();
  imagePreviewLoading.value = false;
}

watch(subformDetailDialogVisible, (visible) => {
  if (!visible) subformDetailLoading.value = false;
});
watch(selectDataDetailDialogVisible, (visible) => {
  if (!visible) selectDataDetailLoading.value = false;
});
watch(queryDetailDialogVisible, (visible) => {
  if (!visible) queryDetailLoading.value = false;
});
watch(tabsDetailDialogVisible, (visible) => {
  if (!visible) {
    tabsDetailLoading.value = false;
    tabsPreviewSchema.value = null;
  }
});
watch(imagePreviewVisible, (visible) => {
  if (!visible) imagePreviewLoading.value = false;
});

/** 表格单元缩略图：取首张带地址图片 */
function firstUploadImageThumbUrl(raw: unknown): string {
  const first = normalizeUploadItems(raw).find((i) => Boolean(i.url));
  return first?.url ? String(first.url) : '';
}

function cubeUploadChipLabel(col: RuntimeTableColumn, raw: unknown): string {
  return getUploadChipText(col, raw) || '--';
}

/** 悬停展示完整文件名（多文件时为列表摘要） */
function cubeUploadPillTitle(col: RuntimeTableColumn, raw: unknown): string {
  const items = normalizeUploadItems(raw);
  if (items.length === 1)
    return String(items[0]?.name || '').trim() || cubeUploadChipLabel(col, raw);
  return cubeUploadChipLabel(col, raw);
}

function getSubformBadgeText(value: unknown): string {
  const rows = parseArrayValue(value);
  if (rows === null) return '共 0 条明细';
  return `共 ${rows.length} 条明细`;
}

function getSubformRowCount(value: unknown): number {
  return getArrayItems(value).length;
}

function getRichTextSummary(value: unknown): string {
  const raw = String(value ?? '').trim();
  if (!raw) return '';
  return raw
    .replace(/&nbsp;/gi, ' ')
    .replace(/&#160;/gi, ' ')
    .replace(/\u00A0/g, ' ')
    .replace(/<br\s*\/?>/gi, ' ')
    .replace(/<[^>]+>/g, '')
    .replace(/\u200B/g, '')
    .replace(/\s+/g, ' ')
    .trim();
}

function getCubeFieldSchemaTree(): CubeFieldSchemaNode[] {
  const fieldSchema = selectedFd.value?.schema?.fieldSchema;
  if (!Array.isArray(fieldSchema) || !fieldSchema.length) return [];
  return buildCubeFieldSchemaTree(fieldSchema as PersistedFieldSchema[]);
}

function getSubformFieldNode(col: RuntimeTableColumn): CubeFieldSchemaNode | null {
  const node = findCubeFieldSchemaNodeByKey(getCubeFieldSchemaTree(), col.key);
  return node?.type === 'subform' ? node : null;
}

function mapSubformColumnNodesToTableColumns(
  cols: CubeFieldSchemaNode[] | undefined,
): RuntimeTableColumn[] {
  return (cols || []).map((item) => {
    const options = Array.isArray(item.options)
      ? item.options.map((opt, index) => ({
          label: String(opt.label || `选项${index + 1}`),
          value: String(opt.value || opt.label || `option_${index + 1}`),
          ...(typeof opt.color === 'string' && opt.color.trim() ? { color: opt.color.trim() } : {}),
        }))
      : undefined;
    return {
      key: String(item.key || ''),
      label: String(item.label || item.key || '未命名字段'),
      type: String(item.type || ''),
      ...(item.enableOptionColor === true ? { enableOptionColor: true as const } : {}),
      ...(options?.length ? { options } : {}),
    };
  });
}

function getSubformColumns(col: RuntimeTableColumn): RuntimeTableColumn[] {
  const field = getSubformFieldNode(col);
  return mapSubformColumnNodesToTableColumns(field?.subformColumnFields);
}

function resolveSubformDetailColumns(
  col: RuntimeTableColumn,
  rows: Array<Record<string, unknown>>,
): RuntimeTableColumn[] {
  const schemaColumns = getSubformColumns(col);
  if (schemaColumns.length) return schemaColumns;
  return Object.keys(rows[0] || {}).map((key) => ({ key, label: key, type: '' }));
}

async function openSubformDetailDialog(
  row: Record<string, unknown>,
  col: RuntimeTableColumn,
  event?: MouseEvent,
): Promise<void> {
  event?.stopPropagation();
  subformDetailTarget = { row, col };
  subformDetailDialogTitle.value = `${col.label} 明细`;
  subformDetailDialogVisible.value = true;
  subformDetailRows.value = [];
  subformDetailTotal.value = 0;
  subformDetailPage.value = 1;
  subformDetailColumns.value = getSubformColumns(col);
  await loadSubformDetailPage();
}

/** 接口模式按页向后端取明细；本地数据模式按页切片 */
async function fetchSubformDetailPage(target: {
  row: Record<string, unknown>;
  col: RuntimeTableColumn;
}): Promise<{ rows: Array<Record<string, unknown>>; total: number } | null> {
  const field = getSubformFieldNode(target.col);
  if (apiMode.value && field?.schemaFieldId) {
    const mongoId = getRowMongoId(target.row as DynamicTableRow);
    if (!mongoId) {
      ElMessage.warning('无法解析实例 id，暂不能加载子表明细');
      return null;
    }
    const res = await loadSubformLines(mongoId, String(field.schemaFieldId), {
      page: subformDetailPage.value,
      perPage: subformDetailPageSize.value,
    });
    const rows = mapSubformLineItemsToRows(res.items, field.subformColumnFields || []);
    return { rows, total: Number(res.pagination?.total ?? rows.length) };
  }

  const allRows = getArrayItems(target.row[target.col.key]);
  const start = (subformDetailPage.value - 1) * subformDetailPageSize.value;
  return {
    rows: allRows.slice(start, start + subformDetailPageSize.value),
    total: allRows.length,
  };
}

async function loadSubformDetailPage(): Promise<void> {
  const target = subformDetailTarget;
  if (!target) return;
  subformDetailRequestSeq += 1;
  const seq = subformDetailRequestSeq;
  subformDetailLoading.value = true;
  try {
    const result = await fetchSubformDetailPage(target);
    if (seq !== subformDetailRequestSeq || !result) return;
    subformDetailRows.value = result.rows;
    subformDetailTotal.value = result.total;
    if (!subformDetailColumns.value.length) {
      subformDetailColumns.value = resolveSubformDetailColumns(target.col, result.rows);
    }
  } catch (error) {
    if (seq !== subformDetailRequestSeq) return;
    subformDetailRows.value = [];
    ElMessage.error(extractSystemAppErrorMessage(error));
  } finally {
    if (seq === subformDetailRequestSeq) subformDetailLoading.value = false;
  }
}

function onSubformDetailPageChange(nextPage: number): void {
  subformDetailPage.value = nextPage;
  loadSubformDetailPage().catch(() => undefined);
}

function onSubformDetailPageSizeChange(size: number): void {
  subformDetailPageSize.value = size;
  subformDetailPage.value = 1;
  loadSubformDetailPage().catch(() => undefined);
}

function closeDetailDialog(): void {
  detailDialogVisible.value = false;
}

function editFromDetail(): void {
  if (!detailRow.value) return;
  closeDetailDialog();
  openEditRowDialog(detailRow.value as any);
}

const HELD_STATUS_LABEL = { returned: '已退回', revoked: '已撤回' } as const;

function rowStatusLabel(row: Record<string, unknown> | null | undefined): string {
  if (getRowStatus(row as any) === 'draft') return '草稿';
  const held = initiatorHeldStatusOf(row as any);
  return held ? HELD_STATUS_LABEL[held] : '已提交';
}

function rowStatusClass(row: Record<string, unknown> | null | undefined): string {
  if (getRowStatus(row as any) === 'draft') return 'runtime-status-chip--draft';
  const held = initiatorHeldStatusOf(row as any);
  if (held === 'returned') return 'runtime-status-chip--returned';
  // 撤回是自己收回的，不是被打回来，别跟退回用同一种警示色
  if (held === 'revoked') return 'runtime-status-chip--revoked';
  return 'runtime-status-chip--submitted';
}

function applyAdvancedSearchAndClose(): void {
  applyAdvancedSearchFromPanel();
  advancedSearchPopoverOpen.value = false;
}

function toggleAdvancedSearchPopover(): void {
  advancedSearchPopoverOpen.value = !advancedSearchPopoverOpen.value;
  if (advancedSearchPopoverOpen.value) {
    syncAdvancedSearchDraft();
  }
}

/** 放弃本次在弹层内的编辑，恢复为已应用的搜索条件，并关闭 */
function cancelAdvancedSearchAndClose(): void {
  syncAdvancedSearchDraft();
  advancedSearchPopoverOpen.value = false;
}

function openDraftDrawer(): void {
  draftDrawerVisible.value = true;
}

function closeDraftDrawer(): void {
  draftDrawerVisible.value = false;
}

function editDraftRow(row: Record<string, unknown>): void {
  closeDraftDrawer();
  openEditRowDialog(row as any);
}

async function removeDraftRow(row: Record<string, unknown>, event?: MouseEvent): Promise<void> {
  event?.stopPropagation();
  await deleteDraftRow(row as any);
}
</script>

<template>
  <div class="dynamic-table-list-card">
    <div class="dynamic-table-viewbar">
      <div class="dynamic-table-title-block">
        <div class="dynamic-table-title" :title="rightTitle">{{ rightTitle }}</div>
      </div>
      <div class="dynamic-table-view-tabs" aria-label="数据视图">
        <button class="dynamic-table-view-tab" type="button" @click="openDraftDrawer">
          草稿箱
          <span class="dynamic-table-view-tab__badge">{{ tableViewCounts.draft }}</span>
        </button>
      </div>
    </div>

    <div class="dynamic-table-toolbar" :class="{ 'is-more-open': toolbarMoreOpen }">
      <div class="dynamic-table-toolbar__left">
        <span
          v-if="createLockedByRule"
          class="dg-locked-note"
          title="这张表单的单据由自动化规则生成，不能手工新增；规则停用或删除后恢复"
        >
          仅由规则生成
        </span>
        <ElButton
          v-if="canCreateByPublish"
          class="runtime-btn runtime-btn--primary"
          :icon="Plus"
          @click="addRow"
        >
          新增
        </ElButton>
        <ElButton
          v-if="canMutateByPublish"
          class="runtime-btn runtime-btn--danger"
          :icon="Delete"
          :disabled="!selectedRowIds.length"
          @click="batchDeleteRows"
        >
          批量删除
        </ElButton>
        <ElButton
          class="runtime-btn runtime-btn--ghost dynamic-table-toolbar__extra"
          :disabled="!selectedRowIds.length"
          @click="openBatchPrint"
        >
          <template #icon>
            <SvgIcon local-icon="table-print" class="text-icon" />
          </template>
          批量打印
        </ElButton>
        <span class="dynamic-table-toolbar__extra dynamic-table-toolbar__group"><Jdy2IoToolbar /></span>
        <ElButton
          v-if="docgenRules.length"
          class="runtime-btn runtime-btn--ghost dynamic-table-toolbar__extra"
          :disabled="!selectedRowIds.length"
          @click="openDocgen"
        >
          生成单据
        </ElButton>
        <DocgenAutomationEntry :system-id="Number(currentSystemId)" :column-id="Number(currentColumnId)" :column-name="rightTitle" />
      </div>
        <ElButton
          class="runtime-btn runtime-btn--ghost dynamic-table-toolbar__extra"
          :disabled="!selectedRowIds.length"
          @click="openAiBatch"
        >
          批量 AI
        </ElButton>

      <div class="dynamic-table-toolbar__right">
        <SystemManageSearchBar class="dynamic-table-toolbar__search" />
        <div class="dynamic-table-toolbar__actions">
          <ElPopover
            v-model:visible="advancedSearchPopoverOpen"
            :trigger="[]"
            placement="bottom-end"
            :width="860"
            :persistent="true"
            :hide-after="0"
            popper-class="advanced-search-popover"
          >
            <template #reference>
              <ElButton
                class="runtime-btn runtime-btn--ghost"
                :class="{ 'runtime-btn--active': advancedSearchActiveCount > 0 }"
                :icon="Filter"
                @click.stop="toggleAdvancedSearchPopover"
              >
                高级搜索
                <span v-if="advancedSearchActiveCount > 0" class="runtime-btn__badge">
                  {{ advancedSearchActiveCount }}
                </span>
              </ElButton>
            </template>
            <div class="advanced-search-panel" @click.stop>
              <div class="advanced-search-panel__title">高级搜索</div>
              <SystemManageAdvancedSearch
                v-if="advancedSearchFields.length"
                v-model="advancedSearchDraft"
                :fields="advancedSearchFields"
              />
              <div v-else class="advanced-search-panel__empty">当前表单暂无可搜索字段</div>
              <div class="advanced-search-panel__actions">
                <ElButton @click="cancelAdvancedSearchAndClose">取消</ElButton>
                <div class="advanced-search-panel__actions-right">
                  <ElButton @click="resetAdvancedSearchPanel">重置</ElButton>
                  <ElButton type="primary" @click="applyAdvancedSearchAndClose">搜索</ElButton>
                </div>
              </div>
            </div>
          </ElPopover>

          <ColumnSetting
            v-model:visible="columnSettingOpen"
            v-model:border="draftShowTableBorder"
            v-model:items="draftColumnSettingItems"
            v-model:check-all="checkAllColumns"
            :trigger-disabled="!appliedColumnSettingItems.length"
            @show="onColumnPopoverShow"
            @hide="cancelColumnSetting"
            @checked-change="onItemCheckedChange"
            @fixed-change="onColumnFixedChange"
            @apply="applyColumnSetting"
            @cancel="cancelColumnSetting"
          >
            <template #reference>
              <ElButton
                class="runtime-btn runtime-btn--ghost dynamic-table-toolbar__extra"
                :icon="Setting"
                :disabled="!appliedColumnSettingItems.length"
              >
                列表设置
              </ElButton>
            </template>
          </ColumnSetting>
          <ElButton
            class="runtime-icon-btn runtime-icon-btn--toolbar"
            :icon="Refresh"
            aria-label="刷新"
            @click="refreshRows"
          />
          <ElButton
            class="runtime-btn runtime-btn--ghost dynamic-table-toolbar__more"
            :aria-expanded="toolbarMoreOpen"
            @click="toolbarMoreOpen = !toolbarMoreOpen"
          >
            {{ toolbarMoreOpen ? '收起' : '更多' }}
          </ElButton>
        </div>
      </div>
    </div>

    <div ref="tableAreaRef" class="dynamic-table-area">
      <div
        ref="tableSurfaceRef"
        v-loading="listLoading && listLoadedOnce"
        class="list-table-surface"
      >
        <ElTable
          :key="shownColumnOrderKey"
          ref="dynamicTableRef"
          :data="displayTableRows"
          row-key="id"
          fit
          :border="tableBorderEnabled"
          stripe
          :max-height="tableMaxHeight"
          class="list-table"
          :class="{
            'list-table--few-cols': !tableUseExplicitColumnWidths,
            'list-table--borderless': !tableBorderEnabled,
          }"
          header-row-class-name="list-table__header"
          @selection-change="onSelectionChange"
          @sort-change="onDynamicTableSortChange"
        >
          <ElTableColumn type="selection" width="52" align="center" fixed="left" />

          <ElTableColumn
            label="序号"
            width="58"
            align="center"
            header-align="center"
            fixed="left"
            class-name="dynamic-table__index-cell"
            header-cell-class-name="dynamic-table__index-head"
          >
            <template #default="{ row, $index }">
              <div class="dynamic-table__index">
                <span>{{ getRowIndex($index) }}</span>
                <span
                  v-if="getRowStatus(row) === 'draft'"
                  class="runtime-status-chip runtime-status-chip--draft dynamic-table__draft-chip"
                >
                  草稿
                </span>
              </div>
            </template>
          </ElTableColumn>

          <ElTableColumn
            v-for="(col, colIndex) in shownColumns"
            :key="col.key"
            v-bind="
              tableUseExplicitColumnWidths
                ? { width: dynamicColumnWidthsPx[colIndex] ?? runtimeTableColumnMinWidth(col) }
                : {}
            "
            :prop="col.key"
            :label="col.label"
            :min-width="runtimeTableColumnMinWidth(col)"
            :fixed="col.fixed ? 'left' : undefined"
            sortable="custom"
            align="center"
            header-align="center"
            show-overflow-tooltip
          >
            <template #default="{ row }">
              <span v-if="isEmptyCell(col, row[col.key])" class="dynamic-cell dynamic-cell--empty">
                --
              </span>
              <span
                v-else-if="col.type === 'radio' || col.type === 'select'"
                class="dynamic-cell dynamic-cell-chip dynamic-cell-chip--select"
              >
                <span :style="choiceOptionTextStyle(col, normalizedCellText(col, row[col.key]))">
                  {{ normalizedCellText(col, row[col.key]) }}
                </span>
              </span>
              <span
                v-else-if="col.type === 'checkbox' || col.type === 'multi_select'"
                class="dynamic-cell dynamic-cell-tags"
                :title="getMultiValueTags(col, row[col.key]).join('、')"
              >
                <span
                  v-for="tag in getMultiValueTags(col, row[col.key])"
                  :key="tag"
                  class="dynamic-cell-chip dynamic-cell-chip--select"
                >
                  <span :style="choiceOptionTextStyle(col, tag)">{{ tag }}</span>
                </span>
              </span>
              <span v-else-if="col.type === 'number'" class="dynamic-cell dynamic-cell--number">
                {{ normalizedCellText(col, row[col.key]) }}
              </span>
              <span
                v-else-if="col.type === 'date_time' || col.type === 'date_range'"
                class="dynamic-cell dynamic-cell-chip dynamic-cell-chip--date"
              >
                <SvgIcon
                  class="dynamic-cell-chip__date-icon text-icon"
                  :local-icon="col.type === 'date_time' ? 'table-date-time' : 'table-date-range'"
                  aria-hidden="true"
                />
                <span class="dynamic-cell-chip__date-text">
                  {{ normalizedCellText(col, row[col.key]) }}
                </span>
              </span>
              <template v-else-if="col.type === 'attachment'">
                <div class="cube-table-media-cell">
                  <template v-if="normalizeUploadItems(row[col.key]).length">
                    <ElPopconfirm
                      v-if="normalizeUploadItems(row[col.key]).length === 1"
                      width="272"
                      confirm-button-text="是"
                      cancel-button-text="否"
                      :title="attachmentDownloadQuestion(normalizeUploadItems(row[col.key])[0]!)"
                      @confirm="triggerFileDownload(normalizeUploadItems(row[col.key])[0]!)"
                    >
                      <template #reference>
                        <button
                          type="button"
                          class="cube-upload-pill cube-upload-pill--file"
                          @click.stop
                        >
                          <span class="cube-upload-pill__figure">
                            <span
                              class="cube-upload-pill__icon-badge cube-upload-pill__icon-badge--file"
                            >
                              <ElIcon :size="14"><Document /></ElIcon>
                            </span>
                          </span>
                          <span class="cube-upload-pill__meta">
                            <span
                              class="cube-upload-pill__title"
                              :title="cubeUploadPillTitle(col, row[col.key])"
                            >
                              {{ cubeUploadChipLabel(col, row[col.key]) }}
                            </span>
                            <span class="cube-upload-pill__hint">点此确认下载</span>
                          </span>
                        </button>
                      </template>
                    </ElPopconfirm>
                    <ElPopover
                      v-else
                      trigger="click"
                      placement="bottom-start"
                      :width="320"
                      :teleported="true"
                      popper-class="cube-attachment-download-popover"
                    >
                      <template #reference>
                        <button
                          type="button"
                          class="cube-upload-pill cube-upload-pill--file"
                          @click.stop
                        >
                          <span class="cube-upload-pill__figure">
                            <span
                              class="cube-upload-pill__icon-badge cube-upload-pill__icon-badge--file"
                            >
                              <ElIcon :size="14"><Document /></ElIcon>
                            </span>
                          </span>
                          <span class="cube-upload-pill__meta">
                            <span
                              class="cube-upload-pill__title"
                              :title="cubeUploadPillTitle(col, row[col.key])"
                            >
                              {{ cubeUploadChipLabel(col, row[col.key]) }}
                            </span>
                            <span class="cube-upload-pill__hint">选择文件并下载</span>
                          </span>
                        </button>
                      </template>
                      <div class="cube-attachment-download-list">
                        <div
                          v-for="(file, fileIdx) in normalizeUploadItems(row[col.key])"
                          :key="`${fileIdx}-${file.uid}-${file.name}`"
                          class="cube-attachment-download-list__row"
                        >
                          <ElIcon class="cube-attachment-download-list__lead-icon" :size="16">
                            <Document />
                          </ElIcon>
                          <span class="cube-attachment-download-list__name" :title="file.name">
                            {{ file.name }}
                          </span>
                          <ElPopconfirm
                            width="240"
                            confirm-button-text="是"
                            cancel-button-text="否"
                            :title="attachmentDownloadQuestion(file)"
                            @confirm="triggerFileDownload(file)"
                          >
                            <template #reference>
                              <ElButton
                                class="cube-attachment-download-list__btn"
                                link
                                type="primary"
                                size="small"
                                @click.stop
                              >
                                下载
                              </ElButton>
                            </template>
                          </ElPopconfirm>
                        </div>
                      </div>
                    </ElPopover>
                  </template>
                  <span
                    v-else
                    class="cube-upload-pill cube-upload-pill--file cube-upload-pill--static"
                  >
                    <span class="cube-upload-pill__figure">
                      <span class="cube-upload-pill__icon-badge cube-upload-pill__icon-badge--file">
                        <ElIcon :size="14"><Document /></ElIcon>
                      </span>
                    </span>
                    <span class="cube-upload-pill__meta">
                      <span
                        class="cube-upload-pill__title"
                        :title="cubeUploadPillTitle(col, row[col.key])"
                      >
                        {{ cubeUploadChipLabel(col, row[col.key]) }}
                      </span>
                      <span class="cube-upload-pill__hint">仅展示文件名</span>
                    </span>
                  </span>
                </div>
              </template>
              <div v-else-if="col.type === 'image_upload'" class="cube-table-media-cell">
                <button
                  type="button"
                  class="cube-upload-pill cube-upload-pill--image"
                  @click.stop="openImagePreviewInTable(row[col.key])"
                >
                  <span class="cube-upload-pill__figure">
                    <img
                      v-if="firstUploadImageThumbUrl(row[col.key])"
                      class="cube-upload-pill__thumb"
                      :src="firstUploadImageThumbUrl(row[col.key])"
                      alt=""
                    />
                    <span
                      v-else
                      class="cube-upload-pill__icon-badge cube-upload-pill__icon-badge--image"
                    >
                      <ElIcon :size="14"><Picture /></ElIcon>
                    </span>
                  </span>
                  <span class="cube-upload-pill__meta">
                    <span
                      class="cube-upload-pill__title"
                      :title="cubeUploadPillTitle(col, row[col.key])"
                    >
                      {{ cubeUploadChipLabel(col, row[col.key]) }}
                    </span>
                    <span class="cube-upload-pill__hint">点击预览大图</span>
                  </span>
                </button>
              </div>
              <span
                v-else-if="isSelectDataColumn(col)"
                class="dynamic-cell dynamic-cell-chip dynamic-cell-chip--select-data"
              >
                <button
                  class="select-data-cell-button"
                  type="button"
                  @click="(event: MouseEvent) => openSelectDataDetailDialog(row, col, event)"
                >
                  <SvgIcon
                    local-icon="table-select-data"
                    class="select-data-cell-button__icon text-icon"
                  />
                  <span class="select-data-cell-button__text">
                    {{ selectDataCellSummary(row[col.key]) }}
                  </span>
                </button>
              </span>
              <span
                v-else-if="isQueryColumn(col)"
                class="dynamic-cell dynamic-cell-chip dynamic-cell-chip--query"
              >
                <button
                  class="widget-cell-button"
                  type="button"
                  @click="(event: MouseEvent) => openQueryDetailDialog(row, col, event)"
                >
                  <SvgIcon local-icon="table-query" class="widget-cell-button__icon text-icon" />
                  <span class="widget-cell-button__text">{{ queryCellHintText() }}</span>
                </button>
              </span>
              <span
                v-else-if="isTabsColumn(col)"
                class="dynamic-cell dynamic-cell-chip dynamic-cell-chip--tabs"
              >
                <button
                  class="widget-cell-button"
                  type="button"
                  @click="(event: MouseEvent) => openTabsDetailDialog(row, col, event)"
                >
                  <SvgIcon local-icon="table-tabs" class="widget-cell-button__icon text-icon" />
                  <span class="widget-cell-button__text">{{ tabsCellHintText(col) }}</span>
                </button>
              </span>
              <span
                v-else-if="col.type === 'subform'"
                class="dynamic-cell dynamic-cell-chip dynamic-cell-chip--subform"
              >
                <button
                  v-if="getSubformRowCount(row[col.key])"
                  class="subform-cell-button"
                  type="button"
                  @click="(event: MouseEvent) => openSubformDetailDialog(row, col, event)"
                >
                  {{ getSubformBadgeText(row[col.key]) }}
                </button>
                <span v-else class="subform-cell-empty">暂无明细</span>
              </span>
              <span
                v-else-if="col.type === 'rich_text'"
                class="dynamic-cell dynamic-cell-chip dynamic-cell-chip--subform"
              >
                <button
                  v-if="String(row[col.key] ?? '').trim()"
                  class="subform-cell-button"
                  type="button"
                  @click="(event: MouseEvent) => openRichTextDialog(row, col, event)"
                >
                  查看内容
                </button>
                <span v-else class="subform-cell-empty">暂无内容</span>
              </span>
              <span v-else class="dynamic-cell dynamic-cell--text-truncate">
                {{ normalizedCellText(col, row[col.key]) }}
              </span>
            </template>
          </ElTableColumn>

          <template v-if="isFlowFormColumn">
            <ElTableColumn
              label="流程状态"
              :width="APPROVAL_COLUMN_WIDTHS_PX.status"
              align="center"
              header-align="center"
            >
              <template #default="{ row }">
                <ApprovalStatusBadge
                  v-if="approvalCellsOf(row).status"
                  :status="approvalCellsOf(row).status"
                />
                <span v-else class="dynamic-cell dynamic-cell--empty">--</span>
              </template>
            </ElTableColumn>
            <ElTableColumn
              label="当前节点"
              :width="APPROVAL_COLUMN_WIDTHS_PX.node"
              align="center"
              header-align="center"
              show-overflow-tooltip
            >
              <template #default="{ row }">
                <span
                  v-if="approvalCellsOf(row).nodeName"
                  class="dynamic-cell dynamic-cell--text-truncate"
                >
                  {{ approvalCellsOf(row).nodeName }}
                </span>
                <span v-else class="dynamic-cell dynamic-cell--empty">--</span>
              </template>
            </ElTableColumn>
            <ElTableColumn
              label="当前审批人"
              :width="APPROVAL_COLUMN_WIDTHS_PX.assignees"
              align="center"
              header-align="center"
              show-overflow-tooltip
            >
              <template #default="{ row }">
                <span
                  v-if="approvalCellsOf(row).assigneeNames"
                  class="dynamic-cell dynamic-cell--text-truncate"
                >
                  {{ approvalCellsOf(row).assigneeNames }}
                </span>
                <span v-else class="dynamic-cell dynamic-cell--empty">--</span>
              </template>
            </ElTableColumn>
          </template>

          <ElTableColumn label="操作" width="200" align="center" fixed="right">
            <template #default="{ row }">
              <div class="dynamic-table-actions">
                <ElButton
                  v-if="canReadByPublish"
                  class="runtime-icon-btn runtime-icon-btn--view"
                  :icon="View"
                  aria-label="查看"
                  @click="openViewRowFormDialog(row)"
                />
                <ElButton
                  v-if="canEditRow(row)"
                  class="runtime-icon-btn runtime-icon-btn--edit"
                  :icon="Edit"
                  aria-label="编辑"
                  @click="openEditRowDialog(row)"
                />
                <ElButton
                  v-if="canDeleteRow(row)"
                  class="runtime-icon-btn runtime-icon-btn--delete"
                  :icon="Delete"
                  aria-label="删除"
                  @click="deleteRow(row)"
                />
              </div>
            </template>
          </ElTableColumn>
        </ElTable>
      </div>
    </div>

    <section class="list-pager" aria-label="分页">
      <span class="list-pager__total">共 {{ dynamicTableTotal }} 条</span>
      <ElPagination
        v-model:current-page="tablePage"
        v-model:page-size="tablePageSize"
        :total="dynamicTableTotal"
        :page-sizes="[10, 15, 20, 50]"
        layout="sizes, prev, pager, next, jumper"
        background
        class="list-pager__control"
      />
    </section>

    <StandardDialog
      v-model="richTextDialogVisible"
      v-bind="listPanelDialogBind"
      :title="richTextDialogTitle"
      width="860px"
      class="list-panel-dialog"
    >
      <div class="list-panel-dialog__content rich-text-detail-body">
        <RichTextEditor
          v-if="richTextDialogVisible"
          :model-value="richTextDialogContent"
          readonly
          :show-toolbar="false"
        />
      </div>
    </StandardDialog>

    <StandardDialog
      v-model="subformDetailDialogVisible"
      v-bind="listPanelDialogBind"
      :title="subformDetailDialogTitle"
      width="1100px"
      class="list-panel-dialog subform-detail-dialog"
    >
      <div
        v-loading="subformDetailLoading"
        class="list-panel-dialog__content subform-detail-body"
        :class="{ 'is-loading': subformDetailLoading }"
      >
        <template v-if="!subformDetailLoading || subformDetailRows.length">
          <div v-if="subformDetailRows.length" class="subform-detail-scroll">
            <table class="detail-subform-table subform-detail-table">
              <thead>
                <tr>
                  <th v-for="subCol in subformDetailColumns" :key="subCol.key">
                    {{ subCol.label }}
                  </th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="(subRow, subIndex) in subformDetailRows" :key="subIndex">
                  <td v-for="subCol in subformDetailColumns" :key="subCol.key">
                    <span
                      v-if="isEmptyCell(subCol, subRow[subCol.key])"
                      class="dynamic-cell dynamic-cell--empty"
                    >
                      --
                    </span>
                    <span
                      v-else-if="subCol.type === 'radio' || subCol.type === 'select'"
                      class="dynamic-cell dynamic-cell-chip dynamic-cell-chip--select"
                    >
                      <span
                        :style="
                          choiceOptionTextStyle(
                            subCol,
                            normalizedCellText(subCol, subRow[subCol.key]),
                          )
                        "
                      >
                        {{ normalizedCellText(subCol, subRow[subCol.key]) }}
                      </span>
                    </span>
                    <span
                      v-else-if="subCol.type === 'checkbox' || subCol.type === 'multi_select'"
                      class="dynamic-cell dynamic-cell-tags"
                    >
                      <span
                        v-for="tag in getMultiValueTags(subCol, subRow[subCol.key])"
                        :key="tag"
                        class="dynamic-cell-chip dynamic-cell-chip--select"
                      >
                        <span :style="choiceOptionTextStyle(subCol, tag)">{{ tag }}</span>
                      </span>
                    </span>
                    <span v-else class="dynamic-cell dynamic-cell--text-truncate">
                      {{ normalizedCellText(subCol, subRow[subCol.key]) }}
                    </span>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
          <ElEmpty v-else description="暂无明细" class="subform-detail-empty" />
          <div v-if="subformDetailShowPagination" class="subform-detail-pager">
            <ElPagination
              :current-page="subformDetailPage"
              :page-size="subformDetailPageSize"
              :page-sizes="SUBFORM_DETAIL_PAGE_SIZES"
              :total="subformDetailTotal"
              :disabled="subformDetailLoading"
              layout="total, sizes, prev, pager, next"
              background
              @current-change="onSubformDetailPageChange"
              @size-change="onSubformDetailPageSizeChange"
            />
          </div>
        </template>
      </div>
    </StandardDialog>

    <StandardDialog
      v-model="selectDataDetailDialogVisible"
      v-bind="listPanelDialogBind"
      :title="selectDataDetailDialogTitle"
      width="960px"
      class="list-panel-dialog select-data-detail-dialog"
    >
      <div
        v-loading="selectDataDetailLoading"
        class="list-panel-dialog__content select-data-detail-body"
        :class="{ 'is-loading': selectDataDetailLoading }"
      >
        <template v-if="!selectDataDetailLoading">
          <SelectDataFieldView
            v-if="hasSelectDataDisplaySelection(selectDataDetailValue)"
            :model-value="selectDataDetailValue"
            variant="dialog-panel"
            display-only
            empty-text="--"
            :special-settings="selectDataDetailSpecialSettings"
          />
          <ElEmpty v-else description="暂无选择数据" class="select-data-detail-empty" />
        </template>
      </div>
    </StandardDialog>

    <StandardDialog
      v-model="queryDetailDialogVisible"
      v-bind="listPanelDialogBind"
      :title="queryDetailDialogTitle"
      width="880px"
      class="list-panel-dialog query-detail-dialog"
    >
      <div
        v-loading="queryDetailLoading"
        class="list-panel-dialog__content query-detail-body"
        :class="{ 'is-loading': queryDetailLoading }"
      >
        <QueryFieldView
          v-if="queryDetailDialogVisible"
          v-show="!queryDetailLoading"
          :key="queryDetailContentKey"
          mode="runtime"
          variant="dialog-panel"
          empty-text="--"
          :special-settings="queryDetailSpecialSettings"
          :form-model="queryDetailFormModel"
          :dialog-fields="runtimeDialogFieldsForQuery"
          :current-system-id="currentSystemId"
          :current-column-id="currentColumnId"
          @load-complete="onQueryDetailLoadComplete"
        />
      </div>
    </StandardDialog>

    <StandardDialog
      v-model="tabsDetailDialogVisible"
      v-bind="listPanelDialogBind"
      :title="tabsDetailDialogTitle"
      width="960px"
      class="list-panel-dialog tabs-detail-dialog"
    >
      <div
        v-loading="tabsDetailLoading"
        class="list-panel-dialog__content tabs-detail-body"
        :class="{ 'is-loading': tabsDetailLoading }"
      >
        <template v-if="!tabsDetailLoading">
          <div v-if="tabsPreviewSchema" class="tabs-detail-body-inner">
            <FormRuntime
              v-model="tabsPreviewModel"
              :schema="tabsPreviewSchema"
              mode="view"
              :scope="listPreviewRuntimeScope"
            />
          </div>
          <ElEmpty v-else description="暂无标签页内容" class="tabs-detail-empty" />
        </template>
      </div>
    </StandardDialog>

    <StandardDialog
      v-model="imagePreviewVisible"
      v-bind="listPanelDialogBind"
      title="图片预览"
      width="680px"
      class="list-panel-dialog image-preview-dialog"
    >
      <div
        v-loading="imagePreviewLoading"
        class="list-panel-dialog__content cube-image-preview-body"
        :class="{ 'is-loading': imagePreviewLoading }"
      >
        <template v-if="!imagePreviewLoading">
          <div v-if="imagePreviewItems.length" class="cube-image-preview-grid">
            <div
              v-for="(img, idx) in imagePreviewItems"
              :key="`${img.url}-${idx}`"
              class="cube-image-preview-cell"
            >
              <ElImage
                class="cube-image-preview-img"
                :src="img.url"
                :preview-src-list="imagePreviewSrcList"
                :initial-index="idx"
                fit="contain"
                preview-teleported
              />
              <div class="cube-image-preview-caption">{{ img.name }}</div>
            </div>
          </div>
          <ElEmpty v-else description="暂无图片" />
        </template>
      </div>
    </StandardDialog>

    <StandardDialog
      v-model="detailDialogVisible"
      v-model:fullscreen="detailDialogMaximized"
      v-bind="listPanelDialogBind"
      :title="`数据详情 · ${rightTitle}`"
      width="960px"
      class="list-panel-dialog runtime-detail-dialog"
    >
      <template #header-extra>
        <span class="runtime-status-chip" :class="rowStatusClass(detailRow)">
          {{ rowStatusLabel(detailRow) }}
        </span>
      </template>

      <div class="runtime-detail-body" :class="{ 'is-maximized': detailDialogMaximized }">
        <div class="detail-grid">
          <div
            v-for="col in detailColumns"
            :key="col.key"
            class="detail-item"
            :class="{ 'detail-item--wide': col.type === 'subform' || col.type === 'rich_text' }"
          >
            <div class="detail-label">{{ col.label }}</div>
            <div class="detail-value">
              <span
                v-if="isEmptyCell(col, detailRow?.[col.key])"
                class="dynamic-cell dynamic-cell--empty"
              >
                --
              </span>
              <span
                v-else-if="col.type === 'radio' || col.type === 'select'"
                class="dynamic-cell dynamic-cell-chip dynamic-cell-chip--select"
              >
                <span
                  :style="choiceOptionTextStyle(col, normalizedCellText(col, detailRow?.[col.key]))"
                >
                  {{ normalizedCellText(col, detailRow?.[col.key]) }}
                </span>
              </span>
              <span
                v-else-if="col.type === 'checkbox' || col.type === 'multi_select'"
                class="dynamic-cell dynamic-cell-tags"
              >
                <span
                  v-for="tag in getMultiValueTags(col, detailRow?.[col.key])"
                  :key="tag"
                  class="dynamic-cell-chip dynamic-cell-chip--select"
                >
                  <span :style="choiceOptionTextStyle(col, tag)">{{ tag }}</span>
                </span>
              </span>
              <span v-else-if="col.type === 'number'" class="dynamic-cell dynamic-cell--number">
                {{ normalizedCellText(col, detailRow?.[col.key]) }}
              </span>
              <span
                v-else-if="col.type === 'date_time' || col.type === 'date_range'"
                class="dynamic-cell dynamic-cell-chip dynamic-cell-chip--date"
              >
                <SvgIcon
                  class="dynamic-cell-chip__date-icon text-icon"
                  :local-icon="col.type === 'date_time' ? 'table-date-time' : 'table-date-range'"
                  aria-hidden="true"
                />
                <span class="dynamic-cell-chip__date-text">
                  {{ normalizedCellText(col, detailRow?.[col.key]) }}
                </span>
              </span>
              <div v-else-if="col.type === 'attachment'" class="detail-file-list">
                <div
                  v-for="file in getArrayItems(detailRow?.[col.key])"
                  :key="String(file.uid || file.name)"
                  class="detail-file-item"
                >
                  <span class="detail-file-item__icon">F</span>
                  <span class="detail-file-item__name">{{ file.name || '附件' }}</span>
                </div>
                <span
                  v-if="!getArrayItems(detailRow?.[col.key]).length"
                  class="dynamic-cell dynamic-cell-chip dynamic-cell-chip--file"
                >
                  {{ getUploadChipText(col, detailRow?.[col.key]) || '--' }}
                </span>
              </div>
              <div v-else-if="col.type === 'image_upload'" class="detail-image-list">
                <div
                  v-for="image in getArrayItems(detailRow?.[col.key])"
                  :key="String(image.uid || image.name)"
                  class="detail-image-item"
                >
                  <div class="detail-image-item__thumb">IMG</div>
                  <div class="detail-image-item__name">{{ image.name || '图片' }}</div>
                </div>
                <span
                  v-if="!getArrayItems(detailRow?.[col.key]).length"
                  class="dynamic-cell dynamic-cell-chip dynamic-cell-chip--image"
                >
                  {{ getUploadChipText(col, detailRow?.[col.key]) || '--' }}
                </span>
              </div>
              <span
                v-else-if="isSelectDataColumn(col)"
                class="dynamic-cell dynamic-cell-chip dynamic-cell-chip--select-data"
              >
                <button
                  class="select-data-cell-button"
                  type="button"
                  @click="
                    (event: MouseEvent) =>
                      detailRow && openSelectDataDetailDialog(detailRow, col, event)
                  "
                >
                  <SvgIcon
                    local-icon="table-select-data"
                    class="select-data-cell-button__icon text-icon"
                  />
                  <span class="select-data-cell-button__text">
                    {{ selectDataCellSummary(detailRow?.[col.key]) }}
                  </span>
                </button>
              </span>
              <span
                v-else-if="isQueryColumn(col)"
                class="dynamic-cell dynamic-cell-chip dynamic-cell-chip--query"
              >
                <button
                  class="widget-cell-button"
                  type="button"
                  @click="
                    (event: MouseEvent) => detailRow && openQueryDetailDialog(detailRow, col, event)
                  "
                >
                  <SvgIcon local-icon="table-query" class="widget-cell-button__icon text-icon" />
                  <span class="widget-cell-button__text">{{ queryCellHintText() }}</span>
                </button>
              </span>
              <span
                v-else-if="isTabsColumn(col)"
                class="dynamic-cell dynamic-cell-chip dynamic-cell-chip--tabs"
              >
                <button
                  class="widget-cell-button"
                  type="button"
                  @click="
                    (event: MouseEvent) => detailRow && openTabsDetailDialog(detailRow, col, event)
                  "
                >
                  <SvgIcon local-icon="table-tabs" class="widget-cell-button__icon text-icon" />
                  <span class="widget-cell-button__text">{{ tabsCellHintText(col) }}</span>
                </button>
              </span>
              <div v-else-if="col.type === 'subform'" class="detail-subform">
                <div class="detail-subform__summary">
                  {{ getSubformBadgeText(detailRow?.[col.key]) }}
                </div>
                <div class="detail-subform__scroll">
                  <table class="detail-subform-table">
                    <thead>
                      <tr>
                        <th>序号</th>
                        <th v-for="subCol in getSubformColumns(col)" :key="subCol.key">
                          {{ subCol.label }}
                        </th>
                      </tr>
                    </thead>
                    <tbody>
                      <tr
                        v-for="(subRow, subIndex) in getArrayItems(detailRow?.[col.key])"
                        :key="subIndex"
                      >
                        <td>{{ subIndex + 1 }}</td>
                        <td v-for="subCol in getSubformColumns(col)" :key="subCol.key">
                          <span
                            v-if="isEmptyCell(subCol, subRow[subCol.key])"
                            class="dynamic-cell dynamic-cell--empty"
                          >
                            --
                          </span>
                          <span
                            v-else-if="subCol.type === 'radio' || subCol.type === 'select'"
                            class="dynamic-cell dynamic-cell-chip dynamic-cell-chip--select"
                          >
                            <span
                              :style="
                                choiceOptionTextStyle(
                                  subCol,
                                  normalizedCellText(subCol, subRow[subCol.key]),
                                )
                              "
                            >
                              {{ normalizedCellText(subCol, subRow[subCol.key]) }}
                            </span>
                          </span>
                          <span
                            v-else-if="subCol.type === 'checkbox' || subCol.type === 'multi_select'"
                            class="dynamic-cell dynamic-cell-tags"
                          >
                            <span
                              v-for="tag in getMultiValueTags(subCol, subRow[subCol.key])"
                              :key="tag"
                              class="dynamic-cell-chip dynamic-cell-chip--select"
                            >
                              <span :style="choiceOptionTextStyle(subCol, tag)">{{ tag }}</span>
                            </span>
                          </span>
                          <span v-else class="dynamic-cell dynamic-cell--text-truncate">
                            {{ normalizedCellText(subCol, subRow[subCol.key]) }}
                          </span>
                        </td>
                      </tr>
                      <tr v-if="!getArrayItems(detailRow?.[col.key]).length">
                        <td :colspan="Math.max(1, getSubformColumns(col).length + 1)">
                          <span class="dynamic-cell dynamic-cell--empty">--</span>
                        </td>
                      </tr>
                    </tbody>
                  </table>
                </div>
              </div>
              <span v-else class="dynamic-cell dynamic-cell--text-truncate">
                {{ normalizedCellText(col, detailRow?.[col.key]) }}
              </span>
            </div>
          </div>
        </div>
      </div>

      <template #footer>
        <div class="runtime-detail-footer">
          <ElButton @click="closeDetailDialog">关闭</ElButton>
          <ElButton v-if="canEditRow(detailRow)" type="primary" @click="editFromDetail">
            编辑
          </ElButton>
        </div>
      </template>
    </StandardDialog>

    <div v-if="draftDrawerVisible" class="draft-drawer-mask" @click="closeDraftDrawer"></div>
    <aside v-if="draftDrawerVisible" class="draft-drawer">
      <header class="draft-drawer__header">
        <div>
          <div class="draft-drawer__title">草稿箱</div>
          <div class="draft-drawer__desc">草稿数据保留90天，过期将被自动删除。</div>
        </div>
        <ElButton
          class="runtime-dialog-icon-btn"
          :icon="Close"
          aria-label="关闭草稿箱"
          @click="closeDraftDrawer"
        />
      </header>

      <main class="draft-drawer__body">
        <div v-if="draftRows.length" class="draft-card-list">
          <article
            v-for="draft in draftRows"
            :key="draft.id"
            class="draft-card"
            @click="editDraftRow(draft)"
          >
            <div class="draft-card__header">
              <div class="draft-card__title">{{ getDraftRowTitle(draft) }}</div>
              <ElButton
                v-if="canDeleteRow(draft)"
                class="draft-card__delete"
                text
                type="danger"
                @click="(event: MouseEvent) => removeDraftRow(draft, event)"
              >
                删除
              </ElButton>
            </div>
            <div class="draft-card__summary">
              <div
                v-for="item in getDraftRowSummary(draft)"
                :key="item.label"
                class="draft-card__summary-row"
              >
                <span class="draft-card__summary-label">{{ item.label }}：</span>
                <span class="draft-card__summary-value">{{ item.value }}</span>
              </div>
              <div v-if="!getDraftRowSummary(draft).length" class="draft-card__empty">
                暂无字段摘要
              </div>
            </div>
            <div class="draft-card__time">{{ getDraftSavedTime(draft) }}</div>
          </article>
        </div>
        <ElEmpty v-else description="暂无草稿数据" class="draft-drawer__empty" />
      </main>
    </aside>

    <AiToolBatchRunDialog
      v-model:visible="aiBatchVisible"
      :rows="aiBatchRows"
      :fields="aiBatchFields"
      :form-name="rightTitle"
      :system-key="currentSystemId ? String(currentSystemId) : undefined"
      :column-key="currentColumnId ? String(currentColumnId) : undefined"
      :get-mongo-id="(row) => getRowMongoId(row as DynamicTableRow)"
      :load-detail="aiBatchLoadDetail"
      :patch-row="aiBatchPatchRow"
      @done="refreshRows"
    />
    <DocgenGenerateDialog
      v-model:visible="docgenVisible"
      :rules="docgenRules"
      :record-ids="docgenRecordIds"
      @done="refreshRows"
    />
    <FormPrintBatchPrintDialog
      v-model="batchPrintVisible"
      :system-id="currentSystemId"
      :column-id="currentColumnId"
      :selected-row-ids="selectedRowIds"
      :form-name="rightTitle"
    />
  </div>
</template>

<style scoped lang="scss">
.dynamic-table-actions {
  display: inline-flex;
  align-items: center;
  gap: 2px 6px;
}

.advanced-search-panel {
  display: flex;
  max-width: 100%;
  flex-direction: column;
  gap: 12px;
  overflow: visible;
}

.advanced-search-panel__title {
  padding-bottom: 8px;
  border-bottom: 1px solid #edf2f8;
  color: #1f2a44;
  font-size: 14px;
  font-weight: 650;
}

.advanced-search-panel__empty {
  padding: 12px 4px;
  color: #8a9bb5;
  font-size: 13px;
}

.advanced-search-panel__actions {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding-top: 10px;
  border-top: 1px solid #edf2f8;
}

.advanced-search-panel__actions-right {
  display: inline-flex;
  align-items: center;
  gap: 10px;
}

:deep(.advanced-search-select-popper) {
  z-index: 3008;
}

:deep(.advanced-search-select-popper .el-select-dropdown) {
  min-width: 100%;
}

:deep(.advanced-search-popover) {
  z-index: 3006;
}

.dynamic-table-list-card {
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: 0;
  min-height: 100%;
  height: 100%;
  padding: 16px 20px 12px;
  border: none;
  border-radius: 0;
  background: #fff;
  box-shadow: none;
  overflow: hidden;

  --runtime-accent: var(--el-color-primary);
  --runtime-accent-hover: var(--el-color-primary-dark-2);
  --runtime-accent-soft: var(--el-color-primary-light-9);
  --runtime-accent-muted: var(--el-color-primary-light-5);
}

.dynamic-table-viewbar {
  display: flex;
  flex-shrink: 0;
  align-items: flex-end;
  justify-content: space-between;
  gap: 16px;
  padding: 0 0 12px;
  border-bottom: 1px solid #f0f0f0;
}

.dynamic-table-title-block {
  flex: 1;
  min-width: 0;
}

.dynamic-table-title {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: var(--el-text-color-primary);
  font-size: 18px;
  font-weight: 600;
  line-height: 1.35;
}

.dynamic-table-subtitle {
  margin-top: 4px;
  color: #8a9bb5;
  font-size: 12px;
}

.dynamic-table-view-tabs {
  display: flex;
  flex-shrink: 0;
  max-width: 100%;
  align-items: center;
  gap: 4px;
  min-width: 0;
  overflow-x: auto;
}

.dynamic-table-view-tab {
  position: relative;
  height: 32px;
  padding: 0 10px;
  border: 0;
  border-radius: 0;
  background: transparent;
  color: var(--el-text-color-regular);
  font-size: 14px;
  white-space: nowrap;
  cursor: pointer;
  transition: color 0.15s ease;
}

.dynamic-table-view-tab:hover {
  background: transparent;
  color: var(--el-color-primary);
}

.dynamic-table-view-tab.is-active {
  color: var(--el-color-primary);
  font-weight: 600;
}

.dynamic-table-view-tab.is-active::after {
  position: absolute;
  right: 10px;
  bottom: 0;
  left: 10px;
  height: 2px;
  border-radius: 0;
  background: var(--el-color-primary);
  content: '';
}

.dynamic-table-view-tab__badge {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 18px;
  height: 18px;
  margin-left: 4px;
  padding: 0 6px;
  border-radius: var(--cube-ui-radius-sm);
  background: #f0f0f0;
  color: #909399;
  font-size: 12px;
  font-weight: 400;
  line-height: 18px;
}

.dynamic-table-view-tab.is-active .dynamic-table-view-tab__badge {
  background: var(--el-color-primary-light-9);
  color: var(--el-color-primary);
}

/* 一行放不下就换行，不能互相盖住：左边的按钮和「批量 AI」逐个往下排，搜索那组整组跟在后面、靠右 */
.dynamic-table-toolbar {
  display: flex;
  flex-shrink: 0;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px 10px;
  padding: 12px 0;
  border-top: 0;
  background: transparent;
  min-width: 0;
}

.dynamic-table-toolbar__left {
  display: contents;

  :deep(.el-button + .el-button) {
    margin-left: 0;
  }
}

.dynamic-table-toolbar__right {
  display: flex;
  flex: 0 1 auto;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  min-width: 0;
  margin-left: auto;
  justify-content: flex-end;
}

/* 窄屏收起不常用的按钮；「自动化」那个按钮在它自己的组件里 */
.dynamic-table-toolbar__group {
  display: contents;
}

.dynamic-table-toolbar .dynamic-table-toolbar__more {
  display: none;
}

@media (max-width: 900px) {
  .dynamic-table-toolbar .dynamic-table-toolbar__more {
    display: inline-flex;
  }

  .dynamic-table-toolbar:not(.is-more-open) :deep(.dynamic-table-toolbar__extra) {
    display: none;
  }
}

.dynamic-table-toolbar__search {
  flex: 0 1 200px;
  width: 200px;
  min-width: 140px;
  max-width: 220px;
}

.dynamic-table-toolbar :deep(.dynamic-table-toolbar__search.dynamic-table-search),
.dynamic-table-toolbar :deep(.dynamic-table-search.dynamic-table-toolbar__search) {
  box-sizing: border-box;
  width: 100% !important;
  min-width: 0 !important;
  max-width: 220px;
}

.dynamic-table-toolbar__actions {
  display: flex;
  flex-shrink: 1;
  flex-wrap: wrap;
  align-items: center;
  justify-content: flex-end;
  min-width: 0;
  gap: 8px;
}

.runtime-btn {
  height: 32px;
  padding: 0 15px;
  border: 1px solid var(--el-border-color);
  border-radius: var(--cube-ui-radius-sm);
  background: #fff;
  color: var(--el-text-color-regular);
  font-size: 14px;
  font-weight: 400;
  box-shadow: none;
}

.runtime-btn:hover,
.runtime-btn:focus {
  border-color: var(--el-color-primary-light-5);
  background: var(--el-color-primary-light-9);
  color: var(--el-color-primary);
  box-shadow: none;
}

.runtime-btn--primary {
  border-color: var(--el-color-primary);
  background: var(--el-color-primary);
  color: #fff;
}

.runtime-btn--primary:hover,
.runtime-btn--primary:focus {
  border-color: var(--el-color-primary-light-3);
  background: var(--el-color-primary-light-3);
  color: #fff;
}

.runtime-btn--danger {
  border-color: var(--el-color-danger-light-5);
  color: var(--el-color-danger);
}

.runtime-btn--danger:hover,
.runtime-btn--danger:focus {
  border-color: var(--el-color-danger-light-3);
  background: var(--el-color-danger-light-9);
  color: var(--el-color-danger);
}

.runtime-btn--ghost {
  background: #fff;
}

.runtime-btn--active {
  border-color: var(--el-color-primary-light-5);
  background: var(--el-color-primary-light-9);
  color: var(--el-color-primary);
}

.runtime-btn__badge {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 18px;
  height: 18px;
  margin-left: 4px;
  padding: 0 5px;
  border-radius: var(--cube-ui-radius-sm);
  background: var(--el-color-primary-light-9);
  color: var(--el-color-primary);
  font-size: 12px;
  line-height: 18px;
}

.runtime-icon-btn {
  width: 32px;
  height: 32px;
  padding: 0;
  border: 1px solid var(--el-border-color);
  border-radius: var(--cube-ui-radius-sm);
  background: #fff;
  color: var(--el-text-color-regular);
  box-shadow: none;
}

.runtime-icon-btn:hover,
.runtime-icon-btn:focus {
  border-color: var(--el-color-primary-light-5);
  background: var(--el-color-primary-light-9);
  color: var(--el-color-primary);
  box-shadow: none;
}

.runtime-icon-btn--toolbar {
  width: 32px;
  height: 32px;
}

.runtime-icon-btn--delete:hover,
.runtime-icon-btn--delete:focus {
  border-color: var(--el-color-danger-light-5);
  background: var(--el-color-danger-light-9);
  color: var(--el-color-danger);
}

.runtime-icon-btn--view:hover,
.runtime-icon-btn--view:focus {
  border-color: var(--el-color-primary-light-5);
  background: var(--el-color-primary-light-9);
  color: var(--el-color-primary);
}

.dynamic-table-actions .runtime-icon-btn {
  width: 28px;
  height: 28px;
  border: none;
  background: transparent;
  color: var(--el-color-primary);
}

.dynamic-table-actions .runtime-icon-btn:hover,
.dynamic-table-actions .runtime-icon-btn:focus {
  border: none;
  background: transparent;
  color: var(--el-color-primary-light-3);
  box-shadow: none;
}

.dynamic-table-actions .runtime-icon-btn--delete {
  color: var(--el-color-danger);
}

.dynamic-table-actions .runtime-icon-btn--delete:hover,
.dynamic-table-actions .runtime-icon-btn--delete:focus {
  color: var(--el-color-danger-light-3);
}

.dynamic-table-area {
  display: flex;
  flex: 1 1 auto;
  flex-direction: column;
  width: 100%;
  min-height: 0;
}

/* 动态列较少：内层 table 拉满，配合 min-width 列与 fit 消除右侧空白 */
.list-table.list-table--few-cols :deep(.el-table__body),
.list-table.list-table--few-cols :deep(.el-table__header) {
  width: 100% !important;
}

.list-table :deep(td.dynamic-table__index-cell .cell),
.list-table :deep(.el-table__fixed-body-wrapper td.dynamic-table__index-cell .cell) {
  color: #98a2b3;
  font-variant-numeric: tabular-nums;
}

.list-table :deep(.el-table__body-wrapper td.el-table__cell .cell) {
  box-sizing: border-box;
  min-width: 0;
  max-width: 100%;
  overflow: hidden;
  contain: paint;
}

/* 图片 / 附件列略增上下留白，避免卡片贴边 */
.list-table :deep(.el-table__body-wrapper td.el-table__cell:has(.cube-table-media-cell)) {
  padding-top: 8px;
  padding-bottom: 8px;
  vertical-align: middle;
}

.list-table :deep(.el-table__body-wrapper td.el-table__cell:has(.cube-table-media-cell) .cell) {
  max-width: 100%;
  overflow: hidden;
  contain: paint;
}

.dynamic-cell {
  display: inline-flex;
  max-width: 100%;
  min-width: 0;
  align-items: center;
  color: #344054;
  font-size: 13px;
  line-height: 1.45;
  vertical-align: middle;
}

/**
 * 单行文本等默认列：双行截断 + 词内换行，在列宽被表格压缩时仍尽量多展示；
 * 避免仅用 nowrap+ellipsis 在窄列（~150px）下信息量过少。
 */
.dynamic-cell.dynamic-cell--text-truncate {
  display: -webkit-box;
  width: 100%;
  max-width: 100%;
  min-width: 0;
  max-height: calc(1.45em * 2 + 2px);
  padding: 0 2px;
  overflow: hidden;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
  line-clamp: 2;
  white-space: normal;
  word-break: break-word;
  overflow-wrap: anywhere;
  text-align: center;
  box-sizing: border-box;
}

.dynamic-cell--empty {
  color: #909399;
  font-weight: 400;
}

.dynamic-cell--number {
  display: block;
  width: 100%;
  max-width: 100%;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  text-align: center;
  color: #25364f;
  font-family:
    ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, 'Liberation Mono', 'Courier New',
    monospace;
  font-variant-numeric: tabular-nums;
}

.dynamic-cell-tags {
  display: inline-flex;
  max-width: 100%;
  flex-wrap: wrap;
  gap: 4px;
}

/* 列表多选标签最多显示两排；详情弹窗继续展示全部选项。 */
.list-table .dynamic-cell-tags {
  display: -webkit-box;
  width: 100%;
  max-height: 52px;
  overflow: hidden;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
  line-clamp: 2;
  line-height: 26px;
  white-space: normal;
  overflow-wrap: anywhere;
  text-align: center;
}

.list-table .dynamic-cell-tags > .dynamic-cell-chip {
  display: inline-block;
  margin: 0 2px;
  overflow: hidden;
  text-overflow: ellipsis;
  vertical-align: middle;
  box-sizing: border-box;
}

.dynamic-cell-chip {
  display: inline-flex;
  max-width: 100%;
  height: 22px;
  align-items: center;
  padding: 0 8px;
  border: 1px solid #e4ebf3;
  border-radius: var(--cube-ui-radius-sm);
  background: #fafafa;
  color: #606266;
  font-size: 12px;
  line-height: 20px;
  white-space: nowrap;
}

.dynamic-cell-chip--select,
.dynamic-cell-chip--date,
.dynamic-cell-chip--select-data,
.dynamic-cell-chip--query,
.dynamic-cell-chip--file,
.dynamic-cell-chip--image,
.dynamic-cell-chip--subform,
.dynamic-cell-chip--tabs {
  border-color: #e4ebf3;
  background: #fafafa;
  color: #606266;
}

.dynamic-cell-chip--date {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  max-width: 100%;
}

.dynamic-cell-chip__date-icon {
  flex-shrink: 0;
  width: 14px;
  height: 14px;
  color: #98a2b3;
}

.select-data-cell-button {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  max-width: 100%;
  margin: 0;
  padding: 0;
  border: none;
  background: transparent;
  color: inherit;
  cursor: pointer;
  font: inherit;
}

.select-data-cell-button__icon {
  flex-shrink: 0;
  width: 14px;
  height: 14px;
  color: #98a2b3;
}

.select-data-cell-button__text {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.select-data-cell-button:hover .select-data-cell-button__icon,
.select-data-cell-button:hover .select-data-cell-button__text {
  color: var(--el-color-primary, #5f6fff);
}

.widget-cell-button {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  max-width: 100%;
  margin: 0;
  padding: 0;
  border: none;
  background: transparent;
  color: inherit;
  cursor: pointer;
  font: inherit;
}

.widget-cell-button__icon {
  flex-shrink: 0;
  width: 14px;
  height: 14px;
  color: #98a2b3;
}

.widget-cell-button__text {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.widget-cell-button:hover .widget-cell-button__icon,
.widget-cell-button:hover .widget-cell-button__text {
  color: var(--el-color-primary, #5f6fff);
}

.dynamic-cell-chip__date-text {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

/* 表格内图片 / 附件：卡片式可点区域 */
.cube-table-media-cell {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 100%;
  max-width: 100%;
  min-width: 0;
  padding: 1px 0;
  overflow: hidden;
}

.cube-upload-pill {
  display: flex;
  align-items: center;
  box-sizing: border-box;
  width: 100%;
  max-width: 100%;
  min-width: 0;
  gap: 8px;
  margin: 0;
  padding: 5px 10px 5px 6px;
  border-width: 1px;
  border-style: solid;
  border-radius: var(--cube-ui-radius-sm);
  cursor: pointer;
  appearance: none;
  text-align: left;
  font-family: inherit;
  transition:
    transform 0.16s ease,
    box-shadow 0.2s ease,
    border-color 0.2s ease,
    background 0.2s ease;
  box-shadow:
    0 1px 2px rgb(15 23 42 / 5%),
    0 0 0 1px rgb(255 255 255 / 60%) inset;

  &:focus-visible {
    outline: 2px solid rgb(95 111 255 / 45%);
    outline-offset: 2px;
  }

  &:hover:not(.cube-upload-pill--static) {
    transform: translateY(-1px);
    box-shadow:
      0 6px 20px rgb(59 93 231 / 9%),
      0 0 0 1px rgb(255 255 255 / 70%) inset;
  }
}

.cube-upload-pill--file {
  border-color: rgb(100 116 139 / 14%);
  background: linear-gradient(165deg, #fff 0%, #f9fafb 48%, #f4f7fb 100%);
  color: #334155;
}

.cube-upload-pill--file:hover:not(.cube-upload-pill--static) {
  border-color: rgb(71 85 105 / 22%);
  background: linear-gradient(165deg, #fff 0%, #f5f9ff 40%, #eef4fc 100%);
}

.cube-upload-pill--image {
  border-color: rgb(129 146 229 / 22%);
  background: linear-gradient(165deg, #fff 0%, #fafcff 45%, #f5f8ff 100%);
  color: #334155;
}

.cube-upload-pill--image:hover:not(.cube-upload-pill--static) {
  border-color: rgb(99 114 239 / 30%);
  background: linear-gradient(165deg, #fff 0%, #f4f8ff 35%, #edf1ff 100%);
}

.cube-upload-pill--static {
  pointer-events: none;
  opacity: 0.85;
  transform: none;
  cursor: default;
  box-shadow: none;

  &:hover {
    transform: none;
    box-shadow: none;
  }
}

.cube-upload-pill__figure {
  flex-shrink: 0;
}

.cube-upload-pill__thumb {
  display: block;
  flex-shrink: 0;
  width: 28px;
  height: 28px;
  object-fit: cover;
  border-radius: var(--cube-ui-radius-sm);
  border: 1px solid rgb(226 232 240 / 90%);
  background: linear-gradient(180deg, #f8fafc 0%, #f1f5f9 100%);
  box-shadow: 0 1px 3px rgb(15 23 42 / 6%);
}

.cube-upload-pill__icon-badge {
  display: inline-flex;
  box-sizing: border-box;
  width: 28px;
  height: 28px;
  align-items: center;
  justify-content: center;
  border-radius: var(--cube-ui-radius-sm);
  box-shadow: 0 1px 3px rgb(59 93 231 / 8%);
}

.cube-upload-pill__icon-badge--file {
  background: linear-gradient(160deg, #eff6ff 0%, #e0ebff 100%);
  color: #3f5eb6;
}

.cube-upload-pill__icon-badge--image {
  background: linear-gradient(160deg, #eef4ff 0%, #dfe7ff 100%);
  color: #5f6fff;
}

.cube-upload-pill__meta {
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
  padding: 0;
}

.cube-upload-pill__title {
  overflow: hidden;
  color: #0f172a;
  font-size: 12px;
  font-weight: 600;
  line-height: 1.32;
  text-overflow: ellipsis;
  letter-spacing: 0.01em;
  white-space: nowrap;
}

/* 次级操作说明：默认弱化，悬停再强调 */
.cube-upload-pill__hint {
  max-width: 100%;
  overflow: hidden;
  color: #94a3b8;
  font-size: 10px;
  font-weight: 400;
  line-height: 1.32;
  letter-spacing: 0.02em;
  text-overflow: ellipsis;
  white-space: nowrap;
  transition: color 0.18s ease;
}

.cube-upload-pill--image:not(.cube-upload-pill--static):hover .cube-upload-pill__hint {
  color: #6478ff;
}

.cube-upload-pill--file:not(.cube-upload-pill--static):hover .cube-upload-pill__hint {
  color: #3b6fc7;
}

.cube-upload-pill--static .cube-upload-pill__hint {
  color: #cbd5e1;
}

.cube-attachment-download-list {
  display: flex;
  flex-direction: column;
  gap: 10px;
  max-height: 260px;
  padding: 8px 6px;
  overflow: auto;
}

.cube-attachment-download-list__row {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 8px 10px;
  border-radius: var(--cube-ui-radius-sm);
  transition: background-color 0.16s ease;

  &:hover {
    background: rgb(248 250 252 / 90%);
  }
}

.cube-attachment-download-list__lead-icon {
  flex-shrink: 0;
  color: #64748b;
}

.cube-attachment-download-list__name {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-size: 13px;
  color: #334155;
}

.cube-attachment-download-list__btn {
  flex-shrink: 0;
}

.cube-image-preview-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(176px, 1fr));
  gap: 14px;
}

.cube-image-preview-cell {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 6px;
}

.cube-image-preview-img {
  width: 100%;
  height: 160px;
  border-radius: var(--cube-ui-radius-md);
  border: 1px solid #e8edf5;
  background: #f8fafc;
}

.cube-image-preview-caption {
  max-width: 100%;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-size: 12px;
  color: #64748b;
}

.runtime-status-chip {
  display: inline-flex;
  height: 22px;
  align-items: center;
  padding: 0 8px;
  border-radius: 999px;
  font-size: 12px;
  line-height: 22px;
  white-space: nowrap;
}

.runtime-status-chip--submitted {
  border: 1px solid #dfe6ff;
  background: #f7f8ff;
  color: #5662c7;
}

.runtime-status-chip--draft {
  border: 1px solid #f3dfbd;
  background: #fff8ed;
  color: #b7791f;
}

.runtime-status-chip--returned {
  border: 1px solid #f5c6c6;
  background: #fef4f4;
  color: #c45656;
}

.runtime-status-chip--revoked {
  border: 1px solid #dcdfe6;
  background: #f4f4f5;
  color: #909399;
}

.dynamic-table__index {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 2px;
}

/* 序号列较窄，草稿标签缩小后叠在序号下方 */
.dynamic-table__draft-chip {
  height: 18px;
  padding: 0 4px;
  font-size: 11px;
  line-height: 18px;
}

.runtime-dialog-icon-btn {
  width: 32px;
  height: 32px;
  padding: 0;
  border: 1px solid #dce5f0;
  border-radius: var(--cube-ui-radius-sm);
  background: #f8fbff;
  color: #71829b;
}

.runtime-dialog-icon-btn:hover,
.runtime-dialog-icon-btn:focus {
  border-color: var(--runtime-accent-muted);
  background: var(--runtime-accent-soft);
  color: var(--runtime-accent);
}

.runtime-detail-body {
  min-height: 120px;
  padding: 2px 2px 4px;
}

.runtime-detail-body.is-maximized {
  flex: 1 1 auto;
  min-height: 0;
  max-height: none;
  overflow-y: auto;
}

.detail-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 14px;
}

.runtime-detail-body.is-maximized .detail-grid {
  grid-template-columns: repeat(4, minmax(0, 1fr));
}

.detail-item {
  min-width: 0;
  padding: 14px;
  border: 1px solid #e2eaf5;
  border-radius: var(--cube-ui-radius-md);
  background: #fbfdff;
}

.detail-item--wide {
  grid-column: 1 / -1;
}

.detail-label {
  margin-bottom: 8px;
  color: #7b8da7;
  font-size: 12px;
  line-height: 1.2;
}

.detail-value {
  min-height: 24px;
  color: #334155;
  font-size: 13px;
  line-height: 1.5;
  word-break: break-word;
}

.detail-file-list,
.detail-image-list {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.detail-file-item {
  display: flex;
  align-items: center;
  gap: 8px;
  min-width: 0;
  padding: 8px 10px;
  border: 1px solid #dfe6f0;
  border-radius: var(--cube-ui-radius-md);
  background: #fff;
}

.detail-file-item__icon {
  display: inline-flex;
  width: 24px;
  height: 24px;
  align-items: center;
  justify-content: center;
  flex: 0 0 auto;
  border-radius: var(--cube-ui-radius-md);
  background: #edf2f7;
  color: #607089;
  font-size: 11px;
  font-weight: 650;
}

.detail-file-item__name,
.detail-image-item__name {
  min-width: 0;
  overflow: hidden;
  color: #40516a;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.detail-image-list {
  flex-flow: row wrap;
}

.detail-image-item {
  display: flex;
  width: 150px;
  min-width: 0;
  align-items: center;
  gap: 8px;
  padding: 8px;
  border: 1px solid #dfe5ff;
  border-radius: var(--cube-ui-radius-md);
  background: #fff;
}

.detail-image-item__thumb {
  display: inline-flex;
  width: 42px;
  height: 42px;
  align-items: center;
  justify-content: center;
  flex: 0 0 auto;
  border-radius: var(--cube-ui-radius-sm);
  background: linear-gradient(135deg, #eef2ff, #f8fbff);
  color: #6b76d6;
  font-size: 10px;
  font-weight: 650;
}

.detail-subform {
  min-width: 0;
}

.detail-subform__summary {
  display: inline-flex;
  margin-bottom: 10px;
  padding: 3px 9px;
  border: 1px solid #d8ebeb;
  border-radius: 999px;
  background: #f4fbfb;
  color: #3d7d7a;
  font-size: 12px;
}

.detail-subform__scroll {
  width: 100%;
  overflow-x: auto;
}

.detail-subform-table {
  min-width: 560px;
  width: 100%;
  border-collapse: separate;
  border-spacing: 0;
  overflow: hidden;
  border: 1px solid #e2eaf5;
  border-radius: var(--cube-ui-radius-md);
  background: #fff;
}

.detail-subform-table th,
.detail-subform-table td {
  padding: 10px 12px;
  border-right: 1px solid #edf2f7;
  border-bottom: 1px solid #edf2f7;
  color: #40516a;
  font-size: 12px;
  text-align: left;
  white-space: nowrap;
}

.detail-subform-table th {
  background: #f5f8fc;
  color: #52637a;
  font-weight: 650;
}

.detail-subform-table th:last-child,
.detail-subform-table td:last-child {
  border-right: 0;
}

.detail-subform-table tr:last-child td {
  border-bottom: 0;
}

.subform-cell-button {
  padding: 0;
  border: 0;
  background: transparent;
  color: inherit;
  font: inherit;
  line-height: inherit;
  cursor: pointer;
}

// 只读查看保留外框；裁剪内部白色背景，避免覆盖外框的顶部圆角。
.rich-text-detail-body {
  padding: 4px 8px 16px;

  :deep(.rt-editor) {
    border: 1px solid var(--el-border-color);
    border-radius: 12px;
    overflow: hidden;
  }

  :deep(.w-e-text-container) {
    border-radius: 12px;
  }

  :deep(.w-e-text-container [data-slate-editor] .table-container),
  :deep(.w-e-textarea-video-container) {
    border: 0;
    padding: 0;
    background: transparent;
  }
}

.subform-cell-button:hover {
  color: var(--el-color-primary);
}

.subform-cell-empty {
  color: #909399;
}

.subform-detail-body,
.select-data-detail-body,
.query-detail-body,
.tabs-detail-body {
  min-height: 0;
}

.subform-detail-scroll {
  width: 100%;
  overflow-x: auto;
}

.subform-detail-table {
  min-width: 720px;
}

.subform-detail-pager {
  display: flex;
  justify-content: flex-end;
  margin-top: 12px;
}

.subform-detail-empty,
.select-data-detail-empty,
.tabs-detail-empty {
  padding: 48px 0;
}

/* 列表弹框布局见文件末尾全局样式（teleport 到 body，scoped :deep 无法命中） */

:deep(.standard-dialog.subform-detail-dialog.el-dialog) {
  border-radius: var(--cube-ui-radius-md);
  overflow: hidden;
  box-shadow: 0 24px 70px rgb(31 45 78 / 16%);
}

:deep(.standard-dialog.select-data-detail-dialog.el-dialog) {
  border-radius: 10px;
  overflow: hidden;
  width: min(960px, calc(100vw - 64px)) !important;
  box-shadow: 0 16px 48px rgb(15 23 42 / 12%);
}

:deep(.standard-dialog.subform-detail-dialog.el-dialog .el-dialog__header) {
  margin-right: 0;
  padding: 18px 22px;
  border-bottom: 1px solid #e5edf7;
  background: #fff;
}

:deep(.standard-dialog.select-data-detail-dialog.el-dialog .el-dialog__header) {
  margin-right: 0;
  padding: 18px 32px;
  border-bottom: 1px solid #eef1f5;
  background: #fff;
}

:deep(.standard-dialog.subform-detail-dialog.el-dialog .el-dialog__body) {
  padding: 18px 22px 22px;
  background: #f7faff;
}

:deep(.standard-dialog.select-data-detail-dialog.el-dialog .el-dialog__body) {
  padding: 8px 32px 32px;
  background: #fff;
}

:deep(.standard-dialog.query-detail-dialog.el-dialog),
:deep(.standard-dialog.tabs-detail-dialog.el-dialog) {
  border-radius: 14px;
  overflow: hidden;
  max-width: calc(100vw - 48px);
  box-shadow: 0 24px 80px rgb(15 23 42 / 18%);
}

:deep(.standard-dialog.query-detail-dialog.el-dialog .el-dialog__header),
:deep(.standard-dialog.tabs-detail-dialog.el-dialog .el-dialog__header) {
  margin-right: 0;
  padding: 20px 28px;
  border-bottom: 1px solid #e8edf4;
  background: #fff;
}

:deep(.standard-dialog.query-detail-dialog.el-dialog .el-dialog__body),
:deep(.standard-dialog.tabs-detail-dialog.el-dialog .el-dialog__body) {
  padding: 24px 28px 28px;
  background: #f8fafc;
}

:deep(.standard-dialog.image-preview-dialog.el-dialog .el-dialog__body) {
  padding: 16px 20px 20px;
  background: #fff;
}

.tabs-detail-body :deep(.form-runtime-shell) {
  padding: 0;
}

.runtime-detail-footer {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}

.draft-drawer-mask {
  position: fixed;
  inset: 0;
  z-index: 2400;
  background: rgb(15 23 42 / 12%);
}

.draft-drawer {
  position: fixed;
  top: 0;
  right: 0;
  z-index: 2401;
  display: grid;
  grid-template-rows: auto minmax(0, 1fr);
  width: 400px;
  max-width: 92vw;
  height: 100vh;
  border-left: 1px solid #dfe7f3;
  background: #fff;
  box-shadow: -18px 0 42px rgb(31 45 78 / 14%);
}

.draft-drawer__header {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 14px;
  padding: 18px 18px 14px;
  border-bottom: 1px solid #e5edf7;
  background: #fff;
}

.draft-drawer__title {
  color: #1f2a44;
  font-size: 17px;
  font-weight: 650;
  line-height: 1.3;
}

.draft-drawer__desc {
  margin-top: 6px;
  color: #8a9bb5;
  font-size: 12px;
  line-height: 1.5;
}

.draft-drawer__body {
  min-height: 0;
  overflow: auto;
  padding: 14px;
  background: #f7faff;
}

.draft-card-list {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.draft-card {
  padding: 14px;
  border: 1px solid #e1e9f4;
  border-radius: var(--cube-ui-radius-md);
  background: #fff;
  cursor: pointer;
  transition:
    border-color 0.2s ease,
    box-shadow 0.2s ease,
    transform 0.2s ease;
}

.draft-card:hover {
  border-color: #cbd6ff;
  box-shadow: 0 10px 24px rgb(47 62 95 / 8%);
  transform: translateY(-1px);
}

.draft-card__header {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 10px;
}

.draft-card__title {
  min-width: 0;
  color: #24324a;
  font-size: 14px;
  font-weight: 650;
  line-height: 1.4;
  word-break: break-word;
}

.draft-card__delete {
  flex: 0 0 auto;
  height: auto;
  padding: 0 2px;
  color: #d95b65;
  font-size: 12px;
}

.draft-card__summary {
  display: flex;
  flex-direction: column;
  gap: 6px;
  margin-top: 12px;
}

.draft-card__summary-row {
  display: flex;
  gap: 4px;
  min-width: 0;
  color: #52637a;
  font-size: 12px;
  line-height: 1.45;
}

.draft-card__summary-label {
  flex: 0 0 auto;
  color: #8a9bb5;
}

.draft-card__summary-value {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.draft-card__empty {
  color: #a7b4c6;
  font-size: 12px;
}

.draft-card__time {
  margin-top: 12px;
  color: #9aa8bb;
  font-size: 12px;
}

.draft-drawer__empty {
  padding-top: 80px;
}

:deep(.standard-dialog.runtime-detail-dialog.el-dialog) {
  border-radius: var(--cube-ui-radius-md);
  overflow: hidden;
  box-shadow: 0 24px 70px rgb(31 45 78 / 18%);
  transition:
    width 0.2s ease,
    margin 0.2s ease,
    border-radius 0.2s ease;
}

:deep(.standard-dialog.runtime-detail-dialog.el-dialog .el-dialog__header) {
  margin-right: 0;
  padding: 18px 22px;
  border-bottom: 1px solid #e5edf7;
  background: #fff;
}

:deep(.standard-dialog.runtime-detail-dialog.el-dialog .el-dialog__body) {
  padding: 18px 22px;
  background: linear-gradient(180deg, #f7faff, #fff 36%);
}

:deep(.standard-dialog.runtime-detail-dialog.el-dialog.is-fullscreen .el-dialog__body) {
  height: auto;
  overflow: hidden;
}

:deep(.standard-dialog.runtime-detail-dialog.el-dialog .el-dialog__footer) {
  padding: 14px 22px;
  border-top: 1px solid #e5edf7;
  background: #fff;
}

@media (max-width: 1180px) {
  .dynamic-table-viewbar {
    align-items: stretch;
    flex-direction: column;
  }

  .runtime-detail-body.is-maximized .detail-grid,
  .detail-grid {
    grid-template-columns: 1fr;
  }
}

@media (max-width: 720px) {
  .dynamic-table-toolbar {
    gap: 8px;
    padding: 12px 0;
  }

  .dynamic-table-toolbar__search {
    flex-basis: 140px;
    width: 140px;
    min-width: 120px;
    max-width: 160px;
  }

  .dynamic-table-toolbar :deep(.dynamic-table-toolbar__search.dynamic-table-search),
  .dynamic-table-toolbar :deep(.dynamic-table-search.dynamic-table-toolbar__search) {
    max-width: 160px;
  }

  .dynamic-table-toolbar__left,
  .dynamic-table-toolbar__actions {
    gap: 6px;
  }
}
</style>

<!-- 复选框 / 序号固定列竖线特例（EP sticky 固定列，须全局） -->
<style lang="scss">
.list-table-surface
  .list-table
  .el-table-fixed-column--left.el-table-column--selection.el-table__cell,
.list-table-surface
  .list-table:not(.list-table--borderless)
  .el-table__header-wrapper
  th.el-table-column--selection.el-table__cell,
.list-table-surface
  .list-table:not(.list-table--borderless)
  .el-table__body-wrapper
  td.el-table-column--selection.el-table__cell {
  border-right: none !important;
}

.list-table-surface .list-table th.dynamic-table__index-head.el-table__cell,
.list-table-surface .list-table td.dynamic-table__index-cell.el-table__cell {
  border-left: none !important;
  border-right: 1px solid #e4ebf3 !important;
}
</style>

<style lang="scss">
/* 列表弹框：StandardDialog appendToBody，样式必须全局才能命中 teleport 后的 DOM */
.el-overlay.list-panel-dialog-overlay {
  overflow: hidden !important;
}

.el-overlay.list-panel-dialog-overlay .el-overlay-dialog {
  overflow: hidden !important;
  display: flex;
  align-items: center;
  justify-content: center;
  box-sizing: border-box;
  max-height: 100vh;
  padding: 24px 0;
}

.standard-dialog.list-panel-dialog.el-dialog:not(.is-fullscreen) {
  display: flex !important;
  flex-direction: column !important;
  max-height: calc(100vh - 48px) !important;
  overflow: hidden !important;
  margin: 0 !important;
}

.standard-dialog.list-panel-dialog.el-dialog:not(.is-fullscreen) .el-dialog__header {
  flex: 0 0 auto;
}

.standard-dialog.list-panel-dialog.el-dialog:not(.is-fullscreen) .el-dialog__body {
  display: flex;
  flex: 1 1 auto;
  flex-direction: column;
  min-height: 0 !important;
  overflow: hidden !important;
}

.standard-dialog.list-panel-dialog.el-dialog:not(.is-fullscreen) .el-dialog__body > * {
  flex: 1 1 auto;
  min-height: min(560px, calc(100vh - 120px));
  max-height: calc(100vh - 120px);
  overflow-x: hidden;
  overflow-y: auto;
  overscroll-behavior: contain;
  -webkit-overflow-scrolling: touch;
}

.standard-dialog.list-panel-dialog.el-dialog:not(.is-fullscreen) .el-dialog__footer {
  flex: 0 0 auto;
}

.standard-dialog.list-panel-dialog.el-dialog:not(.is-fullscreen):has(.el-dialog__footer)
  .el-dialog__body
  > * {
  min-height: min(520px, calc(100vh - 180px));
  max-height: calc(100vh - 180px);
}

/* 全屏：teleport 后须全局样式；与 row-edit-dialog 保持一致 */
.el-overlay.list-panel-dialog-overlay:has(.el-dialog.is-fullscreen) .el-overlay-dialog {
  padding: 0 !important;
  align-items: stretch !important;
  justify-content: stretch !important;
  max-height: none;
}

.standard-dialog.list-panel-dialog.el-dialog.is-fullscreen {
  display: flex !important;
  flex-direction: column !important;
  width: 100vw !important;
  height: 100vh !important;
  max-height: none !important;
  min-height: 0;
  margin: 0 !important;
  overflow: hidden !important;
  border-radius: 0;
}

.standard-dialog.list-panel-dialog.el-dialog.is-fullscreen .el-dialog__header {
  flex: 0 0 auto;
}

.standard-dialog.list-panel-dialog.el-dialog.is-fullscreen .el-dialog__body {
  display: flex !important;
  flex: 1 1 auto !important;
  flex-direction: column;
  min-height: 0 !important;
  max-height: none !important;
  overflow: hidden !important;
}

.standard-dialog.list-panel-dialog.el-dialog.is-fullscreen .el-dialog__body > * {
  flex: 1 1 auto;
  min-height: 0 !important;
  max-height: none !important;
  overflow-x: hidden;
  overflow-y: auto;
  overscroll-behavior: contain;
}

.standard-dialog.list-panel-dialog.el-dialog.is-fullscreen .el-dialog__footer {
  flex: 0 0 auto !important;
}

.standard-dialog.list-panel-dialog.runtime-detail-dialog.el-dialog.is-fullscreen
  .runtime-detail-body {
  flex: 1 1 auto;
  min-height: 0 !important;
  max-height: none !important;
  overflow-y: auto;
}

.list-panel-dialog__content {
  position: relative;
}

.list-panel-dialog__content.is-loading {
  min-height: 320px;
}
</style>
