<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import type {
  PlatformCustomerInfoDto,
  PlatformCustomerInfoHistoryItemDto,
  PlatformCustomerListItemDto,
  PlatformCustomerStatusLogDto,
} from '@/service/api/platform-customers';
import {
  extractPlatformCustomerErrorMessage,
  fetchPlatformCustomerInfo,
  fetchPlatformCustomerStatusLogs,
} from '@/service/api/platform-customers';
import { fetchOssFileAccessUrl } from '@/service/api/oss';
import StandardDialog from '@/components/common/standard-dialog.vue';

const props = defineProps<{
  item: PlatformCustomerListItemDto | null;
}>();

const visible = defineModel<boolean>({ required: true });

const loading = ref(false);
const data = ref<PlatformCustomerInfoDto | null>(null);
const licenseUrl = ref('');
const licenseLoading = ref(false);
const activeTab = ref('info');
const statusLogs = ref<PlatformCustomerStatusLogDto[]>([]);
const statusLogsLoading = ref(false);
const statusLogsLoaded = ref(false);

/** UI copy via unicode escapes to avoid source-file encoding corruption */
const UI = {
  title: '\u4F01\u4E1A\u4FE1\u606F',
  companyName: '\u4F01\u4E1A\u540D\u79F0',
  certStatus: '\u8BA4\u8BC1\u72B6\u6001',
  creditCode: '\u7EDF\u4E00\u4EE3\u7801',
  enterpriseType: '\u4F01\u4E1A\u7C7B\u578B',
  employeeCount: '\u4F01\u4E1A\u4EBA\u6570',
  legalPhone: '\u6CD5\u4EBA\u624B\u673A\u53F7',
  registerAddress: '\u6CE8\u518C\u5730\u5740',
  industry: '\u6240\u5C5E\u884C\u4E1A',
  businessScope: '\u7ECF\u8425\u8303\u56F4',
  license: '\u8425\u4E1A\u6267\u7167',
  licenseMissing: '-',
  licenseLoadFailed: '\u8425\u4E1A\u6267\u7167\u52A0\u8F7D\u5931\u8D25',
  historyEmptyTitle: '\u6682\u65E0\u4F01\u4E1A\u8BA4\u8BC1/\u53D8\u66F4\u5386\u53F2',
  historyEmptyDesc:
    '\u4F01\u4E1A\u9996\u6B21\u8BA4\u8BC1\u6216\u66F4\u65B0\u4F01\u4E1A\u4FE1\u606F\u540E\uFF0C\u4F1A\u5728\u8FD9\u91CC\u540C\u6B65\u663E\u793A\u3002',
  historyTitle: '\u8BA4\u8BC1/\u53D8\u66F4\u5386\u53F2',
  updateContent: '\u66F4\u65B0\u8BF4\u660E',
  noUpdateContent: '-',
  confirm: '\u786E\u5B9A',
  loadFailed: '\u52A0\u8F7D\u4F01\u4E1A\u4FE1\u606F\u5931\u8D25',
} as const;

function dash(value: unknown): string {
  if (value === null || value === undefined) return '-';
  const text = String(value).trim();
  return text === '' ? '-' : text;
}

function formatDateTime(value: string | null | undefined): string {
  if (!value) return '-';
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return value;
  const y = date.getFullYear();
  const m = String(date.getMonth() + 1).padStart(2, '0');
  const d = String(date.getDate()).padStart(2, '0');
  const hh = String(date.getHours()).padStart(2, '0');
  const mm = String(date.getMinutes()).padStart(2, '0');
  return `${y}-${m}-${d} ${hh}:${mm}`;
}

const companyName = computed(() => data.value?.company_name || props.item?.company_name || '-');

const certificationStatus = computed(
  () => data.value?.certification_status || props.item?.certification_status || '-',
);

const profile = computed(() => data.value?.profile ?? null);

const licenseFileId = computed(() => {
  const id = Number(profile.value?.license_file_id ?? 0);
  return Number.isFinite(id) && id > 0 ? id : 0;
});

