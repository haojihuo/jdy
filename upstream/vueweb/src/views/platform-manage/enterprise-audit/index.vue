<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import type {
  CompanyCertAuditItemDto,
  CompanyCertAuditTab,
} from '@/service/api/company-cert-audit';
import {
  approveCompanyCertApplication,
  extractCompanyCertAuditErrorMessage,
  fetchCompanyCertAuditDetail,
  fetchCompanyCertAuditList,
  rejectCompanyCertApplication,
} from '@/service/api/company-cert-audit';
import { fetchOssFileAccessUrl } from '@/service/api/oss';
import { useAuthStore } from '@/store/modules/auth';
import {
  CERT_AUDIT_PAUSED,
  CERT_PROFILE_DETAIL_FIELDS,
  buildCertReviewInfoDisplay,
  formatCertFieldValue,
  formatCertLicenseValue,
  getCertBeforeCompanyName,
  getCertBeforeValue,
  getCertFieldValue,
  hasCertCompanyNameChange,
  hasCertFieldChange,
} from '@/utils/company-cert-detail';
import StandardDialog from '@/components/common/standard-dialog.vue';

defineOptions({ name: 'PlatformManageEnterpriseAudit' });

const authStore = useAuthStore();

const AUDIT_PAUSED = CERT_AUDIT_PAUSED;

const tabs: { id: CompanyCertAuditTab; name: string }[] = [
  { id: 'pending', name: '待审核' },
  { id: 'approved', name: '已通过' },
  { id: 'rejected', name: '已驳回' },
  { id: 'all', name: '全部记录' },
];

/** 暂时只展示已通过；其余页签定义保留，恢复时改回 tabs 即可 */
const visibleTabs = computed(() => tabs.filter((tab) => tab.id === 'approved'));

const activeTab = ref<CompanyCertAuditTab>('approved');
const keyword = ref('');
const page = ref(1);
const pageSize = ref(10);
const total = ref(0);
const loading = ref(false);
const items = ref<CompanyCertAuditItemDto[]>([]);

const detailVisible = ref(false);
const detailLoading = ref(false);
const detailItem = ref<CompanyCertAuditItemDto | null>(null);
const detailLicenseUrl = ref('');

const rejectVisible = ref(false);
const rejectReason = ref('');
const rejectReasonError = ref('');
const rejectTargetId = ref<number | null>(null);
const rejectSubmitting = ref(false);

const rejectTargetItem = computed(() => {
  if (rejectTargetId.value === null) return null;
  return items.value.find((item) => item.id === rejectTargetId.value) ?? null;
});

const detailDialogTitle = computed(() =>
  detailItem.value ? `${detailItem.value.action_label}详情` : '认证详情',
);

const detailReviewInfo = computed(() => {
  if (!detailItem.value) return null;
  return buildCertReviewInfoDisplay(detailItem.value, formatDateTime);
});

function statusTagClass(label: string) {
  if (label === '已通过') return 'success';
  if (label === '已驳回') return 'reject';
  if (label === '待审核' || label === '变更待审核') return 'pending';
  return '';
}

function formatDateTime(value: string | null | undefined) {
  if (!value) return '-';
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return value;
  return date.toLocaleString('zh-CN', { hour12: false });
}

async function loadList() {
  loading.value = true;
  try {
    const kw = keyword.value.trim();
    const params = {
      tab: activeTab.value,
      keyword: kw || undefined,
      page: page.value,
      per_page: pageSize.value,
    };
    let res = await fetchCompanyCertAuditList(params);
    const maxPage = Math.max(1, Math.ceil(res.total / pageSize.value));
    if (res.total > 0 && res.items.length === 0 && page.value > 1) {
      page.value = maxPage;
      res = await fetchCompanyCertAuditList({ ...params, page: maxPage });
    }
    items.value = res.items;
    total.value = res.total;
  } catch (error) {
    ElMessage.error(extractCompanyCertAuditErrorMessage(error));
  } finally {
    loading.value = false;
  }
}

function handleSearch() {
  if (page.value !== 1) {
    page.value = 1;
    return;
  }
  loadList();
}

function handlePageSizeChange() {
  if (page.value !== 1) {
    page.value = 1;
    return;
  }
  loadList();
}

watch(page, () => {
  loadList();
});

