<script setup lang="ts">
import { computed, nextTick, reactive, ref, watch } from 'vue';
import type { FormInstance, FormRules, UploadFile } from 'element-plus';
import { ElMessage, ElMessageBox } from 'element-plus';
import { InfoFilled, UploadFilled } from '@element-plus/icons-vue';
import StandardDialog from '@/components/common/standard-dialog.vue';
import CustomerSelector from '@/components/customer-selector/index.vue';
import type { SelectedCustomer } from '@/components/customer-selector/types';
import {
  type AddMessageRequest,
  type TaskMessageDTO,
  addMessageTask,
  extractCrontabCreatedId,
  fetchMessageTaskDetail,
  fetchMessageTaskList,
  fetchPlatformGroupedSendRecordPageByTask,
  getCrontabBaseURL,
  getCrontabMutationFailureMessage,
  isCrontabMutationSuccess,
  pageFormToAddRequest,
  pushPlatformTaskOnce,
  resolvePlatformImmediateAdminIds,
  uploadMessageFile,
} from '../../api';
import {
  rememberPlatformCompanyNames,
  resolvePlatformCompanyNameMap,
} from '../../shared/resolve-platform-company-names';
import RepeatRuleFields from '../../shared/repeat-rule-fields.vue';
import {
  createDefaultRepeatRuleFields,
  formatRepeatEndTimeSummary,
  formatRepeatSendTimeSummary,
  isRepeatCycleActive,
} from '../../shared/repeat-rule';
import { formatCreateSendSuccessMessage } from '../../shared/create-send-feedback';
import { rememberImmediateSendEvidence } from '../../shared/immediate-send-evidence';
import { normalizeActionUrlForSave } from '../../shared/action-url-policy';
import { verifyPlatformImmediateTask } from '../../api/verify-platform-immediate-task';
import {
  buildOneShotCronScheduleFields,
  isFixedSendTimeImmediate,
  refreshFixedSendTimeToNow,
  shouldTreatAsImmediateCreate,
  validateFutureFixedSendTime,
} from '../../shared/send-time';

export type PushLevel = 'normal' | 'important' | 'urgent';

export interface PushMessageForm {
  title: string;
  pushType: 'manual';
  level: PushLevel;
  enterpriseScope: string;
  enterpriseIds: string[];
  receiveTargets: string;
  contentType: string;
  templateId: string;
  content: string;
  imageUrl: string;
  imagePosition: string;
  fixedSendTime: string;
  repeatCycle: string;
  repeatSendTime: string;
  repeatWeekday: number;
  repeatMonthDay: number;
  repeatEndDate: string;
  repeatEndWeek: string;
  repeatEndMonth: string;
  pushMethods: string[];
  clickAction: string;
  clickActionUrl: string;
  confirmMechanism: string;
}

defineOptions({ name: 'PushMessageAddDialog' });

export type DialogMode = 'create' | 'reuse';

const visible = defineModel<boolean>({ required: true });

const props = withDefaults(
  defineProps<{
    reuseId?: string | null;
  }>(),
  {
    reuseId: null,
  },
);

const emit = defineEmits<{
  sent: [];
}>();

const dialogMode = computed<DialogMode>(() => (props.reuseId ? 'reuse' : 'create'));
const dialogTitle = computed(() => (dialogMode.value === 'reuse' ? '复用消息' : '新增消息'));

const RECEIVE_TARGET_OPTIONS = [
  { label: '仅超级管理员', value: 'super_admin_only' },
  { label: '超级管理员 + 管理员', value: 'super_admin_and_admin' },
  { label: '企业全员', value: 'all_staff' },
];

const CONTENT_TYPE_OPTIONS = [{ label: '纯文字', value: 'text' }];

const IMAGE_POSITION_OPTIONS = [
  { label: '正文上方', value: 'above' },
  { label: '正文下方', value: 'below' },
];

const CLICK_ACTION_OPTIONS = [
  { label: '无跳转', value: '无跳转' },
  { label: '跳转', value: '跳转' },
];

const CONFIRM_MECHANISM_OPTIONS = [
  { label: '不要求确认', value: '不要求确认' },
  { label: '要求确认已读', value: '要求确认已读' },
];

const LEVEL_LABELS: Record<PushLevel, string> = {
  normal: '普通',
  important: '重要',
  urgent: '紧急',
};

function previewLevelClass(level: PushLevel) {
  if (level === 'urgent') return 'message-push-preview__item-level--urgent';
  if (level === 'important') return 'message-push-preview__item-level--important';
  return 'message-push-preview__item-level--normal';
}

function levelTagClass(level: PushLevel) {
  if (level === 'urgent') return 'message-push-tag--urgent';
  if (level === 'important') return 'message-push-tag--important';
  return 'message-push-tag--normal';
}

const formRef = ref<FormInstance>();
const saving = ref(false);
const selectorVisible = ref(false);
const selectedCustomers = ref<SelectedCustomer[]>([]);
const reuseSourceTitle = ref('');
const reuseBaselineForm = ref<PushMessageForm | null>(null);
const reuseLoading = ref(false);
const imagePreviewUrl = ref('');
const imageUploading = ref(false);
let imageObjectUrl = '';

let skipRepeatCycleWatch = false;

const GRADE_TO_LEVEL: Record<string, PushLevel> = {
  high: 'urgent',
  urgent: 'urgent',
  medium: 'important',
  important: 'important',
  normal: 'normal',
  low: 'normal',
};

