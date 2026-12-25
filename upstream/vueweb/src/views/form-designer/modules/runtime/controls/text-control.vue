<script setup lang="ts">
import { computed, ref } from 'vue';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import { getTextMaxLength } from '@/views/form-designer/utils/text-length-validation';
import type { FormRuntimeMode } from '../types';

defineOptions({ name: 'TextControl' });

const props = defineProps<{
  field: FieldSchema;
  mode: FormRuntimeMode;
  readonly?: boolean;
  disabled?: boolean;
}>();

const model = defineModel<string | number | undefined>();

const placeholder = computed(() => {
  const raw = props.field.specialSettings?.placeholder;
  return typeof raw === 'string' && raw.trim() ? raw : '请输入';
});

/** 与设计器画布「最大长度 N 字」提示口径一致：未配置时按 50 */
const maxLength = computed(() => getTextMaxLength(props.field));
const limitExceeded = ref(false);

function rejectInsertion(event: Event, inserted: string | null): void {
  if (inserted === null || maxLength.value === undefined) return;
  const input = event.target;
  if (!(input instanceof HTMLInputElement)) return;
  const nextLength =
    input.value.length -
    ((input.selectionEnd ?? 0) - (input.selectionStart ?? 0)) +
    inserted.length;
  if (nextLength > maxLength.value) {
    event.preventDefault();
    limitExceeded.value = true;
  }
}

function onBeforeInput(event: InputEvent): void {
  if (!event.isComposing && event.inputType.startsWith('insert'))
    rejectInsertion(event, event.data);
}

function onPaste(event: ClipboardEvent): void {
  rejectInsertion(event, event.clipboardData?.getData('text') ?? null);
}

function onInput(value: string): void {
  limitExceeded.value = maxLength.value !== undefined && value.length > maxLength.value;
  if (!limitExceeded.value) model.value = value;
}

function onBlur(): void {
  limitExceeded.value =
    maxLength.value !== undefined && String(model.value ?? '').length > maxLength.value;
}
</script>

<template>
  <div class="form-runtime-text-control">
    <ElInput
      :model-value="model"
      :placeholder="placeholder"
      :maxlength="maxLength"
      :disabled="disabled"
      :readonly="readonly"
      clearable
      @update:model-value="onInput"
      @beforeinput="onBeforeInput"
      @paste="onPaste"
      @blur="onBlur"
    />
    <div v-if="limitExceeded" class="form-runtime-text-control__hint" role="status">
      最多输入 {{ maxLength }} 个字符
    </div>
  </div>
</template>

<style scoped lang="scss">
.form-runtime-text-control {
  width: 100%;
  min-width: 0;
}
.form-runtime-text-control__hint {
  margin-top: 4px;
  color: var(--el-color-danger);
  font-size: 12px;
  line-height: 1.5;
}
</style>