async function openDetail(id: number) {
  detailVisible.value = true;
  detailLoading.value = true;
  detailItem.value = null;
  detailLicenseUrl.value = '';
  try {
    const detail = await fetchCompanyCertAuditDetail(id);
    detailItem.value = detail;
    if (detail.license_file_id) {
      loadDetailLicensePreview(detail.license_file_id);
    }
  } catch (error) {
    detailVisible.value = false;
    ElMessage.error(extractCompanyCertAuditErrorMessage(error));
  } finally {
    detailLoading.value = false;
  }
}

async function loadDetailLicensePreview(fileId: number) {
  try {
    const url = await fetchOssFileAccessUrl(fileId);
    if (detailItem.value?.license_file_id === fileId) {
      detailLicenseUrl.value = url;
    }
  } catch {
    // 预览地址获取失败时静默降级
  }
}

function openReject(id: number) {
  rejectTargetId.value = id;
  rejectReason.value = '';
  rejectReasonError.value = '';
  rejectVisible.value = true;
}

function handleRejectDialogClosed() {
  rejectTargetId.value = null;
  rejectReason.value = '';
  rejectReasonError.value = '';
}

function onRejectReasonInput() {
  if (rejectReasonError.value && rejectReason.value.trim()) {
    rejectReasonError.value = '';
  }
}

async function handleApprove(item: CompanyCertAuditItemDto) {
  try {
    await ElMessageBox.confirm('您确定通过吗？通过后企业信息将生效。', '审核通过', {
      type: 'warning',
      confirmButtonText: '通过',
      cancelButtonText: '取消',
    });
    await approveCompanyCertApplication(item.id);
    ElMessage.success('审核已通过，企业信息已生效。');
    if (item.company_id === Number(authStore.userInfo.companyId)) {
      await authStore.refreshCompanyCertMenu();
    }
    await loadList();
  } catch (error) {
    if (error === 'cancel' || error === 'close') return;
    ElMessage.error(extractCompanyCertAuditErrorMessage(error));
  }
}

async function confirmReject() {
  const reason = rejectReason.value.trim();
  if (!reason) {
    rejectReasonError.value = '请输入驳回原因';
    return;
  }
  rejectReasonError.value = '';
  if (rejectTargetId.value === null) return;

  try {
    await ElMessageBox.confirm('您确定驳回吗？驳回后将记录本次审核结果。', '确认驳回', {
      type: 'warning',
      confirmButtonText: '确认驳回',
      cancelButtonText: '取消',
    });
  } catch (error) {
    if (error === 'cancel' || error === 'close') return;
    ElMessage.error(extractCompanyCertAuditErrorMessage(error));
    return;
  }

  rejectSubmitting.value = true;
  const rejectCompanyId = rejectTargetItem.value?.company_id;
  try {
    await rejectCompanyCertApplication(rejectTargetId.value, reason);
    ElMessage.success('已驳回');
    rejectVisible.value = false;
    if (rejectCompanyId === Number(authStore.userInfo.companyId)) {
      await authStore.refreshCompanyCertMenu();
    }
    await loadList();
  } catch (error) {
    ElMessage.error(extractCompanyCertAuditErrorMessage(error));
  } finally {
    rejectSubmitting.value = false;
  }
}

watch(activeTab, () => {
  if (page.value !== 1) {
    page.value = 1;
    return;
  }
  loadList();
});

let keywordSearchTimer: ReturnType<typeof setTimeout> | null = null;
watch(keyword, () => {
  if (keywordSearchTimer) clearTimeout(keywordSearchTimer);
  keywordSearchTimer = setTimeout(() => {
    if (page.value !== 1) {
      page.value = 1;
      return;
    }
    loadList();
  }, 400);
});

onMounted(() => {
  loadList();
});
</script>

