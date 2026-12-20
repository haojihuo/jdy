<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, toRef, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ElInput, ElMessage, ElMessageBox } from 'element-plus';
import { saveFormDefinition } from '@/service/api/form-designer';
import { renameSystemColumn } from '@/service/api/system-column';
import { extractSystemAppErrorMessage, isSystemAppAuthError } from '@/service/api/system-app';
import {
  formulaCycleMessage,
  formulaReferenceMessage,
} from '@/views/form-designer/utils/field-dependencies';
import FormulaSettingsDialog from '@/features/formula-editor/components/formula-settings-dialog.vue';
import { useFormulaEditor } from '@/features/formula-editor/composables/use-formula-editor';
import Jdy2DesktopOnly from '@/components/jdy2-ui/jdy2-desktop-only.vue'; // jdy2-audit: Z-174 import
import DesignerEmptyState from './components/designer-empty-state.vue';
import { extractDesignerApiErrorMessage } from './services/designer-api';
import { useCubeAiEntry } from '@/jdy2/cube-ai/ui'; // jdy2-cube-ai: designer import
import DesignerHeader from './components/designer-header.vue';
import { provideJdy2RulesScope } from './jdy2-rules/scope'; // jdy2-z2: rules scope import
import DesignerCanvasShell from './components/designer-canvas-shell.vue';
import DesignerRightPanelShell from './components/designer-right-panel-shell.vue';
import DesignerAiPanel from './components/designer-ai-panel.vue';
import PreviewDrawer from './modules/preview/preview-drawer.vue';
import PaletteSection from './modules/palette/palette-section.vue';
import { PALETTE_GROUPS, filterPaletteGroups } from './modules/palette/palette-config';
import { cloneFromPaletteItem } from './modules/canvas/palette-clone';
import { FIELD_SPAN_OPTIONS, type FormSchema } from './types/schema';
import { useDesignerState } from './composables/use-designer-state';
import { fieldTypeSupportsFormula } from './modules/properties/property-registry';
import { useDesignerLifecycle } from './composables/use-designer-lifecycle';
import { createColumnRenameGate, designerHeaderSaving } from './composables/designer-save-gate';
import { useAiWorkspaceBridge } from './composables/use-ai-workspace-bridge';
import { clearAiSessionId } from './composables/use-ai-session-id';
import { applyRootFieldLayout } from './modules/runtime/utils/grid-span';
import { sanitizeChoiceCustomDefaultsInFields } from './utils/default-value-utils';
import {
  findDuplicateChoiceOptions,
  findInvalidChoiceOptions,
  findInvalidMemberDepartmentScope,
  findInvalidTabNames,
} from './utils/validate-designer-options';
import { findOverlongTextDefault } from './utils/text-length-validation';
import {
  FIELD_TITLE_MAX_LENGTH,
  findDuplicateFieldTitle,
  findEmptyFieldTitle,
  findOverlongFieldTitle,
} from './utils/field-title-validation';

defineOptions({ name: 'FormDesignerPage' });

const props = withDefaults(
  defineProps<{
    mode?: 'create' | 'edit';
    formId?: string;
    formName?: string;
    /** 当前系统卡片 id → 保存时 body.system_id（与 Cube «系统» 选中项一致） */
    parentId?: string;
    /** 当前左侧树栏目 id → body.column_id */
    formsColumnId?: number;
    /** 覆盖 `VITE_FORMS_COMPANY_ID` */
    formsCompanyId?: number;
    /** CUBE 内嵌时：预览抽屉与栏目页一致，去掉字段块外壳线框与留白 */
    previewRuntimeBare?: boolean;
  }>(),
  {
    mode: 'create',
    formId: '',
    formName: '',
    parentId: '',
    formsColumnId: undefined,
    formsCompanyId: undefined,
    previewRuntimeBare: false,
  },
);

const emit = defineEmits<{
  back: [];
  saved: [];
  'update:formName': [value: string, version?: number];
}>();

const route = useRoute();
const router = useRouter();

const {
  state,
  selectedWidgetId,
  selectedField,
  isInsideSubform,
  schemaSnapshot,
  fullSchemaText,
  hasUnsavedChanges,
  captureSavedSchema,
  resetDesignerState,
  applyFormSchema,
  appendFromPalette,
  onRootCanvasAdd,
  removeWidget,
  copyWidget,
  findFieldById,
  createFieldAfter,
  getFormulaColumnSources,
  getFormulaSourceFields,
  updateField,
} = useDesignerState();

