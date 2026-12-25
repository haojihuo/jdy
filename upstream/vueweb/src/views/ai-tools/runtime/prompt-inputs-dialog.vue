<script setup lang="ts">
import { ref, watch } from 'vue';
import { ElButton, ElDialog, ElInput, ElInputNumber, ElOption, ElSelect, ElSwitch } from 'element-plus';
import type { AiParamSpec } from '@/service/api/ai-tools';
import NoSecret from '../shared/no-secret.vue';

/**
 * 运行时输入：绑定里标成「运行时输入」的入参，在点按钮 / 提交前先弹一个小表单让填表人补一句。
 * 只支持文本 / 数字 / 选项 / 是否这类能手敲的类型；图片附件类不会出现在这里（设计器里不给选）。
 */

defineOptions({ name: 'AiPromptInputsDialog' });

const props = defineProps<{
  visible: boolean;
  title: string;
  specs: AiParamSpec[];
}>();

const emit = defineEmits<{
  (e: 'update:visible', v: boolean): void;
  (e: 'submit', values: Record<string, unknown>): void;
  (e: 'cancel'): void;
}>();

const values = ref<Record<string, unknown>>({});

function emptyFor(s: AiParamSpec): unknown {
  if (s.type === 'multi_enum') return [];
  if (s.type === 'boolean') return false;
  if (s.type === 'number') return undefined;
  return '';
}

watch(
  () => props.visible,
  (v) => {
    if (!v) return;
    const next: Record<string, unknown> = {};
    for (const s of props.specs) next[s.key] = s.default ?? emptyFor(s);
    values.value = next;
  },
  { immediate: true },
);

const numberOf = (key: string) => values.value[key] as number | undefined;
const textOf = (key: string) => String(values.value[key] ?? '');
const boolOf = (key: string) => Boolean(values.value[key]);
const selectOf = (key: string) => values.value[key] as string | string[] | undefined;
function set(key: string, v: unknown) {
  values.value = { ...values.value, [key]: v };
}

function isBlank(v: unknown): boolean {
  return v === undefined || v === null || v === '' || (Array.isArray(v) && !v.length);
}

function missing(): string | null {
  return props.specs.find((s) => s.required && isBlank(values.value[s.key]))?.label ?? null;
}

function submit() {
  if (missing()) return;
  emit('submit', { ...values.value });
  emit('update:visible', false);
}

function cancel() {
  emit('cancel');
  emit('update:visible', false);
}
</script>

<template>
  <ElDialog :model-value="visible" :title="title" width="480px" append-to-body destroy-on-close @update:model-value="(v: boolean) => (v ? undefined : cancel())">
    <div v-for="s in specs" :key="s.key" class="ai-prompt-row">
      <div class="ai-prompt-row__label">
        {{ s.label }}
        <span v-if="s.required" class="ai-prompt-row__required">*</span>
        <div v-if="s.description" class="ai-prompt-row__hint">{{ s.description }}</div>
      </div>
      <ElInputNumber
        v-if="s.type === 'number'"
        :model-value="numberOf(s.key)"
        controls-position="right"
        class="w-full"
        @update:model-value="(v: number | undefined) => set(s.key, v)"
      />
      <ElSwitch v-else-if="s.type === 'boolean'" :model-value="boolOf(s.key)" @update:model-value="(v: unknown) => set(s.key, Boolean(v))" />
      <ElSelect
        v-else-if="s.type === 'enum' || s.type === 'multi_enum'"
        :model-value="selectOf(s.key)"
        :multiple="s.type === 'multi_enum'"
        class="w-full"
        placeholder="请选择"
        @update:model-value="(v: unknown) => set(s.key, v)"
      >
        <ElOption v-for="o in s.enum ?? []" :key="o" :label="o" :value="o" />
      </ElSelect>
      <ElInput
        v-else
        :model-value="textOf(s.key)"
        :type="s.type === 'long_text' ? 'textarea' : 'text'"
        :autosize="s.type === 'long_text' ? { minRows: 3, maxRows: 8 } : undefined"
        :placeholder="s.description || `请输入${s.label}`"
        @update:model-value="(v: string) => set(s.key, v)"
      />
    </div>
    <NoSecret v-if="specs.some((s) => !['number', 'boolean', 'enum', 'multi_enum'].includes(s.type))" />
    <template #footer>
      <ElButton @click="cancel">取消</ElButton>
      <ElButton type="primary" :disabled="Boolean(missing())" @click="submit">继续</ElButton>
    </template>
  </ElDialog>
</template>

<style scoped lang="scss">
.ai-prompt-row {
  margin-bottom: 14px;
}

.ai-prompt-row__label {
  margin-bottom: 6px;
  font-size: 13px;
  font-weight: 500;
}

.ai-prompt-row__required {
  color: var(--el-color-danger);
}

.ai-prompt-row__hint {
  font-size: 12px;
  font-weight: 400;
  color: var(--el-text-color-placeholder);
}
</style>
