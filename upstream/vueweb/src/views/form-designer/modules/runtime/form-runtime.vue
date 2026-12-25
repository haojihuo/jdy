<script setup lang="ts">
import { computed, provide, ref, shallowRef, watch, watchSyncEffect } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import { computeFormulaUpdatesForFlatModel } from '@/features/formula-editor/runtime';
import type { FieldSchema, FormSchema } from '@/views/form-designer/types/schema';
import { provideAiPreSubmit } from '@/views/ai-tools/runtime/use-ai-pre-submit';
import { formulaCycleMessage } from '../../utils/field-dependencies';
import { listIncompleteDefaultFormulaFields } from '../../utils/formula-syntax';
import { readDefaultMode } from '../../utils/default-value-utils';
import { isNewSubformRow } from '../../utils/subform-row-identity';
// jdy2-g6: 编辑时公式只重算受改动影响的（与手机端一致）
import {
  applyDefaultFormulasToSubformRows,
  listDefaultFormulaInputIssues,
} from '../../utils/default-value-formula-runtime';
import {
  clearHiddenFieldValues,
  getPreviewFieldShellVisible,
} from '../../utils/relation-attribute-utils';
import { dismissInFlightRichTextUploads } from '../canvas/rich-text-upload-placeholder';
import { inflateFields } from '../../utils/schema-state';
import {
  RUNTIME_LINKAGE_DEBOUNCE_MS,
  buildRuntimeLinkageDependencySignatures,
} from '../../utils/default-value-runtime-utils';
import Jdy2RuleFormErrors from '../../jdy2-rules/rule-form-errors.vue'; // jdy2-z2: rule form errors import
import {
  type EditFormulaPayloadMode,
  type EditFormulasController,
  createEditFormulas,
} from './utils/edit-formulas';
import {
  STRICT_DATE_INPUT_SCOPE_KEY,
  createStrictDateInputScope,
} from './utils/strict-date-input-guard';
import {
  type RuntimeValidateResult,
  collectRuntimeTextLengthErrors,
  collectRuntimeUploadingErrors,
  describeUnfinishedRichTextUpload,
  takeUnfinishedRichTextUploadError,
  validateRuntimeRequiredFields,
} from './utils/validate-runtime';
import {
  RUNTIME_CURRENT_MODEL_KEY,
  RUNTIME_DIALOG_FIELDS_KEY,
  RUNTIME_FIELDS_KEY,
  RUNTIME_MODEL_KEY,
  RUNTIME_SCOPE_KEY,
  type RuntimeScope,
} from './context';
import RuntimeFieldDescription from './runtime-field-description.vue';
import RuntimeRenderer from './runtime-renderer.vue';
import type { FormRuntimeActionPayload, FormRuntimeActionType, FormRuntimeMode } from './types';
import { resolveFormRuntimeActions, resolveFormRuntimeTitle } from './types';
import type { RuntimeNode } from './types/runtime-node';
import { createRuntimeDialogFieldsContext } from './utils/dialog-fields';
import { gridColumnSpanStyle, resolveGridColumnSpan, resolveLayoutCols } from './utils/grid-span';
import {
  buildRuntimeNodes,
  resolveRuntimeFieldLabel,
  resolveRuntimeFieldRequired,
} from './utils/runtime-node';

defineOptions({ name: 'FormRuntime' });

const props = withDefaults(
  defineProps<{
    schema: FormSchema;
    mode?: FormRuntimeMode;
    scope?: RuntimeScope;
    /** 编辑时公式值怎么存：edit 本人编辑 / approval 审批人按节点授权修改（没授权的只算给他看） */
    editFormulaMode?: EditFormulaPayloadMode;
  }>(),
  {
    mode: 'preview',
    editFormulaMode: 'edit',
  },
);

const model = defineModel<Record<string, unknown>>({ required: true });

/**
 * defineModel 在父级传了 v-model 时，setter 只向外 emit，本地值要等父组件重渲染才更新。
 * 提交校验发生在同一次调用里，必须读这份已经同步出去的模型，不能读尚未回写的 prop。
 * 同步时不能再读取 committedModel，否则这次写入会立刻被旧 prop 盖回去。
 */