<template>
  <div class="audit-page">
    <div v-if="AUDIT_PAUSED" class="audit-paused-banner">
      认证审核功能已暂停：企业认证现由营业执照 OCR 识别自动完成，本页面仅用于查看历史记录。
    </div>

    <section class="panel">
      <div class="tabs">
        <button
          v-for="tab in visibleTabs"
          :key="tab.id"
          type="button"
          class="tab"
          :class="{ active: activeTab === tab.id }"
          @click="activeTab = tab.id"
        >
          {{ tab.name }}
        </button>
      </div>

      <div class="toolbar">
        <input
          v-model="keyword"
          class="input"
          placeholder="搜索企业名称 / 账号 / 统一代码"
          @keyup.enter="handleSearch"
        />
        <button class="btn primary" type="button" :disabled="loading" @click="handleSearch">
          刷新
        </button>
      </div>

      <div v-loading="loading" class="table-wrap">
        <table v-if="items.length">
          <thead>
            <tr>
              <th class="col-company">企业名称</th>
              <th class="col-account">提交账号</th>
              <th class="col-action">操作类型</th>
              <th class="col-source">提交方式</th>
              <th class="col-code">统一代码</th>
              <th class="col-time">提交时间</th>
              <th class="col-status">状态</th>
              <th class="col-ops">操作</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="item in items" :key="item.id">
              <td class="company">{{ item.company_name || '-' }}</td>
              <td>{{ item.applicant_account || '-' }}</td>
              <td>{{ item.action_label }}</td>
              <td>{{ item.source_label }}</td>
              <td>{{ item.credit_code || '-' }}</td>
              <td>{{ formatDateTime(item.submitted_at) }}</td>
              <td>
                <span class="tag" :class="statusTagClass(item.application_status_label)">
                  {{ item.application_status_label }}
                </span>
              </td>
              <td>
                <div class="actions">
                  <button class="btn" type="button" @click="openDetail(item.id)">查看</button>
                  <template v-if="!AUDIT_PAUSED && item.is_reviewable">
                    <button class="btn success" type="button" @click="handleApprove(item)">
                      通过
                    </button>
                    <button class="btn danger" type="button" @click="openReject(item.id)">
                      驳回
                    </button>
                  </template>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
        <div v-else class="empty">暂无认证审核数据</div>
      </div>

      <section class="audit-pager" aria-label="分页">
        <div class="audit-pagination">
          <span class="audit-pagination__total">共 {{ total }} 条</span>
          <ElPagination
            v-model:current-page="page"
            v-model:page-size="pageSize"
            :total="total"
            :page-sizes="[10, 20, 50, 100]"
            layout="sizes, prev, pager, next, jumper"
            background
            @size-change="handlePageSizeChange"
          />
        </div>
      </section>
    </section>

    <StandardDialog
      v-model="detailVisible"
      :title="detailDialogTitle"
      width="920px"
      class="enterprise-audit-detail-dialog"
    >
      <div v-loading="detailLoading" class="audit-dialog-surface audit-dialog-body">
        <div v-if="detailItem" class="detail-grid">
          <div class="detail-item">
            <div class="detail-label">企业名称</div>
            <div class="detail-value">
              {{ formatCertFieldValue(detailItem.company_name) }}
              <span v-if="hasCertCompanyNameChange(detailItem)" class="detail-before">
                变更前：{{
                  formatCertFieldValue(getCertBeforeCompanyName(detailItem.before_snapshot))
                }}
              </span>
            </div>
          </div>
          <div class="detail-item">
            <div class="detail-label">统一代码</div>
            <div class="detail-value">
              {{ formatCertFieldValue(detailItem.credit_code) }}
              <span
                v-if="hasCertFieldChange(detailItem, 'credit_code', detailItem.credit_code)"
                class="detail-before"
              >
                变更前：{{
                  formatCertFieldValue(
                    getCertBeforeValue(detailItem.before_snapshot, 'credit_code'),
                  )
                }}
              </span>
            </div>
          </div>
          <div class="detail-item">
            <div class="detail-label">提交账号</div>
            <div class="detail-value">{{ detailItem.applicant_account || '-' }}</div>
          </div>
          <div class="detail-item">
            <div class="detail-label">提交方式</div>
            <div class="detail-value">{{ detailItem.source_label }}</div>
          </div>
          <div class="detail-item">
            <div class="detail-label">当前状态</div>
            <div class="detail-value">
              <span class="tag" :class="statusTagClass(detailItem.application_status_label)">
                {{ detailItem.application_status_label }}
              </span>
            </div>
          </div>
          <div class="detail-item">
            <div class="detail-label">提交时间</div>
            <div class="detail-value">{{ formatDateTime(detailItem.submitted_at) }}</div>
          </div>
          <div class="detail-item wide">
            <div class="detail-label">更新内容</div>
            <div class="detail-value">
              {{ formatCertFieldValue(detailItem.update_content) }}
            </div>
          </div>
          <div class="detail-item wide">
            <div class="detail-label">营业执照</div>
            <div class="detail-value">
              <div v-if="detailItem.license_file_id" class="license-box">
                <div class="license-box-text">
                  {{ formatCertLicenseValue(detailItem.license_file_id) }}
                </div>
                <ElImage
                  v-if="detailLicenseUrl"
                  :src="detailLicenseUrl"
                  :preview-src-list="[detailLicenseUrl]"
                  :preview-teleported="true"
                  :z-index="10300"
                  fit="contain"
                  class="license-preview-img"
                />
              </div>
              <span v-else>-</span>
              <span
                v-if="hasCertFieldChange(detailItem, 'license_file_id', detailItem.license_file_id)"
                class="detail-before"
              >
                变更前：{{
                  formatCertLicenseValue(
                    getCertBeforeValue(detailItem.before_snapshot, 'license_file_id'),
                  )
                }}
              </span>
            </div>
          </div>
          <div
            v-for="field in CERT_PROFILE_DETAIL_FIELDS"
            :key="field.key"
            class="detail-item"
            :class="{ wide: field.wide }"
          >
            <div class="detail-label">{{ field.label }}</div>
            <div class="detail-value">
              {{ formatCertFieldValue(getCertFieldValue(detailItem, field.key)) }}
              <span
                v-if="
                  hasCertFieldChange(
                    detailItem,
                    field.key,
                    getCertFieldValue(detailItem, field.key),
                  )
                "
                class="detail-before"
              >
                变更前：{{
                  formatCertFieldValue(getCertBeforeValue(detailItem.before_snapshot, field.key))
                }}
              </span>
            </div>
          </div>
          <div class="detail-item wide detail-review-block">
            <div class="detail-label">审核信息</div>
            <div v-if="detailReviewInfo" class="detail-review-info">
              <div class="detail-review-row">
                <span class="detail-review-key">审核结果</span>
                <span
                  class="detail-review-result"
                  :class="detailReviewInfo.resultStatus || undefined"
                >
                  {{ detailReviewInfo.result }}
                </span>
              </div>
              <div class="detail-review-row">
                <span class="detail-review-key">审核人</span>
                <span class="detail-review-value">{{ detailReviewInfo.reviewer }}</span>
              </div>
              <div class="detail-review-row">
                <span class="detail-review-key">审核时间</span>
                <span class="detail-review-value">{{ detailReviewInfo.reviewedAt }}</span>
              </div>
              <div v-if="detailReviewInfo.rejectReason" class="detail-review-row">
                <span class="detail-review-key">驳回原因</span>
                <span class="detail-review-value detail-review-reason">
                  {{ detailReviewInfo.rejectReason }}
                </span>
              </div>
            </div>
            <div v-else class="detail-value">-</div>
          </div>
        </div>
      </div>
    </StandardDialog>

    <StandardDialog
      v-model="rejectVisible"
      title="驳回认证"
      width="640px"
      class="enterprise-audit-reject-dialog"
      @closed="handleRejectDialogClosed"
    >
      <div v-if="rejectTargetItem" class="audit-dialog-surface detail-grid">
        <div class="detail-item">
          <div class="detail-label">企业名称</div>
          <div class="detail-value">{{ rejectTargetItem.company_name || '-' }}</div>
        </div>
        <div class="detail-item">
          <div class="detail-label">操作类型</div>
          <div class="detail-value">{{ rejectTargetItem.action_label }}</div>
        </div>
        <div class="detail-item wide">
          <div class="detail-label">驳回原因</div>
          <div class="detail-value reject-field">
            <textarea
              v-model="rejectReason"
              class="reject-box"
              :class="{ 'is-error': rejectReasonError }"
              placeholder="请输入驳回原因"
              @input="onRejectReasonInput"
            />
            <p v-if="rejectReasonError" class="reject-error">{{ rejectReasonError }}</p>
          </div>
        </div>
      </div>

      <template #footer>
        <div class="audit-dialog-surface audit-dialog-footer">
          <button class="btn" type="button" @click="rejectVisible = false">取消</button>
          <button
            class="btn danger"
            type="button"
            :disabled="rejectSubmitting"
            @click="confirmReject"
          >
            {{ rejectSubmitting ? '提交中…' : '确认驳回' }}
          </button>
        </div>
      </template>
    </StandardDialog>
  </div>
