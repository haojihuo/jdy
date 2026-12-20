<script setup lang="ts">
import { computed } from 'vue';
import { FIELD_TYPE_LABEL_MAP, type FieldSchema } from '../../../types/schema';

defineOptions({ name: 'PropCurrentWidget' });

const props = defineProps<{
  field: FieldSchema;
}>();

const currentWidgetText = computed(
  () => FIELD_TYPE_LABEL_MAP[props.field.type] || props.field.type,
);
</script>

<template>
  <div class="prop-current-widget">
    <div class="prop-current-widget__label">当前控件</div>
    <ElInput :model-value="currentWidgetText" class="prop-current-widget__input" readonly />
  </div>
</template>

<style scoped lang="scss">
$props-border: #e8ebee;

.prop-current-widget {
  margin-bottom: 20px;
}

.prop-current-widget__label {
  margin: 0 0 8px;
  font-size: 14px;
  font-weight: 600;
  color: #303133;
}

.prop-current-widget__input {
  width: 100%;

  :deep(.el-input__wrapper) {
    border-radius: 6px;
    box-shadow: 0 0 0 1px $props-border inset;
    background-color: #fafbfc;
  }

  :deep(.el-input__inner) {
    color: #303133;
    font-weight: 500;
  }
}
</style>
