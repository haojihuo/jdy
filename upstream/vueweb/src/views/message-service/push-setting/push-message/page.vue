<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useFullscreen, useResizeObserver } from '@vueuse/core';
import { ElMessage, ElMessageBox, type Sort, type TableInstance } from 'element-plus';
import { Plus, RefreshRight, Search, Setting } from '@element-plus/icons-vue';
import { useAppStore } from '@/store/modules/app';
import { type ColumnSettingItem, useColumnSetting } from '@/hooks/common/column-setting';
import { confirmDelete } from '@/hooks/common/confirm-delete';
import ColumnSetting from '@/components/common/column-setting.vue';
import {
  companyTaskMessageToListItem,
  deleteCompanyMessageTask,
  fetchCompanyMessageTaskList,
  fetchCompanySendRecordDetailByTask,
  getCrontabMutationFailureMessage,
  isCrontabMutationSuccess,
  isCrontabTimeoutError,
  resolveCompanyCid,
  updateCompanyMessageTaskStatus,
} from '../../api';
import SendTimePastHint from '../../shared/send-time-past-hint.vue';
import {
  isEventDrivenRemind,
  isExpiredOneShotDisplay,
  isOneShotAwaitingEvidence,
  resolveOneShotStatusDisplay,
} from '../../shared/one-shot-status';
import { buildEnableTaskConfirm } from '../../shared/enable-task-confirm';
import { getImmediateSendEvidence } from '../../shared/immediate-send-evidence';
import { enrichListSendRecordCounts } from '../../shared/enrich-list-send-evidence';
import { summarizeCompanyInboxDelivery } from '../../shared/company-inbox-delivery-outcome';
import { verifyCompanyImmediateSendRecords } from '../../shared/company-immediate-send-records';
import { waitMinLoadingDuration } from '../../shared/list-loading';
import { resolveTaskSendTimeDisplay } from '../../shared/send-time';
import { compareTasksByCreatedAtAsc, sortTasksNewestFirst } from '../../shared/task-created-at';
import type { TaskMessageDTO } from '../../api/message-task';
import {
  autoStopEndedRepeatTasks,
  isRepeatScheduleEnded,
} from '../../shared/stop-ended-repeat-tasks';
import {
  clearCompanyImmediateSendPending,
  getCompanyImmediateSendPendingExpectation,
  hasCompanyImmediateSendPending,
} from './immediate-send-pending';
import PushMessageDetailDialog, {
  type PushTaskListItem,
  type PushTaskStatus,
} from './detail-dialog.vue';
import PushMessageAddDialog from './add-dialog.vue';
import type { PushContentType, PushLevel } from './push-message-form-types';
import { formDatetimeRepeatLabel } from './push-message-form-types';
import {
  hydrateCompanyPushTaskListItems,
  prefetchOrgNameMaps,
} from './hydrate-company-push-display';
import {
  buildTaskConfigFingerprintFromDto,
  findDuplicateActiveConfigs,
  formatDuplicateConfigWarning,
} from './task-config-fingerprint';
import { validateExistingScenarioTask } from './validate-existing-scenario-task';
import {
  formatCompanyTaskEnableError,
  isCompanyTaskEnableValidationError,
} from './company-task-status-error';
import { loadScenarioFormDisplayFields } from './scenario-fields-loader';

defineOptions({ name: 'PushMessagePage' });

/** 仅本地 `push-task-list.mock.local.ts`（gitignore）；不存在则忽略 */
const localListMockLoaders = import.meta.glob('./push-task-list.mock.local.ts');

function isLocalMockRow(row: PushTaskListItem) {
  return String(row.id || '').startsWith('local-mock-');
}

async function tryLoadLocalListMock(): Promise<PushTaskListItem[] | null> {
  if (!import.meta.env.DEV) return null;
  const loader = localListMockLoaders['./push-task-list.mock.local.ts'];
  if (!loader) return null;
  const mod = (await loader()) as {
    enabled?: boolean;
    mockPushTaskList?: PushTaskListItem[];
  };
  if (!mod.enabled || !Array.isArray(mod.mockPushTaskList)) return null;
  return mod.mockPushTaskList;
}

type RowActionKey = 'disable' | 'enable' | 'delete';

function isRecurringSentTask(row: PushTaskListItem) {
  return row.taskStatus === 'sent' && row.subStatus === 'recurring';
}

function getRowActions(row: PushTaskListItem): RowActionKey[] {
  // B/C：事件/表单日期可反复触发，启停只跟后端状态，不看「已发送」展示
  if (isEventDrivenRemind(row.remindType)) {
    if (row.taskStatus === 'disabled') return ['enable', 'delete'];
    if (row.taskStatus === 'pending' || row.taskStatus === 'sending' || row.taskStatus === 'sent') {
      return ['disable'];
    }
    return [];
  }

  // 过点一次性、发送记录未查完：先别露启停，避免「停用」闪一下再消失
  if (
    isOneShotAwaitingEvidence({
      taskStatus: row.taskStatus,
      repeatCycle: row.repeatCycle,
      fixedSendTime: row.fixedSendTime,
      sendTime: row.sendTime,
      remindType: row.remindType,
      sendRecordCount: row.sendRecordCount,
      sendEvidenceError: row.sendEvidenceError,
      immediateSentCount: getImmediateSendEvidence(row.id),
      immediatePending: isImmediateSendPending(row.id),
    })
  ) {
    return [];
  }

  const display = getRowDisplayStatus(row);
  // A 已过期：过点后不会再发，只留复用/详情
  if (isExpiredOneShotDisplay(display)) return [];
  // 周期已结束但远端仍启用：必须能停用（展示态常为 sent，taskStatus 仍是 pending）
  if (isRepeatScheduleEnded(row) && row.taskStatus !== 'disabled') {
    return ['disable'];
  }
  if (display.classSuffix === 'delivery-failed' || display.classSuffix === 'delivery-unknown') {
    return [];
  }
  if (display.classSuffix === 'sent') {
    if (isRecurringSentTask(row)) return ['disable'];
    return [];
  }
  if (row.taskStatus === 'disabled') {
    // 周期已结束：禁止再启用（crontab 可能忽略 repeatend）
    if (isRepeatScheduleEnded(row)) return ['delete'];
    return ['enable', 'delete'];
  }
  if (row.taskStatus === 'pending') return ['disable'];
  if (isRecurringSentTask(row)) return ['disable'];
  return [];
}