const editingName = ref(false);
const nameDraft = ref(props.formName);
const renamingTitle = ref(false);
const nameInputRef = ref<{ focus: () => void } | null>(null);
const rightPanelActiveTab = ref<'component' | 'form'>('component');
const leftPanelTab = ref<'palette' | 'ai'>('palette');
const { on: cubeAiOn } = useCubeAiEntry(); // jdy2-cube-ai: hide old ai
const {
  registerFocusAiPanelHandler,
  unregisterFocusAiPanelHandler,
  registerFocusComponentPanelHandler,
  unregisterFocusComponentPanelHandler,
} = useAiWorkspaceBridge();
const previewVisible = ref(false);
const fullSchemaDialogVisible = ref(false);
const fullSchemaDraft = ref('');
const saving = ref(false);
const paletteSearchKeyword = ref('');
const filteredPaletteGroups = computed(() =>
  filterPaletteGroups(PALETTE_GROUPS, paletteSearchKeyword.value),
);
const paletteSearchHasNoResults = computed(
  () => paletteSearchKeyword.value.trim().length > 0 && filteredPaletteGroups.value.length === 0,
);

const layoutCols = computed(() => {
  const m = String(state.formSchema.layoutMode || '');
  if (m === 'single') return 1;
  if (m === 'double') return 2;
  if (m === 'quad' || m === 'four' || m === '4') return 4;
  return 3;
});

function applyRootFieldSpanByLayoutMode(mode: string): void {
  state.fields.forEach((field) => applyRootFieldLayout(field, mode));
}

const isEditMode = computed(() => props.mode === 'edit');
const {
  formulaOperatorTokens,
  formulaDialogVisible,
  formulaTextDraft,
  formulaFieldSearch,
  formulaSourceSearch,
  formulaSelectedFunction,
  formulaSourcePickerOpen,
  formulaTargetField,
  formulaLineCount,
  formulaHighlightHtml,
  formulaActiveSource,
  visibleFormulaSources,
  formulaFieldCandidates,
  formulaFunctionGroups,
  formulaActiveFunction,
  setFormulaTextareaRef,
  setFormulaMirrorRef,
  captureFormulaCaretBeforePanelInteract,
  syncFormulaMirrorScroll,
  onFormulaTextareaKeydown,
  onFormulaBeforeInput,
  updateFormulaSavedSelection,
  onFormulaTextareaFocus,
  onFormulaTextareaBlur,
  clearFormula,
  insertFormulaToken,
  toggleFormulaSourcePicker,
  chooseFormulaSource,
  insertFormulaFieldRef,
  toggleFormulaGroup,
  formulaFnTypeLabel,
  insertFormulaFunction,
  applyFormulaEditor,
  cancelFormulaEditor,
  open: openFormulaDialog,
  onFormulaGlobalClick,
} = useFormulaEditor({
  supportsFormula: (type) => fieldTypeSupportsFormula(String(type ?? '')),
  fieldRefFormat: 'brace',
  validateFormula: (payload) => {
    const message = formulaCycleMessage(state.fields, {
      id: payload.targetFieldId,
      text: payload.formulaText,
    });
    if (message) ElMessage.warning(message);
    return !message;
  },
  onApply: (payload) => {
    const f = findFieldById(payload.targetFieldId, state.fields);
    if (!f) return;
    f.specialSettings.formulaText = payload.formulaText;
    f.specialSettings.formulaMode = payload.formulaMode;
  },
});

function openFormulaEditor(): void {
  const f = selectedField.value;
  if (!f || !fieldTypeSupportsFormula(f.type)) return;
  openFormulaDialog({
    target: { id: f.id, label: f.label, type: f.type },
    initialFormulaText: String(f.specialSettings.formulaText ?? ''),
    initialFormulaMode: String(f.specialSettings.formulaMode ?? 'auto'),
    getColumnSources: () => getFormulaColumnSources(f.id),
    getFieldsForSource: (sourceId, targetId) => getFormulaSourceFields(sourceId, targetId),
  });
}

const formsSystemId = computed(() => {
  const parsed = Number(props.parentId);
  return Number.isFinite(parsed) && parsed > 0 ? Math.trunc(parsed) : undefined;
});
provideJdy2RulesScope({ systemId: formsSystemId, columnId: toRef(props, 'formsColumnId'), dirty: hasUnsavedChanges }); // jdy2-z2: rules scope provide

