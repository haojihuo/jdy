<script setup lang="ts">
import type { FieldSchema } from '@/views/form-designer/types/schema';
import DesignerDivider from '../../canvas/designer-divider.vue';
import type { FormRuntimeMode } from '../types';

defineOptions({ name: 'DividerControl' });

defineProps<{
  field: FieldSchema;
  mode: FormRuntimeMode;
}>();
</script>

<template>
  <DesignerDivider :field="field" class="form-runtime-divider-control" />
</template>

<style scoped lang="scss">
.form-runtime-divider-control {
  width: 100%;
  min-width: 0;
}
</style>
