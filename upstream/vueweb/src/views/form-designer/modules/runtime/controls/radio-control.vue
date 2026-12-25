<script setup lang="ts">
import { computed } from 'vue';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import { getRuntimeOptions } from '../utils/options';
import type { FormRuntimeMode } from '../types';

defineOptions({ name: 'RadioControl' });

const props = defineProps<{
  field: FieldSchema;
  mode: FormRuntimeMode;
  readonly?: boolean;
  disabled?: boolean;
}>();

const model = defineModel<unknown>();

const options = computed(() => getRuntimeOptions(props.field));

const direction = computed(() =>
  props.field.specialSettings?.direction === 'horizontal' ? 'horizontal' : 'vertical',
);

const optionColorEnabled = computed(() => Boolean(props.field.specialSettings?.enableOptionColor));

const OPTION_DEFAULT_COLORS = ['#f56c6c', '#e6a23c', '#67c23a'] as const;

function resolveOptionLabelStyle(index: number): Record<string, string> | undefined {
  if (!optionColorEnabled.value) return undefined;

  const raw = props.field.specialSettings?.options;
  const fromSchema =
    Array.isArray(raw) && raw[index] && typeof raw[index] === 'object'
      ? String((raw[index] as { color?: unknown }).color ?? '').trim()
      : '';

  const color = fromSchema || OPTION_DEFAULT_COLORS[index % OPTION_DEFAULT_COLORS.length];
  return color ? { color } : undefined;
}
</script>

<template>
  <ElRadioGroup
    v-model="model"
    class="form-runtime-radio-control"
    :class="[
      `form-runtime-radio-control--${direction}`,
      { 'form-runtime-radio-control--option-color': optionColorEnabled },
    ]"
    :data-mode="mode"
    :disabled="disabled"
  >
    <ElRadio v-for="(option, index) in options" :key="option.value" :label="option.value">
      <span
        class="form-runtime-radio-control__option-label"
        :class="{ 'form-runtime-radio-control__option-label--color': optionColorEnabled }"
        :style="resolveOptionLabelStyle(index)"
      >
        {{ option.label }}
      </span>
    </ElRadio>
  </ElRadioGroup>
</template>

<style scoped lang="scss">
.form-runtime-radio-control {
  display: flex;
  flex-wrap: wrap;
  gap: 8px 16px;
  width: 100%;
  min-width: 0;
  max-width: 100%;
  /* 组件库把组字号清成 0，这里恢复，避免图标和文字被压扁 */
  font-size: var(--el-font-size-base, 14px);
  line-height: 1.4;

  :deep(.el-radio) {
    height: auto;
    max-width: 100%;
    min-width: 0;
    white-space: normal;
    align-items: flex-start;
  }

  :deep(.el-radio__input) {
    flex: none;
    margin-top: 3px;
  }

  :deep(.el-radio__inner) {
    flex: none;
    width: var(--el-radio-input-width, 14px);
    height: var(--el-radio-input-height, 14px);
  }

  :deep(.el-radio__label) {
    min-width: 0;
    line-height: 1.4;
    white-space: normal;
    overflow-wrap: anywhere;
  }
}

.form-runtime-radio-control--vertical {
  flex-direction: column;
  align-items: flex-start;
}

.form-runtime-radio-control--horizontal {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(min(100%, 96px), 1fr));
  align-items: start;
  justify-items: stretch;

  :deep(.el-radio) {
    width: 100%;
    margin-right: 0;
  }
}

/* Preview Theme：选项视觉；.is-disabled 用于 preview 下 field.readonly，与复选框组只读一致 */
.form-runtime-radio-control[data-mode='preview'] {
  gap: 8px 12px;

  :deep(.el-radio) {
    margin-right: 0;
    height: auto;
  }

  :deep(.el-radio__label) {
    font-size: 13px;
    line-height: 1.4;
  }

  :deep(.el-radio:not(.is-disabled) .el-radio__label) {
    color: #1f2937;
  }

  :deep(.el-radio.is-disabled) {
    cursor: default;
    opacity: 1;
  }

  :deep(.el-radio.is-disabled .el-radio__label) {
    color: inherit;
    cursor: default;
  }

  :deep(.el-radio.is-disabled .el-radio__inner) {
    background-color: var(--el-fill-color-blank, #fff);
    border-color: #d9e2f2;
    cursor: default;
  }

  :deep(.el-radio.is-disabled.is-checked .el-radio__inner) {
    background-color: #409eff;
    border-color: #409eff;
  }

  :deep(.el-radio.is-disabled.is-checked .el-radio__inner::after) {
    background-color: var(--el-color-white, #fff);
  }

  &.form-runtime-radio-control--option-color {
    :deep(.el-radio.is-disabled .form-runtime-radio-control__option-label--color) {
      opacity: 0.72;
    }
  }
}
</style>
