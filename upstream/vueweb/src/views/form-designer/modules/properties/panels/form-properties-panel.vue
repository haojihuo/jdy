<script setup lang="ts">
/* eslint-disable vue/no-mutating-props */
import type { LayoutMode } from '../../../types/schema';
import PropertyRow from '../shared/property-row.vue';
import PropertySection from '../shared/property-section.vue';
import PropertySegment from '../shared/property-segment.vue';
import PropertySwitch from '../shared/property-switch.vue';
import PropertyTextInput from '../shared/property-text-input.vue';
import type { FormPropertyPanelProps, PropertyOption } from '../property-types';

defineOptions({ name: 'FormPropertiesPanel' });

const props = defineProps<FormPropertyPanelProps>();

const emit = defineEmits<{
  titleBlur: [];
}>();

const layoutOptions: PropertyOption<LayoutMode>[] = [
  { label: '单列', value: 'single' },
  { label: '双列', value: 'double' },
  { label: '三列', value: 'triple' },
  { label: '四列', value: 'quad' },
];
</script>

<template>
  <PropertySection title="基础设置">
    <PropertyRow label="表单名称" layout="stacked">
      <PropertyTextInput
        v-model="props.formSchema.title"
        placeholder="请输入表单名称"
        @blur="emit('titleBlur')"
      />
    </PropertyRow>

    <PropertyRow label="表单布局" layout="stacked">
      <PropertySegment v-model="props.formSchema.layoutMode" :options="layoutOptions" />
    </PropertyRow>
  </PropertySection>

  <PropertySection title="操作按钮">
    <PropertyRow label="提交按钮" variant="card">
      <PropertySwitch v-model="props.formSchema.buttonConfig.submit" />
    </PropertyRow>
    <PropertyRow label="草稿按钮" variant="card">
      <PropertySwitch v-model="props.formSchema.buttonConfig.draft" />
    </PropertyRow>
  </PropertySection>
</template>
