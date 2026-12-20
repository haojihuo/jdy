<script setup lang="ts">
import { computed, onMounted, onUnmounted, reactive, ref } from 'vue';
import { onBeforeRouteLeave, useRouter } from 'vue-router';
import { ElMessage, ElMessageBox } from 'element-plus';
import {
  CircleCheckFilled,
  Document,
  DocumentChecked,
  InfoFilled,
  OfficeBuilding,
  Upload,
  View,
} from '@element-plus/icons-vue';
import {
  type CertificationStatus,
  type CompanyCertApplicationDto,
  type CompanyCertHistoryItemDto,
  type CompanyCertMeDto,
  type CompanyCertProfileDto,
  type CompanyCertRecognizeFieldsDto,
  extractCompanyCertErrorMessage,
  fetchCompanyCertApplicationHistory,
  fetchCompanyCertMe,
  recognizeCompanyCertLicense,
  submitCompanyCertApplication,
  uploadCompanyCertLicense,
} from '@/service/api/company-cert';
import { type IndustryCascaderNodeDto, fetchIndustryCascaderOptions } from '@/service/api/industry';
import { fetchOssFileAccessUrl } from '@/service/api/oss';
import { useAuthStore } from '@/store/modules/auth';
import { useAppStore } from '@/store/modules/app';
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
  resolveEnterpriseCertStatusCardTitle,
} from '@/utils/company-cert-detail';
import StandardDialog from '@/components/common/standard-dialog.vue';

defineOptions({ name: 'UserCenterEnterpriseCert' });

const router = useRouter();
const authStore = useAuthStore();
const appStore = useAppStore();

const LICENSE_MAX_BYTES = 2.5 * 1024 * 1024;

const loading = ref(false);
const submitting = ref(false);
const uploading = ref(false);
const recognizing = ref(false);
/** 上传 / 识别 / 提交任一进行中时互斥，避免并发操作 */
const formBusy = computed(() => submitting.value || uploading.value || recognizing.value);
const meData = ref<CompanyCertMeDto | null>(null);
const updateMode = ref(false);
const licenseFileName = ref('');
const licenseInputRef = ref<HTMLInputElement | null>(null);

const historyVisible = ref(false);
const historyLoading = ref(false);
const historyItems = ref<CompanyCertHistoryItemDto[]>([]);
const historyPage = ref(1);
const historyPageSize = ref(10);
const historyTotal = ref(0);
let historyRequestId = 0;
const historyView = ref<'list' | 'detail'>('list');
const historyDetail = ref<CompanyCertHistoryItemDto | null>(null);

type RecognizedFormFieldKey =
  | 'company_name'
  | 'credit_code'
  | 'legal_representative'
  | 'business_scope'
  | 'register_date'
  | 'register_address';

/** 可通过 OCR 一键代入并锁定的字段（不允许手动修改） */
const OCR_LOCKED_FIELDS: RecognizedFormFieldKey[] = [
  'company_name',
  'credit_code',
  'legal_representative',
  'business_scope',
  'register_date',
  'register_address',
];

const OCR_FIELD_LABELS: Record<RecognizedFormFieldKey, string> = {
  company_name: '企业名称',
  credit_code: '统一代码',
  legal_representative: '法定代表人',
  business_scope: '经营范围',
  register_date: '注册时间',
  register_address: '注册地址',
};

/** 企业类型下拉选项（与后端 CompanyCertTypeOptions 保持一致） */
const COMPANY_CERT_TYPE_OPTIONS = [
  '国有企业',
  '集体企业',
  '私营企业',
  '混合所有制企业',
  '外商投资企业',
  '个人独资企业',
  '合伙企业',
  '有限责任公司',
  '股份有限公司',
  '股份制企业',
  '联营企业',
  '非公司制企业',
  '港、澳、台商投资企业',
  '无限公司',
];

/** 识别凭证，提交直认时携带（临时，不写库） */
const ocrToken = ref<string | null>(null);
/** 营业执照预览地址 */
const licensePreviewUrl = ref('');

const industryOptions = ref<IndustryCascaderNodeDto[]>([]);
const industryOptionsLoading = ref(false);

const industryCascaderProps = {
  emitPath: false,
  expandTrigger: 'click' as const,
};

const form = reactive({
  company_name: '',
  credit_code: '',
  license_file_id: null as number | null,
  legal_representative: '',
  enterprise_type: '',
  employee_count: 0,
  business_scope: '',
  register_date: '',
  industry: '',
  register_address: '',
  business_address: '',
  legal_phone: '',
  update_content: '',
});

const certificationStatus = computed<CertificationStatus>(
  () => meData.value?.certification_status ?? authStore.certificationStatus ?? '未认证',
);

const statusCardTitle = computed(() =>
  resolveEnterpriseCertStatusCardTitle(form.company_name || authStore.userInfo.companyName || ''),
);

const isReviewing = computed(
  () => certificationStatus.value === '待审核' || certificationStatus.value === '变更待审核',
);

const isCertified = computed(() => certificationStatus.value === '已认证');

/** 超管可编辑；员工/管理员仅查看（管理员权限落库后再细分） */
const canEditCert = computed(() => (meData.value?.access ?? 'view') === 'edit');

const isShellReadonly = computed(
  () => !canEditCert.value || isReviewing.value || (isCertified.value && !updateMode.value),
);

const savedFormSnapshot = ref<string | null>(null);
const hasUnsavedChanges = computed(
  () =>
    savedFormSnapshot.value !== null &&
    !isShellReadonly.value &&
    (JSON.stringify(form) !== savedFormSnapshot.value || formBusy.value),
);

function markFormSaved() {
  savedFormSnapshot.value = JSON.stringify(form);
}

let leaveConfirmation: Promise<boolean> | null = null;

async function confirmLeaveIfDirty(): Promise<boolean> {
  if (!hasUnsavedChanges.value) return true;
  if (leaveConfirmation) return leaveConfirmation;
  leaveConfirmation = ElMessageBox.confirm(
    formBusy.value
      ? '认证操作正在进行，离开后可能丢失当前填写内容，是否继续？'
      : '当前有未保存的认证资料，离开后将丢失，是否继续？',
    '未保存提醒',
    {
      type: 'warning',
      confirmButtonText: '继续离开',
      cancelButtonText: '继续编辑',
      closeOnClickModal: false,
    },
  )
    .then(() => true)
    .catch(() => false)
    .finally(() => {
      leaveConfirmation = null;
    });
  return leaveConfirmation;
}

function onBeforeUnload(event: BeforeUnloadEvent) {
  if (!hasUnsavedChanges.value) return;
  event.preventDefault();
  event.returnValue = '';
}

onBeforeRouteLeave(confirmLeaveIfDirty);
const unregisterPageReloadGuard = appStore.registerPageReloadGuard(confirmLeaveIfDirty);

function isOcrLockedField(field: string): field is RecognizedFormFieldKey {
  return (OCR_LOCKED_FIELDS as string[]).includes(field);
}

