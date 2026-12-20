<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { ElMessage } from 'element-plus';
import {
  type PlatformContractDto,
  type PlatformContractPaymentStatus,
  type PlatformContractStatus,
  extractPlatformContractErrorMessage,
  fetchPlatformContractList,
  fetchPlatformContractSummary,
} from '@/service/api/platform-contracts';
import { fetchOssContractObjectUrl } from '@/service/api/oss';

defineOptions({ name: 'PlatformManageContractList' });

const router = useRouter();

/** UI copy via unicode escapes to avoid source-file encoding corruption */
const UI = {
  title: '\u5408\u540C\u6E05\u5355',
  subtitle:
    '\u96C6\u4E2D\u67E5\u770B\u6240\u6709\u5BA2\u6237\u5408\u540C\u3001\u4ED8\u6B3E\u72B6\u6001\u3001\u5408\u540C\u6709\u6548\u671F\u53CA\u51ED\u8BC1\u4FE1\u606F',
  searchPlaceholder: '\u641C\u7D22\u516C\u53F8 / \u5408\u540C\u7F16\u53F7 / \u5957\u9910',
  allContractStatus: '\u5168\u90E8\u5408\u540C\u72B6\u6001',
  allPaymentStatus: '\u5168\u90E8\u4ED8\u6B3E\u72B6\u6001',
  export: '\u5BFC\u51FA\u6E05\u5355',
  toCustomer: '\u5BA2\u6237\u7BA1\u7406',
  statRecords: '\u5408\u540C\u8BB0\u5F55',
  statActive: '\u751F\u6548\u5408\u540C',
  statTotalAmount: '\u5408\u540C\u603B\u989D',
  statPaidAmount: '\u5DF2\u4ED8\u91D1\u989D',
  unitCount: '\u6761',
  unitYuan: '\u5143',
  company: '\u516C\u53F8\u540D\u79F0',
  plan: '\u5957\u9910',
  contractNo: '\u5408\u540C\u7F16\u53F7',
  signedAt: '\u7B7E\u8BA2\u65E5\u671F',
  startAt: '\u5F00\u59CB\u65F6\u95F4',
  expireAt: '\u5230\u671F\u65F6\u95F4',
  contractStatus: '\u5408\u540C\u72B6\u6001',
  paymentStatus: '\u4ED8\u6B3E\u72B6\u6001',
  amount: '\u5408\u540C\u91D1\u989D',
  paidAmount: '\u5DF2\u4ED8\u91D1\u989D',
  payDate: '\u4ED8\u6B3E\u65E5\u671F',
  payMethod: '\u4ED8\u6B3E\u65B9\u5F0F',
  files: '\u5408\u540C/\u51ED\u8BC1',
  statusActive: '\u5408\u540C\u751F\u6548',
  statusDraft: '\u8349\u7A3F',
  statusExpired: '\u5DF2\u5230\u671F',
  payPaid: '\u5DF2\u4ED8\u6B3E',
  payUnpaid: '\u672A\u4ED8\u6B3E',
  payPartial: '\u90E8\u5206\u4ED8\u6B3E',
  empty: '\u6682\u65E0\u5408\u540C\u6570\u636E',
  exportComing: '\u5BFC\u51FA\u6E05\u5355\u529F\u80FD\u5F00\u53D1\u4E2D',
  exportEmpty: '\u6682\u65E0\u53EF\u5BFC\u51FA\u7684\u6570\u636E',
  exportFail: '\u5BFC\u51FA\u5931\u8D25\uFF0C\u8BF7\u91CD\u8BD5',
  exportDoing: '\u6B63\u5728\u5BFC\u51FA\u2026',
  fileName: '\u5408\u540C\u6E05\u5355',
  totalPrefix: '\u5171',
  totalSuffix: '\u6761',
  fileContract: '\u5408\u540C',
  fileVoucher: '\u51ED\u8BC1',
  fileMissing: '\u6682\u65E0\u6587\u4EF6',
} as const;

type ContractStatus = PlatformContractStatus;
type PaymentStatus = PlatformContractPaymentStatus;