let committedRecord = model.value;
const committedModel = shallowRef(committedRecord);
watchSyncEffect(() => {
  const incoming = model.value;
  if (incoming === committedRecord) return;
  committedRecord = incoming;
  committedModel.value = incoming;
});
const runtimeModel = computed({
  get: () => committedModel.value,
  set: (value: Record<string, unknown>) => {
    committedRecord = value;
    committedModel.value = value;
    model.value = value;
  },
});

const strictDateInputs = createStrictDateInputScope();
provide(STRICT_DATE_INPUT_SCOPE_KEY, strictDateInputs);

const emit = defineEmits<{
  action: [payload: FormRuntimeActionPayload];
}>();

const formTitle = computed(() => resolveFormRuntimeTitle(props.schema.formSchema?.title));

const actions = computed(() =>
  resolveFormRuntimeActions(props.mode ?? 'preview', props.schema.formSchema?.buttonConfig),
);

const runtimeFields = computed(() => inflateFields(props.schema.fieldSchema || []));

watch(
  () => formulaCycleMessage(runtimeFields.value),
  (message) => {
    if (message && props.mode !== 'view')
      ElMessage.warning(`${message} 已暂停相关字段的公式计算。`);
  },
  { immediate: true },
);

const runtimeDialogFieldsContext = createRuntimeDialogFieldsContext(runtimeFields);

const rootFields = computed(() => runtimeFields.value.filter((field) => field.visible !== false));

const rootNodes = computed(() => buildRuntimeNodes(rootFields.value));

const layoutCols = computed(() => resolveLayoutCols(props.schema.formSchema?.layoutMode));

const formulaRecalcSuppress = ref(false);
const linkageDefaultsInitializing = ref(true);
let linkageRefreshTimer: ReturnType<typeof setTimeout> | null = null;
let linkageRefreshRunning = false;
let linkageRefreshQueued = false;
/** 上一轮联动取数时的依赖签名，用于判断本轮是否真的需要再请求源表单 */
let lastLinkageSignatures: ReadonlyMap<string, string> = new Map();
let linkageInitVersion = 0;

/** 与 PreviewDrawer 一致：根区 + Tabs 内；不含 subform / divider / query */
function collectRuntimeFormulaFlatFields(nodes: FieldSchema[]): FieldSchema[] {
  const out: FieldSchema[] = [];
  for (const field of nodes) {
    if (field.type === 'divider' || field.type === 'query' || field.type === 'subform') {
      /* skip */
    } else if (field.type === 'tabs') {
      if (field.children?.length) {
        out.push(...collectRuntimeFormulaFlatFields(field.children));
      }
    } else {
      out.push(field);
    }
  }
  return out;
}

const runtimeFormulaFields = computed(() =>
  collectRuntimeFormulaFlatFields(runtimeFields.value).map((field) => {
    const settings = field.specialSettings;
    // 旧配置可能同时保存 formulaText，编辑时仍应按默认值公式处理。
    const keepSavedDefault =
      props.mode === 'edit' &&
      (settings?.defaultMode === 'formula' ||
        String(settings?.defaultFormulaText ?? '').trim() !== '') &&
      readDefaultMode(settings) === 'formula';
    return {
      key: field.id,
      label: String(field.label || '').trim(),
      type: field.type,
      specialSettings: keepSavedDefault ? undefined : settings,
    };
  }),
);

function isRuntimeFormulaRecalcEnabled(): boolean {
  return props.mode === 'create' || props.mode === 'edit' || props.mode === 'preview';
}

function resolveRuntimeFormulaNumberEmptyValue(): unknown {
  return props.mode === 'preview' ? undefined : '';
}

/**
 * jdy2-g6: 编辑（含草稿续填、退回重交、审批中修改）不再「一律不重算」：
 * 打开不改不动；改了某个值，直接或间接用到它的公式才重算；改回原样回到库里的值。
 */
let editFormulas: EditFormulasController | null = null;

function prepareEditFormulas(): EditFormulasController | null {
  editFormulas = null;
  if (props.mode !== 'edit' || !runtimeFields.value.length) return null;
  const controller = createEditFormulas(runtimeFields.value, () => runtimeModel.value, {
    payloadMode: props.editFormulaMode,
  });
  // 数据已放进表单、还没清掉隐藏字段：记下库里的值
  controller.remember();
  editFormulas = controller;
  return controller;
}

function recalcEditFormulas(): void {
  const controller = editFormulas;
  if (!controller?.started) return;
  // 新增的行和用到它的合计要一起算完，不然马上点提交会存进旧合计
  applyDefaultFormulasToSubformRows(runtimeFields.value, runtimeModel.value, {
    recalculate: true,
    includeRow: isNewSubformRow,
  });
  controller.run();
}

