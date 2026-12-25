<script setup lang="ts">
import { computed } from 'vue';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import type { FormRuntimeMode } from '../types';
import { resolveSerialNumberDisplayText } from '../utils/serial-number';

defineOptions({ name: 'SerialNumberControl' });

const props = defineProps<{
  field: FieldSchema;
  mode: FormRuntimeMode;
}>();

const model = defineModel<unknown>();

const displayText = computed(() => resolveSerialNumberDisplayText(model.value, props.field));
</script>

<template>
  <ElInput :model-value="displayText" class="form-runtime-serial-number-control" disabled>
    <template #suffix>
      <span class="form-runtime-serial-number-control__suffix">自动</span>
    </template>
  </ElInput>
</template>

<style scoped lang="scss">
.form-runtime-serial-number-control {
  width: 100%;
  min-width: 0;
}

.form-runtime-serial-number-control__suffix {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
</style>