/** OCR 锁定字段始终只读（仅能通过一键代入写入）；其余手填字段在只读态下才禁用 */
function isFormFieldReadonly(field: string): boolean {
  if (isShellReadonly.value) return true;
  return isOcrLockedField(field);
}

const canUseUploadActions = computed(
  () => canEditCert.value && !isReviewing.value && (!isCertified.value || updateMode.value),
);

const showSubmit = computed(() => {
  if (!canEditCert.value) return false;
  if (isReviewing.value) return false;
  if (isCertified.value && !updateMode.value) return false;
  return true;
});

const showUpdateStart = computed(
  () => canEditCert.value && isCertified.value && !updateMode.value && !isReviewing.value,
);

const showUpdateContent = computed(() => updateMode.value);

const statusTagType = computed(() => {
  const status = certificationStatus.value;
  if (status === '待审核' || status === '变更待审核') return 'warning' as const;
  if (status === '已认证') return 'success' as const;
  if (status === '已驳回') return 'danger' as const;
  return 'info' as const;
});

const showHistory = computed(
  () => canEditCert.value && isCertified.value && !updateMode.value && !isReviewing.value,
);

const historyDialogTitle = computed(() =>
  historyView.value === 'detail' && historyDetail.value
    ? `${historyDetail.value.action_label}详情`
    : '企业信息历史记录',
);

const historyReviewInfo = computed(() => {
  if (!historyDetail.value) return null;
  return buildCertReviewInfoDisplay(historyDetail.value, formatDateTime);
});

const statusDesc = computed(() => {
  const status = certificationStatus.value;

  if (!canEditCert.value) {
    if (status === '已认证') {
      return '以下为当前企业认证信息（只读）。如需修改，请联系企业超级管理员。';
    }
    if (status === '未认证') {
      return '企业尚未完成认证。仅企业超级管理员可提交认证，您可查看当前状态。';
    }
    if (status === '待审核' || status === '变更待审核') {
      return '认证申请处理中。您可查看当前信息，提交与更新仅企业超级管理员可操作。';
    }
    if (status === '已驳回') {
      return '上次认证申请已被驳回。请联系企业超级管理员重新提交。';
    }
    return '您可查看企业认证信息；提交与更新仅企业超级管理员可操作。';
  }

  if (status === '待审核') {
    if (CERT_AUDIT_PAUSED) {
      return '您的认证申请处于待审核状态。平台审核功能暂未开通，请耐心等待或联系管理员。';
    }
    return '您的企业认证申请已提交，请等待平台审核。';
  }
  if (status === '变更待审核') {
    if (CERT_AUDIT_PAUSED) {
      return '您的信息变更申请处于待审核状态。平台审核功能暂未开通，请耐心等待或联系管理员。';
    }
    return '您的企业信息变更申请已提交，请等待平台审核。';
  }
  if (status === '已认证') {
    return updateMode.value
      ? '可直接修改手填信息并填写更新说明后提交；若更换营业执照，请重新上传并一键代入。'
      : '以下为当前企业认证信息。如需修改，请点击「更新企业信息」。';
  }
  if (status === '已驳回') {
    const reason = meData.value?.latest_application?.reject_reason;
    const prefix = reason ? `上次申请已被驳回：${reason}。` : '上次申请已被驳回。';
    return `${prefix}请重新上传营业执照并一键代入后提交。`;
  }

  return '上传营业执照并一键代入，提交后即可完成认证。';
});

/** 清空识别凭证（重新上传或重置时调用） */
function resetInputMode() {
  ocrToken.value = null;
}

function applyRecognizedFill(data: CompanyCertRecognizeFieldsDto) {
  let filled = false;

  const applyField = (key: RecognizedFormFieldKey, value: string | undefined) => {
    if (value === undefined) return;
    const trimmed = value.trim();
    form[key] = trimmed;
    if (trimmed !== '') {
      filled = true;
    }
  };

  applyField('company_name', data.company_name);
  applyField('credit_code', data.credit_code);
  applyField('legal_representative', data.legal_representative);
  applyField('business_scope', data.business_scope);
  applyField('register_date', data.register_date);
  applyField('register_address', data.register_address);

  return filled;
}

/** OCR 锁定字段中仍为空的项（用于识别后立刻提示） */
function getMissingOcrFieldLabels(): string[] {
  return OCR_LOCKED_FIELDS.filter((key) => !String(form[key] ?? '').trim()).map(
    (key) => OCR_FIELD_LABELS[key],
  );
}

/** 清空 OCR 锁定字段（重新上传营业执照时，旧识别结果作废） */
function clearOcrLockedFields() {
  OCR_LOCKED_FIELDS.forEach((key) => {
    form[key] = '';
  });
}

function resetForm() {
  form.company_name = '';
  form.credit_code = '';
  form.license_file_id = null;
  form.legal_representative = '';
  form.enterprise_type = '';
  form.employee_count = 0;
  form.business_scope = '';
  form.register_date = '';
  form.industry = '';
  form.register_address = '';
  form.business_address = '';
  form.legal_phone = '';
  form.update_content = '';
  licenseFileName.value = '';
  licensePreviewUrl.value = '';
  resetInputMode();
}

function resolveCurrentCompanyName(data: CompanyCertMeDto | null | undefined): string {
  return data?.company_name?.trim() || authStore.userInfo.companyName?.trim() || '';
}

function applyCertFields(
  source: CompanyCertProfileDto | CompanyCertApplicationDto | null | undefined,
  companyName = '',
) {
  resetForm();
  form.company_name = companyName;
  if (!source) {
    markFormSaved();
    return;
  }

  form.credit_code = source.credit_code ?? '';
  form.license_file_id = source.license_file_id;
  form.legal_representative = source.legal_representative ?? '';
  form.enterprise_type = source.enterprise_type ?? '';
  form.employee_count = normalizeEmployeeCount(source.employee_count ?? 0);
  form.business_scope = source.business_scope ?? '';
  form.register_date = source.register_date ?? '';
  form.industry = source.industry ?? '';
  form.register_address = source.register_address ?? '';
  form.business_address = source.business_address ?? '';
  form.legal_phone = source.legal_phone ?? '';

  if (form.license_file_id) {
    loadLicensePreview(form.license_file_id);
  }
  markFormSaved();
}

async function loadLicensePreview(fileId: number) {
  try {
    const url = await fetchOssFileAccessUrl(fileId);
    if (fileId === form.license_file_id) {
      licensePreviewUrl.value = url;
    }
  } catch {
    // 预览地址获取失败时静默降级，仅不展示预览图
  }
}

function populateFormFromMe(data: CompanyCertMeDto) {
  updateMode.value = false;
  const companyName = resolveCurrentCompanyName(data);

  if (data.pending_application) {
    applyCertFields(data.pending_application, companyName);
    return;
  }

  if (data.certification_status === '已认证' && data.profile) {
    applyCertFields(data.profile, companyName);
    return;
  }

  if (data.certification_status === '已驳回' && data.latest_application) {
    applyCertFields(data.latest_application, companyName);
    return;
  }

  applyCertFields(null, companyName);
}

