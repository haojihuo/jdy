<script setup lang="ts">
import { computed } from 'vue';
import { ElOption, ElSelect } from 'element-plus';
import type { FieldSchema } from '../../../types/schema';
import PropertyTextInput from '../shared/property-text-input.vue';
import {
  DATE_TYPE_SELECT_OPTIONS,
  getDateRangeDefaultPlaceholder,
  normalizeDateTypeFormat,
} from '../../../utils/date-display';

defineOptions({ name: 'PropDateRangeSpecial' });

const props = defineProps<{
  field: FieldSchema;
  updateValue: (path: string, value: unknown) => void;
}>();

const formatModel = computed({
  get: () => normalizeDateTypeFormat(String(props.field.specialSettings.format)),
  set: (nextFormat: string) => {
    const normalized = normalizeDateTypeFormat(nextFormat);
    const oldFormat = normalizeDateTypeFormat(String(props.field.specialSettings.format));
    const prevStart = String(props.field.specialSettings.startPlaceholder ?? '');
    const prevEnd = String(props.field.specialSettings.endPlaceholder ?? '');
    const prevDefStart = getDateRangeDefaultPlaceholder(oldFormat, 'start');
    const prevDefEnd = getDateRangeDefaultPlaceholder(oldFormat, 'end');

    props.updateValue('specialSettings.format', normalized);

    if (!prevStart || prevStart === prevDefStart) {
      props.updateValue(
        'specialSettings.startPlaceholder',
        getDateRangeDefaultPlaceholder(normalized, 'start'),
      );
    }
    if (!prevEnd || prevEnd === prevDefEnd) {
      props.updateValue(
        'specialSettings.endPlaceholder',
        getDateRangeDefaultPlaceholder(normalized, 'end'),
      );
    }
  },
});

const startPlaceholder = computed({
  get: () =>
    String(
      props.field.specialSettings.startPlaceholder ??
        getDateRangeDefaultPlaceholder(String(props.field.specialSettings.format), 'start'),
    ),
  set: (v: string) => props.updateValue('specialSettings.startPlaceholder', v),
});

const endPlaceholder = computed({
  get: () =>
    String(
      props.field.specialSettings.endPlaceholder ??
        getDateRangeDefaultPlaceholder(String(props.field.specialSettings.format), 'end'),
    ),
  set: (v: string) => props.updateValue('specialSettings.endPlaceholder', v),
});
</script>

<template>
  <div class="prop-date-range-special">
    <div class="prop-date-range-special__block">
      <div class="prop-date-range-special__label">类型</div>
      <ElSelect v-model="formatModel" class="prop-date-range-special__select" placeholder="请选择">
        <ElOption
          v-for="opt in DATE_TYPE_SELECT_OPTIONS"
          :key="opt.value"
          :label="opt.label"
          :value="opt.value"
        />
      </ElSelect>
    </div>

    <div class="prop-date-range-special__block">
      <div class="prop-date-range-special__label">开始占位提示</div>
      <PropertyTextInput v-model="startPlaceholder" placeholder="开始日期" />
    </div>

    <div class="prop-date-range-special__block">
      <div class="prop-date-range-special__label">结束占位提示</div>
      <PropertyTextInput v-model="endPlaceholder" placeholder="结束日期" />
    </div>
  </div>
</template>

<style scoped lang="scss">
$props-border: #e8ebee;

.prop-date-range-special {
  width: 100%;
  display: flex;
  flex-direction: column;
  gap: 16px;
  margin-bottom: 4px;
}

.prop-date-range-special__block {
  width: 100%;
}

.prop-date-range-special__label {
  margin: 0 0 8px;
  font-size: 13px;
  font-weight: 600;
  color: #303133;
}

.prop-date-range-special__select {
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
</style>