const fields = computed(() => {
  const p = profile.value;
  return {
    companyName: dash(companyName.value),
    certStatus: dash(certificationStatus.value),
    creditCode: dash(p?.credit_code),
    enterpriseType: dash(p?.enterprise_type),
    employeeCount:
      p?.employee_count === null || p?.employee_count === undefined
        ? '-'
        : String(p.employee_count),
    legalPhone: dash(p?.legal_phone),
    registerAddress: dash(p?.register_address),
    industry: dash(p?.industry),
    businessScope: dash(p?.business_scope),
  };
});

const historyItems = computed(() => data.value?.history ?? []);

const hasHistory = computed(() => historyItems.value.length > 0);

function historyTitle(item: PlatformCustomerInfoHistoryItemDto) {
  const action = item.action_label || item.action || '-';
  const status = item.application_status_label || item.application_status || '';
  const time = formatDateTime(item.submitted_at || item.reviewed_at);
  return [action, status, time].filter((part) => part && part !== '-').join(' \u00B7 ');
}

function historyUpdateContent(item: PlatformCustomerInfoHistoryItemDto) {
  const text = item.update_content?.trim();
  return text || UI.noUpdateContent;
}

async function loadLicensePreview(fileId: number) {
  if (fileId <= 0) {
    licenseUrl.value = '';
    return;
  }
  licenseLoading.value = true;
  try {
    const url = await fetchOssFileAccessUrl(fileId);
    if (licenseFileId.value === fileId) {
      licenseUrl.value = url;
    }
  } catch {
    if (licenseFileId.value === fileId) {
      licenseUrl.value = '';
      ElMessage.warning(UI.licenseLoadFailed);
    }
  } finally {
    licenseLoading.value = false;
  }
}

function statusLogLabel(status: string) {
  if (status === 'active') return '\u6B63\u5E38';
  if (status === 'suspended') return '\u5DF2\u5173\u505C';
  if (status === 'cancelled') return '\u5DF2\u6CE8\u9500';
  return status;
}

function statusLogClass(status: string) {
  if (status === 'active') return 'sl-status--active';
  if (status === 'suspended') return 'sl-status--suspended';
  return '';
}

function statusLogActionLabel(log: PlatformCustomerStatusLogDto) {
  if (log.to_status === 'suspended') return '\u5173\u505C';
  if (log.to_status === 'active' && log.from_status === 'suspended') return '\u6062\u590D';
  return `${statusLogLabel(log.from_status)} \u2192 ${statusLogLabel(log.to_status)}`;
}

function statusLogReasonType(type: string | null) {
  if (type === 'violation') return '\u8FDD\u89C4\u5185\u5BB9';
  if (type === 'overdue') return '\u6B20\u8D39\u903E\u671F';
  if (type === 'other') return '\u5176\u4ED6\u539F\u56E0';
  return '';
}

async function loadStatusLogs() {
  if (!props.item || statusLogsLoaded.value) return;
  statusLogsLoading.value = true;
  try {
    statusLogs.value = await fetchPlatformCustomerStatusLogs(props.item.company_id);
    statusLogsLoaded.value = true;
  } catch (error) {
    ElMessage.error(extractPlatformCustomerErrorMessage(error));
  } finally {
    statusLogsLoading.value = false;
  }
}

watch(activeTab, (tab) => {
  if (tab === 'status-logs') {
    loadStatusLogs();
  }
});

async function loadInfo() {
  if (!props.item) {
    data.value = null;
    licenseUrl.value = '';
    return;
  }
  loading.value = true;
  licenseUrl.value = '';
  try {
    data.value = await fetchPlatformCustomerInfo(props.item.company_id);
    const fileId = Number(data.value.profile?.license_file_id ?? 0);
    if (fileId > 0) {
      await loadLicensePreview(fileId);
    }
  } catch (error) {
    data.value = null;
    ElMessage.error(extractPlatformCustomerErrorMessage(error) || UI.loadFailed);
  } finally {
    loading.value = false;
  }
}

watch(
  () => visible.value,
  (open) => {
    if (!open) return;
    data.value = null;
    activeTab.value = 'info';
    statusLogs.value = [];
    statusLogsLoaded.value = false;
    loadInfo();
  },
);
</script>