function recalcRuntimeFormulas(): void {
  if (!isRuntimeFormulaRecalcEnabled()) return;
  if (formulaRecalcSuppress.value) return;
  formulaRecalcSuppress.value = true;
  try {
    if (props.mode === 'edit') {
      recalcEditFormulas();
      return;
    }
    const updates = computeFormulaUpdatesForFlatModel(
      runtimeModel.value,
      runtimeFormulaFields.value,
      {
        numberEmptyValue: resolveRuntimeFormulaNumberEmptyValue(),
      },
    );
    for (const [key, val] of Object.entries(updates)) {
      if (val === undefined) Reflect.deleteProperty(runtimeModel.value, key);
      else runtimeModel.value[key] = val;
    }
  } finally {
    Promise.resolve().then(() => {
      formulaRecalcSuppress.value = false;
    });
  }
}

provide(RUNTIME_MODEL_KEY, runtimeModel);
provide(RUNTIME_CURRENT_MODEL_KEY, runtimeModel);
provide(RUNTIME_FIELDS_KEY, runtimeFields);
provide(RUNTIME_DIALOG_FIELDS_KEY, runtimeDialogFieldsContext);
provide(RUNTIME_SCOPE_KEY, props.scope);
const aiPreSubmit = provideAiPreSubmit();

const warnedIncompleteFormulaIds = new Set<string>();

function notifyIncompleteDefaultFormulas(fields: FieldSchema[]): void {
  const pending = listIncompleteDefaultFormulaFields(fields).filter(
    (field) => !warnedIncompleteFormulaIds.has(field.id),
  );
  if (!pending.length) return;
  for (const field of pending) warnedIncompleteFormulaIds.add(field.id);
  ElMessage.warning({
    message: `公式不完整，无法计算：${pending.map((field) => field.label).join('、')}`,
    grouping: true,
  });
}

let warnedFormulaInputIssues = '';

/** 日期或月数不对、推算不出来时提示一次；改对以后再错会重新提示 */
function notifyFormulaInputIssues(): void {
  const issues = listDefaultFormulaInputIssues(runtimeFields.value, runtimeModel.value);
  const text = issues.join('；');
  if (text && text !== warnedFormulaInputIssues)
    ElMessage.warning({ message: `算不出来，已留空。${text}`, grouping: true });
  warnedFormulaInputIssues = text;
}

function updateFieldValue(fieldId: string, value: unknown) {
  runtimeModel.value = {
    ...runtimeModel.value,
    [fieldId]: value,
  };
}

async function applyRuntimeFormulaAndLinkageDefaults(): Promise<void> {
  if (props.mode === 'view' || linkageDefaultsInitializing.value) return;
  const initVersion = linkageInitVersion;
  const formulaModule = await import('../../utils/default-value-formula-runtime');
  if (linkageInitVersion !== initVersion) return;
  if (props.mode === 'edit') {
    formulaModule.applyDefaultFormulasToSubformRows(runtimeFields.value, runtimeModel.value, {
      recalculate: true,
      includeRow: isNewSubformRow,
    });
  } else {
    formulaModule.applyDefaultFormulasToRuntimeModel(runtimeFields.value, runtimeModel.value, {
      recalculate: true,
    });
    notifyIncompleteDefaultFormulas(runtimeFields.value);
  }

  notifyFormulaInputIssues();

  // 联动要请求源表单，依赖没变时跳过。
  const fields = runtimeFields.value;
  const signatures = buildRuntimeLinkageDependencySignatures(fields, runtimeModel.value);
  const changedTargets = new Set<string>();
  for (const [key, signature] of signatures) {
    if (lastLinkageSignatures.get(key) !== signature) changedTargets.add(key);
  }
  if (!changedTargets.size) {
    lastLinkageSignatures = signatures;
    return;
  }

  const { applyDefaultLinkagesToRuntimeModel } = await import(
    '../../utils/default-value-runtime-utils'
  );
  // 失败时保留上次成功的基线，以便重试本轮变动的字段。
  const getCurrentModel = () =>
    runtimeFields.value === fields && linkageInitVersion === initVersion
      ? runtimeModel.value
      : undefined;
  await applyDefaultLinkagesToRuntimeModel(fields, runtimeModel.value, {
    changedTargets,
    getCurrentModel,
  });
  if (getCurrentModel()) lastLinkageSignatures = signatures;
}