/** 进入页面或提交成功后刷新资料，并同步右上角菜单文案。 */
async function loadMe() {
  loading.value = true;
  try {
    const data = await fetchCompanyCertMe();
    meData.value = data;
    await authStore.syncCompanyCertSessionFromMe(data);
    populateFormFromMe(data);
  } catch (error) {
    toastError(extractCompanyCertErrorMessage(error));
  } finally {
    loading.value = false;
  }
}

async function ensureIndustryOptions() {
  if (industryOptions.value.length || industryOptionsLoading.value) return;
  industryOptionsLoading.value = true;
  try {
    industryOptions.value = await fetchIndustryCascaderOptions();
  } catch {
    toastError('行业字典加载失败，请稍后重试');
  } finally {
    industryOptionsLoading.value = false;
  }
}

let activeToast: ReturnType<typeof ElMessage> | null = null;

function showToast(type: 'warning' | 'success' | 'error', message: string) {
  // 认证表单会连续弹出校验结果，只保留最新一条，避免叠成一串。
  activeToast?.close();
  activeToast = ElMessage({ type, message, grouping: false });
}

function toastWarning(message: string) {
  showToast('warning', message);
}

function toastSuccess(message: string) {
  showToast('success', message);
}

function toastError(message: string) {
  showToast('error', message);
}

function handleRecognize() {
  if (formBusy.value) return;
  if (!canEditCert.value) {
    toastWarning('仅企业超级管理员可识别营业执照');
    return;
  }
  if (!form.license_file_id) {
    toastWarning('请先上传营业执照');
    return;
  }

  recognizeLicense();
}

async function recognizeLicense() {
  if (!form.license_file_id || recognizing.value) return;

  const fileId = form.license_file_id;
  recognizing.value = true;
  try {
    const result = await recognizeCompanyCertLicense(fileId);
    if (fileId !== form.license_file_id) return;

    const filledAny = applyRecognizedFill(result.fields);
    const missingLabels = getMissingOcrFieldLabels();

    if (!filledAny || missingLabels.length > 0) {
      // 识别字段只读，缺项无法手补；作废凭证，要求重新上传更清晰执照
      ocrToken.value = null;
      toastWarning(
        missingLabels.length > 0
          ? `识别结果不完整，缺少：${missingLabels.join('、')}。请重新上传更清晰的营业执照`
          : '未能从营业执照识别到有效信息，请更换更清晰的图片重试',
      );
      return;
    }

    ocrToken.value = result.ocr_token ?? null;
    toastSuccess('识别完成，已填入字段已锁定，可补充其他手填信息后提交');
  } catch (error) {
    toastError(extractCompanyCertErrorMessage(error));
  } finally {
    recognizing.value = false;
  }
}

function handleUpdateStart() {
  if (!canEditCert.value) {
    toastWarning('仅企业超级管理员可更新企业认证');
    return;
  }
  updateMode.value = true;
  resetInputMode();
  if (meData.value?.profile) {
    applyCertFields(meData.value.profile, resolveCurrentCompanyName(meData.value));
  }
}

function normalizeEmployeeCount(value: unknown): number {
  if (typeof value === 'number' && Number.isFinite(value)) {
    return Math.max(0, Math.floor(value));
  }
  const parsed = Number.parseInt(String(value ?? '').replace(/[^\d]/g, ''), 10);
  if (!Number.isFinite(parsed) || parsed < 0) return 0;
  return parsed;
}

function onEmployeeCountChange(value: number | undefined) {
  if (isFormFieldReadonly('employee_count') || formBusy.value) return;
  form.employee_count = normalizeEmployeeCount(value);
}

async function handleLicenseChange(event: Event) {
  const input = event.target as HTMLInputElement;
  const file = input.files?.[0];
  input.value = '';
  if (!file || formBusy.value) return;

  const isImage = ['image/jpeg', 'image/png', 'image/jpg'].includes(file.type);
  if (!isImage) {
    toastWarning('只能上传 jpg/png 图片');
    return;
  }
  if (file.size > LICENSE_MAX_BYTES) {
    toastWarning('图片大小不能超过 2.5MB');
    return;
  }

  uploading.value = true;
  try {
    const record = await uploadCompanyCertLicense(file);
    form.license_file_id = record.id;
    licenseFileName.value = record.origin_filename || file.name;
    // 重新上传营业执照后，旧识别结果与凭证作废，需重新一键代入
    resetInputMode();
    clearOcrLockedFields();
    licensePreviewUrl.value = '';
    loadLicensePreview(record.id);
    toastSuccess('营业执照上传成功，请点击一键代入识别信息');
  } catch (error) {
    toastError(extractCompanyCertErrorMessage(error));
  } finally {
    uploading.value = false;
  }
}

function triggerLicenseUpload() {
  if (!canUseUploadActions.value || formBusy.value) return;
  licenseInputRef.value?.click();
}

/** 更新场景下是否未更换营业执照（可只改手填字段，无需一键代入） */
function isLicenseUnchangedInUpdate(): boolean {
  if (!updateMode.value) return false;
  const profileLicenseId = meData.value?.profile?.license_file_id ?? null;
  return form.license_file_id !== null && form.license_file_id === profileLicenseId;
}

/** 是否必须走 OCR：首次认证，或更新时更换了执照 */
function needsOcrBeforeSubmit(): boolean {
  return !isLicenseUnchangedInUpdate();
}

/** 提交前校验：换执照/首次认证须 OCR；未换执照的更新只校验手填与更新说明 */
function validateSubmitForm(): boolean {
  if (!form.license_file_id) {
    toastWarning('请先上传营业执照');
    return false;
  }
  if (needsOcrBeforeSubmit()) {
    if (!ocrToken.value) {
      toastWarning('请点击一键代入识别营业执照后再提交');
      return false;
    }
    const ocrRequiredMissing = OCR_LOCKED_FIELDS.some((key) => !String(form[key] ?? '').trim());
    if (ocrRequiredMissing) {
      toastWarning('识别结果不完整，请重新上传更清晰的营业执照');
      return false;
    }
  }
  if (updateMode.value && !form.update_content.trim()) {
    toastWarning('请填写更新内容');
    return false;
  }
  const legalPhone = form.legal_phone.trim();
  if (legalPhone && !/^[0-9]{11}$/.test(legalPhone)) {
    toastWarning('法人手机号须为11位数字');
    return false;
  }
  form.employee_count = normalizeEmployeeCount(form.employee_count);
  return true;
}

function showSubmitSuccessToast(action: 'first_cert' | 'update_info', usedOcr: boolean) {
  if (action === 'update_info') {
    toastSuccess(usedOcr ? '企业信息已通过营业执照识别直接更新。' : '企业信息已更新。');
    return;
  }
  toastSuccess('营业执照识别成功，企业已认证。');
}

