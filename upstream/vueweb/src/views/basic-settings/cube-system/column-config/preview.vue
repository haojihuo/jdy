<script setup lang="ts">
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { ElMessage } from 'element-plus';
import { ArrowLeft, Edit, Printer, Promotion } from '@element-plus/icons-vue';
import type { TreeNode } from '@/service/api/system-column';
import { tryNormalizeFormsScopePair } from '@/service/api/form-designer';
import { isSystemAppAuthError } from '@/service/api/system-app';
import { useAuthStore } from '@/store/modules/auth';
import { useCubeAiEntry } from '@/jdy2/cube-ai/ui'; // jdy2-cube-ai: empty import
import CubeAiEmptyStart from '@/jdy2/cube-ai/ui/empty-start.vue';
import AggregatePageRuntime from '@/views/aggregate-page/runtime/index.vue';
import DashboardPageRuntime from '@/views/dashboard-page/runtime/index.vue';
import FormRuntime from '@/views/form-designer/modules/runtime/form-runtime.vue';
import type { RuntimeScope } from '@/views/form-designer/modules/runtime/context';
import {
  extractDesignerApiErrorMessage,
  loadDesignerSchema,
} from '@/views/form-designer/services/designer-api';
import { type FormSchema, defaultFormSchema } from '@/views/form-designer/types/schema';
import { inflateFields } from '@/views/form-designer/utils/schema-state';
import PublishDialog from './publish-form/index.vue';
import CustomPageHost from '@/views/custom-page/host.vue';
import DocgenRulesDialog from '@/views/docgen/rules-dialog.vue';

defineOptions({ name: 'CubeSystemColumnPreview' });

const MISSING_COLUMN_ID_MESSAGE = '当前节点缺少栏目主键 column_id，请刷新栏目树后再试';

function isColumnToolbarLeaf(leaf: TreeNode | null | undefined): leaf is TreeNode {
  if (!leaf) return false;
  return leaf.kind === 'form' || leaf.kind === 'aggregate' || leaf.kind === 'dashboard' || leaf.kind === 'custom_page';
}

function resolveLeafColumnId(leaf: TreeNode): number | null {
  const columnId = leaf.column_id;
  if (columnId === undefined || !Number.isFinite(columnId) || columnId <= 0) {
    return null;
  }
  return Math.trunc(columnId);
}

const props = withDefaults(
  defineProps<{
    systemAppId?: number;
    activeLeaf?: TreeNode | null;
  }>(),
  {
    systemAppId: 0,
    activeLeaf: null,
  },
);

const emit = defineEmits<{
  back: [];
  openFormDesigner: [
    payload: { mode: 'create' | 'edit'; formId: string; formName: string; columnId: number },
  ];
  openFormPrint: [
    payload: { mode: 'create' | 'edit'; formId: string; formName: string; columnId: number },
  ];
}>();

const router = useRouter();
const authStore = useAuthStore();
const canMaintainFormDesigner = computed(() => authStore.formDesignerMaintainAccess === 'edit');
const { empty: cubeAiEmpty } = useCubeAiEntry();
const docgenRulesVisible = ref(false);

const previewSchema = ref<FormSchema>(structuredClone(defaultFormSchema));
const previewLoading = ref(false);
const previewMaskVisible = ref(false);
const previewFields = computed(() => inflateFields(previewSchema.value.fieldSchema || []));
let previewLoadSeq = 0;
let previewMaskShowTimer: ReturnType<typeof setTimeout> | undefined;
let previewMaskHideTimer: ReturnType<typeof setTimeout> | undefined;
let previewMaskShownAt = 0;

const PREVIEW_MASK_DELAY_MS = 160;
const PREVIEW_MASK_MIN_MS = 360;

function clearPreviewMaskTimers() {
  if (previewMaskShowTimer) {
    clearTimeout(previewMaskShowTimer);
    previewMaskShowTimer = undefined;
  }
  if (previewMaskHideTimer) {
    clearTimeout(previewMaskHideTimer);
    previewMaskHideTimer = undefined;
  }
}

