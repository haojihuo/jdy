<script setup lang="ts">
import { computed } from 'vue';
import { ElInputNumber } from 'element-plus';

/**
 * 金额输入：界面按「元」输入，v-model 是「分」（市场与 billing 一律用分）。
 *   <MoneyInput v-model="form.price_cents" :min="0" />
 */
defineOptions({ name: 'MoneyInput' });

const props = withDefaults(
  defineProps<{ modelValue?: number | null; min?: number; max?: number; disabled?: boolean; placeholder?: string; size?: 'small' | 'default' | 'large' }>(),
  { modelValue: null, min: 0, max: undefined, disabled: false, placeholder: '金额（元）', size: 'default' },
);
const emit = defineEmits<{ 'update:modelValue': [v: number | null]; change: [v: number | null] }>();

const yuan = computed<number | undefined>({
  get: () => (props.modelValue === null || props.modelValue === undefined ? undefined : props.modelValue / 100),
  set: (v) => {
    const cents = v === null || v === undefined || !Number.isFinite(v) ? null : Math.round(Number(v) * 100);
    emit('update:modelValue', cents);
    emit('change', cents);
  },
});
</script>

<template>
  <ElInputNumber
    v-model="yuan"
    :min="min / 100"
    :max="max === undefined ? undefined : max / 100"
    :precision="2"
    :step="100"
    :disabled="disabled"
    :placeholder="placeholder"
    :size="size"
    controls-position="right"
    class="money-input"
  />
</template>

<style scoped lang="scss">
.money-input {
  width: 180px;
}
</style>