async function handleSubmit() {
  if (!canEditCert.value) {
    toastWarning('仅企业超级管理员可提交企业认证');
    return;
  }
  if (formBusy.value) return;
  if (!validateSubmitForm()) return;

  const action: 'first_cert' | 'update_info' = updateMode.value ? 'update_info' : 'first_cert';
  const usedOcr = needsOcrBeforeSubmit();
  const submittedFormSnapshot = JSON.stringify(form);

  submitting.value = true;
  try {
    await submitCompanyCertApplication({
      action,
      source: usedOcr ? 'recognized' : 'manual',
      license_file_id: form.license_file_id as number,
      ocr_token: usedOcr ? (ocrToken.value ?? undefined) : undefined,
      company_name: form.company_name.trim(),
      credit_code: form.credit_code.trim(),
      legal_representative: form.legal_representative.trim(),
      enterprise_type: form.enterprise_type.trim(),
      employee_count: form.employee_count,
      business_scope: form.business_scope.trim(),
      register_date: form.register_date.trim(),
      industry: form.industry.trim(),
      register_address: form.register_address.trim(),
      business_address: form.business_address.trim(),
      legal_phone: form.legal_phone.trim(),
      update_content: updateMode.value ? form.update_content.trim() : undefined,
    });

    ocrToken.value = null;
    savedFormSnapshot.value = submittedFormSnapshot;
    await loadMe();
    showSubmitSuccessToast(action, usedOcr);
  } catch (error) {
    toastError(extractCompanyCertErrorMessage(error));
  } finally {
    submitting.value = false;
  }
}