const ROW_ACTION_LABELS: Record<RowActionKey, string> = {
  disable: '停用',
  enable: '启用',
  delete: '删除',
};

function getRowActionLabel(action: RowActionKey, row: PushTaskListItem) {
  if (action === 'disable' && isRecurringSentTask(row)) return '停用后续发送';
  return ROW_ACTION_LABELS[action];
}

type RecordColumnKey =
  | 'taskInfo'
  | 'contentType'
  | 'businessScenario'
  | 'receiveScope'
  | 'level'
  | 'repeatCycle'
  | 'confirmMechanism'
  | 'status'
  | 'sendTime';

interface RecordColumnSetting extends ColumnSettingItem {
  key: RecordColumnKey;
}

/** 与列表展示态对齐：crontab 实际只有启用/停用，已发送/已过期由前端裁定 */
const STATUS_OPTIONS = [
  { label: '全部状态', value: '' },
  { label: '已发送/已执行', value: 'sent' },
  { label: '发送失败', value: 'delivery-failed' },
  { label: '结果待核对', value: 'delivery-unknown' },
  { label: '待发送', value: 'pending' },
  { label: '已停用', value: 'disabled' },
  { label: '已过期', value: 'expired' },
];

const TASK_STATUS_LABELS: Record<PushTaskStatus, string> = {
  sent: '已发送',
  sending: '发送中',
  pending: '待发送',
  disabled: '已停用',
  unknown: '未知',
};

const DEFAULT_COLUMN_SETTINGS: RecordColumnSetting[] = [
  { key: 'taskInfo', label: '任务名称', checked: true, fixed: false },
  { key: 'contentType', label: '提醒类型', checked: true, fixed: false },
  { key: 'businessScenario', label: '业务场景', checked: true, fixed: false },
  { key: 'receiveScope', label: '接收范围', checked: true, fixed: false },
  { key: 'level', label: '级别', checked: true, fixed: false },
  { key: 'repeatCycle', label: '重复规则', checked: true, fixed: false },
  { key: 'confirmMechanism', label: '确认机制', checked: true, fixed: false },
  { key: 'status', label: '状态', checked: true, fixed: false },
  { key: 'sendTime', label: '提醒时间', checked: true, fixed: false },
];

const CONTENT_TYPE_LABELS: Record<PushContentType, string> = {
  text: '纯文字',
  custom: '自定义正文',
};

const LEVEL_LABELS = {
  normal: '普通',
  important: '重要',
  urgent: '紧急',
};

const allTaskItems = ref<PushTaskListItem[]>([]);
const companyCidForDisplay = computed(() => {
  try {
    return resolveCompanyCid();
  } catch {
    return '';
  }
});
/** 与列表同源 DTO，供「完全相同配置」比对（含正文等完整字段） */
const allTaskDtos = ref<TaskMessageDTO[]>([]);
const listLoadError = ref('');

const loading = ref(false);
let listFetchToken = 0;
/** 行操作（启停删）进行中，防止连点 + 与全表刷新叠在一起 */
const rowActionBusy = ref(false);
const keyword = ref('');
const statusFilter = ref('');
/** 列表默认按创建时间最新优先；由「序号」列头切换 */
const createdAtSort = ref<'newest' | 'oldest'>('newest');
const tableRef = ref<TableInstance>();
const {
  columnSettingOpen,
  draftColumnSettingItems,
  draftShowTableBorder,
  tableBorderEnabled,
  checkAllColumns,
  visibleColumnItems,
  visibleColumnOrderKey,
  resolveColumnFixed,
  onColumnSettingShow,
  onColumnSettingHide,
  onColumnCheckedChange,
  onColumnFixedChange,
  applyColumnSetting,
  cancelColumnSetting,
} = useColumnSetting(DEFAULT_COLUMN_SETTINGS);
const tableData = ref<PushTaskListItem[]>([]);
const total = ref(0);
const page = ref(1);
const pageSize = ref(10);

const detailDialogVisible = ref(false);
const createMessageDialogVisible = ref(false);
const createMessageReuseId = ref<string | null>(null);
const currentListItem = ref<PushTaskListItem | null>(null);

const tableWrapRef = ref<HTMLElement | null>(null);
const tableHeight = ref(320);
const appStore = useAppStore();
const { isFullscreen } = useFullscreen();

function syncTableHeight() {
  const el = tableWrapRef.value;
  if (!el) return;
  const height = Math.floor(el.getBoundingClientRect().height);
  if (height > 0) tableHeight.value = height;
}

useResizeObserver(tableWrapRef, () => {
  syncTableHeight();
});

/** 浏览器全屏 / 内容全屏后补测，避免表格高度停在旧值 */
watch([isFullscreen, () => appStore.fullContent], async () => {
  await nextTick();
  requestAnimationFrame(() => {
    syncTableHeight();
    window.setTimeout(syncTableHeight, 80);
    window.setTimeout(syncTableHeight, 220);
  });
});

const filteredList = computed(() => {
  const kw = keyword.value.trim().toLowerCase();
  const list = allTaskItems.value.filter((item) => {
    if (
      kw &&
      !item.title.toLowerCase().includes(kw) &&
      !item.taskNo.toLowerCase().includes(kw) &&
      !(item.businessScenarioLabel ?? '').toLowerCase().includes(kw) &&
      !item.receiveScopeSummary.toLowerCase().includes(kw)
    ) {
      return false;
    }
    if (statusFilter.value && getRowDisplayStatus(item).classSuffix !== statusFilter.value) {
      return false;
    }
    return true;
  });
  return createdAtSort.value === 'newest'
    ? sortTasksNewestFirst(list)
    : [...list].sort(compareTasksByCreatedAtAsc);
});

