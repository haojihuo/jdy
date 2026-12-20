<script setup lang="ts">
import { computed, nextTick, reactive, ref, watch } from 'vue';
import type { FormInstance, FormRules, UploadFile } from 'element-plus';
import { ElMessage, ElMessageBox } from 'element-plus';
import {
  Connection,
  DataAnalysis,
  Document,
  Folder,
  Lock,
  OfficeBuilding,
  Promotion,
  Search,
  UploadFilled,
  User,
  UserFilled,
} from '@element-plus/icons-vue';
import { type FormDesignerDisplayFieldItem } from '@/service/api/form-designer';
import { type SystemConfigItem, getSystemConfigList } from '@/service/mock/system-config';
import {
  type TreeNode,
  fetchSystemColumnList,
  fetchSystemColumnTree,
} from '@/service/api/system-column';
import { useAuthStore } from '@/store/modules/auth';
import {
  memberAvatarChar,
  memberAvatarColor,
} from '@/views/form-designer/utils/member-field-utils';
import StandardDialog from '@/components/common/standard-dialog.vue';
import {
  type CompanyTaskMessageDTO,
  addCompanyMessageTask,
  companyDtoToReuseForm,
  companyFormToAddRequest,
  extractCrontabCreatedId,
  fetchCompanyMessageTaskDetail,
  fetchCompanyMessageTaskList,
  fetchCompanySendRecordDetailByTask,
  getCrontabBaseURL,
  getCrontabMutationFailureMessage,
  isCrontabMutationSuccess,
  isCrontabTimeoutError,
  mapIdsToPlatformPushAdminIdsDetailed,
  pushMessageToAdmins,
  resolveCompanyCid,
  resolveCompanyImmediateAdminIds,
  uploadMessageFile,
} from '../../api';
import { createDefaultRepeatRuleFields, isRepeatCycleActive } from '../../shared/repeat-rule';
import { formatCreateSendSuccessMessage } from '../../shared/create-send-feedback';
import {
  type CompanyImmediateSendEvidence,
  waitForCompanyImmediateSendRecords,
} from '../../shared/company-immediate-send-records';
import { rememberImmediateSendEvidence } from '../../shared/immediate-send-evidence';
import { normalizeActionUrlForSave } from '../../shared/action-url-policy';
import {
  isFixedSendTimeImmediate,
  refreshFixedSendTimeToNow,
  shouldTreatAsImmediateCreate,
  validateFutureFixedSendTime,
} from '../../shared/send-time';
import RepeatRuleFields from '../../shared/repeat-rule-fields.vue';
import {
  clearCompanyImmediateSendPending,
  rememberCompanyImmediateSendPending,
} from './immediate-send-pending';
import ReceiveScopePickerDialog from './receive-scope-picker-dialog.vue';
import {
  enrichScenarioFormFields,
  getCachedScenarioFormFields,
  loadScenarioFormDisplayFields,
  loadScenarioFormFieldsWithSchema,
  prefetchScenarioFormFields,
} from './scenario-fields-loader';
import { hydrateFormMemberFieldLabels } from './company-message-meta';
import {
  findDeletedScenarioFieldIds,
  isScenarioFormDeletedError,
  summarizeDeletedScenarioFields,
} from './scenario-integrity';
import FilterConditionsPanel from './filter-conditions-panel.vue';
import PushMessageFormSectionNav, { type FormSectionNavItem } from './form-section-nav.vue';
import TipCircle from './tip-circle.vue';
import { useCustomBodyEditor } from './use-custom-body-editor';
import {
  buildFilterConditionFields,
  isFilterDateType,
  validateFilterConditionsList,
} from './filter-condition-utils';
import {
  CLICK_ACTION_OPTIONS,
  CONFIRM_MECHANISM_OPTIONS,
  type DialogMode,
  FORM_DATETIME_REPEAT_OPTIONS,
  FORM_DATETIME_REPEAT_VALUES,
  GRADE_TO_LEVEL,
  IMAGE_POSITION_OPTIONS,
  LEVEL_LABELS,
  PLAIN_TEXT_DEFAULT_CONTENT,
  type PushLevel,
  type PushMessageForm,
  REMIND_CONDITION_MODE_OPTIONS,
  REMIND_TYPE_HINTS,
  REMIND_TYPE_OPTIONS,
  type RemindType,
  SYSTEM_LOCKED_VARIABLES,
  TRIGGER_SOURCE_LABEL,
  remindTypeToContentType,
} from './push-message-form-types';
import {
  type ContentDateFieldRef,
  buildContentFieldMapFromFields,
  buildDefaultCustomBody,
  collectContentFieldMap,
  extractContentVariableNames,
  isLockedContentVariable,
  resolveContentPlaceholdersForDisplay,
  resolveContentVariableDisplayLabel,
  wrapContentVariable,
} from './content-field-variables';
import {
  BUSINESS_TIME_OFFSET_MODE_OPTIONS,
  BUSINESS_TIME_OFFSET_UNIT_OPTIONS,
  buildReceiveScopeChips,
  clampBusinessTimeOffsetValue,
  cloneReceiveScopeState,
  createDefaultReceiveScopeState,
  hasDynamicReceiveScope,
  hasFixedReceiveScope,
  resolveBusinessTimeOffsetMin,
  validateReceiveScopeState,
} from './receive-scope';
import {
  resolveReuseScenarioErrorMessage,
  resolveScenarioFieldsError,
} from './scenario-fields-error';
import {
  hydrateFilterConditionsDisplayNames,
  hydrateReceiveScopeDisplayNames,
  resolveBusinessScenarioLabel,
} from './hydrate-company-push-display';
import {
  buildTaskConfigFingerprintFromAddRequest,
  findDuplicateActiveConfigs,
  formatDuplicateConfigWarning,
} from './task-config-fingerprint';

export type {
  DialogMode,
  FilterCondition,
  PushContentType,
  PushLevel,
  PushMessageForm,
  RemindType,
} from './push-message-form-types';

defineOptions({ name: 'PushMessageAddDialog' });

const visible = defineModel<boolean>({ required: true });

const props = withDefaults(
  defineProps<{
    /** 列表 id 可能是 number，统一按字符串用 */
    reuseId?: string | number | null;
  }>(),
  {
    reuseId: null,
  },
);

const reuseIdText = computed(() => {
  if (props.reuseId === null || props.reuseId === undefined || props.reuseId === '') return '';
  return String(props.reuseId).trim();
});

const emit = defineEmits<{
  sent: [options?: { checkLater?: boolean }];
}>();

const dialogMode = computed<DialogMode>(() => (reuseIdText.value ? 'reuse' : 'create'));
const dialogTitle = computed(() => (dialogMode.value === 'reuse' ? '复用消息' : '新增发布通知'));