function beginPreviewLoading() {
  previewLoading.value = true;
  clearPreviewMaskTimers();
  previewMaskShowTimer = setTimeout(() => {
    previewMaskShowTimer = undefined;
    if (!previewLoading.value) return;
    previewMaskVisible.value = true;
    previewMaskShownAt = Date.now();
  }, PREVIEW_MASK_DELAY_MS);
}

function endPreviewLoading() {
  previewLoading.value = false;
  if (previewMaskShowTimer) {
    clearTimeout(previewMaskShowTimer);
    previewMaskShowTimer = undefined;
  }
  if (!previewMaskVisible.value) return;

  const remain = Math.max(0, PREVIEW_MASK_MIN_MS - (Date.now() - previewMaskShownAt));
  previewMaskHideTimer = setTimeout(() => {
    previewMaskHideTimer = undefined;
    previewMaskVisible.value = false;
  }, remain);
}

onBeforeUnmount(clearPreviewMaskTimers);

const previewModel = reactive<Record<string, unknown>>({});

const previewModelBinding = computed<Record<string, unknown>>({
  get: () => previewModel,
  set: (value) => {
    for (const key of Object.keys(previewModel)) {
      Reflect.deleteProperty(previewModel, key);
    }
    Object.assign(previewModel, value);
  },
});

const runtimeScope = computed<RuntimeScope | undefined>(() => {
  const leaf = props.activeLeaf;
  if (!leaf || leaf.kind !== 'form') return undefined;
  return {
    systemId: String(props.systemAppId),
    columnId: String(leaf.column_id ?? leaf.id),
  };
});

const publishVisible = ref(false);
const publishFullscreen = ref(false);
const publishFormName = ref('');
const publishFormId = ref('');
const publishColumnId = ref(0);
const publishKind = ref<TreeNode['kind']>('form');
const publishFormType = ref<TreeNode['formType']>(null);

watch(previewSchema, () => {
  for (const k of Object.keys({ ...previewModel })) Reflect.deleteProperty(previewModel, k);
});

function resolveLeafColumnScope(leaf: TreeNode): { system_id: number; column_id: number } | null {
  const system_id = props.systemAppId;
  const column_id = leaf.column_id ?? Number(leaf.id);
  return tryNormalizeFormsScopePair(system_id, column_id);
}

async function loadPreviewForLeaf(leaf: TreeNode | null): Promise<void> {
  if (!leaf || leaf.kind !== 'form') {
    previewSchema.value = structuredClone(defaultFormSchema);
    return;
  }
  const scope = resolveLeafColumnScope(leaf);
  if (!scope) {
    previewSchema.value = structuredClone(defaultFormSchema);
    return;
  }

  previewLoadSeq += 1;
  const seq = previewLoadSeq;
  beginPreviewLoading();
  try {
    const loaded = await loadDesignerSchema(leaf.id, {
      systemId: scope.system_id,
      columnId: scope.column_id,
    });
    if (seq !== previewLoadSeq) return;
    previewSchema.value = loaded;
  } catch (error) {
    if (seq !== previewLoadSeq) return;
    const status = (error as { response?: { status?: number } })?.response?.status;
    if (status === 404 || status === 422) {
      previewSchema.value = structuredClone(defaultFormSchema);
      return;
    }
    if (isSystemAppAuthError(error)) {
      ElMessage.warning('登录已失效，请重新登录');
    } else {
      ElMessage.error(extractDesignerApiErrorMessage(error));
    }
    previewSchema.value = structuredClone(defaultFormSchema);
  } finally {
    if (seq === previewLoadSeq) endPreviewLoading();
  }
}

