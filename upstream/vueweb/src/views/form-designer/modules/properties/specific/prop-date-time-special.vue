<script setup lang="ts">
import { computed } from 'vue';
import { ElOption, ElSelect } from 'element-plus';
import dayjs from 'dayjs';
import type { FieldSchema } from '../../../types/schema';
import {
  DATE_TYPE_SELECT_OPTIONS,
  getDateTimeDefaultPlaceholder,
  normalizeDateTypeFormat,
} from '../../../utils/date-display';

defineOptions({ name: 'PropDateTimeSpecial' });

const props = defineProps<{
  field: FieldSchema;
  updateValue: (path: string, value: unknown) => void;
}>();

const formatModel = computed({
  get: () => normalizeDateTypeFormat(String(props.field.specialSettings.format)),
  set: (v: string) => {
    const prevFormat = normalizeDateTypeFormat(String(props.field.specialSettings.format));
    const nextFormat = normalizeDateTypeFormat(v);
    const prevPlaceholder = String(props.field.specialSettings.placeholder ?? '');
    const prevDefault = getDateTimeDefaultPlaceholder(prevFormat);
    props.updateValue('specialSettings.format', nextFormat);
    if (!prevPlaceholder.trim() || prevPlaceholder === prevDefault) {
      props.updateValue('specialSettings.placeholder', getDateTimeDefaultPlaceholder(nextFormat));
    }
    // 默认值按旧格式存储，换类型后要跟着换，否则日期选择器和运行态都按新格式解析不出来
    const raw = String(props.field.specialSettings.defaultValue ?? '').trim();
    if (!raw || prevFormat === nextFormat) return;
    const parsed = dayjs(raw);
    if (parsed.isValid())
      props.updateValue('specialSettings.defaultValue', parsed.format(nextFormat));
  },
});
</script>

<template>
  <div class="prop-date-time-special">
    <div class="prop-date-time-special__block">
      <div class="prop-date-time-special__label">类型</div>
      <ElSelect v-model="formatModel" class="prop-date-time-special__select" placeholder="请选择">
        <ElOption
          v-for="opt in DATE_TYPE_SELECT_OPTIONS"
          :key="opt.value"
          :label="opt.label"
          :value="opt.value"
        />
      </ElSelect>
    </div>
  </div>
</template>

<style scoped lang="scss">
$props-border: #e8ebee;

.prop-date-time-special {
  width: 100%;
  display: flex;
  flex-direction: column;
  gap: 20px;
  margin-bottom: 4px;
}

.prop-date-time-special__block {
  width: 100%;
}

.prop-date-time-special__label {
  margin: 0 0 8px;
  font-size: 13px;
  font-weight: 600;
  color: #303133;
}

.prop-date-time-special__select {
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
