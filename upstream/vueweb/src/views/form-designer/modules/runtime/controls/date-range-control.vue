<script setup lang="ts">
import { computed, ref } from 'vue';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import {
  getDateRangeDefaultPlaceholder,
  normalizeDateTypeFormat,
} from '../../../utils/date-display';
import type { FormRuntimeMode } from '../types';
import {
  type StrictDatePickerExpose,
  useStrictDateInputGuard,
} from '../utils/strict-date-input-guard';

defineOptions({ name: 'DateRangeControl' });

const props = defineProps<{
  field: FieldSchema;
  mode: FormRuntimeMode;
  readonly?: boolean;
  disabled?: boolean;
}>();

const model = defineModel<string[] | undefined>();

const pickerFormat = computed(() =>
  normalizeDateTypeFormat(String(props.field.specialSettings?.format)),
);

const pickerType = computed(() => {
  const fmt = pickerFormat.value;
  if (fmt === 'YYYY-MM') return 'monthrange';
  if (fmt === 'YYYY-MM-DD') return 'daterange';
  return 'datetimerange';
});

const startPlaceholder = computed(() => {
  const raw = props.field.specialSettings?.startPlaceholder;

  if (typeof raw === 'string' && raw.trim()) return raw;
  return getDateRangeDefaultPlaceholder(pickerFormat.value, 'start');
});

const endPlaceholder = computed(() => {
  const raw = props.field.specialSettings?.endPlaceholder;

  if (typeof raw === 'string' && raw.trim()) return raw;
  return getDateRangeDefaultPlaceholder(pickerFormat.value, 'end');
});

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
    multiple: true,
    getModel: () => model.value,
    setModel: (value) => {
      model.value = Array.isArray(value) ? value : [];
    },
  });
</script>

<template>
  <div
    ref="rootRef"
    class="form-runtime-date-range-shell"
    @input.capture="onInput"
    @change.capture="onChange"
    @blur.capture="onBlur"
    @keydown.capture="onKeydown"
  >
    <ElDatePicker
      ref="pickerRef"
      class="form-runtime-date-range-control"
      :model-value="model ?? []"
      :type="pickerType"
      :format="pickerFormat"
      :value-format="pickerFormat"
      range-separator="至"
      :start-placeholder="startPlaceholder"
      :end-placeholder="endPlaceholder"
      :disabled="inputLocked"
      @update:model-value="onPickerModel"
      @visible-change="onVisibleChange"
    />
  </div>
</template>

<style scoped lang="scss">
.form-runtime-date-range-shell {
  width: 100%;
  min-width: 0;
  max-width: 100%;

  // 日期选择器根节点不继承作用域属性，只能从外壳往下命中；
  // 它本身就是 el-input__wrapper，不设 border-box 时左右内边距会撑出格子
  :deep(.el-date-editor.el-range-editor) {
    box-sizing: border-box;
    width: 100%;
    min-width: 0;
    max-width: 100%;
  }

  :deep(.el-range-input) {
    flex: 1;
    min-width: 0;
  }
}

.form-runtime-date-range-control {
  box-sizing: border-box;
  width: 100%;
  min-width: 0;
  max-width: 100%;
  --el-date-editor-width: 100%;

  :deep(.el-input__wrapper) {
    box-sizing: border-box;
    width: 100%;
  }

  :deep(.el-range-input) {
    flex: 1;
    min-width: 0;
  }
}
</style>
