<script setup lang="ts">
import PropertyFormulaEntry from '../shared/property-formula-entry.vue';

defineOptions({ name: 'PropFormula' });

defineProps<{
  value?: string;
}>();

const emit = defineEmits<{
  open: [];
}>();
</script>

<template>
  <!-- <PropertyRow label="公式"> -->
  <PropertyFormulaEntry :value="value" @open="emit('open')" />
  <!-- </PropertyRow> -->
</template>
