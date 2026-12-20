<script setup lang="ts">
import { computed } from 'vue';
import { ElCheckbox, ElOption, ElSelect } from 'element-plus';
import type { FieldSchema } from '../../../types/schema';
import { buildNumberFormatSwitchPatch } from '../../../utils/number-percent-format';
import PropertyNumberInput from '../shared/property-number-input.vue';

defineOptions({ name: 'PropNumberFormat' });

const props = defineProps<{
  field: FieldSchema;
  updateValue: (path: string, value: unknown) => void;
}>();

const formatOptions = [
  { label: '数值', value: 'number' },
  { label: '百分比', value: 'percent' },
] as const;

const numberFormat = computed({
  get: () => {
    const v = String(props.field.specialSettings.numberFormat ?? 'number');
    return v === 'percent' ? 'percent' : 'number';
  },
  set: (v: string) => {
    const patch = buildNumberFormatSwitchPatch(
      props.field.specialSettings,
      v === 'percent' ? 'percent' : 'number',
    );
    for (const [key, value] of Object.entries(patch)) {
      props.updateValue(`specialSettings.${key}`, value);
    }
  },
});

const keepDecimalDigits = computed({
  get: () => Boolean(props.field.specialSettings.keepDecimalDigits),
  set: (v: boolean) => {
    props.updateValue('specialSettings.keepDecimalDigits', v);
  },
});

const showThousandsSeparator = computed({
  get: () => Boolean(props.field.specialSettings.showThousandsSeparator),
  set: (v: boolean) => {
    props.updateValue('specialSettings.showThousandsSeparator', v);
  },
});

const isPercent = computed(() => numberFormat.value === 'percent');

const precision = computed({
  get: () => Math.min(6, Math.max(0, Number(props.field.specialSettings.precision ?? 0))),
  set: (v: number | undefined) => {
    const n = Math.min(6, Math.max(0, Number(v ?? 0)));
    props.updateValue('specialSettings.precision', n);
  },
});
</script>

<template>
  <div class="prop-number-format">
    <ElSelect v-model="numberFormat" class="prop-number-format__select" placeholder="请选择">
      <ElOption
        v-for="opt in formatOptions"
        :key="opt.value"
        :label="opt.label"
        :value="opt.value"
      />
    </ElSelect>
    <div class="prop-number-format__checks">
      <ElCheckbox v-model="keepDecimalDigits">保留小数位数</ElCheckbox>
    </div>
    <div v-if="keepDecimalDigits" class="prop-number-format__precision">
      <div class="prop-number-format__precision-label">小数位数</div>
      <PropertyNumberInput v-model="precision" :min="0" :max="6" />
    </div>
    <div v-if="!isPercent" class="prop-number-format__checks">
      <ElCheckbox v-model="showThousandsSeparator">显示千分符</ElCheckbox>
    </div>
  </div>
</template>

<style scoped lang="scss">
$props-border: #e8ebee;

.prop-number-format {
  width: 100%;
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.prop-number-format__select {
  width: 100%;

  :deep(.el-select__wrapper) {
    min-height: 36px;
    border-radius: 6px;
    box-shadow: 0 0 0 1px $props-border inset;
  }

  :deep(.el-select__wrapper.is-focused) {
    box-shadow: 0 0 0 1px var(--el-color-primary) inset;
  }
}

.prop-number-format__checks {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 8px;

  :deep(.el-checkbox__label) {
    font-size: 13px;
    color: #303133;
  }
}

.prop-number-format__precision-label {
  margin-bottom: 8px;
  font-size: 13px;
  font-weight: 600;
  color: #303133;
}
</style>