function resolveImagePreviewUrl(rawPath: string): string {
  if (!rawPath) return '';
  if (rawPath.startsWith('http')) return rawPath;
  const base = getCrontabBaseURL().replace(/\/web\/?$/, '');
  const normalized = rawPath.replace(/^\.\.\//, '/');
  return `${base}${normalized.startsWith('/') ? '' : '/'}${normalized}`;
}

const authStore = useAuthStore();
const formRef = ref<FormInstance>();
const formScrollRef = ref<HTMLElement | null>(null);
/** 真正调创建/即时推送接口时才转圈；确认框前的准备只用静默锁防连点 */
const saving = ref(false);
const sendPhase = ref<'creating' | 'sending' | 'verifying' | null>(null);
const sendProgress = ref({ completed: 0, total: 0 });
const createBusy = ref(false);
const validatingScenario = ref(false);
const reuseSourceTitle = ref('');
const reuseScenarioWarning = ref('');
const deletedScenarioFieldIds = ref<string[]>([]);
const reuseBaselineForm = ref<PushMessageForm | null>(null);
const reuseLoading = ref(false);
const scenarioFields = ref<FormDesignerDisplayFieldItem[]>([]);
const scenarioPickerVisible = ref(false);
const scenarioPickerLoading = ref(false);
const scenarioColumnTreeLoading = ref(false);
const scenarioPickerSystems = ref<SystemConfigItem[]>([]);
const scenarioPickerSystemId = ref<number | null>(null);
const scenarioPickerColumnTree = ref<TreeNode[]>([]);
const scenarioPickerColumnId = ref<number | null>(null);
const scenarioPickerFields = ref<FormDesignerDisplayFieldItem[]>([]);
const scenarioPickerFieldsLoading = ref(false);
const tempSelectedFieldIds = ref<string[]>([]);
const scenarioSystemKeyword = ref('');
const scenarioColumnKeyword = ref('');
const scenarioFieldKeyword = ref('');
const scenarioColumnTreeRef = ref<{ filter: (value: string) => void } | null>(null);
const scenarioFieldsLoadError = ref('');
let scenarioFieldsLoadToken = 0;
let scenarioSystemsCache: SystemConfigItem[] | null = null;
const scenarioColumnTreeCache = new Map<number, TreeNode[]>();
const scenarioColumnTreeInflight = new Map<number, Promise<TreeNode[]>>();

const receiveScopePickerVisible = ref(false);
const filterPanelExpanded = ref(false);
const imagePreviewUrl = ref('');
const imageUploading = ref(false);
let imageObjectUrl = '';
let imageUploadAbortController: AbortController | null = null;
let imageUploadRequestId = 0;
let lastContentVariableNames = new Set<string>();
let skipContentFieldSync = false;

const operatorDisplay = computed(() => {
  const name = authStore.userInfo.userName?.trim() || '当前登录用户';
  return `${name}（当前登录用户）`;
});

const DEFAULT_FORM_STATE = (): PushMessageForm => ({
  title: '',
  level: 'normal',
  remindType: 'custom_time',
  contentType: 'text',
  systemId: null,
  columnId: null,
  businessScenarioLabel: '',
  businessFieldKeys: [],
  contentFieldMap: {},
  content: PLAIN_TEXT_DEFAULT_CONTENT,
  imageUrl: '',
  imagePosition: 'above',
  receiveScope: createDefaultReceiveScopeState(),
  filterConditions: [],
  remindConditionMode: 'any',
  triggerSource: TRIGGER_SOURCE_LABEL,
  clickAction: '无跳转',
  clickActionUrl: '',
  scheduleMode: 'fixed',
  businessTimeFieldKey: '',
  businessTimeFieldLabel: '',
  businessTimeOffsetMode: 'before',
  businessTimeOffsetValue: 5,
  businessTimeOffsetUnit: 'minute',
  pushChannels: ['站内信'],
  confirmMechanism: '不要求确认',
  fixedSendTime: '',
  ...createDefaultRepeatRuleFields(),
});

function buildReuseForm(dto: CompanyTaskMessageDTO): PushMessageForm {
  return {
    ...DEFAULT_FORM_STATE(),
    ...companyDtoToReuseForm(dto, {
      plainTextDefaultContent: PLAIN_TEXT_DEFAULT_CONTENT,
      triggerSourceLabel: TRIGGER_SOURCE_LABEL,
      gradeToLevel: GRADE_TO_LEVEL,
    }),
  };
}

const formModel = reactive<PushMessageForm>(DEFAULT_FORM_STATE());
const submitButtonLabel = computed(() => {
  if (sendPhase.value === 'sending') {
    return `发送中 ${sendProgress.value.completed}/${sendProgress.value.total}`;
  }
  if (sendPhase.value === 'verifying') return '核对发送结果中';
  if (sendPhase.value === 'creating') return '创建中';
  return formModel.remindType === 'custom_time' &&
    formModel.repeatCycle === '不重复' &&
    isFixedSendTimeImmediate(formModel.fixedSendTime)
    ? '创建并发送'
    : '创建';
});

const isFormDatetimeRemind = computed(() => formModel.remindType === 'form_datetime');
const isOnSubmitRemind = computed(() => formModel.remindType === 'on_submit');
const isCustomTimeRemind = computed(() => formModel.remindType === 'custom_time');
const isCustomContent = computed(() => formModel.remindType !== 'custom_time');

const PUSH_FORM_SECTIONS = computed<FormSectionNavItem[]>(() => {
  const sections: FormSectionNavItem[] = [
    { id: 'push-section-basic', label: '基础信息' },
    { id: 'push-section-content', label: '提醒内容' },
  ];
  if (!isCustomTimeRemind.value) {
    sections.push({ id: 'push-section-trigger', label: '触发与条件' });
  }
  sections.push(
    { id: 'push-section-receive', label: '接收人' },
    { id: 'push-section-send', label: '发送设置' },
  );
  return sections;
});

const formRules: FormRules<PushMessageForm> = {
  title: [
    { required: true, message: '请输入标题', trigger: 'blur' },
    { max: 50, message: '最多 50 字', trigger: 'blur' },
  ],
  content: [{ required: true, message: '请输入正文', trigger: 'blur' }],
  fixedSendTime: [
    {
      validator: (_rule, value, callback) => {
        if (formModel.remindType !== 'custom_time') {
          callback();
          return;
        }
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

const contentFieldLabelById = computed(() => {
  const map: Record<string, string> = { ...formModel.contentFieldMap };
  for (const field of scenarioFields.value) {
    const id = String(field.field_id || '').trim();
    if (id) {
      map[id] = field.label || id;
    }
  }
  for (const id of deletedScenarioFieldIds.value) {
    map[id] = '字段已删除';
  }
  return map;
});

const customBodyEditor = useCustomBodyEditor(
  () => formModel.content,
  (value) => {
    formModel.content = value;
  },
  (name) =>
    resolveContentVariableDisplayLabel(name, {
      scenarioLabel: formModel.businessScenarioLabel,
      fieldLabelById: contentFieldLabelById.value,
    }),
);

const hasBusinessScenario = computed(() => Boolean(formModel.systemId && formModel.columnId));

const selectableScenarioFields = computed(() =>
  scenarioFields.value.filter((item) => item.selectable && !item.is_subform_container),
);

const businessTotalFieldCount = computed(() => selectableScenarioFields.value.length);
/** 以正文实际变量为准（不含系统/表单名），避免与勾选 keys 短暂不同步 */
const businessReferencedFieldCount = computed(() => {
  let count = 0;
  for (const name of extractContentVariableNames(formModel.content)) {
    if (!SYSTEM_LOCKED_VARIABLES.has(name)) count += 1;
  }
  return count;
});

/** 筛选/触发条件可选字段：业务场景表单字段 + 固定元数据字段 */
const filterConditionFields = computed(() => buildFilterConditionFields(scenarioFields.value));

const selectablePickerFields = computed(() =>
  scenarioPickerFields.value.filter((item) => item.selectable && !item.is_subform_container),
);

const filteredSelectablePickerFields = computed(() => {
  const keyword = scenarioFieldKeyword.value.trim().toLowerCase();
  if (!keyword) return selectablePickerFields.value;
  return selectablePickerFields.value.filter((item) => {
    const label = (item.display_path || item.label || '').toLowerCase();
    const key = String(item.field_id || '').toLowerCase();
    return label.includes(keyword) || key.includes(keyword);
  });
});

const scenarioPickerSystemName = computed(() => {
  if (!scenarioPickerSystemId.value) return '';
  return (
    scenarioPickerSystems.value.find((item) => item.id === scenarioPickerSystemId.value)?.name ?? ''
  );
});

const filteredScenarioSystems = computed(() => {
  const keyword = scenarioSystemKeyword.value.trim().toLowerCase();
  if (!keyword) return scenarioPickerSystems.value;
  return scenarioPickerSystems.value.filter((item) => item.name.toLowerCase().includes(keyword));
});

const scenarioPickerColumnName = computed(() => {
  if (!scenarioPickerColumnId.value) return '';
  const node = findColumnNode(scenarioPickerColumnTree.value, scenarioPickerColumnId.value);
  return node?.name ?? `栏目#${scenarioPickerColumnId.value}`;
});

const scenarioPickerSummary = computed(() => {
  if (!scenarioPickerSystemId.value) return '请先选择系统';
  if (!scenarioPickerColumnId.value)
    return `已选系统：${scenarioPickerSystemName.value}，请选择表单栏目`;
  const fieldPart = tempSelectedFieldIds.value.length
    ? ` · 已选 ${tempSelectedFieldIds.value.length} 个字段`
    : ' · 可选字段插入正文变量';
  return `${scenarioPickerSystemName.value} / ${scenarioPickerColumnName.value}${fieldPart}`;
});

const scenarioFieldCheckAll = computed({
  get: () => {
    const selectable = selectablePickerFields.value;
    if (!selectable.length) return false;
    return selectable.every((item) => tempSelectedFieldIds.value.includes(item.field_id));
  },
  set: (checked: boolean) => {
    if (checked) {
      const allIds = selectablePickerFields.value.map((item) => item.field_id);
      const existing = tempSelectedFieldIds.value.filter((id) => allIds.includes(id));
      const appended = allIds.filter((id) => !existing.includes(id));
      tempSelectedFieldIds.value = [...existing, ...appended];
      return;
    }
    tempSelectedFieldIds.value = [];
  },
});

const scenarioFieldCheckIndeterminate = computed(() => {
  const selectable = selectablePickerFields.value;
  if (!selectable.length) return false;
  const selectedCount = selectable.filter((item) =>
    tempSelectedFieldIds.value.includes(item.field_id),
  ).length;
  return selectedCount > 0 && selectedCount < selectable.length;
});

const isBusinessScheduleMode = computed(() => formModel.remindType === 'form_datetime');
const isFixedScheduleMode = computed(() => formModel.remindType === 'custom_time');

/** 单据筛选里是否含日期/日期时间条件（与「立刻发」叠用时易空跑） */
const hasDateFilterConditions = computed(() =>
  formModel.filterConditions.some((item) => isFilterDateType(item.fieldType || '')),
);

/** 发送设置区补充说明（收进问号，不占行） */
const sendSettingsTip = computed(() => {
  if (isOnSubmitRemind.value) {
    return '新建提交成功时发送；修改已有单据不会触发。';
  }
  if (isFormDatetimeRemind.value) {
    if (formModel.businessTimeOffsetMode === 'current') {
      return '「当前」按单据日期字段那个时间点发，不是立刻推。想马上通知请改用「新数据提交时提醒」。仅启用后新建/改日期再保存的单据会挂提醒。';
    }
    return '仅启用后新建或再保存的单据会挂提醒；存量不自动补。提醒点已过的也不补发。';
  }
  if (isFixedScheduleMode.value && hasDateFilterConditions.value) {
    return '含日期筛选时，到点只对当时仍满足条件的单据生效。';
  }
  return '';
});

/** 提醒时机旁问号：选「当前」时重点说明 */
const businessTimeOffsetTip = computed(() => {
  if (formModel.businessTimeOffsetMode === 'current') {
    return '「当前」= 到该日期字段代表的时间再发，不是保存/提交后立刻发。\n字段仅有年月日时按当天 0:00；若当天白天才建单，通常已过点，不会补发。\n新增后马上通知请用「新数据提交时提醒」。';
  }
  if (formModel.businessTimeOffsetMode === 'before') {
    return '在日期字段时间之前 N 个单位发送。请选未来足够远的时间，避免挂作业时已过点。';
  }
  return '在日期字段时间之后 N 个单位发送。';
});

const formMemberFieldOptions = computed(() =>
  scenarioFields.value.filter(
    (item) =>
      item.selectable &&
      !item.is_subform_container &&
      (item.type === 'member' || item.type === 'member_picker' || item.type === 'member_multi'),
  ),
);

const businessTimeFieldCandidates = computed(() =>
  scenarioFields.value.filter(
    (item) =>
      item.selectable &&
      !item.is_subform_container &&
      !item.subform_field_id &&
      (item.type === 'date' || item.type === 'date_time' || item.type === 'datetime'),
  ),
);

/** 表单设计器「年-月」仅到月，无法锚定具体提醒日，不可作 B 触发字段 */
function isYearMonthOnlyDateField(field: {
  specialSettings?: Record<string, unknown> | null;
}): boolean {
  return String(field.specialSettings?.format ?? '').trim() === 'YYYY-MM';
}

function businessTimeFieldOptionLabel(field: {
  label: string;
  specialSettings?: Record<string, unknown> | null;
}) {
  return isYearMonthOnlyDateField(field) ? `${field.label}（年-月，不可用）` : field.label;
}

const businessTimeFieldOptions = computed(() =>
  businessTimeFieldCandidates.value.filter((item) => !isYearMonthOnlyDateField(item)),
);

const hasYearMonthOnlyDateFields = computed(() =>
  businessTimeFieldCandidates.value.some((item) => isYearMonthOnlyDateField(item)),
);

const selectedBusinessTimeFieldIsYearMonth = computed(() => {
  const key = String(formModel.businessTimeFieldKey || '').trim();
  if (!key) return false;
  const field = businessTimeFieldCandidates.value.find((item) => item.field_id === key);
  return field ? isYearMonthOnlyDateField(field) : false;
});

const receiveScopeChips = computed(() => buildReceiveScopeChips(formModel.receiveScope));

const businessTimeOffsetMin = computed(() =>
  resolveBusinessTimeOffsetMin(formModel.businessTimeOffsetUnit),
);

const businessTimeOffsetModeLabel = computed(
  () =>
    BUSINESS_TIME_OFFSET_MODE_OPTIONS.find(
      (item) => item.value === formModel.businessTimeOffsetMode,
    )?.label ?? '之前',
);

const businessTimeOffsetUnitLabel = computed(
  () =>
    BUSINESS_TIME_OFFSET_UNIT_OPTIONS.find(
      (item) => item.value === formModel.businessTimeOffsetUnit,
    )?.label ?? '天',
);

const businessTimeSummary = computed(() => {
  if (!isBusinessScheduleMode.value) return '—';
  if (!formModel.businessTimeFieldLabel) return '请选择日期字段';
  if (formModel.businessTimeOffsetMode === 'current') {
    return `${formModel.businessTimeFieldLabel} · 当前`;
  }
  return `${formModel.businessTimeFieldLabel} ${businessTimeOffsetModeLabel.value} ${formModel.businessTimeOffsetValue} ${businessTimeOffsetUnitLabel.value}`;
});

function currentDateFieldRef(): ContentDateFieldRef | null {
  if (!formModel.businessTimeFieldKey) return null;
  return {
    fieldId: formModel.businessTimeFieldKey,
    label: formModel.businessTimeFieldLabel,
  };
}

function handleBusinessTimeFieldChange(fieldKey: string) {
  const prevDateField = currentDateFieldRef();
  const field = businessTimeFieldOptions.value.find((item) => item.field_id === fieldKey);
  formModel.businessTimeFieldKey = fieldKey;
  formModel.businessTimeFieldLabel = field?.label ?? '';
  if (
    formModel.remindType === 'form_datetime' &&
    shouldReplaceContentWithDefault(formModel.content, resolveSelectedBodyFields(), prevDateField)
  ) {
    applyRemindTypeDefaultContent('form_datetime');
    nextTick(() => customBodyEditor.syncEditorFromModel());
  }
}

function openReceiveScopePicker() {
  receiveScopePickerVisible.value = true;
}

function receiveScopeChipIcon(kind: string) {
  if (kind === 'department' || kind === 'all') return OfficeBuilding;
  if (kind === 'field') return UserFilled;
  return User;
}

const previewTitle = computed(() => formModel.title.trim() || '请输入消息标题');

const previewSendTime = computed(() => {
  if (isOnSubmitRemind.value) return '新数据提交时';
  if (isBusinessScheduleMode.value) {
    return businessTimeSummary.value === '—' ? '请设置提醒时间' : businessTimeSummary.value;
  }
  return formModel.fixedSendTime ? formModel.fixedSendTime : '待确定发送时间';
});

const previewContent = computed(() => {
  const raw = formModel.content.trim() || '请输入消息正文';
  if (raw === '请输入消息正文') return raw;
  return resolveContentPlaceholdersForDisplay(raw, {
    scenarioLabel: formModel.businessScenarioLabel,
    fieldLabelById: contentFieldLabelById.value,
  });
});

const imageDisplayUrl = computed(() => imagePreviewUrl.value || formModel.imageUrl);
const hasPreviewImage = computed(() => Boolean(imageDisplayUrl.value));

function previewLevelClass(level: PushLevel) {
  if (level === 'urgent') return 'message-push-preview__item-level--urgent';
  if (level === 'important') return 'message-push-preview__item-level--important';
  return 'message-push-preview__item-level--normal';
}

function cloneFormState(form: PushMessageForm): PushMessageForm {
  return {
    ...form,
    businessFieldKeys: [...form.businessFieldKeys],
    contentFieldMap: { ...form.contentFieldMap },
    receiveScope: cloneReceiveScopeState(form.receiveScope),
    pushChannels: [...form.pushChannels],
    filterConditions: form.filterConditions.map((item) => ({
      ...item,
      memberRefs: [...(item.memberRefs ?? [])],
      departmentRefs: [...(item.departmentRefs ?? [])],
    })),
  };
}

function cancelCurrentImageUpload() {
  imageUploadRequestId += 1;
  imageUploadAbortController?.abort();
  imageUploadAbortController = null;
  imageUploading.value = false;
}

function applyFormState(state: PushMessageForm) {
  cancelCurrentImageUpload();
  if (imageObjectUrl && state.imageUrl !== imageObjectUrl) {
    URL.revokeObjectURL(imageObjectUrl);
    imageObjectUrl = '';
  }
  imagePreviewUrl.value = '';
  Object.assign(formModel, cloneFormState(state));
}

function validateBusinessSchedule(): string | null {
  if (formModel.remindType !== 'form_datetime') return null;
  if (!hasBusinessScenario.value) return '请先选择业务场景后再配置表单日期提醒';
  if (!formModel.businessTimeFieldKey) return '请选择开始提醒时间的日期字段';
  return null;
}

function fieldVariable(label: string) {
  return wrapContentVariable(label);
}

async function openScenarioPicker() {
  customBodyEditor.saveSelection();
  scenarioPickerVisible.value = true;
  scenarioPickerSystemId.value = formModel.systemId;
  scenarioPickerColumnId.value = formModel.columnId;
  tempSelectedFieldIds.value = [...formModel.businessFieldKeys];
  scenarioSystemKeyword.value = '';
  scenarioColumnKeyword.value = '';
  scenarioFieldKeyword.value = '';
  scenarioPickerColumnTree.value = [];
  scenarioPickerFields.value = [];
  scenarioFieldsLoadError.value = '';
  scenarioFieldsLoadToken += 1;

  // 先出系统列表，栏目树/字段后台再拉，避免整窗长时间转圈
  scenarioPickerLoading.value = true;
  try {
    if (!scenarioSystemsCache?.length) {
      scenarioSystemsCache = await getSystemConfigList();
    }
    scenarioPickerSystems.value = scenarioSystemsCache;
  } catch (error) {
    ElMessage.error(error instanceof Error ? error.message : '系统列表加载失败');
    return;
  } finally {
    scenarioPickerLoading.value = false;
  }

  const preferredSystemId = formModel.systemId ?? scenarioPickerSystems.value[0]?.id ?? null;
  if (preferredSystemId) {
    await selectScenarioSystem(preferredSystemId, formModel.columnId ?? undefined);
  }
}

function resolveFieldsByIds(
  fieldIds: string[],
  fields: FormDesignerDisplayFieldItem[],
): FormDesignerDisplayFieldItem[] {
  const fieldMap = new Map(fields.map((item) => [item.field_id, item]));
  return fieldIds
    .map((id) => fieldMap.get(id))
    .filter((item): item is FormDesignerDisplayFieldItem => Boolean(item));
}

function refreshContentVariableSnapshot(content = formModel.content) {
  lastContentVariableNames = extractContentVariableNames(content);
}

function syncBusinessFieldKeysAfterContentChange(content: string) {
  if (!isCustomContent.value || skipContentFieldSync) return;

  const currentNames = extractContentVariableNames(content);
  const removedNames = [...lastContentVariableNames].filter((name) => !currentNames.has(name));
  lastContentVariableNames = currentNames;

  if (!removedNames.length) return;

  const removedFieldIds = new Set(removedNames.filter((name) => !isLockedContentVariable(name)));
  if (!removedFieldIds.size) return;

  const nextKeys = formModel.businessFieldKeys.filter((fieldId) => !removedFieldIds.has(fieldId));
  formModel.businessFieldKeys = nextKeys;

  formModel.contentFieldMap = Object.fromEntries(
    Object.entries(formModel.contentFieldMap).filter(([fieldId]) => !removedFieldIds.has(fieldId)),
  );

  if (scenarioPickerVisible.value) {
    tempSelectedFieldIds.value = tempSelectedFieldIds.value.filter((id) => nextKeys.includes(id));
  }
}

function findColumnNode(nodes: TreeNode[], columnId: number): TreeNode | null {
  for (const node of nodes) {
    if (node.column_id === columnId || Number(node.id) === columnId) return node;
    if (node.children?.length) {
      const matched = findColumnNode(node.children, columnId);
      if (matched) return matched;
    }
  }
  return null;
}

function scenarioColumnTreeIcon(node: TreeNode) {
  if (node.kind === 'group') return Folder;
  if (node.kind === 'form') return node.formType === 'flow' ? Promotion : Document;
  if (node.kind === 'aggregate') return Connection;
  return DataAnalysis;
}

function filterScenarioColumnNode(value: string, data: TreeNode) {
  if (!value.trim()) return true;
  return data.name.toLowerCase().includes(value.trim().toLowerCase());
}

function applyScenarioColumnTreeFilter() {
  scenarioColumnTreeRef.value?.filter(scenarioColumnKeyword.value.trim());
}

function resolveSelectedBodyFields(): FormDesignerDisplayFieldItem[] {
  if (!formModel.businessFieldKeys.length) return [];
  const selected = new Set(formModel.businessFieldKeys);
  return scenarioFields.value.filter((item) => selected.has(item.field_id));
}

function collectKnownDefaultBodies(
  fields: FormDesignerDisplayFieldItem[],
  dateField: ContentDateFieldRef | null,
): Set<string> {
  const known = new Set<string>(['', PLAIN_TEXT_DEFAULT_CONTENT.trim()]);
  // 旧版示例 / 多段套话，便于识别未手改内容并允许替换
  known.add('平台将于今晚 22:00-23:00 进行系统维护，请提前安排相关工作。');
  known.add(
    '您好，\n\n【{{系统名称}}】通知：关于「{{表单名称}}」，请及时关注。\n\n请进入系统查看并处理。',
  );
  known.add(
    '您好，\n\n【{{系统名称}}】提醒：「{{表单名称}}」相关事项即将到期，请及时处理。\n\n请进入系统查看并处理。',
  );
  known.add(
    '您好，\n\n【{{系统名称}}】通知：「{{表单名称}}」有新数据提交，请及时查看。\n\n请进入系统查看并处理。',
  );
  for (const type of ['form_datetime', 'on_submit'] as const) {
    known.add(buildDefaultCustomBody(type, fields, dateField).trim());
    known.add(buildDefaultCustomBody(type, [], dateField).trim());
    known.add(buildDefaultCustomBody(type, fields, null).trim());
    known.add(buildDefaultCustomBody(type, [], null).trim());
  }
  return known;
}

function shouldReplaceContentWithDefault(
  content: string,
  fields: FormDesignerDisplayFieldItem[],
  dateField: ContentDateFieldRef | null,
) {
  return collectKnownDefaultBodies(fields, dateField).has(content.trim());
}

function syncContentFieldMapFromBody(
  fields: Array<{ field_id?: string; label?: string }>,
  dateField?: ContentDateFieldRef | null,
) {
  const extra = dateField?.fieldId ? [{ field_id: dateField.fieldId, label: dateField.label }] : [];
  formModel.contentFieldMap = buildContentFieldMapFromFields([...fields, ...extra]);
}

function applyRemindTypeDefaultContent(remindType: RemindType) {
  if (remindType === 'custom_time') {
    formModel.content = PLAIN_TEXT_DEFAULT_CONTENT;
    formModel.contentFieldMap = {};
    return;
  }
  const fields = resolveSelectedBodyFields();
  const dateField = remindType === 'form_datetime' ? currentDateFieldRef() : null;
  formModel.content = buildDefaultCustomBody(remindType, fields, dateField);
  syncContentFieldMapFromBody(fields, dateField);
}

function handleRemindTypeChange(value: RemindType) {
  const previousFields = resolveSelectedBodyFields();
  const previousDateField = currentDateFieldRef();
  const canReplace = shouldReplaceContentWithDefault(
    formModel.content,
    previousFields,
    previousDateField,
  );

  formModel.remindType = value;
  formModel.contentType = remindTypeToContentType(value);

  if (value === 'custom_time') {
    formModel.businessFieldKeys = [];
    formModel.filterConditions = [];
    formModel.remindConditionMode = 'any';
    formModel.systemId = null;
    formModel.columnId = null;
    formModel.businessScenarioLabel = '';
    formModel.receiveScope.formDesigner = false;
    formModel.receiveScope.formMemberFields = [];
    formModel.scheduleMode = 'fixed';
    formModel.businessTimeFieldKey = '';
    formModel.businessTimeFieldLabel = '';
    formModel.businessTimeOffsetMode = 'before';
    formModel.businessTimeOffsetValue = 5;
    formModel.businessTimeOffsetUnit = 'minute';
    formModel.contentFieldMap = {};
    if (canReplace || /\{\{[^}]+\}\}/.test(formModel.content)) {
      applyRemindTypeDefaultContent('custom_time');
    }
    refreshContentVariableSnapshot(formModel.content);
    nextTick(() => customBodyEditor.syncEditorFromModel());
    return;
  }

  if (value === 'form_datetime') {
    formModel.scheduleMode = 'business';
    formModel.businessTimeOffsetMode = 'before';
    formModel.businessTimeOffsetValue = 5;
    formModel.businessTimeOffsetUnit = 'minute';
    formModel.fixedSendTime = '';
    if (
      !FORM_DATETIME_REPEAT_VALUES.includes(
        formModel.repeatCycle as (typeof FORM_DATETIME_REPEAT_VALUES)[number],
      )
    ) {
      formModel.repeatCycle = '不重复';
    }
  } else {
    formModel.scheduleMode = 'fixed';
    formModel.businessTimeFieldKey = '';
    formModel.businessTimeFieldLabel = '';
    formModel.repeatCycle = '不重复';
    formModel.fixedSendTime = '';
  }

  if (canReplace) {
    applyRemindTypeDefaultContent(value);
  }

  refreshContentVariableSnapshot(formModel.content);
  nextTick(() => customBodyEditor.syncEditorFromModel());
}

function handleRemindConditionModeChange(mode: 'any' | 'match') {
  formModel.remindConditionMode = mode;
  if (mode === 'any') {
    formModel.filterConditions = [];
    filterPanelExpanded.value = false;
  } else {
    filterPanelExpanded.value = true;
  }
}

async function selectScenarioSystem(systemId: number, preferredColumnId?: number) {
  if (
    scenarioPickerSystemId.value === systemId &&
    scenarioPickerColumnTree.value.length &&
    !preferredColumnId
  ) {
    return;
  }

  if (scenarioPickerSystemId.value !== systemId) {
    scenarioPickerColumnId.value = null;
    scenarioPickerFields.value = [];
    scenarioColumnKeyword.value = '';
    scenarioFieldKeyword.value = '';
  }
  scenarioPickerSystemId.value = systemId;
  scenarioColumnTreeLoading.value = true;

  try {
    let tree = scenarioColumnTreeCache.get(systemId);
    if (!tree) {
      let inflight = scenarioColumnTreeInflight.get(systemId);
      if (!inflight) {
        inflight = fetchSystemColumnTree(systemId)
          .then((nodes) => {
            scenarioColumnTreeCache.set(systemId, nodes || []);
            return nodes || [];
          })
          .finally(() => {
            scenarioColumnTreeInflight.delete(systemId);
          });
        scenarioColumnTreeInflight.set(systemId, inflight);
      }
      tree = await inflight;
    }
    scenarioPickerColumnTree.value = tree || [];
    if (preferredColumnId) {
      const matched = findColumnNode(scenarioPickerColumnTree.value, preferredColumnId);
      if (matched?.column_id) {
        await selectScenarioColumn(matched, true);
      }
    }
    applyScenarioColumnTreeFilter();
  } catch {
    scenarioPickerColumnTree.value = [];
    ElMessage.error('栏目加载失败，请稍后重试');
  } finally {
    scenarioColumnTreeLoading.value = false;
  }
}

function isScenarioFieldsLoadStale(token: number, systemId: number, columnId: number) {
  return (
    token !== scenarioFieldsLoadToken ||
    scenarioPickerSystemId.value !== systemId ||
    scenarioPickerColumnId.value !== columnId
  );
}

async function loadScenarioPickerFields(systemId: number, columnId: number) {
  scenarioFieldsLoadToken += 1;
  const requestToken = scenarioFieldsLoadToken;
  const cached = getCachedScenarioFormFields(systemId, columnId);
  if (cached?.length) {
    if (isScenarioFieldsLoadStale(requestToken, systemId, columnId)) return;
    scenarioPickerFields.value = cached;
    scenarioPickerFieldsLoading.value = false;
    scenarioFieldsLoadError.value = '';
    refreshScenarioPickerFields(systemId, columnId, requestToken).catch((error) => {
      if (isScenarioFieldsLoadStale(requestToken, systemId, columnId)) return;
      ElMessage.warning(
        resolveScenarioFieldsError(error).message || '场景字段刷新失败，筛选选项可能不完整',
      );
    });
    return;
  }

  scenarioPickerFieldsLoading.value = true;
  scenarioFieldsLoadError.value = '';
  try {
    const items = await loadScenarioFormDisplayFields(systemId, columnId);
    if (isScenarioFieldsLoadStale(requestToken, systemId, columnId)) return;
    scenarioPickerFields.value = items;
    scenarioFieldsLoadError.value = '';
    enrichScenarioFormFields(systemId, columnId).catch(() => {
      ElMessage.warning('场景字段补充信息加载失败，筛选条件的日期/数字格式可能不完整');
    });
  } catch (error) {
    if (isScenarioFieldsLoadStale(requestToken, systemId, columnId)) return;
    scenarioPickerFields.value = [];
    scenarioFieldsLoadError.value = resolveScenarioFieldsError(error).message;
  } finally {
    if (!isScenarioFieldsLoadStale(requestToken, systemId, columnId)) {
      scenarioPickerFieldsLoading.value = false;
    }
  }
}

async function refreshScenarioPickerFields(
  systemId: number,
  columnId: number,
  requestToken = scenarioFieldsLoadToken,
) {
  try {
    const items = await loadScenarioFormDisplayFields(systemId, columnId, { force: true });
    if (isScenarioFieldsLoadStale(requestToken, systemId, columnId)) return;
    scenarioPickerFields.value = items;
    scenarioFieldsLoadError.value = '';
    enrichScenarioFormFields(systemId, columnId).catch(() => {
      ElMessage.warning('场景字段补充信息加载失败，筛选条件的日期/数字格式可能不完整');
    });
  } catch {
    // 保留缓存展示；刷新失败给出轻提示
    if (!isScenarioFieldsLoadStale(requestToken, systemId, columnId)) {
      ElMessage.warning('场景字段刷新失败，当前可能仍是缓存数据');
    }
  }
}

function handleScenarioColumnHover(node: TreeNode) {
  if (node.kind !== 'form' || !node.column_id || !scenarioPickerSystemId.value) return;
  prefetchScenarioFormFields(scenarioPickerSystemId.value, node.column_id);
}

async function selectScenarioColumn(node: TreeNode, preserveFieldSelection = false) {
  if (node.kind !== 'form' || !node.column_id || !scenarioPickerSystemId.value) return;
  scenarioPickerColumnId.value = node.column_id;
  scenarioFieldsLoadError.value = '';
  scenarioFieldKeyword.value = '';
  scenarioPickerFields.value = [];
  if (!preserveFieldSelection) {
    tempSelectedFieldIds.value = [];
  }
  await loadScenarioPickerFields(scenarioPickerSystemId.value, node.column_id);
}

function handleScenarioColumnClick(node: TreeNode) {
  if (node.kind !== 'form' || !node.column_id) return;
  selectScenarioColumn(node).catch((error) => {
    ElMessage.warning(resolveScenarioFieldsError(error).message || '加载场景字段失败');
  });
}

function toggleScenarioField(fieldId: string, checked: boolean) {
  const ids = [...tempSelectedFieldIds.value];
  const index = ids.indexOf(fieldId);
  if (checked) {
    if (index === -1) ids.push(fieldId);
  } else if (index !== -1) {
    ids.splice(index, 1);
  }
  tempSelectedFieldIds.value = ids;
}

async function resolveScenarioColumnDisplayName(
  systemId: number,
  columnId: number,
): Promise<string> {
  const columnNode = findColumnNode(scenarioPickerColumnTree.value, columnId);
  let columnName = columnNode?.name?.trim() || '';
  if (columnName && !/^栏目#\d+$/u.test(columnName)) return columnName;
  try {
    const columns = await fetchSystemColumnList(systemId);
    const hit = columns.find((item) => Number(item.id) === columnId);
    columnName = String(hit?.name || '').trim();
  } catch {
    /* 保留兜底 */
  }
  return columnName || `栏目#${columnId}`;
}

async function confirmScenarioSelection() {
  if (!scenarioPickerSystemId.value || !scenarioPickerColumnId.value) {
    ElMessage.warning('请选择系统和表单栏目');
    return;
  }
  if (scenarioPickerFieldsLoading.value) {
    ElMessage.info('字段加载中，请稍候');
    return;
  }
  if (scenarioFieldsLoadError.value) {
    ElMessage.warning(scenarioFieldsLoadError.value);
    return;
  }

  const selectedSystemId = scenarioPickerSystemId.value;
  const selectedColumnId = scenarioPickerColumnId.value;
  try {
    const refreshedFields = await loadScenarioFormDisplayFields(
      selectedSystemId,
      selectedColumnId,
      { force: true },
    );
    if (
      scenarioPickerSystemId.value !== selectedSystemId ||
      scenarioPickerColumnId.value !== selectedColumnId
    ) {
      ElMessage.info('业务场景已变化，请核对字段后再次确认');
      return;
    }
    scenarioPickerFields.value = refreshedFields;
  } catch (error) {
    ElMessage.warning(
      isScenarioFormDeletedError(error)
        ? '表单不可用（可能已删除），请核实并重新选择业务场景'
        : '表单字段核验失败，请稍后重试',
    );
    return;
  }

  const availableIds = new Set(scenarioPickerFields.value.map((field) => field.field_id));
  const removedIds = tempSelectedFieldIds.value.filter((id) => !availableIds.has(id));
  if (removedIds.length) {
    tempSelectedFieldIds.value = tempSelectedFieldIds.value.filter((id) => availableIds.has(id));
    ElMessage.warning('所选字段中有已删除项，已从勾选中移除；请核对后再次确认');
    return;
  }

  const columnName = await resolveScenarioColumnDisplayName(
    scenarioPickerSystemId.value,
    scenarioPickerColumnId.value,
  );
  const systemName = scenarioPickerSystemName.value || `系统#${scenarioPickerSystemId.value}`;
  const scenarioLabel = `${systemName} / ${columnName}`;

  const selectedFields = resolveFieldsByIds(
    tempSelectedFieldIds.value,
    selectablePickerFields.value,
  );

  const previousSystemId = formModel.systemId;
  const previousColumnId = formModel.columnId;
  const scenarioChanged =
    previousSystemId !== scenarioPickerSystemId.value ||
    previousColumnId !== scenarioPickerColumnId.value;

  if (scenarioChanged) {
    // 换表单后旧字段 ID 全部失效：动态接收、筛选、业务时间一并清空，避免「侧栏有数量、列表无勾选」
    formModel.filterConditions = [];
    formModel.receiveScope.formDesigner = false;
    formModel.receiveScope.formMemberFields = [];
    formModel.businessTimeFieldKey = '';
    formModel.businessTimeFieldLabel = '';
    formModel.businessTimeOffsetMode = 'before';
    formModel.businessTimeOffsetValue = 5;
    formModel.businessTimeOffsetUnit = 'minute';
    if (formModel.remindType === 'form_datetime') {
      formModel.scheduleMode = 'business';
    }
    if (previousSystemId || previousColumnId) {
      ElMessage.info('已更换业务表单，表单成员字段、单据筛选与业务时间已重置，请按需重新配置');
    }
  }

  formModel.systemId = scenarioPickerSystemId.value;
  formModel.columnId = scenarioPickerColumnId.value;
  formModel.businessScenarioLabel = scenarioLabel;
  reuseScenarioWarning.value = '';
  deletedScenarioFieldIds.value = [];
  scenarioFields.value = [...scenarioPickerFields.value];
  if (formModel.systemId && formModel.columnId) {
    enrichScenarioFormFields(formModel.systemId, formModel.columnId).then((enriched) => {
      if (
        formModel.systemId === scenarioPickerSystemId.value &&
        formModel.columnId === scenarioPickerColumnId.value
      ) {
        scenarioFields.value = enriched;
        formModel.filterConditions.forEach((condition) => {
          const field = enriched.find((item) => item.field_id === condition.fieldKey);
          if (!field) return;
          condition.fieldLabel = field.label;
          condition.fieldType = field.type;
          condition.specialSettings = field.specialSettings as Record<string, unknown> | undefined;
        });
      }
    });
  }

  skipContentFieldSync = true;

  // 确认即按当前勾选重写默认正文（勾几个就写几个；全不勾则只有系统/表单套话）
  const fieldsForBody = selectedFields;
  const dateField = formModel.remindType === 'form_datetime' ? currentDateFieldRef() : null;
  formModel.content = buildDefaultCustomBody(
    formModel.remindType === 'on_submit' ? 'on_submit' : 'form_datetime',
    fieldsForBody,
    dateField,
  );
  formModel.businessFieldKeys = fieldsForBody.map((item) => item.field_id);
  syncContentFieldMapFromBody(fieldsForBody, dateField);
  scenarioPickerVisible.value = false;
  refreshContentVariableSnapshot(formModel.content);
  skipContentFieldSync = false;
  nextTick(() => customBodyEditor.syncEditorFromModel());
}

function validateFilterConditions() {
  if (!isCustomContent.value) return null;
  if (formModel.remindConditionMode !== 'match') return null;
  if (!formModel.filterConditions.length) {
    return '请至少配置一条提醒条件，或改为「任意数据」';
  }
  return validateFilterConditionsList(formModel.filterConditions);
}

function validateRepeatRuleFields() {
  if (formModel.remindType === 'on_submit') return null;
  if (!isRepeatCycleActive(formModel.repeatCycle)) return null;

  if (formModel.remindType === 'form_datetime') {
    if (!formModel.repeatEndDate.trim()) return '请选择结束提醒时间';
    return null;
  }

  if (!formModel.repeatSendTime.trim()) return '请选择重复发送时间';
  if (
    (formModel.repeatCycle === '每天' || formModel.repeatCycle === '每年') &&
    !formModel.repeatEndDate.trim()
  ) {
    return '请选择重复结束日期';
  }
  if (
    (formModel.repeatCycle === '每周' || formModel.repeatCycle === '每两周') &&
    !formModel.repeatEndWeek.trim() &&
    !formModel.repeatEndDate.trim()
  ) {
    return '请选择重复结束周';
  }
  if (formModel.repeatCycle === '每月' && !formModel.repeatEndMonth.trim()) {
    return '请选择重复结束月份';
  }
  return null;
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

async function hydrateReuseScenarioContext() {
  if (!formModel.systemId || !formModel.columnId) return;

  // 列表能靠 ID 拼出「系统 / 表单」，复用只补场景文案，不改写正文（正文变量保持 {{系统名称}} / {{field_id}}）
  if (!String(formModel.businessScenarioLabel || '').trim()) {
    const label = await resolveBusinessScenarioLabel(formModel.systemId, formModel.columnId);
    if (label) {
      formModel.businessScenarioLabel = label;
    }
  }

  const applyScenarioFieldContext = (fields: FormDesignerDisplayFieldItem[]) => {
    scenarioFields.value = fields;

    if (formModel.receiveScope.formMemberFields.length) {
      formModel.receiveScope.formMemberFields = hydrateFormMemberFieldLabels(
        formModel.receiveScope.formMemberFields,
        fields,
      );
    }

    if (formModel.businessTimeFieldKey && !formModel.businessTimeFieldLabel) {
      const field = fields.find((item) => item.field_id === formModel.businessTimeFieldKey);
      formModel.businessTimeFieldLabel = field?.label ?? '';
    }

    formModel.filterConditions.forEach((condition) => {
      const field = fields.find((item) => item.field_id === condition.fieldKey);
      if (!field) return;
      condition.fieldLabel = field.label;
      condition.fieldType = field.type;
      condition.specialSettings = field.specialSettings as Record<string, unknown> | undefined;
    });

    if (formModel.filterConditions.length) {
      filterPanelExpanded.value = true;
    }

    formModel.contentFieldMap = collectContentFieldMap(formModel.content, {
      ...formModel.contentFieldMap,
      ...buildContentFieldMapFromFields(fields),
    });
    customBodyEditor.refreshVariableDisplayLabels();
  };

  try {
    const items = await loadScenarioFormDisplayFields(formModel.systemId, formModel.columnId, {
      force: true,
    });
    applyScenarioFieldContext(items);
    reuseScenarioWarning.value = '';
    deletedScenarioFieldIds.value = resolveDeletedFormFields(items);

    loadScenarioFormFieldsWithSchema(formModel.systemId, formModel.columnId)
      .then(applyScenarioFieldContext)
      .catch(() => {
        ElMessage.warning('场景字段补充信息加载失败，筛选条件可能不完整');
      });
  } catch (error) {
    reuseScenarioWarning.value = isScenarioFormDeletedError(error)
      ? '表单不可用（可能已删除），原任务暂不能复用；请核实业务场景'
      : resolveReuseScenarioErrorMessage(error);
    ElMessage.warning(reuseScenarioWarning.value);
  }

  refreshContentVariableSnapshot(formModel.content);
  await nextTick();
  customBodyEditor.refreshVariableDisplayLabels();
}

async function initializeFormState() {
  reuseSourceTitle.value = '';
  reuseScenarioWarning.value = '';
  deletedScenarioFieldIds.value = [];
  reuseBaselineForm.value = null;

  if (reuseIdText.value) {
    // 仅挡住「拉详情」；人名/场景补齐放到表单可见之后，避免复用一直转圈
    reuseLoading.value = true;
    applyFormState({
      ...DEFAULT_FORM_STATE(),
      receiveScope: {
        ...createDefaultReceiveScopeState(),
        allStaff: false,
      },
    });
    scenarioFields.value = [];
    refreshContentVariableSnapshot(formModel.content);
    try {
      const { data, error } = await fetchCompanyMessageTaskDetail(reuseIdText.value);
      if (error || !data) {
        ElMessage.error(`获取消息详情失败：${error?.message || '未知错误'}`);
        return;
      }
      const dto = data;
      reuseSourceTitle.value = dto.title || '';
      const reuseForm = buildReuseForm(dto);
      applyFormState(reuseForm);
      if (dto.image) {
        imagePreviewUrl.value = resolveImagePreviewUrl(dto.image);
      }
      reuseBaselineForm.value = cloneFormState(formModel);
      refreshContentVariableSnapshot(formModel.content);
      await nextTick();
      reuseLoading.value = false;

      // 后台补齐展示名 / 场景字段，不挡编辑
      try {
        const hydratedScope = await hydrateReceiveScopeDisplayNames(reuseForm.receiveScope);
        formModel.receiveScope = hydratedScope;
        formModel.filterConditions = await hydrateFilterConditionsDisplayNames(
          formModel.filterConditions,
        );
        await hydrateReuseScenarioContext();
        reuseBaselineForm.value = cloneFormState(formModel);
        refreshContentVariableSnapshot(formModel.content);
      } catch {
        // 补齐失败不阻断复用编辑；表单已有 ID 级配置
      }
    } finally {
      reuseLoading.value = false;
    }
    return;
  }

  reuseLoading.value = false;
  applyFormState(DEFAULT_FORM_STATE());
  scenarioFields.value = [];
  reuseBaselineForm.value = null;
  refreshContentVariableSnapshot(formModel.content);
}

async function handleImageChange(uploadFile: UploadFile) {
  const raw = uploadFile.raw;
  if (!raw) return;
  cancelCurrentImageUpload();
  const requestId = imageUploadRequestId;
  const controller = new AbortController();
  imageUploadAbortController = controller;
  if (imageObjectUrl) URL.revokeObjectURL(imageObjectUrl);
  imageObjectUrl = URL.createObjectURL(raw);
  imagePreviewUrl.value = imageObjectUrl;
  formModel.imageUrl = '';

  imageUploading.value = true;
  try {
    const { data, error } = await uploadMessageFile(raw, controller.signal);
    if (requestId !== imageUploadRequestId) return;
    if (error || typeof data !== 'string' || !data.trim()) {
      ElMessage.error(error?.message || '图片上传未返回有效地址，请重试');
      imagePreviewUrl.value = '';
      if (imageObjectUrl) URL.revokeObjectURL(imageObjectUrl);
      imageObjectUrl = '';
      return;
    }
    formModel.imageUrl = data;
  } catch {
    if (requestId !== imageUploadRequestId) return;
    ElMessage.error('图片上传失败，请重试');
    imagePreviewUrl.value = '';
    if (imageObjectUrl) URL.revokeObjectURL(imageObjectUrl);
    imageObjectUrl = '';
  } finally {
    if (requestId === imageUploadRequestId) {
      imageUploading.value = false;
      imageUploadAbortController = null;
    }
  }
}

function clearImage() {
  cancelCurrentImageUpload();
  if (imageObjectUrl) URL.revokeObjectURL(imageObjectUrl);
  imageObjectUrl = '';
  imagePreviewUrl.value = '';
  formModel.imageUrl = '';
}

function handleReset() {
  if (reuseBaselineForm.value) {
    applyFormState(reuseBaselineForm.value);
    if (reuseBaselineForm.value.imageUrl) {
      imagePreviewUrl.value = resolveImagePreviewUrl(reuseBaselineForm.value.imageUrl);
    }
    formRef.value?.clearValidate();
    refreshContentVariableSnapshot(formModel.content);
    ElMessage.success('已重置为复用带入的内容');
    return;
  }

  applyFormState(DEFAULT_FORM_STATE());
  scenarioFields.value = [];
  formRef.value?.clearValidate();
  refreshContentVariableSnapshot(formModel.content);
  ElMessage.success('已重置为默认内容');
}

watch(
  () => [visible.value, reuseIdText.value] as const,
  ([open]) => {
    if (open) initializeFormState();
    else cancelCurrentImageUpload();
  },
);

watch(
  () => formModel.remindType,
  (type) => {
    formModel.contentType = remindTypeToContentType(type);
    if (type === 'form_datetime' && !formModel.businessTimeFieldKey) {
      const first = businessTimeFieldOptions.value[0];
      if (first) {
        handleBusinessTimeFieldChange(first.field_id);
      }
    }
  },
);

function resolveDeletedFormFields(fields: FormDesignerDisplayFieldItem[]) {
  return findDeletedScenarioFieldIds(
    {
      content: formModel.content,
      selectedFieldIds: formModel.businessFieldKeys,
      dateFieldId: formModel.remindType === 'form_datetime' ? formModel.businessTimeFieldKey : '',
      filterFieldIds: formModel.filterConditions.map((item) => item.fieldKey),
      memberFieldIds: formModel.receiveScope.formMemberFields.map((item) => item.fieldKey),
    },
    fields,
  );
}

watch(
  () => [formModel.businessTimeOffsetUnit, formModel.businessTimeOffsetValue] as const,
  ([unit, value]) => {
    const next = clampBusinessTimeOffsetValue(value, unit);
    if (next !== value) {
      formModel.businessTimeOffsetValue = next;
    }
  },
);

watch(
  () => formModel.content,
  (content) => {
    syncBusinessFieldKeysAfterContentChange(content);
  },
);

watch(
  [() => formModel.content, customBodyEditor.editorRef, () => isCustomContent.value],
  () => {
    if (!isCustomContent.value) return;
    customBodyEditor.syncEditorFromModelIfStale();
  },
  { immediate: true },
);

watch(
  () => formModel.businessScenarioLabel,
  () => {
    if (!isCustomContent.value) return;
    nextTick(() => customBodyEditor.refreshVariableDisplayLabels());
  },
);

watch(scenarioColumnKeyword, () => {
  applyScenarioColumnTreeFilter();
});

function showSendSuccessMessage(options: {
  wantImmediate?: boolean;
  verification?: CompanyImmediateSendEvidence;
}) {
  const feedback = formatCreateSendSuccessMessage({
    wantImmediate: options.wantImmediate,
    // pushmessage 的 channel_state 可能先报失败，稍后记录却显示成功；只信已核实的记录。
    immediatePending: Boolean(options.wantImmediate && !options.verification?.channelStates),
    verifiedChannelStates: options.verification?.channelStates || undefined,
    inboxRequested: formModel.pushChannels.includes('站内信'),
    serviceAccountRequested: formModel.pushChannels.includes('服务号'),
  });
  ElMessage({
    type: feedback.type,
    duration: 2800,
    message: feedback.message,
  });
  emit('sent', {
    checkLater: Boolean(
      options.wantImmediate &&
        (!options.verification?.channelStates || !options.verification.allFinal),
    ),
  });
}

function showUncertainCreateResult() {
  // 创建请求超时不能证明服务端未落库；关闭原弹窗并刷新列表，避免原样再点一次。
  ElMessage({
    type: 'warning',
    message: '创建请求超时，结果待确认；请先在列表核对，暂勿重复创建或发送',
    duration: 6_000,
  });
  visible.value = false;
  emit('sent', { checkLater: true });
}

/**
 * 仅信任接口返回的任务 id。
 * 禁止按标题回查取 id，避免同名任务误用（审查 P1-DATA-01）。
 */
function resolveCreatedTaskId(createData: unknown): string | null {
  return extractCrontabCreatedId(createData);
}

function resolveCreateFormBlockers(): string | null {
  if (imageUploading.value) return '图片正在上传中，请稍候';
  if (isCustomContent.value && !hasBusinessScenario.value) {
    return '请先选择业务场景（系统 / 栏目）';
  }
  const receiveScopeMessage = validateReceiveScopeState(formModel.receiveScope);
  if (receiveScopeMessage) return receiveScopeMessage;
  if (!formModel.pushChannels.length) return '请至少选择一种推送渠道';
  const businessScheduleMessage = validateBusinessSchedule();
  if (businessScheduleMessage) return businessScheduleMessage;
  const duplicateMessage = validateFilterConditions();
  if (duplicateMessage) return duplicateMessage;
  return validateRepeatRuleFields();
}

function resolveDuplicateCreateWarning(
  requestBody: ReturnType<typeof companyFormToAddRequest>,
  listData: CompanyTaskMessageDTO[] | null | undefined,
): string {
  if (!listData?.length) return '';
  const fingerprint = buildTaskConfigFingerprintFromAddRequest(requestBody);
  const matches = findDuplicateActiveConfigs(listData, fingerprint);

  // 复用且表单相对基线未改：列表缺字段时指纹可能对不齐，仍应对源任务软提示
  if (reuseIdText.value && reuseBaselineForm.value) {
    const baselineFp = buildTaskConfigFingerprintFromAddRequest(
      companyFormToAddRequest(reuseBaselineForm.value),
    );
    if (baselineFp === fingerprint) {
      const sourceId = reuseIdText.value;
      const source = listData.find((item) => String(item.id ?? '').trim() === sourceId);
      const status = String(source?.status || '').trim();
      const sourceActive = Boolean(
        source && !(status === '停用' || status === '已停用' || status.includes('停用')),
      );
      if (sourceActive && !matches.some((item) => item.id === sourceId)) {
        matches.unshift({
          id: sourceId,
          title: String(source?.title || reuseSourceTitle.value || '').trim() || `任务#${sourceId}`,
        });
      }
    }
  }

  return matches.length ? formatDuplicateConfigWarning(matches) : '';
}

/** 指定人员落库用 platform user_id，避免 iam id 推错人 */
async function withPlatformUserIdsInReceiveScope(form: PushMessageForm): Promise<PushMessageForm> {
  const scope = cloneReceiveScopeState(form.receiveScope);
  if (!scope.specifiedUsers || !scope.recipientMembers.length) {
    return { ...form, receiveScope: scope };
  }
  const rawIds = scope.recipientMembers.map((item) => String(item.id ?? ''));
  const { mappedByRaw, unmappedIds } = await mapIdsToPlatformPushAdminIdsDetailed(rawIds);
  if (unmappedIds.length) {
    const names = scope.recipientMembers
      .filter((item) => unmappedIds.includes(String(item.id ?? '')))
      .map((item) => String(item.name || item.id || '').trim())
      .filter(Boolean);
    throw new Error(
      `以下接收人缺少平台账号，已阻断创建：${(names.length ? names : unmappedIds).slice(0, 5).join('、')}`,
    );
  }
  scope.recipientMembers = scope.recipientMembers.flatMap((item) => {
    const rawId = String(item.id ?? '');
    const next = mappedByRaw[rawId];
    if (!next) return [];
    return [{ ...item, id: next }];
  });
  return { ...form, receiveScope: scope };
}

// eslint-disable-next-line complexity -- 创建含确认、即时推送与启用兜底分支
async function handleSend() {
  if (!formRef.value || saving.value || createBusy.value || validatingScenario.value) return;

  const blocker = resolveCreateFormBlockers();
  if (blocker) {
    ElMessage.warning(blocker);
    return;
  }

  if (isCustomContent.value && formModel.systemId && formModel.columnId) {
    validatingScenario.value = true;
    const systemId = formModel.systemId;
    const columnId = formModel.columnId;
    try {
      const fields = await loadScenarioFormDisplayFields(systemId, columnId, {
        force: true,
      });
      if (formModel.systemId !== systemId || formModel.columnId !== columnId) {
        ElMessage.warning('业务场景已变化，请核对后再次创建');
        return;
      }
      deletedScenarioFieldIds.value = resolveDeletedFormFields(fields);
      if (deletedScenarioFieldIds.value.length) {
        ElMessage.warning(
          `${summarizeDeletedScenarioFields(deletedScenarioFieldIds.value)}，请修正后再创建`,
        );
        return;
      }
    } catch (error) {
      ElMessage.warning(
        isScenarioFormDeletedError(error)
          ? '表单不可用（可能已删除），暂不能创建任务；请核实业务场景'
          : '表单字段核验失败，暂不能创建，请稍后重试',
      );
      return;
    } finally {
      validatingScenario.value = false;
    }
  }

  // 「此刻」创建过程可能跨分钟：先按滑点窗口判定，再刷成当前分钟，避免落成过期任务
  if (
    formModel.remindType === 'custom_time' &&
    formModel.repeatCycle === '不重复' &&
    shouldTreatAsImmediateCreate(formModel.fixedSendTime)
  ) {
    formModel.fixedSendTime = refreshFixedSendTimeToNow();
  }

  try {
    await formRef.value.validate();
  } catch {
    return;
  }

  const wantImmediate =
    formModel.remindType === 'custom_time' &&
    formModel.repeatCycle === '不重复' &&
    shouldTreatAsImmediateCreate(formModel.fixedSendTime);

  // 仅表单成员字段：无单据实例无法即时算人，拦截「当前分钟」
  if (
    wantImmediate &&
    hasDynamicReceiveScope(formModel.receiveScope) &&
    !hasFixedReceiveScope(formModel.receiveScope)
  ) {
    ElMessage.warning(
      '当前接收人仅含表单成员字段，无法「当前分钟」即时发送。请改用指定人/全员/组织，或选择未来时间走定时任务',
    );
    return;
  }

  // 确认前：静默锁 + 并行准备（id 映射 / 列表查重），按钮不转圈，避免「点一下先转很久才出确认框」
  createBusy.value = true;
  let formForSave: PushMessageForm;
  let requestBody: ReturnType<typeof companyFormToAddRequest>;
  let duplicateWarning = '';
  try {
    const listPromise = fetchCompanyMessageTaskList()
      .then((res) => (Array.isArray(res.data) ? res.data : null))
      .catch(() => null);

    // 选人组件 id=iam；crontab/MQTT 认 platform user_id。落库前改写 m: 口径。
    formForSave = await withPlatformUserIdsInReceiveScope(formModel);
    requestBody = companyFormToAddRequest(formForSave);
    duplicateWarning = resolveDuplicateCreateWarning(requestBody, await listPromise);

    const defaultConfirm = wantImmediate
      ? '确认创建并立刻发送吗？'
      : '确认创建？创建后需在列表启用才会发送。';
    let confirmButtonText = '创建';
    if (duplicateWarning) confirmButtonText = '仍要创建';
    else if (wantImmediate) confirmButtonText = '创建并发送';
    await ElMessageBox.confirm(
      duplicateWarning || defaultConfirm,
      duplicateWarning ? '配置完全相同' : '创建前确认',
      {
        type: 'warning',
        confirmButtonText,
        cancelButtonText: '取消',
      },
    );
  } catch (err) {
    createBusy.value = false;
    if (err instanceof Error) ElMessage.error(err.message);
    return;
  }

  saving.value = true;
  sendPhase.value = 'creating';
  try {
    let immediateRecipients: Awaited<ReturnType<typeof resolveCompanyImmediateAdminIds>> | null =
      null;
    let immediateCid = '';
    // 确认后再刷一次时间并重算请求体，避免确认框停留导致落成过期分钟
    if (wantImmediate) {
      formModel.fixedSendTime = refreshFixedSendTimeToNow();
      formForSave.fixedSendTime = formModel.fixedSendTime;
      requestBody = companyFormToAddRequest(formForSave);
      immediateRecipients = await resolveCompanyImmediateAdminIds({
        sendmantype: requestBody.sendmantype,
        sendmanids: requestBody.sendmanids,
        sendmandeptid: requestBody.sendmandeptid,
      });
      if (immediateRecipients.errors?.length) {
        ElMessage.error(`未创建任务：${immediateRecipients.errors[0]}`);
        return;
      }
      try {
        immediateCid = resolveCompanyCid();
      } catch {
        ElMessage.error('未创建任务：无法识别当前企业');
        return;
      }
    }

    const { data, error } = await addCompanyMessageTask(requestBody);
    if (error) {
      if (isCrontabTimeoutError(error)) {
        showUncertainCreateResult();
      } else {
        ElMessage.error(`创建失败：${error.message}`);
      }
      return;
    }
    if (!isCrontabMutationSuccess(data)) {
      const message = getCrontabMutationFailureMessage(data, '创建失败，请稍后重试');
      if (isCrontabTimeoutError(message)) showUncertainCreateResult();
      else ElMessage.error(message);
      return;
    }

    // 默认停用且不自动启用，避免「启用 cron + pushmessage」双发。
    // 「当前分钟」在停用态 pushmessage；成功后用发出证据把列表标成「已发送」。
    const createdId = resolveCreatedTaskId(data);
    let verification: CompanyImmediateSendEvidence | undefined;

    if (!createdId) {
      ElMessage.warning('已创建，但未返回任务 id，即时发送不可用');
    } else if (wantImmediate) {
      if (immediateRecipients) {
        rememberCompanyImmediateSendPending(immediateCid, createdId, {
          adminIds: immediateRecipients.adminIds,
          channels: formModel.pushChannels,
        });
        const warnOnLeave = (event: BeforeUnloadEvent) => {
          event.preventDefault();
          event.returnValue = '';
        };
        window.addEventListener('beforeunload', warnOnLeave);
        let pushRes: Awaited<ReturnType<typeof pushMessageToAdmins>> | null = null;
        try {
          sendPhase.value = 'sending';
          sendProgress.value = { completed: 0, total: immediateRecipients.adminIds.length };
          ElMessage.info(
            `正在逐人发送给 ${immediateRecipients.adminIds.length} 人，请保持页面打开`,
          );
          pushRes = await pushMessageToAdmins({
            tid: createdId,
            cid: immediateCid,
            adminIds: immediateRecipients.adminIds,
            pushMethods: formModel.pushChannels,
            message: formModel.content,
            onProgress: (completed, total) => {
              sendProgress.value = { completed, total };
            },
          });
        } catch (pushError) {
          // eslint-disable-next-line no-console -- 异常时投递结果不明，不能建议用户立即重发
          console.warn('[message-service] company pushmessage 结果待确认', pushError);
        } finally {
          window.removeEventListener('beforeunload', warnOnLeave);
        }
        if (pushRes) {
          if (pushRes.errors.length) {
            // eslint-disable-next-line no-console -- 联调即时推送失败明细
            console.warn('[message-service] company pushmessage 失败明细', pushRes.errors);
          }
        }
        sendPhase.value = 'verifying';
        verification = await waitForCompanyImmediateSendRecords({
          adminIds: immediateRecipients.adminIds,
          channels: formModel.pushChannels,
          loadRecords: async () => {
            const result = await fetchCompanySendRecordDetailByTask({
              id: createdId,
              cid: immediateCid,
              timeoutMs: 4_000,
            });
            return result.error ? null : (result.data?.list ?? []);
          },
        });
        // 只有真实发送记录才可让一次性任务从「待确认」进入「已执行」。
        if (verification.channelStates) {
          rememberImmediateSendEvidence(createdId, 1);
          clearCompanyImmediateSendPending(immediateCid, createdId);
        }
      }
    }

    showSendSuccessMessage({ wantImmediate, verification });
  } finally {
    saving.value = false;
    sendPhase.value = null;
    createBusy.value = false;
  }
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
          <div class="message-push-form-layout">
            <PushMessageFormSectionNav
              :sections="PUSH_FORM_SECTIONS"
              :scroll-root="formScrollRef"
            />
            <div ref="formScrollRef" class="message-push-form-page__form-scroll">
              <div
                v-if="dialogMode === 'reuse' && reuseSourceTitle"
                class="message-push-reuse-hint"
              >
                <p class="message-push-reuse-hint__text">
                  复用自「{{ reuseSourceTitle }}」，确认后将新建一条配置。
                </p>
              </div>
              <div v-if="reuseScenarioWarning" class="message-push-scenario-warning">
                <p class="message-push-scenario-warning__text">{{ reuseScenarioWarning }}</p>
                <ElButton v-if="isCustomContent" link type="primary" @click="openScenarioPicker">
                  重新选择业务场景
                </ElButton>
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
                <section id="push-section-basic" class="message-push-form-section">
                  <header class="message-push-form-section__header">
                    <h3 class="message-push-form-section__title">1. 基础信息</h3>
                  </header>
                  <ElFormItem label="标题" prop="title" required>
                    <ElInput
                      v-model="formModel.title"
                      placeholder="请输入标题，不超过50个字"
                      maxlength="50"
                      show-word-limit
                    />
                  </ElFormItem>
                  <ElRow :gutter="16">
                    <ElCol :span="12">
                      <ElFormItem label="推送级别">
                        <ElSelect v-model="formModel.level" class="message-push-control-block">
                          <ElOption label="普通" value="normal" />
                          <ElOption label="重要" value="important" />
                          <ElOption label="紧急" value="urgent" />
                        </ElSelect>
                      </ElFormItem>
                    </ElCol>
                    <ElCol :span="12">
                      <ElFormItem label="操作人">
                        <ElInput :model-value="operatorDisplay" disabled />
                      </ElFormItem>
                    </ElCol>
                  </ElRow>
                  <ElFormItem required>
                    <template #label>
                      <span class="message-push-label-with-tip">
                        提醒类型
                        <TipCircle :content="REMIND_TYPE_HINTS[formModel.remindType]" />
                      </span>
                    </template>
                    <ElSelect
                      v-model="formModel.remindType"
                      class="message-push-control-block"
                      @change="handleRemindTypeChange"
                    >
                      <ElOption
                        v-for="opt in REMIND_TYPE_OPTIONS"
                        :key="opt.value"
                        :label="opt.label"
                        :value="opt.value"
                      />
                    </ElSelect>
                  </ElFormItem>
                </section>

                <section id="push-section-content" class="message-push-form-section">
                  <header class="message-push-form-section__header">
                    <h3 class="message-push-form-section__title">2. 提醒内容</h3>
                  </header>

                  <ElFormItem v-if="isCustomContent" required>
                    <template #label>
                      <span class="message-push-label-with-tip">
                        业务场景
                        <TipCircle
                          content="选择系统与表单栏目；弹窗中可勾选字段生成默认正文，字段非必填。"
                        />
                      </span>
                    </template>
                    <div
                      class="message-push-template-editor message-push-template-editor--scenario"
                    >
                      <div class="message-push-form-section__header">
                        <div>
                          <p class="message-push-template-editor__name">
                            {{
                              formModel.businessScenarioLabel ||
                              (hasBusinessScenario
                                ? `系统#${formModel.systemId} / 栏目#${formModel.columnId}`
                                : '请选择系统和表单栏目')
                            }}
                          </p>
                          <p v-if="hasBusinessScenario" class="message-push-template-editor__desc">
                            共 {{ businessTotalFieldCount }} 字段，正文已引用
                            {{ businessReferencedFieldCount }} 字段
                          </p>
                        </div>
                        <ElButton link type="primary" @click="openScenarioPicker">
                          {{ hasBusinessScenario ? '重新选择' : '选择业务场景' }}
                        </ElButton>
                      </div>
                    </div>
                    <p
                      v-if="deletedScenarioFieldIds.length"
                      class="message-push-business-schedule-card__hint"
                    >
                      {{
                        summarizeDeletedScenarioFields(deletedScenarioFieldIds)
                      }}，当前配置不可用；请重新选择或移除引用。
                    </p>
                  </ElFormItem>

                  <ElFormItem label="提醒文字" prop="content" required>
                    <div v-if="isCustomContent" class="message-push-custom-body-editor">
                      <div
                        :ref="
                          (el) => (customBodyEditor.editorRef.value = el as HTMLDivElement | null)
                        "
                        class="message-push-custom-body-editor__surface"
                        contenteditable="true"
                        role="textbox"
                        aria-multiline="true"
                        data-placeholder="请先选择业务场景，确认后将生成默认正文"
                        @input="customBodyEditor.handleInput"
                        @keydown="customBodyEditor.handleKeydown"
                        @keyup="customBodyEditor.saveSelection"
                        @mouseup="customBodyEditor.saveSelection"
                        @paste="customBodyEditor.handlePaste"
                        @compositionstart="customBodyEditor.handleCompositionStart"
                        @compositionend="customBodyEditor.handleCompositionEnd"
                      />
                      <p class="message-push-custom-body-editor__hint">
                        <ElIcon class="message-push-custom-body-editor__hint-icon"><Lock /></ElIcon>
                        灰色块为字段变量，可拖动；普通文字可编辑。字段请在业务场景中勾选。
                      </p>
                    </div>
                    <ElInput
                      v-else
                      v-model="formModel.content"
                      type="textarea"
                      :rows="3"
                      placeholder="请输入正文"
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
                              <span class="message-push-upload__preview-label">
                                {{ imageUploading ? '图片上传中…' : '封面图已上传' }}
                              </span>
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
                        <ElSelect
                          v-model="formModel.imagePosition"
                          class="message-push-control-block"
                        >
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

                <section
                  v-if="!isCustomTimeRemind"
                  id="push-section-trigger"
                  class="message-push-form-section"
                >
                  <header class="message-push-form-section__header">
                    <h3 class="message-push-form-section__title">3. 触发与条件</h3>
                  </header>

                  <div v-if="isFormDatetimeRemind" class="message-push-business-schedule-card">
                    <div class="message-push-business-schedule-card__head">
                      <h4 class="message-push-business-schedule-card__title">
                        <span class="message-push-label-with-tip">
                          开始提醒时间
                          <TipCircle
                            :width="320"
                            content="按单据日期字段到点发送，不是立刻推。「当前」= 字段时间点；仅日期无时分按当天 0 点，白天建单易过点不发。须先启用再提交；存量不自动补。马上通知请用「新数据提交时提醒」。"
                          />
                        </span>
                      </h4>
                    </div>
                    <div v-if="!hasBusinessScenario" class="message-push-need-scenario">
                      <div class="message-push-need-scenario__main">
                        <p class="message-push-need-scenario__title">
                          配置提醒时间需先选择业务场景
                        </p>
                        <p class="message-push-need-scenario__desc">
                          请先选择系统 / 表单后，再选择日期字段与提醒时机。
                        </p>
                      </div>
                      <ElButton type="primary" plain size="small" @click="openScenarioPicker">
                        去选择业务场景
                      </ElButton>
                    </div>
                    <template v-else>
                      <p class="message-push-business-schedule-card__source">
                        数据来源：{{ formModel.businessScenarioLabel }}
                      </p>
                      <div class="message-push-business-schedule-card__field">
                        <span class="message-push-business-schedule-card__label is-required">
                          日期字段
                        </span>
                        <ElSelect
                          :model-value="
                            selectedBusinessTimeFieldIsYearMonth
                              ? ''
                              : formModel.businessTimeFieldKey
                          "
                          filterable
                          filter-placeholder="搜索"
                          placeholder="请选择表单中的日期或日期时间字段"
                          class="message-push-business-schedule-card__control"
                          @change="(val) => handleBusinessTimeFieldChange(String(val))"
                        >
                          <ElOption
                            v-if="
                              formModel.businessTimeFieldKey &&
                              !businessTimeFieldCandidates.some(
                                (field) => field.field_id === formModel.businessTimeFieldKey,
                              )
                            "
                            label="日期字段已删除"
                            :value="formModel.businessTimeFieldKey"
                            disabled
                          />
                          <ElOption
                            v-for="field in businessTimeFieldCandidates"
                            :key="field.field_id"
                            :label="businessTimeFieldOptionLabel(field)"
                            :value="field.field_id"
                            :disabled="isYearMonthOnlyDateField(field)"
                          />
                        </ElSelect>
                        <p
                          v-if="hasYearMonthOnlyDateFields || selectedBusinessTimeFieldIsYearMonth"
                          class="message-push-business-schedule-card__hint"
                        >
                          类型为「年-月」的日期字段无法锚定具体提醒日，已标为不可用；请在表单设计中改为「年-月-日」或更细精度后再选。若列表看起来像空的，多半是当前只有年-月字段。
                        </p>
                      </div>
                      <div class="message-push-business-schedule-card__field">
                        <span class="message-push-business-schedule-card__label">
                          <span class="message-push-label-with-tip">
                            提醒时机
                            <TipCircle :width="300" :content="businessTimeOffsetTip" />
                          </span>
                        </span>
                        <div class="message-push-business-schedule-card__timing">
                          <span class="message-push-business-schedule-card__timing-text">在</span>
                          <ElSelect
                            v-model="formModel.businessTimeOffsetMode"
                            class="message-push-business-schedule-card__timing-mode"
                          >
                            <ElOption
                              v-for="opt in BUSINESS_TIME_OFFSET_MODE_OPTIONS"
                              :key="opt.value"
                              :label="opt.label"
                              :value="opt.value"
                            />
                          </ElSelect>
                          <template v-if="formModel.businessTimeOffsetMode !== 'current'">
                            <ElInputNumber
                              v-model="formModel.businessTimeOffsetValue"
                              :min="businessTimeOffsetMin"
                              :max="9999"
                              :controls="false"
                              class="message-push-business-schedule-card__timing-value"
                            />
                            <ElSelect
                              v-model="formModel.businessTimeOffsetUnit"
                              class="message-push-business-schedule-card__timing-unit"
                            >
                              <ElOption
                                v-for="opt in BUSINESS_TIME_OFFSET_UNIT_OPTIONS"
                                :key="opt.value"
                                :label="opt.label"
                                :value="opt.value"
                              />
                            </ElSelect>
                          </template>
                          <span
                            v-if="formModel.businessTimeOffsetMode === 'current'"
                            class="message-push-business-schedule-card__timing-text"
                          >
                            字段时间点发送（非立刻）
                          </span>
                          <span v-else class="message-push-business-schedule-card__timing-text">
                            发送
                          </span>
                        </div>
                      </div>
                    </template>

                    <ElFormItem label="重复类型" class="message-push-form-datetime-repeat">
                      <ElSelect v-model="formModel.repeatCycle" class="message-push-control-sm">
                        <ElOption
                          v-for="cycle in FORM_DATETIME_REPEAT_OPTIONS"
                          :key="cycle.value"
                          :label="cycle.label"
                          :value="cycle.value"
                        />
                      </ElSelect>
                    </ElFormItem>
                    <ElFormItem
                      v-if="isRepeatCycleActive(formModel.repeatCycle)"
                      label="结束提醒时间"
                      required
                    >
                      <ElDatePicker
                        v-model="formModel.repeatEndDate"
                        type="datetime"
                        value-format="YYYY-MM-DD HH:mm"
                        format="YYYY-MM-DD HH:mm"
                        placeholder="结束日期时间"
                        class="message-push-control-sm"
                      />
                      <!-- jdy2-repeat: max hint -->
                      <span class="message-push-business-schedule-card__timing-text">
                        每条单据最多提前安排 90 次提醒
                      </span>
                    </ElFormItem>
                  </div>

                  <ElFormItem>
                    <template #label>
                      <span class="message-push-label-with-tip">
                        提醒条件
                        <TipCircle
                          content="「满足条件的数据」需先选业务场景，再按单据字段筛选；与接收人配置无关。"
                        />
                      </span>
                    </template>
                    <ElRadioGroup
                      :model-value="formModel.remindConditionMode"
                      @change="(val) => handleRemindConditionModeChange(val as 'any' | 'match')"
                    >
                      <ElRadio
                        v-for="opt in REMIND_CONDITION_MODE_OPTIONS"
                        :key="opt.value"
                        :value="opt.value"
                      >
                        {{ opt.label }}
                      </ElRadio>
                    </ElRadioGroup>
                  </ElFormItem>

                  <FilterConditionsPanel
                    v-if="formModel.remindConditionMode === 'match'"
                    v-model:conditions="formModel.filterConditions"
                    v-model:panel-expanded="filterPanelExpanded"
                    :fields="filterConditionFields"
                    :has-business-scenario="hasBusinessScenario"
                    :is-custom-content="isCustomContent"
                    @select-scenario="openScenarioPicker"
                  />
                </section>

                <section id="push-section-receive" class="message-push-form-section">
                  <header class="message-push-form-section__header">
                    <h3 class="message-push-form-section__title">
                      {{ isCustomTimeRemind ? '3' : '4' }}. 接收人
                    </h3>
                  </header>

                  <ElFormItem label="接收范围" required class="message-push-receive-form-item">
                    <div class="message-push-receive-panel">
                      <div
                        class="message-push-receive-chips"
                        :class="{ 'is-empty': !receiveScopeChips.length }"
                      >
                        <template v-if="receiveScopeChips.length">
                          <span
                            v-for="chip in receiveScopeChips"
                            :key="chip.id"
                            class="message-push-receive-chip"
                            :class="`is-${chip.kind}`"
                          >
                            <span
                              v-if="chip.kind === 'member'"
                              class="message-push-receive-chip__avatar"
                              :style="{ backgroundColor: memberAvatarColor(chip.label) }"
                            >
                              {{ memberAvatarChar(chip.label) }}
                            </span>
                            <span v-else class="message-push-receive-chip__icon">
                              <ElIcon><component :is="receiveScopeChipIcon(chip.kind)" /></ElIcon>
                            </span>
                            <span class="message-push-receive-chip__label">{{ chip.label }}</span>
                          </span>
                        </template>
                        <span v-else class="message-push-receive-chips__placeholder">
                          尚未配置接收范围
                        </span>
                      </div>

                      <ElButton type="primary" plain @click="openReceiveScopePicker">
                        配置接收范围
                      </ElButton>
                    </div>
                  </ElFormItem>
                </section>

                <section
                  id="push-section-send"
                  class="message-push-form-section message-push-form-section--last"
                >
                  <header class="message-push-form-section__header">
                    <h3 class="message-push-form-section__title">
                      <span class="message-push-label-with-tip">
                        {{ isCustomTimeRemind ? '4' : '5' }}. 发送设置
                        <TipCircle v-if="sendSettingsTip" :content="sendSettingsTip" />
                      </span>
                    </h3>
                  </header>
                  <ElRow :gutter="16" class="message-push-send-settings-row">
                    <ElCol :span="12">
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
                    <ElCol :span="12">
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
                  </ElRow>
                  <ElRow
                    v-if="formModel.clickAction === '跳转'"
                    :gutter="16"
                    class="message-push-send-settings-row"
                  >
                    <ElCol :span="24">
                      <ElFormItem label="跳转地址" prop="clickActionUrl" required>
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
                    v-if="isFixedScheduleMode"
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

                  <ElRow :gutter="16" class="message-push-send-settings-row">
                    <ElCol :span="24">
                      <ElFormItem required>
                        <template #label>
                          <span class="message-push-label-with-tip">
                            推送渠道
                            <TipCircle
                              content="需要同时发服务号时勾选。服务号使用标题、正文和图片；级别、确认及图片位置不生效。若配了跳转链接，微信点开会提示在电脑端查看。"
                            />
                          </span>
                        </template>
                        <ElCheckboxGroup v-model="formModel.pushChannels">
                          <ElCheckbox value="站内信" disabled>站内信</ElCheckbox>
                          <ElCheckbox value="服务号">服务号</ElCheckbox>
                        </ElCheckboxGroup>
                      </ElFormItem>
                    </ElCol>
                  </ElRow>
                </section>
              </ElForm>
            </div>
          </div>

          <footer class="message-push-form-page__footer">
            <ElButton class="message-push-form-page__btn-reset" @click="handleReset">重置</ElButton>
            <div class="message-push-form-page__footer-actions">
              <ElButton
                type="primary"
                class="message-push-form-page__btn-send"
                :loading="saving"
                :disabled="imageUploading || (createBusy && !saving)"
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
              <p class="message-push-preview__hint">预览保留变量占位，发送时按实际单据替换</p>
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

      <StandardDialog
        v-model="scenarioPickerVisible"
        title="选择业务场景"
        width="920px"
        class="message-push-scenario-picker-dialog"
        footer-align="space-between"
      >
        <div class="message-push-scenario-picker">
          <aside v-loading="scenarioPickerLoading" class="message-push-scenario-picker__systems">
            <div class="message-push-scenario-picker__panel-head">
              <span class="message-push-scenario-picker__panel-title">系统</span>
              <ElInput
                v-model="scenarioSystemKeyword"
                clearable
                :prefix-icon="Search"
                placeholder="搜索系统"
                class="message-push-scenario-picker__search"
              />
            </div>
            <div class="message-push-scenario-picker__systems-list">
              <button
                v-for="system in filteredScenarioSystems"
                :key="system.id"
                type="button"
                class="message-push-scenario-picker__system"
                :class="{ 'is-active': scenarioPickerSystemId === system.id }"
                @click="selectScenarioSystem(system.id)"
              >
                <span class="message-push-scenario-picker__system-bar" aria-hidden="true" />
                <span class="message-push-scenario-picker__system-name">{{ system.name }}</span>
              </button>
              <div
                v-if="!scenarioPickerLoading && !filteredScenarioSystems.length"
                class="message-push-scenario-picker__empty"
              >
                暂无匹配系统
              </div>
            </div>
          </aside>

          <section class="message-push-scenario-picker__columns">
            <div class="message-push-scenario-picker__panel-head">
              <div class="message-push-scenario-picker__panel-heading">
                <span class="message-push-scenario-picker__panel-title">
                  {{ scenarioPickerSystemName || '栏目' }}
                </span>
                <span
                  v-if="scenarioPickerSystemName"
                  class="message-push-scenario-picker__panel-sub"
                >
                  请选择表单栏目
                </span>
              </div>
              <ElInput
                v-model="scenarioColumnKeyword"
                clearable
                :prefix-icon="Search"
                placeholder="搜索栏目"
                class="message-push-scenario-picker__search"
                :disabled="!scenarioPickerSystemId"
              />
            </div>
            <div
              v-loading="scenarioColumnTreeLoading"
              class="message-push-scenario-picker__tree-wrap"
            >
              <ElTree
                v-if="scenarioPickerSystemId && scenarioPickerColumnTree.length"
                ref="scenarioColumnTreeRef"
                :data="scenarioPickerColumnTree"
                node-key="id"
                default-expand-all
                highlight-current
                :expand-on-click-node="false"
                :filter-node-method="filterScenarioColumnNode"
                :current-node-key="
                  scenarioPickerColumnId ? String(scenarioPickerColumnId) : undefined
                "
                class="message-push-scenario-picker__tree"
                @node-click="handleScenarioColumnClick"
                @node-mouseenter="handleScenarioColumnHover"
              >
                <template #default="{ data }">
                  <div
                    class="message-push-scenario-picker__tree-node"
                    :class="{
                      'is-form': data.kind === 'form',
                      'is-current': scenarioPickerColumnId === data.column_id,
                    }"
                  >
                    <ElIcon class="message-push-scenario-picker__tree-node-icon">
                      <component :is="scenarioColumnTreeIcon(data)" />
                    </ElIcon>
                    <span class="message-push-scenario-picker__tree-node-label">
                      {{ data.name }}
                    </span>
                    <span
                      v-if="data.kind === 'form'"
                      class="message-push-scenario-picker__tree-node-tag"
                    >
                      表单
                    </span>
                  </div>
                </template>
              </ElTree>
              <div
                v-else-if="!scenarioColumnTreeLoading"
                class="message-push-scenario-picker__empty"
              >
                {{ scenarioPickerSystemId ? '暂无栏目数据' : '请先在左侧选择系统' }}
              </div>
            </div>
          </section>

          <section class="message-push-scenario-picker__fields">
            <div class="message-push-scenario-picker__panel-head">
              <div class="message-push-scenario-picker__panel-heading">
                <span class="message-push-scenario-picker__panel-title-row">
                  <span class="message-push-scenario-picker__panel-title">字段</span>
                  <TipCircle
                    content="默认不勾选；勾选后确认将按所选字段生成正文，也可点「全选」。"
                  />
                </span>
                <span
                  v-if="scenarioPickerColumnName"
                  class="message-push-scenario-picker__panel-sub"
                >
                  {{ scenarioPickerColumnName }}
                </span>
              </div>
              <ElCheckbox
                v-if="selectablePickerFields.length"
                v-model="scenarioFieldCheckAll"
                :indeterminate="scenarioFieldCheckIndeterminate"
                class="message-push-scenario-picker__check-all"
              >
                全选
              </ElCheckbox>
            </div>
            <div
              v-if="selectablePickerFields.length"
              class="message-push-scenario-picker__field-toolbar"
            >
              <ElInput
                v-model="scenarioFieldKeyword"
                clearable
                :prefix-icon="Search"
                placeholder="搜索字段"
                class="message-push-scenario-picker__search message-push-scenario-picker__search--field"
              />
            </div>
            <div
              v-loading="scenarioPickerFieldsLoading"
              class="message-push-scenario-picker__fields-body"
            >
              <template v-if="scenarioPickerColumnId">
                <div
                  v-if="filteredSelectablePickerFields.length"
                  class="message-push-scenario-picker__field-list"
                >
                  <label
                    v-for="field in filteredSelectablePickerFields"
                    :key="field.field_id"
                    class="message-push-scenario-picker__field-item"
                  >
                    <ElCheckbox
                      :model-value="tempSelectedFieldIds.includes(field.field_id)"
                      @update:model-value="
                        (checked) => toggleScenarioField(field.field_id, Boolean(checked))
                      "
                      @click.stop
                    />
                    <span class="message-push-scenario-picker__field-body">
                      <span class="message-push-scenario-picker__field-name">
                        {{ field.display_path || field.label }}
                      </span>
                      <span class="message-push-scenario-picker__field-variable">
                        {{ fieldVariable(field.label) }}
                      </span>
                    </span>
                  </label>
                </div>
                <div
                  v-else-if="selectablePickerFields.length && scenarioFieldKeyword.trim()"
                  class="message-push-scenario-picker__empty"
                >
                  无匹配字段
                </div>
                <div
                  v-else-if="!scenarioPickerFieldsLoading && scenarioFieldsLoadError"
                  class="message-push-scenario-picker__empty message-push-scenario-picker__empty--error"
                >
                  {{ scenarioFieldsLoadError }}
                </div>
                <div
                  v-else-if="scenarioPickerFieldsLoading"
                  class="message-push-scenario-picker__empty message-push-scenario-picker__empty--muted"
                >
                  字段加载中…
                </div>
                <div
                  v-else-if="!scenarioPickerFieldsLoading"
                  class="message-push-scenario-picker__empty"
                >
                  当前表单暂无可选字段
                </div>
              </template>
              <div
                v-else
                class="message-push-scenario-picker__empty message-push-scenario-picker__empty--muted"
              >
                选择表单栏目后，可勾选字段并插入正文变量
              </div>
            </div>
          </section>
        </div>
        <template #footer>
          <span class="message-push-scenario-picker__footer-summary">
            {{ scenarioPickerSummary }}
          </span>
          <div class="message-push-scenario-picker__footer-actions">
            <ElButton @click="scenarioPickerVisible = false">取消</ElButton>
            <ElButton type="primary" @click="confirmScenarioSelection">确认</ElButton>
          </div>
        </template>
      </StandardDialog>

      <ReceiveScopePickerDialog
        v-model:visible="receiveScopePickerVisible"
        v-model:model-value="formModel.receiveScope"
        :form-member-field-options="formMemberFieldOptions"
        :has-business-scenario="hasBusinessScenario"
        :allow-form-member-fields="isCustomContent"
      />
    </section>
  </StandardDialog>
</template>

<style scoped lang="scss">
@use '../styles.scss';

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

.message-push-custom-body-editor__surface {
  .message-push-custom-body-editor__chip {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    margin: 0 2px;
    padding: 0 8px;
    border-radius: 4px;
    background: #eef0f3;
    color: #667085;
    font-size: 13px;
    line-height: 22px;
    vertical-align: baseline;
    user-select: none;
    cursor: grab;

    &.is-dragging {
      opacity: 0.45;
    }

    &:active {
      cursor: grabbing;
    }
  }

  .message-push-custom-body-editor__chip-icon {
    flex-shrink: 0;
    width: 12px;
    height: 12px;
    background: currentcolor;
    mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 1024 1024'%3E%3Cpath fill='%23000' d='M224 448a32 32 0 0 0-32 32v256a32 32 0 0 0 32 32h576a32 32 0 0 0 32-32V480a32 32 0 0 0-32-32H224zm0-64h576a96 96 0 0 1 96 96v256a96 96 0 0 1-96 96H224a96 96 0 0 1-96-96V480a96 96 0 0 1 96-96z'/%3E%3Cpath fill='%23000' d='M512 64a192 192 0 0 1 192 192v128H320V256A192 192 0 0 1 512 64zm0 64a128 128 0 0 0-128 128v64h256V256A128 128 0 0 0 512 128z'/%3E%3C/svg%3E")
      center / contain no-repeat;
  }

  .message-push-custom-body-editor__chip-label {
    white-space: nowrap;
  }
}

.message-push-label-with-tip {
  display: inline-flex;
  align-items: center;
  gap: 4px;
}

.message-push-custom-body-editor__toolbar {
  display: flex;
  align-items: center;
  gap: 12px;
  margin-bottom: 8px;
}

.message-push-custom-body-editor__toolbar-hint {
  color: #98a2b3;
  font-size: 12px;
}

.message-push-receive-chips {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  width: 100%;
  box-sizing: border-box;
  min-height: 56px;
  margin-bottom: 12px;
  padding: 12px;
  border: 1px dashed #d0d5dd;
  border-radius: 8px;
  background: #fafbfc;

  &.is-empty {
    align-items: center;
  }

  &--compact {
    min-height: 0;
    margin-bottom: 0;
    padding: 8px;
  }
}

.message-push-receive-chips__placeholder {
  color: #98a2b3;
  font-size: 13px;
}

.message-push-receive-chip {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  max-width: 100%;
  padding: 4px 10px 4px 4px;
  border-radius: 999px;
  background: #eef0f3;
  color: #344054;
  font-size: 13px;
  line-height: 20px;
}

.message-push-receive-chip__avatar,
.message-push-receive-chip__icon {
  display: inline-flex;
  flex-shrink: 0;
  align-items: center;
  justify-content: center;
  width: 24px;
  height: 24px;
  border-radius: 50%;
  color: #fff;
  font-size: 12px;
}

.message-push-receive-chip__icon {
  background: #667085;
}

.message-push-receive-chip.is-all .message-push-receive-chip__icon,
.message-push-receive-chip.is-department .message-push-receive-chip__icon {
  background: #3b82f6;
}

.message-push-receive-chip.is-field .message-push-receive-chip__icon {
  background: #14b8a6;
}

.message-push-receive-chip__label {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.message-push-form-datetime-repeat {
  margin-top: 12px;
}

.message-push-scenario-picker-dialog.standard-dialog.el-dialog {
  display: flex;
  flex-direction: column;
  overflow: hidden;

  &:not(.is-fullscreen) {
    width: min(920px, calc(100vw - 48px)) !important;
    max-height: calc(100vh - 80px);
    margin-top: 40px !important;
    margin-bottom: 40px !important;
  }

  .el-dialog__header {
    flex-shrink: 0;
  }

  .el-dialog__body {
    display: flex;
    flex: 1 1 auto;
    flex-direction: column;
    min-height: 0;
    padding: 16px 20px;
    overflow: hidden;
  }

  .el-dialog__footer {
    flex-shrink: 0;
    padding: 14px 20px 18px;
    box-sizing: border-box;
  }

  .standard-dialog__footer {
    width: 100%;
    min-height: 32px;
    align-items: center;
  }

  .message-push-scenario-picker {
    flex: 1 1 auto;
    min-height: 0;
  }
}
</style>
