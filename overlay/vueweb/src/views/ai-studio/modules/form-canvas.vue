<script setup lang="ts">
import { computed, nextTick, onMounted, onUpdated, reactive, ref, watch } from 'vue';
import { ElAlert, ElEmpty } from 'element-plus';
import type { AiField, AiFormDocument } from '@/service/api/ai-generator';
import FormRuntime from '@/views/form-designer/modules/runtime/form-runtime.vue';
import type { FormSchema } from '@/views/form-designer/types/schema';
import FieldInspector from './field-inspector.vue';

defineOptions({ name: 'AiStudioFormCanvas' });

const props = defineProps<{
  document: AiFormDocument | null;
  /** 这张表单生成失败时的原因 */
  failure: string;
  /** 当前选中的字段 id */
  selectedIds: string[];
  fieldTypeLabels: Record<string, string>;
  formNames: Record<string, string>;
}>();

const emit = defineEmits<{
  (e: 'select', fieldIds: string[]): void;
}>();

const fields = computed<AiField[]>(() => props.document?.fieldSchema ?? []);

/** 蓝图里的表单文档就是设计器保存的那份 schema，直接喂给运行时 */
const schema = computed<FormSchema | null>(() =>
  props.document ? (props.document as unknown as FormSchema) : null,
);

/**
 * 预览用的表单值。
 *
 * 用 preview 而不是 view：view 会把下拉框渲染成一行文字，用户看不到有哪些
 * 选项；preview 控件都能点开，只是没有提交按钮 —— 运行时在 preview 下本来就
 * 不暴露操作入口，所以这里填什么都不会落库。
 */
const model = reactive<Record<string, unknown>>({});

const modelBinding = computed<Record<string, unknown>>({
  get: () => model,
  set: (value) => {
    for (const key of Object.keys(model)) Reflect.deleteProperty(model, key);
    Object.assign(model, value);
  },
});

const canvasRef = ref<HTMLElement>();

/**
 * 让控件按表单里的顺序一个个浮现。
 *
 * 模型其实是一次性吐出整份 JSON 的，但对用户来说「一张表单凭空出现」和「一个个
 * 字段落位」是两种观感 —— 后者看得出它在替你排版。
 *
 * 用 Web Animations 而不是 CSS 类：动画要在每次换表单时重放，靠加类得先强制
 * 一次重排把上一次的动画清掉，而 element.animate 每次调用本来就是新的一条。
 */
function revealFields(): void {
  const root = canvasRef.value;
  if (!root || typeof root.animate !== 'function') return;

  root.querySelectorAll<HTMLElement>('[data-field-id]').forEach((el, index) => {
    el.animate(
      [
        { opacity: 0, transform: 'translateY(8px)' },
        { opacity: 1, transform: 'none' },
      ],
      {
        duration: 240,
        // 封顶：七八十个字段的表单不该让人等两秒才看全
        delay: Math.min(index * 42, 1400),
        easing: 'ease-out',
        fill: 'backwards',
      },
    );
  });
}

/** 换表单就清掉上一张的试填值，否则同名字段 id 会把旧值带过去 */
watch(
  () => props.document,
  async () => {
    for (const key of Object.keys({ ...model })) Reflect.deleteProperty(model, key);
    await nextTick();
    revealFields();
  },
);

/**
 * 把选中态画到运行时渲染出来的字段块上。
 *
 * 运行时组件不认识「AI 选区」这个概念，也不该认识 —— 它只在每个字段块上留了
 * data-field-id。这里按 id 给对应的 DOM 加个类，比给运行时开一个只有工作台用的
 * prop 干净。
 */
function paintSelection(): void {
  const root = canvasRef.value;
  if (!root) return;
  const on = new Set(props.selectedIds);
  root.querySelectorAll<HTMLElement>('[data-field-id]').forEach((el) => {
    el.classList.toggle('ai-field-selected', on.has(el.dataset.fieldId ?? ''));
  });
}

watch(
  () => [props.selectedIds, props.document] as const,
  () => {
    nextTick(paintSelection);
  },
  { deep: true },
);

