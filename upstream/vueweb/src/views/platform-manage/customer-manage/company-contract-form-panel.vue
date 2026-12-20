<script setup lang="ts">
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue';
import type { UploadFile, UploadRawFile } from 'element-plus';
import { ElMessage } from 'element-plus';
import { Document, Loading, Plus, ZoomIn } from '@element-plus/icons-vue';
import { fetchOssContractObjectUrl, uploadOssFile } from '@/service/api/oss';
import { CONTRACT_NO_MAX_LENGTH } from '@/service/api/platform-contract-validation';
import { negativeContractMoneyMessage } from './company-contract-money';
import {
  type ContractAttachmentField,
  contractAttachmentSizeError,
  contractAttachmentTypeErrorFromFile,
} from './company-contract-upload-limit';
import {
  type AttachmentSnapshot,
  type AttachmentUploadView,
  attachmentUploadLabel,
  attachmentWaitingVisual,
  contractFormSyncKey,
  idleAttachmentUpload,
  noteUploadProgress,
  settleAttachmentUpload,
} from './company-contract-upload-session';
import type {
  CompanyContractFormModel,
  ContractFormMode,
  ContractStatus,
  PaymentStatus,
} from './company-contract-types';

const UI = {
  addTitle: '\u65B0\u589E\u5408\u540C',
  editTitle: '\u7F16\u8F91\u5408\u540C',
  viewTitle: '\u67E5\u770B\u5408\u540C',
  status: '\u5408\u540C\u72B6\u6001',
  paymentStatus: '\u4ED8\u6B3E\u72B6\u6001',
  contractNo: '\u5408\u540C\u7F16\u53F7',
  amount: '\u5408\u540C\u91D1\u989D/\u5143',
  changedAt: '\u66F4\u6362\u5957\u9910\u65F6\u95F4',
  startAt: '\u5408\u540C\u5F00\u59CB\u65F6\u95F4',
  expireAt: '\u5957\u9910\u5230\u671F\u65F6\u95F4',
  signedAt: '\u7B7E\u7EA6\u65E5\u671F',
  plannedPayAt: '\u8BA1\u5212\u4ED8\u6B3E\u65E5\u671F',
  uploadContract: '\u4E0A\u4F20\u5408\u540C',
  contractSizeHint: '\u5408\u540C\u9644\u4EF6\u5927\u5C0F\u4E0D\u80FD\u8D85\u8FC7 20MB',
  payMethod: '\u4ED8\u6B3E\u65B9\u5F0F',
  payDate: '\u4ED8\u6B3E\u65E5\u671F',
  payAmount: '\u4ED8\u6B3E\u91D1\u989D/\u5143',
  voucher: '\u4ED8\u6B3E\u51ED\u8BC1',
  voucherSizeHint: '\u4ED8\u6B3E\u51ED\u8BC1\u5927\u5C0F\u4E0D\u80FD\u8D85\u8FC7 10MB',
  remark: '\u5907\u6CE8',
  statusActive: '\u5408\u540C\u751F\u6548',
  statusDraft: '\u8349\u7A3F',
  statusExpired: '\u5DF2\u5230\u671F',
  payPaid: '\u5DF2\u4ED8\u6B3E',
  payUnpaid: '\u672A\u4ED8\u6B3E',
  payPartial: '\u90E8\u5206\u4ED8\u6B3E',
  payOffline: '\u7EBF\u4E0B\u8F6C\u8D26',
  payOnline: '\u7EBF\u4E0A\u652F\u4ED8',
  payOther: '\u5176\u4ED6',
  remarkPlaceholder: '\u8BF7\u8F93\u5165\u5907\u6CE8',
  clickUpload: '\u70B9\u51FB\u4E0A\u4F20',
  reupload: '\u91CD\u65B0\u4E0A\u4F20',
  preview: '\u9884\u89C8',
  uploaded: '\u5DF2\u4E0A\u4F20\u9644\u4EF6',
  remove: '\u79FB\u9664',
  uploadFail: '\u6587\u4EF6\u4E0A\u4F20\u5931\u8D25',
  previewFail: '\u9644\u4EF6\u9884\u89C8\u5931\u8D25',
} as const;

const CONTRACT_OSS_BIZ = 'company-contract';
const VOUCHER_OSS_BIZ = 'company-contract-voucher';

