<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import { ElButton, ElMessage, ElMessageBox } from 'element-plus';
import { useAiFormImport } from '../composables/use-ai-form-import';
import { useDesignerState } from '../composables/use-designer-state';
import { useAiWorkspaceBridge } from '../composables/use-ai-workspace-bridge';
import { clearAiSessionId, getAiSessionId } from '../composables/use-ai-session-id';
// Coze 代码：暂时注释，后续恢复远程 AI 生成时使用
// import { generateFormByCoze } from '../services/ai-coze-service';
import type {
  AiChatDebugInfo,
  AiPendingSuggestion,
  LlmCustomerServiceChatResponse,
  LlmCustomerServiceRequestPayload,
} from '../services/llm-customer-service';
import {
  chatWithLlmCustomerService,
  getChatRequestOptions,
} from '../services/llm-customer-service';
import {
  buildAiChatDebugUiMeta,
  buildAiDebugPanelLines,
  logAiDebugToConsole,
} from '../utils/ai-debug-display';
import {
  buildPendingSuggestionReplyText,
  buildPendingSuggestionTokenHint,
  formatSuggestionChangeLine,
  normalizePendingSuggestion,
} from '../utils/ai-pending-suggestion-display';
import {
  applyFormTemplate,
  getFormTemplates,
  resolveTemplateFromPrompt,
} from '../services/ai-form-template-service';
import type { FormTemplateListItem } from '../services/ai-form-template-service';
import {
  type AiDslDesignerSchema,
  adaptLlmUpdatedSchema,
} from '../utils/llm-updated-schema-adapter';
import {
  appendCanvasSyncHint,
  buildAssistantDisplayText,
  buildFieldSummaryText,
  parseAgentActions,
} from '../utils/ai-chat-display';
import {
  applyAgentActionsToDslSchema,
  buildLocalMutationReply,
  inferMutationsFromPrompt,
} from '../utils/ai-action-apply';
import {
  buildAiDslSchemaFromCanvasSchema,
  buildLlmFormSchemaPayload,
  dslSchemaToAiFields,
} from '../utils/ai-form-schema-context';
import {
  hasNonEmptyUpdatedSchemaFields,
  mergeUpdatedSchemaIntoDslSchema,
  resolveLlmResponseApplyMode,
  shouldReportEmptyLlmFields,
  stripCreateFormActionsForSubformIntent,
} from '../utils/ai-llm-response-apply';
import { applySubformResponseToDslSchema } from '../utils/ai-subform-apply';
import {
  AiFormOutputAdaptError,
  isAiFormOutputV1Response,
  planV1FormOutputApply,
  resolveAiResponseProtocol,
  resolveV1ApplyDisposition,
} from '../utils/ai-form-output-adapter';
import { isSubformIntent, shouldConfirmCreateFormOverwrite } from '../utils/ai-create-form-intent';
import {
  buildCanvasRevisionKeyFromFlatFields,
  buildCanvasSyncResult as resolveCanvasSyncResult,
} from '../utils/canvas-fields-revision';
import {
  type AiFieldItem,
  type AiFieldsResult,
  buildFormSchemaFromAiFields,
} from '../utils/ai-fields-to-schema';
import {
  FIELD_TYPE_LABEL_MAP,
  type FieldSpan,
  type FieldType,
  type SubformWidth,
} from '../types/schema';
import type { FormSchemaPayload } from '../types/ai-schema';
import DesignerEmptyState from './designer-empty-state.vue';

defineOptions({ name: 'DesignerAiPanel' });

const isDev = import.meta.env.DEV;

// const QUICK_EXAMPLES = [
//   '生成一个客户信息收集表，包含姓名、手机号、备注',
//   '生成一个请假申请表，包含姓名、部门、请假时间、请假原因',
//   '生成一个意见反馈表，包含联系人、手机号、反馈内容',
//   '追加一个用户信息表单',
//   '添加一个标签组件，显示文本为 "Tag"',
// ];
const QUICK_EXAMPLES = [
  '创建请假申请表',
  '添加姓名、部门、手机号',
  '把手机号移动到姓名后面',
  '删除刚才添加的字段',
  '优化当前表单',
  '补全当前表单缺失字段',
  '生成一个隐患上报单',
  '生成一个安全巡检表',
  '生成一个危险作业申请单',
  '生成一个设备点检表',
];

const PROMPT_TEMPLATE_CODE_MAP: Record<string, { templateCode: string; templateName: string }> = {
  生成一个隐患上报单: { templateCode: 'hazard_report', templateName: '隐患上报单' },
  生成一个安全巡检表: { templateCode: 'safety_inspection', templateName: '安全巡检表' },
  生成一个事故快报: { templateCode: 'incident_report', templateName: '事故快报' },
};

const FALLBACK_RECOMMENDED_TEMPLATES: FormTemplateListItem[] = [
  {
    templateCode: 'hazard_report',
    templateName: '隐患上报单',
    keywords: ['隐患', '隐患上报', '隐患上报单'],
  },
  {
    templateCode: 'safety_inspection',
    templateName: '安全巡检表',
    keywords: ['安全巡检', '巡检', '安全巡检表'],
  },
  {
    templateCode: 'incident_report',
    templateName: '事故快报',
    keywords: ['事故快报', '事故', '快报'],
  },
  {
    templateCode: 'dangerous_work_permit',
    templateName: '危险作业申请单',
    keywords: ['危险作业', '作业申请', '危险作业申请单'],
  },
];

type AiWorkspaceMode =
  | 'idle'
  | 'generating'
  | 'generated'
  | 'error'
  | 'empty_fields'
  | 'remote_unavailable';

const prompt = ref('');
const aiWorkspaceMode = ref<AiWorkspaceMode>('idle');
const lastPrompt = ref('');
type RegenerateBaseline =
  | {
      kind: 'template';
      templateCode: string;
      templateName: string;
      userDisplayText: string;
    }
  | {
      kind: 'ai';
      prompt: string;
    };
const regenerateBaseline = ref<RegenerateBaseline | null>(null);
const systemTemplates = ref<FormTemplateListItem[]>([...FALLBACK_RECOMMENDED_TEMPLATES]);
const pendingEmptyFieldsTemplateCode = ref<string | null>(null);
const latestAiSchema = ref<AiDslDesignerSchema | null>(null);
const resetting = ref(false);
const generatedJson = ref<AiFieldsResult | null>(null);
const showPreview = ref(false);
const errorMessage = ref('');
const successMessage = ref('');
const fallbackMessage = ref('');
const displayedExamples = ref<string[]>(QUICK_EXAMPLES.slice(0, 4));
const mergedFields = ref<AiFieldItem[]>([]);
const panelBodyRef = ref<HTMLElement | null>(null);
const chatScrollRef = ref<HTMLElement | null>(null);

const recommendedTemplates = computed(() => {
  const source = systemTemplates.value.length
    ? systemTemplates.value
    : FALLBACK_RECOMMENDED_TEMPLATES;
  return source.slice(0, 4);
});

const { setWorkspaceMode, registerGenerateHandler, unregisterGenerateHandler } =
  useAiWorkspaceBridge();

type SuggestionCardStatus = 'pending' | 'applying' | 'applied' | 'cancelled';

interface ChatMessage {
  id: string;
  requestSeq: number;
  role: 'user' | 'assistant';
  text: string;
  status?: 'loading' | 'success' | 'fallback' | 'error';
  warnings?: string[];
  debug?: AiChatDebugInfo;
  sourceLabel?: string;
  tokenHint?: string;
  pendingSuggestion?: AiPendingSuggestion;
  suggestionStatus?: SuggestionCardStatus;
}

const expandedDebugMessageIds = ref<Set<string>>(new Set());

function toggleDebugPanel(messageId: string): void {
  const next = new Set(expandedDebugMessageIds.value);
  if (next.has(messageId)) {
    next.delete(messageId);
  } else {
    next.add(messageId);
  }
  expandedDebugMessageIds.value = next;
}

function isDebugPanelExpanded(messageId: string): boolean {
  return expandedDebugMessageIds.value.has(messageId);
}

const MAX_CHAT_MESSAGES = 120;
let chatMessageSeq = 0;
let activeRequestSeq = 0;

const conversationMessages = ref<ChatMessage[]>([]);
const visibleChatMessages = computed(() => {
  if (conversationMessages.value.length <= MAX_CHAT_MESSAGES) {
    return conversationMessages.value;
  }
  return conversationMessages.value.slice(-MAX_CHAT_MESSAGES);
});

const { importFromAiResult } = useAiFormImport();
const designerState = useDesignerState();

const loadingProgress = ref(0);
const loadingStepIndex = ref(0);
const loadingFieldHint = ref(3);
let loadingProgressTimer: ReturnType<typeof setInterval> | null = null;

function estimateFieldCountFromPrompt(text: string): number {
  const lines = text
    .split(/\r?\n/)
    .map((line) => line.trim())
    .filter(Boolean);
  if (lines.length > 1) return Math.min(lines.length, 12);

  const parts = text
    .split(/[、,，和与及]/)
    .map((part) => part.trim())
    .filter(Boolean);
  if (/包含|添加|字段/.test(text) && parts.length >= 2) {
    return Math.min(parts.length, 12);
  }
  return Math.min(Math.max(parts.length, 3), 12);
}

function getLoadingStepLabel(index: number): string {
  const fieldCount = loadingFieldHint.value;
  const componentTypes = Math.min(Math.max(fieldCount - 1, 2), 6);
  const labels = [
    `识别到 ${fieldCount} 个字段`,
    `推荐 ${componentTypes} 种组件类型`,
    '优化表单布局',
    '检查字段关联性',
  ];
  return labels[index] || '';
}

function startLoadingProgressAnimation(promptText: string): void {
  stopLoadingProgressAnimation(false);
  loadingFieldHint.value = estimateFieldCountFromPrompt(promptText);
  loadingProgress.value = 8;
  loadingStepIndex.value = 0;

  loadingProgressTimer = setInterval(() => {
    if (loadingProgress.value < 66) {
      loadingProgress.value = Math.min(
        66,
        loadingProgress.value + Math.floor(Math.random() * 6) + 3,
      );
    }
    if (loadingProgress.value >= 10) loadingStepIndex.value = 0;
    if (loadingProgress.value >= 24) loadingStepIndex.value = 1;
    if (loadingProgress.value >= 42) loadingStepIndex.value = 2;
    if (loadingProgress.value >= 58) loadingStepIndex.value = 3;
  }, 380);
}

function stopLoadingProgressAnimation(finish = true): void {
  if (loadingProgressTimer) {
    clearInterval(loadingProgressTimer);
    loadingProgressTimer = null;
  }
  if (finish) {
    loadingProgress.value = 100;
    loadingStepIndex.value = 3;
  }
}

const LOADING_STEP_INDICES = [0, 1, 2, 3] as const;
/** 任务分析卡片最短展示时长，避免接口过快时卡片闪退 */
const MIN_LOADING_DISPLAY_MS = 1000;
let loadingPhaseStartedAt = 0;
const assistantRequestLoading = ref(false);
const previewFields = computed(() => mergedFields.value);

const isGenerating = computed(
  () =>
    assistantRequestLoading.value ||
    aiWorkspaceMode.value === 'generating' ||
    conversationMessages.value.some(
      (message) => message.role === 'assistant' && message.status === 'loading',
    ),
);

const showWelcomePanel = computed(
  () => !isGenerating.value && conversationMessages.value.length === 0,
);

const showChatWorkspace = computed(
  () => isGenerating.value || conversationMessages.value.length > 0,
);