function resolveImagePreviewUrl(rawPath: string): string {
  if (!rawPath) return '';
  if (rawPath.startsWith('http')) return rawPath;
  const base = getCrontabBaseURL().replace(/\/web\/?$/, '');
  const normalized = rawPath.replace(/^\.\.\//, '/');
  return `${base}${normalized.startsWith('/') ? '' : '/'}${normalized}`;
}

function buildRepeatEndFields(repeat: string, repeatend: string) {
  return {
    repeatEndDate: repeat === '每天' ? repeatend : '',
    repeatEndWeek: repeat === '每周' ? repeatend : '',
    repeatEndMonth: repeat === '每月' ? repeatend : '',
  };
}

function buildReuseScheduleFields(dto: TaskMessageDTO) {
  const repeat = dto.repeat || '不重复';
  const h = (dto.sendhour || '09').padStart(2, '0');
  const m = (dto.sendminute || '00').padStart(2, '0');
  return {
    fixedSendTime: repeat === '不重复' ? dto.repeatend || dto.sendtime || '' : '',
    repeatCycle: repeat,
    repeatSendTime: `${h}:${m}`,
    repeatWeekday: repeat === '每周' ? Number(dto.sendweek || dto.sendday) || 5 : 5,
    repeatMonthDay: repeat === '每月' ? Number(dto.sendday) || 15 : 15,
    ...buildRepeatEndFields(repeat, dto.repeatend || ''),
  };
}

function buildReuseForm(dto: TaskMessageDTO): PushMessageForm {
  return {
    title: dto.title || '',
    pushType: 'manual',
    level: GRADE_TO_LEVEL[dto.sendgrade] ?? 'normal',
    enterpriseScope: dto.sendcompany === 'all' ? 'all' : 'specified',
    enterpriseIds: dto.sendcompanyids ? dto.sendcompanyids.split(',').filter(Boolean) : [],
    receiveTargets: dto.sendman || 'super_admin_and_admin',
    contentType: dto.contenttype || 'text',
    templateId: '',
    content: dto.content || '',
    imageUrl: dto.image || '',
    imagePosition: dto.imageposition === 'top' ? 'above' : 'below',
    ...buildReuseScheduleFields(dto),
    pushMethods: dto.sendstyle ? dto.sendstyle.split(',').filter(Boolean) : ['站内信'],
    clickAction: dto.sendurl ? '跳转' : '无跳转',
    clickActionUrl: dto.sendurl || '',
    confirmMechanism: dto.confirm || '不要求确认',
  };
}

const DEFAULT_FORM_STATE = (): PushMessageForm => ({
  title: '',
  pushType: 'manual',
  level: 'normal',
  enterpriseScope: 'all',
  enterpriseIds: [],
  receiveTargets: 'super_admin_and_admin',
  contentType: 'text',
  templateId: '',
  content: '平台将于今晚 22:00-23:00 进行系统维护，请提前安排相关工作。',
  imageUrl: '',
  imagePosition: 'above',
  fixedSendTime: '',
  ...createDefaultRepeatRuleFields(),
  pushMethods: ['站内信'],
  clickAction: '无跳转',
  clickActionUrl: '',
  confirmMechanism: '不要求确认',
});

const formModel = reactive<PushMessageForm>(DEFAULT_FORM_STATE());
const submitButtonLabel = computed(() =>
  formModel.repeatCycle === '不重复' && isFixedSendTimeImmediate(formModel.fixedSendTime)
    ? '创建并发送'
    : '创建',
);
const imageDisplayUrl = computed(() => imagePreviewUrl.value || formModel.imageUrl);

const formRules: FormRules<PushMessageForm> = {
  title: [
    { required: true, message: '请输入消息标题', trigger: 'blur' },
    { max: 50, message: '最多 50 字', trigger: 'blur' },
  ],
  enterpriseIds: [
    {
      validator: (_rule, value, callback) => {
        if (formModel.enterpriseScope === 'specified' && (!value || !value.length)) {
          callback(new Error('请选择企业'));
          return;
        }
        callback();
      },
      trigger: 'change',
    },
  ],
  receiveTargets: [{ required: true, message: '请选择接收对象', trigger: 'change' }],
  content: [{ required: true, message: '请输入消息正文', trigger: 'blur' }],
  fixedSendTime: [
    {
      validator: (_rule, value, callback) => {
        if (isRepeatCycleActive(formModel.repeatCycle)) {
          callback();
          return;
        }
        const result = validateFutureFixedSendTime(String(value || ''));
        if (!result.valid) {
          callback(new Error(result.message || '请选择固定发送时间'));
          return;
        }
        callback();
      },
      trigger: 'blur',
    },
  ],
  clickActionUrl: [
    {
      validator: (_rule, value, callback) => {
        if (formModel.clickAction !== '跳转') {
          callback();
          return;
        }
        const normalized = normalizeActionUrlForSave(value);
        if (!normalized.ok) {
          callback(new Error(normalized.reason || '跳转地址无效'));
          return;
        }
        callback();
      },
      trigger: ['blur', 'change'],
    },
  ],
};

const selectedEnterpriseCount = computed(() => selectedCustomers.value.length);

const enterpriseSummary = computed(() => {
  if (formModel.enterpriseScope === 'all') return '全部企业';
  if (!selectedCustomers.value.length) return '待选择企业';
  const names = selectedCustomers.value.map((c) => c.name).filter(Boolean);
  if (!names.length) return `${selectedCustomers.value.length}家企业已选择`;
  const display = names.length <= 2 ? names.join('、') : `${names.slice(0, 2).join('、')}等`;
  return `${selectedCustomers.value.length}家 · ${display}`;
});

const receiveTargetLabel = computed(
  () =>
    RECEIVE_TARGET_OPTIONS.find((item) => item.value === formModel.receiveTargets)?.label ??
    '请选择接收对象',
);

const contentTypeLabel = computed(
  () =>
    CONTENT_TYPE_OPTIONS.find((item) => item.value === formModel.contentType)?.label ?? '纯文字',
);

const enterpriseConfirmPart = computed(() => {
  if (formModel.enterpriseScope === 'all') return '全部企业';
  if (!selectedCustomers.value.length) return '待选择企业';
  return `指定企业 · ${selectedEnterpriseCount.value}家`;
});

const clickActionConfirmPart = computed(() => {
  if (formModel.clickAction === '无跳转') return '无跳转';
  if (formModel.clickAction === '跳转') {
    const url = formModel.clickActionUrl.trim();
    return url ? `跳转 · ${url}` : '跳转 · 待填写地址';
  }
  return formModel.clickAction;
});

const imagePositionLabel = computed(
  () =>
    IMAGE_POSITION_OPTIONS.find((item) => item.value === formModel.imagePosition)?.label ??
    '正文上方',
);

const scheduleConfirmItems = computed(() => {
  const repeatFields = {
    repeatCycle: formModel.repeatCycle,
    repeatSendTime: formModel.repeatSendTime,
    repeatWeekday: formModel.repeatWeekday,
    repeatMonthDay: formModel.repeatMonthDay,
    repeatEndDate: formModel.repeatEndDate,
    repeatEndWeek: formModel.repeatEndWeek,
    repeatEndMonth: formModel.repeatEndMonth,
  };

  if (isRepeatCycleActive(formModel.repeatCycle)) {
    return [
      { label: '重复规则', value: formModel.repeatCycle },
      { label: '发送时间', value: formatRepeatSendTimeSummary(repeatFields) },
      { label: '结束时间', value: formatRepeatEndTimeSummary(repeatFields) },
    ];
  }

  return [
    { label: '重复规则', value: '不重复' },
    { label: '固定发送时间', value: formModel.fixedSendTime || '待选择' },
  ];
});

interface SendConfirmRow {
  label: string;
  value: string;
  empty?: boolean;
}

interface SendConfirmSection {
  title: string;
  rows: SendConfirmRow[];
}

const coverConfirmValue = computed(() => {
  if (imageUploading.value) return '上传中…';
  if (formModel.imageUrl) return `已上传 · ${imagePositionLabel.value}`;
  return '未上传';
});

const sendConfirmHeroMeta = computed(() => {
  const repeatFields = {
    repeatCycle: formModel.repeatCycle,
    repeatSendTime: formModel.repeatSendTime,
    repeatWeekday: formModel.repeatWeekday,
    repeatMonthDay: formModel.repeatMonthDay,
    repeatEndDate: formModel.repeatEndDate,
    repeatEndWeek: formModel.repeatEndWeek,
    repeatEndMonth: formModel.repeatEndMonth,
  };
  const schedulePart = isRepeatCycleActive(formModel.repeatCycle)
    ? `${formModel.repeatCycle} · ${formatRepeatSendTimeSummary(repeatFields)}`
    : formModel.fixedSendTime || '待确定发送时间';

  return [contentTypeLabel.value, schedulePart].join(' · ');
});

const sendConfirmSections = computed<SendConfirmSection[]>(() => {
  const methods = formModel.pushMethods.length ? formModel.pushMethods.join('、') : '站内信';

  return [
    {
      title: '接收范围',
      rows: [
        {
          label: '推送企业',
          value: enterpriseConfirmPart.value,
          empty: enterpriseConfirmPart.value === '待选择企业',
        },
        {
          label: '接收对象',
          value: receiveTargetLabel.value,
          empty: receiveTargetLabel.value === '请选择接收对象',
        },
      ],
    },
    {
      title: '发送设置',
      rows: [
        {
          label: '封面图',
          value: coverConfirmValue.value,
          empty: coverConfirmValue.value === '未上传',
        },
        { label: '推送方式', value: methods },
        { label: '确认机制', value: formModel.confirmMechanism },
        {
          label: '点击后打开',
          value: clickActionConfirmPart.value,
          empty: clickActionConfirmPart.value === '跳转 · 待填写地址',
        },
        ...scheduleConfirmItems.value.map((item) => ({
          label: item.label,
          value: item.value,
          empty: item.value === '待选择',
        })),
      ],
    },
  ];
});

const previewTitle = computed(() => formModel.title.trim() || '请输入消息标题');

const previewSendTime = computed(() => {
  const repeatFields = {
    repeatCycle: formModel.repeatCycle,
    repeatSendTime: formModel.repeatSendTime,
    repeatWeekday: formModel.repeatWeekday,
    repeatMonthDay: formModel.repeatMonthDay,
    repeatEndDate: formModel.repeatEndDate,
    repeatEndWeek: formModel.repeatEndWeek,
    repeatEndMonth: formModel.repeatEndMonth,
  };
  if (isRepeatCycleActive(formModel.repeatCycle)) {
    if (!formModel.repeatSendTime.trim()) return '待设置发送时间';
    return formatRepeatSendTimeSummary(repeatFields);
  }
  return formModel.fixedSendTime || '待设置发送时间';
});

const previewContent = computed(() => formModel.content.trim() || '请输入消息正文');

const hasPreviewImage = computed(() => Boolean(imageDisplayUrl.value));

function cloneFormState(form: PushMessageForm): PushMessageForm {
  return {
    ...form,
    enterpriseIds: [...form.enterpriseIds],
    pushMethods: [...form.pushMethods],
  };
}

function applyFormState(state: PushMessageForm) {
  if (imageObjectUrl && state.imageUrl !== imageObjectUrl) {
    URL.revokeObjectURL(imageObjectUrl);
    imageObjectUrl = '';
  }
  imagePreviewUrl.value = '';
  imageUploading.value = false;
  Object.assign(formModel, cloneFormState(state));
}

function handleClickActionChange(value: string) {
  if (value !== '跳转') {
    formModel.clickActionUrl = '';
    formRef.value?.clearValidate('clickActionUrl');
    return;
  }
  const normalized = normalizeActionUrlForSave(formModel.clickActionUrl);
  if (normalized.ok) formModel.clickActionUrl = normalized.value;
}

async function resolveSelectedCustomerNames(ids: string[]): Promise<SelectedCustomer[]> {
  if (!ids.length) return [];
  const nameById = await resolvePlatformCompanyNameMap(ids);
  return ids.map((id) => ({
    id: String(id),
    name: nameById.get(String(id)) || '',
  }));
}

async function initializeFormState() {
  selectedCustomers.value = [];
  reuseSourceTitle.value = '';
  reuseBaselineForm.value = null;
  reuseLoading.value = false;

  if (props.reuseId) {
    applyFormState(DEFAULT_FORM_STATE());
    reuseLoading.value = true;
    try {
      const { data, error } = await fetchMessageTaskDetail(String(props.reuseId));
      if (error || !data) {
        ElMessage.error(`获取消息详情失败：${error?.message || '未知错误'}`);
        return;
      }
      const dto = data as TaskMessageDTO;
      reuseSourceTitle.value = dto.title || '';
      const reuseForm = buildReuseForm(dto);
      skipRepeatCycleWatch = true;
      applyFormState(reuseForm);
      if (dto.image) {
        imagePreviewUrl.value = resolveImagePreviewUrl(dto.image);
      }
      const enterpriseIds =
        reuseForm.enterpriseScope === 'specified' ? [...reuseForm.enterpriseIds] : [];
      selectedCustomers.value = enterpriseIds.map((id) => ({ id, name: '' }));
      reuseBaselineForm.value = cloneFormState(formModel);
      await nextTick();
      skipRepeatCycleWatch = false;
      reuseLoading.value = false;

      if (enterpriseIds.length) {
        resolveSelectedCustomerNames(enterpriseIds)
          .then((customers) => {
            selectedCustomers.value = customers;
            rememberPlatformCompanyNames(customers);
          })
          .catch(() => undefined);
      }
    } finally {
      reuseLoading.value = false;
      skipRepeatCycleWatch = false;
    }
    return;
  }

  applyFormState(DEFAULT_FORM_STATE());
}

function openEnterpriseSelector() {
  selectorVisible.value = true;
}

function handleCustomerConfirm(selected: SelectedCustomer[]) {
  selectedCustomers.value = selected;
  formModel.enterpriseIds = selected.map((c) => c.id);
  rememberPlatformCompanyNames(selected);
  formRef.value?.validateField('enterpriseIds');
}

function handleEnterpriseScopeChange(value: string) {
  selectedCustomers.value = [];
  formModel.enterpriseIds = [];
  if (value === 'all') {
    formRef.value?.clearValidate('enterpriseIds');
  }
}

async function handleImageChange(uploadFile: UploadFile) {
  const raw = uploadFile.raw;
  if (!raw) return;
  if (imageObjectUrl) URL.revokeObjectURL(imageObjectUrl);
  imageObjectUrl = URL.createObjectURL(raw);
  imagePreviewUrl.value = imageObjectUrl;
  formModel.imageUrl = '';

  imageUploading.value = true;
  const { data, error } = await uploadMessageFile(raw);
  imageUploading.value = false;

  if (error) {
    ElMessage.error(error.message);
    imagePreviewUrl.value = '';
    if (imageObjectUrl) URL.revokeObjectURL(imageObjectUrl);
    imageObjectUrl = '';
    return;
  }
  formModel.imageUrl = data ?? '';
}

function clearImage() {
  if (imageObjectUrl) URL.revokeObjectURL(imageObjectUrl);
  imageObjectUrl = '';
  imagePreviewUrl.value = '';
  imageUploading.value = false;
  formModel.imageUrl = '';
}

function handleReset() {
  selectedCustomers.value = [];
  if (reuseBaselineForm.value) {
    skipRepeatCycleWatch = true;
    applyFormState(reuseBaselineForm.value);
    if (reuseBaselineForm.value.imageUrl) {
      imagePreviewUrl.value = resolveImagePreviewUrl(reuseBaselineForm.value.imageUrl);
    }
    if (formModel.enterpriseScope === 'specified' && formModel.enterpriseIds.length) {
      selectedCustomers.value = formModel.enterpriseIds.map((id) => ({ id, name: '' }));
    }
    formRef.value?.clearValidate();
    nextTick(() => {
      skipRepeatCycleWatch = false;
    });
    ElMessage.success('已重置为复用带入的内容');
    return;
  }

  applyFormState(DEFAULT_FORM_STATE());
  formRef.value?.clearValidate();
  ElMessage.success('已重置为默认内容');
}

watch(
  () => [visible.value, props.reuseId] as const,
  ([open]) => {
    if (open) initializeFormState();
  },
);

watch(
  () => formModel.repeatCycle,
  (cycle) => {
    if (skipRepeatCycleWatch) return;
    if (cycle === '不重复') {
      formModel.repeatSendTime = '09:00';
      formModel.repeatWeekday = 5;
      formModel.repeatMonthDay = 15;
      formModel.repeatEndDate = '';
      formModel.repeatEndWeek = '';
      formModel.repeatEndMonth = '';
    } else if (cycle === '每天') {
      formModel.repeatWeekday = 5;
      formModel.repeatMonthDay = 15;
      formModel.repeatEndWeek = '';
      formModel.repeatEndMonth = '';
    } else if (cycle === '每周') {
      formModel.repeatMonthDay = 15;
      formModel.repeatEndDate = '';
      formModel.repeatEndMonth = '';
    } else if (cycle === '每月') {
      formModel.repeatWeekday = 5;
      formModel.repeatEndDate = '';
      formModel.repeatEndWeek = '';
    }
    formRef.value?.clearValidate('fixedSendTime');
  },
);

function showSendSuccessMessage(options: {
  wantImmediate?: boolean;
  immediate?: { sent: number; failed: number };
  immediatePending?: boolean;
}) {
  const feedback = formatCreateSendSuccessMessage({ ...options, audience: 'person' });
  ElMessage({
    type: feedback.type,
    duration: 2800,
    message: feedback.message,
  });
  emit('sent');
}

function normalizeCsv(value: unknown): string {
  return String(value ?? '')
    .split(',')
    .map((item) => item.trim())
    .filter(Boolean)
    .sort()
    .join(',');
}

function normalizeText(value: unknown): string {
  return String(value ?? '').trim();
}

function normalizeDateTime(value: unknown): string {
  const text = normalizeText(value);
  const match = text.match(/^(\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2})/);
  return match?.[1] ?? text;
}