watch(
  () => [props.systemAppId, props.activeLeaf] as const,
  ([systemId, leaf]) => {
    if (!systemId || systemId <= 0) {
      previewSchema.value = structuredClone(defaultFormSchema);
      return;
    }
    loadPreviewForLeaf(leaf).catch(() => {});
  },
  { immediate: true },
);

/** 表单 / 流程表单 / 聚合页 / 仪表盘：非分组即可用发布、编辑 */
const leafToolbarActionDisabled = computed(() => !isColumnToolbarLeaf(props.activeLeaf));

const editActionDisabled = computed(() => leafToolbarActionDisabled.value);

/** 聚合页、仪表盘不支持打印模板，隐藏入口 */
const printTemplateActionVisible = computed(() => {
  const kind = props.activeLeaf?.kind;
  return kind !== 'aggregate' && kind !== 'dashboard' && kind !== 'custom_page';
});

function requireToolbarColumnId(leaf: TreeNode): number | null {
  const columnId = resolveLeafColumnId(leaf);
  if (columnId === null) {
    ElMessage.error(MISSING_COLUMN_ID_MESSAGE);
  }
  return columnId;
}

const runtimeColumnId = computed(() => {
  const leaf = props.activeLeaf;
  if (!leaf) return 0;
  const columnId = leaf.column_id ?? Number(leaf.id);
  return Number.isFinite(columnId) && columnId > 0 ? Math.trunc(columnId) : 0;
});

const runtimeNodeName = computed(() => props.activeLeaf?.name ?? '');

function resolveColumnEditorQuery(leaf: TreeNode): Record<string, string> {
  const columnId = leaf.column_id ?? Number(leaf.id);
  return {
    systemAppId: String(props.systemAppId),
    columnId: String(columnId),
    nodeId: leaf.id,
    nodeName: leaf.name,
  };
}

async function reloadFormPreview(): Promise<void> {
  await loadPreviewForLeaf(props.activeLeaf);
}

const mainPlaceholderTitle = computed(() => {
  const leaf = props.activeLeaf;
  if (!leaf) return '请选择栏目';
  if (leaf.kind === 'group') return `分组 · ${leaf.name}`;
  return '请选择栏目';
});

const mainPlaceholderHint = computed(() => {
  const leaf = props.activeLeaf;
  if (!leaf) {
    return '请在左侧栏目树中选择一个节点，右侧将显示对应预览内容。';
  }
  if (leaf.kind === 'group') {
    return '分组仅用于组织栏目结构，请展开并选择具体表单、聚合页或仪表盘。';
  }
  return '请在左侧栏目树中选择一个节点，右侧将显示对应预览内容。';
});

function emitFormPrintForLeaf(leaf: TreeNode, mode: 'create' | 'edit') {
  const columnId = requireToolbarColumnId(leaf);
  if (columnId === null) return;
  emit('openFormPrint', {
    mode,
    formId: leaf.id,
    formName: leaf.name,
    columnId,
  });
}

function onToolbarPrint() {
  const leaf = props.activeLeaf;
  if (!isColumnToolbarLeaf(leaf)) return;
  emitFormPrintForLeaf(leaf, 'edit');
}

function onToolbarPublish() {
  if (!canMaintainFormDesigner.value) return;
  const leaf = props.activeLeaf;
  if (!isColumnToolbarLeaf(leaf)) return;
  const columnId = requireToolbarColumnId(leaf);
  if (columnId === null) return;
  publishKind.value = leaf.kind;
  publishFormType.value = leaf.formType ?? null;
  publishFormName.value = leaf.name;
  publishFormId.value = leaf.id;
  publishColumnId.value = columnId;
  publishVisible.value = true;
}