const displayChatMessages = computed(() => {
  const messages = visibleChatMessages.value;
  const hasLoadingMessage = messages.some(
    (message) => message.role === 'assistant' && message.status === 'loading',
  );
  if (isGenerating.value && !hasLoadingMessage) {
    return [
      ...messages,
      {
        id: '__ai_loading__',
        requestSeq: activeRequestSeq,
        role: 'assistant' as const,
        text: '',
        status: 'loading' as const,
      },
    ];
  }
  return messages;
});

const isInputLocked = computed(() => resetting.value || isGenerating.value);
const canSendPrompt = computed(() => prompt.value.trim().length > 0 && !isInputLocked.value);

const REMOTE_UNAVAILABLE_TITLE = '远程 AI 暂不可用。';
const REMOTE_EMPTY_FIELDS_TITLE = 'AI 返回成功，但未生成有效字段。';
const TEMPLATE_RECOVERY_DESC = '你可以重新生成，或使用系统模板。';

const showTemplateRecoveryCard = computed(
  () =>
    !isGenerating.value &&
    (aiWorkspaceMode.value === 'empty_fields' || aiWorkspaceMode.value === 'remote_unavailable'),
);

const templateRecoveryTitle = computed(() => {
  if (aiWorkspaceMode.value === 'remote_unavailable') {
    return REMOTE_UNAVAILABLE_TITLE;
  }
  return REMOTE_EMPTY_FIELDS_TITLE;
});

const templateRecoveryDesc = computed(() => TEMPLATE_RECOVERY_DESC);

async function waitForMinLoadingDisplay(requestSeq: number): Promise<boolean> {
  const elapsed = Date.now() - loadingPhaseStartedAt;
  const remaining = MIN_LOADING_DISPLAY_MS - elapsed;
  if (remaining > 0) {
    await new Promise<void>((resolve) => {
      setTimeout(resolve, remaining);
    });
  }
  return requestSeq === activeRequestSeq;
}

const AI_COMPONENT_TYPE_MAP: Record<string, FieldType> = {
  relation_subtable: 'subform',
  sub_table: 'subform',
  subtable: 'subform',
};

const AI_FULL_WIDTH_TYPES = new Set<FieldType>(['subform', 'tabs', 'divider']);

function mapAiSchemaFieldType(type: string): FieldType {
  const normalized = String(type || '')
    .trim()
    .toLowerCase();
  const mapped = AI_COMPONENT_TYPE_MAP[normalized] || normalized;
  return mapped as FieldType;
}

function normalizeAiImportLayoutSpan(type: FieldType, span: FieldSpan): FieldSpan {
  if (AI_FULL_WIDTH_TYPES.has(type)) return 'full';
  return span;
}

watch(
  aiWorkspaceMode,
  (mode) => {
    setWorkspaceMode(mode === 'empty_fields' || mode === 'remote_unavailable' ? 'error' : mode);
  },
  { immediate: true },
);

if (import.meta.env.DEV) {
  watch(
    [
      assistantRequestLoading,
      aiWorkspaceMode,
      isGenerating,
      showChatWorkspace,
      displayChatMessages,
    ],
    () => {
      // eslint-disable-next-line no-console -- 开发态观察 AI 状态生命周期
      console.log('AI_STATE', {
        loading: assistantRequestLoading.value,
        mode: aiWorkspaceMode.value,
        isGenerating: isGenerating.value,
        showChatWorkspace: showChatWorkspace.value,
        displayCount: displayChatMessages.value.length,
        hasLoadingMsg: displayChatMessages.value.some(
          (message) => message.role === 'assistant' && message.status === 'loading',
        ),
      });
    },
    { immediate: true },
  );
}

watch(
  () => buildCanvasRevisionKeyFromFlatFields(designerState.schemaSnapshot.value.fieldSchema),
  () => {
    syncLatestAiSchemaFromCanvas();
  },
);

onMounted(() => {
  registerGenerateHandler((promptText) => handleUserPrompt(promptText));
  loadSystemTemplates().catch(() => undefined);
  syncLatestAiSchemaFromCanvas();
});

async function loadSystemTemplates(): Promise<void> {
  try {
    const templates = await getFormTemplates();
    if (templates.length) {
      systemTemplates.value = templates;
    }
  } catch (error) {
    // eslint-disable-next-line no-console -- 模板列表加载失败时使用本地兜底
    console.error('[form-templates]', error);
  }
}

function resolveTemplateForPrompt(promptText: string): FormTemplateListItem | null {
  const trimmedPrompt = promptText.trim();
  const mapped = PROMPT_TEMPLATE_CODE_MAP[trimmedPrompt];
  if (mapped) {
    const fromList = systemTemplates.value.find(
      (item) => item.templateCode === mapped.templateCode,
    );
    return (
      fromList || {
        templateCode: mapped.templateCode,
        templateName: mapped.templateName,
      }
    );
  }

  return resolveTemplateFromPrompt(trimmedPrompt, systemTemplates.value);
}

onUnmounted(() => {
  unregisterGenerateHandler();
  stopLoadingProgressAnimation(false);
});

function normalizeLayoutSpan(span: string): FieldSpan {
  if (span === '1/1') return 'full';
  if (['1/4', '1/3', '1/2', '2/3', '3/4', 'full'].includes(span)) {
    return span as FieldSpan;
  }
  return '1/3';
}

function readAiFieldSubformWidth(field: AiDslDesignerSchema['fieldSchema'][number]): SubformWidth {
  const raw = (field as { subformWidth?: string }).subformWidth;
  if (raw === 'half' || raw === 'double') return raw;
  return 'standard';
}

function buildImportPayloadFromAiSchema(schema: AiDslDesignerSchema): FormSchemaPayload {
  const fieldSchema = schema.fieldSchema.map((field, index) => {
    const type = mapAiSchemaFieldType(field.type);
    const layoutSpan = normalizeAiImportLayoutSpan(type, normalizeLayoutSpan(field.layoutSpan));
    const parentId = String(field.parentId || '').trim() || null;

    return {
      id: field.id,
      parentId,
      order: index + 1,
      code: String(
        (field as { schemaFieldCode?: string }).schemaFieldCode ||
          field.key ||
          `field_${index + 1}`,
      ),
      label: field.label,
      type,
      typeLabel: FIELD_TYPE_LABEL_MAP[type] || field.label,
      layoutSpan,
      effectiveSpan: layoutSpan,
      required: Boolean(field.required),
      readonly: false,
      visible: field.visible !== false,
      description: '',
      subformWidth: readAiFieldSubformWidth(field),
      tabId: null,
      specialSettings: field.specialSettings || {},
      placeholder: field.placeholder,
    };
  });

  return {
    formId: `ai_form_${Date.now()}`,
    parentId: '',
    title: schema.title,
    schema: {
      formSchema: {
        title: schema.title,
        layoutMode: schema.layoutMode,
        hiddenFieldPolicy: 'recompute_on_hidden',
        frontendCache: false,
        buttonConfig: {
          submit: true,
          draft: true,
        },
        externalStyle: 'default',
        frontendEvents: 'default',
      },
      fieldSchema,
      runtimeState: {
        selectedFieldId: null,
        visibleFieldCount: fieldSchema.length,
      },
    },
  };
}

async function confirmCreateFormOverwriteIfNeeded(promptText: string): Promise<boolean> {
  const trimmed = promptText.trim();
  if (!trimmed) return true;

  const shouldConfirm = shouldConfirmCreateFormOverwrite({
    message: trimmed,
    canvasFieldCount: designerState.state.fields.length,
    matchesTemplate: Boolean(resolveTemplateForPrompt(trimmed)),
  });
  if (!shouldConfirm) return true;

  try {
    await ElMessageBox.confirm(
      '当前画布已有设计内容。继续创建将清空当前表单并生成新的模板。此操作不可撤销。',
      '确认覆盖当前表单？',
      {
        confirmButtonText: '继续创建',
        cancelButtonText: '取消',
        type: 'warning',
        confirmButtonClass: 'el-button--danger',
      },
    );
    return true;
  } catch {
    return false;
  }
}

async function handleUserPrompt(promptText: string): Promise<void> {
  const currentPrompt = promptText.trim();
  if (!currentPrompt) return;

  if (!(await confirmCreateFormOverwriteIfNeeded(currentPrompt))) return;

  const matchedTemplate = resolveTemplateForPrompt(currentPrompt);
  if (matchedTemplate) {
    await handleApplySystemTemplate({
      templateCode: matchedTemplate.templateCode,
      templateName: matchedTemplate.templateName,
      userDisplayText: currentPrompt,
    });
    return;
  }

  await handleGenerate(currentPrompt);
}

async function applyExample(example: string): Promise<void> {
  prompt.value = example;
  await handleUserPrompt(example);
}

async function handleRecommendedTemplate(item: FormTemplateListItem): Promise<void> {
  if (!(await confirmCreateFormOverwriteIfNeeded(item.templateName))) return;
  prompt.value = item.templateName;
  await handleApplySystemTemplate({
    templateCode: item.templateCode,
    templateName: item.templateName,
    userDisplayText: `使用系统模板：${item.templateName}`,
  });
}

function buildSuccessAssistantMessage(
  response: LlmCustomerServiceChatResponse,
  sync: { canvasSynced: boolean; syncFailed: boolean },
  userPrompt: string,
): Pick<ChatMessage, 'text' | 'status' | 'warnings'> {
  const text = appendCanvasSyncHint(
    buildAssistantDisplayText({
      reply: response.reply || '已完成',
      actions: response.actions,
      userPrompt,
    }),
    sync,
  );
  return {
    text,
    status: 'success',
    warnings: response.warnings?.length ? response.warnings : undefined,
  };
}

function buildErrorAssistantMessage(
  response: LlmCustomerServiceChatResponse,
  userPrompt: string,
): Pick<ChatMessage, 'text' | 'status' | 'warnings'> {
  return {
    text: buildAssistantDisplayText({
      reply: response.reply || response.message || 'AI 返回错误',
      actions: response.actions,
      userPrompt,
    }),
    status: 'error',
    warnings: response.warnings?.length ? response.warnings : undefined,
  };
}

function shuffleExamples(): void {
  const shuffled = [...QUICK_EXAMPLES].sort(() => Math.random() - 0.5);
  displayedExamples.value = shuffled.slice(0, 4);
}

function createChatMessage(
  message: Omit<ChatMessage, 'id' | 'requestSeq'>,
  requestSeq: number,
): ChatMessage {
  chatMessageSeq += 1;
  return {
    id: `chat_${chatMessageSeq}`,
    requestSeq,
    ...message,
  };
}

function trimConversationMessages(): void {
  if (conversationMessages.value.length <= MAX_CHAT_MESSAGES) return;
  conversationMessages.value = conversationMessages.value.slice(-MAX_CHAT_MESSAGES);
}

function pushChatMessage(
  message: Omit<ChatMessage, 'id' | 'requestSeq'>,
  requestSeq: number,
): number {
  conversationMessages.value.push(createChatMessage(message, requestSeq));
  trimConversationMessages();
  return conversationMessages.value.length - 1;
}

function updateChatMessage(index: number, patch: Partial<ChatMessage>): void {
  const target = conversationMessages.value[index];
  if (!target) return;
  Object.assign(target, patch);
}

async function scrollChatToBottom(): Promise<void> {
  await nextTick();
  const el = chatScrollRef.value;
  if (!el) return;
  el.scrollTop = el.scrollHeight;
}

function resetScrollPositions(): void {
  if (panelBodyRef.value) panelBodyRef.value.scrollTop = 0;
  if (chatScrollRef.value) chatScrollRef.value.scrollTop = 0;
  const canvasWrap = document.querySelector('.designer-canvas-wrap');
  if (canvasWrap instanceof HTMLElement) canvasWrap.scrollTop = 0;
}

