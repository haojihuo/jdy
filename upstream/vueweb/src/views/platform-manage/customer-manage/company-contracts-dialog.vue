<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import {
  type PlatformContractDto,
  createCompanyContract,
  extractPlatformContractErrorMessage,
  fetchCompanyContractList,
  updateCompanyContract,
} from '@/service/api/platform-contracts';
import { contractNoLengthError } from '@/service/api/platform-contract-validation';
import type { PlatformCustomerListItemDto } from '@/service/api/platform-customers';
import StandardDialog from '@/components/common/standard-dialog.vue';
import { firstNegativeContractMoneyMessage } from './company-contract-money';
import {
  ContractPreviewRegistry,
  acceptContractPreviewWrite,
  contractPreviewUrls,
} from './company-contract-upload-session';
import CompanyContractFormPanel from './company-contract-form-panel.vue';
import type {
  CompanyContractFormModel,
  ContractFormMode,
  ContractStatus,
  PaymentStatus,
} from './company-contract-types';

const props = defineProps<{
  item: PlatformCustomerListItemDto | null;
}>();

const visible = defineModel<boolean>({ required: true });

const PAGE_SIZE = 10;

const canAddContract = computed(() => props.item?.charge_mode === 'paid');

/** UI copy via unicode escapes to avoid source-file encoding corruption */
const UI = {
  title: '\u5408\u540C\u7BA1\u7406',
  add: '\u65B0\u589E',
  cancel: '\u53D6\u6D88',
  save: '\u4FDD\u5B58\u5408\u540C',
  backList: '\u8FD4\u56DE\u5217\u8868',
  view: '\u67E5\u770B',
  edit: '\u7F16\u8F91',
  company: '\u516C\u53F8\u540D\u79F0',
  plan: '\u5957\u9910',
  changedAt: '\u66F4\u6362\u5957\u9910\u65F6\u95F4',
  startAt: '\u5F00\u59CB\u65F6\u95F4',
  expireAt: '\u5230\u671F\u65F6\u95F4',
  status: '\u5408\u540C\u72B6\u6001',
  paymentStatus: '\u4ED8\u6B3E\u72B6\u6001',
  amount: '\u5408\u540C\u91D1\u989D',
  payMethod: '\u4ED8\u6B3E\u65B9\u5F0F',
  payAmount: '\u4ED8\u6B3E\u91D1\u989D',
  payDate: '\u4ED8\u6B3E\u65E5\u671F',
  voucher: '\u4ED8\u6B3E\u51ED\u8BC1',
  hasVoucher: '\u6709\u51ED\u8BC1',
  ops: '\u64CD\u4F5C',
  statusActive: '\u5408\u540C\u751F\u6548',
  statusDraft: '\u8349\u7A3F',
  statusExpired: '\u5DF2\u5230\u671F',
  payPaid: '\u5DF2\u4ED8\u6B3E',
  payUnpaid: '\u672A\u4ED8\u6B3E',
  payPartial: '\u90E8\u5206\u4ED8\u6B3E',
  payOffline: '\u7EBF\u4E0B\u8F6C\u8D26',
  noVoucher: '\u65E0\u51ED\u8BC1',
  empty: '\u6682\u65E0\u5408\u540C',
  totalPrefix: '\u5171',
  totalSuffix: '\u6761',
  paidPlan: '\u6536\u8D39\u5957\u9910',
  freePlan: '\u514D\u8D39\u5957\u9910',
  hint:
    '\u4EC5\u6536\u8D39\u5957\u9910\u5BA2\u6237\u53EF\u624B\u5DE5\u65B0\u589E\u5408\u540C\uFF1B' +
    '\u66F4\u6362\u4E3A\u6536\u8D39\u5957\u9910\u65F6\u4F1A\u81EA\u52A8\u751F\u6210\u5408\u540C\u8BB0\u5F55\u3002' +
    '\u5408\u540C\u5F00\u59CB/\u5230\u671F\u65F6\u95F4\u4E0E\u5F53\u524D\u8BA2\u9605\u671F\u95F4\u5BF9\u9F50\u3002',
  saveOk: '\u5408\u540C\u5DF2\u4FDD\u5B58',
  tableAria: '\u5408\u540C\u5217\u8868',
  missingCompany: '\u672A\u9009\u4E2D\u5BA2\u6237',
  paidOnlyAdd: '\u4EC5\u6536\u8D39\u5957\u9910\u5BA2\u6237\u53EF\u65B0\u589E\u5408\u540C',
  uploadBusy: '\u9644\u4EF6\u6B63\u5728\u4E0A\u4F20\uFF0C\u8BF7\u7A0D\u5019',
} as const;