function onToolbarEdit() {
  if (!canMaintainFormDesigner.value) return;
  const leaf = props.activeLeaf;
  if (!isColumnToolbarLeaf(leaf)) return;
  const columnId = requireToolbarColumnId(leaf);
  if (columnId === null) return;

  if (leaf.kind === 'custom_page') {
    router.push({ name: 'custom-page-studio' as never, query: resolveColumnEditorQuery(leaf) }); // 原先这里是一句「自定义页面这一期通过接口创建内容」的说明
    return;
  }

  if (leaf.kind === 'aggregate') {
    router.push({
      name: 'aggregate-page_editor',
      query: resolveColumnEditorQuery(leaf),
    });
    return;
  }

  if (leaf.kind === 'dashboard') {
    router.push({
      name: 'dashboard-page_editor',
      query: resolveColumnEditorQuery(leaf),
    });
    return;
  }

  emit('openFormDesigner', {
    mode: 'edit',
    formId: leaf.id,
    formName: leaf.name,
    columnId,
  });
}

defineExpose({ reloadFormPreview });
</script>

<template>
  <section
    class="column-page__main cube-form-preview-chrome min-h-0 min-w-0 flex flex-col flex-1 bg-[var(--cube-form-preview-chrome-bg)]"
  >
    <header
      class="column-page__toolbar flex shrink-0 items-center justify-between gap-16px border-b border-[var(--el-border-color-lighter)] border-solid px-16px py-12px"
    >
      <ElButton class="cube-subview-back-btn shrink-0" @click="emit('back')">
        <ElIcon class="mr-4px">
          <ArrowLeft />
        </ElIcon>
        返回系统配置
      </ElButton>
      <div class="column-page__toolbar-actions">
        <ElButton
          v-if="canMaintainFormDesigner && activeLeaf?.kind === 'form' && runtimeColumnId > 0"
          class="cube-toolbar-btn cube-toolbar-btn--default"
          @click="docgenRulesVisible = true"
        >
          生成规则
        </ElButton>
        <ElButton
          v-if="printTemplateActionVisible"
          class="cube-toolbar-btn cube-toolbar-btn--default"
          :disabled="leafToolbarActionDisabled"
          @click="onToolbarPrint"
        >
          <ElIcon class="cube-toolbar-btn__icon">
            <Printer />
          </ElIcon>
          打印模板
        </ElButton>
        <ElButton
          v-if="canMaintainFormDesigner"
          class="cube-toolbar-btn cube-toolbar-btn--primary"
          data-ai-human="column.publish"
          :disabled="leafToolbarActionDisabled"
          @click="onToolbarPublish"
        >
          <ElIcon class="cube-toolbar-btn__icon">
            <Promotion />
          </ElIcon>
          {{ activeLeaf?.kind === 'custom_page' ? '设置谁能打开' : '发布表单' }}
        </ElButton>
        <ElButton
          v-if="canMaintainFormDesigner"
          class="cube-toolbar-btn cube-toolbar-btn--edit"
          data-ai="column.edit"
          :disabled="editActionDisabled"
          @click="onToolbarEdit"
        >
          <ElIcon class="cube-toolbar-btn__icon">
            <Edit />
          </ElIcon>
          {{ activeLeaf?.kind === 'custom_page' ? '设计页面' : '编辑' }}
        </ElButton>
      </div>
    </header>
    <div
      class="column-page__placeholder min-h-0 flex flex-col flex-1 overflow-hidden p-0"
      aria-label="内容预览区"
    >
      <div
        v-if="activeLeaf?.kind === 'form'"
        class="column-page__preview-wrap column-page__preview-wrap--runtime h-full min-h-0 flex flex-col flex-1 border-none bg-transparent p-0"
      >
        <div
          class="column-page__preview-stage column-page__preview-canvas-shell cube-form-preview-shell"
          :aria-busy="previewLoading || previewMaskVisible"
          aria-label="表单预览区"
        >
          <div
            v-show="previewLoading || previewMaskVisible"
            class="column-page__preview-skeleton"
            aria-hidden="true"
          >
            <div class="column-page__preview-skeleton-notice" />
            <div class="column-page__preview-skeleton-grid">
              <div v-for="index in 8" :key="index" class="column-page__preview-skeleton-field" />
            </div>
            <div class="column-page__preview-skeleton-area" />
          </div>

          <Transition name="column-preview-reveal">
            <div
              v-if="!previewLoading && !previewMaskVisible && previewFields.length"
              key="preview-content"
              class="column-page__preview-canvas-wrap column-page__preview-body"
            >
              <p class="cube-form-preview-notice">
                此处为表单预览，可填写和操作控件体验交互，但无法保存数据或发布表单。如需编辑表单或发布表单，请使用上方「编辑」或「发布表单」。如需使用请去
                CUBE 对应位置使用。
              </p>
              <div class="cube-form-preview-canvas">
                <FormRuntime
                  v-model="previewModelBinding"
                  :schema="previewSchema"
                  mode="preview"
                  :scope="runtimeScope"
                />
              </div>
            </div>
            <ElEmpty
              v-else-if="!previewLoading && !previewMaskVisible && !previewFields.length"
              key="preview-empty"
              class="column-page__preview-empty"
              description="暂无控件，无法预览"
            />
          </Transition>

          <Transition name="column-preview-mask">
            <div
              v-if="previewMaskVisible"
              v-loading="true"
              element-loading-text="加载预览中..."
              element-loading-background="rgba(255, 255, 255, 0.58)"
              class="column-page__preview-mask"
              aria-live="polite"
              aria-label="表单预览加载中"
            />
          </Transition>
        </div>
      </div>

      <div
        v-else-if="activeLeaf?.kind === 'aggregate'"
        class="column-page__preview-wrap column-page__preview-wrap--runtime h-full min-h-0 flex flex-col flex-1 border-none bg-transparent p-0"
      >
        <AggregatePageRuntime
          :system-app-id="systemAppId"
          :column-id="runtimeColumnId"
          :node-name="runtimeNodeName"
          schema-view="draft"
        />
      </div>

      <div
        v-else-if="activeLeaf?.kind === 'dashboard'"
        class="column-page__preview-wrap column-page__preview-wrap--runtime column-page__preview-wrap--dashboard h-full min-h-0 flex flex-col flex-1 border-none bg-transparent p-0"
      >
        <DashboardPageRuntime
          :system-app-id="systemAppId"
          :column-id="runtimeColumnId"
          :node-name="runtimeNodeName"
          schema-view="draft"
        />
      </div>

      <div
        v-else-if="activeLeaf?.kind === 'custom_page'"
        class="column-page__preview-wrap column-page__preview-wrap--runtime h-full min-h-0 flex flex-col flex-1 border-none bg-transparent p-0"
      >
        <CustomPageHost
          :system-app-id="Number(systemAppId)"
          :column-id="runtimeColumnId"
          :node-name="runtimeNodeName"
          view="draft"
        />
      </div>

      <div v-else-if="!activeLeaf && cubeAiEmpty" class="h-full min-h-200px flex">
        <CubeAiEmptyStart />
      </div>

      <div
        v-else
        class="h-full min-h-200px flex flex-col items-center justify-center border border-[var(--el-border-color)] rd-8px border-dashed bg-[var(--el-fill-color-blank)] px-24px py-32px text-center"
      >
        <p class="m-0 text-15px text-[var(--el-text-color-primary)] font-500">
          {{ mainPlaceholderTitle }}
        </p>
        <p
          class="m-0 mt-12px max-w-md text-13px text-[var(--el-text-color-secondary)] leading-relaxed"
        >
          {{ mainPlaceholderHint }}
        </p>
      </div>
    </div>
    <DocgenRulesDialog
      v-model:visible="docgenRulesVisible"
      :system-id="Number(systemAppId)"
      :column-id="runtimeColumnId"
      :column-name="runtimeNodeName"
    />
    <PublishDialog
      v-model="publishVisible"
      v-model:fullscreen="publishFullscreen"
      :kind="publishKind"
      :form-type="publishFormType"
      :form-name="publishFormName"
      :system-app-id="systemAppId"
      :column-id="publishColumnId"
      :form-id="publishFormId"
      :node-id="publishFormId"
    />
  </section>