/** 仅清空 AI 对话与生成状态，不修改画板字段 */
function clearAiConversationState(): void {
  stopLoadingProgressAnimation(false);

  latestAiSchema.value = null;
  generatedJson.value = null;
  mergedFields.value = [];
  conversationMessages.value = [];
  expandedDebugMessageIds.value = new Set();
  prompt.value = '';
  lastPrompt.value = '';
  showPreview.value = false;
  errorMessage.value = '';
  successMessage.value = '';
  fallbackMessage.value = '';
  pendingEmptyFieldsTemplateCode.value = null;
  regenerateBaseline.value = null;
  displayedExamples.value = QUICK_EXAMPLES.slice(0, 4);
  aiWorkspaceMode.value = 'idle';
  clearAiSessionId();

  nextTick(() => {
    resetScrollPositions();
  });
}

async function handleClearAiConversation(): Promise<void> {
  if (isGenerating.value) {
    ElMessage.warning('AI 正在处理中，请稍后再清空对话');
    return;
  }

  try {
    await ElMessageBox.confirm(
      '将清空 AI 对话记录和生成结果，画板上的字段不会受影响。',
      '清空 AI 对话？',
      {
        confirmButtonText: '清空对话',
        cancelButtonText: '取消',
        type: 'warning',
      },
    );
  } catch {
    return;
  }

  resetting.value = true;
  try {
    clearAiConversationState();
    ElMessage.success('AI 对话已清空');
  } finally {
    resetting.value = false;
  }
}

function isFailedToFetchError(error: unknown): boolean {
  if (!(error instanceof Error)) return false;
  const msg = error.message || '';
  return msg === 'Failed to fetch' || msg.includes('Failed to fetch');
}

const FETCH_FAILED_HINT = 'Failed to fetch ，请检查联系管理员开通权限';

function buildLlmCustomerServiceRequest(
  message: string,
  optionsOverride?: Partial<LlmCustomerServiceRequestPayload['options']>,
): LlmCustomerServiceRequestPayload {
  syncLatestAiSchemaFromCanvas();
  const selected = designerState.selectedField.value;
  return {
    agent_id: 'form_designer',
    session_id: getAiSessionId(),
    message,
    form_schema: buildLlmFormSchemaPayload(designerState.schemaSnapshot.value),
    selected_field: selected
      ? { id: selected.id, label: selected.label, type: selected.type }
      : null,
    history: buildChatHistoryTurns(),
    options: {
      ...getChatRequestOptions(),
      ...optionsOverride,
    },
  };
}

function findChatMessageIndex(messageId: string): number {
  return conversationMessages.value.findIndex((item) => item.id === messageId);
}

function buildChatHistoryTurns(): {
  turns: Array<{ role: 'user' | 'assistant'; content: string }>;
} {
  const turns = conversationMessages.value
    .filter((item) => item.status !== 'loading' && item.text.trim())
    .slice(-20)
    .map((item) => ({
      role: item.role,
      content: item.text.trim(),
    }));

  return { turns };
}

function hasAiWorkspaceFields(): boolean {
  return designerState.state.fields.length > 0;
}

function syncLatestAiSchemaFromCanvas(): void {
  const snapshot = designerState.schemaSnapshot.value;
  const dsl = buildAiDslSchemaFromCanvasSchema(snapshot);
  if (!dsl.fieldSchema.length) {
    latestAiSchema.value = null;
    mergedFields.value = [];
    generatedJson.value = null;
    showPreview.value = false;
    return;
  }
  syncLatestAiSchemaToPanelState(dsl);
}

function syncLatestAiSchemaToPanelState(schema: AiDslDesignerSchema): void {
  latestAiSchema.value = schema;
  const fields = dslSchemaToAiFields(schema);
  generatedJson.value = { fields };
  mergedFields.value = fields;
  showPreview.value = fields.length > 0;
  successMessage.value = fields.length > 0 ? `已累计生成 ${fields.length} 个字段` : '';
}

function schemasEqualForAiApply(
  a: AiDslDesignerSchema['fieldSchema'],
  b: AiDslDesignerSchema['fieldSchema'],
): boolean {
  if (a.length !== b.length) return false;
  return a.every((field, index) => {
    const other = b[index];
    return (
      field.id === other?.id &&
      field.label === other?.label &&
      field.required === other?.required &&
      field.type === other?.type
    );
  });
}

function syncFormOutputPayloadToPreview(payload: FormSchemaPayload): void {
  const dsl: AiDslDesignerSchema = {
    title: payload.schema.formSchema.title || payload.title,
    layoutMode: payload.schema.formSchema.layoutMode,
    fieldSchema: payload.schema.fieldSchema.map((field) => ({
      id: field.id,
      key: field.code || field.id,
      field: field.code || field.id,
      type: field.type,
      component: field.type,
      label: field.label,
      title: field.label,
      required: Boolean(field.required),
      visible: field.visible !== false,
      parentId: field.parentId || '',
      layoutSpan: field.layoutSpan || '1/3',
      placeholder: field.placeholder || '',
      specialSettings: field.specialSettings || {},
      schemaFieldId: field.id,
      schemaFieldCode: field.code || field.id,
    })),
  };
  syncLatestAiSchemaToPanelState(dsl);
}

function readV1WorkspaceErrorMessage(error: unknown): string {
  if (error instanceof AiFormOutputAdaptError || error instanceof Error) {
    return error.message;
  }
  return 'V1 表单转换失败';
}

function applyV1ImmediatePayload(
  importPayload: FormSchemaPayload,
  reply: string,
): {
  applied: boolean;
  usedLocalActions: boolean;
  localReply?: string;
} {
  try {
    const synced = importFromAiResult(importPayload);
    if (!synced) {
      return { applied: false, usedLocalActions: false, localReply: 'V1 表单导入失败' };
    }
    syncLatestAiSchemaFromCanvas();
    const fieldCount = importPayload.schema.fieldSchema.length;
    return {
      applied: true,
      usedLocalActions: false,
      localReply:
        fieldCount > 0
          ? reply || `已通过 V1 协议导入 ${fieldCount} 个字段`
          : reply || '已通过 V1 协议更新表单',
    };
  } catch (error) {
    return {
      applied: false,
      usedLocalActions: false,
      localReply: readV1WorkspaceErrorMessage(error),
    };
  }
}

function applyV1FormOutputResponseToWorkspace(response: LlmCustomerServiceChatResponse): {
  applied: boolean;
  usedLocalActions: boolean;
  localReply?: string;
  previewOnly?: boolean;
  suggestOnly?: boolean;
} {
  const plan = planV1FormOutputApply(response);

  if (plan.disposition === 'suggest') {
    return {
      applied: false,
      usedLocalActions: false,
      suggestOnly: true,
      localReply: response.reply || '已生成优化建议，请确认后应用',
    };
  }

  if (plan.disposition === 'preview_only') {
    if (plan.error || !plan.importPayload) {
      return {
        applied: false,
        usedLocalActions: false,
        localReply: plan.error || 'V1 预览缺少 form_output',
      };
    }
    syncFormOutputPayloadToPreview(plan.importPayload);
    const fieldCount = plan.importPayload.schema.fieldSchema.length;
    const previewReply =
      fieldCount > 0 ? `已生成 ${fieldCount} 个字段预览（未写入画布）` : '预览已生成（未写入画布）';
    return {
      applied: false,
      usedLocalActions: false,
      previewOnly: true,
      localReply: response.reply || previewReply,
    };
  }

  if (plan.disposition === 'noop') {
    return {
      applied: false,
      usedLocalActions: false,
      localReply: response.apply_mode
        ? `暂不支持的 apply_mode: ${String(response.apply_mode)}`
        : response.reply,
    };
  }

  if (plan.error || !plan.importPayload) {
    return {
      applied: false,
      usedLocalActions: false,
      localReply: plan.error || 'V1 响应缺少 form_output',
    };
  }

  return applyV1ImmediatePayload(plan.importPayload, response.reply);
}

function shouldRouteResponseThroughV1(response: LlmCustomerServiceChatResponse): boolean {
  const protocol = resolveAiResponseProtocol(response);
  if (protocol === 'v1') return true;
  if (protocol === 'dual' && isAiFormOutputV1Response(response) && response.form_output) {
    return true;
  }
  return false;
}

type LlmApplyResult = {
  applied: boolean;
  usedLocalActions: boolean;
  localReply?: string;
  previewOnly?: boolean;
  suggestOnly?: boolean;
};

function applyIncrementalLlmResponse(options: {
  response: LlmCustomerServiceChatResponse;
  userPrompt: string;
  actions: ReturnType<typeof parseAgentActions>;
  hasUpdatedSchema: boolean;
}): LlmApplyResult {
  const { response, userPrompt, actions, hasUpdatedSchema } = options;
  syncLatestAiSchemaFromCanvas();
  const baseSchema =
    latestAiSchema.value ?? buildAiDslSchemaFromCanvasSchema(designerState.schemaSnapshot.value);

  const localApply = applyAgentActionsToDslSchema(baseSchema, actions, userPrompt);
  let workingSchema = localApply.changed ? localApply.schema : baseSchema;

  const subformApply = applySubformResponseToDslSchema({
    baseSchema: workingSchema,
    rawActions: response.actions,
    updatedSchema: response.updated_schema,
    userPrompt,
  });
  if (subformApply.changed) {
    workingSchema = subformApply.schema;
  }

  const deleteIntent = inferMutationsFromPrompt(userPrompt).some(
    (action) => action.kind === 'delete_field',
  );
  if (
    deleteIntent &&
    workingSchema.fieldSchema.length >= baseSchema.fieldSchema.length &&
    hasUpdatedSchema
  ) {
    const merged = mergeUpdatedSchemaIntoDslSchema(workingSchema, response.updated_schema, {
      subformOnly: isSubformIntent(userPrompt),
    });
    if (merged.fieldSchema.length < baseSchema.fieldSchema.length) {
      workingSchema = merged;
    }
  }

  const schemaChanged = !schemasEqualForAiApply(workingSchema.fieldSchema, baseSchema.fieldSchema);

  if (schemaChanged || subformApply.changed) {
    syncLatestAiSchemaToPanelState(workingSchema);
    return {
      applied: true,
      usedLocalActions: true,
      localReply: buildLocalMutationReply(
        subformApply.changed && subformApply.reply ? [subformApply.reply] : localApply.messages,
        buildAssistantDisplayText({
          reply: response.reply || '已完成',
          actions: response.actions,
          userPrompt,
        }),
      ),
    };
  }

  if (hasUpdatedSchema) {
    const merged = mergeUpdatedSchemaIntoDslSchema(workingSchema, response.updated_schema, {
      subformOnly: isSubformIntent(userPrompt),
    });
    syncLatestAiSchemaToPanelState(merged);
    return {
      applied: true,
      usedLocalActions: false,
      localReply: buildAssistantDisplayText({
        reply: response.reply || '已完成',
        actions: response.actions,
        userPrompt,
      }),
    };
  }

  return { applied: false, usedLocalActions: false };
}

function applyLlmResponseToWorkspace(
  response: LlmCustomerServiceChatResponse,
  userPrompt: string,
): LlmApplyResult {
  if (shouldRouteResponseThroughV1(response)) {
    const v1Result = applyV1FormOutputResponseToWorkspace(response);
    const protocol = resolveAiResponseProtocol(response);
    const shouldFallbackToLegacy =
      protocol === 'dual' && !v1Result.applied && !v1Result.previewOnly && !v1Result.suggestOnly;
    if (!shouldFallbackToLegacy) {
      return v1Result;
    }
  }

  const rawActions = parseAgentActions(response.actions);
  const actions = stripCreateFormActionsForSubformIntent(rawActions, userPrompt);
  const hasUpdatedSchema = hasNonEmptyUpdatedSchemaFields(response.updated_schema);
  const applyMode = resolveLlmResponseApplyMode({
    actions: rawActions,
    userPrompt,
    hasUpdatedSchema,
  });

  if (applyMode === 'create_form' && hasUpdatedSchema) {
    applyLlmSuccessData(response);
    return { applied: true, usedLocalActions: false };
  }

  if (applyMode === 'incremental') {
    return applyIncrementalLlmResponse({ response, userPrompt, actions, hasUpdatedSchema });
  }

  if (hasUpdatedSchema) {
    applyLlmSuccessData(response);
    return { applied: true, usedLocalActions: false };
  }

  return { applied: false, usedLocalActions: false };
}