const STATUS_OPTIONS: { value: ContractStatus; label: string }[] = [
  { value: 'active', label: UI.statusActive },
  { value: 'draft', label: UI.statusDraft },
  { value: 'expired', label: UI.statusExpired },
];

const PAYMENT_STATUS_OPTIONS: { value: PaymentStatus; label: string }[] = [
  { value: 'paid', label: UI.payPaid },
  { value: 'partial', label: UI.payPartial },
  { value: 'unpaid', label: UI.payUnpaid },
];

const PAY_METHOD_OPTIONS = [UI.payOffline, UI.payOnline, UI.payOther];

const props = defineProps<{
  mode: ContractFormMode;
  modelValue: CompanyContractFormModel;
}>();

const emit = defineEmits<{
  'update:modelValue': [value: CompanyContractFormModel];
  uploadingChange: [busy: boolean];
}>();

const form = reactive<CompanyContractFormModel>(createEmptyForm());
const contractUpload = reactive<AttachmentUploadView>(idleAttachmentUpload());
const voucherUpload = reactive<AttachmentUploadView>(idleAttachmentUpload());
let alive = true;
let contractEpoch = 0;
let voucherEpoch = 0;
const contractAmountKey = ref(0);
const paymentAmountKey = ref(0);
const imageViewerVisible = ref(false);
const imageViewerUrl = ref('');
const previewField = ref<ContractAttachmentField | null>(null);

const readonly = computed(() => props.mode === 'view');
const attachmentsBusy = computed(
  () => contractUpload.phase !== 'idle' || voucherUpload.phase !== 'idle',
);
const contractBusy = computed(() => contractUpload.phase !== 'idle');
const voucherBusy = computed(() => voucherUpload.phase !== 'idle');
const contractUploadLabel = computed(() => attachmentUploadLabel(contractUpload));
const voucherUploadLabel = computed(() => attachmentUploadLabel(voucherUpload));
const contractWaiting = computed(() => attachmentWaitingVisual(contractUpload));
const voucherWaiting = computed(() => attachmentWaitingVisual(voucherUpload));

const formTitle = computed(() => {
  if (props.mode === 'add') return UI.addTitle;
  if (props.mode === 'edit') return UI.editTitle;
  return UI.viewTitle;
});

function createEmptyForm(): CompanyContractFormModel {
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
    payment_method: UI.payOffline,
    payment_date: null,
    payment_amount: null,
    payment_voucher_file_id: null,
    payment_voucher_url: null,
    remark: '',
  };
}

function patch<K extends keyof CompanyContractFormModel>(
  key: K,
  value: CompanyContractFormModel[K],
) {
  if (readonly.value) return;
  form[key] = value;
  emit('update:modelValue', { ...form });
}

function fileNameFromPath(path: string | null | undefined) {
  if (!path) return '';
  const hashAt = path.indexOf('#');
  if (hashAt >= 0) {
    const hashed = path.slice(hashAt + 1);
    try {
      return decodeURIComponent(hashed);
    } catch {
      return hashed;
    }
  }
  const cleaned = path.split('?')[0] || path;
  const parts = cleaned.split(/[/\\]/);
  return parts[parts.length - 1] || cleaned;
}

function isImagePath(path: string | null | undefined) {
  if (!path) return false;
  return /\.(png|jpe?g|gif|webp|bmp|svg)$/i.test(fileNameFromPath(path));
}

function isPdfPath(path: string | null | undefined) {
  if (!path) return false;
  return /\.pdf$/i.test(fileNameFromPath(path));
}

function isRemoteOrBlob(path: string | null | undefined) {
  if (!path) return false;
  return (
    path.startsWith('blob:') ||
    path.startsWith('data:') ||
    /^https?:\/\//i.test(path) ||
    path.startsWith('/')
  );
}

function demoImagePlaceholder(path: string) {
  const name = fileNameFromPath(path);
  return `data:image/svg+xml,${encodeURIComponent(
    `<svg xmlns="http://www.w3.org/2000/svg" width="240" height="240">` +
      `<defs><linearGradient id="g" x1="0" y1="0" x2="1" y2="1">` +
      `<stop stop-color="#e2e8f0"/><stop offset="1" stop-color="#f8fafc"/></linearGradient></defs>` +
      `<rect width="100%" height="100%" fill="url(#g)"/>` +
      `<text x="50%" y="52%" text-anchor="middle" fill="#64748b" font-size="12" font-family="sans-serif">${name}</text>` +
      `</svg>`,
  )}`;
}

