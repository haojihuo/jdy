<script setup lang="ts">
defineOptions({ name: 'PropertyNumberInput' });

const modelValue = defineModel<number | undefined>({ required: true });

defineProps<{
  min?: number;
  max?: number;
  step?: number;
  controlsPosition?: 'right' | '';
}>();
</script>

<template>
  <div class="property-number-input">
    <ElInputNumber
      v-model="modelValue"
      :min="min"
      :max="max"
      :step="step"
      :controls-position="controlsPosition"
      class="w-full"
    />
  </div>
</template>

<style scoped lang="scss">
$props-border: #e8ebee;

.property-number-input {
  width: 100%;

  :deep(.el-input__wrapper) {
    border-radius: 8px;
    min-height: 34px;
    box-shadow: 0 0 0 1px $props-border inset;
  }

  :deep(.el-input__wrapper.is-focus) {
    box-shadow: 0 0 0 1px var(--el-color-primary) inset;
  }
}
</style>
