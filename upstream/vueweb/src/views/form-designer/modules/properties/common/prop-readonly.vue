<script setup lang="ts">
import PropertyRow from '../shared/property-row.vue';
import PropertySwitch from '../shared/property-switch.vue';

defineOptions({ name: 'PropReadonly' });

const modelValue = defineModel<boolean>({ required: true });
</script>

<template>
  <PropertyRow label="只读">
    <PropertySwitch v-model="modelValue" />
  </PropertyRow>
</template>
