<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import type {
  PlatformCustomerChangeLogDto,
  PlatformCustomerListItemDto,
  // PlatformCustomerStatusLogDto,
} from '@/service/api/platform-customers';
import {
  extractPlatformCustomerErrorMessage,
  fetchPlatformCustomerChangeLogs,
  // fetchPlatformCustomerStatusLogs,
} from '@/service/api/platform-customers';

const props = defineProps<{
  item: PlatformCustomerListItemDto | null;
}>();

const visible = defineModel<boolean>({ required: true });

// const activeTab = ref('subscription');
const loading = ref(false);
const logs = ref<PlatformCustomerChangeLogDto[]>([]);
const page = ref(1);
const pageSize = ref(10);
const total = ref(0);

// const statusLogs = ref<PlatformCustomerStatusLogDto[]>([]);
// const statusLogsLoading = ref(false);
// const statusLogsLoaded = ref(false);

// const SL = {
//   active: '\u6B63\u5E38',
//   suspended: '\u5DF2\u5173\u505C',
//   cancelled: '\u5DF2\u6CE8\u9500',
//   actionSuspend: '\u5173\u505C',
//   actionRestore: '\u6062\u590D',
//   violation: '\u8FDD\u89C4\u5185\u5BB9',
//   overdue: '\u6B20\u8D39\u903E\u671F',
//   other: '\u5176\u4ED6\u539F\u56E0',
//   reasonTypeLabel: '\u539F\u56E0\u7C7B\u578B\uFF1A',
//   remarkLabel: '\u5907\u6CE8\uFF1A',
//   operatorLabelText: '\u64CD\u4F5C\u4EBA\uFF1A',
//   empty: '\u6682\u65E0\u72B6\u6001\u53D8\u66F4\u8BB0\u5F55',
//   arrow: '\u2192',
// } as const;

const ACTION_META: Record<string, { label: string; type: string }> = {
  assign: { label: '\u5F00\u901A', type: 'success' },
  change: { label: '\u66F4\u6362\u5957\u9910', type: 'primary' },
  extend: { label: '\u5EF6\u957F', type: 'success' },
  shorten: { label: '\u7F29\u77ED', type: 'warning' },
  freeze: { label: '\u51BB\u7ED3', type: 'info' },
  unfreeze: { label: '\u89E3\u51BB', type: 'primary' },
  expire: { label: '\u8FC7\u671F', type: 'danger' },
  cancel: { label: '\u53D6\u6D88', type: 'danger' },
  migrate: { label: '\u8FC1\u79FB', type: 'info' },
};

const companyName = computed(() => props.item?.company_name || '-');

function actionLabel(action: string) {
  return ACTION_META[action]?.label ?? action;
}

function actionType(action: string) {
  return ACTION_META[action]?.type ?? 'info';
}

function formatDateTime(raw: string | null) {
  if (!raw) return '-';
  const date = new Date(raw);
  if (Number.isNaN(date.getTime())) return raw;
  const y = date.getFullYear();
  const m = String(date.getMonth() + 1).padStart(2, '0');
  const d = String(date.getDate()).padStart(2, '0');
  const hh = String(date.getHours()).padStart(2, '0');
  const mm = String(date.getMinutes()).padStart(2, '0');
  return `${y}-${m}-${d} ${hh}:${mm}`;
}

function formatDate(raw: string | null) {
  if (!raw) return '-';
  const date = new Date(raw);
  if (Number.isNaN(date.getTime())) return raw;
  const y = date.getFullYear();
  const m = String(date.getMonth() + 1).padStart(2, '0');
  const d = String(date.getDate()).padStart(2, '0');
  return `${y}-${m}-${d}`;
}

function planChange(row: PlatformCustomerChangeLogDto) {
  const fromName = (row.from_plan_name || '').trim();
  const toName = (row.to_plan_name || '').trim();
  const fromId = row.from_plan_id;
  const toId = row.to_plan_id;

  const fromLabel = fromName || (fromId !== null && fromId !== undefined ? `#${fromId}` : '');
  const toLabel = toName || (toId !== null && toId !== undefined ? `#${toId}` : '');

  if (!fromLabel && !toLabel) return '-';
  if (!fromLabel) return toLabel;
  if (!toLabel || fromLabel === toLabel) return toLabel || fromLabel;

  return `${fromLabel} -> ${toLabel}`;
}