function formatLlmWarnings(warnings: string[] | undefined): string {
  if (!warnings?.length) return '';
  return warnings.join('；');
}

function buildSystemTemplateChatMessage(templateName: string, fieldCount: number): string {
  return `已创建表单「${templateName}」，共 ${fieldCount} 个字段`;
}

function buildCanvasSyncResult(synced: boolean): { canvasSynced: boolean; syncFailed: boolean } {
  return resolveCanvasSyncResult(hasAiWorkspaceFields(), synced);
}

function shouldUpdateRegenerateBaseline(
  userPrompt: string,
  hadWorkspaceBefore: boolean,
  usedLocalMutation: boolean,
): boolean {
  if (usedLocalMutation) return false;
  if (inferMutationsFromPrompt(userPrompt).length > 0) return false;
  if (!hadWorkspaceBefore) return true;
  if (resolveTemplateForPrompt(userPrompt)) return true;
  return /生成|创建|新建/.test(userPrompt);
}

function setRegenerateBaselineFromPrompt(userPrompt: string): void {
  const matchedTemplate = resolveTemplateForPrompt(userPrompt);
  if (matchedTemplate) {
    regenerateBaseline.value = {
      kind: 'template',
      templateCode: matchedTemplate.templateCode,
      templateName: matchedTemplate.templateName,
      userDisplayText: userPrompt,
    };
    return;
  }
  regenerateBaseline.value = { kind: 'ai', prompt: userPrompt };
}

function buildTemplateApplySuccessText(
  isRegenerate: boolean,
  templateName: string,
  fieldCount: number,
): string {
  return isRegenerate
    ? `已重新创建表单「${templateName}」，共 ${fieldCount} 个字段`
    : buildSystemTemplateChatMessage(templateName, fieldCount);
}

async function finalizeTemplateApplySuccess(options: {
  requestSeq: number;
  loadingMessageIndex: number;
  templateCode: string;
  templateName: string;
  displayText: string;
  isRegenerate: boolean;
  canvasSynced: boolean;
}): Promise<void> {
  const {
    requestSeq,
    loadingMessageIndex,
    templateCode,
    templateName,
    displayText,
    isRegenerate,
    canvasSynced,
  } = options;

  if (!(await waitForMinLoadingDisplay(requestSeq))) return;
  if (requestSeq !== activeRequestSeq) return;

  const fieldCount = mergedFields.value.length;
  let chatText = buildTemplateApplySuccessText(isRegenerate, templateName, fieldCount);
  regenerateBaseline.value = {
    kind: 'template',
    templateCode,
    templateName,
    userDisplayText: displayText,
  };
  aiWorkspaceMode.value = 'generated';
  updateChatMessage(loadingMessageIndex, {
    text: chatText,
    status: 'success',
  });

  const syncResult = buildCanvasSyncResult(canvasSynced);
  if (syncResult.canvasSynced || syncResult.syncFailed) {
    chatText = appendCanvasSyncHint(chatText, syncResult);
    updateChatMessage(loadingMessageIndex, { text: chatText });
  }

  prompt.value = '';
  await scrollChatToBottom();
}

async function handleGenerateFailureOutcome(options: {
  remoteResult: 'failed' | 'empty_fields';
  requestSeq: number;
  loadingMessageIndex: number;
  currentPrompt: string;
}): Promise<void> {
  const { remoteResult, requestSeq, loadingMessageIndex, currentPrompt } = options;

  if (!(await waitForMinLoadingDisplay(requestSeq))) return;
  if (requestSeq !== activeRequestSeq) return;

  if (remoteResult === 'empty_fields') {
    const matchedTemplate = resolveTemplateForPrompt(currentPrompt);
    pendingEmptyFieldsTemplateCode.value = matchedTemplate?.templateCode ?? null;
    errorMessage.value = TEMPLATE_RECOVERY_DESC;
    updateChatMessage(loadingMessageIndex, {
      role: 'assistant',
      text: REMOTE_EMPTY_FIELDS_TITLE,
      status: 'error',
    });
    aiWorkspaceMode.value = 'empty_fields';
  } else {
    errorMessage.value = TEMPLATE_RECOVERY_DESC;
    updateChatMessage(loadingMessageIndex, {
      role: 'assistant',
      text: REMOTE_UNAVAILABLE_TITLE,
      status: 'error',
    });
    aiWorkspaceMode.value = 'remote_unavailable';
  }

  prompt.value = '';
  await scrollChatToBottom();
}

async function handleApplySystemTemplate(options: {
  templateCode: string;
  templateName: string;
  userDisplayText?: string;
  appendUserMessage?: boolean;
  isRegenerate?: boolean;
}): Promise<void> {
  const {
    templateCode,
    templateName,
    userDisplayText,
    appendUserMessage = true,
    isRegenerate = false,
  } = options;
  const displayText = userDisplayText || `使用系统模板：${templateName}`;

  activeRequestSeq += 1;
  const requestSeq = activeRequestSeq;
  lastPrompt.value = displayText;
  errorMessage.value = '';
  successMessage.value = '';
  fallbackMessage.value = '';
  pendingEmptyFieldsTemplateCode.value = null;
  showPreview.value = false;
  assistantRequestLoading.value = true;
  aiWorkspaceMode.value = 'generating';
  loadingPhaseStartedAt = Date.now();

  if (appendUserMessage) {
    pushChatMessage({ role: 'user', text: displayText }, requestSeq);
  } else if (isRegenerate) {
    pushChatMessage({ role: 'user', text: '重新生成' }, requestSeq);
  }
  const loadingMessageIndex = pushChatMessage(
    {
      role: 'assistant',
      text: '',
      status: 'loading',
    },
    requestSeq,
  );
  startLoadingProgressAnimation(displayText);
  await scrollChatToBottom();

  try {
    const response = await applyFormTemplate(templateCode);
    if (requestSeq !== activeRequestSeq) return;

    if (response.code !== 0) {
      if (!(await waitForMinLoadingDisplay(requestSeq))) return;
      throw new Error(response.message || '系统模板应用失败');
    }

    if (!hasNonEmptyUpdatedSchemaFields(response.updated_schema)) {
      if (!(await waitForMinLoadingDisplay(requestSeq))) return;
      throw new Error('系统模板未返回有效字段');
    }

    applyLlmSuccessData({
      code: 0,
      reply: response.message || '',
      updated_schema: response.updated_schema,
    });
    const canvasSynced = syncCanvasFromLatestAiSchema();
    await finalizeTemplateApplySuccess({
      requestSeq,
      loadingMessageIndex,
      templateCode,
      templateName,
      displayText,
      isRegenerate,
      canvasSynced,
    });
  } catch (error) {
    if (requestSeq !== activeRequestSeq) return;
    if (!(await waitForMinLoadingDisplay(requestSeq))) return;
    const message = error instanceof Error ? error.message : '系统模板应用失败，请稍后重试';
    errorMessage.value = message;
    updateChatMessage(loadingMessageIndex, {
      role: 'assistant',
      text: message,
      status: 'error',
    });
    aiWorkspaceMode.value = 'error';
    prompt.value = '';
    await scrollChatToBottom();
  } finally {
    stopLoadingProgressAnimation(true);
    if (requestSeq === activeRequestSeq) {
      assistantRequestLoading.value = false;
    }
  }
}

async function handleUseSystemTemplateFromRecovery(): Promise<void> {
  const matchedByPrompt = resolveTemplateForPrompt(lastPrompt.value);
  const matchedByCode = pendingEmptyFieldsTemplateCode.value
    ? systemTemplates.value.find(
        (item) => item.templateCode === pendingEmptyFieldsTemplateCode.value,
      )
    : null;
  const template = matchedByCode || matchedByPrompt || recommendedTemplates.value[0];

  if (!template) {
    ElMessage.warning('暂无可用系统模板');
    return;
  }

  const recoveryPrompt = lastPrompt.value.trim() || template.templateName;
  if (!(await confirmCreateFormOverwriteIfNeeded(recoveryPrompt))) return;

  await handleApplySystemTemplate({
    templateCode: template.templateCode,
    templateName: template.templateName,
    appendUserMessage: false,
  });
}

function logAiCanvasSyncDebug(schema: AiDslDesignerSchema, synced: boolean): void {
  if (!import.meta.env.DEV) return;
  // eslint-disable-next-line no-console -- 开发态验证 AI 同步链路
  console.info('[ai-form-sync] canvas sync', {
    synced,
    fields: schema.fieldSchema.map((field) => ({
      id: field.id,
      key: field.key,
      label: field.label,
      schemaFieldId: (field as { schemaFieldId?: string }).schemaFieldId,
    })),
  });
}

function syncCanvasFromLatestAiSchema(): boolean {
  if (latestAiSchema.value) {
    const payload = buildImportPayloadFromAiSchema(latestAiSchema.value);
    const synced = importFromAiResult(payload);
    logAiCanvasSyncDebug(latestAiSchema.value, synced);
    return synced;
  }

  if (previewFields.value.length) {
    const payload = buildFormSchemaFromAiFields({ fields: previewFields.value });
    return importFromAiResult(payload);
  }

  return false;
}

function applyLlmSuccessData(response: LlmCustomerServiceChatResponse): void {
  fallbackMessage.value = '';

  const adapted = adaptLlmUpdatedSchema(response.updated_schema);
  if (adapted.hasUpdatedSchema && adapted.dslSchema) {
    latestAiSchema.value = adapted.dslSchema;
    generatedJson.value = adapted.aiFields;
    mergedFields.value = adapted.aiFields?.fields ?? [];
    showPreview.value = mergedFields.value.length > 0;
    successMessage.value =
      mergedFields.value.length > 0 ? `已累计生成 ${mergedFields.value.length} 个字段` : '';
  } else if (response.updated_schema) {
    latestAiSchema.value = null;
    generatedJson.value = null;
    mergedFields.value = [];
    showPreview.value = false;
  }
}

function handleLlmErrorResult(options: {
  response: LlmCustomerServiceChatResponse;
  currentPrompt: string;
  loadingMessageIndex: number;
  debugMeta: ReturnType<typeof buildAiChatDebugUiMeta>;
}): void {
  const { response, currentPrompt, loadingMessageIndex, debugMeta } = options;
  const display = buildErrorAssistantMessage(response, currentPrompt);
  errorMessage.value = display.text;
  if (response.warnings?.length) {
    fallbackMessage.value = formatLlmWarnings(response.warnings);
  }
  updateChatMessage(loadingMessageIndex, { ...display, ...debugMeta });
  aiWorkspaceMode.value = 'error';
}

async function handleLlmSuggestionResult(options: {
  response: LlmCustomerServiceChatResponse;
  loadingMessageIndex: number;
  debugMeta: ReturnType<typeof buildAiChatDebugUiMeta>;
  suggestion: NonNullable<ReturnType<typeof normalizePendingSuggestion>>;
}): Promise<void> {
  const { response, loadingMessageIndex, debugMeta, suggestion } = options;
  aiWorkspaceMode.value = 'generated';
  updateChatMessage(loadingMessageIndex, {
    text: buildPendingSuggestionReplyText(suggestion, response.reply),
    status: 'success',
    warnings: response.warnings?.length ? response.warnings : undefined,
    pendingSuggestion: suggestion,
    suggestionStatus: 'pending',
    ...debugMeta,
  });
  await scrollChatToBottom();
}

