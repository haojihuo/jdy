<script setup lang="ts">
import { computed } from 'vue';
import type { FieldSpan } from '../../../types/schema';
import type { PropertyOption } from '../property-types';
import PropertyRow from '../shared/property-row.vue';
import PropertySelect from '../shared/property-select.vue';

defineOptions({ name: 'PropSpan' });

const modelValue = defineModel<FieldSpan>({ required: true });

const props = defineProps<{
  spanOptions: FieldSpan[];
}>();

const options = computed<PropertyOption<FieldSpan>[]>(() =>
  props.spanOptions.map((item) => ({
    value: item,
    label: `${item} 列`,
  })),
);
</script>

<template>
  <PropertyRow label="占位列数">
    <PropertySelect v-model="modelValue" :options="options" />
  </PropertyRow>
</template>