function expiresChange(row: PlatformCustomerChangeLogDto) {
  const from = formatDate(row.from_expires_at);
  const to = formatDate(row.to_expires_at);
  if (from === to) return to;
  return `${from} -> ${to}`;
}

function statusChange(row: PlatformCustomerChangeLogDto) {
  const from = (row.from_status_label || '').trim() || (row.from_status || '').trim() || '-';
  const to = (row.to_status_label || '').trim() || (row.to_status || '').trim() || '-';
  if (from === to) return to;
  return `${from} -> ${to}`;
}

function operatorLabel(row: PlatformCustomerChangeLogDto) {
  const name = (row.operator_name || '').trim();
  if (name) return name;
  return row.operator_user_id ? `#${row.operator_user_id}` : '\u7CFB\u7EDF';
}

// function slStatusLabel(status: string) {
//   if (status === 'active') return SL.active;
//   if (status === 'suspended') return SL.suspended;
//   if (status === 'cancelled') return SL.cancelled;
//   return status;
// }

// function slStatusClass(status: string) {
//   if (status === 'active') return 'sl-status--active';
//   if (status === 'suspended') return 'sl-status--suspended';
//   return '';
// }

// function slActionLabel(log: PlatformCustomerStatusLogDto) {
//   if (log.to_status === 'suspended') return SL.actionSuspend;
//   if (log.to_status === 'active' && log.from_status === 'suspended') return SL.actionRestore;
//   return `${slStatusLabel(log.from_status)} ${SL.arrow} ${slStatusLabel(log.to_status)}`;
// }

// function slActionClass(log: PlatformCustomerStatusLogDto) {
//   if (log.to_status === 'suspended') return 'sl-action--suspend';
//   if (log.to_status === 'active') return 'sl-action--restore';
//   return '';
// }

// function slReasonType(type: string | null) {
//   if (type === 'violation') return SL.violation;
//   if (type === 'overdue') return SL.overdue;
//   if (type === 'other') return SL.other;
//   return '';
// }

// async function loadStatusLogs() {
//   if (!props.item || statusLogsLoaded.value) return;
//   statusLogsLoading.value = true;
//   try {
//     statusLogs.value = await fetchPlatformCustomerStatusLogs(props.item.company_id);
//     statusLogsLoaded.value = true;
//   } catch (error) {
//     ElMessage.error(extractPlatformCustomerErrorMessage(error));
//   } finally {
//     statusLogsLoading.value = false;
//   }
// }

// watch(activeTab, (tab) => {
//   if (tab === 'status') {
//     loadStatusLogs();
//   }
// });

async function loadLogs() {
  if (!props.item) return;
  loading.value = true;
  try {
    const res = await fetchPlatformCustomerChangeLogs(props.item.company_id, {
      page: page.value,
      limit: pageSize.value,
    });
    logs.value = Array.isArray(res.items) ? res.items : [];
    total.value = res.total ?? 0;
    page.value = res.page ?? page.value;
    pageSize.value = res.limit ?? pageSize.value;
  } catch (error) {
    ElMessage.error(extractPlatformCustomerErrorMessage(error));
  } finally {
    loading.value = false;
  }
}

function handlePageChange(next: number) {
  page.value = next;
  loadLogs();
}

function handleSizeChange(size: number) {
  pageSize.value = size;
  page.value = 1;
  loadLogs();
}

watch(
  () => visible.value,
  (open) => {
    if (!open) return;
    page.value = 1;
    logs.value = [];
    total.value = 0;
    loadLogs();
  },
);
</script>