type Panel = 'list' | 'form';

interface ContractRow extends CompanyContractFormModel {
  id: number;
}

const loading = ref(false);
const saving = ref(false);
const attachmentsUploading = ref(false);
const previews = new ContractPreviewRegistry();
const page = ref(1);
const total = ref(0);
const rows = ref<ContractRow[]>([]);
const panel = ref<Panel>('list');
const formMode = ref<ContractFormMode>('add');
const formModel = ref<CompanyContractFormModel>(createEmptyModel());
const formKey = ref(0);
let suppressPageReload = false;
let alive = true;
let sessionEpoch = 0;
let loadEpoch = 0;

const subtitle = computed(() => {
  const name = props.item?.company_name?.trim() || '-';
  let nature = '';
  if (props.item?.charge_mode === 'paid') nature = UI.paidPlan;
  else if (props.item?.charge_mode === 'free') nature = UI.freePlan;
  else nature = props.item?.plan_name || '';
  return nature ? `${name} \u00B7 ${nature}` : name;
});

const companyId = computed(() => props.item?.company_id ?? 0);

function currentSession() {
  const epoch = sessionEpoch;
  const id = companyId.value;
  return () => alive && visible.value && epoch === sessionEpoch && id === companyId.value;
}

const totalLabel = computed(() => `${UI.totalPrefix} ${total.value} ${UI.totalSuffix}`);

const showSave = computed(() => panel.value === 'form' && formMode.value !== 'view');

function createEmptyModel(): CompanyContractFormModel {
  return {
    id: null,
    company_name: '',
    plan_name: '',
    contract_no: '',
    status: 'draft',
    payment_status: 'unpaid',
    contract_amount: null,
    plan_changed_at: null,
    started_at: null,
    expires_at: null,
    signed_at: null,
    planned_payment_at: null,
    contract_file_id: null,
    contract_file_url: null,
    payment_method: null,
    payment_date: null,
    payment_amount: null,
    payment_voucher_file_id: null,
    payment_voucher_url: null,
    remark: '',
  };
}

function toDateOnly(value: string | null | undefined) {
  if (!value) return null;
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return value.slice(0, 10);
  const y = date.getFullYear();
  const m = String(date.getMonth() + 1).padStart(2, '0');
  const d = String(date.getDate()).padStart(2, '0');
  return `${y}-${m}-${d}`;
}

function formatDate(value: string | null | undefined) {
  return toDateOnly(value) || '-';
}

function formatAmount(value: number | null | undefined) {
  if (value === null || value === undefined) return '-';
  return value.toLocaleString('zh-CN');
}

function parseMoney(value: string | number | null | undefined): number | null {
  if (value === null || value === undefined || value === '') return null;
  const n = typeof value === 'number' ? value : Number(value);
  return Number.isFinite(n) ? n : null;
}

function asContractStatus(value: string | null | undefined): ContractStatus {
  if (value === 'active' || value === 'expired' || value === 'draft') return value;
  return 'draft';
}

function asPaymentStatus(value: string | null | undefined): PaymentStatus {
  if (value === 'paid' || value === 'partial' || value === 'unpaid') return value;
  return 'unpaid';
}

function statusLabel(status: ContractStatus) {
  if (status === 'active') return UI.statusActive;
  if (status === 'expired') return UI.statusExpired;
  return UI.statusDraft;
}

function statusClass(status: ContractStatus) {
  if (status === 'active') return 'tag--success';
  if (status === 'expired') return 'tag--danger';
  return 'tag--neutral';
}

