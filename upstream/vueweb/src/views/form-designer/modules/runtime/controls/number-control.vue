<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElInput, ElMessage } from 'element-plus';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import {
  NUMBER_MAX_SIGNIFICANT_DIGITS,
  exceedsNumberDigitLimit,
  fixNumberTextDecimals,
  isNumberText,
  normalizeNumberText,
  shiftNumberText,
} from '../../../utils/number-text';
import type { FormRuntimeMode } from '../types';

defineOptions({ name: 'NumberControl' });
const props = defineProps<{
  field: FieldSchema;
  mode: FormRuntimeMode;
  readonly?: boolean;
  disabled?: boolean;
}>();
const model = defineModel<number | string | undefined>();
const settings = computed(() => props.field.specialSettings ?? {});
const percent = computed(() => settings.value.numberFormat === 'percent');
const focused = ref(false);
const displayText = ref('');
const limitExceeded = ref(false);
const placeholder = computed(() => String(settings.value.placeholder || '请输入数字'));
function editableText(): string {
  const value = model.value;
  if (value === undefined || value === null || value === '') return '';
  const text = normalizeNumberText(String(value));
  return percent.value ? normalizeNumberText(shiftNumberText(text, 2)) : text;
}
function formattedText(): string {
  let text = editableText();
  if (!text) return '';
  if (settings.value.keepDecimalDigits) {
    const digits = Math.min(6, Math.max(0, Math.trunc(Number(settings.value.precision) || 0)));
    // 只影响展示：按小数位四舍五入并补零，存储值不舍入；聚焦后恢复原始文本。
    text = fixNumberTextDecimals(text, digits);
  }
  if (settings.value.showThousandsSeparator && !percent.value && !/[eE]/.test(text)) {
    const [integer, fraction] = text.split('.');
    text =
      integer.replace(/\B(?=(\d{3})+(?!\d))/g, ',') +
      (fraction === undefined ? '' : `.${fraction}`);
  }
  return percent.value ? `${text}%` : text;
}
watch(
  () => [model.value, percent.value, settings.value.showThousandsSeparator],
  () => {
    if (!focused.value) displayText.value = formattedText();
  },
  { immediate: true },
);
function onFocus() {
  focused.value = true;
  displayText.value = editableText();
}
function onInput(value: string) {
  const text = value.replace(/,/g, '').replace(/%$/, '');
  // 超限输入和粘贴均拒绝，保留上一次内容，不在失焦时弹出提示。
  limitExceeded.value = exceedsNumberDigitLimit(text);
  if (limitExceeded.value) return;
  displayText.value = value;
  if (!text) model.value = undefined;
  else if (isNumberText(text) && !exceedsNumberDigitLimit(text)) {
    model.value = normalizeNumberText(percent.value ? shiftNumberText(text, -2) : text);
  }
}
function onBlur() {
  const text = displayText.value.replace(/,/g, '').replace(/%$/, '');
  if (text && !isNumberText(text)) {
    ElMessage.warning({ message: '请输入有效数字。', grouping: true });
  }
  focused.value = false;
  displayText.value = formattedText();
  limitExceeded.value = exceedsNumberDigitLimit(editableText());
}
</script>

<template>
  <div class="form-runtime-number-control">
    <ElInput
      :model-value="displayText"
      :data-mode="mode"
      inputmode="decimal"
      :placeholder="placeholder"
      :disabled="disabled"
      :readonly="readonly"
      @focus="onFocus"
      @blur="onBlur"
      @update:model-value="onInput"
    />
    <div v-if="limitExceeded" class="form-runtime-number-control__hint" role="status">
      最多输入 {{ NUMBER_MAX_SIGNIFICANT_DIGITS }} 位有效数字
    </div>
  </div>
</template>

<style scoped lang="scss">
.form-runtime-number-control {
  width: 100%;
  min-width: 0;
  &__hint {
    margin-top: 4px;
    color: var(--el-color-danger);
    font-size: 12px;
    line-height: 1.5;
  }
  :deep(.el-input__inner) {
    text-align: left;
  }
}
</style>
