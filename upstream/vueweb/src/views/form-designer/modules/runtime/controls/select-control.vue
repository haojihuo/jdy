<script setup lang="ts">
import { computed } from 'vue';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import {
  getRuntimeOptions,
  isRuntimeOptionColorEnabled,
  resolveRuntimeOptionLabelStyle,
  resolveRuntimeOptionLabelStyleByValue,
} from '../utils/options';
import type { FormRuntimeMode } from '../types';

defineOptions({ name: 'SelectControl' });

const props = defineProps<{
  field: FieldSchema;
  mode: FormRuntimeMode;
  readonly?: boolean;
  disabled?: boolean;
}>();

const model = defineModel<unknown>();

const options = computed(() => getRuntimeOptions(props.field));

const placeholder = computed(() => {
  const raw = props.field.specialSettings?.placeholder;
  return typeof raw === 'string' && raw.trim() ? raw : '请选择';
});

const optionColorEnabled = computed(() => isRuntimeOptionColorEnabled(props.field));

const isReadonlyDisplay = computed(() => Boolean(props.readonly || props.disabled));

function resolveOptionDisplayLabel(value: unknown): string {
  const valueKey = String(value ?? '');
  if (!valueKey) return '';
  return options.value.find((option) => option.value === valueKey)?.label ?? valueKey;
}
</script>

<template>
  <div
    class="form-runtime-select-control"
    :class="{
      'form-runtime-select-control--option-color': optionColorEnabled,
      'form-runtime-select-control--readonly': isReadonlyDisplay,
    }"
    :data-mode="mode"
  >
    <div v-if="isReadonlyDisplay" class="form-runtime-select-control__readonly-value">
      <span
        class="form-runtime-select-control__readonly-label"
        :class="{ 'form-runtime-select-control__readonly-label--color': optionColorEnabled }"
        :style="resolveRuntimeOptionLabelStyleByValue(field, model)"
      >
        {{ resolveOptionDisplayLabel(model) || placeholder }}
      </span>
    </div>
    <ElSelect
      v-else
      v-model="model"
      class="form-runtime-select-control__select"
      :placeholder="placeholder"
      clearable
    >
      <template v-if="optionColorEnabled" #label="{ label, value }">
        <span
          class="form-runtime-select-control__selected-label"
          :class="{ 'form-runtime-select-control__selected-label--color': optionColorEnabled }"
          :style="resolveRuntimeOptionLabelStyleByValue(field, value)"
        >
          {{ label }}
        </span>
      </template>
      <ElOption
        v-for="(option, index) in options"
        :key="option.value"
        :label="option.label"
        :value="option.value"
      >
        <span
          class="form-runtime-select-control__option-label"
          :style="resolveRuntimeOptionLabelStyle(field, index)"
        >
          {{ option.label }}
        </span>
      </ElOption>
    </ElSelect>
  </div>
</template>

<style scoped lang="scss">
.form-runtime-select-control {
  width: 100%;
}

.form-runtime-select-control__select {
  width: 100%;
}

.form-runtime-select-control--readonly {
  .form-runtime-select-control__readonly-value {
    min-height: 32px;
    display: flex;
    align-items: center;
    padding: 0 11px;
    border-radius: var(--el-border-radius-base, 4px);
    background: var(--el-fill-color-blank, #fff);
    box-shadow: var(--cube-form-control-inset-shadow, 0 0 0 1px #e5e7eb inset);
  }

  .form-runtime-select-control__readonly-label {
    font-size: 13px;
    line-height: 1.4;
    color: var(--el-text-color-regular, #606266);
  }

  &.form-runtime-select-control--option-color {
    .form-runtime-select-control__readonly-label--color {
      opacity: 0.72;
    }
  }
}

/* Preview Theme：字号与间距 */
.form-runtime-select-control[data-mode='preview'].form-runtime-select-control--readonly {
  .form-runtime-select-control__readonly-label {
    font-size: 13px;
  }
}
</style>