const { confirmLeaveIfDirty } = useDesignerLifecycle({
  formId: toRef(props, 'formId'),
  formName: toRef(props, 'formName'),
  systemId: formsSystemId,
  columnId: toRef(props, 'formsColumnId'),
  selectedWidgetId,
  editingName,
  nameDraft,
  hasUnsavedChanges,
  setSchemaTitle: (title) => {
    state.formSchema.title = title;
  },
  resetDesignerState,
  applyFormSchema,
  captureSavedSchema,
  setStateSelectedFieldId: (id) => {
    state.selectedFieldId = id;
  },
  onFormulaGlobalClick,
  onLoadError: (message) => {
    ElMessage.error(message);
  },
});

onUnmounted(() => {
  unregisterFocusAiPanelHandler();
  unregisterFocusComponentPanelHandler();
  window.removeEventListener('beforeunload', clearAiSessionId);
  window.removeEventListener('pagehide', clearAiSessionId);
});

onMounted(() => {
  registerFocusAiPanelHandler(() => {
    leftPanelTab.value = 'ai';
  });
  registerFocusComponentPanelHandler(() => {
    rightPanelActiveTab.value = 'component';
  });
  window.addEventListener('beforeunload', clearAiSessionId);
  window.addEventListener('pagehide', clearAiSessionId);
});

watch(selectedWidgetId, (id) => {
  if (id) rightPanelActiveTab.value = 'component';
});

watch(
  () => state.formSchema.layoutMode,
  (mode) => {
    applyRootFieldSpanByLayoutMode(String(mode || 'triple'));
  },
);

/** 独立路由 `/form-designer` 无父级监听 `back`，需配合浏览器历史返回 */
function exitDesignerStandaloneRoute(): void {
  if (route.name === 'form-designer') {
    router.back();
  }
}

function exitDesignerAfterSave(): void {
  emit('saved');
  emit('back');
  exitDesignerStandaloneRoute();
}

async function onBack(): Promise<void> {
  const ok = await confirmLeaveIfDirty();
  if (!ok) return;
  emit('back');
  exitDesignerStandaloneRoute();
}

function startRenameTitle(): void {
  nameDraft.value = props.formName || state.formSchema.title || '';
  editingName.value = true;
  nextTick(() => nameInputRef.value?.focus?.());
}

const renameGate = createColumnRenameGate({
  savedName: () => props.formName || '',
  setRenaming: (active) => {
    renamingTitle.value = active;
  },
  async rename(name) {
    const columnId = props.formsColumnId;
    const parsedSystemId = Number(props.parentId);
    if (typeof columnId !== 'number' || columnId <= 0) {
      ElMessage.warning('缺少栏目 id，无法保存表单名称');
      throw new Error('missing-column');
    }
    if (!Number.isFinite(parsedSystemId) || parsedSystemId <= 0) {
      ElMessage.warning('缺少系统 id，无法保存表单名称');
      throw new Error('missing-system');
    }
    try {
      const updated = await renameSystemColumn(
        Math.trunc(columnId),
        { name },
        Math.trunc(parsedSystemId),
      );
      emit('update:formName', updated.name, updated.version);
    } catch (error) {
      if (isSystemAppAuthError(error)) {
        ElMessage.warning('登录已失效，请重新登录');
      } else {
        ElMessage.error(`表单名称保存失败：${extractSystemAppErrorMessage(error)}`);
      }
      throw error;
    }
  },
});

watch(
  () => props.formName,
  (name) => renameGate.noteSavedName(name || ''),
  { immediate: true },
);

function persistColumnName(title: string): Promise<boolean> {
  return renameGate.persist(title);
}

async function commitRenameTitle(): Promise<boolean> {
  if (!editingName.value) return true;
  const trimmed = (nameDraft.value || '').trim();
  if (!trimmed) {
    ElMessage.warning('名称不能为空');
    nameDraft.value = props.formName || state.formSchema.title || '';
    editingName.value = false;
    return true;
  }

  editingName.value = false;
  const prevTitle = (props.formName || state.formSchema.title || '').trim();
  nameDraft.value = trimmed;
  state.formSchema.title = trimmed;

  if (trimmed === prevTitle) return true;

  const ok = await persistColumnName(trimmed);
  if (!ok) {
    state.formSchema.title = prevTitle;
    nameDraft.value = prevTitle;
  }
  return ok;
}