</template>

<style scoped lang="scss">
.column-page__preview-wrap {
  min-height: 0;
}

// 仪表盘预览：让展示层绝对铺满预览区并在内部滚动，
// 避免透明壳 + chrome 浅灰底在左右露出来（像背景缺一块）。
.column-page__preview-wrap--dashboard {
  position: relative;
  overflow: hidden;

  :deep(.dashboard-page-display) {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    min-height: 0;
    overflow-x: hidden;
    overflow-y: auto;
  }
}

.column-page__preview-stage {
  position: relative;
  display: flex;
  flex: 1;
  flex-direction: column;
  min-height: 320px;
  overflow: hidden;
}

.column-page__preview-canvas-shell {
  flex: 1;
  min-height: 0;
  border-radius: 0;
  box-shadow: none;
}

.column-page__preview-skeleton {
  position: absolute;
  inset: 0;
  z-index: 1;
  display: flex;
  flex-direction: column;
  padding: var(--cube-form-preview-card-padding);
  pointer-events: none;
  transition: opacity 0.32s ease;
}

.column-page__preview-skeleton-notice,
.column-page__preview-skeleton-field,
.column-page__preview-skeleton-area {
  border-radius: var(--cube-ui-radius-md, 8px);
  background: linear-gradient(90deg, #eef1f5 0%, #f8fafc 45%, #eef1f5 90%);
  background-size: 220% 100%;
  animation: column-preview-shimmer 1.35s ease-in-out infinite;
}

.column-page__preview-skeleton-notice {
  flex: none;
  height: 44px;
  margin-bottom: 16px;
}

.column-page__preview-skeleton-grid {
  display: grid;
  flex: none;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 20px 14px;
}

.column-page__preview-skeleton-field {
  height: 36px;
  border-radius: var(--cube-ui-radius-sm, 6px);
}

.column-page__preview-skeleton-area {
  flex: 1;
  min-height: 96px;
  margin-top: 16px;
}

.column-page__preview-body,
.column-page__preview-empty {
  position: relative;
  z-index: 2;
}

.column-page__preview-body {
  height: 100%;
  min-height: 0;
}

.column-page__preview-empty {
  display: flex;
  flex: 1;
  align-items: center;
  justify-content: center;
  min-height: 280px;
  padding: 32px 24px;
}

.column-page__preview-mask {
  position: absolute;
  inset: 0;
  z-index: 3;

  :deep(.el-loading-mask) {
    transition: opacity 0.28s ease;
  }

  :deep(.el-loading-spinner) {
    margin-top: -18px;
  }

  :deep(.el-loading-text) {
    margin-top: 10px;
    color: var(--el-text-color-secondary);
    font-size: 13px;
    letter-spacing: 0.02em;
  }
}

.column-preview-reveal-enter-active {
  transition:
    opacity 0.38s ease,
    transform 0.38s ease;
}

.column-preview-reveal-enter-from {
  opacity: 0;
  transform: translateY(8px);
}

.column-preview-mask-enter-active,
.column-preview-mask-leave-active {
  transition: opacity 0.28s ease;
}

.column-preview-mask-enter-from,
.column-preview-mask-leave-to {
  opacity: 0;
}

@keyframes column-preview-shimmer {
  0% {
    background-position: 100% 0;
  }

  100% {
    background-position: -100% 0;
  }
}

.column-page__toolbar {
  margin: 0;
}

.column-page__toolbar-actions {
  display: flex;
  align-items: center;
  gap: 10px;
  margin-left: auto;
}

.column-page__preview-canvas-wrap {
  height: 100%;
  min-height: 0;
  overflow: auto;
}
</style>