function historyStatusClass(label: string) {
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

function closeHistoryModal() {
  historyRequestId += 1;
  historyVisible.value = false;
  historyLoading.value = false;
  historyView.value = 'list';
  historyDetail.value = null;
}

async function handleHistory() {
  historyVisible.value = true;
  historyView.value = 'list';
  historyDetail.value = null;
  historyPage.value = 1;
  historyItems.value = [];
  historyTotal.value = 0;
  await loadHistoryPage(1);
}

/** 请求成功后再切换页码，失败时保留原页，忽略已关闭弹窗或被替代的请求。 */
async function loadHistoryPage(page: number, pageSize = historyPageSize.value) {
  historyRequestId += 1;
  const requestId = historyRequestId;
  historyLoading.value = true;
  try {
    let res = await fetchCompanyCertApplicationHistory({ page, per_page: pageSize });
    if (requestId !== historyRequestId || !historyVisible.value) return;
    const maxPage = Math.max(1, Math.ceil(res.total / pageSize));
    if (page > maxPage) {
      res = await fetchCompanyCertApplicationHistory({ page: maxPage, per_page: pageSize });
      if (requestId !== historyRequestId || !historyVisible.value) return;
    }
    historyItems.value = res.items;
    historyTotal.value = res.total;
    historyPage.value = res.page;
    historyPageSize.value = res.per_page;
  } catch (error) {
    if (requestId !== historyRequestId || !historyVisible.value) return;
    toastError(extractCompanyCertErrorMessage(error));
  } finally {
    if (requestId === historyRequestId) historyLoading.value = false;
  }
}

function handleHistoryPageChange(page: number) {
  if (!historyLoading.value) loadHistoryPage(page);
}

function handleHistoryPageSizeChange(pageSize: number) {
  if (!historyLoading.value) loadHistoryPage(1, pageSize);
}

function openHistoryDetail(record: CompanyCertHistoryItemDto) {
  historyDetail.value = record;
  historyView.value = 'detail';
}

function backToHistoryList() {
  historyView.value = 'list';
  historyDetail.value = null;
}

function handleCancel() {
  if (updateMode.value && meData.value) {
    updateMode.value = false;
    populateFormFromMe(meData.value);
    return;
  }
  router.back();
}

onMounted(() => {
  window.addEventListener('beforeunload', onBeforeUnload);
  loadMe();
  ensureIndustryOptions();
});

onUnmounted(() => {
  window.removeEventListener('beforeunload', onBeforeUnload);
  unregisterPageReloadGuard();
});
</script>

<template>
  <div class="enterprise-cert-page h-full min-h-0 w-full flex flex-col flex-1 overflow-hidden">
    <section class="enterprise-cert-page__card min-h-0 flex flex-col flex-1 overflow-hidden">
      <div v-loading="loading" class="enterprise-cert-page__body min-h-0 flex-1 overflow-y-auto">
        <h1 class="enterprise-cert-page__heading">企业认证</h1>
        <header class="enterprise-cert-page__status">
          <div class="min-w-0">
            <div class="enterprise-cert-page__status-title">{{ statusCardTitle }}</div>
            <div class="enterprise-cert-page__status-desc">{{ statusDesc }}</div>
          </div>
          <ElTag class="enterprise-cert-page__status-tag" :type="statusTagType" effect="light">
            <ElIcon v-if="isCertified"><CircleCheckFilled /></ElIcon>
            {{ certificationStatus }}
          </ElTag>
        </header>

        <ElForm
          class="enterprise-cert-page__form"
          :class="{ 'is-editing': !isShellReadonly }"
          label-position="right"
          label-width="108px"
          @submit.prevent
        >
          <section class="enterprise-cert-page__section enterprise-cert-page__section--license">
            <div class="enterprise-cert-page__section-header">
              <h2 class="enterprise-cert-page__section-title">
                <ElIcon><DocumentChecked /></ElIcon>
                营业执照
              </h2>
              <p v-if="canUseUploadActions" class="enterprise-cert-page__section-desc">
                请上传最新的营业执照图片，支持 JPG/PNG 格式，大小不超过 2.5MB。
              </p>
            </div>
            <div
              class="enterprise-cert-page__license"
              :class="{ 'is-readonly': !canUseUploadActions }"
            >
              <div class="enterprise-cert-page__license-media">
                <div
                  v-if="licenseFileName || !form.license_file_id || !licensePreviewUrl"
                  class="enterprise-cert-page__license-path"
                >
                  <span v-if="licenseFileName">{{ licenseFileName }}</span>
                  <span v-else-if="!form.license_file_id">
                    {{ canUseUploadActions ? '请先上传营业执照' : '暂无营业执照' }}
                  </span>
                  <span
                    v-if="form.license_file_id && !licensePreviewUrl"
                    class="enterprise-cert-page__license-ok"
                  >
                    已上传
                  </span>
                </div>
                <div v-if="licensePreviewUrl" class="enterprise-cert-page__preview">
                  <ElImage
                    :src="licensePreviewUrl"
                    :preview-src-list="[licensePreviewUrl]"
                    preview-teleported
                    fit="contain"
                    class="enterprise-cert-page__preview-img"
                  />
                  <div class="enterprise-cert-page__preview-tip">
                    <ElIcon><View /></ElIcon>
                    <template v-if="canUseUploadActions">
                      <span class="enterprise-cert-page__license-ok">已上传，</span>
                      <span>点击图片可放大预览</span>
                    </template>
                    <span v-else>点击查看大图</span>
                  </div>
                </div>
              </div>
              <div v-if="canUseUploadActions" class="enterprise-cert-page__upload">
                <ElButton
                  type="primary"
                  :disabled="formBusy"
                  :loading="uploading"
                  :icon="Upload"
                  @click="triggerLicenseUpload"
                >
                  上传营业执照
                </ElButton>
                <ElButton
                  type="warning"
                  :disabled="!form.license_file_id || formBusy"
                  :loading="recognizing"
                  :icon="Document"
                  @click="handleRecognize"
                >
                  一键代入
                </ElButton>
                <span class="enterprise-cert-page__upload-tip">
                  <ElIcon><InfoFilled /></ElIcon>
                  <span>仅支持 JPG/PNG，大小不超过 2.5MB</span>
                </span>
              </div>
              <div v-else class="enterprise-cert-page__license-summary">
                <div class="enterprise-cert-page__summary-header">
                  <h3 class="enterprise-cert-page__summary-title">
                    {{ form.company_name || authStore.userInfo.companyName || '企业认证资料' }}
                  </h3>
                  <ElTag :type="statusTagType" effect="light">{{ certificationStatus }}</ElTag>
                </div>
                <dl class="enterprise-cert-page__summary-fields">
                  <dt>统一社会信用代码</dt>
                  <dd>{{ form.credit_code || '—' }}</dd>
                  <dt>法定代表人</dt>
                  <dd>{{ form.legal_representative || '—' }}</dd>
                </dl>
              </div>
              <input
                ref="licenseInputRef"
                type="file"
                accept="image/png,image/jpeg"
                class="enterprise-cert-page__file"
                @change="handleLicenseChange"
              />
            </div>
          </section>
          <section class="enterprise-cert-page__section">
            <div class="enterprise-cert-page__section-header">
              <h2 class="enterprise-cert-page__section-title">
                <ElIcon><OfficeBuilding /></ElIcon>
                企业信息
              </h2>
            </div>
            <div class="enterprise-cert-page__grid">
              <ElFormItem label="企业名称">
                <ElInput
                  v-model="form.company_name"
                  placeholder="请填写企业名称"
                  :readonly="isFormFieldReadonly('company_name')"
                />
              </ElFormItem>

              <ElFormItem label="法定代表人">
                <ElInput
                  v-model="form.legal_representative"
                  :readonly="isFormFieldReadonly('legal_representative')"
                />
              </ElFormItem>

              <ElFormItem label="类型">
                <ElInput v-if="isShellReadonly" :model-value="form.enterprise_type" readonly />
                <ElSelect
                  v-else
                  v-model="form.enterprise_type"
                  class="enterprise-cert-page__control"
                  placeholder="请选择类型"
                  clearable
                >
                  <ElOption
                    v-for="option in COMPANY_CERT_TYPE_OPTIONS"
                    :key="option"
                    :label="option"
                    :value="option"
                  />
                </ElSelect>
              </ElFormItem>

              <ElFormItem label="企业人数">
                <ElInput
                  v-if="isShellReadonly"
                  :model-value="String(form.employee_count)"
                  readonly
                />
                <ElInputNumber
                  v-else
                  class="enterprise-cert-page__number"
                  :model-value="form.employee_count"
                  :min="0"
                  :step="1"
                  :precision="0"
                  :disabled="formBusy"
                  controls-position="right"
                  @update:model-value="onEmployeeCountChange"
                />
              </ElFormItem>

              <ElFormItem label="统一代码">
                <ElInput
                  v-model="form.credit_code"
                  maxlength="32"
                  :readonly="isFormFieldReadonly('credit_code')"
                />
              </ElFormItem>

              <ElFormItem class="is-full is-top" label="经营范围">
                <ElInput
                  v-model="form.business_scope"
                  type="textarea"
                  :rows="4"
                  resize="vertical"
                  :readonly="isFormFieldReadonly('business_scope')"
                />
              </ElFormItem>

              <ElFormItem label="注册时间">
                <ElDatePicker
                  v-if="!isFormFieldReadonly('register_date')"
                  v-model="form.register_date"
                  class="enterprise-cert-page__control"
                  type="date"
                  value-format="YYYY-MM-DD"
                  format="YYYY-MM-DD"
                  placeholder="选择日期"
                  clearable
                  :editable="false"
                />
                <ElInput v-else :model-value="form.register_date" readonly />
              </ElFormItem>

              <ElFormItem label="所属行业">
                <ElInput v-if="isShellReadonly" :model-value="form.industry" readonly />
                <ElCascader
                  v-else
                  v-model="form.industry"
                  class="enterprise-cert-page__control"
                  :options="industryOptions"
                  :props="industryCascaderProps"
                  filterable
                  clearable
                  :loading="industryOptionsLoading"
                  placeholder="请选择所属行业"
                />
              </ElFormItem>

              <ElFormItem class="is-full" label="注册地址">
                <ElInput
                  v-model="form.register_address"
                  :readonly="isFormFieldReadonly('register_address')"
                />
              </ElFormItem>

              <ElFormItem class="is-full" label="经营地址">
                <ElInput
                  v-model="form.business_address"
                  maxlength="512"
                  placeholder="请填写经营地址"
                  :readonly="isFormFieldReadonly('business_address')"
                />
              </ElFormItem>

              <ElFormItem label="法人手机号">
                <ElInput
                  v-model="form.legal_phone"
                  maxlength="32"
                  placeholder="请填写法人手机号"
                  :readonly="isFormFieldReadonly('legal_phone')"
                />
              </ElFormItem>

              <ElFormItem v-if="showUpdateContent" class="is-full is-top" label="更新内容" required>
                <ElInput
                  v-model="form.update_content"
                  type="textarea"
                  :rows="4"
                  resize="vertical"
                  placeholder="请填写本次更新了哪些企业信息"
                />
              </ElFormItem>
            </div>

            <div v-if="canEditCert" class="enterprise-cert-page__actions">
              <ElButton
                v-if="showSubmit"
                type="primary"
                :loading="submitting"
                :disabled="formBusy"
                @click="handleSubmit"
              >
                {{ updateMode ? '提交更新' : '提交' }}
              </ElButton>
              <ElButton v-if="showUpdateStart" type="primary" @click="handleUpdateStart">
                更新企业信息
              </ElButton>
              <ElButton v-if="showHistory" @click="handleHistory">历史记录</ElButton>
              <ElButton v-if="!isShellReadonly" @click="handleCancel">取消</ElButton>
            </div>
          </section>
        </ElForm>
      </div>
    </section>

    <StandardDialog
      v-model="historyVisible"
      :title="historyDialogTitle"
      width="min(980px, calc(100vw - 32px))"
      class="enterprise-cert-history-dialog"
      @closed="closeHistoryModal"
    >
      <div
        v-loading="historyLoading"
        class="history-dialog-body"
        :class="{ 'is-list': historyView === 'list' }"
      >
        <template v-if="historyView === 'list'">
          <table v-if="historyItems.length" class="history-table">
            <thead>
              <tr>
                <th>操作时间</th>
                <th>操作类型</th>
                <th>提交方式</th>
                <th>审核状态</th>
                <th>更新内容</th>
                <th>提交账号</th>
                <th>操作</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="record in historyItems" :key="record.id">
                <td>{{ formatDateTime(record.submitted_at) }}</td>
                <td>{{ record.action_label }}</td>
                <td>{{ record.source_label }}</td>
                <td>
                  <span
                    class="history-tag"
                    :class="historyStatusClass(record.application_status_label)"
                  >
                    {{ record.application_status_label }}
                  </span>
                </td>
                <td>{{ record.update_content || '-' }}</td>
                <td>{{ record.applicant_account || '-' }}</td>
                <td>
                  <button
                    type="button"
                    class="history-detail-btn"
                    @click="openHistoryDetail(record)"
                  >
                    查看详情
                  </button>
                </td>
              </tr>
            </tbody>
          </table>
          <div v-else class="history-empty">
            <div class="history-empty__title">暂无历史记录</div>
            <div class="history-empty__desc">首次认证或企业信息更新后会在这里留痕。</div>
          </div>
        </template>

        <div v-else-if="historyDetail" class="history-detail-grid">
          <div class="history-detail-item">
            <div class="history-detail-label">操作类型</div>
            <div class="history-detail-value">{{ historyDetail.action_label }}</div>
          </div>
          <div class="history-detail-item">
            <div class="history-detail-label">提交方式</div>
            <div class="history-detail-value">{{ historyDetail.source_label }}</div>
          </div>
          <div class="history-detail-item">
            <div class="history-detail-label">审核状态</div>
            <div class="history-detail-value">{{ historyDetail.application_status_label }}</div>
          </div>
          <div class="history-detail-item">
            <div class="history-detail-label">操作时间</div>
            <div class="history-detail-value">
              {{ formatDateTime(historyDetail.submitted_at) }}
            </div>
          </div>
          <div class="history-detail-item">
            <div class="history-detail-label">提交账号</div>
            <div class="history-detail-value">{{ historyDetail.applicant_account || '-' }}</div>
          </div>
          <div v-if="historyDetail.update_content" class="history-detail-item wide">
            <div class="history-detail-label">更新内容</div>
            <div class="history-detail-value">{{ historyDetail.update_content }}</div>
          </div>
          <div class="history-detail-item">
            <div class="history-detail-label">企业名称</div>
            <div class="history-detail-value">
              {{ formatCertFieldValue(historyDetail.company_name) }}
              <span v-if="hasCertCompanyNameChange(historyDetail)" class="history-detail-before">
                变更前：{{
                  formatCertFieldValue(getCertBeforeCompanyName(historyDetail.before_snapshot))
                }}
              </span>
            </div>
          </div>
          <div class="history-detail-item">
            <div class="history-detail-label">统一代码</div>
            <div class="history-detail-value">
              {{ formatCertFieldValue(historyDetail.credit_code) }}
              <span
                v-if="hasCertFieldChange(historyDetail, 'credit_code', historyDetail.credit_code)"
                class="history-detail-before"
              >
                变更前：{{
                  formatCertFieldValue(
                    getCertBeforeValue(historyDetail.before_snapshot, 'credit_code'),
                  )
                }}
              </span>
            </div>
          </div>
          <div class="history-detail-item wide">
            <div class="history-detail-label">营业执照</div>
            <div class="history-detail-value">
              {{ formatCertLicenseValue(historyDetail.license_file_id) }}
              <span
                v-if="
                  hasCertFieldChange(
                    historyDetail,
                    'license_file_id',
                    historyDetail.license_file_id,
                  )
                "
                class="history-detail-before"
              >
                变更前：{{
                  formatCertLicenseValue(
                    getCertBeforeValue(historyDetail.before_snapshot, 'license_file_id'),
                  )
                }}
              </span>
            </div>
          </div>
          <div
            v-for="field in CERT_PROFILE_DETAIL_FIELDS"
            :key="field.key"
            class="history-detail-item"
            :class="{ wide: field.wide }"
          >
            <div class="history-detail-label">{{ field.label }}</div>
            <div class="history-detail-value">
              {{ formatCertFieldValue(getCertFieldValue(historyDetail, field.key)) }}
              <span
                v-if="
                  hasCertFieldChange(
                    historyDetail,
                    field.key,
                    getCertFieldValue(historyDetail, field.key),
                  )
                "
                class="history-detail-before"
              >
                变更前：{{
                  formatCertFieldValue(getCertBeforeValue(historyDetail.before_snapshot, field.key))
                }}
              </span>
            </div>
          </div>
          <div class="history-detail-item wide history-review-block">
            <div class="history-detail-label">审核信息</div>
            <div v-if="historyReviewInfo" class="history-review-info">
              <div class="history-review-row">
                <span class="history-review-key">审核结果</span>
                <span
                  class="history-review-result"
                  :class="historyReviewInfo.resultStatus || undefined"
                >
                  {{ historyReviewInfo.result }}
                </span>
              </div>
              <div class="history-review-row">
                <span class="history-review-key">审核人</span>
                <span class="history-review-value">{{ historyReviewInfo.reviewer }}</span>
              </div>
              <div class="history-review-row">
                <span class="history-review-key">审核时间</span>
                <span class="history-review-value">{{ historyReviewInfo.reviewedAt }}</span>
              </div>
              <div v-if="historyReviewInfo.rejectReason" class="history-review-row">
                <span class="history-review-key">驳回原因</span>
                <span class="history-review-value history-review-reason">
                  {{ historyReviewInfo.rejectReason }}
                </span>
              </div>
            </div>
            <div v-else class="history-detail-value">-</div>
          </div>
        </div>
      </div>

      <template v-if="historyView === 'detail' || historyTotal > 0" #footer>
        <button
          v-if="historyView === 'detail'"
          type="button"
          class="history-back-btn"
          @click="backToHistoryList"
        >
          返回列表
        </button>
        <div v-else class="history-pagination">
          <ElPagination
            :current-page="historyPage"
            :page-size="historyPageSize"
            :page-sizes="[10, 20, 50]"
            :total="historyTotal"
            :pager-count="5"
            :disabled="historyLoading"
            layout="total, sizes, prev, pager, next, jumper"
            @current-change="handleHistoryPageChange"
            @size-change="handleHistoryPageSizeChange"
          />
        </div>
      </template>
    </StandardDialog>
  </div>
</template>

<style scoped lang="scss">
.enterprise-cert-page__card {
  width: 100%;
  padding: 24px;
  background: #fff;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 12px;
}

.enterprise-cert-page__body {
  min-width: 0;
}

.enterprise-cert-page__heading {
  display: flex;
  align-items: center;
  gap: 12px;
  margin: 0 0 16px;
  font-size: 20px;
  font-weight: 600;
  line-height: 28px;
  color: var(--el-text-color-primary);

  &::before {
    width: 4px;
    height: 24px;
    content: '';
    background: var(--el-color-primary);
    border-radius: 4px;
  }
}

.enterprise-cert-page__status {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto;
  gap: 12px;
  align-items: center;
  margin-bottom: 20px;
  padding: 0 0 0 16px;
}

.enterprise-cert-page__status-title {
  font-size: 18px;
  font-weight: 600;
  line-height: 1.4;
  color: var(--el-text-color-primary);
  overflow-wrap: anywhere;
}

.enterprise-cert-page__status-desc {
  margin-top: 6px;
  font-size: 13px;
  font-weight: 400;
  line-height: 1.6;
  color: var(--el-text-color-secondary);
  overflow-wrap: anywhere;
}

.enterprise-cert-page__status-tag {
  justify-self: end;
  height: 36px;
  padding: 0 14px;
  border: 0;
  border-radius: 8px;
  font-size: 14px;

  :deep(.el-tag__content) {
    display: flex;
    align-items: center;
    gap: 8px;
  }
}

.enterprise-cert-page__section {
  padding: 18px 20px 0;
  margin-bottom: 16px;
  border: 1px solid #e7edf6;
  border-radius: 10px;
}

.enterprise-cert-page__section--license {
  padding-bottom: 16px;
  background: linear-gradient(135deg, #fbfdff, #f8fbff);
}

.enterprise-cert-page__section-header {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px 20px;
  margin-bottom: 16px;
}

.enterprise-cert-page__section-title {
  display: flex;
  align-items: center;
  gap: 10px;
  margin: 0;
  font-size: 16px;
  font-weight: 600;
  line-height: 24px;
  color: var(--el-text-color-primary);

  .el-icon {
    font-size: 24px;
    color: var(--el-color-primary);
  }
}

.enterprise-cert-page__section-desc {
  margin: 0;
  font-size: 13px;
  line-height: 1.6;
  color: var(--el-text-color-secondary);
}

.enterprise-cert-page__form {
  container-type: inline-size;

  :deep(.el-form-item) {
    margin-bottom: 16px;
  }

  :deep(.el-form-item__label) {
    height: 38px;
    font-size: 14px;
    font-weight: 400;
    line-height: 38px;
    color: var(--el-text-color-regular);
  }

  :deep(.el-input__wrapper),
  :deep(.el-select__wrapper) {
    min-height: 38px;
    border-radius: var(--cube-form-control-radius);
    box-shadow: var(--cube-form-control-inset-shadow);
  }

  :deep(.el-input__wrapper:hover),
  :deep(.el-select__wrapper:hover) {
    box-shadow: var(--cube-form-control-inset-shadow-hover);
  }

  :deep(.el-input__wrapper.is-focus),
  :deep(.el-select__wrapper.is-focused) {
    box-shadow: 0 0 0 1px var(--cube-form-accent, var(--el-color-primary)) inset;
  }

  :deep(.el-textarea__inner) {
    font-size: 14px;
    line-height: 1.6;
    border-radius: var(--cube-form-control-radius);
    box-shadow: var(--cube-form-control-inset-shadow);
  }

  :deep(.el-input__inner),
  :deep(.el-select__placeholder),
  :deep(.el-select__selected-item) {
    font-size: 14px;
    font-weight: 400;
  }

  // 填写时用浅灰底区分 OCR 锁定字段，保留文本选择和复制。
  &.is-editing {
    :deep(.el-input__wrapper:has(.el-input__inner[readonly])),
    :deep(.el-textarea__inner[readonly]) {
      background-color: var(--el-fill-color-light, #f5f7fa);
      box-shadow: var(--cube-form-control-inset-shadow);
    }
  }
}

.enterprise-cert-page__grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  column-gap: 40px;
}

.enterprise-cert-page__grid .is-full {
  grid-column: 1 / -1;
}

.enterprise-cert-page__form :deep(.is-top) {
  align-items: flex-start;
}

.enterprise-cert-page__form :deep(.is-top .el-form-item__label) {
  height: auto;
  padding-top: 8px;
  line-height: 22px;
}

.enterprise-cert-page__control {
  width: 100%;
}

.enterprise-cert-page__license {
  display: grid;
  grid-template-columns: minmax(0, 1.7fr) minmax(240px, 1fr);
  gap: 20px;
  align-items: stretch;
  width: 100%;
  min-width: 0;

  &.is-readonly {
    grid-template-columns: minmax(0, 300px) minmax(0, 1fr);
    gap: 24px;
    align-items: center;

    .enterprise-cert-page__license-media {
      min-height: 0;
      padding: 0;
      background: transparent;
      border: 0;
    }

    .enterprise-cert-page__preview {
      max-width: 300px;
    }
  }
}

.enterprise-cert-page__license-summary {
  min-width: 0;
  padding: 8px 12px;
}

.enterprise-cert-page__summary-header {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 12px;
  margin-bottom: 20px;
}

.enterprise-cert-page__summary-title {
  margin: 0;
  font-size: 16px;
  font-weight: 600;
  line-height: 1.5;
  color: var(--el-text-color-primary);
  overflow-wrap: anywhere;
}

.enterprise-cert-page__summary-fields {
  display: grid;
  grid-template-columns: 130px minmax(0, 1fr);
  gap: 14px 16px;
  margin: 0;
  font-size: 14px;
  line-height: 1.6;

  dt {
    color: var(--el-text-color-secondary);
  }

  dd {
    margin: 0;
    color: var(--el-text-color-regular);
    overflow-wrap: anywhere;
  }
}

.enterprise-cert-page__license-media {
  display: flex;
  flex-direction: column;
  gap: 10px;
  align-items: center;
  justify-content: center;
  width: 100%;
  min-width: 0;
  min-height: 240px;
  padding: 12px;
  background: #f5f8fc;
  border: 1px solid #e9eff7;
  border-radius: 8px;
}

.enterprise-cert-page__upload {
  display: flex;
  flex-direction: column;
  gap: 12px;
  align-items: stretch;
  padding: 22px;
  background: #f1f6fd;
  border-radius: 8px;

  :deep(.el-button) {
    width: 100%;
    min-height: 44px;
    font-size: 16px;
    border-radius: 7px;
  }

  :deep(.el-button + .el-button) {
    margin-left: 0;
  }
}

.enterprise-cert-page__upload-tip {
  display: flex;
  align-items: flex-start;
  gap: 8px;
  margin-top: 6px;
  font-size: 13px;
  font-weight: 400;
  line-height: 1.5;
  color: var(--el-text-color-secondary);

  .el-icon {
    flex: none;
    margin-top: 2px;
    font-size: 16px;
  }
}

.enterprise-cert-page__file {
  display: none;
}

.enterprise-cert-page__license-path {
  display: flex;
  gap: 10px;
  align-items: center;
  min-width: 0;
  font-size: 13px;
  font-weight: 400;
  line-height: 1.5;
  color: var(--el-text-color-regular);
  overflow-wrap: anywhere;
  justify-content: center;
}

.enterprise-cert-page__license-ok {
  flex: none;
  color: var(--el-color-success);
}

.enterprise-cert-page__preview {
  display: flex;
  flex-direction: column;
  gap: 8px;
  width: 100%;
  max-width: 360px;
}

.enterprise-cert-page__preview-img {
  width: 100%;
  aspect-ratio: 3 / 2;
  padding: 8px;
  background: #fff;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: var(--cube-form-control-radius, 6px);
  cursor: zoom-in;

  :deep(.el-image__inner) {
    width: 100%;
    height: 100%;
  }
}

.enterprise-cert-page__preview-tip {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: center;
  gap: 4px;
  font-size: 12px;
  font-weight: 400;
  line-height: 1.5;
  color: var(--el-color-success);
}

.enterprise-cert-page__number {
  width: 180px;
  max-width: 100%;
}

.enterprise-cert-page__actions {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
  justify-content: flex-end;
  padding: 8px 0 20px;
}

@media (max-width: 960px) {
  .enterprise-cert-page__license {
    grid-template-columns: minmax(0, 1fr);
    gap: 12px;
  }

  .enterprise-cert-page__upload {
    flex-direction: row;
    flex-wrap: wrap;
    align-items: center;
    padding: 16px;

    :deep(.el-button) {
      flex: 1 1 140px;
      width: auto;
    }
  }

  .enterprise-cert-page__upload-tip {
    flex-basis: 100%;
  }

  .enterprise-cert-page__card {
    padding: 20px 16px;
  }

  .enterprise-cert-page__section {
    padding: 16px 12px 0;
  }

  .enterprise-cert-page__section--license {
    padding-bottom: 12px;
  }

  .enterprise-cert-page__grid {
    grid-template-columns: minmax(0, 1fr);
  }

  .enterprise-cert-page__grid .is-full {
    grid-column: auto;
  }

  .enterprise-cert-page__form {
    :deep(.el-form-item) {
      flex-direction: column;
    }

    :deep(.el-form-item__label) {
      justify-content: flex-start;
      width: 100% !important;
      height: auto;
      line-height: 1.4;
      margin-bottom: 8px;
    }

    :deep(.is-top .el-form-item__label) {
      padding-top: 0;
    }
  }

  .enterprise-cert-page__status {
    grid-template-columns: minmax(0, 1fr);
  }

  .enterprise-cert-page__status-tag {
    justify-self: start;
  }
}

@container (max-width: 760px) {
  .enterprise-cert-page__license {
    grid-template-columns: minmax(0, 1fr);
    gap: 12px;
  }

  .enterprise-cert-page__upload {
    flex-direction: row;
    flex-wrap: wrap;
    align-items: center;
    padding: 16px;

    :deep(.el-button) {
      flex: 1 1 140px;
      width: auto;
    }
  }

  .enterprise-cert-page__upload-tip {
    flex-basis: 100%;
  }

  .enterprise-cert-page__grid {
    grid-template-columns: minmax(0, 1fr);
  }
}

@container (max-width: 600px) {
  .enterprise-cert-page__license.is-readonly {
    grid-template-columns: minmax(0, 1fr);
    gap: 16px;
  }

  .enterprise-cert-page__license-summary {
    padding: 0;
  }

  .enterprise-cert-page__summary-header {
    margin-bottom: 12px;
  }

  .enterprise-cert-page__summary-fields {
    grid-template-columns: 120px minmax(0, 1fr);
    gap: 10px 12px;
  }
}

.history-dialog-body {
  min-height: 200px;
  overflow-x: auto;

  &.is-list {
    max-height: min(60vh, 600px);
    overflow-y: auto;
  }
}

.history-pagination {
  max-width: 100%;
  padding-bottom: 4px;
  overflow-x: auto;
}

.history-back-btn,
.history-detail-btn {
  height: 32px;
  padding: 0 14px;
  font-size: 13px;
  font-weight: 400;
  font-family: inherit;
  color: var(--el-text-color-regular);
  cursor: pointer;
  background: #fff;
  border: 1px solid var(--el-border-color);
  border-radius: var(--cube-form-control-radius, 6px);
}

.history-back-btn:hover,
.history-detail-btn:hover {
  color: var(--el-color-primary);
  border-color: var(--el-color-primary);
}

.history-table {
  width: 100%;
  min-width: 760px;
  border-collapse: collapse;
}

.history-table th,
.history-table td {
  height: 44px;
  padding: 0 12px;
  font-size: 13px;
  font-weight: 400;
  text-align: left;
  border-bottom: 1px solid var(--el-border-color-lighter);
}

.history-table th {
  font-weight: 600;
  color: var(--el-text-color-secondary);
  background: var(--el-fill-color-light);
}

.history-tag {
  display: inline-flex;
  align-items: center;
  height: 24px;
  padding: 0 10px;
  font-size: 12px;
  font-weight: 600;
  color: var(--el-color-primary);
  background: var(--el-color-primary-light-9);
  border-radius: 999px;
}

.history-tag.pending {
  color: var(--el-color-warning);
  background: var(--el-color-warning-light-9);
}

.history-tag.success {
  color: var(--el-color-success);
  background: var(--el-color-success-light-9);
}

.history-tag.reject {
  color: var(--el-color-danger);
  background: var(--el-color-danger-light-9);
}

.history-empty__title {
  font-size: 16px;
  font-weight: 600;
  line-height: 1.4;
  color: var(--el-text-color-primary);
}

.history-empty__desc {
  margin-top: 6px;
  font-size: 13px;
  line-height: 1.6;
  color: var(--el-text-color-secondary);
}

.history-detail-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px;
}

.history-detail-item {
  min-height: 60px;
  padding: 10px 12px;
  background: var(--el-fill-color-blank);
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
}

.history-detail-item.wide {
  grid-column: 1 / -1;
}

.history-detail-label {
  font-size: 12px;
  font-weight: 600;
  color: var(--el-text-color-secondary);
}

.history-detail-value {
  margin-top: 6px;
  font-size: 13px;
  font-weight: 400;
  line-height: 1.6;
  color: var(--el-text-color-primary);
  word-break: break-all;
}

.history-detail-before {
  display: block;
  margin-top: 4px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.history-review-info {
  display: flex;
  flex-direction: column;
  gap: 10px;
  padding: 12px 14px;
  margin-top: 8px;
  background: #fff;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
}

.history-review-row {
  display: grid;
  grid-template-columns: 72px minmax(0, 1fr);
  gap: 12px;
  align-items: center;
}

.history-review-key {
  font-size: 12px;
  font-weight: 600;
  color: var(--el-text-color-secondary);
}

.history-review-value {
  font-size: 13px;
  font-weight: 400;
  line-height: 1.6;
  color: var(--el-text-color-primary);
  word-break: break-all;
}

.history-review-result {
  justify-self: start;
  display: inline-flex;
  align-items: center;
  height: 24px;
  padding: 0 10px;
  font-size: 12px;
  font-weight: 600;
  border-radius: 999px;
}

.history-review-result.approved {
  color: var(--el-color-success);
  background: var(--el-color-success-light-9);
}

.history-review-result.rejected {
  color: var(--el-color-danger);
  background: var(--el-color-danger-light-9);
}

.history-review-reason {
  color: var(--el-color-danger);
}

@media (max-width: 720px) {
  .history-detail-grid {
    grid-template-columns: minmax(0, 1fr);
  }

  .history-detail-item.wide {
    grid-column: auto;
  }
}
</style>