/** 上一轮还没跑完就先记账，结束后再补跑一轮，避免连续输入把请求堆在一起互相拖慢 */
async function runRuntimeRefresh(): Promise<void> {
  if (linkageRefreshRunning) {
    linkageRefreshQueued = true;
    return;
  }
  linkageRefreshRunning = true;
  try {
    do {
      linkageRefreshQueued = false;
      try {
        // 每轮都等待上一轮结束，再用最新的筛选条件取数。
        // eslint-disable-next-line no-await-in-loop
        await applyRuntimeFormulaAndLinkageDefaults();
      } catch (error) {
        if (!linkageRefreshQueued) throw error;
      }
    } while (linkageRefreshQueued);
  } finally {
    linkageRefreshRunning = false;
  }
}

function scheduleRuntimeLinkageDefaults(): void {
  if (props.mode === 'view') return;
  if (linkageDefaultsInitializing.value) return;
  if (linkageRefreshTimer) clearTimeout(linkageRefreshTimer);
  linkageRefreshTimer = setTimeout(() => {
    linkageRefreshTimer = null;
    runRuntimeRefresh().catch(() => {});
  }, RUNTIME_LINKAGE_DEBOUNCE_MS);
}

async function initRuntimeDefaults(): Promise<void> {
  const initVersion = linkageInitVersion + 1;
  linkageInitVersion = initVersion;
  if (props.mode === 'view') {
    linkageDefaultsInitializing.value = false;
    return;
  }
  linkageDefaultsInitializing.value = true;
  let queriedFilters: ReadonlyMap<string, string> | undefined;
  try {
    const utils = await import('../../utils/default-value-runtime-utils');
    const formulaModule = await import('../../utils/default-value-formula-runtime');
    if (linkageInitVersion !== initVersion) return;
    // 编辑保留已保存值。详情里的空日期、空多选不再补回配置默认值。
    // 本次新增的子表行仍补静态默认值；公式和联动仍按原分支处理。
    if (props.mode === 'edit') {
      utils.applyCustomDefaultsToModel(runtimeFields.value, runtimeModel.value, {
        includeRootFields: false,
        includeRow: isNewSubformRow,
      });
      formulaModule.applyDefaultFormulasToSubformRows(runtimeFields.value, runtimeModel.value, {
        includeRow: isNewSubformRow,
      });
    } else {
      utils.applyCustomDefaultsToModel(runtimeFields.value, runtimeModel.value);
      formulaModule.applyDefaultFormulasToRuntimeModel(runtimeFields.value, runtimeModel.value);
      notifyIncompleteDefaultFormulas(runtimeFields.value);
      const fields = runtimeFields.value;
      const record = runtimeModel.value;
      queriedFilters = buildRuntimeLinkageDependencySignatures(fields, record, {
        filtersOnly: true,
      });
      await utils.applyDefaultLinkagesToRuntimeModel(fields, record, {
        getCurrentModel: () =>
          linkageInitVersion === initVersion && runtimeFields.value === fields
            ? runtimeModel.value
            : undefined,
      });
    }
  } finally {
    if (linkageInitVersion === initVersion) {
      const fields = runtimeFields.value;
      const record = runtimeModel.value;
      const baseline = new Map(buildRuntimeLinkageDependencySignatures(fields, record));
      let needsRefresh = false;
      if (queriedFilters) {
        const previousFilters = queriedFilters;
        const currentFilters = buildRuntimeLinkageDependencySignatures(fields, record, {
          filtersOnly: true,
        });
        // 只补查首轮请求期间改变筛选条件的目标，首次回填本身不会触发重查。
        currentFilters.forEach((signature, key) => {
          if (previousFilters.get(key) !== signature) {
            baseline.delete(key);
            needsRefresh = true;
          }
        });
      }
      lastLinkageSignatures = baseline;
      linkageDefaultsInitializing.value = false;
      if (needsRefresh) scheduleRuntimeLinkageDefaults();
    }
  }
}

watch(
  () => [props.schema, props.mode] as const,
  () => {
    const prepared = prepareEditFormulas();
    initRuntimeDefaults()
      .then(() => {
        if (prepared && editFormulas === prepared && !linkageDefaultsInitializing.value) {
          prepared.start();
        }
      })
      .catch(() => {});
  },
  { immediate: true },
);

