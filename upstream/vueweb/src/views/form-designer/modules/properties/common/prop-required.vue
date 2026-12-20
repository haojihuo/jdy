<script setup lang="ts">
import PropertyRow from '../shared/property-row.vue';
import PropertySwitch from '../shared/property-switch.vue';

defineOptions({ name: 'PropRequired' });

const modelValue = defineModel<boolean>({ required: true });
</script>

<template>
  <PropertyRow label="必填">
    <PropertySwitch v-model="modelValue" />
  </PropertyRow>
</template>