function onTitleKeydown(e: Event | KeyboardEvent): void {
  const ke = e as KeyboardEvent;
  if (ke.key !== 'Escape') return;
  ke.stopPropagation();
  if (!editingName.value) return;
  editingName.value = false;
  nameDraft.value = props.formName || state.formSchema.title || '';
}

async function onFormTitleBlurFromPanel(): Promise<void> {
  if (editingName.value || renamingTitle.value) return;
  const trimmed = (state.formSchema.title || '').trim();
  if (!trimmed) return;
  const prevTitle = (props.formName || '').trim();
  if (trimmed === prevTitle) return;
  const ok = await persistColumnName(trimmed);
  if (!ok) {
    state.formSchema.title = prevTitle;
    nameDraft.value = prevTitle;
  } else {
    nameDraft.value = trimmed;
  }
}

function setNameInputRef(el: unknown): void {
  const candidate = el as { focus?: () => void } | null;
  nameInputRef.value =
    candidate && typeof candidate.focus === 'function' ? { focus: candidate.focus } : null;
}

/** 字段标题非空、同层不重名，选项非空、不重复 */
function findInvalidTitleOrOptions(): { fieldId: string; message: string } | undefined {
  return (
    findEmptyFieldTitle(state.fields) ||
    findDuplicateFieldTitle(state.fields) ||
    findInvalidChoiceOptions(state.fields) ||
    findDuplicateChoiceOptions(state.fields)
  );
}

function onSaveDraft(): Promise<void> {
  return renameGate.run(() => saveDraftOnce());
}

function readSaveTarget(): { systemId: number; columnId: number } | undefined {
  const overlongDefault = findOverlongTextDefault(state.fields);
  if (overlongDefault) {
    state.selectedFieldId = overlongDefault.fieldId;
    rightPanelActiveTab.value = 'component';
    ElMessage.warning(overlongDefault.message);
    return undefined;
  }
  const cycleMessage = formulaCycleMessage(state.fields) || formulaReferenceMessage(state.fields);
  if (cycleMessage) {
    ElMessage.warning(cycleMessage);
    return undefined;
  }
  const invalidTab = findInvalidTabNames(state.fields);
  if (invalidTab) {
    state.selectedFieldId = invalidTab.fieldId;
    rightPanelActiveTab.value = 'component';
    ElMessage.warning(invalidTab.message);
    return undefined;
  }
  const overlongTitle = findOverlongFieldTitle(state.fields);
  if (overlongTitle) {
    state.selectedFieldId = overlongTitle.id;
    rightPanelActiveTab.value = 'component';
    ElMessage.warning(`字段标题最多 ${FIELD_TITLE_MAX_LENGTH} 字，请缩短后再保存。`);
    return undefined;
  }
  const invalidOptions = findInvalidTitleOrOptions();
  if (invalidOptions) {
    state.selectedFieldId = invalidOptions.fieldId;
    rightPanelActiveTab.value = 'component';
    ElMessage.warning(invalidOptions.message);
    return undefined;
  }
  const invalidMemberScope = findInvalidMemberDepartmentScope(state.fields);
  if (invalidMemberScope) {
    state.selectedFieldId = invalidMemberScope.fieldId;
    selectedWidgetId.value = invalidMemberScope.fieldId;
    rightPanelActiveTab.value = 'component';
    ElMessage.warning(invalidMemberScope.message);
    return undefined;
  }
  if (!props.formId) {
    ElMessage.warning('缺少表单ID，暂不能保存');
    return undefined;
  }
  const parsedSystemId = Number(props.parentId);
  const columnId = props.formsColumnId;
  if (!Number.isFinite(parsedSystemId) || parsedSystemId <= 0) {
    ElMessage.error('缺少系统 id（system_id）：请先通过 Cube 选中系统卡片后再保存');
    return undefined;
  }
  if (typeof columnId !== 'number' || columnId <= 0) {
    ElMessage.error('缺少栏目 id（column_id）：请从左侧栏目树选中表单节点后再保存');
    return undefined;
  }
  return { systemId: Math.trunc(parsedSystemId), columnId: Math.trunc(columnId) };
}

