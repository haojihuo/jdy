<script setup lang="ts">
import { computed, nextTick, onMounted, ref } from 'vue';
import { useResizeObserver } from '@vueuse/core';
import { ElMessage, ElMessageBox, type Sort, type TableInstance } from 'element-plus';
import { Plus, RefreshRight, Search, Setting } from '@element-plus/icons-vue';
import { type ColumnSettingItem, useColumnSetting } from '@/hooks/common/column-setting';
import { confirmDelete } from '@/hooks/common/confirm-delete';
import ColumnSetting from '@/components/common/column-setting.vue';
import {
  deleteMessageTask,
  fetchMessageTaskList,
  fetchSendRecordDetailByTask,
  formatCrontabUserFacingError,
  getCrontabMutationFailureMessage,
  isCrontabMutationSuccess,
  isCrontabTimeoutError,
  taskMessageToListItem,
  updateMessageTaskStatus,
} from '../../api';
import SendTimePastHint from '../../shared/send-time-past-hint.vue';
import {
  isExpiredOneShotDisplay,
  isOneShotAwaitingEvidence,
  resolveOneShotStatusDisplay,
} from '../../shared/one-shot-status';
import { buildEnableTaskConfirm } from '../../shared/enable-task-confirm';
import { getImmediateSendEvidence } from '../../shared/immediate-send-evidence';
import { enrichListSendRecordCounts } from '../../shared/enrich-list-send-evidence';
import { waitMinLoadingDuration } from '../../shared/list-loading';
import { resolvePlatformCompanyNameMap } from '../../shared/resolve-platform-company-names';
import { resolveTaskSendTimeDisplay } from '../../shared/send-time';
import { compareTasksByCreatedAtAsc, sortTasksNewestFirst } from '../../shared/task-created-at';
import {
  autoStopEndedRepeatTasks,
  isRepeatScheduleEnded,
} from '../../shared/stop-ended-repeat-tasks';
import PushMessageDetailDialog, {
  type PushTaskListItem,
  type PushTaskStatus,
} from './detail-dialog.vue';
import PushMessageAddDialog, { type PushLevel } from './add-dialog.vue';
import { matchesPushTaskKeyword } from './search-keyword';

defineOptions({ name: 'PushMessagePage' });

type RowActionKey = 'disable' | 'enable' | 'delete';

type RecordColumnKey =
  | 'taskInfo'
  | 'target'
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
  { label: '已发送', value: 'sent' },
  { label: '待发送', value: 'pending' },
  { label: '已停用', value: 'disabled' },
  { label: '已过期', value: 'expired' },
];

const TASK_STATUS_LABELS: Record<PushTaskStatus, string> = {
  sent: '已发送',
  sending: '发送中',
  pending: '待发送',
  disabled: '已停用',
  unknown: '状态未知',
};

const DEFAULT_COLUMN_SETTINGS: RecordColumnSetting[] = [
  { key: 'taskInfo', label: '任务名称', checked: true, fixed: false },
  { key: 'target', label: '推送对象', checked: true, fixed: false },
  { key: 'level', label: '级别', checked: true, fixed: false },
  { key: 'repeatCycle', label: '重复周期', checked: true, fixed: false },
  { key: 'confirmMechanism', label: '确认机制', checked: true, fixed: false },
  { key: 'status', label: '状态', checked: true, fixed: false },
  { key: 'sendTime', label: '发送时间', checked: true, fixed: false },
];

const LEVEL_LABELS = {
  normal: '普通',
  important: '重要',
  urgent: '紧急',
} as const;

const allTaskItems = ref<PushTaskListItem[]>([]);
const enterpriseSearchNamesByTaskId = ref(new Map<string, string>());

const loading = ref(false);
const rowActionBusy = ref(false);
let listFetchToken = 0;
const listLoadError = ref('');
const keyword = ref('');
const statusFilter = ref('');
/** 列表默认按创建时间（无则回退任务 id）最新优先；由「序号」列头切换 */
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

useResizeObserver(tableWrapRef, (entries) => {
  const entry = entries[0];
  if (!entry) return;
  const height = Math.floor(entry.contentRect.height);
  if (height > 0) tableHeight.value = height;
});