function resolveSuggestionFromResponse(
  response: LlmCustomerServiceChatResponse,
): NonNullable<ReturnType<typeof normalizePendingSuggestion>> | null {
  if (
    shouldRouteResponseThroughV1(response) &&
    resolveV1ApplyDisposition(response.apply_mode) === 'suggest'
  ) {
    return normalizePendingSuggestion(response.pending_suggestion) ?? null;
  }
  return normalizePendingSuggestion(response.pending_suggestion) ?? null;
}

async function resolveUnappliedLlmResult(ctx: {
  response: LlmCustomerServiceChatResponse;
  applyResult: LlmApplyResult;
  loadingMessageIndex: number;
  requestSeq: number;
  debugMeta: ReturnType<typeof buildAiChatDebugUiMeta>;
}): Promise<'success' | 'failed' | 'empty_fields'> {
  const { response, applyResult, loadingMessageIndex, requestSeq, debugMeta } = ctx;
  if (applyResult.previewOnly || applyResult.suggestOnly) {
    if (!(await waitForMinLoadingDisplay(requestSeq))) return 'success';
    aiWorkspaceMode.value = 'generated';
    updateChatMessage(loadingMessageIndex, {
      text: applyResult.localReply || response.reply || '已完成',
      status: 'success',
      warnings: response.warnings?.length ? response.warnings : undefined,
      ...debugMeta,
    });
    await scrollChatToBottom();
    return 'success';
  }
  return shouldReportEmptyLlmFields(response) ? 'empty_fields' : 'failed';
}

function buildLlmSuccessDisplayText(options: {
  response: LlmCustomerServiceChatResponse;
  applyResult: LlmApplyResult;
  currentPrompt: string;
  canvasSynced: boolean;
}): string {
  const { response, applyResult, currentPrompt, canvasSynced } = options;
  let baseText: string;
  if (applyResult.usedLocalActions) {
    baseText = applyResult.localReply || '已完成';
  } else if (latestAiSchema.value?.fieldSchema.length) {
    baseText = buildFieldSummaryText(latestAiSchema.value.fieldSchema, latestAiSchema.value.title);
  } else {
    baseText = buildSuccessAssistantMessage(
      response,
      { canvasSynced: false, syncFailed: false },
      currentPrompt,
    ).text;
  }
  return appendCanvasSyncHint(baseText, buildCanvasSyncResult(canvasSynced));
}

async function tryRemoteLlmGenerate(options: {
  currentPrompt: string;
  loadingMessageIndex: number;
  requestSeq: number;
  hadWorkspaceBefore: boolean;
}): Promise<'success' | 'business_error' | 'failed' | 'empty_fields'> {
  const { currentPrompt, loadingMessageIndex, requestSeq, hadWorkspaceBefore } = options;
  const payload = buildLlmCustomerServiceRequest(currentPrompt);
  const response = await chatWithLlmCustomerService(payload);
  logAiDebugToConsole(payload, response);
  const debugMeta = buildAiChatDebugUiMeta(response);

  if (requestSeq !== activeRequestSeq) return 'success';

  if (response.code !== 0) {
    if (!(await waitForMinLoadingDisplay(requestSeq))) return 'success';
    handleLlmErrorResult({ response, currentPrompt, loadingMessageIndex, debugMeta });
    return 'business_error';
  }

  const suggestionOrV1 = resolveSuggestionFromResponse(response);
  if (suggestionOrV1) {
    if (!(await waitForMinLoadingDisplay(requestSeq))) return 'success';
    await handleLlmSuggestionResult({
      response,
      loadingMessageIndex,
      debugMeta,
      suggestion: suggestionOrV1,
    });
    return 'success';
  }

  const applyResult = applyLlmResponseToWorkspace(response, currentPrompt);
  if (!applyResult.applied) {
    return await resolveUnappliedLlmResult({
      response,
      applyResult,
      loadingMessageIndex,
      requestSeq,
      debugMeta,
    });
  }

  const canvasSynced = syncCanvasFromLatestAiSchema();

  if (
    shouldUpdateRegenerateBaseline(currentPrompt, hadWorkspaceBefore, applyResult.usedLocalActions)
  ) {
    setRegenerateBaselineFromPrompt(currentPrompt);
  }

  if (!(await waitForMinLoadingDisplay(requestSeq))) return 'success';

  aiWorkspaceMode.value = 'generated';
  const displayText = buildLlmSuccessDisplayText({
    response,
    applyResult,
    currentPrompt,
    canvasSynced,
  });

  updateChatMessage(loadingMessageIndex, {
    text: displayText,
    status: 'success',
    warnings: response.warnings?.length ? response.warnings : undefined,
    ...debugMeta,
  });
  await scrollChatToBottom();
  return 'success';
}

async function handleApplyPendingSuggestion(messageId: string): Promise<void> {
  const messageIndex = findChatMessageIndex(messageId);
  const message = conversationMessages.value[messageIndex];
  if (
    messageIndex < 0 ||
    !message?.pendingSuggestion ||
    message.suggestionStatus !== 'pending' ||
    assistantRequestLoading.value
  ) {
    return;
  }

  updateChatMessage(messageIndex, { suggestionStatus: 'applying' });
  assistantRequestLoading.value = true;

  try {
    const payload = buildLlmCustomerServiceRequest('应用建议', { dry_run: false });
    const response = await chatWithLlmCustomerService(payload);
    logAiDebugToConsole(payload, response);
    const debugMeta = buildAiChatDebugUiMeta(response);

    if (response.code !== 0) {
      updateChatMessage(messageIndex, { suggestionStatus: 'pending' });
      ElMessage.error(response.reply || response.message || '应用建议失败');
      return;
    }

    const applyResult = applyLlmResponseToWorkspace(response, '应用建议');
    if (!applyResult.applied) {
      updateChatMessage(messageIndex, { suggestionStatus: 'pending' });
      ElMessage.warning('建议已确认，但未返回可应用的表单结构');
      return;
    }

    const canvasSynced = syncCanvasFromLatestAiSchema();
    const syncResult = buildCanvasSyncResult(canvasSynced);
    const displayText = appendCanvasSyncHint(
      applyResult.usedLocalActions
        ? applyResult.localReply || response.reply || '已应用优化建议'
        : buildSuccessAssistantMessage(
            response,
            { canvasSynced: false, syncFailed: false },
            '应用建议',
          ).text,
      syncResult,
    );

    updateChatMessage(messageIndex, {
      text: displayText,
      status: 'success',
      warnings: response.warnings?.length ? response.warnings : undefined,
      suggestionStatus: 'applied',
      ...debugMeta,
    });
    aiWorkspaceMode.value = 'generated';
    await scrollChatToBottom();
  } catch (error) {
    updateChatMessage(messageIndex, { suggestionStatus: 'pending' });
    const messageText = error instanceof Error ? error.message : '应用建议失败';
    ElMessage.error(messageText);
  } finally {
    assistantRequestLoading.value = false;
  }
}

async function handleCancelPendingSuggestion(messageId: string): Promise<void> {
  const messageIndex = findChatMessageIndex(messageId);
  const message = conversationMessages.value[messageIndex];
  if (
    messageIndex < 0 ||
    !message?.pendingSuggestion ||
    message.suggestionStatus !== 'pending' ||
    assistantRequestLoading.value
  ) {
    return;
  }

  updateChatMessage(messageIndex, { suggestionStatus: 'applying' });
  assistantRequestLoading.value = true;

  try {
    const payload = buildLlmCustomerServiceRequest('取消建议', { dry_run: false });
    const response = await chatWithLlmCustomerService(payload);
    logAiDebugToConsole(payload, response);
    const debugMeta = buildAiChatDebugUiMeta(response);

    updateChatMessage(messageIndex, {
      text: response.reply?.trim() || '已取消优化建议，画布未修改。',
      status: 'success',
      pendingSuggestion: undefined,
      suggestionStatus: 'cancelled',
      warnings: response.warnings?.length ? response.warnings : undefined,
      ...debugMeta,
    });
    await scrollChatToBottom();
  } catch (error) {
    updateChatMessage(messageIndex, { suggestionStatus: 'pending' });
    const messageText = error instanceof Error ? error.message : '取消建议失败';
    ElMessage.error(messageText);
  } finally {
    assistantRequestLoading.value = false;
  }
}

async function handleGenerate(
  promptOverride?: string,
  options: { replaceWorkspace?: boolean } = {},
): Promise<void> {
  const currentPrompt = (promptOverride ?? prompt.value).trim();
  if (!currentPrompt) {
    errorMessage.value = '请输入提示词后再生成';
    return;
  }

  activeRequestSeq += 1;
  const requestSeq = activeRequestSeq;
  lastPrompt.value = currentPrompt;
  const hadWorkspaceBefore = hasAiWorkspaceFields();
  if (options.replaceWorkspace) {
    latestAiSchema.value = null;
    mergedFields.value = [];
    generatedJson.value = null;
  }
  errorMessage.value = '';
  successMessage.value = '';
  fallbackMessage.value = '';
  pendingEmptyFieldsTemplateCode.value = null;
  showPreview.value = false;
  assistantRequestLoading.value = true;
  aiWorkspaceMode.value = 'generating';
  loadingPhaseStartedAt = Date.now();

  pushChatMessage({ role: 'user', text: currentPrompt }, requestSeq);
  const loadingMessageIndex = pushChatMessage(
    {
      role: 'assistant',
      text: '',
      status: 'loading',
    },
    requestSeq,
  );
  startLoadingProgressAnimation(currentPrompt);
  await scrollChatToBottom();

  try {
    const remoteResult = await tryRemoteLlmGenerate({
      currentPrompt,
      loadingMessageIndex,
      requestSeq,
      hadWorkspaceBefore,
    }).catch(() => 'failed' as const);

    if (requestSeq !== activeRequestSeq) return;

    if (remoteResult === 'success' || remoteResult === 'business_error') {
      prompt.value = '';
      await scrollChatToBottom();
      return;
    }

    if (remoteResult === 'empty_fields' || remoteResult === 'failed') {
      await handleGenerateFailureOutcome({
        remoteResult,
        requestSeq,
        loadingMessageIndex,
        currentPrompt,
      });
    }
  } catch (error) {
    if (requestSeq !== activeRequestSeq) return;
    if (!(await waitForMinLoadingDisplay(requestSeq))) return;
    let message = 'AI 生成失败，请重新尝试';
    if (error instanceof Error) {
      message = isFailedToFetchError(error) ? FETCH_FAILED_HINT : error.message;
    }
    errorMessage.value = message;
    updateChatMessage(loadingMessageIndex, {
      role: 'assistant',
      text: message,
      status: 'error',
    });
    aiWorkspaceMode.value = 'error';
    prompt.value = '';
    await scrollChatToBottom();
  } finally {
    stopLoadingProgressAnimation(true);
    if (requestSeq === activeRequestSeq) {
      assistantRequestLoading.value = false;
    }
  }
}