async function saveDraftOnce(): Promise<void> {
  const target = readSaveTarget();
  if (!target) return;
  // 默认值面板只过滤显示。这里写回配置，避免未改默认值就保存时把失效项持久化。
  sanitizeChoiceCustomDefaultsInFields(state.fields);
  try {
    saving.value = true;
    if (editingName.value) {
      const headerRenamed = await commitRenameTitle();
      if (!headerRenamed) return;
    }
    const renamed = await persistColumnName((state.formSchema.title || '').trim());
    if (!renamed) return;
    const schema = schemaSnapshot.value;
    const payload = {
      schema,
      form_key: props.formId,
      system_id: target.systemId,
      column_id: target.columnId,
    };
    const saved = await saveFormDefinition(
      payload,
      props.formsCompanyId ? { ctx: { companyId: props.formsCompanyId } } : undefined,
    );

    captureSavedSchema();
    if (saved.push_task_stop?.warning) {
      await ElMessageBox.alert(
        `表单已保存，但${saved.push_task_stop.warning}。请在「消息推送设置」中核对关联任务状态。`,
        '关联推送任务需处理',
        { type: 'warning', confirmButtonText: '我知道了' },
      ).catch(() => undefined);
    } else {
      ElMessage.success('已保存到服务端');
    }
    exitDesignerAfterSave();
  } catch (error) {
    if (isSystemAppAuthError(error)) {
      ElMessage.warning('登录已失效，请重新登录');
      return;
    }
    ElMessage.error(extractDesignerApiErrorMessage(error));
  } finally {
    saving.value = false;
  }
}

async function confirmClearCanvas(): Promise<void> {
  try {
    await ElMessageBox.confirm('将删除画板上的所有字段，AI 对话记录不受影响。', '清空画布？', {
      type: 'warning',
      confirmButtonText: '清空画布',
      cancelButtonText: '取消',
    });
    state.fields = [];
    selectedWidgetId.value = '';
    state.selectedFieldId = null;
  } catch {
    // user cancelled; keep canvas unchanged
  }
}

async function copyFullSchema(): Promise<void> {
  try {
    await navigator.clipboard.writeText(fullSchemaText.value);
    ElMessage.success('完整 Schema 已复制');
  } catch {
    ElMessage.error('复制失败');
  }
}

function openFullSchemaDialog(): void {
  fullSchemaDraft.value = fullSchemaText.value;
  fullSchemaDialogVisible.value = true;
}

function normalizeImportedSchema(payload: unknown): FormSchema | null {
  if (!payload || typeof payload !== 'object') return null;
  const record = payload as Record<string, unknown>;
  if (!record.formSchema || !Array.isArray(record.fieldSchema)) return null;

  const runtimeStateCandidate = record.runtimeState;
  const runtimeState =
    runtimeStateCandidate && typeof runtimeStateCandidate === 'object'
      ? (runtimeStateCandidate as FormSchema['runtimeState'])
      : {
          selectedFieldId: null,
          visibleFieldCount: 0,
        };

  return {
    formSchema: record.formSchema as FormSchema['formSchema'],
    fieldSchema: record.fieldSchema as FormSchema['fieldSchema'],
    runtimeState,
  };
}

function resetFullSchemaDraft(): void {
  fullSchemaDraft.value = fullSchemaText.value;
}

async function applyFullSchemaChanges(): Promise<void> {
  try {
    const parsed = JSON.parse(fullSchemaDraft.value || '') as unknown;
    const schema = normalizeImportedSchema(parsed);
    if (!schema) {
      ElMessage.error('Schema 结构无效，请确认包含 formSchema 和 fieldSchema');
      return;
    }

    await ElMessageBox.confirm('保存后将覆盖当前画板内容，是否继续？', '应用完整 Schema', {
      type: 'warning',
      confirmButtonText: '确认应用',
      cancelButtonText: '取消',
    });

    applyFormSchema(schema);
    sanitizeChoiceCustomDefaultsInFields(state.fields);
    selectedWidgetId.value = '';
    state.selectedFieldId = null;
    rightPanelActiveTab.value = 'component';
    formulaDialogVisible.value = false;
    fullSchemaDialogVisible.value = false;
    ElMessage.success('Schema 已应用到画板');
  } catch (error) {
    if (error instanceof SyntaxError) {
      ElMessage.error('JSON 解析失败，请检查格式');
      return;
    }
    ElMessage.info('已取消应用');
  }
}
</script>