function refreshTable() {
  const start = (page.value - 1) * pageSize.value;
  tableData.value = filteredList.value.slice(start, start + pageSize.value);
  total.value = filteredList.value.length;
  scheduleTableLayout();
}

/** 当前筛选结果下的可见页（与表格同源） */
function currentPageItems(): PushTaskListItem[] {
  const start = (page.value - 1) * pageSize.value;
  return filteredList.value.slice(start, start + pageSize.value);
}

/** 翻页后再补当前页未查过的发送证据（全表 N+1 已取消） */
function refreshTableAndEnrichEvidence() {
  refreshTable();
  enrichSendRecordCounts(allTaskItems.value)
    .then(() => {
      refreshTable();
    })
    .catch(() => undefined);
}

function scheduleTableLayout() {
  nextTick(() => {
    requestAnimationFrame(() => {
      requestAnimationFrame(() => {
        tableRef.value?.doLayout();
      });
    });
  });
}

function handleApplyColumnSetting() {
  applyColumnSetting();
  scheduleTableLayout();
}

async function syncStopEndedCompanyRepeatTasks(items: PushTaskListItem[]) {
  const stopped = await autoStopEndedRepeatTasks({
    rows: items,
    stopTask: async (id) => {
      const { data, error } = await updateCompanyMessageTaskStatus({ id, status: '停用' });
      return !error && isCrontabMutationSuccess(data);
    },
    onStopped: (id) => patchLocalTaskStatus(id, 'disabled'),
  });
  if (stopped > 0) {
    ElMessage.info(`已自动停用 ${stopped} 条重复结束仍启用的任务，避免继续推送`);
  }
}

/** 兼容上线前已失效的旧任务；只核验启用中的表单事件任务。 */
async function reconcileInvalidScenarioTasks(items: PushTaskListItem[], token: number) {
  const dtoById = new Map(allTaskDtos.value.map((task) => [String(task.id), task]));
  const candidates = items.filter((row) => {
    const dto = dtoById.get(String(row.id));
    return (
      isEventDrivenRemind(row.remindType) &&
      !isRepeatScheduleEnded(row) &&
      ['启用', '1', 'true'].includes(String(dto?.status ?? ''))
    );
  });
  let next = 0;
  let stopped = 0;
  let failed = 0;
  const formFields = new Map<string, ReturnType<typeof loadScenarioFormDisplayFields>>();
  function loadFields(systemId: number, columnId: number) {
    const key = `${systemId}:${columnId}`;
    let pending = formFields.get(key);
    if (!pending) {
      pending = loadScenarioFormDisplayFields(systemId, columnId, { force: true });
      formFields.set(key, pending);
    }
    return pending;
  }
  async function runNext(): Promise<void> {
    const row = candidates[next];
    next += 1;
    if (!row || token !== listFetchToken) return;
    try {
      const invalidReason = await validateExistingScenarioTask(
        row.id,
        loadFields,
        dtoById.get(String(row.id)),
      );
      if (invalidReason && token === listFetchToken) {
        const { data, error } = await updateCompanyMessageTaskStatus({
          id: row.id,
          status: '停用',
        });
        if (error || !isCrontabMutationSuccess(data)) failed += 1;
        else {
          patchLocalTaskStatus(row.id, 'disabled');
          stopped += 1;
        }
      }
    } catch {
      failed += 1;
    }
    await runNext();
  }
  await Promise.all(Array.from({ length: Math.min(3, candidates.length) }, () => runNext()));
  if (token !== listFetchToken) return;
  if (stopped)
    ElMessage.warning(`发现 ${stopped} 条表单或字段失效的任务，已自动停用；请复用并重新配置`);
  if (failed) ElMessage.warning(`${failed} 条表单任务未能完成有效性核验或停用，请检查`);
}

async function applyHydratedTaskList(params: {
  token: number;
  data: TaskMessageDTO[];
  skipEnrich: boolean;
  silent: boolean;
  startedAt: number;
}) {
  const { token, data, skipEnrich, silent, startedAt } = params;
  allTaskDtos.value = data;
  const mapped = data.map(companyTaskMessageToListItem);
  // 轻量刷新跳过 enrich 时保留上次发送证据，避免过点一次性任务掉回「查询中」
  if (skipEnrich) {
    const prevById = new Map(allTaskItems.value.map((item) => [String(item.id), item]));
    for (const item of mapped) {
      const prev = prevById.get(String(item.id));
      if (prev && prev.sendRecordCount !== undefined) {
        item.sendRecordCount = prev.sendRecordCount;
        item.inboxDeliveryOutcome = prev.inboxDeliveryOutcome;
      }
    }
  }
  // 人名解析完成后再出表，避免接收范围先闪 ID 再变人名
  const hydrated = await hydrateCompanyPushTaskListItems(data, mapped);
  if (token !== listFetchToken) return;
  allTaskItems.value = [...hydrated];
  refreshTable();
  if (!silent) {
    await waitMinLoadingDuration(startedAt);
    if (token !== listFetchToken) return;
    loading.value = false;
  }

  // 周期已结束但仍启用：自动停用（crontab 常忽略 repeatend 会继续发）
  syncStopEndedCompanyRepeatTasks(hydrated).catch(() => undefined);
  if (!silent) reconcileInvalidScenarioTasks(hydrated, token).catch(() => undefined);

  if (!skipEnrich) {
    await enrichSendRecordCounts(hydrated);
    if (token !== listFetchToken) return;
    allTaskItems.value = [...hydrated];
    refreshTable();
  }
}

/**
 * @param options.silent 变更后刷新：不盖全表 loading（名册缓存可复用）
 * @param options.skipEnrich 启停/删除后轻量刷新：跳过发送记录逐条回查，避免按钮卡住
 */