interface ContractListItem {
  id: number;
  company_name: string;
  plan_name: string;
  contract_no: string;
  signed_at: string | null;
  started_at: string | null;
  expires_at: string | null;
  contract_status: ContractStatus;
  payment_status: PaymentStatus;
  contract_amount: number;
  paid_amount: number;
  payment_date: string | null;
  payment_method: string;
  contract_file_id: number | null;
  voucher_file_id: number | null;
}

const PAGE_SIZE = 10;
const loading = ref(false);
const page = ref(1);
const total = ref(0);
const keyword = ref('');
const contractStatusFilter = ref<'' | ContractStatus>('');
const paymentStatusFilter = ref<'' | PaymentStatus>('');
const rows = ref<ContractListItem[]>([]);
const stats = ref({
  records: 0,
  active: 0,
  totalAmount: 0,
  paidAmount: 0,
});

const previewVisible = ref(false);
const previewUrlList = ref<string[]>([]);
const previewLoading = ref(false);
const exporting = ref(false);

let filterTimer: ReturnType<typeof setTimeout> | null = null;
let suppressPageReload = false;

const totalLabel = computed(() => `${UI.totalPrefix} ${total.value} ${UI.totalSuffix}`);

function parseMoney(value: string | number | null | undefined): number {
  if (value === null || value === undefined || value === '') return 0;
  const n = typeof value === 'number' ? value : Number(value);
  return Number.isFinite(n) ? n : 0;
}

function asContractStatus(value: string | null | undefined): ContractStatus {
  if (value === 'active' || value === 'expired' || value === 'draft') return value;
  return 'draft';
}

function asPaymentStatus(value: string | null | undefined): PaymentStatus {
  if (value === 'paid' || value === 'partial' || value === 'unpaid') return value;
  return 'unpaid';
}

function toDateOnly(value: string | null | undefined) {
  if (!value) return null;
  return value.slice(0, 10);
}

function mapDto(dto: PlatformContractDto): ContractListItem {
  return {
    id: dto.id,
    company_name: dto.company_name || '-',
    plan_name: dto.plan_name || '-',
    contract_no: dto.contract_no || '-',
    signed_at: toDateOnly(dto.signed_at),
    started_at: toDateOnly(dto.started_at),
    expires_at: toDateOnly(dto.expires_at),
    contract_status: asContractStatus(dto.status),
    payment_status: asPaymentStatus(dto.payment_status),
    contract_amount: parseMoney(dto.contract_amount),
    paid_amount: parseMoney(dto.payment_amount),
    payment_date: toDateOnly(dto.payment_date),
    payment_method: dto.payment_method || '-',
    contract_file_id: dto.contract_file_id,
    voucher_file_id: dto.payment_voucher_file_id,
  };
}

function buildQuery() {
  return {
    keyword: keyword.value.trim() || undefined,
    status: contractStatusFilter.value || undefined,
    payment_status: paymentStatusFilter.value || undefined,
    page: page.value,
    limit: PAGE_SIZE,
  };
}

async function loadList() {
  loading.value = true;
  try {
    const result = await fetchPlatformContractList(buildQuery());
    rows.value = result.items.map(mapDto);
    total.value = result.total;
  } catch (error) {
    rows.value = [];
    total.value = 0;
    ElMessage.error(extractPlatformContractErrorMessage(error));
  } finally {
    loading.value = false;
  }
}

async function loadSummary() {
  try {
    const result = await fetchPlatformContractSummary({
      keyword: keyword.value.trim() || undefined,
      status: contractStatusFilter.value || undefined,
      payment_status: paymentStatusFilter.value || undefined,
    });
    stats.value = {
      records: result.records,
      active: result.active,
      totalAmount: parseMoney(result.total_amount),
      paidAmount: parseMoney(result.paid_amount),
    };
  } catch {
    stats.value = { records: 0, active: 0, totalAmount: 0, paidAmount: 0 };
  }
}

async function loadData() {
  await Promise.all([loadList(), loadSummary()]);
}

function formatDate(value: string | null) {
  return value || '-';
}

function formatAmount(value: number) {
  return value.toLocaleString('zh-CN');
}