<template>
  <div
    class="form-designer h-full min-h-0 w-full flex flex-col flex-1 overflow-hidden bg-[var(--el-bg-color)]"
    :data-ai-designer="props.formsColumnId"
  >
    <!-- jdy2-audit: Z-174 form designer template -->
    <Jdy2DesktopOnly name="表单设计器" />
    <DesignerHeader
      :title="state.formSchema.title || props.formName || ''"
      :editing-name="editingName"
      :name-draft="nameDraft"
      :set-name-input-ref="setNameInputRef"
      :has-unsaved-changes="hasUnsavedChanges"
      :saving="designerHeaderSaving({ saving, renamingTitle })"
      :is-edit-mode="isEditMode"
      @back="onBack"
      @update:name-draft="nameDraft = $event"
      @start-rename="startRenameTitle"
      @commit-rename="commitRenameTitle"
      @title-keydown="onTitleKeydown"
      @show-full-schema="openFullSchemaDialog"
      @show-preview="previewVisible = true"
      @clear-canvas="confirmClearCanvas"
      @save-draft="onSaveDraft"
    />

    <div class="form-designer__body min-h-0 flex flex-1 overflow-hidden">
      <aside class="form-designer__left">
        <ElTabs v-model="leftPanelTab" class="left-tabs fd-designer-tabs" stretch>
          <ElTabPane name="palette" label="组件库">
            <p class="form-designer__hint fd-hint-text">拖拽或双击添加到画布</p>
            <ElInput
              v-model="paletteSearchKeyword"
              class="palette-search-input"
              clearable
              placeholder="搜索组件，如：单行文本、子表"
            />
            <div class="palette-scroll-wrap fd-scrollable">
              <DesignerEmptyState
                v-if="paletteSearchHasNoResults"
                compact
                bordered
                icon="search"
                title="未找到匹配组件"
                :description="`没有与「${paletteSearchKeyword.trim()}」相关的组件，请换个关键词试试`"
              />
              <template v-else>
                <PaletteSection
                  v-for="group in filteredPaletteGroups"
                  :key="group.key"
                  :group="group"
                  :clone-item="cloneFromPaletteItem"
                  @add="appendFromPalette"
                />
              </template>
            </div>
          </ElTabPane>
          <ElTabPane v-if="!cubeAiOn" name="ai" label="AI 助手" :lazy="true">
            <div class="form-designer__left-ai-pane">
              <DesignerAiPanel />
            </div>
          </ElTabPane>
        </ElTabs>
      </aside>

      <DesignerCanvasShell
        :fields="state.fields"
        :selected-id="selectedWidgetId"
        :layout-mode="state.formSchema.layoutMode"
        :layout-cols="layoutCols"
        @update:fields="state.fields = $event"
        @update:selected-id="selectedWidgetId = $event"
        @root-canvas-add="onRootCanvasAdd"
        @copy="copyWidget"
        @remove="removeWidget"
      />

      <DesignerRightPanelShell
        :active-tab="rightPanelActiveTab"
        :selected-field="selectedField"
        :is-inside-subform="isInsideSubform"
        :span-options="FIELD_SPAN_OPTIONS"
        :all-fields="state.fields"
        :update-field="updateField"
        :create-field-after="createFieldAfter"
        :form-schema="state.formSchema"
        :designer-system-id="formsSystemId"
        :designer-column-id="props.formsColumnId"
        @update:active-tab="rightPanelActiveTab = $event"
        @open-formula="openFormulaEditor"
        @form-title-blur="onFormTitleBlurFromPanel"
      />
    </div>

    <PreviewDrawer
      v-model="previewVisible"
      :schema="schemaSnapshot"
      :runtime-bare="props.previewRuntimeBare"
    />

    <ElDialog v-model="fullSchemaDialogVisible" title="完整 Schema" width="720px" destroy-on-close>
      <ElInput v-model="fullSchemaDraft" type="textarea" :rows="20" class="text-12px font-mono" />
      <template #footer>
        <ElButton @click="fullSchemaDialogVisible = false">关闭</ElButton>
        <ElButton @click="resetFullSchemaDraft">重置</ElButton>
        <ElButton @click="copyFullSchema">复制当前画板 Schema</ElButton>
        <ElButton type="primary" @click="applyFullSchemaChanges">保存并应用</ElButton>
      </template>
    </ElDialog>

    <FormulaSettingsDialog
      v-model="formulaDialogVisible"
      v-model:formula-text-draft="formulaTextDraft"
      v-model:formula-field-search="formulaFieldSearch"
      v-model:formula-source-search="formulaSourceSearch"
      :formula-target-field-label="formulaTargetField?.label || ''"
      :formula-line-count="formulaLineCount"
      :formula-highlight-html="formulaHighlightHtml"
      :formula-operator-tokens="formulaOperatorTokens"
      :formula-source-picker-open="formulaSourcePickerOpen"
      :formula-active-source="formulaActiveSource"
      :visible-formula-sources="visibleFormulaSources"
      :formula-field-candidates="formulaFieldCandidates"
      :formula-function-groups="formulaFunctionGroups"
      :formula-selected-function="formulaSelectedFunction"
      :formula-active-function-help="formulaActiveFunction.help"
      :formula-fn-type-label="formulaFnTypeLabel"
      :set-formula-textarea-ref="setFormulaTextareaRef"
      :set-formula-mirror-ref="setFormulaMirrorRef"
      @capture-formula-caret-before-panel-interact="captureFormulaCaretBeforePanelInteract"
      @sync-formula-mirror-scroll="syncFormulaMirrorScroll"
      @on-formula-textarea-keydown="onFormulaTextareaKeydown"
      @on-formula-before-input="onFormulaBeforeInput"
      @update-formula-saved-selection="updateFormulaSavedSelection"
      @on-formula-textarea-focus="onFormulaTextareaFocus"
      @on-formula-textarea-blur="onFormulaTextareaBlur"
      @clear-formula="clearFormula"
      @insert-formula-token="insertFormulaToken"
      @toggle-formula-source-picker="toggleFormulaSourcePicker"
      @select-formula-source="chooseFormulaSource"
      @insert-formula-field-ref="insertFormulaFieldRef"
      @toggle-formula-group="toggleFormulaGroup"
      @insert-formula-function="insertFormulaFunction"
      @apply-formula-editor="applyFormulaEditor"
      @cancel="cancelFormulaEditor"
    />
  </div>
