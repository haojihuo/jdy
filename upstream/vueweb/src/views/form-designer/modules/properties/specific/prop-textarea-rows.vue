<script setup lang="ts">
import PropertyRow from '../shared/property-row.vue';
import PropertyNumberInput from '../shared/property-number-input.vue';

defineOptions({ name: 'PropTextareaRows' });

const modelValue = defineModel<number | undefined>({ required: true });
</script>

<template>
  <PropertyRow label="行数">
    <PropertyNumberInput v-model="modelValue" :min="2" :max="20" />
  </PropertyRow>
</template>
