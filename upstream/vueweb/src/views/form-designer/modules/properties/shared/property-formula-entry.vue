<script setup lang="ts">
defineOptions({ name: 'PropertyFormulaEntry' });

defineProps<{
  value?: string;
}>();

const emit = defineEmits<{
  open: [];
}>();
</script>

<template>
  <div class="property-formula-entry" @click="emit('open')">
    <span class="property-formula-entry__text">{{ value || '点击设置公式' }}</span>
    <ElButton text type="primary" size="small">设置</ElButton>
  </div>
</template>

<style scoped lang="scss">
.property-formula-entry {
  min-height: 32px;
  border: 1px solid var(--el-border-color);
  border-radius: 6px;
  padding: 0 10px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  cursor: pointer;
}

.property-formula-entry__text {
  color: var(--el-text-color-regular);
  font-size: 12px;
}
</style>