async function fetchList(options?: { silent?: boolean; skipEnrich?: boolean }) {
  const silent = Boolean(options?.silent);
  const skipEnrich = Boolean(options?.skipEnrich);
  listFetchToken += 1;
  const token = listFetchToken;
  const startedAt = Date.now();
  if (!silent) loading.value = true;
  listLoadError.value = '';
  // 不在每次刷新时 invalidate 名册：空结果本就不会永久缓存；清掉会强制重拉 tree+members
  try {
    const localMock = await tryLoadLocalListMock();
    if (token !== listFetchToken) return;
    if (localMock) {
      allTaskItems.value = localMock;
      allTaskDtos.value = [];
      ElMessage.info('当前为演示列表数据');
      return;
    }
    // types=push：与平台自动消息隔离；企业端 OpenAPI 虽可不筛 types，显式传入更稳妥
    const { data, error } = await fetchCompanyMessageTaskList();
    if (token !== listFetchToken) return;
    if (error) {
      listLoadError.value = error.message || '获取消息任务列表失败';
      // 页内已有横幅；超时不再弹 Toast，避免「企业消息服务…」连弹
      if (!isCrontabTimeoutError(error)) {
        ElMessage.error('获取消息任务列表失败');
      }
      return;
    }
    if (data && Array.isArray(data)) {
      await applyHydratedTaskList({ token, data, skipEnrich, silent, startedAt });
      return;
    }
    allTaskDtos.value = [];
    allTaskItems.value = [];
  } catch (error) {
    if (token !== listFetchToken) return;
    listLoadError.value = error instanceof Error ? error.message : '获取消息任务列表失败';
    if (!isCrontabTimeoutError(error)) {
      ElMessage.error('获取消息任务列表失败');
    }
  } finally {
    if (token === listFetchToken) {
      refreshTable();
      if (!silent && loading.value) loading.value = false;
    }
  }
}

/**
 * 发送记录补齐：默认只查当前页一次性任务（避免全表 N+1）。
 * 筛「已发送 / 已过期」时再并入全表已过点任务，保证筛选项准确。
 */
async function enrichSendRecordCounts(items: PushTaskListItem[]) {
  let cid: string | undefined;
  try {
    cid = resolveCompanyCid();
  } catch {
    cid = undefined;
  }
  const pageIds = currentPageItems().map((item) => item.id);
  const needGlobalPastDue =
    statusFilter.value === 'expired' ||
    statusFilter.value === 'sent' ||
    statusFilter.value === 'delivery-failed' ||
    statusFilter.value === 'delivery-unknown';
  await enrichListSendRecordCounts(
    items,
    async (taskId) => {
      const res = await fetchCompanySendRecordDetailByTask({ id: taskId, cid });
      if (res.error) throw res.error;
      const totalCount = Number(res.data?.total);
      const count =
        Number.isFinite(totalCount) && totalCount >= 0 ? totalCount : (res.data?.list?.length ?? 0);
      const pendingCid = companyCidForDisplay.value;
      const expected = getCompanyImmediateSendPendingExpectation(pendingCid, taskId);
      if (expected) {
        const verified = verifyCompanyImmediateSendRecords({
          ...expected,
          records: res.data?.list ?? [],
        });
        if (verified.channelStates) clearCompanyImmediateSendPending(pendingCid, taskId);
      } else if (count > 0) {
        // 兼容旧版没有保存接收人名单的本地待核对标记。
        clearCompanyImmediateSendPending(pendingCid, taskId);
      }
      return {
        count,
        inboxDeliveryOutcome: summarizeCompanyInboxDelivery(res.data?.list ?? [], count),
      };
    },
    {
      concurrency: 4,
      onlyIds: pageIds,
      priorityIds: pageIds,
      includePastDue: needGlobalPastDue,
      onProgress: () => refreshTable(),
    },
  );
}

/** 启停成功后立刻改本地行，不等整表重拉 */
function patchLocalTaskStatus(rowId: string, taskStatus: PushTaskStatus) {
  const idx = allTaskItems.value.findIndex((item) => String(item.id) === String(rowId));
  if (idx < 0) return;
  allTaskItems.value[idx] = { ...allTaskItems.value[idx], taskStatus };
  const dtoIdx = allTaskDtos.value.findIndex((item) => String(item.id) === String(rowId));
  if (dtoIdx >= 0) {
    const nextStatus = taskStatus === 'disabled' ? '停用' : '启用';
    allTaskDtos.value[dtoIdx] = { ...allTaskDtos.value[dtoIdx], status: nextStatus };
  }
  refreshTable();
}

function removeLocalTask(rowId: string) {
  allTaskItems.value = allTaskItems.value.filter((item) => String(item.id) !== String(rowId));
  allTaskDtos.value = allTaskDtos.value.filter((item) => String(item.id) !== String(rowId));
  refreshTable();
}

function scheduleSilentListRefresh() {
  fetchList({ silent: true, skipEnrich: true }).catch(() => undefined);
}

const listLoadErrorTitle = computed(() => {
  if (isCrontabTimeoutError(listLoadError.value)) return '企业消息服务响应较慢';
  return '企业消息列表加载失败';
});

const listLoadErrorHint = computed(() => {
  if (isCrontabTimeoutError(listLoadError.value)) {
    return '多为临时超时，已自动重试；仍失败可点重试。若多次失败再联系管理员。';
  }
  if (listLoadError.value.includes('cid') || listLoadError.value.includes('企业')) {
    return '请确认已登录企业账号后重试。';
  }
  return '请检查网络后重试。';
});

function handleSearch() {
  page.value = 1;
  refreshTableAndEnrichEvidence();
}

function handleReset() {
  keyword.value = '';
  statusFilter.value = '';
  createdAtSort.value = 'newest';
  page.value = 1;
  refreshTableAndEnrichEvidence();
  nextTick(() => {
    tableRef.value?.sort('createdAt', 'descending');
  });
}

function handleCreatedAtSortChange({ prop, order }: Sort) {
  if (prop !== 'createdAt') return;
  createdAtSort.value = order === 'ascending' ? 'oldest' : 'newest';
  page.value = 1;
  refreshTableAndEnrichEvidence();
}

function openCreateMessage() {
  createMessageReuseId.value = null;
  createMessageDialogVisible.value = true;
}

