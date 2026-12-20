<script setup lang="ts">
import type { FieldSchema } from '../../../types/schema';
import PropSelectDataSpecial from './prop-selectdata-special.vue';

defineOptions({ name: 'PropQuerySpecial' });

defineProps<{
  field: FieldSchema;
  updateValue: (path: string, value: unknown) => void;
  allFields?: FieldSchema[];
  systemId?: number;
  columnId?: number;
}>();
</script>

<template>
  <PropSelectDataSpecial
    variant="query"
    :field="field"
    :all-fields="allFields"
    :update-value="updateValue"
    :system-id="systemId"
    :column-id="columnId"
  />
</template>