function contractStatusLabel(status: ContractStatus) {
  if (status === 'active') return UI.statusActive;
  if (status === 'expired') return UI.statusExpired;
  return UI.statusDraft;
}

function contractStatusClass(status: ContractStatus) {
  if (status === 'active') return 'tag--success';
  if (status === 'expired') return 'tag--danger';
  return 'tag--neutral';
}

function paymentStatusLabel(status: PaymentStatus) {
  if (status === 'paid') return UI.payPaid;
  if (status === 'partial') return UI.payPartial;
  return UI.payUnpaid;
}

function paymentStatusClass(status: PaymentStatus) {
  if (status === 'paid') return 'tag--success';
  if (status === 'partial') return 'tag--warn';
  return 'tag--neutral';
}

function isImageUrl(url: string): boolean {
  return /\.(png|jpe?g|gif|webp|bmp|svg)(\?|#|$)/i.test(url);
}

function openableFileUrl(url: string) {
  return url.startsWith('blob:') ? url.split('#')[0] : url;
}

function revokePreviewUrls() {
  previewUrlList.value.forEach((url) => {
    if (url.startsWith('blob:')) URL.revokeObjectURL(url.split('#')[0]);
  });
}

async function previewFile(fileId: number | null) {
  if (!fileId || previewLoading.value) return;
  previewLoading.value = true;
  try {
    const url = await fetchOssContractObjectUrl(fileId);
    const openUrl = openableFileUrl(url);
    if (isImageUrl(url)) {
      revokePreviewUrls();
      previewUrlList.value = [openUrl];
      previewVisible.value = true;
    } else {
      window.open(openUrl, '_blank', 'noopener,noreferrer');
    }
  } catch (error) {
    ElMessage.error(extractPlatformContractErrorMessage(error));
  } finally {
    previewLoading.value = false;
  }
}

function closePreview() {
  previewVisible.value = false;
  revokePreviewUrls();
  previewUrlList.value = [];
}

function goCustomerManage() {
  router.push({ name: 'platform-manage_customer-manage' });
}

function buildFileCell(row: ContractListItem): string {
  const lines: string[] = [];
  if (row.contract_file_id) lines.push(UI.fileContract);
  if (row.voucher_file_id) lines.push(UI.fileVoucher);
  return lines.join('\n');
}

function csvCell(value: string | number | null | undefined): string {
  const text = value === null || value === undefined ? '' : String(value);
  if (/[",\r\n]/.test(text)) {
    return `"${text.replace(/"/g, '""')}"`;
  }
  return text;
}

function buildCsv(items: ContractListItem[], fileCells: Map<number, string>): string {
  const headers = [
    UI.company,
    UI.plan,
    UI.contractNo,
    UI.signedAt,
    UI.startAt,
    UI.expireAt,
    UI.contractStatus,
    UI.paymentStatus,
    UI.amount,
    UI.paidAmount,
    UI.payDate,
    UI.payMethod,
    UI.files,
  ];
  const lines = [headers.map(csvCell).join(',')];
  for (const row of items) {
    lines.push(
      [
        row.company_name,
        row.plan_name,
        row.contract_no,
        formatDate(row.signed_at),
        formatDate(row.started_at),
        formatDate(row.expires_at),
        contractStatusLabel(row.contract_status),
        paymentStatusLabel(row.payment_status),
        row.contract_amount,
        row.paid_amount,
        formatDate(row.payment_date),
        row.payment_method || '-',
        fileCells.get(row.id) || '-',
      ]
        .map(csvCell)
        .join(','),
    );
  }
  return lines.join('\r\n');
}

async function fetchAllForExport(): Promise<ContractListItem[]> {
  const EXPORT_LIMIT = 100;
  const MAX_PAGES = 1000;
  const exportQuery = (targetPage: number) => ({
    keyword: keyword.value.trim() || undefined,
    status: contractStatusFilter.value || undefined,
    payment_status: paymentStatusFilter.value || undefined,
    page: targetPage,
    limit: EXPORT_LIMIT,
  });

  const first = await fetchPlatformContractList(exportQuery(1));
  const firstList = first.items ?? [];
  const all: ContractListItem[] = firstList.map(mapDto);

  const totalCount = first.total ?? firstList.length;
  const totalPages = Math.min(Math.ceil(totalCount / EXPORT_LIMIT), MAX_PAGES);

  if (firstList.length > 0 && totalPages > 1) {
    const restPages: number[] = [];
    for (let p = 2; p <= totalPages; p += 1) restPages.push(p);
    const results = await Promise.all(
      restPages.map((p) => fetchPlatformContractList(exportQuery(p))),
    );
    for (const result of results) {
      all.push(...(result.items ?? []).map(mapDto));
    }
  }

  return all;
}

function downloadCsv(content: string, fileName: string) {
  const blob = new Blob([`\uFEFF${content}`], { type: 'text/csv;charset=utf-8;' });
  const url = URL.createObjectURL(blob);
  const link = document.createElement('a');
  link.href = url;
  link.download = fileName;
  document.body.appendChild(link);
  link.click();
  document.body.removeChild(link);
  URL.revokeObjectURL(url);
}

async function handleExport() {
  if (exporting.value) return;
  exporting.value = true;
  try {
    const items = await fetchAllForExport();
    if (!items.length) {
      ElMessage.info(UI.exportEmpty);
      return;
    }
    const fileEntries = items.map((row) => [row.id, buildFileCell(row)] as const);
    const fileCells = new Map<number, string>(fileEntries);
    const stamp = new Date()
      .toISOString()
      .slice(0, 19)
      .replace(/[-:T]/g, '')
      .replace(/(\d{8})(\d{6})/, '$1_$2');
    downloadCsv(buildCsv(items, fileCells), `${UI.fileName}_${stamp}.csv`);
  } catch (error) {
    ElMessage.error(extractPlatformContractErrorMessage(error) || UI.exportFail);
  } finally {
    exporting.value = false;
  }
}

function handleFilterChange() {
  suppressPageReload = true;
  page.value = 1;
  if (filterTimer) clearTimeout(filterTimer);
  filterTimer = setTimeout(() => {
    loadData().finally(() => {
      suppressPageReload = false;
    });
  }, 280);
}

function onPageChange() {
  if (suppressPageReload) return;
  loadList();
}

onMounted(() => {
  loadData();
});
</script>

<template>
  <div class="contract-list-page">
    <section class="panel">
      <div class="page-header">
        <div class="page-header__main">
          <h1 class="page-title">{{ UI.title }}</h1>
          <p class="page-subtitle">{{ UI.subtitle }}</p>
        </div>
      </div>

      <div class="toolbar">
        <div class="toolbar-filters">
          <input
            v-model="keyword"
            class="input"
            :placeholder="UI.searchPlaceholder"
            @input="handleFilterChange"
          />
          <select v-model="contractStatusFilter" class="select" @change="handleFilterChange">
            <option value="">{{ UI.allContractStatus }}</option>
            <option value="active">{{ UI.statusActive }}</option>
            <option value="draft">{{ UI.statusDraft }}</option>
            <option value="expired">{{ UI.statusExpired }}</option>
          </select>
          <select v-model="paymentStatusFilter" class="select" @change="handleFilterChange">
            <option value="">{{ UI.allPaymentStatus }}</option>
            <option value="paid">{{ UI.payPaid }}</option>
            <option value="partial">{{ UI.payPartial }}</option>
            <option value="unpaid">{{ UI.payUnpaid }}</option>
          </select>
        </div>
        <div class="toolbar-actions">
          <button class="btn" type="button" :disabled="exporting" @click="handleExport">
            {{ exporting ? UI.exportDoing : UI.export }}
          </button>
          <button class="btn primary" type="button" @click="goCustomerManage">
            {{ UI.toCustomer }}
          </button>
        </div>
      </div>

      <div class="stats">
        <div class="stat-card">
          <div class="stat-label">{{ UI.statRecords }}</div>
          <div class="stat-value">
            {{ stats.records }}
            <span class="stat-unit">{{ UI.unitCount }}</span>
          </div>
        </div>
        <div class="stat-card">
          <div class="stat-label">{{ UI.statActive }}</div>
          <div class="stat-value">
            {{ stats.active }}
            <span class="stat-unit">{{ UI.unitCount }}</span>
          </div>
        </div>
        <div class="stat-card">
          <div class="stat-label">{{ UI.statTotalAmount }}</div>
          <div class="stat-value">
            {{ formatAmount(stats.totalAmount) }}
            <span class="stat-unit">{{ UI.unitYuan }}</span>
          </div>
        </div>
        <div class="stat-card">
          <div class="stat-label">{{ UI.statPaidAmount }}</div>
          <div class="stat-value">
            {{ formatAmount(stats.paidAmount) }}
            <span class="stat-unit">{{ UI.unitYuan }}</span>
          </div>
        </div>
      </div>

      <div v-loading="loading" class="table-wrap">
        <table v-if="rows.length">
          <thead>
            <tr>
              <th>{{ UI.company }}</th>
              <th>{{ UI.plan }}</th>
              <th>{{ UI.contractNo }}</th>
              <th>{{ UI.signedAt }}</th>
              <th>{{ UI.startAt }}</th>
              <th>{{ UI.expireAt }}</th>
              <th>{{ UI.contractStatus }}</th>
              <th>{{ UI.paymentStatus }}</th>
              <th>{{ UI.amount }}</th>
              <th>{{ UI.paidAmount }}</th>
              <th>{{ UI.payDate }}</th>
              <th>{{ UI.payMethod }}</th>
              <th>{{ UI.files }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in rows" :key="row.id">
              <td>
                <span class="cell-ellipsis" :title="row.company_name">{{ row.company_name }}</span>
              </td>
              <td>
                <span class="cell-ellipsis" :title="row.plan_name">{{ row.plan_name }}</span>
              </td>
              <td>{{ row.contract_no }}</td>
              <td>{{ formatDate(row.signed_at) }}</td>
              <td>{{ formatDate(row.started_at) }}</td>
              <td>{{ formatDate(row.expires_at) }}</td>
              <td>
                <span class="tag" :class="contractStatusClass(row.contract_status)">
                  {{ contractStatusLabel(row.contract_status) }}
                </span>
              </td>
              <td>
                <span class="tag" :class="paymentStatusClass(row.payment_status)">
                  {{ paymentStatusLabel(row.payment_status) }}
                </span>
              </td>
              <td class="cell-num">{{ formatAmount(row.contract_amount) }}</td>
              <td class="cell-num">{{ formatAmount(row.paid_amount) }}</td>
              <td>{{ formatDate(row.payment_date) }}</td>
              <td>{{ row.payment_method || '-' }}</td>
              <td>
                <div class="file-links">
                  <a
                    v-if="row.contract_file_id"
                    class="file-link"
                    @click="previewFile(row.contract_file_id)"
                  >
                    {{ UI.fileContract }}
                  </a>
                  <a
                    v-if="row.voucher_file_id"
                    class="file-link"
                    @click="previewFile(row.voucher_file_id)"
                  >
                    {{ UI.fileVoucher }}
                  </a>
                  <span v-if="!row.contract_file_id && !row.voucher_file_id" class="cell-dash">
                    -
                  </span>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
        <div v-else-if="!loading" class="empty">{{ UI.empty }}</div>
      </div>

      <div class="pager">
        <span class="pager__total">{{ totalLabel }}</span>
        <ElPagination
          v-model:current-page="page"
          :page-size="PAGE_SIZE"
          :total="total"
          layout="prev, pager, next"
          background
          small
          @current-change="onPageChange"
        />
      </div>
    </section>

    <ElImageViewer
      v-if="previewVisible"
      :url-list="previewUrlList"
      hide-on-click-modal
      teleported
      @close="closePreview"
    />
  </div>
</template>

<style scoped>
.contract-list-page {
  --line: #e8edf5;
  --line-strong: #dfe5ef;
  --text: #2f3542;
  --muted: #8a92a4;
  --primary: rgb(var(--primary-color));
  --shadow: 0 1px 3px rgba(20, 30, 55, 0.05);
  min-height: 100%;
  color: var(--text);
}

.contract-list-page * {
  box-sizing: border-box;
}

.panel {
  background: #fff;
  border: 1px solid var(--line);
  border-radius: 6px;
  box-shadow: var(--shadow);
  overflow: hidden;
}

.page-header {
  padding: 18px 20px 12px;
  border-bottom: 1px solid var(--line);
}

.page-title {
  margin: 0;
  font-size: 20px;
  font-weight: 800;
  line-height: 1.3;
}

.page-subtitle {
  margin: 6px 0 0;
  color: var(--muted);
  font-size: 13px;
  line-height: 1.5;
}

.toolbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 14px 16px;
  border-bottom: 1px solid var(--line);
}

.toolbar-filters {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
  min-width: 0;
}

.toolbar-actions {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-shrink: 0;
}

.input,
.select {
  height: 34px;
  padding: 0 10px;
  border: 1px solid var(--line-strong);
  border-radius: 5px;
  outline: none;
  background: #fff;
  color: var(--text);
  font-size: 13px;
}

.input {
  width: 280px;
  max-width: 100%;
}

.select {
  min-width: 140px;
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
  white-space: nowrap;
}

.btn.primary {
  border-color: var(--primary);
  background: var(--primary);
  color: #fff;
}

.stats {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 12px;
  padding: 14px 16px;
  border-bottom: 1px solid var(--line);
  background: #fafbfd;
}

.stat-card {
  min-height: 78px;
  padding: 12px 14px;
  border: 1px solid var(--line);
  border-radius: 6px;
  background: #fff;
}

.stat-label {
  color: var(--muted);
  font-size: 12px;
  font-weight: 700;
}

.stat-value {
  margin-top: 8px;
  color: var(--text);
  font-size: 22px;
  font-weight: 800;
  line-height: 1.2;
}

.stat-unit {
  margin-left: 4px;
  color: #9aa3b5;
  font-size: 13px;
  font-weight: 600;
}

.table-wrap {
  min-height: 360px;
  overflow: auto;
}

table {
  width: max-content;
  min-width: 100%;
  border-collapse: collapse;
}

th,
td {
  padding: 12px 14px;
  border-bottom: 1px solid var(--line);
  text-align: left;
  font-size: 13px;
  vertical-align: middle;
  white-space: nowrap;
  background: #fff;
}

th {
  position: sticky;
  top: 0;
  z-index: 1;
  background: #f5f7fc;
  color: #657087;
  font-weight: 700;
}

tbody tr:hover td {
  background: #f5f8ff;
}

.cell-ellipsis {
  display: inline-block;
  max-width: 180px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  vertical-align: bottom;
}

.cell-num {
  font-variant-numeric: tabular-nums;
}

.file-links {
  display: inline-flex;
  align-items: center;
  gap: 8px;
}

.file-link {
  color: var(--el-color-primary, #409eff);
  cursor: pointer;
  white-space: nowrap;
}

.file-link:hover {
  text-decoration: underline;
}

.cell-dash {
  color: #909399;
}

.tag {
  display: inline-flex;
  align-items: center;
  height: 24px;
  padding: 0 10px;
  border-radius: 999px;
  font-size: 12px;
  font-weight: 700;
}

.tag--success {
  background: var(--el-color-success-light-9);
  color: var(--el-color-success);
}

.tag--warn {
  background: var(--el-color-warning-light-9);
  color: var(--el-color-warning);
}

.tag--danger {
  background: var(--el-color-danger-light-9);
  color: var(--el-color-danger);
}

.tag--neutral {
  background: #f3f5f9;
  color: #7b8498;
}

.empty {
  padding: 48px 16px;
  text-align: center;
  color: var(--muted);
  font-size: 14px;
}

.pager {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: 12px;
  padding: 12px 16px 16px;
}

.pager__total {
  font-size: 13px;
  color: #8a92a4;
}

@media (max-width: 1280px) {
  .stats {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }

  .toolbar {
    flex-direction: column;
    align-items: stretch;
  }
}
</style>