function openReuseMessage(row: PushTaskListItem) {
  if (isLocalMockRow(row)) {
    ElMessage.warning('演示数据不支持复用创建');
    return;
  }
  createMessageReuseId.value = String(row.id);
  createMessageDialogVisible.value = true;
}

const immediateRecheckTimers: number[] = [];

function scheduleUncertainResultRecheck() {
  fetchList({ silent: true }).catch(() => undefined);
  for (const delay of [4_000, 12_000]) {
    immediateRecheckTimers.push(
      window.setTimeout(() => fetchList({ silent: true }).catch(() => undefined), delay),
    );
  }
}

function handleCreateMessageSent(options?: { checkLater?: boolean }) {
  createMessageDialogVisible.value = false;
  if (options?.checkLater) scheduleUncertainResultRecheck();
  else fetchList({ silent: true }).catch(() => undefined);
}

onBeforeUnmount(() => {
  for (const timer of immediateRecheckTimers) window.clearTimeout(timer);
});

function isImmediateSendPending(taskId: string): boolean {
  return (
    Boolean(companyCidForDisplay.value) &&
    hasCompanyImmediateSendPending(companyCidForDisplay.value, taskId)
  );
}

async function openDetail(row: PushTaskListItem) {
  // 详情弹窗自行拉取任务详情 + 发送记录，避免列表页再请求一次造成重复与闪烁
  currentListItem.value = row;
  detailDialogVisible.value = true;
}

function buildRowStatusInput(row: PushTaskListItem, taskStatus = row.taskStatus) {
  return {
    taskStatus,
    repeatCycle: row.repeatCycle,
    fixedSendTime: row.fixedSendTime,
    sendTime: row.sendTime,
    repeatSendTime: row.repeatSendTime,
    repeatWeekday: row.repeatWeekday,
    repeatMonthDay: row.repeatMonthDay,
    repeatEndDate: row.repeatEndDate,
    repeatEndWeek: row.repeatEndWeek,
    repeatEndMonth: row.repeatEndMonth,
    remindType: row.remindType,
    readCount: row.readCount,
    sendRecordCount: row.sendRecordCount,
    inboxDeliveryOutcome: row.inboxDeliveryOutcome,
    sendEvidenceError: row.sendEvidenceError,
    immediateSentCount: getImmediateSendEvidence(row.id),
    immediatePending: isImmediateSendPending(row.id),
    serviceAccountRequested: row.pushChannels?.includes('服务号'),
  };
}

function getTaskStatusLabel(status: PushTaskStatus, row?: PushTaskListItem) {
  if (!row) return TASK_STATUS_LABELS[status];
  return resolveOneShotStatusDisplay(buildRowStatusInput(row, status)).label;
}

function getTaskStatusClass(status: PushTaskStatus, row?: PushTaskListItem) {
  if (!row) return `message-push-task-status__label--${status}`;
  const { classSuffix } = resolveOneShotStatusDisplay(buildRowStatusInput(row, status));
  return `message-push-task-status__label--${classSuffix}`;
}

function getRowDisplayStatus(row: PushTaskListItem) {
  return resolveOneShotStatusDisplay(buildRowStatusInput(row));
}

function getTaskStatusSubLabel(row: PushTaskListItem) {
  if (getRowDisplayStatus(row).label === '已执行' && row.pushChannels?.includes('服务号')) {
    return '服务号结果见详情';
  }
  if (row.subStatus === 'pending_confirm') return '待确认';
  if (row.subStatus === 'recurring' && row.nextSendTime) {
    return `下次 ${row.nextSendTime}`;
  }
  return '';
}

function getRowActionClass(action: RowActionKey) {
  if (action === 'delete') return 'message-push-row-action--danger';
  if (action === 'enable') return 'message-push-row-action--primary';
  return 'message-push-row-action--warning';
}

async function canEnableScenarioTask(row: PushTaskListItem): Promise<boolean> {
  if (!isEventDrivenRemind(row.remindType)) return true;
  try {
    const invalidReason = await validateExistingScenarioTask(row.id);
    if (!invalidReason) return true;
    ElMessage.error(invalidReason);
  } catch (error) {
    ElMessage.error(error instanceof Error ? error.message : '任务配置核验失败，请稍后重试');
  }
  return false;
}

