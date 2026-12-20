<script setup lang="ts">
defineOptions({ name: 'PropertyTextInput' });

const modelValue = defineModel<string>({ required: true });

defineProps<{
  placeholder?: string;
  maxlength?: number;
  showWordLimit?: boolean;
  rows?: number;
  type?: 'text' | 'textarea';
}>();

const emit = defineEmits<{
  blur: [];
}>();
</script>

<template>
  <div class="property-text-input">
    <ElInput
      v-model="modelValue"
      :placeholder="placeholder"
      :maxlength="maxlength"
      :show-word-limit="showWordLimit"
      :rows="rows"
      :type="type ?? 'text'"
      @blur="emit('blur')"
    />
  </div>
</template>

<style scoped lang="scss">
$props-border: #e8ebee;

.property-text-input {
  width: 100%;

  :deep(.el-textarea__inner),
  :deep(.el-input__wrapper) {
    border-radius: 8px;
    box-shadow: 0 0 0 1px $props-border inset;
  }

  :deep(.el-input__wrapper) {
    min-height: 34px;
  }

  :deep(.el-input__wrapper.is-focus),
  :deep(.el-textarea__inner:focus) {
    box-shadow: 0 0 0 1px var(--el-color-primary) inset;
  }

  :deep(.el-input__inner::placeholder),
  :deep(.el-textarea__inner::placeholder) {
    color: #909399;
  }
}
</style>