function normalizeCronPart(value: unknown, fallback = ''): string {
  const text = normalizeText(value);
  if (!text) return fallback;
  if (text === '*') return text;
  const number = Number(text);
  return Number.isFinite(number) ? String(number) : text;
}

function normalizeImageReference(value: unknown): string {
  return normalizeText(value).replace(/\\/g, '/').split(/[?#]/, 1)[0] || '';
}

/**
 * addmessage 成功响应只有 { ok: true }，没有新任务 id。
 * 这里用创建前后的任务列表差集，并对配置字段做完整匹配；只在唯一候选时用于即时推送，
 * 不按标题取最新，避免同名/重复配置误用（审查 P1-DATA-01）。
 *
 * 注意：远端偶发把 types 落成 auto（apidoc 默认值），匹配时不得因 types≠push 直接否决，
 * 否则「此刻」永远拿不到 id、跳过 pushmessage，列表一直停用。
 */
// eslint-disable-next-line complexity -- 创建结果回查需要逐字段确认配置一致
function platformTaskMatchesRequest(
  dto: TaskMessageDTO,
  request: AddMessageRequest,
  options?: { soft?: boolean },
): boolean {
  const soft = Boolean(options?.soft);
  if (normalizeText(dto.title) !== normalizeText(request.title)) return false;
  if (normalizeText(dto.content) !== normalizeText(request.content)) return false;

  if (!soft) {
    if (normalizeText(dto.sendgrade) !== normalizeText(request.level)) return false;
    if (request.enterpriseScope === 'all') {
      if (normalizeText(dto.sendcompany) !== 'all') return false;
    } else {
      if (normalizeText(dto.sendcompany) !== 'specified') return false;
      if (normalizeCsv(dto.sendcompanyids) !== normalizeCsv(request.enterpriseIds)) return false;
    }
    if (normalizeText(dto.sendman) !== normalizeText(request.receiveTargets)) return false;
    if (normalizeText(dto.contenttype) !== normalizeText(request.contentType)) return false;
    if (normalizeImageReference(dto.image) !== normalizeImageReference(request.imageUr1)) {
      return false;
    }
    if (normalizeText(dto.imageposition) !== normalizeText(request.imagePosition)) return false;
    if (normalizeText(dto.repeat) !== normalizeText(request.repeatCycle)) return false;
    if (normalizeText(dto.confirm) !== normalizeText(request.confirmMechanism)) return false;
    if (normalizeCsv(dto.sendstyle) !== normalizeCsv(request.pushMethods)) return false;
    if (normalizeText(dto.sendurl) !== normalizeText(request.clickAetionWrl)) return false;
  }

  const repeatCycle = normalizeText(request.repeatCycle);
  if (repeatCycle === '不重复') {
    return (
      normalizeDateTime(dto.repeatend || dto.sendtime) === normalizeDateTime(request.repeatend)
    );
  }

  if (soft) return true;

  return (
    normalizeCronPart(dto.sendmonth) === normalizeCronPart(request.sendmonth) &&
    normalizeCronPart(dto.sendday) === normalizeCronPart(request.sendday) &&
    normalizeCronPart(dto.sendhour) === normalizeCronPart(request.sendhour) &&
    normalizeCronPart(dto.sendminute) === normalizeCronPart(request.sendminute) &&
    normalizeCronPart(dto.sendweek, '*') === normalizeCronPart(request.sendweek, '*') &&
    normalizeText(dto.repeatend) === normalizeText(request.repeatend)
  );
}

function readTaskIds(data: unknown): Set<string> | null {
  if (!Array.isArray(data)) return null;
  const ids = new Set<string>();
  for (const item of data) {
    if (item && typeof item === 'object') {
      const id = normalizeText((item as { id?: unknown }).id);
      if (id) ids.add(id);
    }
  }
  return ids;
}

function mergeTaskLists(...lists: Array<TaskMessageDTO[] | null | undefined>): TaskMessageDTO[] {
  const byId = new Map<string, TaskMessageDTO>();
  for (const list of lists) {
    for (const item of list || []) {
      const id = normalizeText(item.id);
      if (id) byId.set(id, item);
    }
  }
  return [...byId.values()];
}

async function fetchPlatformTasksForIdResolve(): Promise<TaskMessageDTO[]> {
  // push 清单为主；同时拉 auto，防止远端把新建落成 types=auto 导致差集永远找不到
  const [pushRes, autoRes] = await Promise.all([
    fetchMessageTaskList('push'),
    fetchMessageTaskList('auto'),
  ]);
  return mergeTaskLists(
    pushRes.error ? [] : (pushRes.data as TaskMessageDTO[] | null),
    autoRes.error ? [] : (autoRes.data as TaskMessageDTO[] | null),
  );
}

async function resolveCreatedTaskId(
  createData: unknown,
  request: AddMessageRequest,
  existingTaskIds: Set<string> | null,
): Promise<string | null> {
  const directId = extractCrontabCreatedId(createData);
  if (directId) return directId;
  if (!existingTaskIds) return null;

  let list: TaskMessageDTO[] = [];
  try {
    list = await fetchPlatformTasksForIdResolve();
  } catch (err) {
    // eslint-disable-next-line no-console -- 仅用于联调定位回查失败原因
    console.warn('[message-service] 创建后回查任务列表失败，跳过即时推送', {
      createData,
      error: err,
    });
    return null;
  }

  const newcomers = list.filter((item) => {
    const id = normalizeText(item.id);
    return id && !existingTaskIds.has(id);
  });

  const strict = newcomers.filter((item) => platformTaskMatchesRequest(item, request));
  if (strict.length === 1) return normalizeText(strict[0]?.id) || null;

  const soft = newcomers.filter((item) =>
    platformTaskMatchesRequest(item, request, { soft: true }),
  );
  if (soft.length === 1) return normalizeText(soft[0]?.id) || null;

  // eslint-disable-next-line no-console -- 仅用于联调定位候选不唯一
  console.warn('[message-service] 创建后未找到唯一的新任务，跳过即时推送', {
    candidateIds: soft.length > 1 ? soft.map((item) => item.id) : newcomers.map((item) => item.id),
    createData,
  });
  return null;
}

function parseTimeHM(time: string): [string, string] {
  const parts = (time || '00:00').split(':');
  return [parts[0] || '00', parts[1] || '00'];
}

function collectScheduleFields(): Record<string, string> {
  const cycle = formModel.repeatCycle;

  if (cycle === '不重复') {
    const dt = formModel.fixedSendTime;
    if (!dt) return {};
    return buildOneShotCronScheduleFields(dt);
  }

  const [hour, minute] = parseTimeHM(formModel.repeatSendTime);

  if (cycle === '每天') {
    return {
      sendhour: hour,
      sendminute: minute,
      sendday: '*',
      sendmonth: '*',
      sendweek: '*',
      repeatend: formModel.repeatEndDate,
    };
  }

  if (cycle === '每周') {
    return {
      sendhour: hour,
      sendminute: minute,
      sendday: '*',
      sendmonth: '*',
      sendweek: String(formModel.repeatWeekday),
      repeatend: formModel.repeatEndWeek,
    };
  }

  if (cycle === '每月') {
    return {
      sendhour: hour,
      sendminute: minute,
      sendday: String(formModel.repeatMonthDay),
      sendmonth: '*',
      sendweek: '*',
      repeatend: formModel.repeatEndMonth,
    };
  }

  return {};
}

// eslint-disable-next-line complexity -- 创建含确认、即时推送与启用兜底分支
async function handleSend() {
  if (!formRef.value || saving.value) return;

  if (imageUploading.value) {
    ElMessage.warning('图片正在上传中，请稍候');
    return;
  }

  if (isRepeatCycleActive(formModel.repeatCycle)) {
    if (!formModel.repeatSendTime.trim()) {
      ElMessage.warning('请选择重复发送时间');
      return;
    }
    if (formModel.repeatCycle === '每天' && !formModel.repeatEndDate.trim()) {
      ElMessage.warning('请选择重复结束日期');
      return;
    }
    if (formModel.repeatCycle === '每周' && !formModel.repeatEndWeek.trim()) {
      ElMessage.warning('请选择重复结束周');
      return;
    }
    if (formModel.repeatCycle === '每月' && !formModel.repeatEndMonth.trim()) {
      ElMessage.warning('请选择重复结束月份');
      return;
    }
  }

  // 「此刻」创建过程可能跨分钟：先按滑点窗口判定，再刷成当前分钟，避免落成过期任务
  if (formModel.repeatCycle === '不重复' && shouldTreatAsImmediateCreate(formModel.fixedSendTime)) {
    formModel.fixedSendTime = refreshFixedSendTimeToNow();
  }

  try {
    await formRef.value.validate();
  } catch {
    return;
  }

  const wantImmediate =
    formModel.repeatCycle === '不重复' && shouldTreatAsImmediateCreate(formModel.fixedSendTime);

  try {
    await ElMessageBox.confirm(
      wantImmediate ? '确认创建并立刻发送吗？' : '确认创建？创建后需在列表启用才会发送。',
      wantImmediate ? '创建并发送' : '创建任务',
      {
        type: 'warning',
        confirmButtonText: wantImmediate ? '创建并发送' : '创建',
        cancelButtonText: '取消',
      },
    );
  } catch {
    return;
  }

  saving.value = true;
  try {
    // 确认后再次刷新，防止确认框停留跨分钟
    if (wantImmediate) {
      formModel.fixedSendTime = refreshFixedSendTimeToNow();
    }
    const requestBody = pageFormToAddRequest({
      ...formModel,
      enterpriseNames: selectedCustomers.value.map((c) => c.name || ''),
    });
    Object.assign(requestBody, collectScheduleFields());
    rememberPlatformCompanyNames(selectedCustomers.value);

    // 即时发送先核完整名单；目录截断或单家账号失败时不能先创建任务再部分发送。
    const resolved = wantImmediate
      ? resolvePlatformImmediateAdminIds({
          enterpriseScope: formModel.enterpriseScope,
          enterpriseIds: formModel.enterpriseIds,
          receiveTargets: formModel.receiveTargets,
        })
      : null;
    const recipientResult = await resolved;
    if (wantImmediate && recipientResult?.errors?.length) {
      ElMessage.error(`接收名单未完整核对，未创建任务：${recipientResult.errors[0]}`);
      return;
    }
    if (wantImmediate && !recipientResult?.adminIds.length) {
      ElMessage.error('未解析到可即时推送的接收人，未创建任务');
      return;
    }
    // 客户端名单只做创建前安全校验；实际人数以服务端发送记录为准，不向用户展示预估名单。
    const existingTaskIds = await fetchPlatformTasksForIdResolve()
      .then((list) => readTaskIds(list))
      .catch((err) => {
        // eslint-disable-next-line no-console -- 仅用于联调定位创建前回查失败
        console.warn('[message-service] 创建前回查任务列表失败，创建后无法安全识别任务 id', err);
        return null as Set<string> | null;
      });
    // 完整名单核对可能耗时跨分钟；创建前再次刷新即时任务的发送时间。
    if (wantImmediate) {
      formModel.fixedSendTime = refreshFixedSendTimeToNow();
      Object.assign(requestBody, collectScheduleFields());
    }
    const createRes = await addMessageTask(requestBody);

    const { data, error } = createRes;
    if (error) {
      ElMessage.error(`消息发送失败：${error.message}`);
      return;
    }
    if (!isCrontabMutationSuccess(data)) {
      ElMessage.error(getCrontabMutationFailureMessage(data, '消息发送失败，请稍后重试'));
      return;
    }

    // 默认停用且不自动启用，避免「启用 cron + pushmessage」双发。
    // 「当前分钟」在停用态 pushmessage；成功后用发出证据把列表标成「已发送」。
    const createdId = await resolveCreatedTaskId(data, requestBody, existingTaskIds);

    let immediate: { sent: number; failed: number; pending?: boolean } | undefined;

    if (!createdId) {
      // eslint-disable-next-line no-console -- 仅用于联调定位无法安全确认任务
      console.warn('[message-service] 无法安全确认新任务 id，跳过即时推送', data);
      if (wantImmediate) {
        ElMessage.warning('已创建但未拿到任务 id，未能立即发送；无需启用，请复用重试');
      }
    } else if (wantImmediate) {
      const recipients = recipientResult ?? {
        adminIds: [] as string[],
        companyIds: [] as string[],
        recipients: [],
        warnings: ['未能解析接收人'],
      };
      const savedTask = await fetchMessageTaskDetail(createdId);
      let persistedMismatch: string | null = null;
      if (savedTask.error || !savedTask.data) {
        persistedMismatch = `无法核对已创建任务：${savedTask.error?.message || '详情为空'}`;
      } else {
        persistedMismatch = verifyPlatformImmediateTask(savedTask.data, {
          enterpriseScope: formModel.enterpriseScope,
          companyIds: recipients.companyIds || formModel.enterpriseIds,
          receiveTargets: formModel.receiveTargets,
        });
      }
      if (persistedMismatch) {
        ElMessage.error(
          `任务 ${createdId} 已创建但未发送：${persistedMismatch}；请勿再次创建，先检查任务`,
        );
        // 创建已经成功，关闭弹窗并刷新列表，让用户能找到这条未发送任务。
        emit('sent');
        return;
      }
      // 平台走平台库：Api 构造默认 company_id=0，pushmessage 必须 cid=0（勿按企业拆 cid）
      const adminIds = recipients.adminIds;
      if (!adminIds.length) {
        ElMessage.warning(recipients.warnings[0] || '未能解析接收人，已取消即时发送');
        immediate = { sent: 0, failed: 1 };
      } else {
        immediate = await runPlatformImmediatePushAndEvidence({
          createdId,
          pushMethods: formModel.pushMethods,
          message: formModel.content,
        });
      }
    }

    showSendSuccessMessage({ wantImmediate, immediate, immediatePending: immediate?.pending });
  } finally {
    saving.value = false;
  }
}

async function runPlatformImmediatePushAndEvidence(params: {
  createdId: string;
  pushMethods: string[];
  message: string;
}): Promise<{ sent: number; failed: number; pending?: boolean }> {
  // 平台任务的 sendman 规则由 crontab 一次展开。重复调用会把整批重复投递。
  const warnOnLeave = (event: BeforeUnloadEvent) => {
    event.preventDefault();
    event.returnValue = '';
  };
  window.addEventListener('beforeunload', warnOnLeave);
  let pushRes: Awaited<ReturnType<typeof pushPlatformTaskOnce>>;
  try {
    pushRes = await pushPlatformTaskOnce({
      tid: params.createdId,
      pushMethods: params.pushMethods,
      message: params.message,
    });
  } finally {
    window.removeEventListener('beforeunload', warnOnLeave);
  }
  if (pushRes.error) {
    ElMessage.error(`平台推送请求失败：${pushRes.error.message}；请先查发送记录，勿直接重发`);
    return { sent: 0, failed: 1 };
  }
  // 只以服务端 summary.success_users 作为人数；一次请求成功不等于只发送给 1 人。
  const recordRes = await fetchPlatformGroupedSendRecordPageByTask({
    id: params.createdId,
    page: 1,
    pageSize: 1,
  });
  const summary = recordRes.data?.summary;
  if (summary && !summary.success_users && (summary.failed > 0 || summary.skipped > 0)) {
    ElMessage.warning('平台推送未产生成功收件人，请查看发送记录中的失败和跳过原因');
    return { sent: 0, failed: summary.failed || summary.skipped };
  }
  if (!summary || !summary.success_users) {
    ElMessage.warning('推送请求已返回，但发送记录尚未确认；请稍后查看详情，勿直接重发');
    return { sent: 0, failed: 0, pending: true };
  }
  rememberImmediateSendEvidence(params.createdId, summary.success_users);
  return { sent: summary.success_users, failed: summary.failed };
}
</script>

<template>
  <StandardDialog
    v-model="visible"
    :title="dialogTitle"
    width="1100px"
    align-center
    class="message-push-create-dialog"
  >
    <section class="message-push-form-page message-push-form-page--dialog">
      <div class="message-push-form-page__body">
        <div class="message-push-form-page__main">
          <div class="message-push-form-page__form-scroll">
            <div v-if="dialogMode === 'reuse' && reuseSourceTitle" class="message-push-reuse-hint">
              <p class="message-push-reuse-hint__text">
                当前内容来源于「{{ reuseSourceTitle }}」。
              </p>
              <p class="message-push-reuse-hint__sub">保存后将创建新的消息配置，不会修改原消息。</p>
            </div>
            <div v-if="reuseLoading" class="message-push-reuse-loading">
              <span>正在加载消息数据...</span>
            </div>
            <ElForm
              v-show="!reuseLoading"
              ref="formRef"
              :model="formModel"
              :rules="formRules"
              label-position="top"
              class="message-push-form"
            >
              <section class="message-push-form-section">
                <header class="message-push-form-section__header">
                  <h3 class="message-push-form-section__title">1. 基础信息</h3>
                </header>
                <ElFormItem label="消息标题" prop="title">
                  <ElInput
                    v-model="formModel.title"
                    placeholder="请输入消息标题，不超过50个字"
                    maxlength="50"
                    show-word-limit
                  />
                </ElFormItem>
                <ElRow :gutter="16">
                  <ElCol :span="12">
                    <ElFormItem label="推送类型">
                      <ElInput model-value="手动推送" disabled />
                    </ElFormItem>
                  </ElCol>
                  <ElCol :span="12">
                    <ElFormItem label="推送级别">
                      <ElSelect
                        v-model="formModel.level"
                        class="message-push-create-dialog__control-full"
                      >
                        <ElOption label="普通" value="normal" />
                        <ElOption label="重要" value="important" />
                        <ElOption label="紧急" value="urgent" />
                      </ElSelect>
                    </ElFormItem>
                  </ElCol>
                </ElRow>
              </section>

              <section class="message-push-form-section">
                <header class="message-push-form-section__header">
                  <h3 class="message-push-form-section__title">2. 推送对象</h3>
                  <span class="message-push-form-section__hint">
                    <ElIcon><InfoFilled /></ElIcon>
                    先选企业，再选择角色
                  </span>
                </header>
                <ElRow :gutter="16" class="message-push-target-row">
                  <ElCol :span="formModel.enterpriseScope === 'specified' ? 8 : 12">
                    <ElFormItem label="企业范围">
                      <ElSelect
                        v-model="formModel.enterpriseScope"
                        class="message-push-create-dialog__control-full"
                        @change="handleEnterpriseScopeChange"
                      >
                        <ElOption label="全部企业" value="all" />
                        <ElOption label="指定企业" value="specified" />
                      </ElSelect>
                    </ElFormItem>
                  </ElCol>
                  <ElCol v-if="formModel.enterpriseScope === 'specified'" :span="8">
                    <ElFormItem label="选择企业" prop="enterpriseIds" required>
                      <div
                        class="message-push-enterprise-picker"
                        role="button"
                        tabindex="0"
                        @click="openEnterpriseSelector"
                        @keyup.enter="openEnterpriseSelector"
                      >
                        <span class="message-push-enterprise-picker__text">
                          {{ enterpriseSummary }}
                        </span>
                      </div>
                    </ElFormItem>
                  </ElCol>
                  <ElCol :span="formModel.enterpriseScope === 'specified' ? 8 : 12">
                    <ElFormItem label="接收对象" prop="receiveTargets">
                      <ElSelect
                        v-model="formModel.receiveTargets"
                        placeholder="请选择接收对象"
                        class="message-push-create-dialog__control-full"
                      >
                        <ElOption
                          v-for="opt in RECEIVE_TARGET_OPTIONS"
                          :key="opt.value"
                          :label="opt.label"
                          :value="opt.value"
                        />
                      </ElSelect>
                    </ElFormItem>
                  </ElCol>
                </ElRow>
              </section>

              <section class="message-push-form-section">
                <header class="message-push-form-section__header">
                  <h3 class="message-push-form-section__title">3. 消息内容</h3>
                </header>
                <ElFormItem label="消息内容类型" class="message-push-content-type-item">
                  <ElSelect v-model="formModel.contentType">
                    <ElOption
                      v-for="opt in CONTENT_TYPE_OPTIONS"
                      :key="opt.value"
                      :label="opt.label"
                      :value="opt.value"
                    />
                  </ElSelect>
                </ElFormItem>
                <ElFormItem label="消息正文" prop="content">
                  <ElInput
                    v-model="formModel.content"
                    type="textarea"
                    :rows="4"
                    placeholder="请输入消息正文"
                  />
                </ElFormItem>
                <ElRow :gutter="16" class="message-push-upload-row">
                  <ElCol :span="12" class="message-push-upload-row__main">
                    <ElFormItem label="图片上传" class="message-push-upload-item">
                      <div class="message-push-upload-wrap">
                        <ElUpload
                          class="message-push-upload"
                          drag
                          :show-file-list="false"
                          :auto-upload="false"
                          accept="image/jpeg,image/png"
                          :on-change="handleImageChange"
                        >
                          <div class="message-push-upload__trigger">
                            <ElIcon class="message-push-upload__icon"><UploadFilled /></ElIcon>
                            <span class="message-push-upload__text">
                              点击上传封面图，支持 JPG / PNG
                            </span>
                          </div>
                        </ElUpload>
                        <div v-if="imageDisplayUrl" class="message-push-upload__preview">
                          <img
                            :src="imageDisplayUrl"
                            alt=""
                            class="message-push-upload__preview-image"
                          />
                          <div class="message-push-upload__preview-actions">
                            <span class="message-push-upload__preview-label">封面图</span>
                            <ElButton
                              link
                              type="danger"
                              class="message-push-upload__clear"
                              @click="clearImage"
                            >
                              清除图片
                            </ElButton>
                          </div>
                        </div>
                      </div>
                    </ElFormItem>
                  </ElCol>
                  <ElCol :span="12" class="message-push-upload-row__side">
                    <ElFormItem label="图片位置">
                      <ElSelect v-model="formModel.imagePosition">
                        <ElOption
                          v-for="opt in IMAGE_POSITION_OPTIONS"
                          :key="opt.value"
                          :label="opt.label"
                          :value="opt.value"
                        />
                      </ElSelect>
                    </ElFormItem>
                  </ElCol>
                </ElRow>
              </section>

              <section class="message-push-form-section message-push-form-section--last">
                <header class="message-push-form-section__header">
                  <h3 class="message-push-form-section__title">4. 发送设置</h3>
                </header>
                <ElRow :gutter="16" class="message-push-send-settings-row">
                  <ElCol :span="8">
                    <ElFormItem label="点击后打开">
                      <ElSelect v-model="formModel.clickAction" @change="handleClickActionChange">
                        <ElOption
                          v-for="opt in CLICK_ACTION_OPTIONS"
                          :key="opt.value"
                          :label="opt.label"
                          :value="opt.value"
                        />
                      </ElSelect>
                    </ElFormItem>
                  </ElCol>
                  <ElCol :span="8">
                    <ElFormItem label="确认机制">
                      <ElSelect v-model="formModel.confirmMechanism">
                        <ElOption
                          v-for="opt in CONFIRM_MECHANISM_OPTIONS"
                          :key="opt.value"
                          :label="opt.label"
                          :value="opt.value"
                        />
                      </ElSelect>
                    </ElFormItem>
                  </ElCol>
                  <ElCol :span="8">
                    <ElFormItem label="推送方式">
                      <ElCheckboxGroup v-model="formModel.pushMethods">
                        <ElCheckbox value="站内信">站内信</ElCheckbox>
                      </ElCheckboxGroup>
                    </ElFormItem>
                  </ElCol>
                </ElRow>
                <ElRow
                  v-show="formModel.clickAction === '跳转'"
                  :gutter="16"
                  class="message-push-send-settings-row"
                >
                  <ElCol :span="24">
                    <ElFormItem
                      label="跳转地址"
                      prop="clickActionUrl"
                      :required="formModel.clickAction === '跳转'"
                    >
                      <ElInput
                        v-model="formModel.clickActionUrl"
                        placeholder="站内路径如 /basic-settings/cube-system；外链须 http(s)，接收人点击会二次确认"
                        clearable
                        @blur="
                          () => {
                            const n = normalizeActionUrlForSave(formModel.clickActionUrl);
                            if (n.ok) formModel.clickActionUrl = n.value;
                          }
                        "
                      />
                    </ElFormItem>
                  </ElCol>
                </ElRow>
                <RepeatRuleFields
                  v-model:fixed-send-time="formModel.fixedSendTime"
                  v-model:repeat-cycle="formModel.repeatCycle"
                  v-model:repeat-send-time="formModel.repeatSendTime"
                  v-model:repeat-weekday="formModel.repeatWeekday"
                  v-model:repeat-month-day="formModel.repeatMonthDay"
                  v-model:repeat-end-date="formModel.repeatEndDate"
                  v-model:repeat-end-week="formModel.repeatEndWeek"
                  v-model:repeat-end-month="formModel.repeatEndMonth"
                  show-fixed-send-time
                />
                <ElFormItem label="发送前确认" class="message-push-send-summary-item">
                  <div class="message-push-send-confirm">
                    <header class="message-push-send-confirm__hero">
                      <span class="message-push-tag" :class="levelTagClass(formModel.level)">
                        {{ LEVEL_LABELS[formModel.level] }}
                      </span>
                      <span
                        class="message-push-send-confirm__hero-title"
                        :class="{ 'is-empty': !formModel.title.trim() }"
                      >
                        {{ formModel.title.trim() || '未填写标题' }}
                      </span>
                      <span class="message-push-send-confirm__hero-meta">
                        {{ sendConfirmHeroMeta }}
                      </span>
                    </header>
                    <div class="message-push-send-confirm__body">
                      <section
                        v-for="section in sendConfirmSections"
                        :key="section.title"
                        class="message-push-send-confirm__section"
                      >
                        <h5 class="message-push-send-confirm__section-title">
                          {{ section.title }}
                        </h5>
                        <dl class="message-push-send-confirm__rows">
                          <div
                            v-for="row in section.rows"
                            :key="row.label"
                            class="message-push-send-confirm__row"
                          >
                            <dt class="message-push-send-confirm__label">{{ row.label }}</dt>
                            <dd
                              class="message-push-send-confirm__value"
                              :class="{ 'is-empty': row.empty }"
                              :title="row.value"
                            >
                              {{ row.value }}
                            </dd>
                          </div>
                        </dl>
                      </section>
                    </div>
                  </div>
                </ElFormItem>
              </section>
            </ElForm>
          </div>

          <footer class="message-push-form-page__footer">
            <ElButton class="message-push-form-page__btn-reset" @click="handleReset">重置</ElButton>
            <div class="message-push-form-page__footer-actions">
              <ElButton
                type="primary"
                class="message-push-form-page__btn-send"
                :loading="saving"
                @click="handleSend"
              >
                {{ submitButtonLabel }}
              </ElButton>
            </div>
          </footer>
        </div>

        <aside class="message-push-form-page__preview">
          <div class="message-push-preview">
            <div class="message-push-preview__head">
              <h4 class="message-push-preview__heading">消息预览</h4>
              <p class="message-push-preview__hint">客户在站内信中将看到如下样式</p>
            </div>
            <div class="message-push-preview__panel">
              <article class="message-push-preview__item">
                <div class="message-push-preview__item-meta">
                  <span
                    class="message-push-preview__item-level"
                    :class="previewLevelClass(formModel.level)"
                  >
                    {{ LEVEL_LABELS[formModel.level] }}
                  </span>
                </div>
                <h5 class="message-push-preview__item-title">{{ previewTitle }}</h5>
                <p class="message-push-preview__item-time">发送时间：{{ previewSendTime }}</p>
                <img
                  v-if="hasPreviewImage && formModel.imagePosition === 'above'"
                  :src="imageDisplayUrl"
                  alt=""
                  class="message-push-preview__item-image message-push-preview__item-image--above"
                />
                <p class="message-push-preview__item-content">{{ previewContent }}</p>
                <img
                  v-if="hasPreviewImage && formModel.imagePosition === 'below'"
                  :src="imageDisplayUrl"
                  alt=""
                  class="message-push-preview__item-image message-push-preview__item-image--below"
                />
              </article>
            </div>
          </div>
        </aside>
      </div>

      <CustomerSelector
        v-model="selectorVisible"
        :readonly="formModel.enterpriseScope === 'all'"
        :initial-selected="selectedCustomers"
        @confirm="handleCustomerConfirm"
      />
    </section>
  </StandardDialog>
</template>

<style scoped lang="scss">
@use '../styles.scss';

.message-push-form {
  :deep(.el-form-item__content) {
    width: 100%;
    min-width: 0;
  }

  :deep(.el-form-item__content > .el-input),
  :deep(.el-form-item__content > .el-select),
  :deep(.el-form-item__content > .el-textarea) {
    width: 100%;
  }

  :deep(.el-select__wrapper) {
    width: 100%;
    box-sizing: border-box;
  }
}

.message-push-send-settings-row {
  width: 100%;

  :deep(.el-form-item__content) {
    display: flex;
    width: 100%;
    min-width: 0;
  }

  :deep(.el-form-item__content > .el-select),
  :deep(.el-form-item__content > .el-input) {
    flex: 1 1 auto;
    width: 100%;
    min-width: 0;
  }

  :deep(.el-select__wrapper) {
    width: 100%;
    box-sizing: border-box;
  }
}

.message-push-content-type-item {
  :deep(.el-form-item__content) {
    display: flex;
    width: 100%;
    min-width: 0;
  }

  :deep(.el-select) {
    width: 100%;
  }

  :deep(.el-select__wrapper) {
    width: 100%;
    box-sizing: border-box;
  }
}

.message-push-upload-row__side {
  :deep(.el-form-item__content) {
    display: flex;
    width: 100%;
    min-width: 0;
  }

  :deep(.el-select) {
    flex: 1 1 auto;
    width: 100%;
    min-width: 0;
  }

  :deep(.el-select__wrapper) {
    width: 100%;
    box-sizing: border-box;
  }
}

.message-push-send-summary-item {
  :deep(.el-form-item__content) {
    width: 100%;
  }
}
</style>

<style lang="scss">
.message-push-create-dialog.standard-dialog.el-dialog {
  display: flex;
  flex-direction: column;
  max-height: calc(100vh - 48px);
  margin: 24px auto;
  overflow: hidden;

  .el-dialog__header {
    flex-shrink: 0;
    margin-right: 0;
    padding: 16px 20px;
    border-bottom: 1px solid #ebeef5;
  }

  .el-dialog__body {
    display: flex;
    min-height: 0;
    flex: 1;
    flex-direction: column;
    padding: 0;
    overflow: hidden;
  }

  .message-push-create-dialog__control-full {
    width: 100%;
  }

  &.is-fullscreen {
    max-height: none;
    margin: 0;

    .el-dialog__body {
      flex: 1;
      min-height: 0;
      max-height: none;
      overflow: hidden;
    }
  }
}

.message-push-create-dialog .message-push-form-page--dialog {
  height: 100%;
  min-height: 0;

  .message-push-form-page__body {
    flex: 1;
    min-height: 0;
    max-height: none;
  }

  .message-push-form-page__main {
    flex: 1;
    min-height: 0;
  }

  .message-push-form-page__form-scroll {
    flex: 1;
    min-height: 0;
    overflow-y: auto;
  }

  .message-push-form-page__preview {
    align-self: stretch;
    overflow: hidden;
  }

  .message-push-preview {
    height: 100%;
    min-height: 0;
  }
}
</style>