// eslint-disable-next-line complexity -- 行操作含确认弹窗与多种分支
async function handleRowAction(action: RowActionKey, row: PushTaskListItem) {
  if (isLocalMockRow(row)) {
    ElMessage.warning('演示数据不支持停用 / 启用 / 删除');
    return;
  }
  // 仅挡连点；列表 silent 刷新时不要锁死启停/删除
  if (rowActionBusy.value) return;
  if (isExpiredOneShotDisplay(getRowDisplayStatus(row))) {
    ElMessage.warning('任务已过期，请复用新建');
    return;
  }
  if (action === 'enable' && isRepeatScheduleEnded(row)) {
    ElMessage.warning(
      '重复发送已结束，请勿再启用（现网可能忽略结束日继续发）；请复用新建并设置新的结束时间',
    );
    return;
  }

  if (action === 'disable') {
    const recurringSent = isRecurringSentTask(row);
    try {
      await ElMessageBox.confirm(
        recurringSent
          ? `确认停用「${row.title}」的后续发送吗？停用后需重新启用才会继续；停用期间错过的批次不会补发。`
          : `确认停用「${row.title}」吗？`,
        recurringSent ? '停用后续发送' : '停用任务',
        {
          type: 'warning',
          confirmButtonText: '停用',
          cancelButtonText: '取消',
        },
      );
    } catch {
      return;
    }
    rowActionBusy.value = true;
    try {
      const { data, error } = await updateCompanyMessageTaskStatus({ id: row.id, status: '停用' });
      if (error) {
        ElMessage.error(`停用失败：${error.message}`);
        return;
      }
      if (!isCrontabMutationSuccess(data)) {
        ElMessage.error(getCrontabMutationFailureMessage(data, '停用失败，请稍后重试'));
        return;
      }
      ElMessage.success('任务已停用');
      patchLocalTaskStatus(row.id, 'disabled');
      scheduleSilentListRefresh();
    } finally {
      rowActionBusy.value = false;
    }
    return;
  }

  if (action === 'enable') {
    rowActionBusy.value = true;
    try {
      if (!(await canEnableScenarioTask(row))) return;
    } finally {
      rowActionBusy.value = false;
    }
    const recurringDisabled =
      row.taskStatus === 'disabled' && row.repeatCycle && row.repeatCycle !== '不重复';
    // B/C 无「固定发送时间」启用风险；仅自定义时间走一次性守卫
    const enableConfirm = buildEnableTaskConfirm({
      title: row.title,
      repeatCycle: row.repeatCycle,
      fixedSendTime: row.fixedSendTime,
      sendTime: row.sendTime,
      readCount: (row.readCount ?? 0) || getImmediateSendEvidence(row.id),
      taskStatus: row.taskStatus,
      recurringDisabled,
      skipOneShotTimeGuard: Boolean(row.remindType && row.remindType !== 'custom_time'),
    });

    const sourceDto = allTaskDtos.value.find((item) => String(item.id) === String(row.id));
    const duplicateMatches = sourceDto
      ? findDuplicateActiveConfigs(
          allTaskDtos.value,
          buildTaskConfigFingerprintFromDto(sourceDto),
          { excludeId: row.id },
        )
      : [];

    try {
      if (enableConfirm.type === 'warning' && enableConfirm.title !== '启用任务') {
        await ElMessageBox.confirm(enableConfirm.message, enableConfirm.title, {
          type: enableConfirm.type,
          confirmButtonText: enableConfirm.confirmButtonText,
          cancelButtonText: '取消',
        });
      } else if (duplicateMatches.length) {
        await ElMessageBox.confirm(
          formatDuplicateConfigWarning(duplicateMatches, 'enable'),
          '配置完全相同',
          {
            type: 'warning',
            confirmButtonText: '仍要启用',
            cancelButtonText: '取消',
          },
        );
      } else {
        await ElMessageBox.confirm(enableConfirm.message, enableConfirm.title, {
          type: enableConfirm.type,
          confirmButtonText: enableConfirm.confirmButtonText,
          cancelButtonText: '取消',
        });
      }
    } catch {
      return;
    }
    rowActionBusy.value = true;
    try {
      // 确认弹窗停留期间字段可能再被删除，提交前再核一次。
      if (!(await canEnableScenarioTask(row))) return;
      const { data, error } = await updateCompanyMessageTaskStatus({ id: row.id, status: '启用' });
      if (error) {
        if (/crontab_update_failed/i.test(error.message)) {
          ElMessage.warning('定时任务更新结果待确认，请稍后核对任务及发送详情，暂勿重复启用');
          scheduleUncertainResultRecheck();
          return;
        }
        ElMessage.error(formatCompanyTaskEnableError(error.message));
        if (isCompanyTaskEnableValidationError(error.message)) scheduleSilentListRefresh();
        return;
      }
      if (!isCrontabMutationSuccess(data)) {
        const message = getCrontabMutationFailureMessage(data, '启用失败，请稍后重试');
        if (/crontab_update_failed/i.test(message)) {
          ElMessage.warning('定时任务更新结果待确认，请稍后核对任务及发送详情，暂勿重复启用');
          scheduleUncertainResultRecheck();
          return;
        }
        ElMessage.error(formatCompanyTaskEnableError(message));
        if (isCompanyTaskEnableValidationError(message)) scheduleSilentListRefresh();
        return;
      }
      ElMessage.success('任务已启用');
      patchLocalTaskStatus(row.id, 'pending');
      scheduleSilentListRefresh();
    } finally {
      rowActionBusy.value = false;
    }
    return;
  }

  if (action === 'delete') {
    const accepted = await confirmDelete({
      title: '删除任务',
      message: `确认删除「${row.title}」吗？删除后不可恢复。`,
    });
    if (!accepted) return;
    rowActionBusy.value = true;
    try {
      const { data, error } = await deleteCompanyMessageTask({ id: row.id });
      if (error) {
        ElMessage.error(`删除失败：${error.message}`);
        return;
      }
      if (!isCrontabMutationSuccess(data)) {
        ElMessage.error(getCrontabMutationFailureMessage(data, '删除失败'));
        return;
      }
      ElMessage.success('删除成功');
      removeLocalTask(row.id);
      scheduleSilentListRefresh();
    } finally {
      rowActionBusy.value = false;
    }
  }
}

function levelTagClass(level: PushLevel) {
  if (level === 'urgent') return 'message-push-tag--urgent';
  if (level === 'important') return 'message-push-tag--important';
  return 'message-push-tag--normal';
}

function getLevelLabel(level: PushLevel) {
  return LEVEL_LABELS[level];
}

function getConfirmMechanismLabel(mechanism: string) {
  if (mechanism === '二次确认') return '要求确认已读';
  return mechanism;
}

function getContentTypeLabel(contentType: PushContentType) {
  return CONTENT_TYPE_LABELS[contentType];
}

function getBusinessScenarioLabel(label?: string) {
  return label?.trim() ? label : '—';
}

function getTaskSendTime(row: PushTaskListItem) {
  return resolveTaskSendTimeDisplay(row);
}

/** 列表「提醒时间」：按 A/B/C 展示；A 重复任务展示规则，不单甩一个绝对时刻 */
function getTaskScheduleSummary(row: PushTaskListItem) {
  if (row.remindType === 'on_submit') return '新数据提交时';
  if (row.remindType === 'form_datetime') {
    const bits = [
      row.businessTimeSummary,
      row.repeatCycle && row.repeatCycle !== '不重复'
        ? formDatetimeRepeatLabel(row.repeatCycle)
        : '',
    ].filter(Boolean);
    return bits.join(' · ') || '—';
  }
  if (!row.remindType && row.remindTypeLabel === '未知类型') return '—';
  // A：分批/重复 → 「每天 09:00 · 下次 … · 至 …」；单次才显示固定时刻
  if (row.repeatCycle && row.repeatCycle !== '不重复') {
    const cycleLabel =
      row.remindType === 'form_datetime'
        ? formDatetimeRepeatLabel(row.repeatCycle)
        : row.repeatCycle;
    const timePart = row.repeatSendTime ? `${cycleLabel} ${row.repeatSendTime}` : cycleLabel;
    const next = resolveTaskSendTimeDisplay(row);
    const end = row.repeatEndDate || row.repeatEndWeek || row.repeatEndMonth || '';
    return [timePart, next ? `下次 ${next}` : '', end ? `至 ${end}` : '']
      .filter(Boolean)
      .join(' · ');
  }
  return getTaskSendTime(row) || '—';
}