const filteredList = computed(() => {
  const kw = keyword.value.trim().toLowerCase();
  const list = allTaskItems.value.filter((item) => {
    if (
      !matchesPushTaskKeyword(
        item,
        enterpriseSearchNamesByTaskId.value.get(String(item.id)) || '',
        kw,
      )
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

function reportListLoadFailure(error: unknown, toastFallback: string) {
  listLoadError.value = error instanceof Error ? error.message : toastFallback;
  // 超时：页内横幅即可，避免再弹「消息服务…」打扰
  if (!isCrontabTimeoutError(error)) {
    ElMessage.error(formatCrontabUserFacingError(error, toastFallback));
  }
}

function preserveSendRecordCountsOnMapped(mapped: PushTaskListItem[]) {
  const prevById = new Map(allTaskItems.value.map((item) => [String(item.id), item]));
  for (const item of mapped) {
    const prev = prevById.get(String(item.id));
    if (prev && prev.sendRecordCount !== undefined) {
      item.sendRecordCount = prev.sendRecordCount;
    }
  }
}

function resolveTaskEnterpriseSearchNames(
  items: Array<Pick<PushTaskListItem, 'id' | 'enterpriseIds'>>,
  token: number,
) {
  enterpriseSearchNamesByTaskId.value = new Map();
  const ids = [
    ...new Set(
      items.flatMap((item) =>
        String(item.enterpriseIds || '')
          .split(',')
          .map((id) => id.trim()),
      ),
    ),
  ].filter((id) => /^\d+$/.test(id));
  if (!ids.length) return;

  resolvePlatformCompanyNameMap(ids)
    .then((nameById) => {
      if (token !== listFetchToken) return;
      const namesByTaskId = new Map<string, string>();
      for (const item of items) {
        const names = String(item.enterpriseIds || '')
          .split(',')
          .map((id) => nameById.get(id.trim()) || '')
          .filter(Boolean);
        if (names.length) namesByTaskId.set(String(item.id), names.join('、'));
      }
      enterpriseSearchNamesByTaskId.value = namesByTaskId;
      refreshTable();
    })
    .catch(() => undefined);
}

async function syncStopEndedPlatformRepeatTasks(items: PushTaskListItem[]) {
  const stopped = await autoStopEndedRepeatTasks({
    rows: items,
    stopTask: async (id) => {
      const { data, error } = await updateMessageTaskStatus({ id, status: '停用' });
      return !error && isCrontabMutationSuccess(data);
    },
    onStopped: (id) => patchLocalTaskStatus(id, 'disabled'),
  });
  if (stopped > 0) {
    ElMessage.info(`已自动停用 ${stopped} 条重复结束仍启用的任务，避免继续推送`);
  }
}

async function fetchList(options?: { silent?: boolean; skipEnrich?: boolean }) {
  const silent = Boolean(options?.silent);
  const skipEnrich = Boolean(options?.skipEnrich);
  listFetchToken += 1;
  const token = listFetchToken;
  const startedAt = Date.now();
  if (!silent) {
    loading.value = true;
    listLoadError.value = '';
  }
  try {
    const { data, error } = await fetchMessageTaskList();
    if (token !== listFetchToken) return;
    if (error) {
      reportListLoadFailure(error, '获取消息任务列表失败');
      return;
    }
    if (!data || !Array.isArray(data)) return;

    const mapped = data.map(taskMessageToListItem);
    // 轻量刷新跳过 enrich 时保留上次发送证据，避免过点一次性任务掉回「查询中」
    if (skipEnrich) preserveSendRecordCountsOnMapped(mapped);
    allTaskItems.value = [...mapped];
    resolveTaskEnterpriseSearchNames(mapped, token);
    listLoadError.value = '';
    refreshTable();
    if (!silent) {
      await waitMinLoadingDuration(startedAt);
      if (token !== listFetchToken) return;
      loading.value = false;
    }
    // 周期已结束但仍启用：自动停用（与企业端一致）
    syncStopEndedPlatformRepeatTasks(mapped).catch(() => undefined);
    if (!skipEnrich) {
      await enrichSendRecordCounts(mapped);
      if (token !== listFetchToken) return;
      allTaskItems.value = [...mapped];
      refreshTable();
    }
  } catch (error) {
    if (token !== listFetchToken) return;
    reportListLoadFailure(error, '获取消息任务列表失败');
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
  const pageIds = currentPageItems().map((item) => item.id);
  const needGlobalPastDue = statusFilter.value === 'expired' || statusFilter.value === 'sent';
  await enrichListSendRecordCounts(
    items,
    async (taskId) => {
      const res = await fetchSendRecordDetailByTask({ id: taskId });
      if (res.error) throw res.error;
      // 优先 total（若后端带回）；否则用本页 list 长度
      const totalCount = Number(res.data?.total);
      if (Number.isFinite(totalCount) && totalCount >= 0) return totalCount;
      return res.data?.list?.length ?? 0;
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

function patchLocalTaskStatus(rowId: string, taskStatus: PushTaskStatus) {
  const idx = allTaskItems.value.findIndex((item) => String(item.id) === String(rowId));
  if (idx < 0) return;
  allTaskItems.value[idx] = { ...allTaskItems.value[idx], taskStatus };
  refreshTable();
}

function removeLocalTask(rowId: string) {
  allTaskItems.value = allTaskItems.value.filter((item) => String(item.id) !== String(rowId));
  refreshTable();
}

function scheduleSilentListRefresh() {
  fetchList({ silent: true, skipEnrich: true }).catch(() => undefined);
}

const listLoadErrorTitle = computed(() => {
  if (isCrontabTimeoutError(listLoadError.value)) return '消息服务响应较慢';
  return '消息任务列表加载失败';
});

const listLoadErrorHint = computed(() => {
  if (isCrontabTimeoutError(listLoadError.value)) {
    return '多为临时超时，已自动重试；仍失败可点重试。若多次失败再联系管理员。';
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
  createMessageReuseId.value = row.id;
  createMessageDialogVisible.value = true;
}

function handleCreateMessageSent() {
  createMessageDialogVisible.value = false;
  fetchList();
}

async function openDetail(row: PushTaskListItem) {
  // 与企业端一致：详情弹窗自行拉任务详情 + 发送记录，列表页再请求会重复一次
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
    readCount: row.readCount,
    sendRecordCount: row.sendRecordCount,
    sendEvidenceError: row.sendEvidenceError,
    immediateSentCount: getImmediateSendEvidence(row.id),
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
  if (row.subStatus === 'pending_confirm') return '待确认';
  if (row.subStatus === 'recurring' && row.nextSendTime) {
    return `下次 ${row.nextSendTime}`;
  }
  return '';
}

function isRecurringSentTask(row: PushTaskListItem) {
  return row.taskStatus === 'sent' && row.subStatus === 'recurring';
}

function getRowActions(row: PushTaskListItem): RowActionKey[] {
  // 过点一次性、发送记录未查完：先别露启停，避免「停用」闪一下再消失
  if (
    isOneShotAwaitingEvidence({
      taskStatus: row.taskStatus,
      repeatCycle: row.repeatCycle,
      fixedSendTime: row.fixedSendTime,
      sendTime: row.sendTime,
      sendRecordCount: row.sendRecordCount,
      sendEvidenceError: row.sendEvidenceError,
      immediateSentCount: getImmediateSendEvidence(row.id),
    })
  ) {
    return [];
  }

  const display = getRowDisplayStatus(row);
  // 已过期：过点后不会再发，只留复用/详情（不跟后端仍「启用」露出停用）
  if (isExpiredOneShotDisplay(display)) return [];
  // 周期已结束但远端仍启用：必须能停用
  if (isRepeatScheduleEnded(row) && row.taskStatus !== 'disabled') {
    return ['disable'];
  }
  if (display.classSuffix === 'sent') {
    if (isRecurringSentTask(row)) return ['disable'];
    return [];
  }
  if (row.taskStatus === 'disabled') {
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

function getRowActionClass(action: RowActionKey) {
  if (action === 'delete') return 'message-push-row-action--danger';
  if (action === 'enable') return 'message-push-row-action--primary';
  return 'message-push-row-action--warning';
}

// eslint-disable-next-line complexity -- 行操作含确认弹窗与多种分支
async function handleRowAction(action: RowActionKey, row: PushTaskListItem) {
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
      const { data, error } = await updateMessageTaskStatus({ id: row.id, status: '停用' });
      if (error) {
        ElMessage.error(formatCrontabUserFacingError(error, '停用失败'));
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
    const recurringDisabled =
      row.taskStatus === 'disabled' && row.repeatCycle && row.repeatCycle !== '不重复';
    const enableConfirm = buildEnableTaskConfirm({
      title: row.title,
      repeatCycle: row.repeatCycle,
      fixedSendTime: row.fixedSendTime,
      sendTime: row.sendTime,
      readCount: (row.readCount ?? 0) || getImmediateSendEvidence(row.id),
      taskStatus: row.taskStatus,
      recurringDisabled,
    });

    try {
      await ElMessageBox.confirm(enableConfirm.message, enableConfirm.title, {
        type: enableConfirm.type,
        confirmButtonText: enableConfirm.confirmButtonText,
        cancelButtonText: '取消',
      });
    } catch {
      return;
    }
    rowActionBusy.value = true;
    try {
      const { data, error } = await updateMessageTaskStatus({ id: row.id, status: '启用' });
      if (error) {
        ElMessage.error(formatCrontabUserFacingError(error, '启用失败'));
        return;
      }
      if (!isCrontabMutationSuccess(data)) {
        ElMessage.error(getCrontabMutationFailureMessage(data, '启用失败，请稍后重试'));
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
      const { data, error } = await deleteMessageTask({ id: row.id });
      if (error) {
        ElMessage.error(formatCrontabUserFacingError(error, '删除失败'));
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

function getTaskSendTime(row: PushTaskListItem) {
  return resolveTaskSendTimeDisplay(row);
}

function getRowIndex(index: number) {
  return (page.value - 1) * pageSize.value + index + 1;
}

onMounted(fetchList);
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
          placeholder="搜索任务名称或接收企业"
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
          新增消息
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
        <ElButton size="small" type="primary" :loading="loading" @click="fetchList()">
          重试
        </ElButton>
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
            v-else-if="col.key === 'target'"
            label="推送对象"
            min-width="160"
            :fixed="resolveColumnFixed('target')"
            align="left"
            header-align="left"
          >
            <template #default="{ row }">
              <div class="message-push-task-cell">
                <p class="message-push-task-title">{{ row.enterprise }}</p>
                <p class="message-push-task-meta">{{ row.receiveRoles.join('、') }}</p>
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
            label="重复周期"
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
            label="发送时间"
            prop="sendTime"
            min-width="168"
            :fixed="resolveColumnFixed('sendTime')"
            align="left"
            header-align="left"
            class-name="message-push-table-send-time-cell"
          >
            <template #default="{ row }">
              <div class="message-push-send-time-cell">
                <p class="message-push-task-meta">{{ getTaskSendTime(row) || '—' }}</p>
                <SendTimePastHint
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
