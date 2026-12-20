<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, shallowRef, watch } from 'vue';
import { ElMessage } from 'element-plus';
import { VueDraggable } from 'vue-draggable-plus';
import DesignerCanvasField from '../modules/canvas/designer-canvas-field.vue';
import { useCubeAiEntry } from '@/jdy2/cube-ai/ui'; // jdy2-cube-ai: shell import
import { useAiWorkspaceBridge } from '../composables/use-ai-workspace-bridge';
import { buildCanvasRevisionKeyFromFlatFields } from '../utils/canvas-fields-revision';
import { resolveDroppedSingletonRejection } from '../utils/field-placement-rules';
import type { FieldSchema, LayoutMode } from '../types/schema';

const NARROW_CANVAS_MAX_WIDTH = 920;

defineOptions({ name: 'DesignerCanvasShell' });

const CANVAS_AI_GUIDES = [
  { label: '隐患上报单', prompt: '生成一个隐患上报单' },
  { label: '安全巡检表', prompt: '生成一个安全巡检表' },
  { label: '危险作业申请单', prompt: '生成一个危险作业申请单' },
];

const props = defineProps<{
  fields: FieldSchema[];
  selectedId: string;
  layoutMode: LayoutMode;
  layoutCols: number;
}>();

const emit = defineEmits<{
  'update:fields': [value: FieldSchema[]];
  'update:selectedId': [value: string];
  rootCanvasAdd: [evt?: { newIndex?: number }];
  copy: [id: string];
  remove: [id: string];
}>();

const rootLocalFields = shallowRef<FieldSchema[]>([]);
const rootListDragging = ref(false);
const canvasWrapRef = ref<HTMLElement | null>(null);
const isNarrowCanvas = ref(false);
const emptyGuideDismissed = ref(false);
let canvasResizeObserver: ResizeObserver | null = null;

const { requestAiGenerate } = useAiWorkspaceBridge();

const effectiveLayoutCols = computed(() => (isNarrowCanvas.value ? 1 : props.layoutCols));
const isCanvasEmpty = computed(() => rootLocalFields.value.length === 0);
const { on: cubeAiOn } = useCubeAiEntry();
const showEmptyGuide = computed(() => isCanvasEmpty.value && !emptyGuideDismissed.value && !cubeAiOn.value);

function updateNarrowCanvasState(width: number): void {
  isNarrowCanvas.value = width < NARROW_CANVAS_MAX_WIDTH;
}

function syncRootLocalFromProps(): void {
  if (rootListDragging.value) return;
  rootLocalFields.value = [...props.fields];
}

function buildRootRevisionKey(fields: FieldSchema[]): string {
  const flat = fields.flatMap(function flatten(field, parentId: string | null = null) {
    const row = {
      id: field.id,
      label: field.label,
      type: field.type,
      parentId,
      required: field.required,
      layoutSpan: field.span,
      layoutSpanCustomized: field.spanCustomized,
      code: field.id,
    };
    const childRows = (field.children || []).flatMap((child) => flatten(child, field.id));
    return [row, ...childRows];
  });
  return buildCanvasRevisionKeyFromFlatFields(flat);
}

watch(
  () => buildRootRevisionKey(props.fields),
  () => {
    syncRootLocalFromProps();
  },
  { immediate: true },
);

watch(isCanvasEmpty, (empty) => {
  if (!empty) emptyGuideDismissed.value = false;
});

function onRootDragStart(): void {
  rootListDragging.value = true;
}

function onRootDragEnd(): void {
  rootListDragging.value = false;
  emit('update:fields', [...rootLocalFields.value]);
}

function onRootCanvasAddWrapped(evt?: { newIndex?: number }): void {
  /**
   * 撤回必须落在这份本地列表上：画布渲染的是 rootLocalFields，而回流靠 props 的 revision key 变化触发；
   * 若只从父级 state.fields 里删掉，加一个又减一个后 key 与落位前完全相同，watch 不会触发，
   * 本地列表就永久多留一个字段，随后任意一次拖拽结束又会把它写回父级。
   */
  const rejection = resolveDroppedSingletonRejection(rootLocalFields.value, evt?.newIndex);
  if (rejection) {
    rootLocalFields.value = rootLocalFields.value.filter((field) => field.id !== rejection.fieldId);
    emit('update:fields', [...rootLocalFields.value]);
    ElMessage.warning(rejection.message);
    return;
  }
  emit('update:fields', [...rootLocalFields.value]);
  emit('rootCanvasAdd', evt);
}