</template>

<style scoped>
.audit-page {
  --line: #e8edf5;
  --line-strong: #dfe5ef;
  --text: #2f3542;
  --muted: #8a92a4;
  --primary: rgb(var(--primary-color));
  --primary-soft: rgb(var(--primary-50-color));
  --danger: rgb(var(--error-color));
  --shadow: 0 1px 3px rgba(20, 30, 55, 0.05);
  min-height: 100%;
  color: var(--text);
}

.audit-page * {
  box-sizing: border-box;
}

.audit-paused-banner {
  margin-bottom: 12px;
  padding: 12px 16px;
  border: 1px solid var(--el-color-warning-light-5);
  border-radius: 6px;
  background: var(--el-color-warning-light-9);
  color: var(--el-color-warning);
  font-size: 13px;
  font-weight: 700;
  line-height: 1.6;
}

.panel {
  background: #fff;
  border: 1px solid var(--line);
  border-radius: 6px;
  box-shadow: var(--shadow);
  overflow: hidden;
}

.tabs {
  height: 52px;
  padding: 0 18px;
  display: flex;
  align-items: flex-end;
  gap: 24px;
  border-bottom: 1px solid var(--line);
}

.tab {
  height: 51px;
  border: 0;
  background: transparent;
  color: #596275;
  cursor: pointer;
  font-size: 14px;
  font-weight: 700;
  position: relative;
}

