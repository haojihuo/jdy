<script setup lang="ts">
import PropertyRow from '../shared/property-row.vue';
import PropertyNumberInput from '../shared/property-number-input.vue';

defineOptions({ name: 'PropMaxLength' });

const modelValue = defineModel<number | undefined>({ required: true });
</script>

<template>
  <PropertyRow label="最大长度">
    <PropertyNumberInput v-model="modelValue" :min="1" :max="500" />
  </PropertyRow>
</template>