<template>
  <StandardDialog
    v-model="visible"
    width="720px"
    top="6vh"
    :show-fullscreen="false"
    class="customer-info-dialog"
  >
    <template #title>
      <div class="customer-dialog__title-wrap">
        <div class="customer-dialog__title">{{ UI.title }}</div>
        <div class="customer-dialog__subtitle">{{ companyName }}</div>
      </div>
    </template>

    <div class="customer-dialog__body info-body">
      <ElTabs v-model="activeTab" class="info-tabs">
        <ElTabPane label="企业信息" name="info">
          <div v-loading="loading" class="info-tab-content">
            <div class="info-grid">
              <div class="info-field">
                <div class="info-field__label">{{ UI.companyName }}</div>
                <div class="info-field__value">{{ fields.companyName }}</div>
              </div>
              <div class="info-field">
                <div class="info-field__label">{{ UI.certStatus }}</div>
                <div class="info-field__value">{{ fields.certStatus }}</div>
              </div>
              <div class="info-field">
                <div class="info-field__label">{{ UI.creditCode }}</div>
                <div class="info-field__value">{{ fields.creditCode }}</div>
              </div>
              <div class="info-field">
                <div class="info-field__label">{{ UI.enterpriseType }}</div>
                <div class="info-field__value">{{ fields.enterpriseType }}</div>
              </div>
              <div class="info-field">
                <div class="info-field__label">{{ UI.employeeCount }}</div>
                <div class="info-field__value">{{ fields.employeeCount }}</div>
              </div>
              <div class="info-field">
                <div class="info-field__label">{{ UI.legalPhone }}</div>
                <div class="info-field__value">{{ fields.legalPhone }}</div>
              </div>
              <div class="info-field info-field--full">
                <div class="info-field__label">{{ UI.registerAddress }}</div>
                <div class="info-field__value">{{ fields.registerAddress }}</div>
              </div>
              <div class="info-field info-field--full">
                <div class="info-field__label">{{ UI.industry }}</div>
                <div class="info-field__value">{{ fields.industry }}</div>
              </div>
              <div class="info-field info-field--full">
                <div class="info-field__label">{{ UI.businessScope }}</div>
                <div class="info-field__value">{{ fields.businessScope }}</div>
              </div>
              <div class="info-field info-field--full">
                <div class="info-field__label">{{ UI.license }}</div>
                <div v-loading="licenseLoading" class="info-field__license">
                  <ElImage
                    v-if="licenseUrl"
                    :src="licenseUrl"
                    :preview-src-list="[licenseUrl]"
                    fit="contain"
                    class="info-license-img"
                  />
                  <div v-else class="info-field__value">{{ UI.licenseMissing }}</div>
                </div>
              </div>
            </div>

            <div class="info-history">
              <template v-if="!hasHistory">
                <div class="info-history__empty-title">{{ UI.historyEmptyTitle }}</div>
                <div class="info-history__empty-desc">{{ UI.historyEmptyDesc }}</div>
              </template>
              <template v-else>
                <div class="info-history__title">{{ UI.historyTitle }}</div>
                <ul class="info-history__list">
                  <li
                    v-for="historyItem in historyItems"
                    :key="historyItem.id"
                    class="info-history__item"
                  >
                    <div class="info-history__item-meta">{{ historyTitle(historyItem) }}</div>
                    <div class="info-history__item-label">{{ UI.updateContent }}</div>
                    <div class="info-history__item-content">
                      {{ historyUpdateContent(historyItem) }}
                    </div>
                  </li>
                </ul>
              </template>
            </div>
          </div>
        </ElTabPane>

        <ElTabPane label="状态变更记录" name="status-logs">
          <div v-loading="statusLogsLoading" class="info-tab-content">
            <div v-if="!statusLogsLoading && !statusLogs.length" class="sl-empty">
              暂无状态变更记录
            </div>
            <div v-else class="sl-timeline">
              <div v-for="log in statusLogs" :key="log.id" class="sl-item">
                <div
                  class="sl-dot"
                  :class="log.to_status === 'suspended' ? 'sl-dot--suspend' : 'sl-dot--restore'"
                />
                <div class="sl-card">
                  <div class="sl-header">
                    <span
                      class="sl-action"
                      :class="
                        log.to_status === 'suspended' ? 'sl-action--suspend' : 'sl-action--restore'
                      "
                    >
                      {{ statusLogActionLabel(log) }}
                    </span>
                    <span class="sl-time">{{ formatDateTime(log.created_at) }}</span>
                  </div>
                  <div class="sl-change">
                    <span class="sl-badge" :class="statusLogClass(log.from_status)">
                      {{ statusLogLabel(log.from_status) }}
                    </span>
                    <span class="sl-arrow">&rarr;</span>
                    <span class="sl-badge" :class="statusLogClass(log.to_status)">
                      {{ statusLogLabel(log.to_status) }}
                    </span>
                  </div>
                  <div v-if="log.reason_type" class="sl-meta">
                    原因类型：{{ statusLogReasonType(log.reason_type) }}
                  </div>
                  <div v-if="log.reason" class="sl-meta">备注：{{ log.reason }}</div>
                  <div class="sl-meta">操作人：{{ log.operator_name || '-' }}</div>
                </div>
              </div>
            </div>
          </div>
        </ElTabPane>
      </ElTabs>
    </div>

    <template #footer>
      <div class="customer-dialog__footer">
        <button
          class="customer-dialog__btn customer-dialog__btn--primary"
          type="button"
          @click="visible = false"
        >
          {{ UI.confirm }}
        </button>
      </div>
    </template>
  </StandardDialog>
