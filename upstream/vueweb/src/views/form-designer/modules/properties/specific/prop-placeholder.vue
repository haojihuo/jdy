<script setup lang="ts">
import PropertyRow from '../shared/property-row.vue';
import PropertyTextInput from '../shared/property-text-input.vue';

defineOptions({ name: 'PropPlaceholder' });

const modelValue = defineModel<string>({ required: true });
</script>

<template>
  <PropertyRow label="占位符">
    <PropertyTextInput v-model="modelValue" placeholder="请输入占位符" />
  </PropertyRow>
</template>