function dismissEmptyGuide(): void {
  emptyGuideDismissed.value = true;
}

async function handleCanvasAiGuide(prompt: string): Promise<void> {
  await requestAiGenerate(prompt);
}

onMounted(() => {
  const el = canvasWrapRef.value;
  if (!el || typeof ResizeObserver === 'undefined') {
    updateNarrowCanvasState(el?.clientWidth ?? window.innerWidth);
    window.addEventListener('resize', onWindowResizeForCanvas);
    return;
  }

  canvasResizeObserver = new ResizeObserver((entries) => {
    const entry = entries[0];
    if (!entry) return;
    updateNarrowCanvasState(entry.contentRect.width);
  });
  canvasResizeObserver.observe(el);
  updateNarrowCanvasState(el.clientWidth);
});

function onWindowResizeForCanvas(): void {
  updateNarrowCanvasState(canvasWrapRef.value?.clientWidth ?? window.innerWidth);
}

onUnmounted(() => {
  canvasResizeObserver?.disconnect();
  canvasResizeObserver = null;
  window.removeEventListener('resize', onWindowResizeForCanvas);
});
</script>

<template>
  <main class="form-designer__center">
    <div
      class="designer-canvas-shell"
      :class="[
        `layout-${props.layoutMode}`,
        `cols-${effectiveLayoutCols}`,
        { 'is-narrow': isNarrowCanvas, 'is-empty': isCanvasEmpty },
      ]"
    >
      <div
        ref="canvasWrapRef"
        class="designer-canvas-wrap fd-scrollable"
        :class="{ 'is-empty': isCanvasEmpty, 'is-narrow': isNarrowCanvas }"
      >
        <VueDraggable
          v-model="rootLocalFields"
          class="designer-canvas designer-canvas--grid12"
          group="form-widgets"
          handle=".drag-handle"
          item-key="id"
          revert-on-spill
          :animation="160"
          :empty-insert-threshold="120"
          ghost-class="designer-sortable-ghost"
          chosen-class="designer-sortable-chosen"
          drag-class="designer-sortable-drag"
          @start="onRootDragStart"
          @end="onRootDragEnd"
          @add="onRootCanvasAddWrapped"
        >
          <DesignerCanvasField
            v-for="field in rootLocalFields"
            :key="field.id"
            :field="field"
            :layout-cols="effectiveLayoutCols"
            :all-fields="rootLocalFields"
            parent-kind="root"
            :selected-id="props.selectedId"
            @select="emit('update:selectedId', $event)"
            @copy="emit('copy', $event)"
            @remove="emit('remove', $event)"
          />
        </VueDraggable>
        <div v-if="showEmptyGuide" class="designer-canvas__empty-atop">
          <div class="designer-canvas__ai-guide">
            <button
              type="button"
              class="designer-canvas__ai-guide-close"
              aria-label="关闭"
              @click="dismissEmptyGuide"
            >
              ×
            </button>
            <p class="designer-canvas__ai-guide-title">试试用 AI 生成表单</p>
            <p class="designer-canvas__ai-guide-desc">
              从左侧 AI 助手输入需求，或点击下面模板快速开始
            </p>
            <div class="designer-canvas__ai-guide-list">
              <button
                v-for="item in CANVAS_AI_GUIDES"
                :key="item.label"
                type="button"
                class="designer-canvas__ai-guide-btn"
                @click="handleCanvasAiGuide(item.prompt)"
              >
                {{ item.label }}
              </button>
            </div>
          </div>
        </div>
      </div>
    </div>
  </main>
</template>

<style scoped lang="scss">
.form-designer__center {
  min-height: 0;
  min-width: 0;
  height: 100%;
  flex: 1;
  display: flex;
  flex-direction: column;
  overflow: hidden;
  border: 1px solid var(--fd-border);
  border-radius: var(--fd-radius-md);
  background: #fff;
  padding: 0;
}

.designer-canvas-shell {
  --fd-canvas-cols: 3;
  --fd-canvas-gap-x: 12px;
  --fd-canvas-gap-y: 14px;
  height: 100%;
  flex: 1;
  min-height: 0;
  display: flex;
  flex-direction: column;
  border: none;
  border-radius: 0;
  background: transparent;
  padding: 0;
}

.designer-canvas-shell.cols-1 {
  --fd-canvas-cols: 1;
}

.designer-canvas-shell.cols-2 {
  --fd-canvas-cols: 2;
}

.designer-canvas-shell.cols-3 {
  --fd-canvas-cols: 3;
}

