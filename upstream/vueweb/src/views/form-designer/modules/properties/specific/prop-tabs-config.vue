<script setup lang="ts">
import PropertyRow from '../shared/property-row.vue';
import PropertyTextInput from '../shared/property-text-input.vue';

defineOptions({ name: 'PropTabsConfig' });

const modelValue = defineModel<string>({ required: true });
</script>

<template>
  <PropertyRow label="标签配置">
    <PropertyTextInput
      v-model="modelValue"
      type="textarea"
      :rows="3"
      placeholder="每行一个标签，例如：标签页1"
    />
  </PropertyRow>
</template>