function paymentStatusLabel(status: PaymentStatus | null) {
  if (status === 'paid') return UI.payPaid;
  if (status === 'partial') return UI.payPartial;
  if (status === 'unpaid') return UI.payUnpaid;
  return '-';
}

function paymentStatusClass(status: PaymentStatus | null) {
  if (status === 'paid') return 'tag--success';
  if (status === 'partial') return 'tag--warn';
  if (status === 'unpaid') return 'tag--neutral';
  return '';
}

function dtoToRow(dto: PlatformContractDto): ContractRow {
  return {
    id: dto.id,
    company_name: dto.company_name || props.item?.company_name || '-',
    plan_name: dto.plan_name || '',
    contract_no: dto.contract_no || '',
    status: asContractStatus(dto.status),
    payment_status: asPaymentStatus(dto.payment_status),
    contract_amount: parseMoney(dto.contract_amount),
    plan_changed_at: toDateOnly(dto.plan_changed_at),
    started_at: toDateOnly(dto.started_at),
    expires_at: toDateOnly(dto.expires_at),
    signed_at: toDateOnly(dto.signed_at),
    planned_payment_at: toDateOnly(dto.planned_payment_at),
    contract_file_id: dto.contract_file_id,
    contract_file_url: null,
    payment_method: dto.payment_method,
    payment_date: toDateOnly(dto.payment_date),
    payment_amount: parseMoney(dto.payment_amount),
    payment_voucher_file_id: dto.payment_voucher_file_id,
    payment_voucher_url: null,
    remark: dto.remark || '',
  };
}

function retainListedPreviews(extra: Array<string | null | undefined> = []) {
  previews.retainOnly([...contractPreviewUrls(rows.value), ...extra]);
}

function releaseAllPreviews() {
  previews.retainOnly([]);
  for (const row of rows.value) {
    row.contract_file_url = null;
    row.payment_voucher_url = null;
  }
  formModel.value = {
    ...formModel.value,
    contract_file_url: null,
    payment_voucher_url: null,
  };
}

function buildUpsertPayload(model: CompanyContractFormModel) {
  return {
    plan_id: props.item?.plan_id ?? null,
    plan_name: model.plan_name || props.item?.plan_name || props.item?.plan_code || null,
    contract_no: model.contract_no?.trim() || null,
    status: model.status,
    payment_status: model.payment_status,
    contract_amount: model.contract_amount,
    payment_amount: model.payment_amount,
    plan_changed_at: model.plan_changed_at,
    started_at: model.started_at,
    expires_at: model.expires_at,
    signed_at: model.signed_at,
    planned_payment_at: model.planned_payment_at,
    payment_date: model.payment_date,
    payment_method: model.payment_method,
    contract_file_id: model.contract_file_id,
    payment_voucher_file_id: model.payment_voucher_file_id,
    remark: model.remark?.trim() || null,
  };
}

async function loadContracts() {
  const sessionCurrent = currentSession();
  loadEpoch += 1;
  const epoch = loadEpoch;
  const isCurrent = () => sessionCurrent() && epoch === loadEpoch;
  if (!companyId.value) {
    rows.value = [];
    total.value = 0;
    releaseAllPreviews();
    return;
  }

  loading.value = true;
  try {
    const result = await fetchCompanyContractList(companyId.value, {
      page: page.value,
      limit: PAGE_SIZE,
    });
    if (!isCurrent()) return;
    const mapped = result.items.map((item) => dtoToRow(item));
    rows.value = mapped;
    total.value = result.total;
    panel.value = 'list';
    previews.retainOnly(contractPreviewUrls(mapped));
  } catch (error) {
    if (!isCurrent()) return;
    const keep = panel.value === 'form' ? contractPreviewUrls([formModel.value]) : [];
    rows.value = [];
    total.value = 0;
    previews.retainOnly(keep);
    ElMessage.error(extractPlatformContractErrorMessage(error));
  } finally {
    if (isCurrent()) {
      loading.value = false;
      suppressPageReload = false;
    }
  }
}

