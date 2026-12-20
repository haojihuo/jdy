<script setup lang="ts">
import { computed } from 'vue';
import type { SubformWidth } from '../../../types/schema';
import type { PropertyOption } from '../property-types';
import PropertyRow from '../shared/property-row.vue';
import PropertySelect from '../shared/property-select.vue';

defineOptions({ name: 'PropSubformWidth' });

const modelValue = defineModel<SubformWidth>({ required: true });

const options = computed<PropertyOption<SubformWidth>[]>(() => [
  { value: 'half', label: '1/2' },
  { value: 'standard', label: '标准' },
  { value: 'double', label: '2倍' },
]);
</script>

<template>
  <PropertyRow label="子表列宽">
    <PropertySelect v-model="modelValue" :options="options" />
  </PropertyRow>
</template>
