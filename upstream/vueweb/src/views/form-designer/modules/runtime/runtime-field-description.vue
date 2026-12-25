<script setup lang="ts">
import { computed } from 'vue';

defineOptions({ name: 'RuntimeFieldDescription' });

const props = defineProps<{
  description?: string;
}>();

const text = computed(() =>
  typeof props.description === 'string' ? props.description.trim() : '',
);
</script>

<template>
  <div v-if="text" class="form-runtime-field-description">{{ text }}</div>
</template>

<style scoped lang="scss">
.form-runtime-field-description {
  width: 100%;
  margin-bottom: 6px;
  font-size: 12px;
  line-height: 1.5;
  color: var(--el-text-color-secondary);
  white-space: pre-wrap;
  word-break: break-word;
}
</style>
