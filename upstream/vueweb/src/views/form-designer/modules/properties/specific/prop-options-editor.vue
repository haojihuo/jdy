<script setup lang="ts">
import { ElButton } from 'element-plus';
import PropertyRow from '../shared/property-row.vue';
import PropertyTextInput from '../shared/property-text-input.vue';

defineOptions({ name: 'PropOptionsEditor' });

type OptionItem = { label: string; value?: string; color?: string };

const modelValue = defineModel<OptionItem[]>({ required: true });

const emit = defineEmits<{
  add: [];
  remove: [index: number];
}>();
</script>

<template>
  <PropertyRow label="选项">
    <div class="option-list">
      <div v-for="(opt, idx) in modelValue" :key="idx" class="option-row">
        <PropertyTextInput v-model="opt.label" placeholder="显示文本" />
        <ElButton text type="danger" @click="emit('remove', idx)">删</ElButton>
      </div>
      <ElButton class="mt-6px" size="small" @click="emit('add')">添加选项</ElButton>
    </div>
  </PropertyRow>
</template>

<style scoped lang="scss">
.option-list {
  width: 100%;
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.option-row {
  display: grid;
  grid-template-columns: 1fr auto;
  gap: 6px;
  align-items: center;
}
</style>