async function handleRegenerate(): Promise<void> {
  if (hasAiWorkspaceFields()) {
    try {
      await ElMessageBox.confirm(
        '当前画布已有设计内容，重新生成将覆盖当前表单。',
        '确认重新生成？',
        {
          confirmButtonText: '继续',
          cancelButtonText: '取消',
          type: 'warning',
        },
      );
    } catch {
      return;
    }
  }

  const baseline = regenerateBaseline.value;
  if (!baseline) {
    if (lastPrompt.value) {
      if (import.meta.env.DEV) {
        // eslint-disable-next-line no-console -- 开发态确认重新生成 prompt
        console.log('[AI regenerate prompt]', lastPrompt.value);
      }
      await handleGenerate(lastPrompt.value, { replaceWorkspace: true });
    }
    return;
  }

  if (baseline.kind === 'template') {
    await handleApplySystemTemplate({
      templateCode: baseline.templateCode,
      templateName: baseline.templateName,
      userDisplayText: baseline.userDisplayText,
      appendUserMessage: false,
      isRegenerate: true,
    });
    return;
  }

  if (import.meta.env.DEV) {
    // eslint-disable-next-line no-console -- 开发态确认重新生成 prompt
    console.log('[AI regenerate prompt]', baseline.prompt);
  }
  await handleGenerate(baseline.prompt, { replaceWorkspace: true });
}
</script>

<template>
  <section class="designer-ai-panel">
    <div ref="panelBodyRef" class="designer-ai-panel__body fd-scrollable">
      <template v-if="showWelcomePanel">
        <DesignerEmptyState
          class="designer-ai-panel__welcome"
          icon="chat"
          title="AI 表单助手"
          description="描述你的业务场景，我会生成字段并同步到画布。也可以先点推荐问题快速开始。"
        />

        <div class="designer-ai-panel__recommended">
          <p class="designer-ai-panel__label">推荐模板</p>
          <div class="designer-ai-panel__recommended-grid">
            <button
              v-for="item in recommendedTemplates"
              :key="item.templateCode"
              type="button"
              class="designer-ai-panel__recommended-btn"
              :disabled="isInputLocked"
              @click="handleRecommendedTemplate(item)"
            >
              <span class="designer-ai-panel__recommended-icon">🔥</span>
              <span>{{ item.templateName }}</span>
            </button>
          </div>
        </div>

        <div class="designer-ai-panel__examples">
          <div class="designer-ai-panel__label-row">
            <p class="designer-ai-panel__label">试着问我</p>
            <button
              type="button"
              class="designer-ai-panel__switch-btn"
              :disabled="isInputLocked"
              @click="shuffleExamples"
            >
              换一换
            </button>
          </div>

          <div class="designer-ai-panel__example-grid">
            <button
              v-for="example in displayedExamples"
              :key="example"
              type="button"
              class="designer-ai-panel__example-btn"
              :disabled="isInputLocked"
              @click="applyExample(example)"
            >
              {{ example }}
            </button>
          </div>
        </div>
      </template>

      <div v-if="showChatWorkspace" ref="chatScrollRef" class="designer-ai-panel__workspace">
        <section class="designer-ai-panel__chat-zone">
          <div
            v-for="message in displayChatMessages"
            :key="message.id"
            class="designer-ai-panel__message-row designer-ai-panel__message-row--enter"
            :class="
              message.role === 'user'
                ? 'designer-ai-panel__message-row--user'
                : 'designer-ai-panel__message-row--ai'
            "
          >
            <div v-if="message.role === 'assistant'" class="designer-ai-panel__avatar">AI</div>
            <div
              class="designer-ai-panel__bubble"
              :class="[
                message.role === 'user'
                  ? 'designer-ai-panel__bubble--user'
                  : 'designer-ai-panel__bubble--ai-card',
                message.status ? `designer-ai-panel__bubble--${message.status}` : '',
              ]"
            >
              <div v-if="message.status === 'loading'" class="designer-ai-panel__loading-card">
                <p class="designer-ai-panel__loading-title">正在处理，请稍候…</p>
                <ul class="designer-ai-panel__loading-list">
                  <li
                    v-for="stepIndex in LOADING_STEP_INDICES"
                    :key="stepIndex"
                    class="designer-ai-panel__loading-list-item"
                    :class="{
                      'is-visible': stepIndex <= loadingStepIndex,
                      'is-current': stepIndex === loadingStepIndex,
                    }"
                  >
                    {{ getLoadingStepLabel(stepIndex) }}
                  </li>
                </ul>
                <div class="designer-ai-panel__loading-progress">
                  <div class="designer-ai-panel__loading-progress-meta">
                    <span>生成进度</span>
                    <span>{{ Math.round(loadingProgress) }}%</span>
                  </div>
                  <div class="designer-ai-panel__loading-progress-track">
                    <div
                      class="designer-ai-panel__loading-progress-bar"
                      :style="{ width: `${Math.round(loadingProgress)}%` }"
                    />
                  </div>
                </div>
              </div>
              <template v-else>
                <pre class="designer-ai-panel__bubble-text">{{ message.text }}</pre>
                <p v-if="message.warnings?.length" class="designer-ai-panel__bubble-warnings">
                  {{ message.warnings.join('；') }}
                </p>
                <p
                  v-if="message.role === 'assistant' && message.suggestionStatus === 'cancelled'"
                  class="designer-ai-panel__suggestion-status designer-ai-panel__suggestion-status--cancelled"
                >
                  已取消
                </p>
                <div
                  v-else-if="message.role === 'assistant' && message.pendingSuggestion"
                  class="designer-ai-panel__suggestion-card"
                >
                  <p class="designer-ai-panel__suggestion-title">AI 优化建议</p>
                  <p
                    v-if="message.pendingSuggestion.summary"
                    class="designer-ai-panel__suggestion-summary"
                  >
                    {{ message.pendingSuggestion.summary }}
                  </p>
                  <div
                    v-for="item in message.pendingSuggestion.items"
                    :key="`${message.id}_${item.field_label}`"
                    class="designer-ai-panel__suggestion-item"
                  >
                    <p class="designer-ai-panel__suggestion-field">{{ item.field_label }}</p>
                    <p
                      v-for="(change, changeIndex) in item.changes"
                      :key="`${message.id}_${item.field_label}_${changeIndex}`"
                      class="designer-ai-panel__suggestion-change"
                    >
                      {{ formatSuggestionChangeLine(change) }}
                    </p>
                  </div>
                  <p
                    v-if="
                      message.suggestionStatus === 'pending' &&
                      buildPendingSuggestionTokenHint(message.pendingSuggestion)
                    "
                    class="designer-ai-panel__suggestion-token"
                  >
                    {{ buildPendingSuggestionTokenHint(message.pendingSuggestion) }}
                  </p>
                  <div
                    v-if="
                      message.suggestionStatus === 'pending' ||
                      message.suggestionStatus === 'applying'
                    "
                    class="designer-ai-panel__suggestion-actions"
                  >
                    <ElButton
                      type="primary"
                      size="small"
                      :disabled="isInputLocked && message.suggestionStatus !== 'applying'"
                      :loading="message.suggestionStatus === 'applying'"
                      @click="handleApplyPendingSuggestion(message.id)"
                    >
                      应用建议
                    </ElButton>
                    <ElButton
                      size="small"
                      :disabled="isInputLocked && message.suggestionStatus !== 'applying'"
                      :loading="message.suggestionStatus === 'applying'"
                      @click="handleCancelPendingSuggestion(message.id)"
                    >
                      取消
                    </ElButton>
                  </div>
                  <p
                    v-else-if="message.suggestionStatus === 'applied'"
                    class="designer-ai-panel__suggestion-status designer-ai-panel__suggestion-status--applied"
                  >
                    已应用
                  </p>
                </div>
                <div
                  v-if="isDev && message.role === 'assistant' && message.debug"
                  class="designer-ai-panel__debug-wrap"
                >
                  <button
                    type="button"
                    class="designer-ai-panel__debug-toggle"
                    @click="toggleDebugPanel(message.id)"
                  >
                    {{ isDebugPanelExpanded(message.id) ? '收起调试' : '调试信息' }}
                  </button>
                  <div
                    v-if="isDebugPanelExpanded(message.id)"
                    class="designer-ai-panel__debug-panel"
                  >
                    <p v-if="message.sourceLabel" class="designer-ai-panel__debug-meta">
                      {{ message.sourceLabel }}
                    </p>
                    <p v-if="message.tokenHint" class="designer-ai-panel__debug-meta">
                      {{ message.tokenHint }}
                    </p>
                    <div
                      v-for="line in buildAiDebugPanelLines(message.debug)"
                      :key="line.label"
                      class="designer-ai-panel__debug-line"
                    >
                      <span class="designer-ai-panel__debug-label">{{ line.label }}</span>
                      <span class="designer-ai-panel__debug-value">{{ line.value }}</span>
                    </div>
                  </div>
                </div>
              </template>
            </div>
          </div>
        </section>

        <section
          v-if="!isGenerating && aiWorkspaceMode === 'generated'"
          class="designer-ai-panel__action-bar"
        >
          <ElButton
            type="primary"
            size="small"
            :disabled="isInputLocked || !regenerateBaseline"
            @click="handleRegenerate"
          >
            重新生成
          </ElButton>
          <ElButton size="small" :disabled="isInputLocked" @click="handleClearAiConversation">
            清空对话
          </ElButton>
        </section>

        <div
          v-if="showTemplateRecoveryCard"
          class="designer-ai-panel__error-card designer-ai-panel__empty-fields-card"
        >
          <p class="designer-ai-panel__error-title">⚠️ {{ templateRecoveryTitle }}</p>
          <p class="designer-ai-panel__error-desc">{{ templateRecoveryDesc }}</p>
          <div class="designer-ai-panel__action-bar">
            <ElButton
              size="small"
              :disabled="isInputLocked || !lastPrompt"
              @click="handleRegenerate"
            >
              重新生成
            </ElButton>
            <ElButton
              type="primary"
              size="small"
              :disabled="isInputLocked"
              @click="handleUseSystemTemplateFromRecovery"
            >
              使用系统模板
            </ElButton>
          </div>
        </div>

        <div
          v-if="!isGenerating && aiWorkspaceMode === 'error'"
          class="designer-ai-panel__error-card"
        >
          <p class="designer-ai-panel__error-title">⚠️ AI 生成失败</p>
          <p class="designer-ai-panel__error-desc">{{ errorMessage || '请重新尝试。' }}</p>
          <div class="designer-ai-panel__action-bar">
            <ElButton
              size="small"
              :disabled="isInputLocked || !lastPrompt"
              @click="handleRegenerate"
            >
              重新生成
            </ElButton>
            <ElButton size="small" :disabled="isInputLocked" @click="handleClearAiConversation">
              清空对话
            </ElButton>
          </div>
        </div>
      </div>
    </div>

    <div class="designer-ai-panel__input-wrap">
      <div class="designer-ai-panel__input-toolbar">
        <span class="designer-ai-panel__input-hint">描述表单需求，回车发送</span>
        <button
          type="button"
          class="designer-ai-panel__clear-chat-btn"
          :disabled="isInputLocked || conversationMessages.length === 0"
          @click="handleClearAiConversation"
        >
          清空对话
        </button>
      </div>
      <div class="designer-ai-panel__input-wrap-inner">
        <textarea
          v-model="prompt"
          class="designer-ai-panel__textarea"
          placeholder="例如：创建请假申请表 / 添加姓名、部门、手机号"
          rows="3"
          :disabled="isInputLocked"
          @keydown.enter.exact.prevent="canSendPrompt && handleUserPrompt(prompt)"
        />
        <button
          type="button"
          class="designer-ai-panel__send-btn"
          :class="{ 'is-loading': isGenerating }"
          :disabled="isInputLocked || (!isGenerating && !prompt.trim())"
          :aria-busy="isGenerating"
          @click="handleUserPrompt(prompt)"
        >
          <span v-if="isGenerating" class="designer-ai-panel__send-spinner" aria-hidden="true" />
          <span v-else>↑</span>
        </button>
      </div>
    </div>
  </section>
</template>