/** 字段关联：不满足显示条件的字段清空其值（数据录入态），避免隐藏字段残留脏值并被提交 */
function pruneHiddenRelationValues(): void {
  if (props.mode === 'view') return;
  clearHiddenFieldValues(runtimeFields.value, runtimeModel.value);
}

watch(
  runtimeModel,
  () => {
    recalcRuntimeFormulas();
    pruneHiddenRelationValues();
    scheduleRuntimeLinkageDefaults();
  },
  { deep: true, immediate: true },
);

function resolveNodeGridStyle(node: RuntimeNode) {
  const span = resolveGridColumnSpan(node.field, 'root', layoutCols.value);
  return gridColumnSpanStyle(span);
}

function peekUnfinishedRichTextUpload() {
  return describeUnfinishedRichTextUpload(runtimeFields.value, runtimeModel.value);
}

function clearUnfinishedRichTextUploads(): void {
  dismissInFlightRichTextUploads();
  takeUnfinishedRichTextUploadError(runtimeFields.value, runtimeModel.value);
}

/** 图片或视频还在上传时先问是否继续。同意后清掉正文里的「上传中」再提交，取消则保持原样。 */
async function confirmUnfinishedRichTextUpload(): Promise<boolean> {
  if (!(await aiPreSubmit.run())) return false;
  const pending = peekUnfinishedRichTextUpload();
  if (!pending) return true;
  try {
    await ElMessageBox.confirm(`${pending.message}，是否继续提交？`, '提示', {
      confirmButtonText: '同意',
      cancelButtonText: '取消',
      type: 'warning',
    });
  } catch {
    return false;
  }
  clearUnfinishedRichTextUploads();
  return true;
}

function mergeDateInputErrors(
  result: RuntimeValidateResult,
  dateErrors: RuntimeValidateResult['errors'],
): RuntimeValidateResult {
  if (!dateErrors.length) return result;
  return { valid: false, errors: [...dateErrors, ...result.errors] };
}

function validate() {
  const dateErrors = strictDateInputs.flush();
  pruneHiddenRelationValues();
  return mergeDateInputErrors(
    validateRuntimeRequiredFields(runtimeFields.value, runtimeModel.value),
    dateErrors,
  );
}

/** 存草稿跳过必填，但仍拒绝把非法日期原文写进模型。 */
function validateUploads() {
  const dateErrors = strictDateInputs.flush();
  const errors = [
    ...dateErrors,
    ...collectRuntimeUploadingErrors(runtimeFields.value, runtimeModel.value),
    ...collectRuntimeTextLengthErrors(runtimeFields.value, runtimeModel.value),
  ];
  return { valid: errors.length === 0, errors };
}

function emitAction(type: FormRuntimeActionType) {
  if (type === 'submit') {
    emit('action', { type: 'submit', validation: validate() });
    return;
  }
  emit('action', { type: 'draft' });
}

defineExpose({
  validate,
  validateUploads,
  confirmUnfinishedRichTextUpload,
  formTitle,
  actions,
  emitAction,
});

/** 根区字段 shell 显隐：静态 visible + relationConfig（source 查找用完整 runtimeFields） */
function isRuntimeFieldVisible(field: FieldSchema): boolean {
  return getPreviewFieldShellVisible(field, runtimeFields.value, runtimeModel.value);
}
</script>

<template>
  <ElForm label-position="top" class="form-runtime" :data-mode="props.mode">
    <Jdy2RuleFormErrors />
    <div class="form-runtime-grid">
      <template v-for="node in rootNodes" :key="node.field.id">
        <Transition name="runtime-field-reveal">
          <ElFormItem
            v-if="isRuntimeFieldVisible(node.field)"
            class="form-runtime-grid-item"
            :style="resolveNodeGridStyle(node)"
            :label="resolveRuntimeFieldLabel(node.field)"
            :required="resolveRuntimeFieldRequired(node.field, props.mode)"
          >
            <RuntimeFieldDescription :description="node.field.description" />
            <RuntimeRenderer
              :node="node"
              :model-value="runtimeModel[node.field.id]"
              :mode="props.mode"
              @update:model-value="updateFieldValue(node.field.id, $event)"
            />
          </ElFormItem>
        </Transition>
      </template>
    </div>
  </ElForm>
