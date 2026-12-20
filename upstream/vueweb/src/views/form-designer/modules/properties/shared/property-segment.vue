<script setup lang="ts" generic="T extends string | number">
import type { PropertyOption } from '../property-types';

defineOptions({ name: 'PropertySegment' });

const modelValue = defineModel<T>({ required: true });

defineProps<{
  options: PropertyOption<T>[];
}>();
</script>

<template>
  <div class="property-segment">
    <ElSegmented v-model="modelValue" :options="options" class="w-full" />
  </div>
</template>

<style scoped lang="scss">
$props-border: #e8ebee;

.property-segment {
  width: 100%;
  min-width: 0;

  :deep(.el-segmented) {
    --el-border-radius-base: 6px;
    padding: 2px;
    width: 100%;
    max-width: 100%;
    overflow: hidden;
    background: #f5f7fa;
    box-shadow: 0 0 0 1px $props-border inset;
    /* Ensure selected pill + label always contrast (avoids broken --el-color-primary chain) */
    --el-segmented-item-selected-bg-color: var(--fd-primary, #5b7cf2);
    --el-segmented-item-selected-color: #ffffff;
    --el-segmented-item-hover-color: var(--fd-primary, #5b7cf2);
    --el-segmented-item-hover-bg-color: rgba(91, 124, 242, 0.1);
    --el-segmented-color: var(--fd-text-main, #30384a);
  }

  :deep(.el-segmented__group) {
    width: 100%;
    min-width: 0;
  }

  :deep(.el-segmented__item) {
    min-width: 0;
    padding: 0 6px;
  }

  :deep(.el-segmented__item-label) {
    font-size: 12px;
    line-height: 1.1;
    white-space: nowrap;
  }
}
</style>