function canShowImageThumb(path: string | null | undefined) {
  return Boolean(path) && isImagePath(path);
}

function resolvePreviewSrc(stored: string | null | undefined) {
  if (!stored) return null;
  if (isRemoteOrBlob(stored)) return stored;
  if (isImagePath(stored)) return demoImagePlaceholder(stored);
  return stored;
}

const contractDisplaySrc = computed(() => resolvePreviewSrc(form.contract_file_url));
const voucherDisplaySrc = computed(() => resolvePreviewSrc(form.payment_voucher_url));

function uploadView(field: ContractAttachmentField) {
  return field === 'contract_file_url' ? contractUpload : voucherUpload;
}

function idFieldOf(field: ContractAttachmentField) {
  return field === 'contract_file_url' ? 'contract_file_id' : 'payment_voucher_file_id';
}

function currentEpoch(field: ContractAttachmentField) {
  return field === 'contract_file_url' ? contractEpoch : voucherEpoch;
}

function bumpEpoch(field: ContractAttachmentField) {
  if (field === 'contract_file_url') contractEpoch += 1;
  else voucherEpoch += 1;
  return currentEpoch(field);
}

function revokeFreshBlobs(urls: string[]) {
  for (const url of urls) {
    if (url.startsWith('blob:')) {
      URL.revokeObjectURL(url.split('#')[0]);
    }
  }
}

function assignUpload(view: AttachmentUploadView, next: AttachmentUploadView) {
  view.phase = next.phase;
  view.percent = next.percent;
}

function publishAttachment(
  field: ContractAttachmentField,
  fileId: number | null,
  fileUrl: string | null,
) {
  const idField = idFieldOf(field);
  form[field] = fileUrl;
  form[idField] = fileId;
  emit('update:modelValue', { ...form });
}

async function handleLocalUpload(uploadFile: UploadFile, field: ContractAttachmentField) {
  if (readonly.value) return;
  const view = uploadView(field);
  if (view.phase !== 'idle') return;
  const raw = uploadFile.raw as UploadRawFile | undefined;
  if (!raw) return;

  const sizeError = contractAttachmentSizeError(field, raw.size);
  if (sizeError) {
    ElMessage.error(sizeError);
    return;
  }

  const idField = idFieldOf(field);
  const preserved: AttachmentSnapshot = {
    fileId: form[idField],
    fileUrl: form[field],
  };
  const epoch = bumpEpoch(field);
  assignUpload(view, { phase: 'uploading', percent: null });

  let uploaded: { id: number; url: string } | null = null;
  try {
    const typeError = await contractAttachmentTypeErrorFromFile(raw);
    if (!alive || currentEpoch(field) !== epoch) return;
    if (typeError) {
      ElMessage.error(typeError);
      return;
    }

    const biz = field === 'contract_file_url' ? CONTRACT_OSS_BIZ : VOUCHER_OSS_BIZ;
    const record = await uploadOssFile(raw, biz, {
      onProgress: (percent) => {
        if (!alive || currentEpoch(field) !== epoch) return;
        assignUpload(view, noteUploadProgress(view, percent));
      },
    });
    if (!alive || currentEpoch(field) !== epoch) return;
    const localUrl = `${URL.createObjectURL(raw)}#${encodeURIComponent(raw.name || 'attachment')}`;
    uploaded = { id: record.id, url: localUrl };
    const settled = settleAttachmentUpload({
      alive,
      epoch,
      currentEpoch: currentEpoch(field),
      preserved,
      uploaded,
    });
    if (settled.status !== 'success') {
      revokeFreshBlobs(settled.revokeUrls);
      return;
    }
    publishAttachment(field, settled.fileId, settled.fileUrl);
  } catch (error) {
    const settled = settleAttachmentUpload({
      alive,
      epoch,
      currentEpoch: currentEpoch(field),
      preserved,
      uploaded,
      failed: true,
    });
    if (settled.status !== 'failed') {
      revokeFreshBlobs(settled.revokeUrls);
      return;
    }
    publishAttachment(field, settled.restored.fileId, settled.restored.fileUrl);
    const message = error instanceof Error ? error.message : UI.uploadFail;
    ElMessage.error(message || UI.uploadFail);
  } finally {
    if (alive && currentEpoch(field) === epoch) {
      assignUpload(view, idleAttachmentUpload());
    }
  }
}