</template>

<style scoped lang="scss">
.form-runtime {
  width: 100%;
  min-width: 0;
  min-height: 0;
}

.form-runtime-grid {
  display: grid;
  width: 100%;
  min-width: 0;
  grid-template-columns: repeat(12, minmax(0, 1fr));
  gap: var(--cube-form-grid-row-gap, 20px) var(--cube-form-grid-col-gap, 14px);
}

.form-runtime-grid-item {
  width: 100%;
  min-width: 0;
  margin-bottom: 0;
}

.form-runtime :deep(.el-form-item__label) {
  max-width: 100%;
  min-width: 0;
  height: auto;
  white-space: normal;
  overflow-wrap: anywhere;
  line-height: 1.5;
}

.runtime-field-reveal-enter-active,
.runtime-field-reveal-leave-active {
  transition:
    opacity 160ms ease,
    transform 160ms ease;
}
.runtime-field-reveal-enter-from,
.runtime-field-reveal-leave-to {
  opacity: 0;
  transform: translateY(4px);
}
@media (prefers-reduced-motion: reduce) {
  .runtime-field-reveal-enter-active,
  .runtime-field-reveal-leave-active {
    transition: none;
  }
}

/* Preview Theme：对齐 Designer runtime-bare 与 Cube RowDialog，仅 mode=preview 生效 */
.form-runtime[data-mode='preview'] {
  :deep(.el-form-item__label) {
    margin-bottom: 8px;
    font-size: 13px;
    font-weight: 650;
    color: #1f2937;
    line-height: 1.35;
  }

  :deep(.el-input__wrapper),
  :deep(.el-select__wrapper),
  :deep(.el-input-number),
  :deep(.el-date-editor.el-input),
  :deep(.el-date-editor.el-range-editor) {
    border-radius: var(--cube-form-control-radius, 8px);
    min-height: 38px;
    height: 38px;
    box-shadow: var(--cube-form-control-inset-shadow, 0 0 0 1px #e5e7eb inset);
    background: var(--el-fill-color-blank, #fff);
  }

  :deep(.el-input-number) {
    width: 100%;
  }

  :deep(.el-date-editor.el-input),
  :deep(.el-date-editor.el-range-editor) {
    width: 100%;
    max-width: 100%;
    --el-date-editor-width: 100%;
  }

  :deep(.el-textarea__inner) {
    min-height: 96px;
    height: auto;
    border-radius: var(--cube-form-control-radius, 8px);
    box-shadow: var(--cube-form-control-inset-shadow, 0 0 0 1px #e5e7eb inset);
    background: var(--el-fill-color-blank, #fff);
  }

  :deep(.el-input__wrapper:hover),
  :deep(.el-select__wrapper:hover),
  :deep(.el-input-number:hover),
  :deep(.el-date-editor.el-input:hover),
  :deep(.el-date-editor.el-range-editor:hover),
  :deep(.el-textarea__inner:hover) {
    box-shadow: var(--cube-form-control-inset-shadow-hover, 0 0 0 1px #d1d5db inset);
  }

  :deep(.el-input__wrapper.is-focus),
  :deep(.is-focus.el-select__wrapper),
  :deep(.is-focus.el-date-editor.el-input),
  :deep(.is-focus.el-date-editor.el-range-editor),
  :deep(.el-textarea__inner:focus) {
    box-shadow: var(--cube-form-control-inset-shadow-hover, 0 0 0 1px #d1d5db inset);
  }

  :deep(.el-input__inner::placeholder),
  :deep(.el-textarea__inner::placeholder),
  :deep(.el-select__placeholder) {
    color: #8a93a8;
  }

  :deep(.form-runtime-multi-select-control .el-select__wrapper) {
    height: auto;
    min-height: 38px;
    padding-top: 4px;
    padding-bottom: 4px;
  }

  :deep(.form-runtime-multi-select-control .el-select__selection) {
    flex-wrap: wrap;
    gap: 4px;
  }

  :deep(.el-input.is-disabled .el-input__wrapper),
  :deep(.el-select.is-disabled .el-select__wrapper),
  :deep(.el-input-number.is-disabled),
  :deep(.el-date-editor.is-disabled) {
    background: var(--el-fill-color-blank, #fff);
    box-shadow: var(--cube-form-control-inset-shadow, 0 0 0 1px #e5e7eb inset);
  }
}
</style>
