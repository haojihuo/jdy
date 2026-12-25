<script setup lang="ts">
import { computed } from 'vue';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import DepartmentFieldView from '../../canvas/department-field-view.vue';
import type { DepartmentFieldRef } from '../../../utils/department-field-utils';
import type { FormRuntimeMode } from '../types';

defineOptions({ name: 'DepartmentControl' });

const props = defineProps<{
  field: FieldSchema;
  mode: FormRuntimeMode;
  readonly?: boolean;
  disabled?: boolean;
}>();

const model = defineModel<DepartmentFieldRef | DepartmentFieldRef[] | null | undefined>();

const multiple = computed(() => props.field.type === 'department_multi');
</script>

<template>
  <DepartmentFieldView
    v-model="model"
    class="form-runtime-department-control"
    variant="runtime-bare"
    :special-settings="field.specialSettings"
    :readonly="readonly"
    :multiple="multiple"
  />
</template>

<style scoped lang="scss">
.form-runtime-department-control {
  width: 100%;
  min-width: 0;
}
</style>