onMounted(() => {
  paintSelection();
  revealFields();
});
// 运行时自己重渲染（联动显隐、子表加行）会丢掉手动加的类，更新后补一次
onUpdated(paintSelection);

/**
 * 点字段块选中，Ctrl / Shift + 点加选。
 *
 * 监听的是冒泡到画布上的点击：下拉框的选项面板挂在 body 下，点选项不会冒到
 * 这里，所以用户可以正常点开下拉看选项，而不会被当成「切换选区」。
 */
function onCanvasClick(event: MouseEvent): void {
  const target = event.target as HTMLElement | null;
  const block = target?.closest<HTMLElement>('[data-field-id]');
  if (!block || !canvasRef.value?.contains(block)) return;

  const id = block.dataset.fieldId ?? '';
  if (!id) return;

  const additive = event.ctrlKey || event.metaKey || event.shiftKey;
  const current = new Set(props.selectedIds);

  if (!additive) {
    emit('select', current.has(id) && props.selectedIds.length === 1 ? [] : [id]);
    return;
  }

  if (current.has(id)) current.delete(id);
  else current.add(id);
  emit('select', [...current]);
}
</script>

<template>
  <div class="ai-form-canvas h-full min-h-0 flex overflow-hidden">
    <div class="min-w-0 flex flex-col flex-1 overflow-hidden">
      <ElAlert v-if="failure" type="error" :closable="false" show-icon class="m-3 mb-0 shrink-0">
        <template #title>这张表单没有生成成功</template>
        {{ failure }}
      </ElAlert>

      <ElEmpty
        v-if="!fields.length || !schema"
        class="m-auto"
        :description="
          document ? '这张表单还没有字段' : '目录确认后开始生成，做好的表单会出现在这里'
        "
        :image-size="70"
      />

      <div v-else class="min-h-0 flex-1 overflow-y-auto p-3">
        <p class="ai-form-canvas__hint m-0 mb-2.5 rd-6px px-2.5 py-1.5 text-12px">
          这是单据发布后的实际样子。每一项都可以点开试用，但不会保存；点一下选中，按住 Ctrl
          可多选，右侧看它记什么、谁来填，左侧对话里说要怎么改。
        </p>

        <div class="cube-form-preview-chrome">
          <div class="cube-form-preview-shell rd-8px">
            <div
              ref="canvasRef"
              class="cube-form-preview-canvas ai-form-canvas__runtime"
              @click="onCanvasClick"
            >
              <FormRuntime v-model="modelBinding" :schema="schema" mode="preview" />
            </div>
          </div>
        </div>
      </div>
    </div>

    <FieldInspector
      class="ai-form-canvas__inspector w-300px shrink-0"
      :fields="fields"
      :selected-ids="selectedIds"
      :field-type-labels="fieldTypeLabels"
      :form-names="formNames"
      @select="(ids) => emit('select', ids)"
    />
  </div>
</template>

<style scoped lang="scss">
.ai-form-canvas__hint {
  border: 1px solid var(--ai-line);
  background: var(--el-bg-color);
  color: var(--el-text-color-secondary);
  line-height: 1.7;
}

.ai-form-canvas__inspector {
  border-left: 1px solid var(--ai-line);
}

.ai-form-canvas__runtime {
  :deep(.form-runtime-grid-item) {
    position: relative;
    border-radius: 6px;
    outline: 2px solid transparent;
    outline-offset: 6px;
    transition:
      outline-color 0.15s,
      background-color 0.15s;
  }

  :deep(.form-runtime-grid-item .el-form-item__label) {
    cursor: pointer;
  }

  :deep(.form-runtime-grid-item:hover) {
    outline-color: var(--el-color-primary-light-5);
  }

  :deep(.form-runtime-grid-item.ai-field-selected) {
    outline-color: var(--el-color-primary);
    background: var(--el-color-primary-light-9);
    box-shadow: 0 0 0 6px var(--el-color-primary-light-9);
  }
}
</style>
