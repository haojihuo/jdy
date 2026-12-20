<script setup lang="ts" generic="T extends string | number">
import type { PropertyOption } from '../property-types';

defineOptions({ name: 'PropertySelect' });

const modelValue = defineModel<T>({ required: true });

defineProps<{
  options: PropertyOption<T>[];
  placeholder?: string;
}>();
</script>

<template>
  <div class="property-select">
    <ElSelect v-model="modelValue" :placeholder="placeholder ?? '请选择'" class="w-full">
      <ElOption
        v-for="item in options"
        :key="`${item.value}`"
        :label="item.label"
        :value="item.value"
      />
    </ElSelect>
  </div>
</template>

<style scoped lang="scss">
$props-border: #e8ebee;

.property-select {
  width: 100%;

  :deep(.el-select__wrapper) {
    min-height: 34px;
    border-radius: 8px;
    box-shadow: 0 0 0 1px $props-border inset;
  }

  :deep(.el-select__wrapper.is-focused) {
    box-shadow: 0 0 0 1px var(--el-color-primary) inset;
  }
}
</style>