<template>
  <ElDrawer v-model="visible" size="60%" :with-header="true" class="customer-change-log-drawer">
    <template #header>
      <div class="change-log__header">
        <span class="change-log__title">&#x64CD;&#x4F5C;&#x8BB0;&#x5F55;</span>
        <span class="change-log__company">{{ companyName }}</span>
      </div>
    </template>

    <div v-loading="loading" class="change-log__body">
      <ElTable :data="logs" size="default" border stripe>
        <ElTableColumn label="&#x65f6;&#x95f4;" min-width="150">
          <template #default="{ row }">{{ formatDateTime(row.created_at) }}</template>
        </ElTableColumn>
        <ElTableColumn label="&#x64cd;&#x4f5c;" width="110">
          <template #default="{ row }">
            <ElTag :type="actionType(row.action)" size="small" effect="light">
              {{ actionLabel(row.action) }}
            </ElTag>
          </template>
        </ElTableColumn>
        <ElTableColumn label="&#x5957;&#x9910;&#x53d8;&#x5316;" min-width="120">
          <template #default="{ row }">{{ planChange(row) }}</template>
        </ElTableColumn>
        <ElTableColumn label="&#x5230;&#x671f;&#x53d8;&#x5316;" min-width="180">
          <template #default="{ row }">{{ expiresChange(row) }}</template>
        </ElTableColumn>
        <ElTableColumn label="&#x72b6;&#x6001;&#x53d8;&#x5316;" min-width="140">
          <template #default="{ row }">{{ statusChange(row) }}</template>
        </ElTableColumn>
        <ElTableColumn label="&#x64cd;&#x4f5c;&#x4eba;" width="100">
          <template #default="{ row }">{{ operatorLabel(row) }}</template>
        </ElTableColumn>
        <ElTableColumn label="&#x5907;&#x6ce8;" min-width="160">
          <template #default="{ row }">{{ row.remark || '-' }}</template>
        </ElTableColumn>
        <template #empty>&#x6682;&#x65e0;&#x53d8;&#x66f4;&#x8bb0;&#x5f55;</template>
      </ElTable>

      <div class="change-log__pager">
        <ElPagination
          :current-page="page"
          :page-size="pageSize"
          :total="total"
          :page-sizes="[10, 20, 50]"
          layout="total, sizes, prev, pager, next"
          background
          @current-change="handlePageChange"
          @size-change="handleSizeChange"
        />
      </div>
    </div>

    <!-- 状态变更 Tab 暂时隐藏，启用时恢复 ElTabs 包裹即可 -->
  </ElDrawer>
</template>

<style scoped lang="scss">
.change-log__header {
  display: flex;
  align-items: baseline;
  gap: 12px;
  min-width: 0;
}

.change-log__title {
  font-size: 16px;
  font-weight: 700;
  color: #1f2937;
}

.change-log__company {
  font-size: 13px;
  color: #8a92a4;
  word-break: break-all;
}

.change-log__body {
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.change-log__pager {
  display: flex;
  justify-content: flex-end;
}

.change-log__tabs :deep(.el-tabs__header) {
  margin-bottom: 16px;
}

.sl-empty {
  padding: 48px 16px;
  text-align: center;
  color: #8a92a4;
  font-size: 14px;
}

.sl-timeline {
  padding-left: 16px;
}

.sl-item {
  position: relative;
  padding-left: 24px;
  padding-bottom: 20px;
}

.sl-item:not(:last-child)::before {
  content: '';
  position: absolute;
  left: 5px;
  top: 16px;
  bottom: 0;
  width: 2px;
  background: #e5e7eb;
}

.sl-dot {
  position: absolute;
  left: 0;
  top: 4px;
  width: 12px;
  height: 12px;
  border-radius: 50%;
  background: #d1d5db;
  border: 2px solid #fff;
  box-shadow: 0 0 0 2px #e5e7eb;
}

.sl-dot.sl-action--suspend {
  background: #ef4444;
  box-shadow: 0 0 0 2px #fecaca;
}

.sl-dot.sl-action--restore {
  background: #22c55e;
  box-shadow: 0 0 0 2px #bbf7d0;
}

.sl-card {
  background: #f9fafb;
  border: 1px solid #e5e7eb;
  border-radius: 8px;
  padding: 12px 14px;
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.sl-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.sl-action {
  font-size: 14px;
  font-weight: 700;
  color: #374151;
}

.sl-action.sl-action--suspend {
  color: #dc2626;
}

.sl-action.sl-action--restore {
  color: #16a34a;
}

.sl-time {
  font-size: 12px;
  color: #9ca3af;
  flex-shrink: 0;
}

.sl-change {
  display: flex;
  align-items: center;
  gap: 8px;
  margin: 2px 0;
}

.sl-badge {
  display: inline-flex;
  align-items: center;
  height: 22px;
  padding: 0 8px;
  border-radius: 11px;
  font-size: 12px;
  font-weight: 600;
  background: #f3f4f6;
  color: #6b7280;
}

.sl-badge.sl-status--active {
  background: #dcfce7;
  color: #16a34a;
}

.sl-badge.sl-status--suspended {
  background: #fee2e2;
  color: #dc2626;
}

.sl-arrow {
  color: #9ca3af;
}

.sl-meta {
  font-size: 13px;
  color: #6b7280;
  line-height: 1.5;
}

.sl-meta-label {
  color: #9ca3af;
}
</style>