.tab.active {
  color: var(--primary);
}

.tab.active::after {
  content: '';
  position: absolute;
  left: 0;
  right: 0;
  bottom: -1px;
  height: 3px;
  background: var(--primary);
}

.toolbar {
  min-height: 58px;
  padding: 12px 16px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  border-bottom: 1px solid var(--line);
}

.input {
  width: 320px;
  height: 34px;
  padding: 0 10px;
  border: 1px solid var(--line-strong);
  border-radius: 5px;
  outline: none;
}

.btn {
  height: 32px;
  padding: 0 12px;
  border: 1px solid var(--line-strong);
  border-radius: 5px;
  background: #fff;
  color: #596275;
  cursor: pointer;
  font-size: 13px;
  font-weight: 700;
}

.btn.primary {
  border-color: var(--primary);
  background: var(--primary);
  color: #fff;
}

.btn.success {
  border-color: var(--el-color-success-light-5);
  background: var(--el-color-success-light-9);
  color: var(--el-color-success);
}

.btn.danger {
  border-color: var(--el-color-danger-light-5);
  background: var(--el-color-danger-light-9);
  color: var(--el-color-danger);
}

.table-wrap {
  min-height: 420px;
  overflow: auto;
}

.audit-pager {
  margin-top: 12px;
  padding: 0 16px;
}

.audit-pagination {
  display: flex;
  width: 100%;
  height: 56px;
  flex-shrink: 0;
  align-items: center;
  justify-content: space-between;
}

.audit-pagination__total {
  font-size: 14px;
  color: #909399;
}

table {
  width: 100%;
  border-collapse: collapse;
  table-layout: fixed;
}

th,
td {
  height: 58px;
  padding: 0 12px;
  border-bottom: 1px solid var(--line);
  text-align: left;
  font-size: 13px;
}

th {
  position: sticky;
  top: 0;
  z-index: 2;
  background: #f5f7fc;
  color: #657087;
  font-weight: 700;
}

.col-company {
  width: 220px;
}
.col-account,
.col-action,
.col-source,
.col-status {
  width: 120px;
}
.col-code {
  width: 180px;
}
.col-time {
  width: 150px;
}
.col-ops {
  width: 220px;
}

.company {
  font-weight: 700;
}

.tag {
  display: inline-flex;
  align-items: center;
  height: 26px;
  padding: 0 10px;
  border-radius: 13px;
  font-size: 12px;
  font-weight: 700;
}

.tag.pending {
  background: var(--el-color-warning-light-9);
  color: var(--el-color-warning);
}