function clearUpload(field: ContractAttachmentField) {
  if (readonly.value || uploadView(field).phase !== 'idle') return;
  bumpEpoch(field);
  publishAttachment(field, null, null);
}

function hasAttachment(field: ContractAttachmentField) {
  return Boolean(form[field] || form[idFieldOf(field)]);
}

function attachmentName(field: ContractAttachmentField) {
  if (form[field]) return fileNameFromPath(form[field]);
  return form[idFieldOf(field)] ? UI.uploaded : '';
}

function revokeBlobUrl(url: string | null | undefined) {
  if (url?.startsWith('blob:')) URL.revokeObjectURL(url.split('#')[0]);
}

async function previewAttachment(field: ContractAttachmentField) {
  if (!alive || uploadView(field).phase !== 'idle' || previewField.value) return;
  const idField = idFieldOf(field);
  let url = form[field];
  const fileId = form[idField];
  if (!url && !fileId) return;
  if (!url && fileId) {
    const epoch = currentEpoch(field);
    previewField.value = field;
    try {
      url = await fetchOssContractObjectUrl(fileId);
      if (!alive || currentEpoch(field) !== epoch || form[idField] !== fileId) {
        revokeBlobUrl(url);
        return;
      }
      publishAttachment(field, fileId, url);
    } catch (error) {
      if (alive && currentEpoch(field) === epoch) {
        const message = error instanceof Error ? error.message : UI.previewFail;
        ElMessage.error(message || UI.previewFail);
      }
      return;
    } finally {
      if (previewField.value === field) previewField.value = null;
    }
  }
  if (!url) return;
  openPreview(resolvePreviewSrc(url), url, false);
}

function openableUrl(url: string) {
  return url.startsWith('blob:') ? url.split('#')[0] : url;
}

function openPreview(src: string | null, storedPath: string | null, busy: boolean) {
  if (busy) return;
  const raw = src || storedPath || '';
  if (!raw) return;
  const target = openableUrl(raw);

  if (isPdfPath(raw) || (isPdfPath(storedPath) && !isImagePath(raw))) {
    window.open(target, '_blank', 'noopener,noreferrer');
    return;
  }

  if (isImagePath(raw) || target.startsWith('blob:') || target.startsWith('data:')) {
    imageViewerUrl.value =
      isRemoteOrBlob(target) || target.startsWith('data:') ? target : demoImagePlaceholder(target);
    imageViewerVisible.value = true;
    return;
  }

  if (isRemoteOrBlob(target)) {
    window.open(target, '_blank', 'noopener,noreferrer');
  }
}

function onStatusChange(value: string | number | boolean | undefined) {
  patch('status', value as ContractStatus);
}

function onPaymentStatusChange(value: string | number | boolean | undefined) {
  patch('payment_status', value as PaymentStatus);
}

function onContractNoChange(value: string | number) {
  patch('contract_no', String(value ?? ''));
}

function onContractAmountChange(value: string | number | undefined) {
  applyMoneyChange('contract_amount', value);
}

function applyMoneyChange(
  field: 'contract_amount' | 'payment_amount',
  value: string | number | undefined,
) {
  if (value === '' || value === undefined) {
    patch(field, null);
    return;
  }
  const amount = Number(value);
  if (!Number.isFinite(amount) || amount < 0) {
    if (amount < 0) {
      ElMessage.warning(negativeContractMoneyMessage(field));
    }
    if (field === 'contract_amount') contractAmountKey.value += 1;
    else paymentAmountKey.value += 1;
    return;
  }
  patch(field, amount);
}

function onDateChange(
  key:
    | 'plan_changed_at'
    | 'started_at'
    | 'expires_at'
    | 'signed_at'
    | 'planned_payment_at'
    | 'payment_date',
  value: string | null | undefined,
) {
  patch(key, value || null);
}

function onPlanChangedAt(value: string | null | undefined) {
  onDateChange('plan_changed_at', value);
}

function onStartedAt(value: string | null | undefined) {
  onDateChange('started_at', value);
}