.designer-canvas-shell.cols-4 {
  --fd-canvas-cols: 4;
}

.designer-canvas-wrap {
  position: relative;
  height: 100%;
  flex: 1;
  min-height: 0;
  display: flex;
  flex-direction: column;
  overflow: auto;
  border: none;
  border-radius: 0;
  background: #fff;
}

.designer-canvas-wrap.is-empty {
  min-height: 300px;
  background: #fff;
}

.designer-canvas-shell.cols-1 .designer-canvas-wrap {
  width: 100%;
  max-width: none;
  margin: 0 auto;
  padding: 0 2px;
}

.designer-canvas-shell.cols-1 .designer-canvas {
  gap: 16px 0;
  padding: 8px 2px calc(8px + 100px);
}

.designer-canvas {
  position: relative;
  z-index: 1;
  display: grid;
  flex: 1 0 auto;
  min-height: 100%;
  align-content: start;
  padding: 12px 12px calc(12px + 100px);
  background: #fff;
}

.designer-canvas.designer-canvas--grid12 {
  grid-template-columns: repeat(12, minmax(0, 1fr));
  gap: var(--fd-canvas-gap-y) var(--fd-canvas-gap-x);
}

.designer-canvas :deep(.designer-sortable-ghost) {
  opacity: 1 !important;
  min-height: 52px;
  border-radius: 12px;
}

.designer-canvas :deep(.designer-sortable-ghost .canvas-field),
.designer-canvas :deep(.designer-sortable-chosen .canvas-field),
.designer-canvas :deep(.designer-sortable-drag .canvas-field) {
  transition: none !important;
}

.designer-canvas :deep(.designer-sortable-ghost .canvas-field) {
  min-height: 52px;
  border: 2px dashed var(--fd-primary, #7c9bff) !important;
  background: repeating-linear-gradient(
    -45deg,
    var(--fd-primary-soft, #f5f8ff),
    var(--fd-primary-soft, #f5f8ff) 8px,
    var(--fd-bg-welcome, #eef2ff) 8px,
    var(--fd-bg-welcome, #eef2ff) 16px
  ) !important;
  box-shadow: inset 0 0 0 1px var(--fd-primary-ring);
}

.designer-canvas :deep(.designer-sortable-chosen .canvas-field__actions),
.designer-canvas :deep(.designer-sortable-drag .canvas-field__actions) {
  opacity: 0;
}

.designer-canvas__empty-atop {
  position: absolute;
  inset: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  z-index: 2;
  pointer-events: none;
}

.designer-canvas__ai-guide {
  position: relative;
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 10px;
  width: min(100%, 520px);
  padding: 28px 32px 24px;
  border-radius: 12px;
  border: 1px dashed #b3d4ff;
  background: #fff;
  box-shadow: 0 2px 16px rgb(15 23 42 / 6%);
  pointer-events: auto;
}

.designer-canvas__ai-guide-close {
  position: absolute;
  top: 10px;
  right: 10px;
  display: flex;
  align-items: center;
  justify-content: center;
  width: 24px;
  height: 24px;
  padding: 0;
  border: none;
  border-radius: 6px;
  background: transparent;
  color: #c0c4cc;
  font-size: 18px;
  line-height: 1;
  cursor: pointer;
  transition:
    color 0.18s ease,
    background 0.18s ease;
}

.designer-canvas__ai-guide-close:hover {
  color: #909399;
  background: rgb(144 147 153 / 12%);
}

.designer-canvas__ai-guide-title {
  margin: 0;
  font-size: 15px;
  font-weight: 600;
  color: #303133;
  text-align: center;
}

.designer-canvas__ai-guide-desc {
  margin: 0;
  max-width: 360px;
  font-size: 12px;
  line-height: 1.6;
  color: #909399;
  text-align: center;
}

.designer-canvas__ai-guide-list {
  display: flex;
  flex-wrap: wrap;
  justify-content: center;
  gap: 8px;
  margin-top: 4px;
}

.designer-canvas__ai-guide-btn {
  border: 1px solid #dcdfe6;
  border-radius: 999px;
  padding: 6px 14px;
  background: #fff;
  color: #606266;
  font-size: 12px;
  line-height: 1.4;
  cursor: pointer;
  transition:
    border-color 0.18s ease,
    color 0.18s ease,
    background-color 0.18s ease;
}

.designer-canvas__ai-guide-btn:hover {
  border-color: #c0c4cc;
  color: #303133;
  background: #f5f7fa;
}
</style>
