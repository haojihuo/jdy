<script setup lang="ts">
import { computed, ref } from 'vue';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import { normalizeDateTypeFormat, resolveDateTimePlaceholder } from '../../../utils/date-display';
import type { FormRuntimeMode } from '../types';
import {
  type StrictDatePickerExpose,
  useStrictDateInputGuard,
} from '../utils/strict-date-input-guard';

defineOptions({ name: 'DateTimeControl' });

const props = defineProps<{
  field: FieldSchema;
  mode: FormRuntimeMode;
  readonly?: boolean;
  disabled?: boolean;
}>();

const model = defineModel<string | undefined>();

const pickerFormat = computed(() =>
  normalizeDateTypeFormat(String(props.field.specialSettings?.format)),
);

const pickerType = computed(() => {
  const fmt = pickerFormat.value;
  if (fmt === 'YYYY-MM') return 'month';
  if (fmt === 'YYYY-MM-DD') return 'date';
  return 'datetime';
});

const placeholder = computed(() =>
  resolveDateTimePlaceholder(pickerFormat.value, props.field.specialSettings?.placeholder),
);

const inputLocked = computed(
  () => props.disabled === true || props.readonly === true || props.mode === 'view',
);

const pickerRef = ref<StrictDatePickerExpose | null>(null);
const { rootRef, onPickerModel, onVisibleChange, onInput, onChange, onBlur, onKeydown } =
  useStrictDateInputGuard({
    pickerRef,
    fieldId: () => props.field.id,
    label: () => props.field.label,
    format: () => pickerFormat.value,
    disabled: () => inputLocked.value,
    multiple: false,
    getModel: () => model.value,
    setModel: (value) => {
      model.value = Array.isArray(value) ? '' : value;
    },
  });
</script>

<template>
  <div
    ref="rootRef"
    class="form-runtime-date-time-shell"
    @input.capture="onInput"
    @change.capture="onChange"
    @blur.capture="onBlur"
    @keydown.capture="onKeydown"
  >
    <ElDatePicker
      ref="pickerRef"
      class="form-runtime-date-time-control"
      :model-value="model ?? ''"
      :type="pickerType"
      :format="pickerFormat"
      :value-format="pickerFormat"
      :placeholder="placeholder"
      :disabled="inputLocked"
      @update:model-value="onPickerModel"
      @visible-change="onVisibleChange"
    />
  </div>
</template>

<style scoped lang="scss">
.form-runtime-date-time-shell {
  width: 100%;
  min-width: 0;
  max-width: 100%;
}

.form-runtime-date-time-control {
  box-sizing: border-box;
  width: 100%;
  min-width: 0;
  max-width: 100%;
  --el-date-editor-width: 100%;

  :deep(.el-input__wrapper) {
    box-sizing: border-box;
    width: 100%;
  }
}
</style>