function onExpiresAt(value: string | null | undefined) {
  onDateChange('expires_at', value);
}

function onSignedAt(value: string | null | undefined) {
  onDateChange('signed_at', value);
}

function onPlannedPaymentAt(value: string | null | undefined) {
  onDateChange('planned_payment_at', value);
}

function onPaymentDate(value: string | null | undefined) {
  onDateChange('payment_date', value);
}

function onPaymentMethodChange(value: string | number | boolean | undefined | null) {
  if (value === null || value === undefined) {
    patch('payment_method', null);
    return;
  }
  patch('payment_method', String(value));
}

function onPaymentAmountChange(value: string | number | undefined) {
  applyMoneyChange('payment_amount', value);
}

function onRemarkChange(value: string | number) {
  patch('remark', String(value ?? ''));
}

function onContractFileChange(file: UploadFile) {
  handleLocalUpload(file, 'contract_file_url');
}

function onVoucherFileChange(file: UploadFile) {
  handleLocalUpload(file, 'payment_voucher_url');
}

watch(attachmentsBusy, (busy) => emit('uploadingChange', busy), { immediate: true });

watch(
  () => contractFormSyncKey(props.mode, props.modelValue.id),
  () => {
    contractEpoch += 1;
    voucherEpoch += 1;
    assignUpload(contractUpload, idleAttachmentUpload());
    assignUpload(voucherUpload, idleAttachmentUpload());
    Object.assign(form, props.modelValue);
  },
  { immediate: true },
);

onBeforeUnmount(() => {
  alive = false;
  contractEpoch += 1;
  voucherEpoch += 1;
  emit('uploadingChange', false);
});
</script>