function openForm(mode: ContractFormMode, row?: ContractRow) {
  formMode.value = mode;
  if (mode === 'add') {
    const started = toDateOnly(props.item?.started_at);
    const expires = toDateOnly(props.item?.expires_at);
    formModel.value = {
      ...createEmptyModel(),
      company_name: props.item?.company_name || '',
      plan_name: props.item?.plan_name || props.item?.plan_code || '',
      status: 'active',
      payment_status: 'unpaid',
      plan_changed_at: started,
      started_at: started,
      expires_at: expires,
      signed_at: started,
      planned_payment_at: started,
      payment_method: UI.payOffline,
    };
  } else if (row) {
    formModel.value = { ...row };
  }
  formKey.value += 1;
  panel.value = 'form';
  previews.retainOnly([
    ...contractPreviewUrls(rows.value),
    ...contractPreviewUrls([formModel.value]),
  ]);
}

function backToList() {
  attachmentsUploading.value = false;
  panel.value = 'list';
  retainListedPreviews();
}

function handleAdd() {
  if (!canAddContract.value) {
    ElMessage.warning(UI.paidOnlyAdd);
    return;
  }
  openForm('add');
}

function handleView(row: ContractRow) {
  openForm('view', row);
}

function handleEdit(row: ContractRow) {
  openForm('edit', row);
}

function handleCancel() {
  if (panel.value === 'form') {
    backToList();
    return;
  }
  visible.value = false;
}

function onAttachmentsUploading(busy: boolean) {
  attachmentsUploading.value = busy;
}

function onContractFormUpdate(next: CompanyContractFormModel) {
  const accepted = acceptContractPreviewWrite(previews, {
    accepting: alive && visible.value && panel.value === 'form',
    rows: rows.value,
    next,
  });
  if (!accepted) return;
  formModel.value = next;
}

async function handleSave() {
  if (saving.value) return;
  if (attachmentsUploading.value) {
    ElMessage.warning(UI.uploadBusy);
    return;
  }
  if (!companyId.value) {
    ElMessage.warning(UI.missingCompany);
    return;
  }
  if (formMode.value === 'view') return;

  const numberError = contractNoLengthError(formModel.value.contract_no);
  if (numberError) {
    ElMessage.warning(numberError);
    return;
  }

  const amountError = firstNegativeContractMoneyMessage(formModel.value);
  if (amountError) {
    ElMessage.warning(amountError);
    return;
  }

  saving.value = true;
  const isCurrent = currentSession();
  try {
    const payload = buildUpsertPayload(formModel.value);
    if (formMode.value === 'add') {
      await createCompanyContract(companyId.value, payload);
    } else if (formModel.value.id) {
      await updateCompanyContract(companyId.value, formModel.value.id, payload);
    }
    if (!isCurrent()) return;
    ElMessage.success(UI.saveOk);
    await loadContracts();
    if (isCurrent()) backToList();
  } catch (error) {
    if (!isCurrent()) return;
    ElMessage.error(extractPlatformContractErrorMessage(error));
  } finally {
    if (isCurrent()) saving.value = false;
  }
}

watch([() => visible.value, companyId], ([open, id]) => {
  sessionEpoch += 1;
  loadEpoch += 1;
  releaseAllPreviews();
  rows.value = [];
  total.value = 0;
  panel.value = 'list';
  formModel.value = createEmptyModel();
  attachmentsUploading.value = false;
  saving.value = false;
  loading.value = false;
  suppressPageReload = false;
  if (!open || !id) return;
  suppressPageReload = true;
  page.value = 1;
  loadContracts();
});

onBeforeUnmount(() => {
  alive = false;
  sessionEpoch += 1;
  releaseAllPreviews();
});

function onPageChange() {
  if (suppressPageReload) return;
  if (!visible.value || panel.value !== 'list') return;
  loadContracts();
}
</script>