.tag.success {
  background: var(--el-color-success-light-9);
  color: var(--el-color-success);
}

.tag.reject {
  background: var(--el-color-danger-light-9);
  color: var(--el-color-danger);
}

.actions {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.empty {
  padding: 48px 16px;
  text-align: center;
  color: var(--muted);
  font-size: 14px;
}

.detail-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px;
}

.detail-item {
  min-height: 60px;
  padding: 10px 12px;
  border: 1px solid var(--line);
  border-radius: 6px;
  background: #fbfcff;
}

.detail-item.wide {
  grid-column: 1 / -1;
}

.detail-label {
  color: var(--muted);
  font-size: 12px;
  font-weight: 900;
}

.detail-value {
  margin-top: 6px;
  color: var(--text);
  font-size: 13px;
  line-height: 1.6;
  font-weight: 700;
  word-break: break-all;
}

.detail-before {
  display: block;
  margin-top: 4px;
  color: var(--muted);
  font-size: 12px;
  font-weight: 700;
}

.detail-value .tag {
  margin-top: 0;
}

.license-box {
  min-height: 72px;
  padding: 12px 14px;
  border: 1px dashed var(--line-strong);
  border-radius: 6px;
  background: #fff;
  color: #657087;
  font-weight: 700;
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.license-preview-img {
  width: 260px;
  max-width: 100%;
  height: 170px;
  border: 1px solid var(--line);
  border-radius: 6px;
  background: #f7f8fa;
  cursor: zoom-in;
}

.detail-review-info {
  margin-top: 8px;
  display: flex;
  flex-direction: column;
  gap: 10px;
  padding: 12px 14px;
  border-radius: 6px;
  background: #fff;
  border: 1px solid var(--line-strong);
}

.detail-review-row {
  display: grid;
  grid-template-columns: 72px 1fr;
  gap: 12px;
  align-items: center;
}

.detail-review-key {
  color: var(--muted);
  font-size: 12px;
  font-weight: 800;
}

.detail-review-value {
  color: var(--text);
  font-size: 13px;
  font-weight: 700;
  line-height: 1.6;
  word-break: break-all;
}

.detail-review-result {
  justify-self: start;
  display: inline-flex;
  align-items: center;
  height: 24px;
  padding: 0 10px;
  border-radius: 999px;
  font-size: 12px;
  font-weight: 900;
}

.detail-review-result.approved {
  background: var(--el-color-success-light-9);
  color: var(--el-color-success);
}

.detail-review-result.rejected {
  background: var(--el-color-danger-light-9);
  color: var(--el-color-danger);
}

.detail-review-reason {
  color: var(--el-color-danger);
}

.audit-dialog-surface {
  --line: #e8edf5;
  --line-strong: #dfe5ef;
  --text: #2f3542;
  --muted: #8a92a4;
  --primary: rgb(var(--primary-color));
}

.audit-dialog-footer {
  display: flex;
  justify-content: flex-end;
  gap: 10px;
  width: 100%;
}

.audit-dialog-footer .btn {
  height: 32px;
  padding: 0 12px;
  border: 1px solid var(--line-strong);
  border-radius: 5px;
  background: #fff;
  color: #596275;
  cursor: pointer;
  font-size: 13px;
  font-weight: 700;
  font-family: inherit;
}

.audit-dialog-footer .btn.danger {
  border-color: var(--el-color-danger-light-5);
  background: var(--el-color-danger-light-9);
  color: var(--el-color-danger);
}

.audit-dialog-footer .btn:disabled {
  opacity: 0.65;
  cursor: not-allowed;
}

.audit-dialog-body {
  min-height: 160px;
}

.reject-field {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.reject-box {
  width: 100%;
  min-height: 96px;
  padding: 10px 12px;
  border: 1px solid var(--line-strong);
  border-radius: 6px;
  resize: vertical;
  outline: none;
  font: inherit;
  font-weight: 700;
  color: var(--text);
  background: #fff;
}

.reject-box.is-error,
.reject-box.is-error:focus {
  border-color: var(--el-color-danger);
}

.reject-error {
  margin: 0;
  font-size: 12px;
  font-weight: 600;
  line-height: 1.4;
  color: var(--el-color-danger);
}
</style>