</template>

<style lang="scss">
@use './styles/designer-tokens.scss';
@use './styles/designer-ui.scss';
</style>

<style scoped lang="scss">
.form-designer__body {
  min-height: 0;
  height: 100%;
  background: var(--fd-bg-page);
  gap: var(--fd-space-sm);
  padding: var(--fd-space-sm);
}

.form-designer :deep(.el-button) {
  border-radius: var(--fd-radius-sm);
}

.form-designer :deep(.el-button--default) {
  border-color: var(--fd-border);
}

.form-designer :deep(.el-button--default:hover:not(:disabled)) {
  border-color: var(--fd-border-chip-hover);
  color: var(--fd-primary-hover);
  background: var(--fd-primary-soft);
}

.form-designer :deep(.el-button:disabled) {
  opacity: 0.55;
}
.form-designer__left {
  width: 300px;
  min-height: 0;
  display: flex;
  flex-direction: column;
  flex-shrink: 0;
  overflow: hidden;
  border: 1px solid var(--fd-border);
  border-radius: var(--fd-radius-md);
  background: var(--fd-bg-panel);
  padding: var(--fd-space-md);
}
.left-tabs {
  min-height: 0;
  display: flex;
  flex: 1;
  flex-direction: column;
}
.left-tabs :deep(.el-tabs__content) {
  display: flex;
  flex-direction: column;
  min-height: 0;
  height: 100%;
  flex: 1;
  overflow-y: auto;
  overflow-x: hidden;
  padding-right: 4px;
  scrollbar-width: thin;
  scrollbar-color: var(--fd-scrollbar-thumb) var(--fd-scrollbar-track);
}
.left-tabs :deep(.el-tab-pane) {
  min-height: 100%;
  height: 100%;
  flex: 1;
  display: flex;
  flex-direction: column;
}
.form-designer__left-ai-pane {
  height: 100%;
  min-height: 0;
  display: flex;
  flex-direction: column;
}
.form-designer__left-ai-pane :deep(.designer-ai-panel) {
  flex: 1;
  min-height: 0;
}
.form-designer__hint {
  margin: 0 0 var(--fd-space-sm);
}
.palette-search-input {
  margin-bottom: var(--fd-space-sm);
}
.palette-search-input :deep(.el-input__wrapper) {
  border-radius: var(--fd-radius-sm);
  box-shadow: 0 0 0 1px var(--fd-border) inset;
}
.palette-search-input :deep(.el-input__wrapper.is-focus) {
  box-shadow: 0 0 0 1px var(--fd-primary) inset;
}
.palette-scroll-wrap {
  max-height: none;
  overflow: visible;
  padding-right: 0;
}
</style>