<template>
  <StandardDialog
    v-model="visible"
    width="1180px"
    top="6vh"
    :show-fullscreen="false"
    class="customer-contracts-dialog"
  >
    <template #title>
      <div class="customer-dialog__title-wrap">
        <div class="customer-dialog__title">{{ UI.title }}</div>
        <div class="customer-dialog__subtitle">{{ subtitle }}</div>
      </div>
    </template>

    <template v-if="panel === 'form'" #header-extra>
      <button class="contracts-back-btn" type="button" @click="backToList">
        {{ UI.backList }}
      </button>
    </template>

    <div v-loading="loading" class="customer-dialog__body contracts-body">
      <template v-if="panel === 'list'">
        <div class="contracts-toolbar">
          <div class="contracts-hint">{{ UI.hint }}</div>
          <button v-if="canAddContract" class="contracts-add-btn" type="button" @click="handleAdd">
            {{ UI.add }}
          </button>
        </div>

        <div class="contracts-table-wrap">
          <table class="contracts-table" :aria-label="UI.tableAria">
            <thead>
              <tr>
                <th class="col-company">{{ UI.company }}</th>
                <th class="col-plan">{{ UI.plan }}</th>
                <th class="col-date">{{ UI.changedAt }}</th>
                <th class="col-date">{{ UI.startAt }}</th>
                <th class="col-date">{{ UI.expireAt }}</th>
                <th class="col-tag">{{ UI.status }}</th>
                <th class="col-tag">{{ UI.paymentStatus }}</th>
                <th class="col-amount">{{ UI.amount }}</th>
                <th class="col-method">{{ UI.payMethod }}</th>
                <th class="col-amount">{{ UI.payAmount }}</th>
                <th class="col-date">{{ UI.payDate }}</th>
                <th class="col-voucher">{{ UI.voucher }}</th>
                <th class="col-ops">{{ UI.ops }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="row in rows" :key="row.id">
                <td>
                  <span class="cell-ellipsis" :title="row.company_name">
                    {{ row.company_name }}
                  </span>
                </td>
                <td>
                  <span class="cell-ellipsis" :title="row.plan_name">{{ row.plan_name }}</span>
                </td>
                <td>{{ formatDate(row.plan_changed_at) }}</td>
                <td>{{ formatDate(row.started_at) }}</td>
                <td>{{ formatDate(row.expires_at) }}</td>
                <td>
                  <span class="tag" :class="statusClass(row.status)">
                    {{ statusLabel(row.status) }}
                  </span>
                </td>
                <td>
                  <span
                    v-if="row.payment_status"
                    class="tag"
                    :class="paymentStatusClass(row.payment_status)"
                  >
                    {{ paymentStatusLabel(row.payment_status) }}
                  </span>
                  <span v-else class="cell-dash">-</span>
                </td>
                <td class="cell-num">{{ formatAmount(row.contract_amount) }}</td>
                <td>
                  <span class="cell-ellipsis" :title="row.payment_method || ''">
                    {{ row.payment_method || '-' }}
                  </span>
                </td>
                <td class="cell-num">{{ formatAmount(row.payment_amount) }}</td>
                <td>{{ formatDate(row.payment_date) }}</td>
                <td>
                  <span v-if="row.payment_voucher_file_id">{{ UI.hasVoucher }}</span>
                  <span v-else class="cell-dash">{{ UI.noVoucher }}</span>
                </td>
                <td class="col-ops">
                  <div class="row-actions">
                    <button class="action-btn" type="button" @click="handleView(row)">
                      {{ UI.view }}
                    </button>
                    <button
                      class="action-btn action-btn--primary"
                      type="button"
                      @click="handleEdit(row)"
                    >
                      {{ UI.edit }}
                    </button>
                  </div>
                </td>
              </tr>
              <tr v-if="!loading && total === 0">
                <td colspan="13" class="contracts-empty">{{ UI.empty }}</td>
              </tr>
            </tbody>
          </table>
        </div>

        <div class="contracts-pager">
          <span class="contracts-pager__total">{{ totalLabel }}</span>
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
      </template>

      <CompanyContractFormPanel
        v-else
        :key="formKey"
        :model-value="formModel"
        :mode="formMode"
        @update:model-value="onContractFormUpdate"
        @uploading-change="onAttachmentsUploading"
      />
    </div>

    <template #footer>
      <div class="customer-dialog__footer">
        <button
          class="customer-dialog__btn customer-dialog__btn--ghost"
          type="button"
          :disabled="saving"
          @click="handleCancel"
        >
          {{ UI.cancel }}
        </button>
        <button
          v-if="showSave"
          class="customer-dialog__btn customer-dialog__btn--primary"
          type="button"
          :disabled="saving || attachmentsUploading"
          @click="handleSave"
        >
          {{ UI.save }}
        </button>
      </div>
    </template>
  </StandardDialog>
</template>

<style scoped lang="scss">
@use './customer-dialog.scss';

.contracts-back-btn {
  height: 32px;
  padding: 0 14px;
  margin-right: 4px;
  border: 1px solid #d7dee9;
  border-radius: 6px;
  background: #fff;
  color: #4b5568;
  font-size: 13px;
  font-weight: 600;
  cursor: pointer;
  white-space: nowrap;
  transition:
    border-color 0.15s ease,
    color 0.15s ease,
    background-color 0.15s ease;
}

.contracts-back-btn:hover {
  border-color: rgb(var(--primary-color));
  color: rgb(var(--primary-color));
  background: rgb(var(--primary-50-color));
}

.contracts-body {
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.contracts-toolbar {
  display: flex;
  align-items: flex-start;
  gap: 12px;
}

.contracts-hint {
  flex: 1;
  min-width: 0;
  padding: 12px 14px;
  border: 1px dashed #d5dbe8;
  border-radius: 8px;
  background: #f7f8fb;
  color: #6b7280;
  font-size: 13px;
  line-height: 1.6;
}

.contracts-add-btn {
  flex-shrink: 0;
  height: 34px;
  margin-top: 8px;
  padding: 0 16px;
  border: 1px solid rgb(var(--primary-color));
  border-radius: 6px;
  background: rgb(var(--primary-color));
  color: #fff;
  font-size: 13px;
  font-weight: 700;
  cursor: pointer;
  white-space: nowrap;
}

.contracts-add-btn:hover {
  opacity: 0.92;
}

.contracts-table-wrap {
  overflow-x: hidden;
  overflow-y: auto;
  border: 1px solid #e8edf5;
  border-radius: 8px;
  max-height: 440px;
}

.contracts-table {
  width: 100%;
  border-collapse: collapse;
  table-layout: fixed;
}

.contracts-table th,
.contracts-table td {
  padding: 10px 8px;
  text-align: left;
  font-size: 12px;
  line-height: 1.4;
  border-bottom: 1px solid #eef2f7;
  vertical-align: middle;
  overflow: hidden;
}

.contracts-table th {
  position: sticky;
  top: 0;
  z-index: 1;
  background: #f5f7fb;
  color: #6b7280;
  font-weight: 600;
  white-space: nowrap;
}

.contracts-table tbody tr:last-child td {
  border-bottom: 0;
}

.contracts-table tbody tr:hover td {
  background: #f8fafc;
}

.col-company {
  width: 12%;
}

.col-plan {
  width: 9%;
}

.col-date {
  width: 7.2%;
}

.col-tag {
  width: 7%;
}

.col-amount {
  width: 6.5%;
}

.col-method {
  width: 7%;
}

.col-voucher {
  width: 7%;
}

.col-ops {
  width: 9%;
}

.cell-ellipsis {
  display: block;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.cell-num {
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.cell-dash {
  color: #c0c6d4;
}

.contracts-empty {
  text-align: center !important;
  color: #9aa3b5;
  padding: 28px 16px !important;
}

.tag {
  display: inline-flex;
  align-items: center;
  max-width: 100%;
  height: 22px;
  padding: 0 8px;
  border-radius: 999px;
  font-size: 11px;
  font-weight: 600;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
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

.row-actions {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  white-space: nowrap;
}

.action-btn {
  height: 26px;
  padding: 0 8px;
  border: 1px solid #dfe5ef;
  border-radius: 5px;
  background: #fff;
  color: #596275;
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
}

.action-btn--primary {
  border-color: rgb(var(--primary-color));
  background: rgb(var(--primary-color));
  color: #fff;
}

.contracts-pager {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: 12px;
  padding-top: 2px;
}

.contracts-pager__total {
  font-size: 13px;
  color: #8a92a4;
  white-space: nowrap;
}
</style>