<style scoped>
.designer-ai-panel {
  display: flex;
  flex-direction: column;
  height: 100%;
  min-height: 100%;
  background: var(--fd-bg-soft, #f7f9fc);
  border: 1px solid var(--fd-border, #e5ebf5);
  border-radius: var(--fd-radius-xl, 14px);
  overflow: hidden;
}

.designer-ai-panel__body {
  flex: 1;
  min-height: 0;
  overflow-y: auto;
  padding: 14px;
}

.designer-ai-panel__welcome {
  background: var(--fd-bg-welcome, #eef4ff);
  border: 1px solid var(--fd-border-strong, #e1eafc);
  border-radius: var(--fd-radius-lg, 12px);
  padding: 18px 14px;
}

.designer-ai-panel__examples {
  margin-top: 14px;
}

.designer-ai-panel__recommended {
  margin-top: 14px;
}

.designer-ai-panel__recommended-grid {
  margin-top: 10px;
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 10px;
}

.designer-ai-panel__recommended-btn {
  display: flex;
  align-items: center;
  gap: var(--fd-space-sm, 8px);
  border: 1px solid var(--fd-border-chip, #dbe4f2);
  border-radius: var(--fd-radius-lg, 12px);
  padding: var(--fd-space-md, 12px);
  background: linear-gradient(180deg, var(--fd-bg-card, #fff) 0%, var(--fd-bg-panel, #f8fbff) 100%);
  cursor: pointer;
  text-align: left;
  font-size: var(--fd-font-md, 13px);
  color: var(--fd-text-title, #1e293b);
  transition:
    border-color var(--fd-transition-normal, 0.18s ease),
    transform var(--fd-transition-normal, 0.18s ease),
    box-shadow var(--fd-transition-normal, 0.18s ease);
}

.designer-ai-panel__recommended-btn:hover:not(:disabled) {
  border-color: var(--fd-border-chip-hover, #9ab7ff);
  transform: translateY(-1px);
  box-shadow: var(--fd-shadow-md, 0 4px 12px rgb(91 124 242 / 12%));
}

.designer-ai-panel__recommended-icon {
  font-size: 14px;
}

.designer-ai-panel__generating {
  display: flex;
  align-items: center;
  justify-content: center;
  min-height: 280px;
  padding: 20px 0;
}

.designer-ai-panel__generating-card {
  width: 100%;
  max-width: 340px;
  padding: 22px 20px;
  border-radius: 16px;
  border: 1px solid rgba(226, 232, 240, 0.9);
  background: #fff;
  box-shadow: 0 8px 24px rgba(15, 23, 42, 0.06);
  text-align: center;
}

.designer-ai-panel__generating-pulse {
  display: flex;
  justify-content: center;
  gap: 6px;
  margin-bottom: 14px;
}

.designer-ai-panel__generating-pulse span {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  background: #93c5fd;
  animation: designer-ai-pulse 1.2s ease-in-out infinite;
}

.designer-ai-panel__generating-pulse span:nth-child(2) {
  animation-delay: 0.15s;
}

.designer-ai-panel__generating-pulse span:nth-child(3) {
  animation-delay: 0.3s;
}

.designer-ai-panel__generating-active {
  margin: 0 0 14px;
  font-size: 13px;
  color: #2563eb;
  min-height: 20px;
}

.designer-ai-panel__typing-cursor {
  display: inline-block;
  margin-left: 2px;
  animation: designer-ai-blink 1s step-end infinite;
}

.designer-ai-panel__generating-title {
  margin: 0 0 14px;
  font-size: 15px;
  font-weight: 600;
  color: #1e293b;
}

.designer-ai-panel__generating-steps {
  margin: 0;
  padding: 0;
  list-style: none;
  text-align: left;
}

.designer-ai-panel__generating-step {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 7px 0;
  font-size: 12px;
  color: #94a3b8;
}

.designer-ai-panel__generating-step--active {
  color: #2563eb;
  font-weight: 600;
}

.designer-ai-panel__generating-step--done {
  color: #16a34a;
}

.designer-ai-panel__generating-step-icon {
  width: 16px;
  text-align: center;
  flex-shrink: 0;
}

.designer-ai-panel__stats-bar {
  padding: 12px 14px;
  border-radius: 12px;
  border: 1px solid #dbeafe;
  background: linear-gradient(180deg, #f8fbff 0%, #eef4ff 100%);
}

.designer-ai-panel__workspace {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.designer-ai-panel__status-strip {
  display: flex;
  align-items: flex-start;
  gap: 10px;
  padding: 10px 12px;
  border-radius: 12px;
  border: 1px solid rgba(226, 232, 240, 0.9);
  background: #f8fafc;
}

.designer-ai-panel__status-strip-icon {
  width: 22px;
  height: 22px;
  border-radius: 50%;
  background: #dcfce7;
  color: #16a34a;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  font-size: 12px;
  flex-shrink: 0;
}

.designer-ai-panel__status-strip-title {
  margin: 0;
  font-size: 13px;
  font-weight: 600;
  color: #1e293b;
}

.designer-ai-panel__status-strip-desc {
  margin: 4px 0 0;
  font-size: 12px;
  line-height: 1.5;
  color: #64748b;
}

.designer-ai-panel__chat-zone {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.designer-ai-panel__summary-card {
  display: flex;
  align-items: flex-start;
  gap: 10px;
  padding: 12px 14px;
  border-radius: 12px;
  border: 1px solid #bbf7d0;
  background: #f0fdf4;
}

.designer-ai-panel__summary-icon {
  width: 22px;
  height: 22px;
  border-radius: 50%;
  background: #dcfce7;
  color: #16a34a;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  font-size: 12px;
  flex-shrink: 0;
}

.designer-ai-panel__summary-title {
  margin: 0;
  font-size: 13px;
  font-weight: 600;
  color: #166534;
}

.designer-ai-panel__summary-desc {
  margin: 4px 0 0;
  font-size: 12px;
  line-height: 1.6;
  color: #15803d;
}

.designer-ai-panel__fields-zone {
  padding: 12px;
  border-radius: 12px;
  border: 1px solid rgba(226, 232, 240, 0.95);
  background: #f8fafc;
}

.designer-ai-panel__fields-title {
  margin: 0 0 10px;
  font-size: 13px;
  font-weight: 600;
  color: #334155;
}

.designer-ai-panel__field-chips {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.designer-ai-panel__field-chip {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  padding: 8px 10px;
  background: #fff;
  cursor: pointer;
  transition:
    border-color 0.18s ease,
    box-shadow 0.18s ease,
    transform 0.18s ease;
}

.designer-ai-panel__field-chip:hover {
  border-color: #93c5fd;
  box-shadow: 0 4px 12px rgba(91, 124, 242, 0.1);
  transform: translateY(-1px);
}

.designer-ai-panel__field-chip--active {
  border-color: #5b7cf2;
  box-shadow: 0 0 0 2px rgba(91, 124, 242, 0.15);
}

.designer-ai-panel__field-chip-label {
  font-size: 12px;
  color: #334155;
}

.designer-ai-panel__field-chip-type {
  font-size: 11px;
  color: #3b5ccc;
  background: #eef2ff;
  border: 1px solid #d9e1ff;
  border-radius: 999px;
  padding: 2px 8px;
}

.designer-ai-panel__action-bar {
  display: flex;
  flex-wrap: nowrap;
  align-items: center;
  gap: 8px;
  padding-top: 4px;
}

.designer-ai-panel__stats-title {
  margin: 0;
  font-size: 13px;
  font-weight: 600;
  color: #1e293b;
}

.designer-ai-panel__stats-desc {
  margin: 6px 0 0;
  font-size: 12px;
  line-height: 1.6;
  color: #64748b;
}

.designer-ai-panel__message-row {
  display: flex;
  align-items: flex-start;
  gap: 8px;
}

.designer-ai-panel__message-row--enter {
  animation: designer-ai-message-enter 0.22s ease-out;
}

@keyframes designer-ai-message-enter {
  from {
    opacity: 0;
    transform: translateY(6px);
  }
  to {
    opacity: 1;
    transform: translateY(0);
  }
}

.designer-ai-panel__message-row--user {
  justify-content: flex-end;
}

.designer-ai-panel__message-row--ai {
  justify-content: flex-start;
}

.designer-ai-panel__avatar {
  width: 28px;
  height: 28px;
  border-radius: 50%;
  background: linear-gradient(135deg, #5b7cf2, #818cf8);
  color: #fff;
  font-size: 11px;
  font-weight: 700;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}

.designer-ai-panel__bubble-text {
  margin: 0;
  white-space: pre-wrap;
  font-family: inherit;
  font-size: inherit;
  line-height: inherit;
}

.designer-ai-panel__error-card,
.designer-ai-panel__result-card {
  margin-top: 4px;
}

.designer-ai-panel__error-card {
  padding: 12px 14px;
  border-radius: 12px;
  border: 1px solid #fecdd3;
  background: #fff1f2;
}

.designer-ai-panel__error-title {
  margin: 0;
  font-size: 13px;
  font-weight: 600;
  color: #be123c;
}

.designer-ai-panel__error-desc {
  margin: 6px 0 12px;
  font-size: 12px;
  color: #9f1239;
}

@keyframes designer-ai-pulse {
  0%,
  80%,
  100% {
    opacity: 0.35;
    transform: scale(0.85);
  }
  40% {
    opacity: 1;
    transform: scale(1);
  }
}

@keyframes designer-ai-blink {
  50% {
    opacity: 0;
  }
}

.designer-ai-panel__label-row {
  display: flex;
  justify-content: space-between;
  align-items: center;
}

.designer-ai-panel__label {
  margin: 0;
  font-size: var(--fd-font-lg, 14px);
  color: var(--fd-text-title, #101828);
  font-weight: 600;
}

.designer-ai-panel__switch-btn {
  border: none;
  background: transparent;
  color: var(--fd-text-sub, #667085);
  font-size: var(--fd-font-sm, 12px);
  cursor: pointer;
  transition: color var(--fd-transition-fast, 0.16s ease);
}

.designer-ai-panel__switch-btn:hover:not(:disabled) {
  color: var(--fd-primary);
}

.designer-ai-panel__example-grid {
  margin-top: 10px;
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 10px;
}

.designer-ai-panel__example-btn {
  border: 1px solid var(--fd-border-chip, #dbe4f2);
  border-radius: var(--fd-radius-lg, 12px);
  padding: var(--fd-space-md, 12px);
  background: var(--fd-bg-card, #fff);
  cursor: pointer;
  text-align: left;
  font-size: var(--fd-font-md, 13px);
  line-height: 1.5;
  color: var(--fd-text-title, #101828);
  min-height: 76px;
  transition:
    border-color var(--fd-transition-normal, 0.18s ease),
    transform var(--fd-transition-normal, 0.18s ease),
    box-shadow var(--fd-transition-normal, 0.18s ease);
}

.designer-ai-panel__example-btn:hover:not(:disabled) {
  border-color: var(--fd-border-chip-hover, #9ab7ff);
  transform: translateY(-1px);
  box-shadow: var(--fd-shadow-md, 0 4px 12px rgb(91 124 242 / 12%));
}

.designer-ai-panel__example-btn:disabled,
.designer-ai-panel__recommended-btn:disabled,
.designer-ai-panel__switch-btn:disabled,
.designer-ai-panel__primary-btn:disabled,
.designer-ai-panel__secondary-btn:disabled {
  opacity: 0.55;
  cursor: not-allowed;
}

.designer-ai-panel__textarea {
  width: 100%;
  resize: none;
  border: none;
  background: transparent;
  outline: none;
  color: #344054;
  font-size: 14px;
  line-height: 1.5;
  padding: 6px 52px 6px 6px;
}

.designer-ai-panel__status {
  padding: 8px 10px;
  border-radius: 8px;
  background: #eaf3ff;
  color: #225ea8;
  font-size: 12px;
  margin-top: 10px;
}

.designer-ai-panel__status--loading {
  margin-top: 0;
}

.designer-ai-panel__chat {
  display: flex;
  flex-direction: column;
  gap: 10px;
  margin-top: 10px;
  /* max-height: 320px; */
  overflow-y: auto;
  padding-right: 4px;
}

.designer-ai-panel__bubble {
  max-width: 100%;
  border-radius: 12px;
  padding: 10px 12px;
  font-size: 12px;
  line-height: 1.5;
}

.designer-ai-panel__bubble--user {
  align-self: flex-end;
  background: #e9efff;
  border: 1px solid #cdd9ff;
  color: #1f3b8a;
  max-width: 88%;
}

.designer-ai-panel__bubble--ai-card {
  align-self: flex-start;
  background: #fff;
  border: 1px solid rgba(226, 232, 240, 0.95);
  box-shadow: 0 2px 8px rgba(15, 23, 42, 0.04);
  max-width: calc(100% - 36px);
}

.designer-ai-panel__bubble-text {
  margin: 0;
  white-space: pre-wrap;
  font-family: inherit;
  font-size: 13px;
  line-height: 1.7;
}

.designer-ai-panel__bubble--loading {
  background: #f3f6ff;
  border-color: #dbeafe;
  color: #334155;
  padding: 14px 16px;
}

.designer-ai-panel__loading-card {
  display: flex;
  flex-direction: column;
  gap: 12px;
  min-width: 200px;
  max-width: 100%;
  box-sizing: border-box;
}

.designer-ai-panel__loading-title {
  margin: 0;
  font-size: 13px;
  font-weight: 600;
  line-height: 1.5;
  color: #334155;
}

.designer-ai-panel__loading-list {
  margin: 0;
  padding: 0;
  list-style: none;
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.designer-ai-panel__loading-list-item {
  position: relative;
  padding-left: 14px;
  font-size: 12px;
  line-height: 1.5;
  color: #94a3b8;
  opacity: 0.45;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  transition:
    opacity 0.24s ease,
    color 0.24s ease;
}

.designer-ai-panel__loading-list-item::before {
  content: '';
  position: absolute;
  left: 0;
  top: 0.55em;
  width: 5px;
  height: 5px;
  border-radius: 50%;
  background: #cbd5e1;
  transform: translateY(-50%);
  transition: background 0.24s ease;
}

.designer-ai-panel__loading-list-item.is-visible {
  opacity: 1;
  color: #64748b;
}

.designer-ai-panel__loading-list-item.is-visible::before {
  background: #94a3b8;
}

.designer-ai-panel__loading-list-item.is-current {
  color: #475569;
  font-weight: 500;
}

.designer-ai-panel__loading-list-item.is-current::before {
  background: #5b7cf2;
}

.designer-ai-panel__loading-progress {
  padding-top: 12px;
  border-top: 1px solid #e8edf5;
}

.designer-ai-panel__loading-progress-meta {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 8px;
  font-size: 12px;
  color: #64748b;
}

.designer-ai-panel__loading-progress-track {
  height: 8px;
  border-radius: 999px;
  background: #e8edf5;
  overflow: hidden;
}

.designer-ai-panel__loading-progress-bar {
  height: 100%;
  border-radius: inherit;
  background: linear-gradient(90deg, #5b7cf2 0%, #6d8cff 100%);
  transition: width 0.32s ease;
}

.designer-ai-panel__debug-meta {
  margin: 0 0 4px;
  font-size: var(--fd-font-xs, 11px);
  line-height: 1.4;
  color: var(--fd-text-hint, #94a3b8);
}

.designer-ai-panel__suggestion-card {
  margin-top: 10px;
  padding: 12px;
  border-radius: 10px;
  border: 1px solid #ddd6fe;
  background: #faf5ff;
}

.designer-ai-panel__suggestion-title {
  margin: 0 0 6px;
  font-size: 13px;
  font-weight: 600;
  color: #5b21b6;
}

.designer-ai-panel__suggestion-summary {
  margin: 0 0 10px;
  font-size: 12px;
  line-height: 1.5;
  color: #6d28d9;
}

.designer-ai-panel__suggestion-item + .designer-ai-panel__suggestion-item {
  margin-top: 10px;
  padding-top: 10px;
  border-top: 1px dashed rgba(139, 92, 246, 0.25);
}

.designer-ai-panel__suggestion-field {
  margin: 0 0 4px;
  font-size: 12px;
  font-weight: 600;
  color: #4c1d95;
}

.designer-ai-panel__suggestion-change {
  margin: 0;
  font-size: 12px;
  line-height: 1.6;
  color: #5b21b6;
}

.designer-ai-panel__suggestion-change + .designer-ai-panel__suggestion-change {
  margin-top: 2px;
}

.designer-ai-panel__suggestion-token {
  margin: 10px 0 0;
  font-size: 12px;
  line-height: 1.4;
  opacity: 0.7;
  color: #6d28d9;
}

.designer-ai-panel__suggestion-actions {
  display: flex;
  gap: 8px;
  margin-top: 12px;
}

.designer-ai-panel__suggestion-status {
  margin: 10px 0 0;
  font-size: 12px;
  font-weight: 600;
  line-height: 1.4;
}

.designer-ai-panel__suggestion-status--applied {
  color: #15803d;
}

.designer-ai-panel__suggestion-status--cancelled {
  color: #64748b;
}

.designer-ai-panel__debug-wrap {
  margin-top: 6px;
}

.designer-ai-panel__debug-toggle {
  margin: 0;
  padding: 0;
  border: none;
  background: transparent;
  font-size: var(--fd-font-xs, 11px);
  line-height: 1.4;
  color: var(--fd-text-hint, #94a3b8);
  cursor: pointer;
  transition: color var(--fd-transition-fast, 0.16s ease);
}

.designer-ai-panel__debug-toggle:hover {
  color: var(--fd-text-muted, #64748b);
}

.designer-ai-panel__debug-panel {
  margin-top: var(--fd-space-xs, 6px);
  padding: var(--fd-space-xs, 6px) var(--fd-space-sm, 8px);
  border-radius: var(--fd-radius-xs, 6px);
  background: var(--fd-bg-soft, #f8fafc);
  border: 1px solid var(--fd-border, #eef2f6);
}

.designer-ai-panel__debug-line {
  font-size: var(--fd-font-xs, 11px);
  line-height: 1.5;
  color: var(--fd-text-hint, #94a3b8);
}

.designer-ai-panel__debug-line + .designer-ai-panel__debug-line {
  margin-top: 2px;
}

.designer-ai-panel__debug-label {
  color: var(--fd-text-hint, #94a3b8);
}

.designer-ai-panel__debug-label::after {
  content: ': ';
}

.designer-ai-panel__debug-value {
  color: var(--fd-text-muted, #64748b);
}

.designer-ai-panel__bubble-warnings {
  margin: 6px 0 0;
  font-size: 11px;
  line-height: 1.5;
  color: #94a3b8;
  white-space: pre-wrap;
}

.designer-ai-panel__bubble--error {
  background: #fff1f2;
  border-color: #fecdd3;
  color: #be123c;
}

.designer-ai-panel__bubble--fallback {
  background: #fff7ed;
  border-color: #fed7aa;
  color: #c2410c;
}

.designer-ai-panel__bubble--success {
  background: #ecfdf3;
  border-color: #bbf7d0;
  color: #157347;
}

.designer-ai-panel__success {
  padding: 8px 10px;
  border-radius: 8px;
  background: #ecfdf3;
  color: #157347;
  font-size: 12px;
  margin-top: 10px;
}

.designer-ai-panel__success p {
  margin: 0 0 8px;
}

.designer-ai-panel__error {
  padding: 8px 10px;
  border-radius: 8px;
  background: #fff1f2;
  color: #d03050;
  font-size: 12px;
  margin-top: 10px;
}

.designer-ai-panel__fallback {
  padding: 8px 10px;
  border-radius: 8px;
  background: #fff7ed;
  color: #c2410c;
  font-size: 12px;
  margin-top: 10px;
}

.designer-ai-panel__result {
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  background: #fff;
  overflow: hidden;
  margin-top: 10px;
}

.designer-ai-panel__field-list {
  margin: 0;
  padding: 10px 12px;
  list-style: none;
}

.designer-ai-panel__field-item {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 8px;
  padding: 8px 0;
  border-bottom: 1px dashed #e2e8f0;
  font-size: 12px;
}

.designer-ai-panel__field-item:last-child {
  border-bottom: none;
}

.designer-ai-panel__field-name {
  color: #334155;
}

.designer-ai-panel__field-type {
  color: #3b5ccc;
  background: #eef2ff;
  border: 1px solid #d9e1ff;
  border-radius: 999px;
  font-size: 11px;
  padding: 2px 8px;
}

.designer-ai-panel__actions {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.designer-ai-panel__primary-btn {
  border: 1px solid #dbe3f0;
  border-radius: 8px;
  padding: 6px 10px;
  background: #5b7cf2;
  border-color: #5b7cf2;
  color: #fff;
  cursor: pointer;
  text-align: center;
  font-size: 12px;
}

.designer-ai-panel__secondary-btn {
  border: 1px solid #dbe3f0;
  border-radius: 8px;
  padding: 6px 10px;
  background: #fff;
  color: #475569;
  cursor: pointer;
  text-align: center;
  font-size: 12px;
}

.designer-ai-panel__danger-btn {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  border: 1px solid #fecaca;
  border-radius: 8px;
  padding: 6px 10px;
  background: #fff1f2;
  color: #be123c;
  cursor: pointer;
  text-align: center;
  font-size: 12px;
}

.designer-ai-panel__btn-icon {
  width: 14px;
  height: 14px;
}

.designer-ai-panel__input-wrap {
  margin: auto 0 0;
  border-top: 1px solid #e5ebf5;
  box-shadow: 0 -2px 8px rgba(15, 23, 42, 0.04);
  background: #fff;
  padding: 10px 12px 12px;
}

.designer-ai-panel__input-toolbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 8px;
  gap: 8px;
}

.designer-ai-panel__input-hint {
  font-size: 11px;
  color: #94a3b8;
}

.designer-ai-panel__clear-chat-btn {
  border: none;
  background: transparent;
  padding: 0;
  font-size: 11px;
  color: #94a3b8;
  cursor: pointer;
}

.designer-ai-panel__clear-chat-btn:hover:not(:disabled) {
  color: #64748b;
}

.designer-ai-panel__clear-chat-btn:disabled {
  opacity: 0.45;
  cursor: not-allowed;
}

.designer-ai-panel__input-wrap-inner {
  position: relative;
  border-radius: 18px;
  border: 1px solid #d0d5dd;
  background: #fff;
  padding: 10px 48px 10px 12px;
}

.designer-ai-panel__send-btn {
  position: absolute;
  right: 8px;
  bottom: 8px;
  width: 34px;
  height: 34px;
  border: none;
  border-radius: 50%;
  background: #5b7cf2;
  color: #fff;
  font-size: 14px;
  cursor: pointer;
  display: inline-flex;
  align-items: center;
  justify-content: center;
}

.designer-ai-panel__send-btn.is-loading {
  background: #93a8f8;
  cursor: wait;
}

.designer-ai-panel__send-btn:disabled {
  opacity: 0.45;
  cursor: not-allowed;
}

.designer-ai-panel__send-spinner {
  width: 16px;
  height: 16px;
  border: 2px solid rgba(255, 255, 255, 0.35);
  border-top-color: #fff;
  border-radius: 50%;
  animation: designer-ai-send-spin 0.8s linear infinite;
}

@keyframes designer-ai-send-spin {
  to {
    transform: rotate(360deg);
  }
}
</style>