<template>
  <div class="contract-form">
    <div class="contract-form__header">
      <div class="contract-form__title">{{ formTitle }}</div>
    </div>

    <div class="customer-dialog__grid contract-form__grid">
      <div class="customer-dialog__field">
        <label class="customer-dialog__label">{{ UI.status }}</label>
        <ElSelect
          :model-value="form.status"
          class="customer-dialog__select"
          :disabled="readonly"
          @update:model-value="onStatusChange"
        >
          <ElOption
            v-for="opt in STATUS_OPTIONS"
            :key="opt.value"
            :label="opt.label"
            :value="opt.value"
          />
        </ElSelect>
      </div>

      <div class="customer-dialog__field">
        <label class="customer-dialog__label">{{ UI.paymentStatus }}</label>
        <ElSelect
          :model-value="form.payment_status"
          class="customer-dialog__select"
          :disabled="readonly"
          @update:model-value="onPaymentStatusChange"
        >
          <ElOption
            v-for="opt in PAYMENT_STATUS_OPTIONS"
            :key="opt.value"
            :label="opt.label"
            :value="opt.value"
          />
        </ElSelect>
      </div>

      <div class="customer-dialog__field">
        <label class="customer-dialog__label">{{ UI.contractNo }}</label>
        <ElInput
          :model-value="form.contract_no"
          :maxlength="CONTRACT_NO_MAX_LENGTH"
          show-word-limit
          class="customer-dialog__input"
          :readonly="readonly"
          :disabled="readonly"
          @update:model-value="onContractNoChange"
        />
      </div>

      <div class="customer-dialog__field">
        <label class="customer-dialog__label">{{ UI.amount }}</label>
        <ElInput
          :key="contractAmountKey"
          :model-value="form.contract_amount ?? undefined"
          class="customer-dialog__input"
          type="number"
          :min="0"
          :readonly="readonly"
          :disabled="readonly"
          @update:model-value="onContractAmountChange"
        />
      </div>

      <div class="customer-dialog__field">
        <label class="customer-dialog__label">{{ UI.changedAt }}</label>
        <ElDatePicker
          :model-value="form.plan_changed_at"
          class="contract-form__datepicker"
          type="date"
          value-format="YYYY-MM-DD"
          :disabled="readonly"
          :clearable="!readonly"
          @update:model-value="onPlanChangedAt"
        />
      </div>

      <div class="customer-dialog__field">
        <label class="customer-dialog__label">{{ UI.startAt }}</label>
        <ElDatePicker
          :model-value="form.started_at"
          class="contract-form__datepicker"
          type="date"
          value-format="YYYY-MM-DD"
          :disabled="readonly"
          :clearable="!readonly"
          @update:model-value="onStartedAt"
        />
      </div>

      <div class="customer-dialog__field">
        <label class="customer-dialog__label">{{ UI.expireAt }}</label>
        <ElDatePicker
          :model-value="form.expires_at"
          class="contract-form__datepicker"
          type="date"
          value-format="YYYY-MM-DD"
          :disabled="readonly"
          :clearable="!readonly"
          @update:model-value="onExpiresAt"
        />
      </div>

      <div class="customer-dialog__field">
        <label class="customer-dialog__label">{{ UI.signedAt }}</label>
        <ElDatePicker
          :model-value="form.signed_at"
          class="contract-form__datepicker"
          type="date"
          value-format="YYYY-MM-DD"
          :disabled="readonly"
          :clearable="!readonly"
          @update:model-value="onSignedAt"
        />
      </div>

      <div class="customer-dialog__field customer-dialog__field--full">
        <label class="customer-dialog__label">{{ UI.plannedPayAt }}</label>
        <ElDatePicker
          :model-value="form.planned_payment_at"
          class="contract-form__datepicker"
          type="date"
          value-format="YYYY-MM-DD"
          :disabled="readonly"
          :clearable="!readonly"
          @update:model-value="onPlannedPaymentAt"
        />
      </div>

      <div class="customer-dialog__field customer-dialog__field--full">
        <div class="upload-pair">
          <div class="upload-pair__item">
            <label class="customer-dialog__label">{{ UI.uploadContract }}</label>
            <p class="upload-hint">{{ UI.contractSizeHint }}</p>
            <div class="upload-row">
              <div v-if="contractBusy" class="upload-card upload-card--busy">
                <div v-if="contractWaiting === 'progress'" class="upload-card__progress">
                  <ElProgress
                    :percentage="contractUpload.percent ?? 0"
                    :stroke-width="6"
                    :show-text="false"
                  />
                </div>
                <ElIcon v-else class="upload-card__spinner" :size="22">
                  <Loading />
                </ElIcon>
                <span class="upload-card__status">{{ contractUploadLabel }}</span>
              </div>
              <div
                v-else-if="previewField === 'contract_file_url'"
                class="upload-card upload-card--busy"
              >
                <ElIcon class="upload-card__spinner" :size="22">
                  <Loading />
                </ElIcon>
                <span class="upload-card__status">{{ UI.preview }}</span>
              </div>
              <div
                v-else-if="hasAttachment('contract_file_url')"
                class="upload-card"
                @click="previewAttachment('contract_file_url')"
              >
                <img
                  v-if="canShowImageThumb(form.contract_file_url)"
                  :src="contractDisplaySrc || ''"
                  class="upload-card__img"
                  alt=""
                />
                <div v-else class="upload-card__file">
                  <ElIcon :size="28"><Document /></ElIcon>
                  <span class="upload-card__name">
                    {{ attachmentName('contract_file_url') }}
                  </span>
                </div>
                <div class="upload-card__mask">
                  <ElIcon :size="18"><ZoomIn /></ElIcon>
                  <span>{{ UI.preview }}</span>
                </div>
              </div>

              <ElUpload
                v-if="!readonly"
                class="upload-trigger"
                :disabled="contractBusy || previewField === 'contract_file_url'"
                :show-file-list="false"
                :auto-upload="false"
                accept=".pdf,.png,.jpg,.jpeg,.webp"
                :on-change="onContractFileChange"
              >
                <button
                  class="upload-btn"
                  type="button"
                  :disabled="contractBusy || previewField === 'contract_file_url'"
                >
                  <ElIcon :size="16"><Plus /></ElIcon>
                  <span>
                    {{ hasAttachment('contract_file_url') ? UI.reupload : UI.clickUpload }}
                  </span>
                </button>
              </ElUpload>

              <button
                v-if="!readonly && hasAttachment('contract_file_url')"
                class="upload-remove"
                type="button"
                :disabled="contractBusy || previewField === 'contract_file_url'"
                @click="clearUpload('contract_file_url')"
              >
                {{ UI.remove }}
              </button>
            </div>
          </div>

          <div class="upload-pair__item">
            <label class="customer-dialog__label">{{ UI.voucher }}</label>
            <p class="upload-hint">{{ UI.voucherSizeHint }}</p>
            <div class="upload-row">
              <div v-if="voucherBusy" class="upload-card upload-card--busy">
                <div v-if="voucherWaiting === 'progress'" class="upload-card__progress">
                  <ElProgress
                    :percentage="voucherUpload.percent ?? 0"
                    :stroke-width="6"
                    :show-text="false"
                  />
                </div>
                <ElIcon v-else class="upload-card__spinner" :size="22">
                  <Loading />
                </ElIcon>
                <span class="upload-card__status">{{ voucherUploadLabel }}</span>
              </div>
              <div
                v-else-if="previewField === 'payment_voucher_url'"
                class="upload-card upload-card--busy"
              >
                <ElIcon class="upload-card__spinner" :size="22">
                  <Loading />
                </ElIcon>
                <span class="upload-card__status">{{ UI.preview }}</span>
              </div>
              <div
                v-else-if="hasAttachment('payment_voucher_url')"
                class="upload-card"
                @click="previewAttachment('payment_voucher_url')"
              >
                <img
                  v-if="canShowImageThumb(form.payment_voucher_url)"
                  :src="voucherDisplaySrc || ''"
                  class="upload-card__img"
                  alt=""
                />
                <div v-else class="upload-card__file">
                  <ElIcon :size="28"><Document /></ElIcon>
                  <span class="upload-card__name">
                    {{ attachmentName('payment_voucher_url') }}
                  </span>
                </div>
                <div class="upload-card__mask">
                  <ElIcon :size="18"><ZoomIn /></ElIcon>
                  <span>{{ UI.preview }}</span>
                </div>
              </div>

              <ElUpload
                v-if="!readonly"
                class="upload-trigger"
                :disabled="voucherBusy || previewField === 'payment_voucher_url'"
                :show-file-list="false"
                :auto-upload="false"
                accept=".pdf,.png,.jpg,.jpeg,.webp"
                :on-change="onVoucherFileChange"
              >
                <button
                  class="upload-btn"
                  type="button"
                  :disabled="voucherBusy || previewField === 'payment_voucher_url'"
                >
                  <ElIcon :size="16"><Plus /></ElIcon>
                  <span>
                    {{ hasAttachment('payment_voucher_url') ? UI.reupload : UI.clickUpload }}
                  </span>
                </button>
              </ElUpload>

              <button
                v-if="!readonly && hasAttachment('payment_voucher_url')"
                class="upload-remove"
                type="button"
                :disabled="voucherBusy || previewField === 'payment_voucher_url'"
                @click="clearUpload('payment_voucher_url')"
              >
                {{ UI.remove }}
              </button>
            </div>
          </div>
        </div>
      </div>

      <div class="customer-dialog__field">
        <label class="customer-dialog__label">{{ UI.payMethod }}</label>
        <ElSelect
          :model-value="form.payment_method"
          class="customer-dialog__select"
          :disabled="readonly"
          clearable
          @update:model-value="onPaymentMethodChange"
        >
          <ElOption
            v-for="method in PAY_METHOD_OPTIONS"
            :key="method"
            :label="method"
            :value="method"
          />
        </ElSelect>
      </div>

      <div class="customer-dialog__field">
        <label class="customer-dialog__label">{{ UI.payDate }}</label>
        <ElDatePicker
          :model-value="form.payment_date"
          class="contract-form__datepicker"
          type="date"
          value-format="YYYY-MM-DD"
          :disabled="readonly"
          :clearable="!readonly"
          @update:model-value="onPaymentDate"
        />
      </div>

      <div class="customer-dialog__field">
        <label class="customer-dialog__label">{{ UI.payAmount }}</label>
        <ElInput
          :key="paymentAmountKey"
          :model-value="form.payment_amount ?? undefined"
          class="customer-dialog__input"
          type="number"
          :min="0"
          :readonly="readonly"
          :disabled="readonly"
          @update:model-value="onPaymentAmountChange"
        />
      </div>

      <div class="customer-dialog__field customer-dialog__field--full">
        <label class="customer-dialog__label">{{ UI.remark }}</label>
        <ElInput
          :model-value="form.remark"
          class="customer-dialog__textarea"
          type="textarea"
          :rows="3"
          :readonly="readonly"
          :disabled="readonly"
          :placeholder="UI.remarkPlaceholder"
          @update:model-value="onRemarkChange"
        />
      </div>
    </div>

    <ElImageViewer
      v-if="imageViewerVisible"
      :url-list="[imageViewerUrl]"
      teleported
      @close="imageViewerVisible = false"
    />
  </div>