function shouldShowSendTimePastHint(row: PushTaskListItem) {
  return row.remindType === 'custom_time';
}

function getRowIndex(index: number) {
  return (page.value - 1) * pageSize.value + index + 1;
}

onMounted(() => {
  prefetchOrgNameMaps();
  fetchList();
});
</script>

<template>
  <section class="message-push-page">
    <div class="message-push-page__toolbar">
      <div class="message-push-page__toolbar-main">
        <ElInput
          v-model="keyword"
          class="message-push-page__search"
          clearable
          :prefix-icon="Search"
          placeholder="搜索任务标题、编号、业务场景"
          @blur="handleSearch"
          @clear="handleSearch"
          @keyup.enter="handleSearch"
        />
        <ElSelect
          v-model="statusFilter"
          class="message-push-page__filter"
          placeholder="状态筛选"
          @change="handleSearch"
        >
          <ElOption
            v-for="opt in STATUS_OPTIONS"
            :key="opt.value"
            :label="opt.label"
            :value="opt.value"
          />
        </ElSelect>
        <ElButton
          class="message-push-page__toolbar-btn message-push-page__toolbar-btn--secondary"
          :icon="RefreshRight"
          @click="handleReset"
        >
          重置
        </ElButton>
      </div>

      <div class="message-push-page__toolbar-actions">
        <ElButton
          type="primary"
          class="message-push-page__toolbar-btn message-push-page__toolbar-btn--primary"
          :icon="Plus"
          @click="openCreateMessage"
        >
          新增发布通知
        </ElButton>

        <ColumnSetting
          v-model:visible="columnSettingOpen"
          v-model:border="draftShowTableBorder"
          v-model:items="draftColumnSettingItems"
          v-model:check-all="checkAllColumns"
          @show="onColumnSettingShow"
          @hide="onColumnSettingHide"
          @checked-change="(key, checked) => onColumnCheckedChange(key as RecordColumnKey, checked)"
          @fixed-change="(key, fixed) => onColumnFixedChange(key as RecordColumnKey, fixed)"
          @apply="handleApplyColumnSetting"
          @cancel="cancelColumnSetting"
        >
          <template #reference>
            <ElButton
              class="message-push-page__toolbar-btn message-push-page__toolbar-btn--secondary"
              :icon="Setting"
            >
              列表设置
            </ElButton>
          </template>
        </ColumnSetting>
      </div>
    </div>

    <ElAlert
      v-if="listLoadError"
      class="message-push-page__alert"
      :type="isCrontabTimeoutError(listLoadError) ? 'warning' : 'error'"
      :closable="false"
      show-icon
      :title="listLoadErrorTitle"
    >
      <template #default>
        <p>{{ listLoadErrorHint }}</p>
        <ElButton size="small" type="primary" :loading="loading" @click="fetchList">重试</ElButton>
      </template>
    </ElAlert>

    <div ref="tableWrapRef" class="list-table-surface">
      <ElTable
        :key="visibleColumnOrderKey"
        ref="tableRef"
        v-loading="loading"
        :data="tableData"
        :border="tableBorderEnabled"
        stripe
        fit
        :height="tableHeight"
        class="list-table"
        :class="{ 'list-table--borderless': !tableBorderEnabled }"
        header-row-class-name="list-table__header"
        :default-sort="{ prop: 'createdAt', order: 'descending' }"
        @sort-change="handleCreatedAtSortChange"
      >
        <ElTableColumn
          prop="createdAt"
          label="序号"
          width="90"
          align="center"
          header-align="center"
          fixed="left"
          sortable="custom"
          :sort-orders="['descending', 'ascending']"
        >
          <template #header>
            <ElTooltip content="按创建时间排序：↓ 最新优先，↑ 最早优先" placement="top">
              <span>序号</span>
            </ElTooltip>
          </template>
          <template #default="{ $index }">
            {{ getRowIndex($index) }}
          </template>
        </ElTableColumn>

        <template v-for="col in visibleColumnItems" :key="col.key">
          <ElTableColumn
            v-if="col.key === 'taskInfo'"
            label="任务名称"
            min-width="180"
            :fixed="resolveColumnFixed('taskInfo')"
            align="left"
            header-align="left"
          >
            <template #default="{ row }">
              <div class="message-push-task-cell">
                <p class="message-push-task-title">{{ row.title }}</p>
                <p class="message-push-task-meta">{{ row.taskNo }}</p>
              </div>
            </template>
          </ElTableColumn>

          <ElTableColumn
            v-else-if="col.key === 'contentType'"
            label="提醒类型"
            min-width="140"
            :fixed="resolveColumnFixed('contentType')"
            align="left"
            header-align="left"
          >
            <template #default="{ row }">
              {{ row.remindTypeLabel || getContentTypeLabel(row.contentType) }}
            </template>
          </ElTableColumn>

          <ElTableColumn
            v-else-if="col.key === 'businessScenario'"
            label="业务场景"
            min-width="160"
            :fixed="resolveColumnFixed('businessScenario')"
            align="left"
            header-align="left"
          >
            <template #default="{ row }">
              {{ getBusinessScenarioLabel(row.businessScenarioLabel) }}
            </template>
          </ElTableColumn>

          <ElTableColumn
            v-else-if="col.key === 'receiveScope'"
            label="接收范围"
            min-width="168"
            :fixed="resolveColumnFixed('receiveScope')"
            align="left"
            header-align="left"
            class-name="message-push-table-receive-scope-cell"
          >
            <template #default="{ row }">
              <div class="message-push-receive-scope-cell">
                <p class="message-push-receive-scope-cell__line">
                  <span class="message-push-receive-scope-cell__tag">固定</span>
                  <span
                    :title="row.fixedReceiveScopeSummary || row.receiveScopeSummary || '未配置'"
                  >
                    {{ row.fixedReceiveScopeSummary || row.receiveScopeSummary || '未配置' }}
                  </span>
                </p>
                <p
                  v-if="
                    row.dynamicReceiveScopeSummary && row.dynamicReceiveScopeSummary !== '未配置'
                  "
                  class="message-push-receive-scope-cell__line"
                >
                  <span class="message-push-receive-scope-cell__tag">动态</span>
                  <span :title="row.dynamicReceiveScopeSummary">
                    {{ row.dynamicReceiveScopeSummary }}
                  </span>
                </p>
              </div>
            </template>
          </ElTableColumn>

          <ElTableColumn
            v-else-if="col.key === 'level'"
            label="级别"
            prop="level"
            width="80"
            :fixed="resolveColumnFixed('level')"
            align="center"
            header-align="center"
          >
            <template #default="{ row }">
              <span class="message-push-tag" :class="levelTagClass(row.level)">
                {{ getLevelLabel(row.level) }}
              </span>
            </template>
          </ElTableColumn>

          <ElTableColumn
            v-else-if="col.key === 'repeatCycle'"
            label="重复规则"
            prop="repeatCycle"
            width="96"
            :fixed="resolveColumnFixed('repeatCycle')"
            align="center"
            header-align="center"
          />

          <ElTableColumn
            v-else-if="col.key === 'confirmMechanism'"
            label="确认机制"
            prop="confirmMechanism"
            min-width="120"
            :fixed="resolveColumnFixed('confirmMechanism')"
            align="center"
            header-align="center"
          >
            <template #default="{ row }">
              {{ getConfirmMechanismLabel(row.confirmMechanism) }}
            </template>
          </ElTableColumn>

          <ElTableColumn
            v-else-if="col.key === 'status'"
            label="状态"
            prop="taskStatus"
            min-width="120"
            :fixed="resolveColumnFixed('status')"
            align="center"
            header-align="center"
          >
            <template #default="{ row }">
              <div class="message-push-task-status">
                <span
                  class="message-push-task-status__label"
                  :class="getTaskStatusClass(row.taskStatus, row)"
                >
                  {{ getTaskStatusLabel(row.taskStatus, row) }}
                </span>
                <span v-if="getTaskStatusSubLabel(row)" class="message-push-task-status__sub">
                  {{ getTaskStatusSubLabel(row) }}
                </span>
              </div>
            </template>
          </ElTableColumn>

          <ElTableColumn
            v-else-if="col.key === 'sendTime'"
            label="提醒时间"
            prop="sendTime"
            min-width="180"
            :fixed="resolveColumnFixed('sendTime')"
            align="left"
            header-align="left"
            class-name="message-push-table-send-time-cell"
          >
            <template #default="{ row }">
              <div class="message-push-send-time-cell">
                <p class="message-push-task-meta">{{ getTaskScheduleSummary(row) }}</p>
                <SendTimePastHint
                  v-if="shouldShowSendTimePastHint(row)"
                  compact
                  :value="getTaskSendTime(row)"
                  :task-status="row.taskStatus"
                  :read-count="row.readCount"
                  :send-record-count="row.sendRecordCount"
                  :immediate-sent-count="getImmediateSendEvidence(row.id)"
                  :repeat-cycle="row.repeatCycle"
                  :repeat-send-time="row.repeatSendTime"
                  :repeat-weekday="row.repeatWeekday"
                  :repeat-month-day="row.repeatMonthDay"
                  :repeat-end-date="row.repeatEndDate"
                  :repeat-end-week="row.repeatEndWeek"
                  :repeat-end-month="row.repeatEndMonth"
                />
              </div>
            </template>
          </ElTableColumn>
        </template>

        <ElTableColumn
          label="操作"
          min-width="280"
          fixed="right"
          align="right"
          header-align="right"
          class-name="message-push-table-actions-cell"
        >
          <template #default="{ row }">
            <div class="message-push-row-actions">
              <div v-if="getRowActions(row).length" class="message-push-row-actions__primary">
                <ElButton
                  v-for="action in getRowActions(row)"
                  :key="action"
                  size="small"
                  class="message-push-row-action"
                  :class="getRowActionClass(action)"
                  :loading="rowActionBusy"
                  :disabled="rowActionBusy"
                  @click="handleRowAction(action, row)"
                >
                  {{ getRowActionLabel(action, row) }}
                </ElButton>
              </div>
              <span
                v-if="getRowActions(row).length"
                class="message-push-row-actions__divider"
                aria-hidden="true"
              />
              <ElButton
                size="small"
                class="message-push-row-action message-push-row-action--primary"
                title="基于当前配置新建一条"
                @click="openReuseMessage(row)"
              >
                复用
              </ElButton>
              <ElButton
                size="small"
                class="message-push-row-action message-push-row-action--detail"
                @click="openDetail(row)"
              >
                详情
              </ElButton>
            </div>
          </template>
        </ElTableColumn>
      </ElTable>
    </div>

    <section class="list-pager" aria-label="分页">
      <span class="list-pager__total">共 {{ total }} 条</span>
      <ElPagination
        v-model:current-page="page"
        v-model:page-size="pageSize"
        class="list-pager__control"
        :total="total"
        :page-sizes="[10, 20, 50, 100]"
        layout="sizes, prev, pager, next, jumper"
        background
        @current-change="refreshTableAndEnrichEvidence"
        @size-change="handleSearch"
      />
    </section>

    <PushMessageDetailDialog v-model="detailDialogVisible" :list-item="currentListItem" />

    <PushMessageAddDialog
      v-model="createMessageDialogVisible"
      :reuse-id="createMessageReuseId"
      @sent="handleCreateMessageSent"
    />
  </section>
</template>

<style scoped lang="scss">
@use '../styles.scss';
</style>
