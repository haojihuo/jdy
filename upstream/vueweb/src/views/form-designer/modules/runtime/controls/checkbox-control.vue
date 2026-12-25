<script setup lang="ts">
import { computed } from 'vue';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import type { FormRuntimeMode } from '../types';
import {
  getRuntimeOptions,
  isRuntimeOptionColorEnabled,
  resolveRuntimeOptionLabelStyle,
} from '../utils/options';

defineOptions({ name: 'CheckboxControl' });

const props = defineProps<{
  field: FieldSchema;
  mode: FormRuntimeMode;
  readonly?: boolean;
  disabled?: boolean;
}>();

const model = defineModel<unknown[] | undefined>();

const options = computed(() => getRuntimeOptions(props.field));

const direction = computed(() =>
  props.field.specialSettings?.direction === 'horizontal' ? 'horizontal' : 'vertical',
);

const optionColorEnabled = computed(() => isRuntimeOptionColorEnabled(props.field));
</script>

<template>
  <ElCheckboxGroup
    v-model="model"
    class="form-runtime-checkbox-control"
    :class="[
      `form-runtime-checkbox-control--${direction}`,
      { 'form-runtime-checkbox-control--option-color': optionColorEnabled },
    ]"
    :data-mode="mode"
    :disabled="disabled"
  >
    <ElCheckbox v-for="(option, index) in options" :key="option.value" :label="option.value">
      <span
        class="form-runtime-checkbox-control__option-label"
        :class="{ 'form-runtime-checkbox-control__option-label--color': optionColorEnabled }"
        :style="resolveRuntimeOptionLabelStyle(field, index)"
      >
        {{ option.label }}
      </span>
    </ElCheckbox>
  </ElCheckboxGroup>
</template>

<style scoped lang="scss">
.form-runtime-checkbox-control {
  display: flex;
  flex-wrap: wrap;
  gap: 8px 16px;
  width: 100%;
  min-width: 0;
  max-width: 100%;
  /* 组件库把组字号和行高清成 0，这里恢复，避免图标和文字被压扁 */
  font-size: var(--el-font-size-base, 14px);
  line-height: 1.4;

  :deep(.el-checkbox) {
    height: auto;
    max-width: 100%;
    min-width: 0;
    white-space: normal;
    align-items: flex-start;
  }

  :deep(.el-checkbox__input) {
    flex: none;
    margin-top: 3px;
  }

  :deep(.el-checkbox__inner) {
    flex: none;
    width: var(--el-checkbox-input-width, 14px);
    height: var(--el-checkbox-input-height, 14px);
  }

  :deep(.el-checkbox__label) {
    min-width: 0;
    line-height: 1.4;
    white-space: normal;
    overflow-wrap: anywhere;
  }
}

.form-runtime-checkbox-control--vertical {
  flex-direction: column;
  align-items: flex-start;
}

.form-runtime-checkbox-control--horizontal {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(min(100%, 96px), 1fr));
  align-items: start;
  justify-items: stretch;

  :deep(.el-checkbox) {
    width: 100%;
    margin-right: 0;
  }
}

/* Preview Theme：选项视觉；.is-disabled 用于 preview 下 field.readonly / 公式字段，避免 Element Plus 灰态 */
.form-runtime-checkbox-control[data-mode='preview'] {
  gap: 8px 12px;

  :deep(.el-checkbox) {
    margin-right: 0;
    height: auto;
  }

  :deep(.el-checkbox__label) {
    font-size: 13px;
    line-height: 1.4;
    color: #1f2937;
  }

  :deep(.el-checkbox.is-disabled) {
    cursor: default;
  }

  :deep(.el-checkbox.is-disabled .el-checkbox__label) {
    color: inherit;
    cursor: default;
  }

  :deep(.el-checkbox.is-disabled .el-checkbox__inner) {
    background-color: var(--el-fill-color-blank, #fff);
    border-color: #d9e2f2;
    cursor: default;
  }

  :deep(.el-checkbox.is-disabled.is-checked .el-checkbox__inner) {
    background-color: #409eff;
    border-color: #409eff;
  }

  :deep(.el-checkbox.is-disabled.is-checked .el-checkbox__inner::after) {
    border-color: var(--el-color-white, #fff);
  }

  &.form-runtime-checkbox-control--option-color {
    :deep(.el-checkbox.is-disabled .form-runtime-checkbox-control__option-label--color) {
      opacity: 1;
    }
  }
}
</style>