</template>

<style scoped lang="scss">
@use './customer-dialog.scss';

.contract-form {
  display: flex;
  flex-direction: column;
  gap: 14px;
  max-height: 58vh;
  overflow: auto;
  padding-right: 4px;
}

.contract-form__header {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.contract-form__title {
  font-size: 16px;
  font-weight: 700;
  color: #1f2937;
}

.contract-form__grid {
  padding-bottom: 4px;
}

/* DatePicker 默认 --el-date-editor-width ≈ 220px；须从本组件原生节点 :deep 穿透，
   不能只给 ElDatePicker 挂 class（scoped data-v 落不到内部 .el-date-editor 上） */
.customer-dialog__field :deep(.el-date-editor),
.customer-dialog__field :deep(.el-date-editor.el-input),
.customer-dialog__field :deep(.el-date-editor.el-input__wrapper) {
  width: 100% !important;
  max-width: 100%;
  --el-date-editor-width: 100%;
  box-sizing: border-box;
}

.customer-dialog__field :deep(.el-date-editor .el-input__wrapper) {
  width: 100%;
}

.upload-row {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-end;
  gap: 12px;
}

.upload-pair {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 16px 20px;
  width: 100%;
}

.upload-pair__item {
  display: flex;
  flex-direction: column;
  gap: 8px;
  min-width: 0;
}

.upload-hint {
  margin: -4px 0 0;
  font-size: 12px;
  line-height: 1.4;
  color: #94a3b8;
}

.upload-card {
  position: relative;
  width: 120px;
  height: 120px;
  border: 1px solid #e5eaf2;
  border-radius: 8px;
  background: #f8fafc;
  overflow: hidden;
  cursor: zoom-in;
  flex-shrink: 0;
}

.upload-card__img,
.upload-card__img-wrap {
  width: 100%;
  height: 100%;
  object-fit: cover;
  display: block;
}

.upload-card__file {
  width: 100%;
  height: 100%;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 8px;
  padding: 10px;
  color: #64748b;
}

.upload-card__name {
  font-size: 11px;
  line-height: 1.3;
  text-align: center;
  word-break: break-all;
  display: -webkit-box;
  -webkit-line-clamp: 3;
  -webkit-box-orient: vertical;
  overflow: hidden;
}

.upload-card--busy {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 8px;
  padding: 10px;
  cursor: default;
}

.upload-card__progress {
  width: 88px;
}

.upload-card__spinner {
  color: rgb(var(--primary-color));
  animation: contract-upload-spin 1s linear infinite;
}

@keyframes contract-upload-spin {
  from {
    transform: rotate(0deg);
  }

  to {
    transform: rotate(360deg);
  }
}

.upload-card__status {
  font-size: 12px;
  font-weight: 600;
  line-height: 1.3;
  color: #64748b;
  text-align: center;
}

.upload-card__mask {
  position: absolute;
  inset: 0;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 4px;
  background: rgba(15, 23, 42, 0.45);
  color: #fff;
  font-size: 12px;
  font-weight: 600;
  opacity: 0;
  transition: opacity 0.15s ease;
}

.upload-card:hover .upload-card__mask {
  opacity: 1;
}

.upload-trigger :deep(.el-upload) {
  border: 0;
  background: transparent;
}

.upload-btn {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  height: 36px;
  padding: 0 14px;
  border: 1px dashed #c5cedd;
  border-radius: 8px;
  background: #fff;
  color: #4b5568;
  font-size: 13px;
  font-weight: 600;
  cursor: pointer;
}

.upload-btn:hover:not(:disabled) {
  border-color: rgb(var(--primary-color));
  color: rgb(var(--primary-color));
}

.upload-btn:disabled {
  opacity: 0.55;
  cursor: not-allowed;
}

.upload-remove {
  height: 36px;
  padding: 0 10px;
  border: 0;
  background: transparent;
  color: var(--el-color-danger);
  font-size: 13px;
  font-weight: 600;
  cursor: pointer;
}

.upload-remove:disabled {
  opacity: 0.55;
  cursor: not-allowed;
}
</style>
