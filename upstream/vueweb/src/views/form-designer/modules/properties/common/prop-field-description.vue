<script setup lang="ts">
import PropertyRow from '../shared/property-row.vue';
import PropertyTextInput from '../shared/property-text-input.vue';

defineOptions({ name: 'PropFieldDescription' });

const modelValue = defineModel<string>({ required: true });
</script>

<template>
  <PropertyRow label="描述">
    <PropertyTextInput v-model="modelValue" placeholder="请输入字段描述" />
  </PropertyRow>
</template>