</template>

<style scoped lang="scss">
@use './customer-dialog.scss';

.info-body {
  display: flex;
  flex-direction: column;
  gap: 20px;
  max-height: min(62vh, 640px);
  overflow: auto;
  padding-right: 4px;
}

.info-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 14px 16px;
}

.info-field {
  display: flex;
  flex-direction: column;
  gap: 8px;
  min-width: 0;
  padding: 12px 14px;
  border-radius: 10px;
  background: #f5f7fb;
}

.info-field--full {
  grid-column: 1 / -1;
}

.info-field__label {
  font-size: 12px;
  font-weight: 600;
  color: #8a92a4;
  line-height: 1.3;
}

.info-field__value {
  font-size: 14px;
  font-weight: 600;
  color: #1f2937;
  line-height: 1.5;
  word-break: break-word;
  white-space: pre-wrap;
}

.info-field__license {
  min-height: 48px;
}

.info-license-img {
  width: 100%;
  max-width: 360px;
  max-height: 220px;
  border-radius: 8px;
  overflow: hidden;
  background: #fff;
  border: 1px solid #e8edf5;
}

.info-license-img :deep(img) {
  width: 100%;
  height: 100%;
  object-fit: contain;
}

.info-history {
  padding: 8px 2px 4px;
}

.info-history__empty-title,
.info-history__title {
  font-size: 15px;
  font-weight: 700;
  color: #1f2937;
  line-height: 1.4;
}

.info-history__empty-desc {
  margin-top: 8px;
  font-size: 13px;
  color: #8a92a4;
  line-height: 1.6;
}

.info-history__list {
  margin: 12px 0 0;
  padding: 0;
  list-style: none;
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.info-history__item {
  padding: 12px 14px;
  border-radius: 8px;
  background: #f5f7fb;
}

.info-history__item-meta {
  font-size: 13px;
  font-weight: 600;
  color: #4b5568;
  line-height: 1.5;
}

.info-history__item-label {
  margin-top: 10px;
  font-size: 12px;
  color: #8a92a4;
}

.info-history__item-content {
  margin-top: 6px;
  font-size: 13px;
  color: #1f2937;
  line-height: 1.5;
  word-break: break-word;
  white-space: pre-wrap;
}

.info-tabs :deep(.el-tabs__header) {
  margin-bottom: 0;
}

.info-tab-content {
  min-height: 200px;
  max-height: min(58vh, 580px);
  overflow: auto;
  padding: 16px 4px 0 0;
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

.sl-dot--suspend {
  background: #ef4444;
  box-shadow: 0 0 0 2px #fecaca;
}

.sl-dot--restore {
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

.sl-action--suspend {
  color: #dc2626;
}

.sl-action--restore {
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
</style>
